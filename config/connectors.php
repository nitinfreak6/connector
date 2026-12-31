<?php

/*
|--------------------------------------------------------------------------
| Connector Registry — single source of truth for ERP / Ecom drivers
|--------------------------------------------------------------------------
|
| THIS IS THE ONLY FILE YOU EDIT TO ADD A NEW ERP OR ECOMMERCE PLATFORM.
|
| Everything that used to be scattered across AppServiceProvider, the
| controllers (job maps, channel-type maps), the settings page (credential
| sections) and the webhook layer now reads from here via ConnectorRegistry.
|
| To add a driver:
|   1. Write the adapter implementing ErpInterface or EcomInterface.
|   2. Add ONE block below under 'erp' or 'ecom'.
|   3. Seed its field-config rows (see database/seeders) so mapping has
|      something to translate.
|
| No controller, provider, or route changes are required after that.
|
| Each driver block:
|   adapter        FQCN of the adapter class (bound to the interface).
|   label          Human label shown in the dashboard.
|   credentials    Setting keys this driver needs — used to render the
|                  Settings page section and to validate on save.
|   jobs           Logical job-name => queued Job FQCN. The jobs are
|                  driver-agnostic (they resolve the interface via DI);
|                  this map is the gate that says "this driver is wired".
|   entity_types   Which SyncMapping entity_type rows belong to this
|                  channel — used by the Orders / Inventory / Overview
|                  channel filters.
|   webhooks       (ecom only) verifier + signature header, consumed by
|                  the generic VerifyEcomWebhook middleware.
|
*/

