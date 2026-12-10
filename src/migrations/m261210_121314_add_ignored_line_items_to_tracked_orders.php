<?php

declare(strict_types=1);

namespace fostercommerce\shipments\migrations;

use craft\db\Migration;
use fostercommerce\shipments\db\Table;

/**
 * Adds the items staff tell Shipments to ignore, with who ignored each and when, to each tracked order.
 */
class m261210_121314_add_ignored_line_items_to_tracked_orders extends Migration
{
	public function safeUp(): bool
	{
		if (! $this->db->columnExists(Table::TRACKED_ORDERS, 'ignoredLineItems')) {
			$this->addColumn(Table::TRACKED_ORDERS, 'ignoredLineItems', (string) $this->json()->after('underAllocated'));
		}

		return true;
	}

	public function safeDown(): bool
	{
		echo "m261210_121314_add_ignored_line_items_to_tracked_orders cannot be reverted.\n";
		return false;
	}
}
