<?php

declare(strict_types=1);

namespace fostercommerce\shipments\events;

use craft\commerce\elements\Order;
use craft\events\CancelableEvent;
use craft\mail\Message;
use fostercommerce\shipments\elements\Shipment;
use fostercommerce\shipments\models\Email;

/**
 * Fired before a shipment email sends. Change the message's recipients or content, or set `isValid` to false to skip it.
 */
class ShipmentEmailEvent extends CancelableEvent
{
	public Email $email;

	public Shipment $shipment;

	public Order $order;

	public Message $message;
}
