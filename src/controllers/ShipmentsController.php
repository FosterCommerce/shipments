<?php

declare(strict_types=1);

namespace fostercommerce\shipments\controllers;

use Craft;
use craft\commerce\elements\Order;
use craft\commerce\models\Email as CommerceEmail;
use craft\commerce\models\OrderStatus;
use craft\commerce\Plugin as Commerce;
use craft\elements\Address;
use craft\helpers\DateTimeHelper;
use craft\helpers\Json;
use craft\helpers\MoneyHelper;
use craft\web\Controller;
use fostercommerce\shipments\base\ControllerBodyParamsTrait;
use fostercommerce\shipments\base\DeliveryProviderInterface;
use fostercommerce\shipments\base\ProviderInterface;
use fostercommerce\shipments\elements\Shipment;
use fostercommerce\shipments\enums\Status;
use fostercommerce\shipments\errors\AllocationMismatchException;
use fostercommerce\shipments\errors\AllocationOverflowException;
use fostercommerce\shipments\errors\OrderLockedException;
use fostercommerce\shipments\errors\OrderNotCompletedException;
use fostercommerce\shipments\models\Delivery;
use fostercommerce\shipments\models\Email;
use fostercommerce\shipments\models\Integration;
use fostercommerce\shipments\models\ShippingQuote;
use fostercommerce\shipments\Plugin;
use fostercommerce\shipments\queue\jobs\PushShipmentJob;
use fostercommerce\shipments\web\assets\cp\ShipmentsCpAsset;
use Money\Money;
use Throwable;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * CP actions for the shipment edit page + the order-tab create/remove/rebuild flow.
 */
class ShipmentsController extends Controller
{
	use ControllerBodyParamsTrait;

	/**
	 * @throws NotFoundHttpException
	 */
	public function actionEdit(int $id, ?Shipment $shipment = null): Response
	{
		$this->requirePermission(Plugin::PERMISSION_VIEW);

		$plugin = Plugin::getInstance();

		if (! $shipment instanceof Shipment) {
			$loaded = $plugin->shipments->findById($id, includeTrashed: true);
			if (! $loaded instanceof Shipment) {
				throw new NotFoundHttpException(Craft::t(Plugin::HANDLE, 'error.shipmentNotFound'));
			}

			$shipment = $loaded;
		}

		$order = $plugin->shipments->loadOrder($shipment->orderId);
		if ($order === null) {
			throw new NotFoundHttpException(Craft::t(Plugin::HANDLE, 'error.orderNotFound'));
		}

		$integrations = $plugin->integrations->getAllIntegrations();
		$pushableIntegrations = [];
		foreach ($integrations as $integration) {
			$provider = $integration->getProvider();
			if ($integration->isEnabled() && $integration->id !== null && $provider?->supportsPush()) {
				$pushableIntegrations[] = $integration;
			}
		}

		$statusHistory = $shipment->id !== null
			? $plugin->shipmentStatusHistories->getForShipmentId($shipment->id)
			: [];

		$this->view->registerAssetBundle(ShipmentsCpAsset::class);

		return $this->renderTemplate(Plugin::HANDLE . '/_cp/shipment/edit', [
			'shipment' => $shipment,
			'order' => $order,
			'statusOptions' => Status::labelMap(),
			'emailingStatuses' => $this->emailingStatuses($plugin),
			'integrations' => $integrations,
			'pushableIntegrations' => $pushableIntegrations,
			'statusHistory' => $statusHistory,
			'deliveryContext' => $this->deliveryVariables($shipment, $plugin),
			'unallocatedPool' => $plugin->shipmentLineItems->remainingPoolFor($order),
			'lineItemsLockReason' => $plugin->shipments->lineItemsLockReason($shipment),
			'isSplitOrder' => $plugin->shipments->countActiveForOrder((int) $order->id) > 1,
			'deliveryAddress' => $this->addressWithFullName($order->getShippingAddress() ?? $order->getEstimatedShippingAddress()),
			'title' => Craft::t(Plugin::HANDLE, 'shipmentEdit.titleWithReference', [
				'reference' => $shipment->reference,
			]),
		]);
	}

