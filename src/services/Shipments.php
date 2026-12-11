<?php

declare(strict_types=1);

namespace fostercommerce\shipments\services;

use Craft;
use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use craft\elements\User;
use DateTime;
use fostercommerce\shipments\db\Table;
use fostercommerce\shipments\elements\db\ShipmentQuery;
use fostercommerce\shipments\elements\Shipment;
use fostercommerce\shipments\enums\Status;
use fostercommerce\shipments\errors\AllocationMismatchException;
use fostercommerce\shipments\errors\AllocationOverflowException;
use fostercommerce\shipments\errors\DuplicateShipmentReferenceException;
use fostercommerce\shipments\errors\OrderLockedException;
use fostercommerce\shipments\errors\OrderNotCompletedException;
use fostercommerce\shipments\events\CreateShipmentsEvent;
use fostercommerce\shipments\events\ShipmentLineItemsChangedEvent;
use fostercommerce\shipments\events\ShipmentStatusChangedEvent;
use fostercommerce\shipments\models\Delivery;
use fostercommerce\shipments\models\Integration;
use fostercommerce\shipments\models\ShipmentLineItem;
use fostercommerce\shipments\models\ShipmentPlan;
use fostercommerce\shipments\models\ShipmentUpdatePayload;
use fostercommerce\shipments\Plugin;
use fostercommerce\shipments\queue\jobs\PushShipmentJob;
use fostercommerce\shipments\records\ShipmentLineItem as ShipmentLineItemRecord;
use fostercommerce\shipments\records\ShipmentStatusHistory;
use Throwable;
use yii\base\Component;
use yii\base\Exception;
use yii\base\InvalidArgumentException;
use yii\base\UserException;

/**
 * Shipment lifecycle service.
 *
 * All status changes route through {@see applyTransition} so invariants, history, and events fire once.
 */
class Shipments extends Component
{
	public const EVENT_BEFORE_CREATE_SHIPMENTS = 'beforeCreateShipments';

	public const EVENT_AFTER_CREATE_SHIPMENTS = 'afterCreateShipments';

	public const EVENT_SHIPMENT_STATUS_CHANGED = 'shipmentStatusChanged';

	public const EVENT_SHIPMENT_LINE_ITEMS_CHANGED = 'shipmentLineItemsChanged';

	/**
	 * Distinguishes a cancellation written for the order's status from every other cancellation,
	 * since only the first is restored.
	 */
	public const ORDER_CANCELLED_CODE = 'order-cancelled';

	public const ORDER_REOPENED_CODE = 'order-reopened';

	/**
	 * Seconds to wait when acquiring the per-shipment transition lock.
	 */
	private const TRANSITION_LOCK_TIMEOUT = 10;

	/**
	 * Seconds to wait when acquiring the per-order staging lock.
	 */
	private const STAGING_LOCK_TIMEOUT = 10;

	public function findById(int $shipmentId, bool $includeTrashed = false): ?Shipment
	{
		/** @var ShipmentQuery $query */
		$query = Shipment::find();
		$query->id($shipmentId);

		if ($includeTrashed) {
			$query->trashed(null);
		}

		/** @var Shipment|null $shipment */
		$shipment = $query->one();
		return $shipment;
	}

	/**
	 * Returns non-trashed shipments for the order, ordered by reference number.
	 *
	 * @return list<Shipment>
	 */
	public function findByOrderId(int $orderId): array
	{
		/** @var ShipmentQuery $query */
		$query = Shipment::find();
		$query->orderId($orderId)->status(null)->orderBy([
			'number' => SORT_ASC,
		]);

		/** @var list<Shipment> $shipments */
		$shipments = $query->all();
		return $shipments;
	}

	/**
	 * Returns trashed shipments for the order, ordered by reference number.
	 *
	 * @return list<Shipment>
	 */
	public function findTrashedByOrderId(int $orderId): array
	{
		/** @var ShipmentQuery $query */
		$query = Shipment::find();
		$query->orderId($orderId)->status(null)->trashed(true)->orderBy([
			'number' => SORT_ASC,
		]);

		/** @var list<Shipment> $shipments */
		$shipments = $query->all();
		return $shipments;
	}

	public function findOneByReference(string $reference, bool $includeTrashed = false): ?Shipment
	{
		/** @var ShipmentQuery $query */
		$query = Shipment::find();
		$query->reference($reference);

		if ($includeTrashed) {
			$query->trashed(null);
		}

		/** @var Shipment|null $shipment */
		$shipment = $query->one();
		return $shipment;
	}

	public function loadOrder(?int $orderId): ?Order
	{
		if ($orderId === null) {
			return null;
		}

		/** @var Commerce $commerce */
		$commerce = Commerce::getInstance();
		return $commerce->getOrders()->getOrderById($orderId);
	}

