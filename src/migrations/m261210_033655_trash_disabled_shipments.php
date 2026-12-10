<?php

declare(strict_types=1);

namespace fostercommerce\shipments\migrations;

use Craft;
use craft\db\Migration;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use DateTime;
use fostercommerce\shipments\elements\Shipment;

/**
 * Trashes disabled shipments, since shipments can no longer be disabled. Their line item quantities stay unallocated,
 * and staff can restore them from the order's Shipments tab.
 */
class m261210_033655_trash_disabled_shipments extends Migration
{
	public function safeUp(): bool
	{
		// A direct update, so trashing doesn't fire delete events for integrations to act on
		$this->update(CraftTable::ELEMENTS, [
			'dateDeleted' => Db::prepareDateForDb(new DateTime()),
			// Enabled, so a restored shipment counts toward allocation
			'enabled' => true,
		], [
			'type' => Shipment::class,
			'enabled' => false,
			'dateDeleted' => null,
		]);

		Craft::$app->getElements()->invalidateCachesForElementType(Shipment::class);

		return true;
	}
}
