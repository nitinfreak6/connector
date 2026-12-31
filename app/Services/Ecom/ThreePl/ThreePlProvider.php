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
     * Parcels of an order that have left the warehouse (one entry each) and
     * whether the whole order has shipped. 'complete' is false while anything
     * is still to ship, so a partly shipped order is reported as it goes.
     *
     * @return array{shipments: list<array<string, mixed>>, complete: bool}
     */
    public function shipments(string $orderId): array;

    /**
     * Whether a webhook call really comes from this 3PL, given the secret saved
     * on the account. Each 3PL signs in its own way (a fixed header value, an
     * HMAC, ...). False when this 3PL sends no webhooks.
     *
     * @param  array<string, string>  $headers  request headers, names in lower case
     */
    public function verifyWebhook(string $rawBody, array $headers, string $secret): bool;

    /**
     * Which order a (verified) webhook call is about. The call is only a
     * trigger: the order is then read from the 3PL's API.
     *
     * Returns null when the call is not about an order (ignored), otherwise
     * ['reference' => the ERP order number we sent, 'order_id' => the 3PL's order id],
     * with either left out when the call does not say; with neither, every open
     * order of the account is checked.
     *
     * @param  array<string, string>  $headers  request headers, names in lower case
     * @param  array<string, mixed>   $payload  the JSON body of the call
     * @return array{reference?: string, order_id?: string}|null
     */
    public function webhookTarget(array $headers, array $payload): ?array;

    /** Whether createProduct() passes on an image address ('image_url' on each variant). */
    public function acceptsProductImages(): bool;

    /** Whether an order already sent can be changed (the three methods below). */
    public function canUpdateOrders(): bool;

    /**
     * What the 3PL has for an order now.
     *
     * @return array{recipient: array<string, mixed>, products: list<array{sku: string, quantity: int}>}
     */
    public function orderContents(string $id): array;

    /**
     * Replace the items of an order. Throws OrderChangeNotSentException once the
     * parcel can no longer be changed.
     *
     * @param  list<array{sku: string, quantity: int}>  $products  the complete list, one row per SKU
     */
    public function updateOrderItems(string $id, array $products): void;

    /** Change who and where an order goes to; throws like updateOrderItems(). */
    public function updateOrderAddress(string $id, array $recipient): void;

    /** Whether updateProduct() can change a product the 3PL already has. */
    public function canUpdateProducts(): bool;

    /**
     * Whether this 3PL lets us create webhook subscriptions through its API.
     * When false, the webhook address is entered in the 3PL's own dashboard.
     */
    public function canRegisterWebhooks(): bool;

    /**
     * Subscribe the 3PL to call $url on order events. The provider chooses the events
     * and the signing secret (or uses the one the 3PL returns).
     *
     * @return array{id: string, topics: list<string>, secret: string}
     */
    public function registerWebhook(string $url): array;

    /** @return list<array{id: string, url: string, topics: list<string>}> */
    public function webhookSubscriptions(): array;

    public function removeWebhook(string $id): void;

    /** @return list<array<string, mixed>> API calls made since the last take, for the sync log */
    public function takeWireLog(): array;

    /**
     * Where a sent order ended up, when it is final: 'delivered', 'returned'
     * (back to the sender) or 'cancelled'. Null while it is still on its way,
     * or when this 3PL does not report it.
     */
    public function orderOutcome(string $id): ?string;

    /**
     * Why the 3PL is holding an open order back (no stock, bad address, ...), in words.
     * Null when it is not held, or when this 3PL does not say. Asked right after
     * orderOutcome() for the same order.
     */
    public function orderProblem(string $id): ?string;

    /**
     * Parcels coming back, or already back, at the 3PL. Each return:
     * ['id', 'stage' ('expected', 'arrived', 'completed' or 'cancelled'), 'to_sender' (bool),
     *  'shipment_id', 'reference' (our order number, when known), 'tracking_number',
     *  'items' => [['sku', 'name', 'quantity', 'actions' => what was done with them, e.g. "Restock 1"]]]
     * Empty when this 3PL does not list returns (it may still report 'returned' from orderOutcome()).
     *
     * @return list<array<string, mixed>>
     */
    public function returns(): array;

    /** The order a shipment (parcel) belongs to, or null when unknown. */
    public function shipmentOrderId(string $shipmentId): ?string;
}