	public function actionSaveShipDate(): ?Response
	{
		$this->requirePostRequest();
		$this->requireAcceptsJson();
		$this->requirePermission(Plugin::PERMISSION_EDIT);

		$idInput = $this->request->getRequiredBodyParam('id');
		if (! is_numeric($idInput)) {
			throw new BadRequestHttpException(Craft::t(Plugin::HANDLE, 'error.invalidShipmentId'));
		}

		$plugin = Plugin::getInstance();
		$shipment = $plugin->shipments->findById((int) $idInput, includeTrashed: true);
		if (! $shipment instanceof Shipment) {
			throw new NotFoundHttpException(Craft::t(Plugin::HANDLE, 'error.shipmentNotFound'));
		}

		if ($shipment->trashed || $shipment->getStatusEnum() === Status::Cancelled) {
			return $this->asFailure(Craft::t(Plugin::HANDLE, 'shipmentEdit.shipDateReadOnly'));
		}

		$order = $plugin->shipments->loadOrder($shipment->orderId);
		if ($order === null) {
			throw new NotFoundHttpException(Craft::t(Plugin::HANDLE, 'error.orderNotFound'));
		}

		$date = DateTimeHelper::toDateTime($this->bodyString('dateScheduledShip'), assumeSystemTimeZone: true);
		if ($date === false) {
			return $this->asFailure(Craft::t(Plugin::HANDLE, 'shipmentEdit.invalidShipDate'));
		}

		$transaction = Craft::$app->getDb()->beginTransaction();
		try {
			$shipment->dateScheduledShip = $date;
			$shipment = $plugin->shipments->saveManual($shipment);
			$response = $this->asJson([
				'deliveryHtml' => $this->view->renderTemplate(Plugin::HANDLE . '/_cp/shipment/_delivery', [
					...$this->deliveryVariables($shipment, $plugin),
					'shipment' => $shipment,
					'order' => $order,
				]),
			]);
			$transaction->commit();
			return $response;
		} catch (Throwable $throwable) {
			$transaction->rollBack();
			return $this->asFailure($throwable->getMessage());
		}
	}