	/**
	 * Creates shipments for a completed order from its shipment plan.
	 *
	 * Idempotent and serialized per-order: skips silently if the order already has non-trashed shipments.
	 *
	 * @return list<Shipment>
	 * @throws Throwable
	 */
	public function createFor(Order $order): array
	{
		if ($order->id === null) {
			return [];
		}

		if (! $order->isCompleted) {
			Craft::warning(
				"Shipments::createFor skipped for order {$order->id}: order is not completed.",
				Plugin::HANDLE,
			);
			return [];
		}

		$plugin = Plugin::getInstance();

		if ($plugin->getTrackedOrders()->isOrderStatusIgnored($order)) {
			Craft::info(
				"Shipments::createFor skipped for order {$order->id}: order status is in the plugin's ignore list.",
				Plugin::HANDLE,
			);
			return [];
		}

		// The order lock, so a completion fire, a staging submit or an integration can't both pass their checks and create
		$ownsOrderLock = $this->acquireOrderLock($order->id);

		try {
			$existing = $this->findByOrderId($order->id);
			if ($existing !== []) {
				return $existing;
			}

			$plugin->getTrackedOrders()->evaluateAndUpsert($order);

			$plans = $plugin->rules->planFor($order);

			$beforeEvent = new CreateShipmentsEvent();
			$beforeEvent->order = $order;
			$beforeEvent->plans = $plans;
			$this->trigger(self::EVENT_BEFORE_CREATE_SHIPMENTS, $beforeEvent);

			$finalPlans = array_values($beforeEvent->plans);
			if ($finalPlans === []) {
				return [];
			}

			$saved = $this->persistPlans($order, $finalPlans);
			if ($saved !== []) {
				$plugin->getTrackedOrders()->markActive($order);
			}

			$afterEvent = new CreateShipmentsEvent();
			$afterEvent->order = $order;
			$afterEvent->plans = $finalPlans;
			$afterEvent->shipments = $saved;
			$this->trigger(self::EVENT_AFTER_CREATE_SHIPMENTS, $afterEvent);

			foreach ($saved as $shipment) {
				$this->queueAutoPushes($shipment, true);
			}

			return $saved;
		} finally {
			$this->releaseOrderLock($order->id, $ownsOrderLock);
		}
	}

	/**
	 * Creates shipments from staging-group POST rows.
	 *
	 * Submitted totals may cover part of the order's remaining pool, never more than it. A group with a
	 * target shipment adds its units to that shipment instead of creating one.
	 *
	 * @param list<array<int, int>> $postedAllocations
	 * @param list<?int> $targetShipmentIds the existing shipment each posted group adds to, by the same index
	 * @return list<Shipment> the shipments created
	 * @throws AllocationMismatchException
	 * @throws OrderNotCompletedException
	 * @throws Throwable
	 */
	public function createFromStagingPost(Order $order, array $postedAllocations, array $targetShipmentIds = []): array
	{
		if ($order->id === null) {
			return [];
		}

		if (! $order->isCompleted) {
			throw new OrderNotCompletedException($order->id);
		}

		$plugin = Plugin::getInstance();

		$submittedTotals = [];
		$sanitizedAllocations = [];
		$additionsByShipmentId = [];
		foreach ($postedAllocations as $groupIndex => $postedAllocation) {
			$cleanGroup = [];
			foreach ($postedAllocation as $lineItemId => $qty) {
				$qty = (int) $qty;
				if ($qty <= 0) {
					continue;
				}

				$lineItemId = (int) $lineItemId;
				$cleanGroup[$lineItemId] = ($cleanGroup[$lineItemId] ?? 0) + $qty;
				$submittedTotals[$lineItemId] = ($submittedTotals[$lineItemId] ?? 0) + $qty;
			}

			if ($cleanGroup === []) {
				continue;
			}

			$targetShipmentId = $targetShipmentIds[$groupIndex] ?? null;
			if ($targetShipmentId === null) {
				$sanitizedAllocations[] = $cleanGroup;
				continue;
			}

			foreach ($cleanGroup as $lineItemId => $qty) {
				$additionsByShipmentId[$targetShipmentId][$lineItemId] = ($additionsByShipmentId[$targetShipmentId][$lineItemId] ?? 0) + $qty;
			}
		}

		$ownsOrderLock = $this->acquireOrderLock($order->id);

		try {
			$pool = $plugin->shipmentLineItems->remainingPoolFor($order);

			$mismatches = [];
			$submittedOutsidePool = false;
			foreach ($pool as $lineItemId => $requiredQty) {
				$submittedQty = $submittedTotals[$lineItemId] ?? 0;
				// Fewer is fine, since staff can ship part of what remains and place the rest later
				if ($submittedQty > $requiredQty) {
					$mismatches[$lineItemId] = [
						'required' => $requiredQty,
						'submitted' => $submittedQty,
					];
				}
			}

			foreach ($submittedTotals as $lineItemId => $submittedQty) {
				if (! array_key_exists($lineItemId, $pool)) {
					$mismatches[$lineItemId] = [
						'required' => 0,
						'submitted' => $submittedQty,
					];
					$submittedOutsidePool = true;
				}
			}

			if ($mismatches !== []) {
				throw new AllocationMismatchException($order->id, $mismatches, $submittedOutsidePool);
			}

			$plugin->getTrackedOrders()->evaluateAndUpsert($order);

			foreach ($additionsByShipmentId as $shipmentId => $addedQtys) {
				$this->addToShipment($order, $shipmentId, $addedQtys);
			}

			return $sanitizedAllocations === [] ? [] : $this->createFromAllocations($order, $sanitizedAllocations);
		} finally {
			$this->releaseOrderLock((int) $order->id, $ownsOrderLock);
		}
	}

