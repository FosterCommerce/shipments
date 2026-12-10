<?php

declare(strict_types=1);

namespace fostercommerce\shipments;

use Craft;
use craft\base\Element;
use craft\base\Model;
use craft\commerce\elements\Order;
use craft\commerce\events\OrderStatusEvent;
use craft\commerce\models\LineItem;
use craft\commerce\Plugin as Commerce;
use craft\commerce\services\OrderHistories;
use craft\console\Application as ConsoleApplication;
use craft\db\Query;
use craft\events\DefineEagerLoadingMapEvent;
use craft\events\ModelEvent;
use craft\events\RebuildConfigEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterGqlQueriesEvent;
use craft\events\RegisterGqlSchemaComponentsEvent;
use craft\events\RegisterGqlTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\events\TemplateEvent;
use craft\helpers\DateTimeHelper;
use craft\helpers\ElementHelper;
use craft\helpers\UrlHelper;
use craft\services\Elements;
use craft\services\Gql;
use craft\services\ProjectConfig;
use craft\services\UserPermissions;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;
use fostercommerce\shipments\db\Table;
use fostercommerce\shipments\elements\db\ShipmentQuery;
use fostercommerce\shipments\elements\Shipment;
use fostercommerce\shipments\enums\Status;
use fostercommerce\shipments\enums\TrackedOrderState;
use fostercommerce\shipments\enums\TrackedOrderUnderAllocated;
use fostercommerce\shipments\events\RegisterShipmentRulesEvent;
use fostercommerce\shipments\events\ShipmentStatusChangedEvent;
use fostercommerce\shipments\gql\interfaces\elements\Shipment as ShipmentGqlInterface;
use fostercommerce\shipments\gql\queries\Shipment as ShipmentGqlQuery;
use fostercommerce\shipments\models\Delivery;
use fostercommerce\shipments\models\Settings;
use fostercommerce\shipments\queue\jobs\AdvanceOrderStatusJob;
use fostercommerce\shipments\rules\PostiePackingRule;
use fostercommerce\shipments\services\CarrierMappings;
use fostercommerce\shipments\services\Deliveries;
use fostercommerce\shipments\services\DeliveryPreparation;
use fostercommerce\shipments\services\Emails;
use fostercommerce\shipments\services\IntegrationReferences;
use fostercommerce\shipments\services\Integrations;
use fostercommerce\shipments\services\IntegrationStatusMaps;
use fostercommerce\shipments\services\PostiePacking;
use fostercommerce\shipments\services\Rules;
use fostercommerce\shipments\services\ShipmentCalculation;
use fostercommerce\shipments\services\ShipmentExports;
use fostercommerce\shipments\services\ShipmentFieldLayouts;
use fostercommerce\shipments\services\ShipmentLineItems;
use fostercommerce\shipments\services\ShipmentReferences;
use fostercommerce\shipments\services\Shipments;
use fostercommerce\shipments\services\ShipmentStatusHistories;
use fostercommerce\shipments\services\Shipping;
use fostercommerce\shipments\services\TrackedOrders;
use fostercommerce\shipments\services\TransitionEmails;
use fostercommerce\shipments\web\assets\cp\ShipmentsCpAsset;
use fostercommerce\shipments\web\twig\CraftVariableBehavior;
use Throwable;
use yii\base\Event;

/**
 * @property-read Settings $settings
 * @property-read Rules $rules
 * @property-read Shipments $shipments
 * @property-read ShipmentLineItems $shipmentLineItems
 * @property-read ShipmentReferences $shipmentReferences
 * @property-read ShipmentStatusHistories $shipmentStatusHistories
 * @property-read ShipmentExports $shipmentExports
 * @property-read Integrations $integrations
 * @property-read IntegrationReferences $integrationReferences
 * @property-read IntegrationStatusMaps $integrationStatusMaps
 * @property-read Emails $emails
 * @property-read TransitionEmails $transitionEmails
 * @property-read ShipmentFieldLayouts $shipmentFieldLayouts
 * @property-read TrackedOrders $trackedOrders
 * @property-read PostiePacking $postiePacking
 * @property-read Deliveries $deliveries
 * @property-read Shipping $shipping
 * @property-read ShipmentCalculation $shipmentCalculation
 * @property-read DeliveryPreparation $deliveryPreparation
 * @property-read CarrierMappings $carrierMappings
 */
class Plugin extends \craft\base\Plugin
{
	public const HANDLE = 'shipments';

	public const CONFIG_SETTINGS_KEY = ProjectConfig::PATH_PLUGINS . '.' . self::HANDLE . '.settings';

