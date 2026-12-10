# Template hooks

Hooks on the shipment page, for adding markup from a plugin or module.

Each hook receives the template's variables as `$context`, including `shipment` and `order`.

| Hook | Renders | Extra context |
|------|---------|---------------|
| `cp.shipments.shipment.address` | In the sidebar, under the shipping address | |
| `cp.shipments.delivery.shipping-method` | Under the pickup date in **Rates**, shown while a delivery provider is enabled and the shipment has no carrier label and isn't Shipped or Cancelled | |
| `cp.shipments.delivery.header` | In the package header, before its actions, while the shipment has a carrier label or a parcel an integration reported (check `delivery.isReported`) and the user has `shipments-downloadDocuments` | `delivery` |
| `cp.shipments.delivery` | In the package, after its line items, while the shipment has a carrier label or a parcel an integration reported (check `delivery.isReported`) | `delivery` |
| `shipments.delivery.document-actions` | In each package row, or in the package header when the label has one package, when the user has `shipments-downloadDocuments`. Returned markup replaces **Download** and **Print**; an empty string keeps them | `delivery`, `document` |

## Example

```php
use Craft;
use craft\helpers\Html;
use fostercommerce\shipments\elements\Shipment;

Craft::$app->getView()->hook(
    'cp.shipments.delivery.shipping-method',
    static function (array $context): string {
        /** @var Shipment $shipment */
        $shipment = $context['shipment'];

        return Html::tag('p', $shipment->reference, ['class' => 'light']);
    },
);
```