	/**
	 * Creates shipments directly from allocations, skipping the pool check.
	 *
	 * CP/API callers should use {@see createFromStagingPost} instead.
	 *
	 * @param list<array<int, int>> $allocations
	 * @param bool $pushToIntegrations false when an integration already has these items under another shipment
	 * @return list<Shipment>
	 * @throws Throwable
	 */
	public function createFromAllocations(Order $order, array $allocations, bool $pushToIntegrations = true): array
	{
		$plans = [];
		foreach ($allocations as $allocation) {
			$filtered = [];
			foreach ($allocation as $lineItemId => $qty) {
				$qty = (int) $qty;
				if ($qty <= 0) {
					continue;
				}

				$filtered[(int) $lineItemId] = $qty;
			}

			if ($filtered === []) {
				continue;
			}

			$plan = new ShipmentPlan();
			$plan->ruleHandle = 'manual';
			$plan->lineItemQtys = $filtered;
			$plans[] = $plan;
		}

		if ($plans === []) {
			return [];
		}

		$ownsOrderLock = $this->acquireOrderLock((int) $order->id);
		try {
			$shipments = $this->persistPlans($order, $plans);
		} finally {
			$this->releaseOrderLock((int) $order->id, $ownsOrderLock);
		}

		if ($pushToIntegrations) {
			foreach ($shipments as $shipment) {
				$this->queueAutoPushes($shipment, true);
			}
		}

		return $shipments;
	}

	public function countActiveForOrder(int $orderId): int
	{
		/** @var ShipmentQuery $query */
		$query = Shipment::find();

		return (int) $query->orderId($orderId)->shipmentStatus('not ' . Status::Cancelled->value)->count();
	}

	/**
	 * Saves fulfillment fields (tracking, carrier, etc.) on a shipment.
	 *
	 * Status changes go through {@see applyTransition}, not this.
	 *
	 * @throws Throwable
	 */
	public function saveManual(Shipment $shipment, bool $queueAutoPushes = true): Shipment
	{
		$updated = $this->saveFulfillment($shipment);

		if ($queueAutoPushes) {
			$this->queueAutoPushes($updated, false);
		}

		return $updated;
	}