	public const PERMISSION_VIEW = 'shipments-viewShipments';

	public const PERMISSION_EDIT = 'shipments-editShipments';

	public const PERMISSION_DELETE = 'shipments-deleteShipments';

	public const PERMISSION_TRANSITION = 'shipments-transitionShipments';

	public const PERMISSION_PUSH = 'shipments-pushShipments';

	public const PERMISSION_CREATE_DELIVERY = 'shipments-createDelivery';

	public const PERMISSION_VOID_DELIVERY = 'shipments-voidDelivery';

	public const PERMISSION_DOWNLOAD_DOCUMENTS = 'shipments-downloadDocuments';

	public const PERMISSION_MANAGE_INTEGRATIONS = 'shipments-manageIntegrations';

	public const PERMISSION_MANAGE_EMAILS = 'shipments-manageEmails';

	public const PERMISSION_MANAGE_SETTINGS = 'shipments-manageSettings';

	public bool $hasCpSettings = true;

	public bool $hasCpSection = true;

	public string $schemaVersion = '1.5.0';

	public static function getInstance(): static
	{
		/** @var static $plugin */
		$plugin = parent::getInstance();
		return $plugin;
	}

	public function init(): void
	{
		parent::init();

		$this->setComponents([
			'rules' => Rules::class,
			'shipments' => Shipments::class,
			'shipmentLineItems' => ShipmentLineItems::class,
			'shipmentReferences' => ShipmentReferences::class,
			'shipmentStatusHistories' => ShipmentStatusHistories::class,
			'shipmentExports' => ShipmentExports::class,
			'integrations' => Integrations::class,
			'integrationReferences' => IntegrationReferences::class,
			'integrationStatusMaps' => IntegrationStatusMaps::class,
			'emails' => Emails::class,
			'transitionEmails' => TransitionEmails::class,
			'shipmentFieldLayouts' => ShipmentFieldLayouts::class,
			'trackedOrders' => TrackedOrders::class,
			'postiePacking' => PostiePacking::class,
			'deliveries' => Deliveries::class,
			'shipping' => Shipping::class,
			'shipmentCalculation' => ShipmentCalculation::class,
			'deliveryPreparation' => DeliveryPreparation::class,
			'carrierMappings' => CarrierMappings::class,
		]);

		if (Craft::$app instanceof ConsoleApplication) {
			$this->controllerNamespace = 'fostercommerce\\shipments\\console\\controllers';
		}

		$this->registerProjectConfigHandlers();
		$this->registerCpUrlRules();
		$this->registerOrderEditTemplateHook();
		$this->registerElementType();
		$this->registerOrderEagerLoadingMap();
		$this->registerCraftVariable();
		$this->registerGraphQl();
		$this->registerPermissions();
		$this->registerPostiePacking();

		Event::on(
			Order::class,
			Order::EVENT_AFTER_COMPLETE_ORDER,
			$this->createShipmentsOnOrderComplete(...),
		);

		Event::on(
			Order::class,
			Order::EVENT_AFTER_SAVE,
			$this->recomputeUnderAllocationOnOrderSave(...),
		);

		Event::on(
			Order::class,
			Order::EVENT_BEFORE_SAVE,
			$this->refuseOrderChangesInFulfillment(...),
		);

		Event::on(
			Shipments::class,
			Shipments::EVENT_SHIPMENT_STATUS_CHANGED,
			$this->transitionEmails->onShipmentStatusChanged(...),
		);

		Event::on(
			Shipments::class,
			Shipments::EVENT_SHIPMENT_STATUS_CHANGED,
			$this->advanceOrderStatusOnShipped(...),
		);

		Event::on(
			OrderHistories::class,
			OrderHistories::EVENT_ORDER_STATUS_CHANGE,
			$this->onOrderStatusChange(...),
		);

		Event::on(
			OrderHistories::class,
			OrderHistories::EVENT_ORDER_STATUS_CHANGE,
			$this->cascadeShipmentCancellation(...),
		);
	}

	public function getSettings(): Settings
	{
		/** @var Settings $settings */
		$settings = parent::getSettings();
		return $settings;
	}

	public function getCarrierMappings(): CarrierMappings
	{
		/** @var CarrierMappings $service */
		$service = $this->get('carrierMappings');
		return $service;
	}

	public function getDeliveries(): Deliveries
	{
		/** @var Deliveries $service */
		$service = $this->get('deliveries');
		return $service;
	}

	public function getShipping(): Shipping
	{
		/** @var Shipping $service */
		$service = $this->get('shipping');
		return $service;
	}

