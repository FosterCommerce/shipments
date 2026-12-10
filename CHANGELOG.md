# Changelog

> **WIP.** This file is in flux until the first tagged release. Skip it in code reviews.

## Unreleased

> [!WARNING]
> After updating, run `craft up` locally and commit the removed `config/project/shipments/emails` files.

> [!TIP]
> Shipments are now searchable by shipping address and shipping method. To index existing shipments, run `craft shipments/shipments/reindex`.

### Added
- Added a body editor and variables to shipment emails, including the order's own fields.
- Added a “Preview” tab to shipment emails, with a test send.
- Added a “Duplicate” button to the email list.
- An email without a template path renders its body in Craft's HTML email template, as Craft's own messages do.
- Added `Emails::EVENT_BEFORE_SEND_EMAIL`, which can change a shipment email's recipients or content, or skip it.
- Added `Emails::EVENT_DEFINE_CUSTOMER_RECIPIENTS`, for changing a Customer email's recipients.
- Added the `shipments/shipments/reindex` console command, which re-indexes every shipment for search.
- Added the `cp.shipments.delivery.header` template hook, for markup in a carrier label's package header.
- Added a “Shipments -> Emails” nav item for people who can manage emails but not the plugin's other settings.
- Added each line item's options under its description on the order's Shipments tab, the shipment edit page and its Delivery tab, so lines that share a description can be told apart.
- Added `lockOrdersInFulfillment` and `shipmentStatusesToLockOrders` settings (UI: “Lock orders in fulfillment”, “Shipment statuses that lock orders”), which lock a completed order's line items and total while a shipment on it has a listed status, and lock that shipment's line items.
- Added a `productTypesToIgnore` setting, so line items of product types that never ship (services, downloads) are left out of shipments and don't count as unallocated.
- Added an `orderStatusesToCancelShipments` setting (UI: **Order statuses that cancel shipments**).
- Added the order's unallocated line items to a shipment's Line items tab, so they can be added to that shipment.
- Added a “Set status” bulk action to the Shipments index.
- Added a “Suppress emails” option when changing a shipment's status, on the shipment edit page and the “Set status” bulk action.
- Added a “Set shipments to Shipped when a carrier delivery is created” setting.
- Added “Pickup Date” to the shipment's Delivery tab.
- Added “Shipping charged” to the shipment edit page.
- Added `Shipping::EVENT_DEFINE_QUOTE_PRICE` and `Shipping::EVENT_DEFINE_QUOTE_FINGERPRINT` events.
- Added template hooks to the shipment page, including `cp.shipments.shipment.address` under the shipping address.
- Added a `postie-packing` grouping source, available when Verbb Postie is installed. Creates one shipment for each box packed by Postie, or one shipment for the whole order if no packing data is available.

- First-class `Shipment` element with its own status sources, element index, bulk actions, field layouts, and GraphQL type.
- Single fixed-vocabulary `Status` enum (`new`, `in_progress`, `on_hold`, `fulfilled`, `shipped`, `cancelled`), with a per-integration mapping table translating external codes into it. `shipped` advances the order.
- `Shipments::applyTransition()` as the single canonical status-write path; CP edits, bulk actions, REST API, and webhooks all route through it.
- Order auto-advance: reaching `shipped` advances the shipment's Commerce order to the handle configured in `autoAdvanceOrderStatusHandle`, via `AdvanceOrderStatusJob`.
- Granular permissions: `shipments-viewShipments`, `shipments-editShipments`, `shipments-transitionShipments`, `shipments-deleteShipments`, `shipments-pushShipments`, `shipments-manageIntegrations`, `shipments-manageEmails`, `shipments-manageSettings`.
- Attention page listing under-allocated completed orders, with date-range filtering.
- Transition emails: bind any email to any `toCode` transition. Enqueues inside the status-change transaction so notifications are durable with the write.
- `Shipments::EVENT_BEFORE_CREATE_SHIPMENTS`, `EVENT_AFTER_CREATE_SHIPMENTS`, and `EVENT_SHIPMENT_STATUS_CHANGED` events for extending the write path.
- `WebhookSigning` trait with hex and base64 HMAC helpers using constant-time compare.
- `PermanentIntegrationException` to mark a push job non-retryable; plain `IntegrationException` lets Craft's queue retry.
- REST API: `POST /shipments/api/shipments/{id}` for status / tracking updates. Accepts `integrationHandle` and `externalCode` so history rows record where the change came from.
- Read-only GraphQL: `shipments(...)` query with eager-loadable `order`, `lineItems`, `integrationReferences`.
- CSV export via `Shipments::findForExport(ShipmentExportQuery)`.
- Tracked orders: a `shipments_tracked_orders` table records which orders the plugin is actively watching for fulfillment. Orders without a row are invisible to the Attention page, so historical pre-install orders no longer flood it.
- Per-order **Order requires shipping** lightswitch on the order's Shipments tab. Turning it off cascade-disables every enabled shipment on the order and drops it off the Attention page.
- `orderStatusesToIgnore` plugin setting (UI: **Order statuses to ignore**). Orders whose Commerce status is in this list are auto-untracked on status change. Existing shipments are left intact. Adding a handle to the setting runs a one-time retroactive sweep of orders currently in that status.

