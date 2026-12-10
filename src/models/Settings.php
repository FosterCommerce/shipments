<?php

declare(strict_types=1);

namespace fostercommerce\shipments\models;

use Craft;
use craft\base\Model;
use craft\commerce\Plugin as Commerce;
use fostercommerce\shipments\enums\Status;
use fostercommerce\shipments\Plugin;

class Settings extends Model
{
	public const QTY_SPLIT_MODE_SPLIT = 'split';

	public const QTY_SPLIT_MODE_ATOMIC = 'atomic';

	public const GROUPING_SOURCE_NONE = 'none';

	public const GROUPING_MODE_TOGETHER = 'together';

	public const GROUPING_MODE_PER_ITEM = 'per-item';

	public const INVENTORY_BUCKET_IN_STOCK = 'inStock';

	public const INVENTORY_BUCKET_BACKORDER = 'backorder';

	/**
	 * Excludes New, which stays editable, and Cancelled, which covers no units.
	 */
	public const ORDER_LOCKING_STATUSES = [
		Status::InProgress->value,
		Status::OnHold->value,
		Status::Fulfilled->value,
		Status::Shipped->value,
	];

	/**
	 * Locks once units are packed, so staff can still change a shipment while it's being worked.
	 */
	public const DEFAULT_ORDER_LOCKING_STATUSES = [
		Status::Fulfilled->value,
		Status::Shipped->value,
	];

	public bool $autoCreateOnComplete = false;

	public string $deliveryDocumentVolumeUid = '';

	/**
	 * Commerce line-item status handles that the plugin skips entirely: they're excluded
	 * from the rules engine and don't count as unallocated.
	 *
	 * @var list<string>
	 */
	public array $lineItemStatusesToIgnore = [];

	/**
	 * Order-status handles whose shipments are cancelled when an order enters one. Moving the
	 * order back out restores each shipment to the status it held before.
	 *
	 * @var list<string>
	 */
	public array $orderStatusesToCancelShipments = [];

	/**
	 * Order-status handles that mean the order has no units left to ship (e.g. `cancelled`, `refunded`).
	 * Orders entering one leave the plugin's active fulfillment scope and can't be re-tracked
	 * while there.
	 *
	 * @var list<string>
	 */
	public array $orderStatusesToIgnore = [];

	/**
	 * Commerce product type handles whose variants never ship (e.g. services, downloads).
	 * Their line items are excluded from the rules engine and don't count as unallocated.
	 *
	 * @var list<string>
	 */
	public array $productTypesToIgnore = [];

	/**
	 * Registered rule handle, or `'none'` for single-shipment-per-order.
	 */
	public string $groupingSource = self::GROUPING_SOURCE_NONE;

	/**
	 * @var array{inStock: string, backorder: string}
	 */
	public array $inventoryGroupingModes = [
		self::INVENTORY_BUCKET_IN_STOCK => self::GROUPING_MODE_TOGETHER,
		self::INVENTORY_BUCKET_BACKORDER => self::GROUPING_MODE_TOGETHER,
	];

	/**
	 * @var list<array{mode: string, statusHandles: list<string>}>
	 */
	public array $lineItemStatusGroups = [];

	/**
	 * Groups used by `ShippingCategoryRule`. Each group bundles Commerce shipping-category
	 * handles (e.g. `ltl`, `hazmat`, `oversized`) and a mode.
	 *
	 * @var list<array{mode: string, categoryHandles: list<string>}>
	 */
	public array $shippingCategoryGroups = [];

	/**
	 * `split` = partial-qty line items appear in both buckets; `atomic` = whole line item lands in backorder if any of it is.
	 */
	public string $qtySplitMode = self::QTY_SPLIT_MODE_SPLIT;

	/**
	 * Commerce order-status handle to move an order to once every shipment reaches the
	 * shipped state (see `Status::advancesOrder()`). Null or empty disables it. One-way: applied
	 * once per order, later manual status changes are left alone.
	 */
	public ?string $autoAdvanceOrderStatusHandle = null;

	/**
	 * Whether creating a carrier delivery sets the shipment to Shipped, and voiding the last active
	 * delivery sets the shipment back to its previous status.
	 */
	public bool $shipOnDelivery = true;

	/**
	 * A switch rather than an empty status list, since project config drops empty arrays.
	 */
	public bool $lockOrdersInFulfillment = true;

	/**
	 * Shipment statuses that lock a completed order's line items and total.
	 *
	 * @var list<string>
	 */
	public array $shipmentStatusesToLockOrders = self::DEFAULT_ORDER_LOCKING_STATUSES;