	public function getDeliveryPreparation(): DeliveryPreparation
	{
		/** @var DeliveryPreparation $service */
		$service = $this->get('deliveryPreparation');
		return $service;
	}

	public function getShipmentCalculation(): ShipmentCalculation
	{
		/** @var ShipmentCalculation $service */
		$service = $this->get('shipmentCalculation');
		return $service;
	}

	public function getRules(): Rules
	{
		/** @var Rules $rules */
		$rules = $this->get('rules');
		return $rules;
	}

	public function getShipments(): Shipments
	{
		/** @var Shipments $shipments */
		$shipments = $this->get('shipments');
		return $shipments;
	}

	public function getShipmentLineItems(): ShipmentLineItems
	{
		/** @var ShipmentLineItems $shipmentLineItems */
		$shipmentLineItems = $this->get('shipmentLineItems');
		return $shipmentLineItems;
	}

	public function getShipmentReferences(): ShipmentReferences
	{
		/** @var ShipmentReferences $shipmentReferences */
		$shipmentReferences = $this->get('shipmentReferences');
		return $shipmentReferences;
	}

	public function getShipmentStatusHistories(): ShipmentStatusHistories
	{
		/** @var ShipmentStatusHistories $shipmentStatusHistories */
		$shipmentStatusHistories = $this->get('shipmentStatusHistories');
		return $shipmentStatusHistories;
	}

	public function getShipmentExports(): ShipmentExports
	{
		/** @var ShipmentExports $shipmentExports */
		$shipmentExports = $this->get('shipmentExports');
		return $shipmentExports;
	}

	public function getIntegrations(): Integrations
	{
		/** @var Integrations $integrations */
		$integrations = $this->get('integrations');
		return $integrations;
	}

	public function getIntegrationReferences(): IntegrationReferences
	{
		/** @var IntegrationReferences $integrationReferences */
		$integrationReferences = $this->get('integrationReferences');
		return $integrationReferences;
	}

	public function getIntegrationStatusMaps(): IntegrationStatusMaps
	{
		/** @var IntegrationStatusMaps $integrationStatusMaps */
		$integrationStatusMaps = $this->get('integrationStatusMaps');
		return $integrationStatusMaps;
	}

	public function getEmails(): Emails
	{
		/** @var Emails $emails */
		$emails = $this->get('emails');
		return $emails;
	}

	public function getTransitionEmails(): TransitionEmails
	{
		/** @var TransitionEmails $transitionEmails */
		$transitionEmails = $this->get('transitionEmails');
		return $transitionEmails;
	}

	public function getShipmentFieldLayouts(): ShipmentFieldLayouts
	{
		/** @var ShipmentFieldLayouts $shipmentFieldLayouts */
		$shipmentFieldLayouts = $this->get('shipmentFieldLayouts');
		return $shipmentFieldLayouts;
	}

	public function getTrackedOrders(): TrackedOrders
	{
		/** @var TrackedOrders $trackedOrders */
		$trackedOrders = $this->get('trackedOrders');
		return $trackedOrders;
	}

	public function getPostiePacking(): PostiePacking
	{
		/** @var PostiePacking $postiePacking */
		$postiePacking = $this->get('postiePacking');
		return $postiePacking;
	}

