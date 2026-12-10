# Troubleshooting

Common problems, by symptom. If nothing here fits, check the logs (`storage/logs/`) for the `shipments` category.

## Shipments aren't auto-creating on order complete

Check:

1. **Shipments -> Settings -> General -> Automatic shipment creation** is on.
2. The order is actually *completed*, not a cart. An order is complete when Commerce has flipped it past checkout.
3. The order's status is the Commerce default for its store. Orders that complete into a non-default status (held, fraud review) don't auto-create, on purpose.
4. The order has line items that aren't ignored. If every line item matches **Line item statuses to ignore** or **Product types to ignore**, the rules engine has nothing to work with. For an order of services or downloads only, that's the intended outcome.
5. Nothing in your project broke the creation. Check the Craft log for exceptions in the `shipments` category; a custom extension listening for new shipments can throw and block creation.

Workaround: stage from the order tab by hand, or run `./craft shipments/shipments/rebuild 1234`.

## "This order is not fully allocated" notice won't go away

Every non-ignored line item has to be fully covered by the order's enabled shipments. Check the bullet list under the notice to see which line items still have quantity.

Check:

1. Disabled shipments don't count. If you disabled one, its quantity went back to the pool. Re-enable it (Shipment detail page -> sidebar -> Enabled lightswitch) or stage a new shipment for the remaining quantity.
2. Trashed shipments don't count either. Restore from Craft's trash, or stage a fresh one.
3. If the math looks wrong, check **Shipments -> Settings -> General -> Line item statuses to ignore** and **Product types to ignore**. Line items matching either don't count as unallocated.

## Save button stuck disabled on the staging form

The Save button only lights up when every line item's total across all groups equals the remaining quantity exactly. Watch the **Remaining** column per line item; you want it to read `0` for every line item before Save enables.

Common causes:

- Over-allocated one line item (negative Remaining). Drop the quantity in one of the groups.
- Under-allocated another (positive Remaining). Add quantity to a group.
- Added a line item that isn't in the remaining pool. The form shouldn't let you, but stale page state can sneak through; reload.

## Email isn't sending on a status change

Check:

1. The email is **Enabled** (the lightswitch on the email edit page).
2. The email has a **Transition trigger** checked for the status you're changing to. Triggers are on the email's **Triggers** tab.
3. The shipment actually changed to a code with a trigger. Editing and saving without changing status doesn't fire anything.
4. Craft's queue is running. `./craft queue/run`. If the queue is stalled, emails pile up there.
5. If the email has an HTML template path, the template still exists. A missing template fails the job with a log error.
6. Every recipient renders to a valid address. One invalid address fails the whole send; check the log for render errors.
7. For **Customer** recipients: the order has a customer email, or an `EVENT_DEFINE_CUSTOMER_RECIPIENTS` handler sets recipients. Otherwise the send job fails with an error.

Inspect queued jobs: **Utilities -> Queue Manager**. Look for the email send jobs; failed ones show the error.

## Shipment disappears from the order tab

You either disabled it or deleted it. Disabled still shows on the tab with a "Disabled" pill. Deleted (soft-delete) doesn't; it's in Craft's trash.

Restore:

- Disabled: open the shipment edit page (you can find it if you know the reference, or from the Shipments index with status filter set to include disabled) and flip the Enabled lightswitch back on.
- Trashed: **Shipments** index -> source dropdown -> "Trashed". Select the shipment -> Actions -> Restore. Runs the over-allocation check before restoring.

## Re-enabling a disabled shipment throws "would over-allocate"

While the shipment was disabled, its quantity went back to the pool. Someone used that quantity on a new shipment. Re-enabling would push the total over what was ordered.

Fix: disable or delete the newer shipment first, then re-enable the original. Or keep the newer one and leave the original disabled.

## Integration push fails

Open the shipment's Details tab and look at the last push error. Common messages:

