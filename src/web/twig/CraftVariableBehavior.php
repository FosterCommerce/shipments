<?php

namespace fostercommerce\shipments\web\twig;

use Craft;
use craft\web\twig\variables\CraftVariable;
use fostercommerce\shipments\elements\db\ShipmentQuery;
use fostercommerce\shipments\elements\Shipment;
use yii\base\Behavior;

/**
 * @extends Behavior<CraftVariable>
 */
class CraftVariableBehavior extends Behavior
{
	/**
	 * @param array<string, mixed> $criteria
	 */
	public function shipments(array $criteria = []): ShipmentQuery
	{
		/** @var ShipmentQuery $query */
		$query = Shipment::find();
		Craft::configure($query, $criteria);
		return $query;
	}
}
