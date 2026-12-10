<?php

declare(strict_types=1);

namespace fostercommerce\shipments\services;

use Craft;
use craft\commerce\db\Table as CommerceTable;
use craft\commerce\elements\Order;
use craft\commerce\elements\Variant;
use craft\commerce\enums\LineItemType;
use craft\commerce\models\LineItem;
use craft\commerce\models\LineItemStatus;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Json;
use craft\helpers\Typecast;
use fostercommerce\shipments\db\Table;
use fostercommerce\shipments\enums\Status;
use fostercommerce\shipments\enums\TrackedOrderShippable;
use fostercommerce\shipments\enums\TrackedOrderState;
use fostercommerce\shipments\enums\TrackedOrderUnderAllocated;
use fostercommerce\shipments\events\ResolveShippableUnitsEvent;
use fostercommerce\shipments\models\ShipmentLineItem;
use fostercommerce\shipments\Plugin;
use Throwable;
use yii\base\Component;
use yii\caching\CacheInterface;

/**
 * Quantity math for line items across an order's shipments: unallocated pool and coverage.
 */
class ShipmentLineItems extends Component
{
	public const EVENT_RESOLVE_SHIPPABLE_UNITS = 'resolveShippableUnits';

	private const ATTENTION_COUNT_CACHE_KEY = 'shipments.attentionCount';

	private const ATTENTION_COUNT_CACHE_TTL = 300;

	/**
	 * @var array<string, array<int, int>>
	 */
	private array $shippableUnitsByOrderQuantities = [];

	/**
	 * Returns the shippable unit count per line item, keyed by Commerce line item id.
	 *
	 * Defaults to cart qty; {@see ResolveShippableUnitsEvent} lets integrators override it.
	 *
	 * @return array<int, int>
	 */
	public function shippableUnitsFor(Order $order): array
	{
		$shippableUnits = [];
		foreach ($order->getLineItems() as $lineItem) {
			$lineItemId = $lineItem->id;
			if ($lineItemId === null) {
				continue;
			}

			$shippableUnits[$lineItemId] = (int) $lineItem->qty;
		}

		// Key on the quantities too, since a queue worker sees order edits
		$cacheKey = $order->id . ':' . Json::encode($shippableUnits);
		if ($order->id !== null && isset($this->shippableUnitsByOrderQuantities[$cacheKey])) {
			return $this->shippableUnitsByOrderQuantities[$cacheKey];
		}

		$event = new ResolveShippableUnitsEvent();
		$event->order = $order;
		$event->shippableUnits = $shippableUnits;
		$this->trigger(self::EVENT_RESOLVE_SHIPPABLE_UNITS, $event);

		if ($order->id !== null) {
			// memoize; the resolve event can be expensive for integrators
			$this->shippableUnitsByOrderQuantities[$cacheKey] = $event->shippableUnits;
		}

		return $event->shippableUnits;
	}

	/**
	 * Whether a line item is shipping work: shippable in Commerce, and in neither the
	 * `lineItemStatusesToIgnore` nor the `productTypesToIgnore` list.
	 */
	public function isShippingWork(LineItem $lineItem): bool
	{
		$plugin = Plugin::getInstance();
		$settings = $plugin->getSettings();

		if ($this->isIgnored($lineItem, $settings->lineItemStatusesToIgnore)) {
			return false;
		}

		try {
			if (! $lineItem->getIsShippable()) {
				return false;
			}
		} catch (Throwable) {
			// Commerce throws when a line item's purchasable has been deleted; drop the line
			// instead of failing the read for the whole order.
			return false;
		}

		return ! $this->isIgnoredProductType($lineItem, $settings->productTypesToIgnore);
	}

	/**
	 * Returns the unallocated qty per non-ignored line item, keyed by Commerce line item id.
	 *
	 * Line items matching the plugin's `lineItemStatusesToIgnore` list are omitted.
	 *
	 * @return array<int, int>
	 */
	public function remainingPoolFor(Order $order): array
	{
		$shippableUnits = $this->shippableUnitsFor($order);

		$pool = [];
		foreach ($order->getLineItems() as $lineItem) {
			if (! $this->isShippingWork($lineItem)) {
				continue;
			}

			$lineItemId = $lineItem->id;
			if ($lineItemId === null) {
				continue;
			}

			$pool[$lineItemId] = $shippableUnits[$lineItemId];
		}

		if ($pool === [] || $order->id === null) {
			return $pool;
		}

		$alreadyAllocated = $this->allocatedQtysFor($order->id);
		foreach ($alreadyAllocated as $lineItemId => $allocatedQty) {
			if (! array_key_exists($lineItemId, $pool)) {
				continue;
			}

			$pool[$lineItemId] = max(0, $pool[$lineItemId] - $allocatedQty);
		}

		foreach (Plugin::getInstance()->trackedOrders->ignoredQtysFor($order->id) as $lineItemId => $ignoredQty) {
			if (array_key_exists($lineItemId, $pool)) {
				$pool[$lineItemId] = max(0, $pool[$lineItemId] - $ignoredQty);
			}
		}

		return $pool;
	}