	/**
	 * @throws BadRequestHttpException
	 * @throws NotFoundHttpException
	 * @throws Throwable
	 */
	public function actionSave(): ?Response
	{
		$this->requirePostRequest();
		$this->requirePermission(Plugin::PERMISSION_EDIT);

		$plugin = Plugin::getInstance();

		$idInput = $this->request->getRequiredBodyParam('id');
		if (! is_numeric($idInput)) {
			throw new BadRequestHttpException(Craft::t(Plugin::HANDLE, 'error.invalidShipmentId'));
		}

		$shipmentId = (int) $idInput;
		$shipment = $plugin->shipments->findById($shipmentId, includeTrashed: true);
		if (! $shipment instanceof Shipment) {
			throw new NotFoundHttpException(Craft::t(Plugin::HANDLE, 'error.shipmentNotFound'));
		}

		$order = $plugin->shipments->loadOrder($shipment->orderId);
		if ($order === null) {
			throw new NotFoundHttpException(Craft::t(Plugin::HANDLE, 'error.orderNotFound'));
		}

		// Reject bad input before quantities save, so a rejected request leaves them unchanged
		$hasTrackingFields = $this->request->getBodyParam('carrier') !== null;
		$transitDays = $this->bodyString('transitDays');
		$parsedTransitDays = $transitDays === null ? null : filter_var($transitDays, FILTER_VALIDATE_INT, [
			'options' => [
				'min_range' => 0,
			],
		]);
		if ($hasTrackingFields && $parsedTransitDays === false) {
			throw new BadRequestHttpException(Craft::t('shipments', 'shipmentEdit.invalidTransitDays'));
		}

		$integrationReferences = $this->parseIntegrationReferences();

		// Save quantities first, since saving them reloads the shipment
		// Outside the outer transaction, so the allocation lock stays held until they commit
		$changedLineItemQtys = $this->changedLineItemQtys($shipment);
		if ($changedLineItemQtys !== null) {
			$lineItemsError = $this->lineItemsEditError($shipment, $changedLineItemQtys, $plugin);
			if ($lineItemsError === null) {
				try {
					$shipment = $plugin->shipments->saveLineItems($shipment, $changedLineItemQtys, Craft::$app->getUser()->getIdentity());
				} catch (AllocationOverflowException) {
					$lineItemsError = Craft::t(Plugin::HANDLE, 'error.quantitiesOverAllocate');
				} catch (Throwable $throwable) {
					$lineItemsError = $throwable->getMessage();
				}
			}

			if ($lineItemsError !== null) {
				Craft::$app->getSession()->setError($lineItemsError);
				Craft::$app->getUrlManager()->setRouteParams([
					'shipment' => $shipment,
					'id' => $shipmentId,
				]);
				return null;
			}
		}

		// The tracking fields render only without a carrier label, whose tracking the shipment keeps
		if ($hasTrackingFields) {
			$shipment->trackingNumber = $this->bodyString('trackingNumber');
			$shipment->trackingUrl = $this->bodyString('trackingUrl');
			$shipment->transitDays = $parsedTransitDays;
			$shipment->carrier = $this->bodyString('carrier');
			$shipment->service = $this->bodyString('service');
		}

		$shipment->fulfillmentNotes = $this->bodyString('fulfillmentNotes');
		$shipment->shippingNotes = $this->bodyString('shippingNotes');
		$shipment->setFieldValuesFromRequest('fields');

		$statusInput = $this->bodyString('status') ?? '';
		$target = $statusInput !== '' ? Status::tryFrom($statusInput) : null;
		$willTransition = $target instanceof Status && $statusInput !== $shipment->status;
		$outerTransaction = Craft::$app->getDb()->beginTransaction();

		try {
			$saved = $plugin->shipments->saveManual($shipment, ! $willTransition);
			$plugin->integrationReferences->saveReferencesForShipment($saved, $integrationReferences);
			$outerTransaction->commit();
		} catch (Throwable $throwable) {
			$outerTransaction->rollBack();
			Craft::$app->getSession()->setError($throwable->getMessage());
			Craft::$app->getUrlManager()->setRouteParams([
				'shipment' => $shipment,
				'id' => $shipmentId,
			]);
			return null;
		}

		$user = Craft::$app->getUser()->getIdentity();
		$statusMessage = $this->bodyString('statusMessage');

		if ($target instanceof Status && $statusInput !== $saved->status) {
			$this->requirePermission(Plugin::PERMISSION_TRANSITION);

			try {
				$transitioned = $plugin->shipments->applyTransition(
					$saved,
					$target,
					$user,
					$statusMessage,
					suppressEmails: (bool) $this->request->getBodyParam('suppressEmails', false),
				);
				if ($transitioned instanceof Shipment) {
					$saved = $transitioned;
				}
			} catch (Throwable $throwable) {
				Craft::$app->getSession()->setError($throwable->getMessage());
				return null;
			}
		}

		Craft::$app->getSession()->setNotice($this->savedNotice($order, $plugin));
		return $this->redirectToPostedUrl($saved);
	}

	/**
	 * Soft-deletes a shipment.
	 *
	 * JSON callers get a `{success}` payload; form-POST callers get a flash notice and posted-url redirect.
	 *
	 * @throws BadRequestHttpException
	 */
	public function actionDelete(): ?Response
	{
		$this->requirePostRequest();
		$this->requirePermission(Plugin::PERMISSION_DELETE);

		$plugin = Plugin::getInstance();

		$idInput = $this->request->getRequiredBodyParam('id');
		if (! is_numeric($idInput)) {
			throw new BadRequestHttpException(Craft::t(Plugin::HANDLE, 'error.invalidShipmentId'));
		}

		try {
			$deleted = $plugin->shipments->softDeleteById((int) $idInput);
		} catch (OrderLockedException $orderLockedException) {
			return $this->asFailure($orderLockedException->getMessage());
		}

		if ($this->request->getAcceptsJson()) {
			if (! $deleted) {
				return $this->asJson([
					'success' => false,
					'error' => Craft::t(Plugin::HANDLE, 'error.shipmentNotDeleted'),
				]);
			}

			return $this->asJson([
				'success' => true,
			]);
		}

		if (! $deleted) {
			Craft::$app->getSession()->setError(Craft::t(Plugin::HANDLE, 'error.shipmentNotDeleted'));
			return null;
		}

		Craft::$app->getSession()->setNotice(Craft::t(Plugin::HANDLE, 'shipmentEdit.deleted'));
		return $this->redirectToPostedUrl();
	}