return [

    // Default driver slugs. DB connector_settings (erp_driver / ecom_driver)
    // override these at runtime via SettingsService.
    'default_erp'  => env('ERP_DRIVER', 'odoo'),
    'default_ecom' => env('ECOM_DRIVER', 'shopify'),

    'erp' => [

        'odoo' => [
            // Odoo product field holding the HSN code (India localisation).
            'hsn_field'    => env('ODOO_HSN_FIELD', 'l10n_in_hsn_code'),
            'adapter'      => \App\Services\Erp\Odoo\OdooErpAdapter::class,
            'label'        => 'Odoo',
            'icon'         => '🔗',
            'color'        => 'purple',
            'credentials'  => ['odoo_url', 'odoo_db', 'odoo_username', 'odoo_api_key'],
            'jobs'         => [
                // ERP-side push jobs (ecom -> erp) go here as they are added.
            ],
            'entity_types' => [
                'product'   => ['product'],
                'order'     => ['order', 'sales_order'],
                'customer'  => ['customer'],
                'inventory' => ['inventory'],
            ],
        ],

        'zoho' => [
            'adapter'      => \App\Services\Erp\Zoho\ZohoErpAdapter::class,
            'label'        => 'Zoho Inventory',
            'icon'         => '📦',
            'color'        => 'blue',
            'credentials'  => [],
            'jobs'         => [],
            // State names as typed in Zoho, to the codes 3PLs expect.
            'state_codes'  => [
                'US' => ['alabama' => 'AL', 'alaska' => 'AK', 'arizona' => 'AZ', 'arkansas' => 'AR', 'california' => 'CA', 'colorado' => 'CO', 'connecticut' => 'CT', 'delaware' => 'DE', 'district of columbia' => 'DC', 'florida' => 'FL', 'georgia' => 'GA', 'hawaii' => 'HI', 'idaho' => 'ID', 'illinois' => 'IL', 'indiana' => 'IN', 'iowa' => 'IA', 'kansas' => 'KS', 'kentucky' => 'KY', 'louisiana' => 'LA', 'maine' => 'ME', 'maryland' => 'MD', 'massachusetts' => 'MA', 'michigan' => 'MI', 'minnesota' => 'MN', 'mississippi' => 'MS', 'missouri' => 'MO', 'montana' => 'MT', 'nebraska' => 'NE', 'nevada' => 'NV', 'new hampshire' => 'NH', 'new jersey' => 'NJ', 'new mexico' => 'NM', 'new york' => 'NY', 'north carolina' => 'NC', 'north dakota' => 'ND', 'ohio' => 'OH', 'oklahoma' => 'OK', 'oregon' => 'OR', 'pennsylvania' => 'PA', 'rhode island' => 'RI', 'south carolina' => 'SC', 'south dakota' => 'SD', 'tennessee' => 'TN', 'texas' => 'TX', 'utah' => 'UT', 'vermont' => 'VT', 'virginia' => 'VA', 'washington' => 'WA', 'west virginia' => 'WV', 'wisconsin' => 'WI', 'wyoming' => 'WY'],
                'IN' => ['andhra pradesh' => 'AP', 'arunachal pradesh' => 'AR', 'assam' => 'AS', 'bihar' => 'BR', 'chhattisgarh' => 'CG', 'goa' => 'GA', 'gujarat' => 'GJ', 'haryana' => 'HR', 'himachal pradesh' => 'HP', 'jharkhand' => 'JH', 'karnataka' => 'KA', 'kerala' => 'KL', 'madhya pradesh' => 'MP', 'maharashtra' => 'MH', 'manipur' => 'MN', 'meghalaya' => 'ML', 'mizoram' => 'MZ', 'nagaland' => 'NL', 'odisha' => 'OD', 'punjab' => 'PB', 'rajasthan' => 'RJ', 'sikkim' => 'SK', 'tamil nadu' => 'TN', 'telangana' => 'TS', 'tripura' => 'TR', 'uttar pradesh' => 'UP', 'uttarakhand' => 'UK', 'west bengal' => 'WB', 'delhi' => 'DL', 'chandigarh' => 'CH', 'jammu and kashmir' => 'JK', 'ladakh' => 'LA', 'puducherry' => 'PY'],
            ],
            // Accounts can be added while another ERP is the selected one.
            'add_anytime'  => true,
            'account'      => [
                'handler' => \App\Services\Erp\Zoho\ZohoAccountHandler::class,
                'form'    => 'dashboard.accounts.erp._zoho',
            ],
            'data_centres' => [
                'in'     => 'India',
                'com'    => 'United States',
                'eu'     => 'Europe',
                'com.au' => 'Australia',
                'jp'     => 'Japan',
            ],
            'entity_types' => [
                'product'   => ['product'],
                'order'     => ['order', 'sales_order'],
                'customer'  => ['customer'],
                'inventory' => ['inventory'],
            ],
        ],

        'erpnext' => [
            'adapter'      => \App\Services\Erp\ErpNext\ErpNextErpAdapter::class,
            'label'        => 'ERPNext',
            'icon'         => '📊',
            'color'        => 'teal',
            'credentials'  => [
                'erpnext_url',
                'erpnext_api_key',
                'erpnext_api_secret',
                'erpnext_timeout',
                'erpnext_warehouse',
                'erpnext_warehouse_map',
                'erpnext_selling_price_list',
            ],
            'credential_meta' => [
                'erpnext_url' => [
                    'label'       => 'Site URL',
                    'description' => 'Full ERPNext site URL, e.g. https://mycompany.erpnext.com',
                    'field_type'  => 'text',
                ],
                'erpnext_api_key' => [
                    'label'       => 'API Key',
                    'description' => 'User → API Access → Generate Keys',
                    'field_type'  => 'password',
                    'is_secret'   => true,
                ],
                'erpnext_api_secret' => [
                    'label'       => 'API Secret',
                    'description' => 'Shown once when keys are generated',
                    'field_type'  => 'password',
                    'is_secret'   => true,
                ],
                'erpnext_timeout' => [
                    'label'         => 'Request Timeout',
                    'description'   => 'HTTP timeout in seconds',
                    'field_type'    => 'number',
                    'default_value' => '30',
                ],
                'erpnext_warehouse' => [
                    'label'       => 'Default Warehouse',
                    'description' => 'e.g. Stores - YC',
                    'field_type'  => 'text',
                ],
                'erpnext_warehouse_map' => [
                    'label'         => 'Warehouse Map',
                    'description'   => 'JSON map: ERPNext warehouse name → Shopify location ID',
                    'field_type'    => 'textarea',
                    'default_value' => '{}',
                ],
                'erpnext_selling_price_list' => [
                    'label'         => 'Selling Price List',
                    'description'   => 'ERPNext Item Price list for Shopify price sync (e.g. Standard Selling)',
                    'field_type'    => 'text',
                    'default_value' => 'Standard Selling',
                ],
            ],
            'jobs'         => [],
            'entity_types' => [
                'product'   => ['product'],
                'order'     => ['order', 'sales_order'],
                'customer'  => ['customer'],
                'inventory' => ['inventory'],
            ],
        ],

        // Stub adapter — present to prove the binding resolves. NOT functional.
        // Remove from this list (or finish the adapter) before exposing in the UI.
        'sap' => [
            'adapter'      => \App\Services\Erp\Sap\SapErpAdapter::class,
            'label'        => 'SAP',
            'icon'         => '🏢',
            'color'        => 'blue',
            'credentials'  => ['sap_base_url', 'sap_client', 'sap_username', 'sap_password'],
            'jobs'         => [],
            'entity_types' => [
                'product'   => ['product'],
                'order'     => ['order', 'sales_order'],
                'customer'  => ['customer'],
                'inventory' => ['inventory'],
            ],
            'enabled'      => false, // hidden from driver selection until implemented
        ],

        // 'netsuite' => [
        //     'adapter'      => \App\Services\Erp\NetSuite\NetSuiteErpAdapter::class,
        //     'label'        => 'NetSuite',
        //     'credentials'  => ['netsuite_account', 'netsuite_token', 'netsuite_secret'],
        //     'jobs'         => [],
        //     'entity_types' => ['product', 'order', 'sales_order', 'customer', 'inventory'],
        // ],
    ],

    'ecom' => [

        'shopify' => [
            'adapter'      => \App\Services\Ecom\Shopify\ShopifyEcomAdapter::class,
            'label'        => 'Shopify',
            'icon'         => '🛍️',
            'color'        => 'green',
            'credentials'  => [],
            // Starting field mappings, see config/default_mappings.php.
            'default_mappings' => 'default_mappings.shopify',
            // Email the customer when a 3PL shipment is marked shipped in the store.
            'notify_customer_on_shipment' => (bool) env('SHOPIFY_NOTIFY_CUSTOMER_ON_SHIPMENT', false),
            // Directions used when another shop type is the one in Global Settings.
            'sync_modes' => [
                'product_sync_mode'     => 'erp_to_ecom',
                'inventory_sync_mode'   => 'ecom_to_erp',
                'customer_sync_mode'    => 'ecom_to_erp',
                'sales_order_sync_mode' => 'ecom_to_erp',
            ],
            // Account screen: save/test rules and the app credential fields.
            'account'      => [
                'handler'           => \App\Services\Shopify\ShopifyAccountHandler::class,
                'credential_fields' => 'dashboard.accounts.ecom._shopify-client-credentials',
            ],
            'jobs'         => [
                'push_product'   => \App\Jobs\Ecom\PushProductToEcomJob::class,
                'push_order'     => \App\Jobs\Ecom\PushOrderToEcomJob::class,
                'push_inventory' => \App\Jobs\Ecom\PushInventoryToEcomJob::class,
                'push_customer'  => \App\Jobs\Ecom\PushCustomerToEcomJob::class,
            ],
            'entity_types' => [
                'product'   => ['product'],
                'order'     => ['order', 'sales_order'],
                'customer'  => ['customer'],
                'inventory' => ['inventory'],
            ],
            'webhooks'     => [
                'signature_header' => 'X-Shopify-Hmac-Sha256',
                'id_header'        => 'X-Shopify-Webhook-Id',
            ],
        ],

        // 3PL warehouse in the e-commerce slot (ERP <-> 3PL install).
        // Uses the ShipBob API, which Jetpack runs on.
        // 'fulfillment_provider' => the driver ships ERP orders: all confirmed
        // ERP orders are sent to it, and dispatch flows driver -> ERP.
        '3pl' => [
            'adapter'      => \App\Services\Ecom\ThreePl\ThreePlEcomAdapter::class,
            'label'        => '3PL',
            'icon'         => '🚚',
            'color'        => 'blue',
            'credentials'  => [], // kept per account, see 3PL Accounts
            'fulfillment_provider' => true,
            // Each 3PL account picks one provider. To add a 3PL, write a class
            // implementing App\Services\Ecom\ThreePl\ThreePlProvider and list
            // it here. api_hosts: API address per account environment; override
            // in .env, e.g. to point sandbox at a local test server.
            'default_provider' => env('THREEPL_DEFAULT_PROVIDER', 'shipbob'),
            // An order whose payment term contains one of these words is sent as
            // cash on delivery; any other order is sent as prepaid.
            'cod_keywords' => array_filter(array_map('trim', explode(',', (string) env('THREEPL_COD_KEYWORDS', 'cod,cash on delivery')))),
            // A partly shipped order is posted to the ERP parcel by parcel (the ERP
            // keeps the rest as a backorder). false = wait until it has all shipped.
            'partial_shipments' => filter_var(env('THREEPL_PARTIAL_SHIPMENTS', true), FILTER_VALIDATE_BOOLEAN),
            // Where the 3PL's stock lives in the ERP: the name of its own stock
            // location, created under the main stock location. Empty = the main
            // stock location itself, whose quantities the 3PL's then overwrite.
            'erp_stock_location' => trim((string) env('THREEPL_ERP_STOCK_LOCATION', '3PL')),
            // Give the 3PL a public address of each new product's ERP image, where its API
            // takes one (WareIQ). Needs APP_URL to be a public https address.
            'product_images' => filter_var(env('THREEPL_PRODUCT_IMAGES', true), FILTER_VALIDATE_BOOLEAN),
            // Header the 3PL sends the account's webhook secret in (set in its dashboard).
            'webhook_header' => env('THREEPL_WEBHOOK_HEADER', 'X-Webhook-Token'),
            'providers'    => [
                'shipbob' => [
                    'label'       => 'ShipBob (also Jetpack)',
                    'class'       => \App\Services\Ecom\ThreePl\Providers\ShipBobProvider::class,
                    'api_version' => env('SHIPBOB_API_VERSION', '2026-07'),
                    // ShipBob holds an order whose products have no packaging preference,
                    // so it is set on products that have none. Ids: GET /packaging-requirement
                    // (1 = no requirements, 1 = box). 0 = leave it to the ShipBob dashboard.
                    // ShipBob wants ounces; this turns the ERP's weight into ounces
                    // (ERP in kg: 35.27396, ERP in lb: 16).
                    'weight_factor' => (float) env('SHIPBOB_WEIGHT_FACTOR', 35.27396),
                    // Returns created in this many days are watched for changes.
                    'returns_days' => (int) env('SHIPBOB_RETURNS_DAYS', 90),
                    'packaging'   => [
                        'requirement_id'   => (int) env('SHIPBOB_PACKAGING_REQUIREMENT_ID', 1),
                        'material_type_id' => (int) env('SHIPBOB_PACKAGING_MATERIAL_TYPE_ID', 1),
                    ],
                    'api_hosts'   => [
                        'sandbox'    => env('SHIPBOB_SANDBOX_URL', 'https://sandbox-api.shipbob.com'),
                        'production' => env('SHIPBOB_PRODUCTION_URL', 'https://api.shipbob.com'),
                    ],
                ],
                // India. API key: WareIQ Settings -> API/Webhooks. No sandbox:
                // WareIQ gives accounts one live environment only.
                'wareiq' => [
                    'label'       => 'WareIQ (India)',
                    'class'       => \App\Services\Ecom\ThreePl\Providers\WareIqProvider::class,
                    'api_version' => 'v2',
                // State of the sender, so same-state sales are taxed as CGST + SGST instead of IGST.
                'origin_state' => env('WAREIQ_ORIGIN_STATE', ''),
                // Pickup point (its prefix) orders ship from; empty = the account's only active one.
                'pickup_prefix' => env('WAREIQ_PICKUP_PREFIX', ''),
                    // Pass a changed delivery address on to a sent order. Off: WareIQ's
                    // update call answered every request with a server error (Dec 2026).
                    'send_address_changes' => (bool) env('WAREIQ_ADDRESS_CHANGES', false),
                    'api_hosts'   => [
                        'production' => env('WAREIQ_URL', 'https://track.wareiq.com'),
                    ],
                ],
            ],
            // Account screen: own form, list column title, save/test rules.
            'account'      => [
                'form'       => 'dashboard.accounts.ecom.form-3pl',
                'shop_label' => 'Environment',
                'handler'    => \App\Services\Ecom\ThreePl\ThreePlAccountHandler::class,
            ],
            // Starting field mappings, see config/default_mappings.php.
            'default_mappings' => 'default_mappings.threepl',
            // Directions used when another shop type is the one in Global Settings.
            'sync_modes' => [
                'product_sync_mode'     => 'erp_to_ecom',
                'inventory_sync_mode'   => 'ecom_to_erp',
                'customer_sync_mode'    => 'ecom_to_erp',
                'sales_order_sync_mode' => 'erp_to_ecom',
            ],
            'jobs'         => [
                'push_product'   => \App\Jobs\Ecom\PushProductToEcomJob::class,
                'push_order'     => \App\Jobs\Ecom\PushOrderToEcomJob::class,
            ],
            'entity_types' => [
                'product'   => ['product'],
                'order'     => ['order', 'sales_order'],
                'customer'  => ['customer'],
                'inventory' => ['inventory'],
            ],
        ],

        // Amazon is a sales channel that lives outside the clean ERP<->Ecom
        // model. Declared here so the channel filters can read it from one
        // place instead of hardcoding 'amazon' in five controllers.
        'amazon' => [
            'adapter'      => null, // not an EcomInterface driver — special channel
            'label'        => 'Amazon',
            'icon'         => '📦',
            'color'        => 'amber',
            'credentials'  => ['amazon_lwa_client_id', 'amazon_lwa_client_secret', 'amazon_refresh_token', 'amazon_marketplace_id'],
            'jobs'         => [
                'push_product'   => \App\Jobs\Amazon\PushProductToAmazonJob::class,
                'push_inventory' => \App\Jobs\Amazon\PushInventoryToAmazonJob::class,
            ],
            'entity_types' => [
                'product'   => ['amazon_product'],
                'order'     => ['amazon_order'],
                'inventory' => ['amazon_inventory'],
            ],
            'is_channel'   => true,  // not selectable as the primary ecom driver
        ],

        // 'woocommerce' => [
        //     'adapter'      => \App\Services\Ecom\WooCommerce\WooCommerceEcomAdapter::class,
        //     'label'        => 'WooCommerce',
        //     'credentials'  => ['woo_store_url', 'woo_consumer_key', 'woo_consumer_secret'],
        //     'jobs'         => ['push_product' => \App\Jobs\Ecom\PushProductToEcomJob::class],
        //     'entity_types' => ['product', 'order', 'customer', 'inventory'],
        //     'webhooks'     => ['signature_header' => 'X-WC-Webhook-Signature'],
        // ],
    ],
];