	/**
	 * Replaces a shipment's line-item allocation in place (omitting a line item drops it).
	 *
	 * Gates on {@see ShipmentLineItems::overflowForProposedAllocation} so the order can never be
	 * over-allocated.
	 *
	 * @param array<int, int> $lineItemQtys lineItemId => qty
	 * @throws AllocationOverflowException
	 * @throws Throwable
	 */
	public function saveLineItems(Shipment $shipment, array $lineItemQtys, ?User $user = null): Shipment
	{
		if ($shipment->id === null) {
			throw new InvalidArgumentException('Cannot save line items for an unsaved shipment.');
		}

		$shipmentId = $shipment->id;

		$order = $this->loadOrder($shipment->orderId);
		if (! $order instanceof Order || $order->id === null) {
			throw new Exception("Order {$shipment->orderId} for shipment {$shipmentId} not found.");
		}

		$desired = [];
		foreach ($lineItemQtys as $lineItemId => $qty) {
			$lineItemId = (int) $lineItemId;
			$qty = (int) $qty;
			if ($qty <= 0) {
				continue;
			}

			$desired[$lineItemId] = ($desired[$lineItemId] ?? 0) + $qty;
		}

		$plugin = Plugin::getInstance();

		// Share the per-order allocation lock with createFromStagingPost: an edit and a staging
		// create both move the same order's pool, so a per-shipment lock would let them pass
		// their overflow checks concurrently and over-allocate the order.
		$mutex = Craft::$app->getMutex();
		$ownsOrderLock = $this->acquireOrderLock($order->id);

		$deliveryLock = 'shipments:delivery:' . $shipmentId;
		if (! $mutex->acquire($deliveryLock, self::STAGING_LOCK_TIMEOUT)) {
			$this->releaseOrderLock($order->id, $ownsOrderLock);
			throw new Exception(Craft::t('shipments', 'delivery.errors.carrierDeliveryOperationIsInProgressForThis'));
		}

		try {
			$currentAllocation = collect($plugin->shipmentLineItems->findForShipmentId($shipmentId))
				->mapWithKeys(fn (ShipmentLineItem $line): array => [
					$line->lineItemId => $line->qty,
				])
				->sortKeys()->all();
			if ($currentAllocation === collect($desired)->sortKeys()->all() && $plugin->deliveries->getLatestForShipment($shipmentId) !== null) {
				$shipment->setLineItems($plugin->shipmentLineItems->findForShipmentId($shipmentId));
				return $shipment;
			}

			$plugin->deliveries->assertShipmentEditable($shipmentId);
			$overflow = $plugin->shipmentLineItems->overflowForProposedAllocation($shipmentId, $order, $desired);
			if ($overflow !== []) {
				throw new AllocationOverflowException($shipmentId, $order->id, $overflow);
			}

			$previousQtys = [];
			foreach ($plugin->shipmentLineItems->findForShipmentId($shipmentId) as $shipmentLineItem) {
				$previousQtys[(int) $shipmentLineItem->lineItemId] = (int) $shipmentLineItem->qty;
			}

			$transaction = Craft::$app->getDb()->beginTransaction();

			try {
				$existingRecords = ShipmentLineItemRecord::findAll([
					'shipmentId' => $shipmentId,
				]);
				$existingByLineItemId = [];
				foreach ($existingRecords as $existingRecord) {
					$existingByLineItemId[(int) $existingRecord->lineItemId] = $existingRecord;
				}

				foreach ($desired as $lineItemId => $qty) {
					$record = $existingByLineItemId[$lineItemId] ?? null;
					if (! $record instanceof ShipmentLineItemRecord) {
						$record = new ShipmentLineItemRecord();
						$record->shipmentId = $shipmentId;
						$record->lineItemId = $lineItemId;
					}

					$record->qty = $qty;
					$record->lineItemData = null;
					if (! $record->save()) {
						$errors = $record->getFirstErrors();
						throw new Exception(Craft::t(Plugin::HANDLE, 'error.couldNotSaveShipmentLineItem', [
							'errors' => implode(', ', $errors),
						]));
					}
				}

				foreach ($existingByLineItemId as $lineItemId => $existingRecord) {
					if (! array_key_exists($lineItemId, $desired)) {
						$existingRecord->delete();
					}
				}

				// Refresh the element's cached line items (the same DB connection sees the
				// uncommitted writes) so listeners reading `$event->shipment->getLineItems()`
				// observe the new allocation.
				$shipment->setLineItems($plugin->shipmentLineItems->findForShipmentId($shipmentId));

				$event = new ShipmentLineItemsChangedEvent();
				$event->shipment = $shipment;
				$event->order = $order;
				$event->previousQtys = $previousQtys;
				$event->newQtys = $desired;
				$event->user = $user;
				$this->trigger(self::EVENT_SHIPMENT_LINE_ITEMS_CHANGED, $event);

				// Line items are written directly (not through the element's save cycle), so the
				// tracked-order allocation projection that `Shipment::afterSave` normally refreshes
				// has to be recomputed here, inside the transaction, so it commits atomically.
				$plugin->getTrackedOrders()->recomputeUnderAllocation($order);

				$transaction->commit();
			} catch (Throwable $throwable) {
				$transaction->rollBack();
				throw $throwable;
			}
		} finally {
			$mutex->release($deliveryLock);
			$this->releaseOrderLock((int) $order->id, $ownsOrderLock);
		}

		$updated = $this->findById($shipmentId, includeTrashed: true);
		if (! $updated instanceof Shipment) {
			throw new Exception('Lost track of shipment after saving line items.');
		}

		$this->queueAutoPushes($updated, false);

		return $updated;
	}

