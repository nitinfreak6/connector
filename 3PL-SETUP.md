# 3PL setup: Odoo <-> 3PL

Each 3PL account picks a provider (the 3PL's API). Built so far: ShipBob (also Jetpack) and WareIQ (India).
Several 3PL accounts can each use a different provider.

## What syncs

| Data | Direction | Notes |
|---|---|---|
| Products | Odoo -> 3PL | Every variant needs an Internal Reference (SKU) |
| Sales orders | Odoo -> 3PL | Confirmed orders dated on or after "Send orders from" |
| Stock | 3PL -> Odoo | On-hand quantity **overwrites** the mapped Odoo location |
| Shipment + tracking | 3PL -> Odoo | Posted when the whole order has shipped; validates the delivery |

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
6. Mappings -> Warehouse: map one Odoo stock location to "3PL warehouse".
7. Test with one product and one order before using Production.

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

- An order cannot be edited from here after it is sent. Change it in the 3PL dashboard.
- No webhooks yet; the scheduled sync polls the 3PL.
- Product weight is not mapped (Odoo uses kg, units on the 3PL side are unconfirmed).
- Shipping method is the fixed value `Standard`, type `DTC` (edit in Field Config).
- A delivery with the same product on two lines is not validated automatically.
- Tested against a real test Odoo and the fake ShipBob server only, not ShipBob itself.
- Confirm with Jetpack that they use the same API address and token as ShipBob.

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

Changed:

- config/connectors.php
- app/Models/EcomAccount.php
- app/Services/ConnectorRegistry.php
- app/Services/SettingsService.php
- app/Services/ChannelMappingService.php
- app/Services/Sync/OrderSyncService.php
- app/Services/Sync/ScheduledSyncRunner.php
- app/Services/Erp/Odoo/OdooErpAdapter.php
- app/Services/Odoo/OdooDispatchService.php
- app/Jobs/Erp/FetchErpOrdersJob.php
- app/Http/Controllers/Dashboard/EcomAccountsController.php
- app/Http/Controllers/Dashboard/OrdersController.php
- resources/views/dashboard/accounts/ecom/index.blade.php
- database/seeders/ConnectorSettingsSeeder.php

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

## What happens after an order is sent

- **Cancelled in the ERP:** the connector cancels it at the 3PL on the next orders run. If the 3PL refuses (already picked up or shipped) it shows a warning on every run until someone handles it in the 3PL dashboard. An order already cancelled at the 3PL counts as done.
- **Delivered, returned (RTO) or cancelled at the 3PL:** read on the dispatch run, stored once on the order, and left as a note on the ERP order. Returned and cancelled orders show a warning, because someone has to refund, resend or cancel. WareIQ reports all three; ShipBob only cancellations.
- **Changed in the ERP after sending:** the 3PL order is not edited (neither WareIQ nor ShipBob is wired for that). The order is marked sent with a note, and counted once as "changed after sending".
- **Older than the start date:** reported as "skipped", not as a failure, and sent automatically if the start date is moved back.
- **Not done yet:** partial shipments, instant updates through webhooks (status is polled), and keeping 3PL stock in its own Odoo location (it is written to the mapped location, WH/Stock by default; change the mapping under Mappings → Warehouse).