	public function getSettingsResponse(): mixed
	{
		$response = Craft::$app->getResponse();
		/** @var \craft\web\Response $response */
		return $response->redirect(UrlHelper::cpUrl('shipments/settings/general'));
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getCpNavItem(): ?array
	{
		$navItem = parent::getCpNavItem();
		if (! is_array($navItem)) {
			return null;
		}

		$navItem['label'] = Craft::t(self::HANDLE, 'nav.shipments');
		// Bare handle so any subpath under /admin/shipments/* keeps the section highlighted
		// (Craft's nav-selection uses str_starts_with on this URL).
		$navItem['url'] = self::HANDLE;

		$userService = Craft::$app->getUser();
		if ($userService->checkPermission(self::PERMISSION_VIEW)) {
			$navItem['subnav']['shipments'] = [
				'label' => Craft::t(self::HANDLE, 'nav.shipments'),
				'url' => 'shipments/shipments',
			];

			$attentionCount = $this->shipmentLineItems->getCachedAttentionCount();
			$navItem['subnav']['attention'] = [
				'label' => Craft::t(self::HANDLE, 'orderTab.attentionNeeded'),
				'url' => 'shipments/attention-needed',
				'badgeCount' => $attentionCount,
			];
		}

		if ($userService->checkPermission(self::PERMISSION_MANAGE_SETTINGS)) {
			$navItem['subnav']['settings'] = [
				'label' => Craft::t(self::HANDLE, 'nav.settings'),
				'url' => 'shipments/settings/general',
			];
		} elseif ($userService->checkPermission(self::PERMISSION_MANAGE_EMAILS)) {
			// Emails are their own item for someone who can edit them but not the other settings
			$navItem['subnav']['emails'] = [
				'label' => Craft::t(self::HANDLE, 'nav.emails'),
				'url' => 'shipments/settings/emails',
			];
		}

		return $navItem;
	}

	protected function createSettingsModel(): ?Model
	{
		return new Settings();
	}

	/**
	 * Recompute the denormalized `underAllocated` column on order save, since the shipment-side
	 * recompute only fires on shipment writes and order-side edits can leave it stale.
	 * Only completed orders are tracked, so carts bail before any DB lookup.
	 */
	private function recomputeUnderAllocationOnOrderSave(Event $event): void
	{
		$order = $event->sender;
		if (! $order instanceof Order || $order->id === null || ! $order->isCompleted) {
			return;
		}

		if (ElementHelper::isDraftOrRevision($order)) {
			return;
		}

		$this->trackedOrders->recomputeUnderAllocation($order);
	}

	/**
	 * Staff may have picked, packed or shipped a locking shipment's units.
	 */
	private function refuseOrderChangesInFulfillment(ModelEvent $event): void
	{
		/** @var Order $order */
		$order = $event->sender;
		$settings = $this->getSettings();
		if ($event->isNew || ! $order->isCompleted || ! $settings->lockOrdersInFulfillment) {
			return;
		}

		/** @var ShipmentQuery $shipmentQuery */
		$shipmentQuery = Shipment::find();
		/** @var Shipment|null $lockingShipment */
		$lockingShipment = $shipmentQuery
			->orderId($order->id)
			->shipmentStatus($settings->shipmentStatusesToLockOrders)
			->one();
		if ($lockingShipment === null) {
			return;
		}

		/** @var Order $savedOrder */
		$savedOrder = Order::find()->id($order->id)->status(null)->one();
		if ($this->lockedValues($savedOrder) === $this->lockedValues($order)) {
			return;
		}

		$order->addError('lineItems', Craft::t(self::HANDLE, 'order.changeLockedInFulfillment', [
			'status' => $lockingShipment->getStatusEnum()->label(),
		]));
		$event->isValid = false;
	}

	/**
	 * @return array{float, list<array{int|null, int|null, int, float, string}>}
	 */
	private function lockedValues(Order $order): array
	{
		$lineItems = collect($order->getLineItems())
			->map(fn (LineItem $lineItem): array => [$lineItem->id, $lineItem->purchasableId, $lineItem->qty, $lineItem->getSalePrice(), $lineItem->getOptionsSignature()])
			->sortBy(fn (array $line): int => $line[0] ?? PHP_INT_MAX)
			->values()
			->all();

		return [$order->getTotalPrice(), $lineItems];
	}

	/**
	 * Runs sync rather than queued so admins see shipments immediately after completing an
	 * order. Exceptions are swallowed: a create failure must not roll back order completion.
	 */
	private function createShipmentsOnOrderComplete(Event $event): void
	{
		$order = $event->sender;
		if (! $order instanceof Order || $order->id === null) {
			return;
		}

		if (ElementHelper::isDraftOrRevision($order)) {
			return;
		}

		if (! $this->getSettings()->autoCreateOnComplete) {
			return;
		}

		try {
			$this->shipments->createFor($order);
		} catch (Throwable $throwable) {
			Craft::error(
				"Shipments auto-create failed for order {$order->id}: " . $throwable->getMessage(),
				self::HANDLE,
			);
		}
	}

	private function advanceOrderStatusOnShipped(ShipmentStatusChangedEvent $event): void
	{
		// Only the edge into the shipped state can newly complete an order.
		$enteredShippedState = $event->toCode->advancesOrder()
			&& ! ($event->fromCode?->advancesOrder() ?? false);
		if (! $enteredShippedState) {
			return;
		}

		$orderId = $event->shipment->orderId;
		if ($orderId === null) {
			return;
		}

		// Queue so the order save runs after the shipment write commits, in its own transaction.
		Craft::$app->getQueue()->push(new AdvanceOrderStatusJob([
			'orderId' => $orderId,
			'suppressEmails' => $event->suppressEmails,
		]));
	}

	/**
	 * Mirrors an order's move in or out of `orderStatusesToCancelShipments` onto its shipments.
	 * Failures here are logged, not thrown: cancelling shipments must never roll back the
	 * admin's status change.
	 */
	private function cascadeShipmentCancellation(OrderStatusEvent $event): void
	{
		$cancellingStatuses = $this->getSettings()->orderStatusesToCancelShipments;
		if ($cancellingStatuses === []) {
			return;
		}

		$wasCancelling = in_array($event->orderHistory->getPrevStatus()?->handle, $cancellingStatuses, true);
		$isCancelling = in_array($event->orderHistory->getNewStatus()?->handle, $cancellingStatuses, true);
		if ($wasCancelling === $isCancelling) {
			return;
		}

		try {
			if ($isCancelling) {
				$this->shipments->cancelAllForOrder($event->order);
			} else {
				$this->shipments->restoreCancelledForOrder($event->order);
			}
		} catch (Throwable $throwable) {
			Craft::error(
				"Shipment cancellation cascade failed for order {$event->order->id}: " . $throwable->getMessage(),
				self::HANDLE,
			);
		}
	}

	/**
	 * On a Commerce order-status change into `orderStatusesToIgnore`, take the order out of the
	 * plugin's active fulfillment scope. Failures here are logged, not thrown: tracking must
	 * never roll back the admin's status change.
	 */
	private function onOrderStatusChange(OrderStatusEvent $event): void
	{
		$order = $event->order;
		if ($order->id === null) {
			return;
		}

		try {
			if (! $this->trackedOrders->isOrderStatusIgnored($order)) {
				return;
			}

			$trackedOrder = $this->trackedOrders->findForOrderId($order->id);
			if ($trackedOrder === null) {
				return;
			}

			$this->trackedOrders->markIgnored($order);
		} catch (Throwable $throwable) {
			Craft::error(
				"Tracked-order status-change handler failed for order {$order->id}: " . $throwable->getMessage(),
				self::HANDLE,
			);
		}
	}

	private function registerPostiePacking(): void
	{
		$this->postiePacking->registerListeners();

		Event::on(
			Rules::class,
			Rules::EVENT_REGISTER_RULES,
			function (RegisterShipmentRulesEvent $event): void {
				if (! $this->postiePacking->isAvailable()) {
					return;
				}

				$event->rules[] = new PostiePackingRule();
			},
		);
	}

	private function registerPermissions(): void
	{
		Event::on(
			UserPermissions::class,
			UserPermissions::EVENT_REGISTER_PERMISSIONS,
			static function (RegisterUserPermissionsEvent $event): void {
				$event->permissions[] = [
					'heading' => Craft::t(self::HANDLE, 'nav.shipments'),
					'permissions' => [
						self::PERMISSION_VIEW => [
							'label' => Craft::t(self::HANDLE, 'permission.viewShipments'),
							'nested' => [
								self::PERMISSION_CREATE_DELIVERY => [
									'label' => Craft::t('shipments', 'permission.createCarrierDeliveries'),
								],
								self::PERMISSION_VOID_DELIVERY => [
									'label' => Craft::t('shipments', 'permission.voidCarrierDeliveries'),
								],
								self::PERMISSION_DOWNLOAD_DOCUMENTS => [
									'label' => Craft::t('shipments', 'permission.downloadCarrierDocuments'),
								],
								self::PERMISSION_EDIT => [
									'label' => Craft::t(self::HANDLE, 'permission.editShipments'),
								],
								self::PERMISSION_TRANSITION => [
									'label' => Craft::t(self::HANDLE, 'permission.transitionStatuses'),
								],
								self::PERMISSION_DELETE => [
									'label' => Craft::t(self::HANDLE, 'permission.deleteShipments'),
								],
								self::PERMISSION_PUSH => [
									'label' => Craft::t(self::HANDLE, 'permission.pushToIntegrations'),
								],
							],
						],
						self::PERMISSION_MANAGE_INTEGRATIONS => [
							'label' => Craft::t(self::HANDLE, 'permission.manageIntegrations'),
						],
						self::PERMISSION_MANAGE_EMAILS => [
							'label' => Craft::t(self::HANDLE, 'permission.manageEmails'),
						],
						self::PERMISSION_MANAGE_SETTINGS => [
							'label' => Craft::t(self::HANDLE, 'permission.manageSettings'),
						],
					],
				];
			},
		);
	}

	private function registerElementType(): void
	{
		Event::on(
			Elements::class,
			Elements::EVENT_REGISTER_ELEMENT_TYPES,
			static function (RegisterComponentTypesEvent $event): void {
				$event->types[] = Shipment::class;
			},
		);
	}

	/**
	 * Registers the Shipment GraphQL interface + root queries so headless front-ends can
	 * read shipments via `{shipments { ... }}`.
	 */
	private function registerGraphQl(): void
	{
		Event::on(
			Gql::class,
			Gql::EVENT_REGISTER_GQL_TYPES,
			static function (RegisterGqlTypesEvent $event): void {
				$event->types[] = ShipmentGqlInterface::class;
			},
		);

		Event::on(
			Gql::class,
			Gql::EVENT_REGISTER_GQL_QUERIES,
			static function (RegisterGqlQueriesEvent $event): void {
				$event->queries = array_merge(
					$event->queries,
					ShipmentGqlQuery::getQueries(),
				);
			},
		);

		Event::on(
			Gql::class,
			Gql::EVENT_REGISTER_GQL_SCHEMA_COMPONENTS,
			static function (RegisterGqlSchemaComponentsEvent $event): void {
				$event->queries[Craft::t(self::HANDLE, 'nav.shipments')] = [
					'shipments.read' => [
						'label' => Craft::t(self::HANDLE, 'gql.queryShipments'),
					],
				];
			},
		);
	}

	private function registerCraftVariable(): void
	{
		Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, static function (Event $event): void {
			/** @var CraftVariable $variable */
			$variable = $event->sender;
			$variable->attachBehavior(self::HANDLE, CraftVariableBehavior::class);
		});
	}