	/**
	 * Applies a parsed remote update: tracking fields plus an optional status transition.
	 *
	 * Idempotent; runs in a single transaction.
	 *
	 * @throws Throwable
	 */
	public function applyUpdate(
		Shipment $shipment,
		ShipmentUpdatePayload $payload,
		?User $user = null,
		?Integration $source = null,
		?string $externalCode = null,
	): Shipment {
		if ($shipment->id === null) {
			throw new InvalidArgumentException('Cannot apply an update to an unsaved shipment.');
		}

		$order = $this->loadOrder($shipment->orderId);
		if (! $order instanceof Order) {
			throw new Exception("Order {$shipment->orderId} for shipment {$shipment->id} not found.");
		}

		$fulfillmentDirty = false;

		if ($payload->trackingNumber !== null && $shipment->trackingNumber !== $payload->trackingNumber) {
			$shipment->trackingNumber = $payload->trackingNumber;
			$fulfillmentDirty = true;
		}

		if ($payload->trackingUrl !== null && $shipment->trackingUrl !== $payload->trackingUrl) {
			$shipment->trackingUrl = $payload->trackingUrl;
			$fulfillmentDirty = true;
		}

		if ($payload->carrier !== null && $shipment->carrier !== $payload->carrier) {
			$shipment->carrier = $payload->carrier;
			$fulfillmentDirty = true;
		}

		if ($payload->service !== null && $shipment->service !== $payload->service) {
			$shipment->service = $payload->service;
			$fulfillmentDirty = true;
		}

		if ($payload->fulfillmentNotes !== null && $shipment->fulfillmentNotes !== $payload->fulfillmentNotes) {
			$shipment->fulfillmentNotes = $payload->fulfillmentNotes;
			$fulfillmentDirty = true;
		}

		if ($payload->shippingNotes !== null && $shipment->shippingNotes !== $payload->shippingNotes) {
			$shipment->shippingNotes = $payload->shippingNotes;
			$fulfillmentDirty = true;
		}

		if (is_array($payload->fields) && $payload->fields !== []) {
			$shipment->setFieldValues($payload->fields);
			$fulfillmentDirty = true;
		}

		if ($payload->dateScheduledShip instanceof DateTime) {
			$existingTimestamp = $shipment->dateScheduledShip instanceof DateTime ? $shipment->dateScheduledShip->getTimestamp() : null;
			$incomingTimestamp = $payload->dateScheduledShip->getTimestamp();
			if ($existingTimestamp !== $incomingTimestamp) {
				$shipment->dateScheduledShip = $payload->dateScheduledShip;
				$fulfillmentDirty = true;
			}
		}

		$targetStatus = null;
		if ($payload->targetStatusCode !== null && $payload->targetStatusCode !== '') {
			$targetStatus = Status::tryFrom($payload->targetStatusCode);
			if (! $targetStatus instanceof Status) {
				Craft::warning(
					"Shipments::applyUpdate: unknown status code “{$payload->targetStatusCode}”; ignored.",
					Plugin::HANDLE,
				);
			}
		}

		$updated = false;
		$outerTransaction = Craft::$app->getDb()->beginTransaction();

		try {
			if ($fulfillmentDirty) {
				$shipment = $this->saveFulfillment($shipment);
				$updated = true;
			}

			if ($targetStatus instanceof Status && $shipment->status !== $targetStatus->value) {
				$transitioned = $this->applyTransition($shipment, $targetStatus, $user, $payload->statusMessage, $source, $externalCode, false);
				if ($transitioned instanceof Shipment) {
					$shipment = $transitioned;
					$updated = true;
				}
			}

			$outerTransaction->commit();
		} catch (Throwable $throwable) {
			$outerTransaction->rollBack();
			throw $throwable;
		}

		if ($updated) {
			$this->queueAutoPushes($shipment, false);
		}

		return $shipment;
	}

	/**
	 * Applies a status transition: writes the new code, records history, and fires
	 * {@see EVENT_SHIPMENT_STATUS_CHANGED}.
	 *
	 * Single code path for CP edits, REST API calls, and webhook ingestors.
	 *
	 * @throws Throwable
	 */
	public function applyTransition(
		Shipment $shipment,
		Status $to,
		?User $user = null,
		?string $message = null,
		?Integration $source = null,
		?string $externalCode = null,
		bool $queueAutoPushes = true,
		bool $suppressEmails = false,
	): ?Shipment {
		if ($shipment->id === null) {
			return null;
		}

		// Per-shipment lock so concurrent transitions can't race the same row.
		$mutex = Craft::$app->getMutex();
		$lockName = 'shipments:shipment:' . $shipment->id . ':transition';
		if (! $mutex->acquire($lockName, self::TRANSITION_LOCK_TIMEOUT)) {
			throw new Exception(Craft::t(Plugin::HANDLE, 'error.shipmentUpdateInProgress', [
				'shipmentId' => $shipment->id,
			]));
		}

		try {
			// Re-read under the lock so the transition writes from canonical state.
			$current = $this->findById($shipment->id, includeTrashed: true);
			if (! $current instanceof Shipment || $current->id === null) {
				return null;
			}

			$shipment = $current;
			$shipmentId = $current->id;

			$fromCode = Status::tryFrom($shipment->status);

			$transaction = Craft::$app->getDb()->beginTransaction();

			try {
				$shipment->status = $to->value;

				if (! Craft::$app->getElements()->saveElement($shipment)) {
					$errors = $shipment->getFirstErrors();
					throw new Exception(Craft::t(Plugin::HANDLE, 'error.couldNotApplyTransition', [
						'errors' => implode(', ', $errors),
					]));
				}

				$history = new ShipmentStatusHistory();
				$history->shipmentId = $shipmentId;
				$history->fromCode = $fromCode?->value;
				$history->toCode = $to->value;
				$history->message = $message;
				$history->userId = $user?->id;
				$history->sourceIntegrationId = $source?->id;
				$history->sourceExternalCode = $externalCode;
				if (! $history->save()) {
					$errors = $history->getFirstErrors();
					throw new Exception(Craft::t(Plugin::HANDLE, 'error.couldNotSaveShipmentStatusHistory', [
						'errors' => implode(', ', $errors),
					]));
				}

				// Fire inside the transaction so listener queue pushes commit atomically
				// with the status write.
				$event = new ShipmentStatusChangedEvent();
				$event->shipment = $shipment;
				$event->fromCode = $fromCode;
				$event->toCode = $to;
				$event->history = $history;
				$event->user = $user;
				$event->message = $message;
				$event->sourceIntegration = $source;
				$event->sourceExternalCode = $externalCode;
				$event->suppressEmails = $suppressEmails;
				$this->trigger(self::EVENT_SHIPMENT_STATUS_CHANGED, $event);

				$transaction->commit();
			} catch (Throwable $throwable) {
				$transaction->rollBack();
				throw $throwable;
			}

			$updated = $this->findById($shipmentId, includeTrashed: true);
			if ($updated instanceof Shipment && $queueAutoPushes) {
				$this->queueAutoPushes($updated, false);
			}

			return $updated;
		} finally {
			$mutex->release($lockName);
		}
	}

