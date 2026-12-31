# 3PL setup: Odoo <-> 3PL

Each 3PL account picks a provider (the 3PL's API). Built so far: ShipBob (also Jetpack) and WareIQ (India).
Several 3PL accounts can each use a different provider.

## What syncs

| Data | Direction | Notes |
|---|---|---|
| Products | Odoo -> 3PL | Every variant needs an Internal Reference (SKU) |
| Sales orders | Odoo -> 3PL | Confirmed orders dated on or after "Send orders from" |
| Stock | 3PL -> Odoo | On-hand quantity **overwrites** the mapped Odoo location, by default a stock location of its own called `3PL` |
| Shipment + tracking | 3PL -> Odoo | Posted parcel by parcel as it ships; validates the delivery, Odoo keeps the rest as a backorder |

## Setup

1. Create a sandbox account with the link from ShipBob's sandbox docs
   (https://developer.shipbob.com/sandbox), then verify your email:
   https://webstage.shipbob.dev/app/merchant/#/SignUp?utm_source=app_partner
   If it says "not authorized to sign up", email support@shipbob.com.
2. Generate a token: Integrations -> API Tokens -> Generate New Token.
   In the same dashboard add a test card (Finances -> Payment Methods), or orders
   go On Hold. For test stock, ask support@shipbob.com.
3. Global Settings: e-commerce driver `3pl`; products and orders Odoo -> 3PL; inventory 3PL -> Odoo.
4. Odoo Accounts: add the Odoo connection first.
5. 3PL Accounts: add account (provider, Sandbox, token, "Send orders from"), then save.
   This tests the connection and creates the default field mappings.
6. Mappings -> Warehouse: saving the account maps "3PL warehouse" to the Odoo stock location `3PL` (created under the main stock location). Change it here if needed.
7. Test with one product and one order before using Production.
8. More than one 3PL on the same Odoo: on each 3PL account set "Orders from warehouse" (see Order routing).
9. For automatic sync, the server needs a cron job that runs `php artisan schedule:run` every minute.
   The full sync then runs every 5 minutes.

## Testing without a 3PL account

`tests/Fakes/fake-shipbob-server.php` answers the ShipBob calls the connector makes.

1. Start it: `php -S localhost:8002 tests/Fakes/fake-shipbob-server.php`
2. In `.env` set `SHIPBOB_SANDBOX_URL=http://localhost:8002`, then `php artisan config:clear`.
3. Add a 3PL account with provider ShipBob, environment Sandbox and any token.
4. Set stock or ship an order with its test controls (listed at the top of the file),
   then run the inventory or dispatch sync.

Remove `SHIPBOB_SANDBOX_URL` from `.env` before using a real sandbox token.
The fake follows our reading of ShipBob's docs, so real-API behaviour still needs a real test.

## Limits

- Changes to a sent order (items and delivery address) are passed on to ShipBob only, until the parcel is picked. An order split into several shipments cannot have its items changed, and WareIQ orders are not edited. Make those changes in the 3PL dashboard. See "What happens after an order is sent".
- Orders are routed to a 3PL by the order's warehouse only, not by country, product or stock level. A 3PL account takes one warehouse per Odoo account.
- Webhooks (instant updates): WareIQ and ShipBob (API 2026-07 subscriptions); the older ShipBob 1.0/2.0 webhooks are refused (no documented signature).
- Shipping method is the fixed value `Standard`, type `DTC` (edit in Field Config).
- A delivery with the same product on two lines is not validated automatically.
- **Tested end to end (2026-12-22):** a real test Odoo (`saas~20.1`) with the real ShipBob sandbox: products, stock into the `3PL` location, sales order, shipment with tracking, delivery validated from the `3PL` location (with own stock in the main location left untouched), delivered note, and a second run that changes nothing.
- **Not yet tested:** partial shipments against a real Odoo (tested against the fake ShipBob server only) and a real WareIQ/ShipBob webhook call.
- Confirm with Jetpack that they use the same API address and token as ShipBob.

## Order routing (more than one 3PL)

Each 3PL account has an "Orders from warehouse" choice per linked Odoo account.

- A warehouse chosen: the account receives that warehouse's orders only, and its `3PL` stock location is under that warehouse.
- Left at "All warehouses not taken by another 3PL account": it receives every other warehouse's orders. A single 3PL needs no setup.
- Two active accounts with the same choice both receive the order. Saving an account says so.
- Orders for another 3PL show as skipped, with the reason. They are sent if the choice changes, unless Odoo has delivered them by then.
- Changing the choice does not touch orders already sent. Stock already in the old location stays there: clear it in Odoo.
- A paused (inactive) account keeps its warehouse, so its orders wait. Delete the account to release it.
- Needs Odoo. Create the warehouses there first.

## Shopify and a 3PL together

Both run from the same `sync:all`. Add the accounts of both and link each to Odoo in Field Config.

- "E-commerce Platform" in Global Settings is the main shop type. Its directions are the cards there.
- Every other shop type with an active account has its own card below, with a direction per record type.
  Until saved, Shopify takes orders and customers into Odoo, and a 3PL takes orders from Odoo.
- The sidebar gets a 3PL / Shopify switch once both have an account. It changes what the screens show, not what syncs.
- To add the first account of a second shop type: choose it as the platform, save, add the account, then choose the main one again.
- A store linked to several Odoo accounts sends its orders and customers to one: the Account Pairs choice, else the default account.
- A Shopify order reaches the 3PL once it is confirmed in Odoo. Then ship it from the 3PL only:
  fulfilling it in Shopify as well would ship it twice.
- When the 3PL has shipped the whole order and the shipment is in Odoo, the scheduled sync marks the
  Shopify order fulfilled with the 3PL's tracking numbers. The Fetch / Post buttons do not do this.
- If the order is already fulfilled in Shopify, nothing is sent and the order's Message column says so.
- Shopify does not email the customer. To email them, add `SHOPIFY_NOTIFY_CUSTOMER_ON_SHIPMENT=true` to `.env`.
- Tested with a Shopify test store and the ShipBob sandbox (one parcel, one location). Not tested: several
  parcels or Shopify locations.
- Shopify webhooks, when Shopify is not the main type: `php artisan webhooks:configure --driver=shopify`.

## Where the 3PL rules live

No code outside the adapter folder checks for the name `3pl`. The driver entry in
`config/connectors.php` says what is different about it:

| Setting | What it controls |
|---|---|
| `fulfillment_provider` | Sends all confirmed ERP orders; dispatch goes driver -> ERP |
| `account.form` | Account add/edit screen |
| `account.shop_label` | Column title in the account list |
| `account.handler` | Field rules and connection test on save |
| `default_mappings` | Starting field mappings, listed in `config/default_mappings.php` |

A different 3PL still needs its own adapter (API calls) and its own handler.

## Deploy to the live server

Upload these, then run `php artisan migrate` and `php artisan optimize:clear`.

New:

- app/Services/Ecom/ThreePl/ShipBobClient.php
- app/Services/Ecom/ThreePl/ThreePlEcomAdapter.php
- app/Services/Ecom/ThreePl/ThreePlAccountHandler.php
- app/Services/Ecom/EcomAccountHandler.php
- app/Services/Ecom/DefaultFieldMappings.php
- config/default_mappings.php
- resources/views/dashboard/accounts/ecom/form-3pl.blade.php
- database/migrations/2026_12_03_000001_hide_unused_general_settings.php
- database/migrations/2026_12_03_000002_add_sync_from_to_ecom_accounts.php
- database/migrations/2026_12_14_000001_add_order_complete_to_sync_mappings.php
- database/migrations/2026_12_14_000002_allow_more_webhook_sources.php
- app/Http/Controllers/ThreePlWebhookController.php
- app/Jobs/Inbound/ProcessThreePlWebhookJob.php
- app/Console/Commands/ThreePlStockLocationCommand.php
- app/Console/Commands/ThreePlWebhooksCommand.php
- app/Services/ProductImageStore.php
- app/Http/Controllers/ProductImageController.php
- app/Services/Ecom/ThreePl/ThreePlOrderRouting.php
- app/Services/Ecom/ProductChangeNotSentException.php
- app/Http/Middleware/UseViewedShopType.php
- app/Services/Sync/ShopTrackingSync.php

Changed:

- config/connectors.php
- app/Models/EcomAccount.php
- app/Services/ConnectorRegistry.php
- app/Services/SettingsService.php
- app/Services/ChannelMappingService.php
- app/Models/ChannelMapping.php
- app/Services/ProductCacheService.php
- app/Jobs/Ecom/PushProductToEcomJob.php
- app/Services/Sync/OrderSyncService.php
- app/Services/Sync/ScheduledSyncRunner.php
- app/Services/Erp/Odoo/OdooErpAdapter.php
- app/Services/Odoo/OdooDispatchService.php
- app/Services/Odoo/OdooService.php
- app/Services/Sync/SyncEntityState.php
- app/Services/Sync/ThreePlStatusSync.php
- app/Services/Ecom/ThreePl/ThreePlProvider.php
- app/Services/Ecom/ThreePl/Providers/ShipBobProvider.php
- app/Services/Ecom/ThreePl/Providers/WareIqProvider.php
- app/Services/Ecom/ThreePl/ThreePlAccountHandler.php
- app/Models/SyncMapping.php
- routes/api.php
- app/Jobs/Erp/FetchErpOrdersJob.php
- app/Jobs/Ecom/FetchEcomInventoryJob.php
- app/Services/Sync/EntityPairScope.php
- app/Services/FieldMappingService.php (also used by Shopify)
- app/Services/Odoo/OdooProductService.php (also used by Shopify)
- app/Services/Shopify/ShopifyProductService.php
- app/Services/Shopify/ShopifyFulfillmentService.php
- app/Services/Ecom/Shopify/ShopifyEcomAdapter.php
- app/Http/Controllers/Dashboard/InventoryController.php
- app/Http/Controllers/Dashboard/EcomAccountsController.php
- app/Http/Controllers/Dashboard/OrdersController.php
- resources/views/dashboard/accounts/ecom/index.blade.php
- database/seeders/ConnectorSettingsSeeder.php
- app/Services/Shopify/ShopifyAccountHandler.php
- app/Http/Controllers/Dashboard/ErpAccountsController.php
- resources/views/dashboard/layout.blade.php
- resources/views/dashboard/accounts/ecom/form.blade.php
- resources/views/dashboard/accounts/erp/form.blade.php
- resources/views/dashboard/accounts/pairs/form.blade.php
- app/Services/ConnectorAccountContext.php
- app/Providers/AppServiceProvider.php
- app/Http/Middleware/VerifyEcomWebhook.php
- app/Http/Controllers/Dashboard/SettingsController.php
- app/Services/Ecom/ThreePl/ThreePlProviders.php
- app/Console/Commands/ConfigureWebhooksCommand.php
- resources/views/dashboard/settings/_sync-directions.blade.php
- bootstrap/app.php
- routes/web.php

If you already uploaded `app/Services/Ecom/ThreePl/ThreePlDefaultMappings.php`,
delete it from the server. It is no longer used.

Back up the live files first. If the live copy has changes that this local copy
does not, merge instead of overwriting.

## Adding another 3PL provider

1. Write a class implementing `App\Services\Ecom\ThreePl\ThreePlProvider`
   (see `Providers/ShipBobProvider.php`). It turns the connector's standard 3PL
   format, described at the top of the interface, into that 3PL's API calls.
2. List it in `config/connectors.php` under `ecom.3pl.providers` with a label,
   the class, its API version and its API address per environment.
3. Nothing else changes: field mappings, settings, accounts and the Odoo side are shared.

## WareIQ (India)

- Provider `wareiq`: pick it on the 3PL account; the only environment is Production (WareIQ has no sandbox).
- API key: WareIQ dashboard -> Settings -> API/Webhooks -> Create API Key. Give it Inventory (read, write),
  Orders (read, write) and Pickups (read). Enter it in the 3PL account screen, never in `.env` or chat.
- Tested on a real WareIQ account: connection, creating products, creating and cancelling orders,
  finding an order by its reference. Not tested: stock levels with real stock and shipments with tracking
  (the test account has no warehouse or pickup point, so nothing can ship); those use WareIQ's documented format.
- The WareIQ API has no product update: a changed product must be edited in the WareIQ dashboard.
- Orders stay "NEW / Pickup point not assigned" until a pickup point or WareIQ warehouse is set in WareIQ.
- A WareIQ product is one SKU, so every Odoo variant needs its own Internal Reference.
- India fields (tested live): an order whose Odoo payment term contains "cod" or "cash on delivery" (words in `THREEPL_COD_KEYWORDS`) is sent as COD, the rest as prepaid. HSN comes from the Odoo product field in `ODOO_HSN_FIELD` (default `l10n_in_hsn_code`), the GST rate from the product/line sales taxes (percent taxes only). WareIQ gets IGST, or CGST + SGST when `WAREIQ_ORIGIN_STATE` matches the buyer's state. The COD amount is the tax-inclusive total. Discounts and delivery charges: a COD parcel collects Odoo's own order total (discounts, tax and delivery included). The Odoo delivery line (flagged as delivery) is sent as the shipping charge, not as a product, and each line's discount is sent as an amount. Other providers (ShipBob) ignore these fields. Existing 3PL accounts get the new mapping rows from a migration.

## Partial shipments

A 3PL can ship one order in several parcels (ShipBob does; a WareIQ order is one parcel).
Each parcel is posted to Odoo as its own dispatch: the delivery is validated with the shipped
quantities, lines that were not in the parcel are set to 0, and Odoo creates a backorder for the
rest (the `skip_backorder` context makes Odoo do it without asking). The next parcel goes to the
backorder. The order is polled until the 3PL says nothing is left to ship.

- `THREEPL_PARTIAL_SHIPMENTS=false` goes back to the old behaviour: nothing is posted until the
  whole order has shipped, then one combined dispatch.
- Each parcel has the 3PL's own shipment id, so a parcel is never posted twice.
- Migration `2026_12_14_000001` adds `sync_mappings.order_complete`; existing 3PL dispatches count as complete.

## Stock in its own Odoo location

3PL stock used to overwrite the main stock location (WH/Stock), which is wrong when Odoo also holds
stock of its own. Now a 3PL account's warehouse mapping points to a location called `3PL`, created
under the main stock location (name: `THREEPL_ERP_STOCK_LOCATION`; empty = the main location as before).
Odoo still counts it in the warehouse total and can deliver from it.

- New accounts get it when they are saved.
- Existing accounts: run `php artisan threepl:stock-location` (all active 3PL accounts) or
  `php artisan threepl:stock-location 36` (one account). It only changes the mapping; stock already
  written to the main location stays there until you correct it in Odoo.
- Deliveries use it too: when a parcel is posted, the delivery is released, its source location is set to
  the mapped 3PL location and it is reserved again, so Odoo takes the stock from `3PL` and never from the
  stock Odoo holds itself. If that step fails the delivery goes on from its original location and a warning
  is logged. Nothing is done when no own location is configured.
- Limit: if `3PL` has less stock than the parcel (the stock sync has not run yet), the delivery still
  validates and `3PL` goes below 0 until the next stock sync resets it to what the 3PL reports.

## Webhooks (instant updates, WareIQ)

Without webhooks, shipments, tracking and delivery are picked up at the next scheduled sync. With them,
WareIQ calls the connector when an order changes, and the connector runs the same dispatch sync for that
one order.

1. 3PL Accounts -> edit the WareIQ account -> set a **Webhook secret** (any long random text) and save.
2. The screen shows the webhook address, `<your connector address>/api/webhooks/3pl/<account id>`.
3. **WareIQ:** dashboard -> Settings -> API/Webhooks: set that address as the third-party webhook URL and add the
   custom header `X-Webhook-Token` (name: `THREEPL_WEBHOOK_HEADER`) with the same secret (WareIQ does not sign calls).
   **ShipBob (automatic):** run `php artisan threepl:webhooks <account id>` (leave the secret empty). It creates the
   subscription through ShipBob's API for `order.shipped`, `order.delivered`, `order.shipment.delivered` and
   `order.shipment.cancelled`, with a generated `whsec_` secret that it saves (encrypted) on the account.
   Running it again replaces the account's subscription (new secret); `--list` shows the subscriptions at ShipBob,
   `--remove` deletes the account's one. Other subscriptions on the ShipBob account are never touched.
   It needs `APP_URL` to be the public **https** address (ShipBob cannot call localhost) and a token with
   `webhooks_write` (ShipBob's docs do not say which scope the call needs).
   **ShipBob (by hand):** dashboard -> Integrations -> Webhooks -> create a subscription with that address,
   then enter the secret ShipBob shows (starts with `whsec_`) as the Webhook secret.
   The call is checked with ShipBob's HMAC-SHA256 signature
   (`webhook-id`, `webhook-timestamp`, `webhook-signature`); a repeated `webhook-id` is not processed twice.
   The address must be HTTPS and answer within a few seconds.
4. The call is answered at once and processed on the `webhooks` queue (run a queue worker for it,
   like for the Shopify webhooks; with `QUEUE_CONNECTION=sync` it runs inside the call).

What the connector does with a call: it checks the secret or signature (401 otherwise), takes only the order
(WareIQ: its reference; ShipBob: its reference or order id) from the body, reads that order from the 3PL's API,
and runs shipments + status for it. ShipBob's docs do not show the event body, so if the order cannot be found
in it, every open order of the account is checked instead. Return, billing and inbound topics are ignored. Nothing in the call
body is trusted as data, so a forged call can at most cause an extra check. Calls show on the Webhooks page.
The scheduled sync keeps running, so a missed call only delays an update.
Not tested with a real WareIQ or ShipBob call yet; the formats follow their documentation.

## What happens after an order is sent

- **Cancelled in the ERP:** the connector cancels it at the 3PL on the next orders run. If the 3PL refuses (already picked up or shipped) it shows a warning on every run until someone handles it in the 3PL dashboard. An order already cancelled at the 3PL counts as done.
- **Delivered, returned (RTO) or cancelled at the 3PL:** read on the dispatch run, stored once on the order, and left as a note on the ERP order. Returned and cancelled orders show a warning, because someone has to refund, resend or cancel. WareIQ reports all three. ShipBob reports cancelled and delivered: it has no delivered order status, so an order counts as delivered when it is fulfilled and every shipment has a `delivery_date` (checked on each dispatch run, and at once when an `order.delivered` webhook arrives). ShipBob returns are read from its returns list (next point).
- **Returns (ShipBob):** each scheduled dispatch run reads ShipBob's returns created in the last `SHIPBOB_RETURNS_DAYS` days (90) and matches them to sent orders by shipment. A return is noted once when started, arrived, finished or cancelled: on the order (Message column), on the ERP order and in Sync Logs, with the items and what ShipBob did with them. From "arrived" on, the order counts as returned and shows a warning. Refunds and resends are not made automatically; restocked items reach the ERP through the stock sync. A return that names no shipment is not matched. The token needs `returns_read`. The dashboard buttons and webhooks do not read returns.
- **Changed in the ERP after sending:** on ShipBob, changed items and a changed delivery address are passed on to the shipment on the next orders run, until the parcel is picked. After that, or for an order split into several shipments (items only), the order is marked sent with a note saying why, once. WareIQ orders are not edited and get the note: its API cannot change items, and its address update call (`/orders/v2/update/customer_info`) answered every request with a server error when tried (December 2026). The address code is ready; set `WAREIQ_ADDRESS_CHANGES=true` once WareIQ fixes the call.
- **Older than the start date:** reported as "skipped", not as a failure, and sent automatically if the start date is moved back.
- **Already delivered in the ERP** (fully or partly) and never sent to this 3PL: skipped, so it is not shipped twice.
- **Not done yet:** a webhook API for WareIQ (its docs have none, so the address is entered in its dashboard).
- **Checked on the real ShipBob sandbox (2026-12-22):** connection, product create/read, order create and lookup, packaging preference, creating a receiving order, and creating, listing and removing a webhook subscription.
- **Also checked there:** shipment, tracking and delivery. **Not yet tested:** a real webhook call (needs a public https address).

## Product details sent to the 3PL

| Detail | ShipBob | WareIQ |
|---|---|---|
| Name, SKU, barcode | yes | yes |
| Weight (ERP field `weight`) | yes, converted to ounces (`SHIPBOB_WEIGHT_FACTOR`, default for kg) | yes, sent as it is (kg) |
| HSN / HS code | as the customs tariff code | yes |
| Size (`dimension.*`, not mapped by default) | inches | sent as it is |
| Price, tax rate | no field | yes |
| Image | **no API** (upload in the ShipBob dashboard) | yes, when the product is created (see below) |

Accounts that already have Field Config rows keep them: add a `weight` -> `weight` product row there for those.

**Images (WareIQ):** when a product is created, the connector copies its Odoo picture (`image_1024`, found by SKU)
and gives WareIQ the address `<APP_URL>/api/product-images/<name>` (`THREEPL_PRODUCT_IMAGES=false` turns it off).
`APP_URL` must be a public **https** address, otherwise no image is sent. Anyone with the exact address can open
the picture. WareIQ has no product update, so products that already exist there get no image. ERPNext images are
not read yet. Not confirmed on the real WareIQ (it timed out when tried).

**Category:** WareIQ gets the Odoo category name, on new products only (mapping `categ_id` -> `category`, transform
`array_second`; add that product row to accounts that already have mappings). ShipBob only takes its own category
numbers, so none is sent; a category set in the ShipBob dashboard is kept.

**Not sent to either 3PL:** the website "published" flag and archiving. An unpublished product with a
SKU is still sent, and the connector never removes or deactivates a product at a 3PL.

**Edits in the ERP:** ShipBob products are updated on the next run, but a customs code already at ShipBob is kept.
WareIQ cannot change a product: the product is marked sent with a note saying so. New sizes or colours are added
at both. Variants are named "<product> - <SKU>".

## Held orders (ShipBob)

When ShipBob holds an order (status `OnHold` or `Exception`: no stock, no packaging preference, bad address...),
the order status check reports it with ShipBob's reason, notes it on the order and on the Odoo order, and logs it once
per reason. The note is removed when ShipBob releases the order. `Unknown sku` there means ShipBob has never
received stock of that product. WareIQ gives no hold reason.

**When ShipBob counts as shipped:** shipment status `Completed`, or a delivery date on the shipment. On the sandbox
the simulator's delivery date appears while the status still says `LabeledCreated` / `Processing`. An order placed
before there was stock stays in `Exception` after receiving; a new order picks the stock up.

## Testing on the ShipBob sandbox

1. Sign up at webstage.shipbob.dev, add ShipBob's test card (Finances -> Payment Methods; orders go on hold without it) and create a token (Integrations -> API Tokens).
2. Add a 3PL account with environment Sandbox and that token.
3. An order stays in Exception (`UnknownSku`, `OutOfStock`) until stock is received: create a receiving order (the connector does not create them), then run `/receive-wro` in the Simulations bar at the bottom of the dashboard pages.
4. Ship and deliver with `/fulfill-order` and the shipment id.
5. Returns: a return created for a delivered shipment (`POST /return`) stays `Awaiting Arrival`; the later stages were checked with simulated replies only (December 2026).

ShipBob holds orders whose products have no packaging preference, so the connector sets one on products that have none (`SHIPBOB_PACKAGING_REQUIREMENT_ID`, `SHIPBOB_PACKAGING_MATERIAL_TYPE_ID`; default 1 = no requirements, 1 = box; 0 = off).
