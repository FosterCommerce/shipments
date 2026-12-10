<?php

declare(strict_types=1);

namespace fostercommerce\shipments\controllers;

use Craft;
use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;
use craft\elements\User;
use craft\web\Controller;
use fostercommerce\shipments\enums\TrackedOrderShippable;
use fostercommerce\shipments\errors\OrderLockedException;
use fostercommerce\shipments\Plugin;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Backs the per-order "Order requires shipping" lightswitch, shipment restore and Ignore items.
 */
class TrackedOrdersController extends Controller
{
	public function actionSetActive(): ?Response
	{
		$this->requirePostRequest();
		$this->requirePermission(Plugin::PERMISSION_EDIT);

		$order = $this->requireOrder();
		$plugin = Plugin::getInstance();

		if ($plugin->trackedOrders->isOrderStatusIgnored($order)) {
			return $this->asFailure(Craft::t(
				Plugin::HANDLE,
				'orderTab.statusIgnoredNotice',
			));
		}

		if ($plugin->trackedOrders->resolveShippable($order) === TrackedOrderShippable::No) {
			return $this->asFailure(Craft::t(
				Plugin::HANDLE,
				'orderTab.nothingToShipNotice',
			));
		}

		$plugin->trackedOrders->markActive($order);
		return $this->asSuccess(Craft::t(
			Plugin::HANDLE,
			'orderTab.orderTracked',
		));
	}

	public function actionSetIgnored(): ?Response
	{
		$this->requirePostRequest();
		$this->requirePermission(Plugin::PERMISSION_EDIT);

		$order = $this->requireOrder();
		$plugin = Plugin::getInstance();

		$plugin->trackedOrders->markIgnored($order);

		return $this->asSuccess(Craft::t(
			Plugin::HANDLE,
			'orderTab.orderUntracked',
		));
	}

	public function actionIgnoreLineItems(): ?Response
	{
		$this->requirePostRequest();
		$this->requirePermission(Plugin::PERMISSION_EDIT);

		$user = static::currentUser();
		if (! $user instanceof User) {
			throw new ForbiddenHttpException();
		}

		try {
			$ignoredCount = Plugin::getInstance()->trackedOrders->ignoreLineItems($this->requireOrder(), $user);
		} catch (OrderLockedException $orderLockedException) {
			return $this->asFailure($orderLockedException->getMessage());
		}

		return $this->asSuccess(Craft::t(Plugin::HANDLE, 'orderTab.ignored.ignored', [
			'count' => $ignoredCount,
		]));
	}

	public function actionStopIgnoringLineItems(): ?Response
	{
		$this->requirePostRequest();
		$this->requirePermission(Plugin::PERMISSION_EDIT);

		$restoredCount = Plugin::getInstance()->trackedOrders->stopIgnoringLineItems($this->requireOrder());

		return $this->asSuccess(Craft::t(Plugin::HANDLE, 'orderTab.ignored.stopped', [
			'count' => $restoredCount,
		]));
	}

	public function actionRestoreShipments(): ?Response
	{
		$this->requirePostRequest();
		$this->requirePermission(Plugin::PERMISSION_EDIT);

		$order = $this->requireOrder();
		$plugin = Plugin::getInstance();

		$result = $plugin->trackedOrders->restoreTrashedShipments($order);

		if ($result['skipped'] > 0 && $result['restored'] === 0) {
			return $this->asFailure(Craft::t(
				Plugin::HANDLE,
				'error.noShipmentsRestored',
			));
		}

		if ($result['skipped'] > 0) {
			return $this->asSuccess(Craft::t(
				Plugin::HANDLE,
				'orderTab.shipmentsRestoredWithSkipped',
				$result,
			));
		}

		return $this->asSuccess(Craft::t(
			Plugin::HANDLE,
			'orderTab.shipmentsRestoredCount',
			$result,
		));
	}

	private function requireOrder(): Order
	{
		$orderIdRaw = $this->request->getRequiredBodyParam('orderId');
		if (! is_numeric($orderIdRaw)) {
			throw new BadRequestHttpException(Craft::t(Plugin::HANDLE, 'error.orderIdMustBeNumber'));
		}

		/** @var Commerce $commerce */
		$commerce = Commerce::getInstance();
		$order = $commerce->getOrders()->getOrderById((int) $orderIdRaw);
		if (! $order instanceof Order) {
			throw new NotFoundHttpException(Craft::t(Plugin::HANDLE, 'error.orderNotFound'));
		}

		return $order;
	}
}