	/**
	 * Cancels every shipment on the order that hasn't shipped and has no active carrier delivery.
	 */
	public function cancelAllForOrder(Order $order): void
	{
		if ($order->id === null) {
			throw new InvalidArgumentException('Cannot cancel shipments for an order without an id.');
		}

		foreach ($this->findByOrderId($order->id) as $shipment) {
			$status = $shipment->getStatusEnum();
			// A shipped shipment has no units left to cancel
			if ($status === Status::Shipped) {
				continue;
			}

			if ($status === Status::Cancelled) {
				continue;
			}

			// Skip a shipment with an active carrier delivery, since staff must void it first
			if ($shipment->getDelivery() instanceof Delivery) {
				continue;
			}

			$this->cancelWithOrder($shipment);
		}
	}

	/**
	 * Restores each shipment this order's cancellation cancelled to the status it held beforehand.
	 */
	public function restoreCancelledForOrder(Order $order): void
	{
		if ($order->id === null) {
			throw new InvalidArgumentException('Cannot restore shipments for an order without an id.');
		}

		foreach ($this->findByOrderId($order->id) as $shipment) {
			if ($shipment->getStatusEnum() !== Status::Cancelled) {
				continue;
			}

			/** @var int $shipmentId */
			$shipmentId = $shipment->id;
			$previousStatus = $this->statusBeforeOrderCancellation($shipmentId);
			if (! $previousStatus instanceof Status) {
				continue;
			}

			$this->restoreWithOrder($shipment, $previousStatus);
		}
	}

	/**
	 * Soft-deletes a shipment. Returns false if the shipment doesn't exist.
	 */
	public function softDeleteById(int $shipmentId): bool
	{
		$shipment = $this->findById($shipmentId);
		if (! $shipment instanceof Shipment) {
			return false;
		}

		return Craft::$app->getElements()->deleteElement($shipment);
	}

	/**
	 * Runs the work under the order's lock, which serializes changes to how its items split across shipments.
	 *
	 * An integration that reads and then rewrites an order's split runs both under it, so a staff edit can't save between them.
	 *
	 * @template TResult
	 * @param callable(): TResult $work
	 * @return TResult
	 * @throws OrderLockedException
	 */
	public function withOrderLock(int $orderId, callable $work): mixed
	{
		$ownsOrderLock = $this->acquireOrderLock($orderId);
		try {
			return $work();
		} finally {
			$this->releaseOrderLock($orderId, $ownsOrderLock);
		}
	}

	/**
	 * @return bool whether this call took the lock, so only that call releases it
	 * @throws OrderLockedException
	 */
	public function acquireOrderLock(int $orderId): bool
	{
		$mutex = Craft::$app->getMutex();
		$lockName = 'shipments:order:' . $orderId . ':staging';

		// This request already has the lock when an integration's reconcile calls the methods that take it
		if ($mutex->isAcquired($lockName)) {
			return false;
		}

		if (! $mutex->acquire($lockName, self::STAGING_LOCK_TIMEOUT)) {
			throw new OrderLockedException($orderId);
		}

		return true;
	}

	public function releaseOrderLock(int $orderId, bool $ownsOrderLock): void
	{
		if ($ownsOrderLock) {
			Craft::$app->getMutex()->release('shipments:order:' . $orderId . ':staging');
		}
	}

	/**
	 * Why staff can't change the shipment's line items, or null when they can.
	 */
	public function lineItemsLockReason(Shipment $shipment): ?string
	{
		$plugin = Plugin::getInstance();

		// Staff may have picked, packed or shipped this shipment's units
		if ($plugin->getSettings()->isLockingStatus($shipment->getStatus())) {
			return Craft::t(Plugin::HANDLE, 'shipmentEdit.lineItems.lockedInFulfillment', [
				'status' => $shipment->getStatusEnum()->label(),
			]);
		}

		foreach ($plugin->integrationReferences->getReferencesForShipmentId((int) $shipment->id) as $integrationReference) {
			$integration = $integrationReference->getSource();
			if ($integration instanceof Integration && $integration->getProvider()?->acceptsLineItemChanges() === false) {
				return Craft::t(Plugin::HANDLE, 'shipmentEdit.lineItems.lockedAtIntegration', [
					'integration' => $integration->name,
				]);
			}
		}

		return null;
	}