- **Authorization error from the remote**: credentials are wrong. Check the integration's settings and env vars.
- **Signature mismatch on a webhook** (inbound): the webhook secret doesn't match the vendor's configuration.
- **4xx from the remote**: the remote rejected the payload. Usually a mapping or payload format issue; see [custom providers](../dev-guide/custom-providers.md) for your provider.

Retry behavior:
- A normal integration error lets Craft's queue retry on its default schedule.
- A permanent integration error marks the job failed and stops retrying. Find it in the queue, fix the root cause, and requeue.

## An integration webhook isn't changing the shipment

The inbound webhook is sending a code the plugin doesn't have a mapping for. Unmapped codes are skipped: the shipment's status doesn't change, and nothing is recorded.

Fix: go to the integration's status-mapping editor, add a row mapping the external code to one of the plugin's statuses, and save. Resend the webhook.

If you don't know what the external code means, ask the vendor. Don't map a code you don't understand; you'll misroute shipments.

## CP actions say "Permission denied"

Your user group doesn't have the permission that action needs. Options:

- Ask an admin to grant the permission. See the [permissions guide](./permissions.md) for the mapping.
- Become an admin. Admins bypass all checks.

## GraphQL returns empty for `shipments`

Check:

1. The GraphQL schema has the `shipments.read` component granted. **GraphQL -> Schemas -> {schema} -> Shipments -> Query shipments**.
2. You're hitting the right site. Shipments aren't per-site; they all live under the primary site, but GraphQL queries still scope by the schema's site.
3. You're querying through the endpoint that uses your schema's token. Anonymous schemas usually don't have `shipments.read`.

## Order dropped off the Attention page after a status change

The order's status moved into one listed under **Shipments -> Settings -> General -> Order statuses to ignore**. The plugin reads those statuses as "this order doesn't need shipping," so it stops showing the order on the Attention page. That alone does not touch the order's shipments. If the same status is also listed under **Order statuses that cancel shipments**, the shipments are canceled as well; see [all my shipments went to Canceled at once](#all-my-shipments-went-to-canceled-at-once).

To bring the order back, either change its status to one that isn't on the ignore list, or remove the status from the setting, then turn **Order requires shipping** back on.

## All my shipments went to Canceled at once

The order's status moved into one listed under **Shipments -> Settings -> General -> Order statuses that cancel shipments**. The plugin canceled every shipment on the order that wasn't `shipped` and had no active carrier delivery, and each one's **Status history** tab records the order as the cause.

To undo it, move the order to a status that isn't on that list. Each shipment the cascade canceled goes back to the status it held before. Shipments that were already canceled stay canceled: the plugin only restores the ones it canceled itself.

If a shipment doesn't come back, check its **Status history**. A status change written after the cancellation, by an admin or by an integration, takes that shipment out of scope for the restore.

## Order's lightswitch is grayed out

Two settings lock it off:

- The order's current Commerce status is in **Shipments -> Settings -> General -> Order statuses to ignore**. Change the order's status, or remove the handle from the setting.
- None of the order's line items need shipping, because each one sits in an ignored line item status or an ignored product type. Both lists are under **Shipments -> Settings -> General**. An order of services alone lands here; see [Order requires shipping](./creating-shipments.md#order-requires-shipping).

## An inbound webhook says it updated my shipment but nothing changed

The plugin saves the incoming event but won't change the shipment's status in two cases:

- The shipment is disabled.
- The order is marked as not requiring shipping: its **Order requires shipping** switch is off, or its status is on the ignore list.

Your developer can see the details in the Craft log under the `shipments` category. To fix:

1. If the shipment is disabled, turn it back on from its edit page. If the order is marked as not requiring shipping, turn **Order requires shipping** back on (or change the order's status off the ignore list). When that switch is grayed out, see [Order's lightswitch is grayed out](#orders-lightswitch-is-grayed-out).
2. Ask the carrier or service to re-send the latest update, or set the status by hand.

## Nothing here matches

Gather: the Craft log (`storage/logs/web-<date>.log`), the queue state (**Utilities -> Queue Manager**), the action you took, and the expected versus actual outcome. Attach to an issue.