	/**
	 * @throws BadRequestHttpException
	 * @throws NotFoundHttpException
	 */
	public function actionRebuild(): Response
	{
		$this->requirePostRequest();
		$this->requirePermission(Plugin::PERMISSION_EDIT);

		$plugin = Plugin::getInstance();

		$orderIdInput = $this->request->getRequiredBodyParam('orderId');
		if (! is_numeric($orderIdInput)) {
			throw new BadRequestHttpException(Craft::t(Plugin::HANDLE, 'error.invalidOrderId'));
		}

		$orderId = (int) $orderIdInput;
		$order = $plugin->shipments->loadOrder($orderId);
		if ($order === null) {
			throw new NotFoundHttpException(Craft::t(Plugin::HANDLE, 'error.orderNotFound'));
		}

		if (! $order->isCompleted) {
			Craft::$app->getSession()->setError(Craft::t(Plugin::HANDLE, 'error.shipmentsCompletedOnly'));
			return $this->redirectToPostedUrl();
		}

		$plugin->shipments->createFor($order);

		Craft::$app->getSession()->setNotice(Craft::t(Plugin::HANDLE, 'shipmentEdit.rebuilt'));
		return $this->redirectToPostedUrl();
	}

	/**
	 * Queues a {@see PushShipmentJob} for one shipment and one integration.
	 *
	 * Push outcome lands on the shipment's `dateLastPushAttempt` / `lastPushAttemptError` once the queue runs.
	 *
	 * @throws BadRequestHttpException
	 * @throws NotFoundHttpException
	 */
	public function actionPush(): ?Response
	{
		$this->requirePostRequest();
		$this->requirePermission(Plugin::PERMISSION_PUSH);

		$plugin = Plugin::getInstance();

		$shipmentIdInput = $this->request->getRequiredBodyParam('id');
		if (! is_numeric($shipmentIdInput)) {
			throw new BadRequestHttpException(Craft::t(Plugin::HANDLE, 'error.invalidShipmentId'));
		}

		$shipment = $plugin->shipments->findById((int) $shipmentIdInput);
		if (! $shipment instanceof Shipment) {
			throw new NotFoundHttpException(Craft::t(Plugin::HANDLE, 'error.shipmentNotFound'));
		}

		$integrationIdInput = $this->request->getRequiredBodyParam('integrationId');
		if (! is_numeric($integrationIdInput)) {
			throw new BadRequestHttpException(Craft::t(Plugin::HANDLE, 'error.invalidIntegrationId'));
		}

		$integration = $plugin->integrations->getIntegrationById((int) $integrationIdInput);
		if (! $integration instanceof Integration) {
			throw new NotFoundHttpException(Craft::t(Plugin::HANDLE, 'error.integrationNotFound'));
		}

		if (! $integration->isEnabled()) {
			$message = Craft::t(Plugin::HANDLE, 'error.integrationDisabled', [
				'name' => $integration->name ?? '',
			]);
			return $this->asFailure($message);
		}

		$provider = $integration->getProvider();
		if ($provider?->supportsPush() !== true) {
			$message = Craft::t(Plugin::HANDLE, 'error.integrationPushUnsupported', [
				'name' => $integration->name ?? '',
			]);
			return $this->asFailure($message);
		}

		Craft::$app->getQueue()->push(new PushShipmentJob([
			'shipmentId' => $shipment->id,
			'integrationId' => $integration->id,
		]));

		$message = Craft::t(Plugin::HANDLE, 'shipmentEdit.pushToQueued', [
			'name' => $integration->name ?? '',
		]);
		return $this->asSuccess($message);
	}