	/**
	 * Adds units to one of the order's shipments, re-checked here since the page that chose it may be out of date.
	 *
	 * @param array<int, int> $addedQtys
	 */
	private function addToShipment(Order $order, int $shipmentId, array $addedQtys): void
	{
		$shipment = $this->findById($shipmentId);
		if (! $shipment instanceof Shipment || $shipment->orderId !== $order->id) {
			throw new UserException(Craft::t(Plugin::HANDLE, 'error.shipmentAllocationStale'));
		}

		// Allocation skips cancelled shipments, and a carrier label locks the package's contents
		if ($shipment->getStatusEnum() === Status::Cancelled || Plugin::getInstance()->deliveries->getLatestForShipment((int) $shipment->id) instanceof Delivery) {
			throw new UserException(Craft::t(Plugin::HANDLE, 'error.shipmentAllocationStale'));
		}

		$lineItemsLockReason = $this->lineItemsLockReason($shipment);
		if ($lineItemsLockReason !== null) {
			throw new UserException($lineItemsLockReason);
		}

		$lineItemQtys = [];
		foreach ($shipment->getLineItems() as $shipmentLineItem) {
			$lineItemQtys[(int) $shipmentLineItem->lineItemId] = (int) $shipmentLineItem->qty;
		}

		foreach ($addedQtys as $lineItemId => $qty) {
			$lineItemQtys[$lineItemId] = ($lineItemQtys[$lineItemId] ?? 0) + $qty;
		}

		$this->saveLineItems($shipment, $lineItemQtys, Craft::$app->getUser()->getIdentity());
	}

	/**
	 * @throws Throwable
	 */
	private function saveFulfillment(Shipment $shipment): Shipment
	{
		if ($shipment->id === null) {
			throw new InvalidArgumentException('Cannot save a shipment without an id.');
		}

		if (! Craft::$app->getElements()->saveElement($shipment)) {
			$errors = $shipment->getFirstErrors();
			throw new Exception(Craft::t(Plugin::HANDLE, 'error.couldNotSaveShipment', [
				'errors' => implode(', ', $errors),
			]));
		}

		$updated = $this->findById($shipment->id, includeTrashed: true);
		if (! $updated instanceof Shipment) {
			throw new Exception('Lost track of shipment after save.');
		}

		return $updated;
	}

	/**
	 * One shipment failing must not skip the rest of the order's, so each transition is logged and
	 * the loop carries on.
	 */
	private function cancelWithOrder(Shipment $shipment): void
	{
		try {
			$this->applyTransition(
				$shipment,
				Status::Cancelled,
				message: Craft::t(Plugin::HANDLE, 'history.orderCancelled'),
				externalCode: self::ORDER_CANCELLED_CODE,
			);
		} catch (Throwable $throwable) {
			Craft::error(
				"Could not cancel shipment {$shipment->id} with its order: " . $throwable->getMessage(),
				Plugin::HANDLE,
			);
		}
	}

	private function restoreWithOrder(Shipment $shipment, Status $previousStatus): void
	{
		try {
			$this->applyTransition(
				$shipment,
				$previousStatus,
				message: Craft::t(Plugin::HANDLE, 'history.orderReopened'),
				externalCode: self::ORDER_REOPENED_CODE,
			);
		} catch (Throwable $throwable) {
			Craft::error(
				"Could not restore shipment {$shipment->id} with its order: " . $throwable->getMessage(),
				Plugin::HANDLE,
			);
		}
	}

	/**
	 * Returns the status to restore a cancelled shipment to, given its latest history row, or null
	 * when anything but an order cancellation wrote that row.
	 *
	 * @param array{fromCode: string|null, toCode: string, sourceExternalCode: string|null, sourceIntegrationId: int|string|null} $historyRow
	 */
	private function restorableStatus(array $historyRow): ?Status
	{
		if ($historyRow['toCode'] !== Status::Cancelled->value) {
			return null;
		}

		// Only restore what this cascade cancelled
		if ($historyRow['sourceExternalCode'] !== self::ORDER_CANCELLED_CODE || $historyRow['sourceIntegrationId'] !== null) {
			return null;
		}

		// A shipment created cancelled has no earlier status, and `fromCode` is null
		return Status::tryFrom((string) $historyRow['fromCode']);
	}

	private function statusBeforeOrderCancellation(int $shipmentId): ?Status
	{
		/** @var array{fromCode: string|null, toCode: string, sourceExternalCode: string|null, sourceIntegrationId: int|string|null}|false $latest */
		$latest = (new Query())
			->select(['fromCode', 'toCode', 'sourceExternalCode', 'sourceIntegrationId'])
			->from(Table::SHIPMENT_STATUS_HISTORY)
			->where([
				'shipmentId' => $shipmentId,
			])
			->orderBy([
				'id' => SORT_DESC,
			])
			->one();

		return $latest === false ? null : $this->restorableStatus($latest);
	}

