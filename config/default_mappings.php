<?php

/*
|--------------------------------------------------------------------------
| Starting field mappings
|--------------------------------------------------------------------------
| A driver in config/connectors.php points at one set here with
| 'default_mappings'. They are copied into Field Config when an account of that
| driver is saved; after that, edit them in Field Config, not here.
|
| Layout: set => ERP driver => "entity|direction" => rows
| Row:    [scope, erp_field, ecom_field, transform, default_value, field_type]
*/

return [

    // 3PL accounts: the connector's standard 3PL format, the same for every
    // provider (ShipBob, ...). Each provider translates it to its own API.
    'threepl' => [
        'odoo' => [
            'product|erp_to_ecom' => [
                ['template', 'name', 'name'],
                ['variant', 'default_code', 'sku'],
                ['variant', 'barcode', 'barcode', null, 'optional'],
                // India: HSN code (India localisation), selling price and tax rate.
                ['variant', 'l10n_in_hsn_code', 'hsn', null, 'optional'],
                ['variant', 'lst_price', 'price', null, 'optional'],
                ['variant', 'tax_rate', 'tax_rate', null, 'optional'],
            ],
            'sales_order|erp_to_ecom' => [
                ['header', 'name', 'reference_id'],
                ['header', 'name', 'order_number'],
                ['header', 'date_order', 'purchase_date'],
                ['header', null, 'shipping_method', null, 'Standard', 'custom'],
                ['header', null, 'type', null, 'DTC', 'custom'],
                // Cash on delivery when the payment term says so (connectors.ecom.3pl.cod_keywords).
                ['header', 'payment_term_name', 'payment_method', null, 'optional'],
                ['header', 'order_total', 'total', null, 'optional'],
                ['header', 'shipping_charges', 'shipping_charges', null, 'optional'],
                ['header', 'shipping_address.name', 'recipient.name'],
                ['header', 'shipping_address.email', 'recipient.email'],
                ['header', 'shipping_address.phone', 'recipient.phone_number'],
                ['header', 'shipping_address.street', 'recipient.address.address1'],
                ['header', 'shipping_address.street2', 'recipient.address.address2'],
                ['header', 'shipping_address.city', 'recipient.address.city'],
                ['header', 'shipping_address.state_code', 'recipient.address.state'],
                ['header', 'shipping_address.zip', 'recipient.address.zip_code'],
                ['header', 'shipping_address.country_code', 'recipient.address.country'],
                ['header', 'order_line', 'line_items', 'line_container'],
                ['line', 'product_sku', 'line_items.reference_id'],
                ['line', 'product_uom_qty', 'line_items.quantity'],
                ['line', 'name', 'line_items.name'],
                ['line', 'price_unit', 'line_items.unit_price'],
                ['line', 'hsn', 'line_items.hsn', null, 'optional'],
                ['line', 'tax_rate', 'line_items.tax_rate', null, 'optional'],
                ['line', 'discount_amount', 'line_items.discount', null, 'optional'],
            ],
            'inventory|ecom_to_erp' => [
                ['default', 'product_id', 'sku', 'resolve_product_by_sku'],
                ['default', 'quantity', 'total_on_hand_quantity'],
                ['default', 'location_id', 'location_id', 'channel_map:warehouse'],
            ],
            'dispatch|ecom_to_erp' => [
                ['header', 'carrier_tracking_ref', 'tracking_number'],
                ['header', 'move_ids', 'line_items', 'line_container'],
                ['line', 'product_id', 'line_items.sku', 'resolve_product_by_sku'],
                ['line', 'quantity', 'line_items.quantity'],
            ],
        ],
    ],
];
