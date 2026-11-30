<?php

declare(strict_types=1);

namespace fostercommerce\shipments\controllers;

use Craft;
use craft\commerce\models\LineItemStatus;
use craft\commerce\models\OrderStatus;
use craft\commerce\models\ShippingCategory;
use craft\commerce\Plugin as Commerce;
use craft\web\Controller;
use fostercommerce\shipments\enums\Status;
use fostercommerce\shipments\models\Settings;
use fostercommerce\shipments\Plugin;
use fostercommerce\shipments\rules\LineItemStatusRule;
use fostercommerce\shipments\rules\ShippingCategoryRule;
use fostercommerce\shipments\web\assets\cp\ShipmentsCpAsset;
use Illuminate\Support\Collection;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

/**
 * Renders the general settings page and handles saves.
 *
 * Uses a custom CP route instead of `plugins/save-plugin-settings` so the form escapes the `_layouts/cp` delta-tracking wrapper, which silently strips the POST body.
 */
class SettingsController extends Controller
{
	public function actionEdit(): Response
	{
		$this->requirePermission(Plugin::PERMISSION_MANAGE_SETTINGS);

		return $this->renderSettings();
	}

	/**
	 * @throws BadRequestHttpException
	 * @throws ForbiddenHttpException
	 */
	public function actionSaveSettings(): ?Response
	{
		$this->requirePostRequest();
		$this->requirePermission(Plugin::PERMISSION_MANAGE_SETTINGS);

		// Settings persist to project config, which is read-only when admin changes are
		// disabled; without this guard the save surfaces a raw NotSupportedException 500.
		if (! Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
			throw new ForbiddenHttpException(Craft::t(Plugin::HANDLE, 'error.adminChangesDisallowed'));
		}

		$plugin = Plugin::getInstance();
		$settings = $this->request->getBodyParam('settings', []);
		if (! is_array($settings)) {
			$settings = [];
		}

		$previouslyIgnoredOrderStatuses = $plugin->getSettings()->orderStatusesToIgnore;
		$newlyIgnoredStatusHandles = $this->resolveNewlyIgnoredOrderStatuses($settings, $previouslyIgnoredOrderStatuses);

		// Validate the incoming payload against the settings model before mutating it.
		// If it's invalid, render errors without altering anything so an admin's existing
		// per-source config isn't wiped from the model during the error re-render.
		$plugin->getSettings()->setAttributes($settings, true);
		if (! $plugin->getSettings()->validate()) {
			Craft::$app->getSession()->setError(Craft::t(Plugin::HANDLE, 'error.couldNotSaveSettings'));
			return $this->renderSettings();
		}

		// Payload is valid. Zero out per-source group configs that don't match the active
		// `groupingSource` so stale config doesn't linger after a source switch.
		$activeSource = $plugin->getSettings()->groupingSource;
		if ($activeSource !== LineItemStatusRule::HANDLE) {
			$settings['lineItemStatusGroups'] = [];
		}

		if ($activeSource !== ShippingCategoryRule::HANDLE) {
			$settings['shippingCategoryGroups'] = [];
		}

		if (! Craft::$app->getPlugins()->savePluginSettings($plugin, $settings)) {
			Craft::$app->getSession()->setError(Craft::t(Plugin::HANDLE, 'error.couldNotSaveSettings'));
			return $this->renderSettings();
		}

		// Settings that influence the Attention-needed query (ignoredLineItemStatuses, grouping
		// source, groups) can change the badge count, so drop the cached value.
		$plugin->shipmentLineItems->invalidateAttentionCount();

		if ($newlyIgnoredStatusHandles !== []) {
			$ordersAffected = $plugin->trackedOrders->sweepForNewlyIgnoredStatuses($newlyIgnoredStatusHandles);
			if ($ordersAffected > 0) {
				Craft::$app->getSession()->setNotice(Craft::t(
					Plugin::HANDLE,
					'settings.savedWithSweep',
					[
						'orders' => $ordersAffected,
					],
				));
				return $this->redirectToPostedUrl();
			}
		}

		Craft::$app->getSession()->setNotice(Craft::t(Plugin::HANDLE, 'settings.saved'));
		return $this->redirectToPostedUrl();
	}

	/**
	 * Returns the `orderStatusesToIgnore` handles new to the incoming payload versus the previous value.
	 *
	 * Only these are swept, so a re-save can't untrack orders an admin has since re-tracked.
	 *
	 * @param array<string, mixed> $incomingSettings
	 * @param list<string> $previouslyIgnored
	 * @return list<string>
	 */
	private function resolveNewlyIgnoredOrderStatuses(array $incomingSettings, array $previouslyIgnored): array
	{
		$incomingRaw = $incomingSettings['orderStatusesToIgnore'] ?? [];
		if (! is_array($incomingRaw)) {
			return [];
		}

		$incoming = [];
		foreach ($incomingRaw as $handleRaw) {
			if (is_string($handleRaw) && $handleRaw !== '') {
				$incoming[] = $handleRaw;
			}
		}

		return array_values(array_diff($incoming, $previouslyIgnored));
	}