### Changed
- The order's Shipments tab is more compact. Each shipment's reference links to it, and its line items show the SKU and options on one line.
- An order's shipments show faded while “Order requires shipping” is off.
- The shipment page has two tabs. **Shipment** shows the shipment as one package, then its rates; **History** shows status changes and integration references. The Delivery, Line items, Integration references and Status history tabs are gone.
- The status, shipping address and notes are in the shipment page's sidebar.
- An order's Shipments tab shows ⚠️ in place of 🚚 while it has items on no shipment.
- The shipment page's “Create delivery” button reads “Book with {carrier}”, naming the selected rate's carrier.
- Suppress emails and the status change note show only after the status changes, and Suppress emails only when the new status sends an email.
- A shipment's package shows its carrier, tracking and date in its header, the same for typed-in tracking, integrations and carrier labels, then each label package and the line items. Its actions (Enter tracking details, Void, Retrieve documents) are in a menu. Earlier voided and failed carrier requests are collapsed under it.
- Shipments now stores emails in each environment's database instead of project config.
- An email's HTML template path is now optional.
- Only admins can now add or change Twig in an email's subject and recipients, or environment variables in its recipients.
- Saving an email now validates its language, template paths and literal addresses.
- Shipments now requires Craft Commerce 5.7 or later.
- The “Order requires shipping” switch is locked off on an order whose line items are all skipped, and turning it on is rejected.
- Replaced the user-editable `ShipmentStatus` model with a fixed enum.
- Plugin settings moved off `settingsHtml()` to a custom CP route (the delta wrapper on the default form silently strips POST).
- Staging submissions serialize via `Craft::$app->getMutex()` per-order, and `applyTransition` serializes per-shipment while re-reading canonical state under the lock.
- Shipment reference allocation (`{orderRef}-sNNN`) retries once on `DuplicateShipmentReferenceException` for concurrent creates on the same order.
- Transition emails are enqueued via a DB-backed queue event fired inside the DB transaction, making the push atomic with the status write.
- Status history records the source integration handle and the external code it sent on every transition, with batched user/integration lookups to avoid N+1s.

### Removed
- Removed disabling shipments. Delete a shipment instead. Updating moves shipments that are disabled to the trash, where they can be restored from the order's Shipments tab.
- Removed `enabled` from the shipments API and the fulfillment CSV export.
- Removed `Emails::CONFIG_EMAILS_KEY`, `Emails::handleChangedEmail()`, `Emails::handleDeletedEmail()` and `models\Email::getConfig()`.

### Fixed
- Fixed Attention needed listing orders in an ignored status that were active before the status joined the list. Opening such an order's Shipments tab now ignores it.
- Fixed orders already in a status added to **Order statuses to ignore** through project config staying on the Attention page. The one-time pass now also runs when project config applies the setting.
- Fixed canceled shipments counting toward an order's allocated quantities, which blocked a replacement shipment from claiming the same line items.
- Fixed shipment export date windows applying the start bound in the site timezone and the end bound in UTC.
- Fixed a bug where canceling the “Order requires shipping” confirmation reprompted without end.
- Fixed concurrent staging saves being able to double-allocate line-item quantities; the pool is now validated under a per-order mutex.
- Fixed an issue where a failed push could leave no reason on the shipment.
- Fixed a bug where an order stayed on Attention needed after a shipment was staged for its unallocated items.