	/**
	 * Wire up `Order::find()->with(['shipments'])` eager-loading. Craft doesn't know Order can
	 * have shipments; we teach it via `Element::EVENT_REGISTER_EAGER_LOADING_MAP`.
	 */
	private function registerOrderEagerLoadingMap(): void
	{
		Event::on(
			Order::class,
			Element::EVENT_DEFINE_EAGER_LOADING_MAP,
			static function (DefineEagerLoadingMapEvent $event): void {
				if ($event->handle !== 'shipments') {
					return;
				}

				$orderIds = array_values(array_filter(array_map(
					static fn (mixed $sourceElement): ?int => $sourceElement instanceof Order ? $sourceElement->id : null,
					$event->sourceElements,
				)));

				if ($orderIds === []) {
					$event->elementType = Shipment::class;
					$event->map = [];
					$event->handled = true;
					return;
				}

				/** @var list<array{source: int, target: int}> $map */
				$map = (new Query())
					->select([
						'source' => 'orderId',
						'target' => 'id',
					])
					->from(Table::SHIPMENTS)
					->where([
						'orderId' => $orderIds,
					])
					->all();

				$event->elementType = Shipment::class;
				$event->map = $map;
				$event->handled = true;
			},
		);
	}

	private function registerProjectConfigHandlers(): void
	{
		Craft::$app->getProjectConfig()
			->onAdd(Integrations::CONFIG_INTEGRATIONS_KEY . '.{uid}', $this->integrations->handleChangedIntegration(...))
			->onUpdate(Integrations::CONFIG_INTEGRATIONS_KEY . '.{uid}', $this->integrations->handleChangedIntegration(...))
			->onRemove(Integrations::CONFIG_INTEGRATIONS_KEY . '.{uid}', $this->integrations->handleDeletedIntegration(...))
			->onAdd(ShipmentFieldLayouts::CONFIG_FIELD_LAYOUT_KEY, $this->shipmentFieldLayouts->handleChangedFieldLayout(...))
			->onUpdate(ShipmentFieldLayouts::CONFIG_FIELD_LAYOUT_KEY, $this->shipmentFieldLayouts->handleChangedFieldLayout(...))
			->onRemove(ShipmentFieldLayouts::CONFIG_FIELD_LAYOUT_KEY, $this->shipmentFieldLayouts->handleDeletedFieldLayout(...))
			->onAdd(self::CONFIG_SETTINGS_KEY, $this->trackedOrders->handleChangedSettings(...))
			->onUpdate(self::CONFIG_SETTINGS_KEY, $this->trackedOrders->handleChangedSettings(...));

		Event::on(
			ProjectConfig::class,
			ProjectConfig::EVENT_REBUILD,
			$this->onRebuildProjectConfig(...),
		);
	}

