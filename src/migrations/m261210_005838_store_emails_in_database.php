<?php

declare(strict_types=1);

namespace fostercommerce\shipments\migrations;

use Craft;
use craft\db\Migration;
use fostercommerce\shipments\db\Table;

/**
 * Stores emails in the table only, so staff edit them on each environment. Every email already has a row,
 * so IDs and status triggers stay.
 */
class m261210_005838_store_emails_in_database extends Migration
{
	public function safeUp(): bool
	{
		// A database restored without its migration rows can already have the column
		if (! $this->db->columnExists(Table::EMAILS, 'body')) {
			$this->addColumn(Table::EMAILS, 'body', (string) $this->mediumText());
		}

		// Optional now, since an email can have a body instead
		$this->alterColumn(Table::EMAILS, 'templatePath', (string) $this->string());

		$projectConfig = Craft::$app->getProjectConfig();
		$schemaVersion = $projectConfig->get('plugins.shipments.schemaVersion', true);

		// Only where the YAML predates this change, so a deploy whose YAML already has it doesn't rewrite project config
		if (is_string($schemaVersion) && version_compare($schemaVersion, '1.3.0', '<')) {
			$projectConfig->remove('shipments.emails', 'Move Shipments emails to the database');
		}

		return true;
	}
}
