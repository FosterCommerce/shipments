# Creating shipments

How shipments come into existence.

## Three ways

1. **Automatically, when the order completes.** The rules engine runs every time a Commerce order completes and creates one or more shipments. No clicking.
2. **Manually, from the order's Shipments tab.** An admin opens the order, picks how many of each line item go on each shipment, and saves. Use this when auto-creation is off, when an order completed before you turned auto-creation on, or when you want finer control.
3. **Programmatically.** A console command, queue job, or REST API call creates the shipments. Your developers set this up.

## Automatic creation

Turn it on at **Shipments -> Settings -> General -> Automatic shipment creation**. When on, the plugin reacts to the order-complete event and:

1. Checks if the order already has any non-trashed shipments. If yes, stops. Safe to run twice.
2. Runs the rules from the **Grouping source** setting and produces a list of planned shipments.
3. Saves each one in `new` status.
4. Adds a "shipment created" row to history.
5. Fires the status-change event so emails and integration pushes can react.

The default grouping is **One shipment group per order**: every order gets one shipment covering every line item. Change the setting if your store needs splits.

### Grouping source: Craft Commerce inventory state

Splits the shipment into two buckets: items that are in stock at order time, and items that are backordered. For each bucket you choose **ship together** (one shipment for the whole bucket) or **one shipment per line item**. A line item that's partly in stock follows the **Quantity split mode** setting: `split` lets it appear in both buckets with partial quantities, `atomic` keeps the whole line item in the backorder bucket.

### Grouping source: Commerce line-item status

Define shipment groups in settings. Each group has a name, a mode (ship together or one per line item), and a list of Commerce line-item status handles. Line items whose status isn't in any group fall through to the single-shipment rule.

### Grouping source: Commerce shipping category

Define shipment groups in settings, keyed by Commerce **Shipping category**. Each group has a mode (ship together or one per line item) and a list of shipping-category handles. Use this when physical shipping constraints drive the split, for example LTL freight items that can't mix with parcel, hazmat items that need a dedicated carrier, or oversized goods that go via a different service. Line items whose category isn't in any group fall through to the single-shipment rule.

### Grouping source: Postie box packing

Available when [Verbb Postie](https://verbb.io/craft-plugins/postie) is installed. Creates **one shipment per box** from Postie's checkout packing.

### Guardrails

- Line items matching **Line item statuses to ignore** are skipped by every rule and don't count as unallocated.
- Line items of a product type in **Product types to ignore** are skipped the same way. Use it for products that never ship, such as services or downloads.
- If units on the order aren't on a shipment, the shipment still saves and the notice lists those units, unless the order's status is in **Order statuses to ignore**. Tracked orders also appear on the [**Attention needed** page](./attention-page.md).
- Auto-creation runs on every completed order while **Create shipments automatically on order completion** is on. To stop auto-creation for orders in a hold or fraud-review status, add those statuses to **Order statuses to ignore**. Matching orders get no new shipments, and any shipments they already have stay as they are unless the status is also listed under **Order statuses that cancel shipments**.

## Manual staging

Open any completed order's **🚚 Shipments** tab. If the order has line items that aren't on a shipment yet, the tab shows ⚠️ instead of 🚚, and a yellow box lists them with their quantities. Click its **Create shipments** button to open the form:

- One new shipment holds every remaining unit, or the split the rules engine suggested.
- Each line item has a quantity input, with how many remain beside it ("of 3").
- **Split into another shipment** adds another shipment; **Remove** takes one away.
- When the order has a shipment that can still change (not canceled, locked, or carrying a carrier label), each group has a **Shipment** menu. Pick **New shipment**, or an existing shipment to add the units to it. The button then reads **Save N shipments**.

Each line item shows its SKU and options under its description, here and on the shipment's page, so line items that share a description can be told apart. Options whose names start with `_` are hidden.

The new shipments can take all of what remains or part of it. The form says how many items are left to allocate, and those stay in the yellow box for later. Placing more than remains shows how many are over, in red, and keeps the create button disabled. The button names how many shipments it creates.

### Ignoring items

When some of an order's items went out without Shipments, click **Ignore items** in the yellow box. Shipments counts them as allocated outside a shipment, so the tab and the Attention page stop flagging the order. The ignored items stay listed on the tab, each with who ignored it and when, and **Stop ignoring** puts them back.

**Ignore items** covers only the quantities uncovered at that moment. Items added to the order later still need a shipment.

## Changing a shipment's items

On the shipment's page, change a line item's quantity and click **Save line items**. A quantity can rise by as many units as the order has left to allocate. Quantities are read-only while the shipment has a locking status, a carrier label or a parcel an integration reported, or after an integration that can't take item changes receives it. To change items then, cancel the shipment and create a new one.

## Concurrency

Only one change to an order's shipments runs at a time. A second save waits for the first, then checks quantities against what remains. If the two together place more than the order has, the second save fails. If the first save is still running after 10 seconds, the second fails with “Order {reference} is being changed by another update. Try again in a moment.”

## Console

One console command creates shipments:

```sh
./craft shipments/shipments/rebuild 1234
```

Runs the rules engine for one order. Same safe-to-run-twice rule: does nothing if shipments already exist.

## Canceled shipments

A canceled shipment no longer covers its items. The order's Shipments tab lists canceled shipments in a collapsed group under the others, and the yellow box shows their items as not on a shipment while the order is open.

## Order requires shipping

At the top of the order's Shipments tab there's a **Order requires shipping** lightswitch. It answers one question: does this order have anything to ship?

- **On**: the plugin treats the order as in scope. Staging form is visible, auto-creation runs when the order completes, the order can appear on the Attention page if its shipments don't cover everything.
- **Off**: the plugin leaves the order alone. The staging form is hidden, the order drops off the Attention page, and its shipments show faded. Any shipments it already has stay as they are.

The switch flips on automatically the first time the plugin creates shipments for the order, so you rarely need to touch it. Flip it manually when:

- You want the plugin to manage an older order that predates install, or an order that completed before you turned auto-creation on.
- You want to tell the plugin "this order doesn't need shipping" (a custom one-off, a digital bundle, a mis-ordered test).

Flipping the switch off asks you to confirm first. It only changes whether the plugin tracks the order; the order's shipments are left untouched either way.

If the order's Commerce status is in the plugin's **Order statuses to ignore** setting, the switch is locked off. Change the order's status or remove the handle from the setting to re-enable fulfillment for this order.

The switch is also locked off when none of the order's line items need shipping, which happens when they all sit in an ignored line item status or an ignored product type. An order of services alone lands here, and there is nothing to allocate to a shipment even with the switch on. To ship something on that order, add a line item the plugin doesn't skip.

Turning **Order requires shipping** off, or an order moving into an ignored status, never deletes shipments.

## Deleting a shipment

**Delete** on the shipment's box, or in the shipment page's gear menu, moves the shipment to the trash. It disappears from the tab, and its quantity returns to the unallocated pool. A bar under the shipments restores trashed ones. Restoring checks that the order still has that quantity free, and fails if other shipments took it in the meantime.

A trashed shipment keeps its history and integration references.
