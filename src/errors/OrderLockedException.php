<?php

declare(strict_types=1);

namespace fostercommerce\shipments\errors;

use Craft;
use craft\commerce\elements\Order;
use fostercommerce\shipments\Plugin;
use yii\base\UserException;

/**
 * Thrown when the order's lock stays taken past the wait, so the change can be retried.
 */
class OrderLockedException extends UserException
{
	public function __construct(
		public readonly int $orderId,
	) {
		$order = Order::find()->id($orderId)->status(null)->one();
		parent::__construct(Craft::t(Plugin::HANDLE, 'error.orderLocked', [
			'reference' => $order instanceof Order && $order->reference ? $order->reference : '#' . $orderId,
		]));
	}
}