	private function onRebuildProjectConfig(RebuildConfigEvent $event): void
	{
		$integrationsConfig = [];
		foreach ($this->integrations->getAllIntegrations() as $allIntegration) {
			if ($allIntegration->uid === null) {
				continue;
			}

			$integrationsConfig[$allIntegration->uid] = $allIntegration->getConfig();
		}

		$event->config['shipments']['integrations'] = $integrationsConfig;

		$layout = $this->shipmentFieldLayouts->getFieldLayout();
		if ($layout->uid !== null) {
			$event->config['shipments']['shipmentFieldLayout'] = [
				$layout->uid => $layout->getConfig() ?? [],
			];
		}
	}

	private function registerCpUrlRules(): void
	{
		Event::on(
			UrlManager::class,
			UrlManager::EVENT_REGISTER_CP_URL_RULES,
			$this->registerCpUrlRulesHandler(...),
		);
	}

	private function registerCpUrlRulesHandler(RegisterUrlRulesEvent $event): void
	{
		$event->rules['shipments/settings/general'] = self::HANDLE . '/settings/edit';
		$event->rules['shipments/settings/shipment-fields'] = self::HANDLE . '/shipment-fields/edit';
		$event->rules['shipments/settings/emails'] = self::HANDLE . '/emails/index';
		$event->rules['shipments/settings/emails/new'] = self::HANDLE . '/emails/edit';
		$event->rules['shipments/settings/emails/<id:\d+>'] = self::HANDLE . '/emails/edit';
		$event->rules['shipments/settings/integrations'] = self::HANDLE . '/integrations/index';
		$event->rules['shipments/settings/integrations/new'] = self::HANDLE . '/integrations/edit';
		$event->rules['shipments/settings/integrations/<id:\d+>'] = self::HANDLE . '/integrations/edit';
		$event->rules['shipments/settings/integrations/<id:\d+>/status-maps'] = self::HANDLE . '/integrations/status-maps';
		$event->rules['shipments'] = [
			'template' => self::HANDLE . '/_cp/shipment/_index',
		];
		$event->rules['shipments/shipments'] = [
			'template' => self::HANDLE . '/_cp/shipment/_index',
		];
		$event->rules['shipments/shipments/<id:\d+>'] = self::HANDLE . '/shipments/edit';
		$event->rules['shipments/shipments/create-shipment'] = self::HANDLE . '/shipments/create-shipment';
		$event->rules['shipments/attention-needed'] = self::HANDLE . '/attention/index';

		$event->rules['POST shipments/api/shipments/<id:\d+>'] = self::HANDLE . '/api/update';
	}

