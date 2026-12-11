<?php

declare(strict_types=1);

namespace fostercommerce\shipments\console\controllers;

use Craft;
use craft\commerce\Plugin as Commerce;
use craft\console\Controller;
use craft\helpers\Console;
use fostercommerce\shipments\elements\Shipment;
use fostercommerce\shipments\Plugin;
use yii\console\ExitCode;

/**
 * Console commands for building, rebuilding and re-indexing shipments.
 */
class ShipmentsController extends Controller
{
	/**
	 * Rebuild shipments for a single order. Skips if the order already has shipments.
	 */
	public function actionRebuild(int $orderId): int
	{
		/** @var Commerce $commerce */
		$commerce = Commerce::getInstance();
		$plugin = Plugin::getInstance();

		$order = $commerce->getOrders()->getOrderById($orderId);
		if ($order === null) {
			$this->stderr("Order {$orderId} not found.\n");
			return ExitCode::UNSPECIFIED_ERROR;
		}

		$existing = $plugin->shipments->findByOrderId($orderId);
		if ($existing !== []) {
			$this->stdout("Order {$orderId} already has " . count($existing) . " shipment(s); skipping.\n");
			return ExitCode::OK;
		}

		$created = $plugin->shipments->createFor($order);
		$this->stdout('Created ' . count($created) . " shipment(s) for order {$orderId}.\n");

		return ExitCode::OK;
	}

	/**
	 * Re-indexes every shipment's search keywords, including its order's current shipping address.
	 */
	public function actionReindex(): int
	{
		$search = Craft::$app->getSearch();
		$allShipmentIds = Shipment::find()->ids();
		$shipmentCount = count($allShipmentIds);
		$indexedCount = 0;

		Console::startProgress(0, $shipmentCount, 'Indexing shipments ');

		// Indexes without saving, so save listeners and integration pushes stay quiet
		foreach (array_chunk($allShipmentIds, 100) as $shipmentIds) {
			/** @var list<Shipment> $shipments */
			$shipments = Shipment::find()->id($shipmentIds)->all();
			foreach ($shipments as $shipment) {
				$search->indexElementAttributes($shipment);
				$indexedCount++;
			}

			Console::updateProgress($indexedCount, $shipmentCount);
		}

		Console::endProgress();
		$this->stdout("Indexed {$indexedCount} shipment(s).\n");

		return ExitCode::OK;
	}
}