	/**
	 * Creates shipments for an order from staging-group POST rows:
	 * `groups[<groupId>][<lineItemId>] = qty`.
	 *
	 * @throws BadRequestHttpException
	 * @throws NotFoundHttpException
	 * @throws Throwable
	 */
	public function actionCreateShipment(): ?Response
	{
		$this->requirePostRequest();
		$this->requirePermission(Plugin::PERMISSION_EDIT);

		$plugin = Plugin::getInstance();

		$orderIdInput = $this->request->getRequiredBodyParam('orderId');
		if (! is_numeric($orderIdInput)) {
			throw new BadRequestHttpException(Craft::t(Plugin::HANDLE, 'error.invalidOrderId'));
		}

		$order = $plugin->shipments->loadOrder((int) $orderIdInput);
		if ($order === null) {
			throw new NotFoundHttpException(Craft::t(Plugin::HANDLE, 'error.orderNotFound'));
		}

		if (! $order->isCompleted) {
			return $this->asFailure(Craft::t(Plugin::HANDLE, 'error.shipmentsCompletedOnly'));
		}

		$postedGroups = $this->request->getBodyParam('groups', []);
		[$sanitizedGroups, $targetShipmentIds] = $this->sanitizeStagingGroups(is_array($postedGroups) ? $postedGroups : []);

		if ($sanitizedGroups === []) {
			return $this->asFailure(Craft::t(Plugin::HANDLE, 'error.allocateAtLeastOneLineItem'));
		}

		try {
			$createdShipments = $plugin->shipments->createFromStagingPost($order, $sanitizedGroups, $targetShipmentIds);
		} catch (OrderNotCompletedException) {
			return $this->asFailure(Craft::t(Plugin::HANDLE, 'error.shipmentsCompletedOnly'));
		} catch (AllocationMismatchException $allocationMismatchException) {
			Craft::error(
				'Shipment allocation rejected for order ' . $allocationMismatchException->orderId . '. Pool mismatch: ' . Json::encode($allocationMismatchException->mismatches),
				Plugin::HANDLE,
			);
			$errorMessage = $allocationMismatchException->submittedOutsidePool
				? Craft::t(Plugin::HANDLE, 'error.shipmentAllocationStale')
				: Craft::t(Plugin::HANDLE, 'error.shipmentAllocationsOver');
			return $this->asFailure($errorMessage);
		} catch (Throwable $throwable) {
			return $this->asFailure($throwable->getMessage());
		}

		$createdCount = count($createdShipments);
		$message = $createdCount === 0
			? Craft::t(Plugin::HANDLE, 'orderTab.staging.saved')
			: ($createdCount === 1
			? Craft::t(Plugin::HANDLE, 'shipmentEdit.created')
			: Craft::t(Plugin::HANDLE, 'shipmentEdit.shipmentsCreatedCount', [
				'count' => $createdCount,
			]));
		return $this->asSuccess($message);
	}

	/**
	 * Statuses whose change sends an email, so the page shows Suppress emails only for them.
	 *
	 * @return list<string>
	 */
	private function emailingStatuses(Plugin $plugin): array
	{
		/** @var Commerce $commerce */
		$commerce = Commerce::getInstance();
		$advancedOrderStatus = $commerce->getOrderStatuses()->getOrderStatusByHandle((string) $plugin->getSettings()->autoAdvanceOrderStatusHandle);
		$orderStatusSendsEmail = $advancedOrderStatus instanceof OrderStatus
			&& collect($advancedOrderStatus->getEmails())->contains(static fn (CommerceEmail $commerceEmail): bool => $commerceEmail->enabled);

		$emailingStatuses = array_filter(Status::cases(), static fn (Status $status): bool => ($status->advancesOrder() && $orderStatusSendsEmail)
			|| collect($plugin->transitionEmails->findForTransition($status))->contains(static fn (Email $email): bool => $email->enabled));

		return array_values(array_map(static fn (Status $status): string => $status->value, $emailingStatuses));
	}

	/**
	 * Print the whole full name, since the address format leaves out a middle name.
	 */
	private function addressWithFullName(?Address $address): ?Address
	{
		if (! $address instanceof Address) {
			return null;
		}

		$displayAddress = clone $address;
		$displayAddress->firstName = $address->fullName;
		$displayAddress->lastName = null;

		return $displayAddress;
	}