	/**
	 * Renders the settings page. Shared by the GET handler and the POST failure path so validation errors stay visible.
	 */
	private function renderSettings(): Response
	{
		$plugin = Plugin::getInstance();

		$builtInRuleNamespacePrefix = 'fostercommerce\\shipments\\rules\\';
		$availableRules = [];
		foreach ($plugin->rules->allRules() as $shipmentRule) {
			$isCustom = ! str_starts_with($shipmentRule::class, $builtInRuleNamespacePrefix);
			$name = $shipmentRule->getName();
			$availableRules[] = [
				'handle' => $shipmentRule->getHandle(),
				'name' => $isCustom
					? Craft::t(Plugin::HANDLE, 'emails.recipientType.customWithName', [
						'name' => $name,
					])
					: $name,
				'description' => $shipmentRule->getDescription(),
			];
		}

		/** @var Commerce $commerce */
		$commerce = Commerce::getInstance();

		/** @var Collection<int, LineItemStatus> $commerceLineItemStatuses */
		$commerceLineItemStatuses = $commerce->getLineItemStatuses()->getAllLineItemStatuses();
		$handledLineItemStatuses = $commerceLineItemStatuses
			->filter(fn (LineItemStatus $lineItemStatus): bool => $lineItemStatus->handle !== null)
			->values();

		$lineItemStatusOptions = $handledLineItemStatuses
			->map(fn (LineItemStatus $lineItemStatus): array => [
				'value' => $lineItemStatus->handle,
				'label' => ($lineItemStatus->name ?? $lineItemStatus->handle) . ' (' . $lineItemStatus->handle . ')',
			])
			->all();

		$lineItemStatuses = $handledLineItemStatuses
			->map(fn (LineItemStatus $lineItemStatus): array => [
				'handle' => $lineItemStatus->handle,
				'name' => $lineItemStatus->name ?? $lineItemStatus->handle,
			])
			->all();

		/** @var Collection<int, OrderStatus> $commerceOrderStatuses */
		$commerceOrderStatuses = $commerce->getOrderStatuses()->getAllOrderStatuses();
		$orderStatusOptions = $commerceOrderStatuses
			->filter(fn (OrderStatus $orderStatus): bool => $orderStatus->handle !== null)
			->map(fn (OrderStatus $orderStatus): array => [
				'value' => $orderStatus->handle,
				'label' => ($orderStatus->name ?? $orderStatus->handle) . ' (' . $orderStatus->handle . ')',
			])
			->values()
			->all();

		$productTypeOptions = [];
		foreach ($commerce->getProductTypes()->getAllProductTypes() as $productType) {
			if ($productType->handle === null) {
				continue;
			}

			$productTypeOptions[] = [
				'value' => $productType->handle,
				'label' => ($productType->name ?? $productType->handle) . ' (' . $productType->handle . ')',
			];
		}

		$shippingCategoryOptions = [];
		foreach ($commerce->getShippingCategories()->getAllShippingCategories() as $allShippingCategory) {
			if (! $allShippingCategory instanceof ShippingCategory) {
				continue;
			}

			if ($allShippingCategory->handle === null) {
				continue;
			}

			$shippingCategoryOptions[] = [
				'value' => $allShippingCategory->handle,
				'label' => ($allShippingCategory->name ?? $allShippingCategory->handle) . ' (' . $allShippingCategory->handle . ')',
			];
		}

		Craft::$app->getView()->registerAssetBundle(ShipmentsCpAsset::class);

		return $this->renderTemplate(Plugin::HANDLE . '/settings/general/index', [
			'deliveryVolumeOptions' => collect(Craft::$app->getVolumes()->getAllVolumes())->map(static fn ($volume): array => [
				'label' => $volume->name,
				'value' => $volume->uid,
			])->all(),
			'settings' => $plugin->getSettings(),
			'availableRules' => $availableRules,
			'lineItemStatusOptions' => $lineItemStatusOptions,
			'lineItemStatuses' => $lineItemStatuses,
			'orderStatusOptions' => $orderStatusOptions,
			'productTypeOptions' => $productTypeOptions,
			'shippingCategoryOptions' => $shippingCategoryOptions,
			'lockingStatusOptions' => array_map(static fn (string $statusValue): array => [
				'value' => $statusValue,
				'label' => Status::from($statusValue)->label(),
			], Settings::ORDER_LOCKING_STATUSES),
		]);
	}
}