	private function queueAutoPushes(Shipment $shipment, bool $isNew): void
	{
		if ($shipment->id === null) {
			return;
		}

		$plugin = Plugin::getInstance();
		foreach ($plugin->integrations->getAllIntegrations() as $allIntegration) {
			if (! $allIntegration instanceof Integration) {
				continue;
			}

			if ($allIntegration->id === null) {
				continue;
			}

			if (! $allIntegration->isEnabled()) {
				continue;
			}

			$provider = $allIntegration->getProvider();
			if ($provider?->supportsPush() !== true) {
				continue;
			}

			if ($isNew && ! $provider->autoPushNewShipments()) {
				continue;
			}

			if (! $isNew && ! $provider->autoPushUpdatedShipments()) {
				continue;
			}

			Craft::$app->getQueue()->push(new PushShipmentJob([
				'shipmentId' => $shipment->id,
				'integrationId' => $allIntegration->id,
			]));
		}
	}

	/**
	 * @param list<ShipmentPlan> $plans
	 * @return list<Shipment>
	 * @throws Throwable
	 */
	private function persistPlans(Order $order, array $plans): array
	{
		$orderId = $order->id;
		if ($orderId === null) {
			return [];
		}

		$currentUser = Craft::$app->getUser()->getIdentity();
		$transaction = Craft::$app->getDb()->beginTransaction();

		try {
			$saved = [];
			foreach ($plans as $plan) {
				$status = $plan->suggestedStatusHandle !== null
					? Status::from($plan->suggestedStatusHandle)
					: Status::New;

				$shipment = $this->persistSinglePlanWithReferenceRetry($orderId, $status);

				$creationHistory = new ShipmentStatusHistory();
				$creationHistory->shipmentId = (int) $shipment->id;
				$creationHistory->fromCode = null;
				$creationHistory->toCode = $status->value;
				$creationHistory->userId = $currentUser?->id;
				if (! $creationHistory->save()) {
					$errors = $creationHistory->getFirstErrors();
					throw new Exception(Craft::t(Plugin::HANDLE, 'error.couldNotSaveShipmentCreationHistory', [
						'errors' => implode(', ', $errors),
					]));
				}

				foreach ($plan->lineItemQtys as $lineItemId => $qty) {
					if ($qty <= 0) {
						continue;
					}

					$lineItemRecord = new ShipmentLineItemRecord();
					$lineItemRecord->shipmentId = (int) $shipment->id;
					$lineItemRecord->lineItemId = $lineItemId;
					$lineItemRecord->qty = $qty;
					$lineItemRecord->lineItemData = $plan->lineItemData[$lineItemId] ?? null;
					if (! $lineItemRecord->save()) {
						$errors = $lineItemRecord->getFirstErrors();
						throw new Exception(Craft::t(Plugin::HANDLE, 'error.couldNotSaveShipmentLineItem', [
							'errors' => implode(', ', $errors),
						]));
					}
				}

				$statusChangedEvent = new ShipmentStatusChangedEvent();
				$statusChangedEvent->shipment = $shipment;
				$statusChangedEvent->fromCode = null;
				$statusChangedEvent->toCode = $status;
				$statusChangedEvent->history = $creationHistory;
				$statusChangedEvent->user = $currentUser;
				$this->trigger(self::EVENT_SHIPMENT_STATUS_CHANGED, $statusChangedEvent);

				$saved[] = $shipment;
			}

			// Recompute the under-allocation flag, since each shipment save ran before its line items existed
			Plugin::getInstance()->getTrackedOrders()->recomputeUnderAllocation($order);

			$transaction->commit();
		} catch (Throwable $throwable) {
			$transaction->rollBack();
			throw $throwable;
		}

		return $saved;
	}

	/**
	 * Saves one shipment, retrying reference allocation on collision.
	 *
	 * @throws DuplicateShipmentReferenceException if the retries also collide
	 */
	private function persistSinglePlanWithReferenceRetry(int $orderId, Status $status): Shipment
	{
		$attempts = 0;
		while (true) {
			$attempts++;
			$shipment = new Shipment();
			$shipment->orderId = $orderId;
			$shipment->status = $status->value;

			try {
				if (! Craft::$app->getElements()->saveElement($shipment)) {
					$errors = $shipment->getFirstErrors();
					throw new Exception(Craft::t(Plugin::HANDLE, 'error.couldNotSaveShipment', [
						'errors' => implode(', ', $errors),
					]));
				}

				return $shipment;
			} catch (DuplicateShipmentReferenceException $duplicate) {
				if ($attempts >= 3) {
					throw $duplicate;
				}
			}
		}
	}
}
