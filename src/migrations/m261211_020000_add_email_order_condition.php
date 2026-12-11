<?php

declare(strict_types=1);

namespace fostercommerce\shipments\migrations;

use craft\db\Migration;
use fostercommerce\shipments\db\Table;

/**
 * Adds an order condition to emails, so one status can send different emails by order.
 */
class m261211_020000_add_email_order_condition extends Migration
{
	public function safeUp(): bool
	{
		// A database restored without its migration rows can already have the column
		if (! $this->db->columnExists(Table::EMAILS, 'orderCondition')) {
			$this->addColumn(Table::EMAILS, 'orderCondition', (string) $this->text());
		}

		return true;
	}

	public function safeDown(): bool
	{
		$this->dropColumn(Table::EMAILS, 'orderCondition');

		return true;
	}
}