	private function savedNotice(Order $order, Plugin $plugin): string
	{
		$missingQtys = $plugin->trackedOrders->isOrderStatusIgnored($order)
			? []
			: $plugin->shipmentLineItems->getMissingCoverageFor($order);

		if ($missingQtys === []) {
			return Craft::t(Plugin::HANDLE, 'shipmentEdit.saved');
		}

		$missingItems = [];
		foreach ($order->getLineItems() as $lineItem) {
			if (isset($missingQtys[$lineItem->id])) {
				$missingItems[] = "{$missingQtys[$lineItem->id]} {$lineItem->sku}";
			}
		}

		return Craft::t(Plugin::HANDLE, 'shipmentEdit.savedWithUnallocated', [
			'items' => implode(', ', $missingItems),
		]);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function deliveryVariables(Shipment $shipment, Plugin $plugin): array
	{
		$quotes = collect($plugin->shipping->getQuotes($shipment))
			->filter(static fn (ShippingQuote $quote): bool => $plugin->deliveries->getAvailableIntegrations($quote) !== [])
			->values()->all();
		$selectedQuote = collect($quotes)->firstWhere('handle', $shipment->shippingMethodHandle);
		$deliveries = $plugin->deliveries->getForShipment((int) $shipment->id);
		$activeDelivery = collect($deliveries)->first(static fn (Delivery $delivery): bool => $delivery->getIsActive());
		$stale = $selectedQuote instanceof ShippingQuote && (
			$selectedQuote->getIsExpired()
			|| $selectedQuote->fingerprint !== $plugin->shipping->fingerprint($shipment)
		);

		return [
			'hasDeliveryProviders' => $plugin->integrations->getAllIntegrations()->contains(
				static fn (Integration $integration): bool => $integration->isEnabled() && $integration->getProvider() instanceof DeliveryProviderInterface,
			),
			'quotes' => $quotes,
			'customerChosenQuoteHandles' => collect($plugin->shipping->getCustomerChosenQuotes($shipment, $quotes))
				->pluck('handle')
				->all(),
			'providerNames' => $plugin->integrations->getAllIntegrations()->pluck('name', 'uid')->all(),
			'carrierNames' => $plugin->integrations->getAllIntegrations()->mapWithKeys(static function (Integration $integration): array {
				$provider = $integration->getProvider();

				return [
					$integration->uid => $provider instanceof ProviderInterface ? $provider::displayName() : $integration->name,
				];
			})->all(),
			'quoteCosts' => collect($quotes)->mapWithKeys(static function (ShippingQuote $quote) use ($plugin, $shipment): array {
				$price = $plugin->shipping->getQuotePrice($shipment, $quote);

				return [
					$quote->handle => $price instanceof Money ? MoneyHelper::toString($price) : null,
				];
			})->all(),
			'selectedQuote' => $selectedQuote,
			'staleQuote' => $stale,
			'shipDateInPast' => $plugin->shipping->isShipDateInPast($shipment),
			'integrations' => $selectedQuote instanceof ShippingQuote ? $plugin->deliveries->getAvailableIntegrations($selectedQuote) : [],
			'deliveries' => $deliveries,
			'activeDelivery' => $activeDelivery,
			'reportedDeliveries' => array_values(array_filter($deliveries, static fn (Delivery $delivery): bool => $delivery->getIsActive() && $delivery->getIsReported())),
		];
	}

	/**
	 * Structural narrowing of the raw `groups[...]` POST. Policy lives in the service.
	 *
	 * @param array<mixed, mixed> $postedGroups
	 * @return array{list<array<int, int>>, list<?int>} each group's line item quantities, then the existing shipment each one adds to, if any
	 */
	private function sanitizeStagingGroups(array $postedGroups): array
	{
		$sanitized = [];
		$targetShipmentIds = [];
		foreach ($postedGroups as $postedGroup) {
			if (! is_array($postedGroup)) {
				continue;
			}

			$targetShipmentId = is_numeric($postedGroup['shipmentId'] ?? null) ? (int) $postedGroup['shipmentId'] : null;

			$cleanGroup = [];
			foreach ($postedGroup as $lineItemId => $qty) {
				if (! is_numeric($lineItemId)) {
					continue;
				}

				if (! is_numeric($qty)) {
					continue;
				}

				$lineItemId = (int) $lineItemId;
				$qty = (int) $qty;
				if ($qty <= 0) {
					continue;
				}

				$cleanGroup[$lineItemId] = ($cleanGroup[$lineItemId] ?? 0) + $qty;
			}

			if ($cleanGroup !== []) {
				$sanitized[] = $cleanGroup;
				$targetShipmentIds[] = $targetShipmentId;
			}
		}

		return [$sanitized, $targetShipmentIds];
	}

	/**
	 * @param array<int, int> $lineItemQtys
	 */
	private function lineItemsEditError(Shipment $shipment, array $lineItemQtys, Plugin $plugin): ?string
	{
		// A trashed shipment's line items don't count toward allocation
		if ($shipment->trashed) {
			return Craft::t(Plugin::HANDLE, 'shipmentEdit.lineItems.trashedReadOnly');
		}

		$lineItemsLockReason = $plugin->shipments->lineItemsLockReason($shipment);
		if ($lineItemsLockReason !== null) {
			return $lineItemsLockReason;
		}

		if ($lineItemQtys === []) {
			return Craft::t(Plugin::HANDLE, 'shipmentEdit.lineItems.mustKeepOne');
		}

		return null;
	}

	/**
	 * @return array<int, int>|null lineItemId => qty when the posted quantities differ from the saved ones
	 */
	private function changedLineItemQtys(Shipment $shipment): ?array
	{
		$postedLineItems = $this->request->getBodyParam('lineItems');
		if (! is_array($postedLineItems)) {
			return null;
		}

		$savedLineItemQtys = [];
		foreach ($shipment->getLineItems() as $shipmentLineItem) {
			$savedLineItemQtys[(int) $shipmentLineItem->lineItemId] = (int) $shipmentLineItem->qty;
		}

		$postedLineItemQtys = $this->sanitizeLineItemQtys($postedLineItems);
		ksort($savedLineItemQtys);
		ksort($postedLineItemQtys);

		return $postedLineItemQtys === $savedLineItemQtys ? null : $postedLineItemQtys;
	}

	/**
	 * Structural narrowing of the raw `lineItems[<lineItemId>] = qty` POST.
	 *
	 * A qty of 0 or less is dropped, which the service reads as "remove this line item".
	 *
	 * @param array<mixed, mixed> $postedLineItems
	 * @return array<int, int>
	 */
	private function sanitizeLineItemQtys(array $postedLineItems): array
	{
		$sanitized = [];
		foreach ($postedLineItems as $lineItemId => $qty) {
			if (! is_numeric($lineItemId)) {
				continue;
			}

			if (! is_numeric($qty)) {
				continue;
			}

			$lineItemId = (int) $lineItemId;
			$qty = (int) $qty;
			if ($lineItemId <= 0) {
				continue;
			}

			if ($qty <= 0) {
				continue;
			}

			$sanitized[$lineItemId] = ($sanitized[$lineItemId] ?? 0) + $qty;
		}

		return $sanitized;
	}

	/**
	 * Narrow `integrationReferences[]` POST rows. Blank rows are dropped.
	 *
	 * @return list<array{id: ?int, integrationId: int, externalId: string, url: ?string}>
	 */
	private function parseIntegrationReferences(): array
	{
		$rawRows = $this->request->getBodyParam('integrationReferences', []);
		if (! is_array($rawRows)) {
			return [];
		}

		$rows = [];
		// Craft's editable table keys a saved row by its reference ID and a new row by a non-numeric key
		foreach ($rawRows as $rowKey => $rawRow) {
			if (! is_array($rawRow)) {
				continue;
			}

			$integrationIdRaw = $rawRow['integrationId'] ?? null;
			$externalIdRaw = $rawRow['externalId'] ?? null;
			if (! is_numeric($integrationIdRaw)) {
				continue;
			}

			if (! is_scalar($externalIdRaw)) {
				continue;
			}

			$integrationId = (int) $integrationIdRaw;
			$externalId = trim((string) $externalIdRaw);
			if ($integrationId <= 0) {
				continue;
			}

			if ($externalId === '') {
				continue;
			}

			$idRaw = $rowKey;
			$urlRaw = $rawRow['url'] ?? null;
			$url = is_scalar($urlRaw) && trim((string) $urlRaw) !== '' ? trim((string) $urlRaw) : null;

			$rows[] = [
				'id' => is_numeric($idRaw) ? (int) $idRaw : null,
				'integrationId' => $integrationId,
				'externalId' => $externalId,
				'url' => $url,
			];
		}

		return $rows;
	}
}
