# Installation

A Craft CMS plugin that adds first-class **shipments** to Craft Commerce, splitting each completed order into one or more shipments via an extensible rules engine.

## Requirements

- Craft CMS `^5.0`
- Craft Commerce `^5.7`
- PHP `^8.2`
- Shippy `^1.2.23`
- BoxPacker `^3.0`
- PHP Units of Measure `^2.1`
- MySQL 8 / MariaDB 10.4+ or PostgreSQL 13+

## Install

```sh
composer require fostercommerce/shipments
./craft plugin/install shipments
```

## Configure

**Shipments -> Settings -> General**.

- **Create shipments automatically on order completion**: runs the rules engine every time an order completes. Off by default; turn on when you're ready for shipments to appear without clicking anything.
- **Grouping source**: how to split one order into shipments. Choices: one shipment per order, by Commerce inventory state, by Commerce line-item status, or by Commerce shipping category.
- **Line item statuses to ignore**: line items in these statuses are skipped (refunded, canceled, and so on). Default: empty.
- **Product types to ignore**: line items of these Commerce product types are skipped (services, downloads, and so on). An order with nothing else on it gets no shipment. Default: empty.
- **Order statuses to ignore**: orders in these Commerce statuses are marked as not requiring shipping and drop off the Attention page. Any shipments they already have stay in place, unless the same status is also listed under **Order statuses that cancel shipments**. You can't add new shipments to an order while it's in one of these statuses. Adding a status here, or in project config, runs a one-time pass over orders already in that status. Default: empty.
- **Order statuses that cancel shipments**: an order moving into one of these Commerce statuses cancels every shipment on it that hasn't shipped and has no active carrier delivery. Moving the order back out restores each of those shipments to the status it held before. A shipment canceled any other way stays canceled. Default: empty.
- **Lock orders in fulfillment**: while a shipment on a completed order has a status listed under **Shipment statuses that lock orders**, the order's line items and total can't change. Neither can that shipment's line items. Status choices: In progress, On hold, Fulfilled and Shipped. Default: on, with Fulfilled and Shipped, so New, In progress and On hold shipments stay editable.
- **Set shipments to Shipped when a carrier delivery is created**: creating a label or bill of lading sets the shipment to Shipped. Default: on.
- **Inventory grouping modes** (Grouping source = Craft Commerce inventory state): per-bucket choice between **ship together** (one shipment for the whole bucket) and **one shipment per line item**. Configured separately for in-stock items and backordered items. Default: ship together for both buckets.
- **Quantity split mode** (Grouping source = Craft Commerce inventory state): how to handle line items that are partly in stock. `split` lets the line item appear in both buckets with partial quantities; `atomic` keeps the whole line item in the backorder bucket if any of it is. Default: `split`.
- **Line item status groups** (Grouping source = Commerce line-item status): admin-defined groups, each with a mode (ship together or one per line item) and a list of Commerce line-item status handles. Line items whose status isn't in any group fall through to the single-shipment fallback. Default: empty.
- **Shipping category groups** (Grouping source = Commerce shipping category): admin-defined groups, each with a mode and a list of Commerce shipping-category handles. Use for physical-shipping splits like LTL, hazmat, or oversized. Line items whose category isn't in any group fall through to the single-shipment fallback. Default: empty.
- **Postie box packing** (Grouping source): one shipment per box from Postie's checkout packing. Default: not selected.

## Emails

**Shipments -> Settings -> Emails.**

Emails send when a shipment transitions to a status you've attached them to. Each email has a subject, a body or an HTML template path, and recipients. Pick the statuses that send it on the email's **Triggers** tab.

## Integrations

**Shipments -> Settings -> Integrations.**

An integration is a saved connection to a remote system (an ERP, a warehouse platform, a custom endpoint). It has a handle, an optional URL template for deep links, and the settings the provider needs (credentials, endpoint, webhook secret). Providers come from a separate plugin or your site module; the Shipments plugin ships no providers itself. See [custom providers](./dev-guide/custom-providers.md) for building one.

Each integration works in two directions. Outbound, the plugin pushes shipments to the remote, queued from a status change, the per-shipment push button, or a custom trigger. Inbound, the remote pushes updates to the plugin via webhook, an export URL, or a poll run by your site module. See [integrations](./user-guide/integrations.md) for the admin-side walkthrough.

Disabling an integration stops outbound pushes and rejects inbound webhooks. Existing reference rows on shipments stay visible so nothing goes missing.

## Using shipments

On a completed order, a **Shipments** tab shows the shipments (once any exist) and a form for creating new ones from unallocated line items. Each shipment has its own page: a **Shipment** tab with the package (tracking, line items and labels), rates when a delivery provider is enabled, and integration references, and a **History** tab with status changes. The status and notes are in the sidebar.

Shipments soft-delete. Removing a shipment from an order returns its line items to the unallocated pool.

## Console commands

```sh
./craft shipments/shipments/rebuild <orderId>
```

Creates shipments for one order from the rules engine. It skips an order that already has shipments.

```sh
./craft shipments/shipments/reindex
```

Re-indexes every shipment for search, including its shipping method and its order's shipping address. Run it after changing a completed order's shipping address, since saving the order leaves its shipments' search keywords unchanged.
