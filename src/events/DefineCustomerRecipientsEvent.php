<?php

declare(strict_types=1);

namespace fostercommerce\shipments\events;

use craft\commerce\elements\Order;
use fostercommerce\shipments\elements\Shipment;
use fostercommerce\shipments\models\Email;
use yii\base\Event;

/**
 * Fired each time a shipment email renders. A Customer email goes to `recipients`, and every email prints them in `{order:email}`.
 */
class DefineCustomerRecipientsEvent extends Event
{
	public Email $email;

	public Shipment $shipment;

	public Order $order;

	/**
	 * @var array<string, string> names keyed by email address, starting with the order's email
	 */
	public array $recipients = [];
}
