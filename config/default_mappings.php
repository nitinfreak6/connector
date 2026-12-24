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

    // Shopify stores. Warehouses are not guessed (a store has several locations):
    // map them under Mappings -> Warehouse.
    'shopify' => [
        // Shopify into Zoho Inventory: products, customers and orders.
        'zoho' => [
            'product|ecom_to_erp' => [
                ['template', 'name', 'title'],
                ['template', 'description_sale', 'descriptionHtml', null, 'optional'],
                ['template', 'image_url', 'images.0.url', 'optional'],
                ['variant', 'default_code', 'sku'],
                ['variant', 'list_price', 'price', null, '0'],
                ['variant', 'barcode', 'barcode', null, 'optional'],
                ['variant', 'weight', 'inventoryItem.measurement.weight.value', null, '0'],
                ['variant', 'weight_unit', 'inventoryItem.measurement.weight.unit', null, 'optional'],
                ['variant', 'l10n_in_hsn_code', 'inventoryItem.harmonizedSystemCode', null, 'optional'],
            ],
            'customer|ecom_to_erp' => [
                ['default', 'name', 'name', null, 'optional'],
                ['default', 'email', 'email', null, 'optional'],
                ['default', 'phone', 'phone', null, 'optional'],
                ['default', 'street', 'addresses.address1', 'optional'],
                ['default', 'street2', 'addresses.address2', 'optional'],
                ['default', 'city', 'addresses.city', 'optional'],
                ['default', 'zip', 'addresses.zip', 'optional'],
                ['default', 'state_code', 'addresses.provinceCode', 'optional'],
                ['default', 'country_code', 'addresses.countryCode', 'optional'],
            ],
            'sales_order|ecom_to_erp' => [
                ['header', 'client_order_ref', 'name'],
                ['header', 'partner_id', 'email', 'optional'],
                ['header', 'date_order', 'createdAt', 'optional'],
                ['header', 'order_total', 'currentTotalPriceSet.shopMoney.amount', 'optional'],
                ['header', 'shipping_charges', 'totalShippingPriceSet.shopMoney.amount', 'optional'],
                ['header', 'shipping_address.name', 'shippingAddress.name', 'optional'],
                ['header', 'shipping_address.street', 'shippingAddress.address1', 'optional'],
                ['header', 'shipping_address.street2', 'shippingAddress.address2', 'optional'],
                ['header', 'shipping_address.city', 'shippingAddress.city', 'optional'],
                ['header', 'shipping_address.state_code', 'shippingAddress.provinceCode', 'optional'],
                ['header', 'shipping_address.zip', 'shippingAddress.zip', 'optional'],
                ['header', 'shipping_address.country_code', 'shippingAddress.countryCodeV2', 'optional'],
                ['header', 'shipping_address.phone', 'shippingAddress.phone', 'optional'],
                ['header', 'order_line', 'lineItems', 'line_container'],
                ['line', 'product_id', 'lineItems.sku', 'resolve_product_by_sku'],
                ['line', 'product_uom_qty', 'lineItems.quantity'],
                ['line', 'price_unit', 'lineItems.originalUnitPriceSet.shopMoney.amount'],
                ['line', 'discount_amount', 'lineItems.discountAllocations.0.allocatedAmountSet.shopMoney.amount', 'optional'],
                ['line', 'name', 'lineItems.title'],
            ],
        ],
        'odoo' => [
            'product|erp_to_ecom' => [
                ['template', 'name', 'title'],
                ['template', 'description_sale', 'descriptionHtml', null, 'optional'],
                ['template', 'categ_id', 'productType', 'array_second', 'optional'],
                ['template', 'website_meta_keywords', 'tags', null, 'optional'],
                // Published on the website = active in Shopify, else draft.
                ['template', 'is_published', 'status', null, 'draft'],
                ['template', 'image_1920', 'images', null, 'optional'],
                // Size, colour and so on: option name first, then the variant's value.
                ['variant', '_attribute_values.0.attribute_id', 'optionValues.0.optionName', 'array_second', 'optional'],
                ['variant', '_attribute_values.0.name', 'optionValues.0.name', null, 'optional'],
                ['variant', '_attribute_values.1.attribute_id', 'optionValues.1.optionName', 'array_second', 'optional'],
                ['variant', '_attribute_values.1.name', 'optionValues.1.name', null, 'optional'],
                ['variant', '_attribute_values.2.attribute_id', 'optionValues.2.optionName', 'array_second', 'optional'],
                ['variant', '_attribute_values.2.name', 'optionValues.2.name', null, 'optional'],
                ['variant', 'default_code', 'inventoryItem.sku'],
                ['variant', 'lst_price', 'price', null, '0.00'],
                ['variant', 'barcode', 'barcode', null, 'optional'],
                ['variant', 'weight', 'inventoryItem.measurement.weight.value', null, '0'],
                ['variant', null, 'inventoryItem.measurement.weight.unit', null, 'KILOGRAMS', 'custom'],
            ],
            'product|ecom_to_erp' => [
                ['template', 'name', 'title'],
                ['template', 'description_sale', 'description_html', null, 'optional'],
                ['variant', 'default_code', 'sku'],
                ['variant', 'list_price', 'price', null, 'optional'],
                ['variant', 'barcode', 'barcode', null, 'optional'],
                ['variant', 'weight', 'weight', null, '0'],
            ],
            'customer|ecom_to_erp' => [
                // Left empty by Shopify, so the full name is built from first and last.
                ['default', 'name', 'name', null, 'optional'],
                ['default', 'email', 'email', null, 'optional'],
                ['default', 'phone', 'phone', null, 'optional'],
                ['default', 'comment', 'note', null, 'optional'],
                ['default', 'street', 'addresses.address1', 'optional'],
                ['default', 'street2', 'addresses.address2', 'optional'],
                ['default', 'city', 'addresses.city', 'optional'],
                ['default', 'zip', 'addresses.zip', 'optional'],
                ['default', 'state_id', 'addresses.provinceCode', 'resolve_state_id:addresses.countryCode', 'optional'],
                ['default', 'country_code', 'addresses.countryCode', 'optional'],
            ],
            'sales_order|ecom_to_erp' => [
                ['header', 'client_order_ref', 'name'],
                ['header', 'partner_id', 'email'],
                ['line', 'product_id', 'lineItems.sku', 'resolve_product_by_sku'],
                ['line', 'product_uom_qty', 'lineItems.quantity'],
                ['line', 'price_unit', 'lineItems.originalUnitPriceSet.shopMoney.amount'],
                ['line', 'name', 'lineItems.title'],
            ],
            'inventory|ecom_to_erp' => [
                ['default', 'product_id', 'sku', 'resolve_product_by_sku'],
                ['default', 'quantity', 'quantity'],
                ['default', 'location_id', 'shopify_location_id', 'channel_map:warehouse'],
            ],
            'dispatch|ecom_to_erp' => [
                ['header', 'carrier_tracking_ref', 'trackingInfo.number', null, 'optional'],
                ['header', 'move_ids', 'fulfillmentLineItems', 'line_container'],
                ['line', 'product_id', 'fulfillmentLineItems.lineItem.sku', 'resolve_product_by_sku'],
                ['line', 'quantity', 'fulfillmentLineItems.quantity'],
            ],
        ],
    ],

    // 3PL accounts: the connector's standard 3PL format, the same for every
    // provider (ShipBob, ...). Each provider translates it to its own API.
    'threepl' => [
        'odoo' => [
            'product|erp_to_ecom' => [
                ['template', 'name', 'name'],
                ['variant', 'default_code', 'sku'],
                ['variant', 'barcode', 'barcode', null, 'optional'],
                ['variant', 'weight', 'weight', null, 'optional'],
                // India: HSN code (India localisation), selling price and tax rate.
                ['variant', 'l10n_in_hsn_code', 'hsn', null, 'optional'],
                ['variant', 'lst_price', 'price', null, 'optional'],
                ['variant', 'tax_rate', 'tax_rate', null, 'optional'],
                // Kept by 3PLs that take a category by name (WareIQ).
                ['template', 'categ_id', 'category', 'array_second', 'optional'],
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
        'zoho' => [
            'product|erp_to_ecom' => [
                ['template', 'name', 'name'],
                ['variant', 'default_code', 'sku'],
                ['variant', 'barcode', 'barcode', null, 'optional'],
                ['variant', 'weight', 'weight', null, 'optional'],
                ['variant', 'l10n_in_hsn_code', 'hsn', null, 'optional'],
                ['variant', 'lst_price', 'price', null, 'optional'],
                ['variant', 'tax_rate', 'tax_rate', null, 'optional'],
                ['template', 'categ_id', 'category', 'array_second', 'optional'],
            ],
            'sales_order|erp_to_ecom' => [
                ['header', 'name', 'reference_id'],
                ['header', 'name', 'order_number'],
                ['header', 'date_order', 'purchase_date'],
                ['header', null, 'shipping_method', null, 'Standard', 'custom'],
                ['header', null, 'type', null, 'DTC', 'custom'],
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
                ['header', 'tracking_number', 'tracking_number'],
                ['header', 'line_items', 'line_items', 'line_container'],
                ['line', 'product_id', 'line_items.sku', 'resolve_product_by_sku'],
                ['line', 'quantity', 'line_items.quantity'],
            ],
        ],
    ],
];
