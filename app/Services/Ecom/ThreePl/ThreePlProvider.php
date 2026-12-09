<?php

namespace App\Services\Ecom\ThreePl;

/**
 * One 3PL's API (ShipBob, ShipHero, ...). Providers are listed in
 * config/connectors.php under ecom.3pl.providers and chosen per 3PL account.
 *
 * Everything going in and out uses the connector's standard 3PL format, so
 * field mappings, settings and the ERP side are the same for every provider:
 *
 * Product:   ['name', 'variants' => [['sku', 'name', 'barcodes' => [['value']], 'gtin', 'upc', 'weight', 'dimension',
 *             'hsn', 'price', 'tax_rate' (0.18 = 18%)]]]  (hsn, price, tax_rate only when known; ignore if unsupported)
 * Product read back: ['id', 'name', 'title', 'variants' => [['id', 'sku', 'name', 'inventory_item_id']]]
 * Order:     ['reference_id', 'order_number', 'type', 'shipping_method', 'purchase_date', 'gift_message',
 *             'payment_method' ('prepaid' or 'cod'),
 *             'total' (what the customer pays in all: tax, discounts and shipping included; the COD amount),
 *             'shipping_charges' (delivery charge incl. tax),
 *             'recipient' => ['name', 'email', 'phone_number', 'address' => ['address1', 'address2',
 *             'company_name', 'city', 'state', 'zip_code', 'country']],
 *             'products' => [['reference_id', 'sku', 'quantity', 'name', 'unit_price', 'hsn', 'tax_rate',
 *             'discount' (amount off the line, before tax)]]]
 * Order read back: at least ['id', 'reference_id']
 * Stock row: ['inventory_id', 'sku', 'name', 'total_on_hand_quantity', 'total_fulfillable_quantity',
 *             'total_committed_quantity', 'total_sellable_quantity']
 * Shipment:  ['id', 'shipped_at', 'tracking_number', 'carrier', 'tracking_url',
 *             'lines' => [['sku', 'quantity']]]
 */
interface ThreePlProvider
{
    /** API version saved on the account, for reference. */
    public function apiVersion(): string;

    /** @return array{ok: bool, message: string} */
    public function testConnection(): array;

    /** @return list<array<string, mixed>> products, read-back format */
    public function listProducts(?int $limit = null): array;

    /** @return array<string, mixed>|null product, read-back format */
    public function getProduct(string $id): ?array;

    /** Id of the 3PL product that has one of these SKUs, or '' when none. */
    public function findProductIdBySkus(array $skus): string;

    /** @return array<string, mixed> created product, with 'id' */
    public function createProduct(array $product): array;

    /** @return array<string, mixed> updated product, with 'id' */
    public function updateProduct(string $id, array $product): array;

    /** @return array<int|string, mixed> */
    public function listOrders(int $page, int $limit): array;

    /** @return array<string, mixed> */
    public function getOrder(string $id): array;

    /** @return array<string, mixed>|null the order with this reference, with 'id' */
    public function findOrderByReference(string $referenceId): ?array;

    /** @return array<string, mixed> created order, with 'id' */
    public function createOrder(array $order): array;

    /** Throws when the 3PL could not cancel the whole order. */
    public function cancelOrder(string $id): void;

    /**
     * @param  list<string>  $inventoryIds  the inventory_item_id of each variant
     * @return list<array<string, mixed>> stock rows
     */
    public function inventoryLevels(array $inventoryIds): array;

    /**
     * Shipments of an order, only once the whole order has shipped.
     *
     * @return list<array<string, mixed>>|null null while anything is still to ship
     */
    public function completedShipments(string $orderId): ?array;

    /** @return list<array<string, mixed>> API calls made since the last take, for the sync log */
    public function takeWireLog(): array;

    /**
     * Where a sent order ended up, when it is final: 'delivered', 'returned'
     * (back to the sender) or 'cancelled'. Null while it is still on its way,
     * or when this 3PL does not report it.
     */
    public function orderOutcome(string $id): ?string;
}