	/**
	 * Returns qty allocated to non-trashed shipments on the order, keyed by line item id.
	 *
	 * @return array<int, int>
	 */
	public function allocatedQtysFor(int $orderId): array
	{
		/** @var list<array{lineItemId: int|string, qtyTotal: int|string|null}> $rows */
		$rows = (new Query())
			->select([
				'[[sli.lineItemId]]',
				'qtyTotal' => 'SUM([[sli.qty]])',
			])
			->from([
				'sli' => Table::SHIPMENT_LINE_ITEMS,
			])
			->innerJoin([
				's' => Table::SHIPMENTS,
			], '[[s.id]] = [[sli.shipmentId]]')
			->innerJoin([
				'e' => CraftTable::ELEMENTS,
			], '[[e.id]] = [[s.id]]')
			->where([
				'[[s.orderId]]' => $orderId,
				'[[e.dateDeleted]]' => null,
			])
			->andWhere(['!=', '[[s.status]]', Status::Cancelled->value])
			->groupBy(['[[sli.lineItemId]]'])
			->all();

		$allocated = [];
		foreach ($rows as $row) {
			$allocated[(int) $row['lineItemId']] = (int) $row['qtyTotal'];
		}

		return $allocated;
	}

	/**
	 * Returns whether the order's remaining pool still has any unallocated qty.
	 */
	public function isOrderUnderAllocated(Order $order): bool
	{
		foreach ($this->remainingPoolFor($order) as $remaining) {
			if ($remaining > 0) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns the `lineItemId => qty missing` map for the order.
	 *
	 * @return array<int, int>
	 */
	public function getMissingCoverageFor(Order $order): array
	{
		$missing = [];
		foreach ($this->remainingPoolFor($order) as $lineItemId => $remaining) {
			if ($remaining > 0) {
				$missing[$lineItemId] = $remaining;
			}
		}

		return $missing;
	}

	/**
	 * Returns ids of tracked, shippable orders flagged under-allocated.
	 *
	 * Reads the cached verdict on `shipments_tracked_orders.underAllocated`, kept fresh by `TrackedOrders::recomputeUnderAllocation`.
	 *
	 * @return list<int>
	 */
	public function findUnderAllocatedOrderIds(): array
	{
		$rawIds = (new Query())
			->select(['trackedOrders.orderId'])
			->from([
				'trackedOrders' => Table::TRACKED_ORDERS,
			])
			->innerJoin([
				'orders' => CommerceTable::ORDERS,
			], '[[orders.id]] = [[trackedOrders.orderId]]')
			->innerJoin([
				'orderStatuses' => CommerceTable::ORDERSTATUSES,
			], '[[orderStatuses.id]] = [[orders.orderStatusId]]')
			->where([
				'trackedOrders.state' => TrackedOrderState::Active->value,
				'trackedOrders.shippable' => TrackedOrderShippable::Yes->value,
				'trackedOrders.underAllocated' => TrackedOrderUnderAllocated::Yes->value,
			])
			// Leave out ignored statuses, since an order in one before it joined the list keeps an active row
			->andWhere(['not in', 'orderStatuses.handle', Plugin::getInstance()->getSettings()->orderStatusesToIgnore])
			->column();

		$orderIds = [];
		foreach ($rawIds as $rawId) {
			if (is_numeric($rawId)) {
				$orderIds[] = (int) $rawId;
			}
		}

		return $orderIds;
	}

	/**
	 * Returns the overflow (`lineItemId => amount over`) if the shipment's persisted allocation
	 * were counted against the order's pool, empty when none. Gates restore.
	 *
	 * @return array<int, int>
	 */
	public function overflowIfCounted(int $shipmentId, Order $order): array
	{
		if ($order->id === null) {
			return [];
		}

		$shipmentLineItems = $this->findForShipmentId($shipmentId);
		if ($shipmentLineItems === []) {
			return [];
		}

		if ($this->isCancelled($shipmentId)) {
			return [];
		}

		$orderedQtys = $this->shippableUnitsFor($order);

		$otherAllocations = $this->allocatedQtysFor($order->id);

		$overflow = [];
		foreach ($shipmentLineItems as $shipmentLineItem) {
			$lineItemId = (int) $shipmentLineItem->lineItemId;
			$candidateTotal = ($otherAllocations[$lineItemId] ?? 0) + (int) $shipmentLineItem->qty;
			$ordered = $orderedQtys[$lineItemId] ?? 0;
			if ($candidateTotal > $ordered) {
				$overflow[$lineItemId] = $candidateTotal - $ordered;
			}
		}

		return $overflow;
	}

	/**
	 * Returns the overflow (`lineItemId => amount over`) if the proposed quantities replaced the
	 * shipment's current allocation, empty when none.
	 *
	 * The shipment's own current allocation is excluded so keeping or lowering a qty never reads as overflow.
	 *
	 * @param array<int, int> $proposedQtys lineItemId => qty
	 * @return array<int, int>
	 */
	public function overflowForProposedAllocation(int $shipmentId, Order $order, array $proposedQtys): array
	{
		if ($order->id === null) {
			return [];
		}

		if ($this->isCancelled($shipmentId)) {
			return [];
		}

		$orderedQtys = $this->shippableUnitsFor($order);

		$otherAllocations = $this->allocatedQtysFor($order->id);
		foreach ($this->findForShipmentId($shipmentId) as $shipmentLineItem) {
			$lineItemId = (int) $shipmentLineItem->lineItemId;
			$otherAllocations[$lineItemId] = ($otherAllocations[$lineItemId] ?? 0) - (int) $shipmentLineItem->qty;
		}

		$overflow = [];
		foreach ($proposedQtys as $lineItemId => $qty) {
			$lineItemId = (int) $lineItemId;
			$qty = (int) $qty;
			if ($qty <= 0) {
				continue;
			}

			$candidateTotal = max(0, $otherAllocations[$lineItemId] ?? 0) + $qty;
			$ordered = $orderedQtys[$lineItemId] ?? 0;
			if ($candidateTotal > $ordered) {
				$overflow[$lineItemId] = $candidateTotal - $ordered;
			}
		}

		return $overflow;
	}

	/**
	 * @return list<ShipmentLineItem>
	 */
	public function findForShipmentId(int $shipmentId): array
	{
		return $this->findForShipmentIds([$shipmentId])[$shipmentId] ?? [];
	}

	/**
	 * Batch-fetch line items for many shipments in a single query, keyed by shipmentId.
	 *
	 * @param list<int> $shipmentIds
	 * @return array<int, list<ShipmentLineItem>>
	 */
	public function findForShipmentIds(array $shipmentIds): array
	{
		if ($shipmentIds === []) {
			return [];
		}

		/** @var list<array<string, mixed>> $rows */
		$rows = (new Query())
			->from(Table::SHIPMENT_LINE_ITEMS)
			->where([
				'shipmentId' => $shipmentIds,
			])
			->orderBy([
				// We have a unique constraint on shipmentId + lineItemId, and mysql chooses that index for sorting,
				// which causes a filesort when sorting by any other column, so we sort by the actual Commerce lineItemId
				// to prevent unoptimal sorts.
				'lineItemId' => SORT_ASC,
			])
			->all();

		$byShipmentId = array_fill_keys($shipmentIds, []);
		foreach ($rows as $row) {
			$shipmentIdRaw = $row['shipmentId'] ?? null;
			if (! is_numeric($shipmentIdRaw)) {
				continue;
			}

			if (is_string($row['lineItemData'] ?? null)) {
				$row['lineItemData'] = Json::decodeIfJson($row['lineItemData']);
			}

			Typecast::properties(ShipmentLineItem::class, $row);
			$byShipmentId[(int) $shipmentIdRaw][] = new ShipmentLineItem($row);
		}

		return $byShipmentId;
	}

	/**
	 * Returns the cached count of under-allocated tracked orders for the Attention-needed badge.
	 */
	public function getCachedAttentionCount(): int
	{
		$cache = Craft::$app->getCache();
		/** @var CacheInterface $cache */
		$cached = $cache->get(self::ATTENTION_COUNT_CACHE_KEY);
		if (is_int($cached)) {
			return $cached;
		}

		$total = count($this->findUnderAllocatedOrderIds());
		$cache->set(self::ATTENTION_COUNT_CACHE_KEY, $total, self::ATTENTION_COUNT_CACHE_TTL);

		return $total;
	}

	public function invalidateAttentionCount(): void
	{
		$cache = Craft::$app->getCache();
		/** @var CacheInterface $cache */
		$cache->delete(self::ATTENTION_COUNT_CACHE_KEY);
	}

	private function isCancelled(int $shipmentId): bool
	{
		return (new Query())
			->from(Table::SHIPMENTS)
			->where([
				'id' => $shipmentId,
				'status' => Status::Cancelled->value,
			])
			->exists();
	}

	/**
	 * @param list<string> $ignoredStatuses
	 */
	private function isIgnored(LineItem $lineItem, array $ignoredStatuses): bool
	{
		if ($ignoredStatuses === []) {
			return false;
		}

		$status = $lineItem->getLineItemStatus();
		if (! $status instanceof LineItemStatus) {
			return false;
		}

		return in_array($status->handle, $ignoredStatuses, true);
	}

	/**
	 * @param list<string> $ignoredProductTypes
	 */
	private function isIgnoredProductType(LineItem $lineItem, array $ignoredProductTypes): bool
	{
		// `getPurchasable()` throws on a custom line item, which has no product type either way.
		if ($ignoredProductTypes === [] || $lineItem->type !== LineItemType::Purchasable) {
			return false;
		}

		$purchasable = $lineItem->getPurchasable();
		if (! $purchasable instanceof Variant) {
			return false;
		}

		return in_array($purchasable->getProductTypeHandle(), $ignoredProductTypes, true);
	}
}
