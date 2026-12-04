# 3PL (Jetpack / ShipBob) setup: Odoo <-> 3PL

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
5. 3PL Accounts: add account (Sandbox, token, "Send orders from"), then save.
   This tests the connection and creates the default field mappings.
6. Mappings -> Warehouse: map one Odoo stock location to "3PL warehouse".
7. Test with one product and one order before using Production.

## Limits

- An order cannot be edited from here after it is sent. Change it in the 3PL dashboard.
- No webhooks yet; the scheduled sync polls the 3PL.
- Product weight is not mapped (Odoo uses kg, units on the 3PL side are unconfirmed).
- Shipping method is the fixed value `Standard`, type `DTC` (edit in Field Config).
- A delivery with the same product on two lines is not validated automatically.
- Tested only against simulated Odoo and 3PL responses.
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
