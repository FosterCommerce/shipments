<?php

declare(strict_types=1);

namespace fostercommerce\shipments\web\assets\cp;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use craft\web\View;
use fostercommerce\shipments\Plugin;

/**
 * Control-panel asset bundle: CSS + JS for the order-edit Shipments tab and the shipment edit page.
 * Follows the `CommerceCpAsset` shape (`sourcePath` under `/dist`, depends on `CpAsset`).
 */
class ShipmentsCpAsset extends AssetBundle
{
	public function init(): void
	{
		$this->sourcePath = __DIR__ . '/dist';

		$this->depends = [
			CpAsset::class,
		];

		$this->css[] = 'css/shipments-cp.css';
		$this->js[] = 'js/shipments-cp.js';

		parent::init();
	}

	public function registerAssetFiles($view): void
	{
		parent::registerAssetFiles($view);

		if ($view instanceof View) {
			$view->registerTranslations(Plugin::HANDLE, [
				'shipmentEdit.couldNotSaveShipDate',
				'delivery.couldNotSaveMethod',
				'delivery.responseCopied',
				'delivery.couldNotCopyResponse',
				'settings.integrations.shippingSource',
				'settings.integrations.sourceService',
				'settings.integrations.integrationService',
				'settings.integrations.removeMapping',
				'settings.integrations.chooseSource',
				'settings.integrations.chooseService',
				'settings.integrations.noSourceService',
				'settings.integrations.unavailable',

				'error.couldNotRestoreShipments',
				'error.couldNotSaveLineItems',
				'error.couldNotSaveShipments',
				'error.couldNotUpdateOrder',
				'shipmentEdit.deleteConfirmWithReference',
				'error.deleteFailed',
				'shipmentEdit.lineItems.qty',
				'orderTab.staging.removeGroup',
				'orderTab.staging.ofRemaining',
				'orderTab.staging.leftToPlace',
				'orderTab.staging.overPlaced',
				'orderTab.staging.createCount',
				'orderTab.requiresShippingOffConfirm',
			]);
		}
	}
}