	private function registerOrderEditTemplateHook(): void
	{
		Event::on(
			View::class,
			View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE,
			$this->registerShipmentsTab(...),
		);

		Craft::$app->getView()->hook('cp.commerce.order.content', $this->renderShipmentsTabContent(...));
	}

	private function registerShipmentsTab(TemplateEvent $event): void
	{
		// Scope to the Commerce order edit template; otherwise any page that injects `tabs`
		// and has an `order` in scope would also pick up our shipments tab.
		if ($event->template !== 'commerce/orders/_edit') {
			return;
		}

		if (! Craft::$app->getUser()->checkPermission(self::PERMISSION_VIEW)) {
			return;
		}

		if (! array_key_exists('order', $event->variables) || ! array_key_exists('tabs', $event->variables)) {
			return;
		}

		$order = $event->variables['order'];
		if (! $order instanceof Order || $order->id === null) {
			return;
		}

		// A warning icon, on the same test as the Attention page, for items still waiting on a shipment
		$trackedOrderRecord = $this->trackedOrders->findForOrderId($order->id);
		$needsShipments = $order->isCompleted
			&& ! $this->trackedOrders->isOrderStatusIgnored($order)
			&& $trackedOrderRecord?->state === TrackedOrderState::Active->value
			&& $trackedOrderRecord->underAllocated === TrackedOrderUnderAllocated::Yes->value;
		$icon = $needsShipments ? '⚠️' : '🚚';

		$count = count($this->shipments->findByOrderId($order->id));
		$label = $count > 0
			? Craft::t(self::HANDLE, 'orderTab.tabLabelWithCount', [
				'icon' => $icon,
				'count' => $count,
			])
			: Craft::t(self::HANDLE, 'orderTab.tabLabel', [
				'icon' => $icon,
			]);

		$tabs = $event->variables['tabs'];
		if (! is_array($tabs)) {
			return;
		}

		$tabs['shipments-shipments'] = [
			'label' => $label,
			'url' => '#orderShipmentsTab',
			'class' => null,
		];
		$event->variables['tabs'] = $tabs;
	}