	public function isLockingStatus(?string $status): bool
	{
		return $this->lockOrdersInFulfillment && in_array($status, $this->shipmentStatusesToLockOrders, true);
	}

	public function validateAutoAdvanceOrderStatusHandle(string $attribute): void
	{
		$handle = $this->{$attribute};
		if ($handle === null || $handle === '') {
			return;
		}

		if (in_array($handle, $this->orderStatusesToIgnore, true)) {
			$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.autoAdvanceTargetIgnored'));
			return;
		}

		/** @var Commerce $commerce */
		$commerce = Commerce::getInstance();
		if ($commerce->getOrderStatuses()->getOrderStatusByHandle($handle) === null) {
			$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.autoAdvanceTargetUnknown'));
		}
	}

	public function validateInventoryGroupingModes(string $attribute): void
	{
		$value = $this->{$attribute};
		if (! is_array($value)) {
			$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.inventoryGroupingModesKeyedArray'));
			return;
		}

		$validModes = [self::GROUPING_MODE_TOGETHER, self::GROUPING_MODE_PER_ITEM];
		$bucketLabels = [
			self::INVENTORY_BUCKET_IN_STOCK => Craft::t(Plugin::HANDLE, 'settings.grouping.inStockBucketLabel'),
			self::INVENTORY_BUCKET_BACKORDER => Craft::t(Plugin::HANDLE, 'settings.grouping.backorderedBucketLabel'),
		];

		foreach ($bucketLabels as $bucket => $bucketLabel) {
			$mode = $value[$bucket] ?? null;
			if (! is_string($mode) || ! in_array($mode, $validModes, true)) {
				$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.bucketGroupingModeInvalid', [
					'bucketLabel' => $bucketLabel,
					'modes' => implode(', ', $validModes),
				]));
				return;
			}
		}
	}

	/**
	 * @param array<string, mixed> $values
	 */
	public function setAttributes($values, $safeOnly = true): void
	{
		if (isset($values['lineItemStatusGroups']) && is_array($values['lineItemStatusGroups'])) {
			$values['lineItemStatusGroups'] = $this->normalizeRuleRows($values['lineItemStatusGroups'], 'statusHandles');
		}

		if (isset($values['shippingCategoryGroups']) && is_array($values['shippingCategoryGroups'])) {
			$values['shippingCategoryGroups'] = $this->normalizeRuleRows($values['shippingCategoryGroups'], 'categoryHandles');
		}

		parent::setAttributes($values, $safeOnly);
	}

	public function validateShippingCategoryGroups(string $attribute): void
	{
		$value = $this->{$attribute};
		if (! is_array($value)) {
			$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.shippingCategoryGroupsList'));
			return;
		}

		$validModes = [self::GROUPING_MODE_TOGETHER, self::GROUPING_MODE_PER_ITEM];
		$seenHandles = [];

		foreach ($value as $index => $group) {
			$groupLabel = Craft::t(Plugin::HANDLE, 'settings.grouping.groupHeading', [
				'number' => $index + 1,
			]);

			if (! is_array($group)) {
				$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.groupMustBeArray', [
					'groupLabel' => $groupLabel,
				]));
				return;
			}

			$mode = $group['mode'] ?? '';
			if (! is_string($mode) || ! in_array($mode, $validModes, true)) {
				$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.groupModeInvalid', [
					'groupLabel' => $groupLabel,
					'modes' => implode(', ', $validModes),
				]));
				return;
			}

			$categoryHandles = $group['categoryHandles'] ?? [];
			if (! is_array($categoryHandles) || $categoryHandles === []) {
				$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.groupAssignShippingCategory', [
					'groupLabel' => $groupLabel,
				]));
				return;
			}

			foreach ($categoryHandles as $categoryHandle) {
				if (! is_string($categoryHandle) || $categoryHandle === '') {
					$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.groupCategoryHandlesNonEmpty', [
						'groupLabel' => $groupLabel,
					]));
					return;
				}

				if (isset($seenHandles[$categoryHandle])) {
					$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.shippingCategoryDuplicateGroup', [
						'handle' => $categoryHandle,
						'previousGroup' => $seenHandles[$categoryHandle],
						'groupLabel' => $groupLabel,
					]));
					return;
				}

				$seenHandles[$categoryHandle] = $groupLabel;
			}
		}
	}

	public function validateLineItemStatusGroups(string $attribute): void
	{
		$value = $this->{$attribute};
		if (! is_array($value)) {
			$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.lineItemStatusGroupsList'));
			return;
		}

		$validModes = [self::GROUPING_MODE_TOGETHER, self::GROUPING_MODE_PER_ITEM];
		$seenHandles = [];

		foreach ($value as $index => $group) {
			$groupLabel = Craft::t(Plugin::HANDLE, 'settings.grouping.groupHeading', [
				'number' => $index + 1,
			]);

			if (! is_array($group)) {
				$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.groupMustBeArray', [
					'groupLabel' => $groupLabel,
				]));
				return;
			}

			$mode = $group['mode'] ?? '';
			if (! is_string($mode) || ! in_array($mode, $validModes, true)) {
				$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.groupModeInvalid', [
					'groupLabel' => $groupLabel,
					'modes' => implode(', ', $validModes),
				]));
				return;
			}

			$assignedHandles = $group['statusHandles'] ?? [];
			if (! is_array($assignedHandles) || $assignedHandles === []) {
				$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.groupAssignLineItemStatus', [
					'groupLabel' => $groupLabel,
				]));
				return;
			}

			foreach ($assignedHandles as $assignedHandle) {
				if (! is_string($assignedHandle) || $assignedHandle === '') {
					$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.groupStatusHandlesNonEmpty', [
						'groupLabel' => $groupLabel,
					]));
					return;
				}

				if (isset($seenHandles[$assignedHandle])) {
					$this->addError($attribute, Craft::t(Plugin::HANDLE, 'error.statusDuplicateGroup', [
						'handle' => $assignedHandle,
						'previousGroup' => $seenHandles[$assignedHandle],
						'groupLabel' => $groupLabel,
					]));
					return;
				}

				$seenHandles[$assignedHandle] = $groupLabel;
			}
		}
	}

	/**
	 * @return array<array-key, mixed>
	 */
	protected function defineRules(): array
	{
		return [
			[['deliveryDocumentVolumeUid'], 'string'],
			[['autoCreateOnComplete', 'shipOnDelivery', 'lockOrdersInFulfillment'], 'boolean'],
			[['lineItemStatusesToIgnore'],
				'each',
				'rule' => ['string']],
			[['orderStatusesToIgnore'],
				'each',
				'rule' => ['string']],
			[['orderStatusesToCancelShipments'],
				'each',
				'rule' => ['string']],
			[['productTypesToIgnore'],
				'each',
				'rule' => ['string']],
			[['shipmentStatusesToLockOrders'],
				'required',
				'when' => static fn (self $settings): bool => $settings->lockOrdersInFulfillment,
				'message' => Craft::t(Plugin::HANDLE, 'error.lockStatusRequired')],
			[['shipmentStatusesToLockOrders'],
				'each',
				'rule' => [
					'in',
					'range' => self::ORDER_LOCKING_STATUSES,
				]],
			[['qtySplitMode'],
				'in',
				'range' => [self::QTY_SPLIT_MODE_SPLIT, self::QTY_SPLIT_MODE_ATOMIC]],
			[['groupingSource'], 'string'],
			[['autoAdvanceOrderStatusHandle'], 'validateAutoAdvanceOrderStatusHandle'],
			[['inventoryGroupingModes'], 'validateInventoryGroupingModes'],
			[['lineItemStatusGroups'], 'validateLineItemStatusGroups'],
			[['shippingCategoryGroups'], 'validateShippingCategoryGroups'],
			[[
				'autoCreateOnComplete',
				'lineItemStatusesToIgnore',
				'orderStatusesToIgnore',
				'productTypesToIgnore',
				'qtySplitMode',
				'groupingSource',
				'autoAdvanceOrderStatusHandle',
				'shipOnDelivery',
				'inventoryGroupingModes',
				'lineItemStatusGroups',
				'shippingCategoryGroups',
			], 'safe'],
		];
	}

	/**
	 * @param array<array-key, mixed> $raw
	 * @return list<array<string, mixed>>
	 */
	private function normalizeRuleRows(array $raw, string $handlesKey): array
	{
		$normalized = [];
		foreach ($raw as $row) {
			if (! is_array($row)) {
				continue;
			}

			$mode = is_string($row['mode'] ?? null) ? $row['mode'] : self::GROUPING_MODE_TOGETHER;
			$handlesRaw = $row[$handlesKey] ?? [];
			$handles = [];
			if (is_array($handlesRaw)) {
				foreach ($handlesRaw as $handleRaw) {
					if (is_string($handleRaw) && $handleRaw !== '') {
						$handles[] = $handleRaw;
					}
				}
			}

			if ($handles === []) {
				continue;
			}

			$normalized[] = [
				'mode' => $mode,
				$handlesKey => $handles,
			];
		}

		return $normalized;
	}
}