	/**
	 * @param array<string, mixed> $context
	 */
	private function renderShipmentsTabContent(array &$context): string
	{
		if (! Craft::$app->getUser()->checkPermission(self::PERMISSION_VIEW)) {
			return '';
		}

		$order = $context['order'] ?? null;
		if (! $order instanceof Order || $order->id === null) {
			return '';
		}

		$shipments = $this->shipments->findByOrderId($order->id);
		$trashedShipmentsCount = count($this->shipments->findTrashedByOrderId($order->id));
		$unallocatedPool = $this->shipmentLineItems->remainingPoolFor($order);
		$suggestedGroups = $this->suggestedStagingGroups($order, $shipments, $unallocatedPool);

		$trackedOrderRecord = $this->trackedOrders->findForOrderId($order->id);
		// self-heal: shipments exist but the tracked-orders row is missing (out of sync).
		// insert one now (state='active') so an absent row isn't read as 'ignored'.
		if ($trackedOrderRecord === null && $shipments !== []) {
			$trackedOrderRecord = $this->trackedOrders->evaluateAndUpsert($order);
		}

		$isOrderStatusIgnored = $this->trackedOrders->isOrderStatusIgnored($order);

		// Ignore an order active from before its status joined the list, since staff can't turn off a locked switch
		if ($isOrderStatusIgnored && $trackedOrderRecord?->state === TrackedOrderState::Active->value) {
			$this->trackedOrders->markIgnored($order);
			$this->shipmentLineItems->invalidateAttentionCount();
			$trackedOrderRecord->state = TrackedOrderState::Ignored->value;
		}

		$isTracked = $trackedOrderRecord !== null;
		$trackedState = $trackedOrderRecord?->state ?? 'ignored';
		$trackedShippable = $trackedOrderRecord?->shippable ?? $this->trackedOrders->resolveShippable($order)->value;

		$view = Craft::$app->getView();
		$view->registerAssetBundle(ShipmentsCpAsset::class);

		return $view->renderTemplate(self::HANDLE . '/_cp/order/shipments-tab', [
			'order' => $order,
			'shipments' => $shipments,
			'trashedShipmentsCount' => $trashedShipmentsCount,
			'unallocatedPool' => $unallocatedPool,
			'suggestedGroups' => $suggestedGroups,
			'trackedState' => $trackedState,
			'trackedShippable' => $trackedShippable,
			'isOrderStatusIgnored' => $isOrderStatusIgnored,
			'isTracked' => $isTracked,
			// Shipments the Create shipments modal can add units to: not cancelled, unlocked items and no carrier label
			'addableShipments' => array_values(array_filter($shipments, fn (Shipment $shipment): bool => $shipment->getStatusEnum() !== Status::Cancelled
				&& $this->shipments->lineItemsLockReason($shipment) === null
				&& ! $this->deliveries->getLatestForShipment((int) $shipment->id) instanceof Delivery)),
			'ignoredLineItems' => array_map(static fn (array $ignoredLineItem): array => [
				'qty' => $ignoredLineItem['qty'],
				'user' => $ignoredLineItem['userId'] !== null ? Craft::$app->getUsers()->getUserById($ignoredLineItem['userId']) : null,
				'date' => DateTimeHelper::toDateTime($ignoredLineItem['date']),
			], $this->trackedOrders->ignoredLineItemsFor((int) $order->id)),
		], View::TEMPLATE_MODE_CP);
	}

	/**
	 * @param list<\fostercommerce\shipments\elements\Shipment> $existingShipments
	 * @param array<int, int> $unallocatedPool
	 * @return list<array<int, int>>
	 */
	private function suggestedStagingGroups(Order $order, array $existingShipments, array $unallocatedPool): array
	{
		if ($existingShipments !== []) {
			return [];
		}

		if (! $order->isCompleted) {
			return [];
		}

		if ($unallocatedPool === []) {
			return [];
		}

		/** @var Commerce $commerce */
		$commerce = Commerce::getInstance();
		$defaultOrderStatusId = $commerce->getOrderStatuses()->getDefaultOrderStatusId($order->storeId);
		if ($defaultOrderStatusId === null || $order->orderStatusId !== $defaultOrderStatusId) {
			return [];
		}

		$groups = [];
		foreach ($this->rules->planFor($order) as $shipmentPlan) {
			$groupRow = [];
			foreach ($shipmentPlan->lineItemQtys as $lineItemId => $qty) {
				if ($qty <= 0) {
					continue;
				}

				$groupRow[$lineItemId] = $qty;
			}

			if ($groupRow !== []) {
				$groups[] = $groupRow;
			}
		}

		return $groups;
	}
}
