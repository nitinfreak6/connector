<?php

namespace App\Services\Ecom\ThreePl\Providers;

use App\Services\Ecom\OrderChangeNotSentException;
use App\Services\Ecom\ThreePl\ThreePlProvider;
use App\Services\Ecom\ThreePl\WareIqClient;
use Carbon\Carbon;
use RuntimeException;

/**
 * WareIQ (India). Docs: https://documenter.getpostman.com/view/17076115/U16nM5Tu
 *
 * Differences from the standard 3PL format that this class absorbs:
 * - a WareIQ product is one SKU (no variants), so each variant becomes a product;
 * - the SKU doubles as the inventory id: stock is read per SKU;
 * - orders are found by their own order id with a search, and cancelled by unique_id;
 * - WareIQ has no product update call, so a changed product must be edited in the dashboard;
 * - a sent order's items cannot be changed; its address only with send_address_changes on.
 */
class WareIqProvider implements ThreePlProvider
{
    /** WareIQ order statuses that mean the parcel has left the warehouse. */
    private const SHIPPED_STATUSES = ['SHIPPED', 'IN TRANSIT', 'DISPATCHED', 'PENDING', 'DELIVERED'];

    /** Statuses before a courier label exists, so a changed address still reaches the parcel. */
    private const ADDRESS_STATUSES = ['NEW', 'NOT SHIPPED'];

    private readonly WareIqClient $client;

    public function __construct(string $host, string $token, private readonly string $version = '')
    {
        $this->client = new WareIqClient($host, $token);
    }

    public function apiVersion(): string
    {
        return $this->version;
    }

    public function testConnection(): array
    {
        try {
            $this->client->get('/warehouses/v1/pickups_and_returns', ['page_number' => 1, 'page_size' => 1]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'Connection test failed: ' . $e->getMessage()];
        }

        return ['ok' => true, 'message' => 'Connection to WareIQ works.'];
    }

    // ── Products ──────────────────────────────────────────────────────────

    public function listProducts(?int $limit = null): array
    {
        $perPage  = $limit !== null && $limit > 0 ? min($limit, 100) : 100;
        $products = [];

        for ($page = 1; $page <= 40; $page++) {
            $result   = $this->client->post('/products/v1/master', [
                'filters' => (object) [], 'page' => $page, 'per_page' => $perPage, 'search_key' => '', 'sort' => 'desc',
            ], ['download' => 'false']);
            $products = array_merge($products, array_map(fn (array $p) => $this->fromMaster($p), $result['data'] ?? []));

            $pages = (int) ($result['meta']['pagination']['total_pages'] ?? 1);
            if ($page >= $pages || ($limit !== null && $limit > 0)) {
                return $limit !== null && $limit > 0 ? array_slice($products, 0, $limit) : $products;
            }
        }

        throw new RuntimeException('WareIQ product list is longer than expected; stopped to avoid an endless loop.');
    }

    public function getProduct(string $id): ?array
    {
        try {
            $data = $this->client->get('/products/v1/details', ['sku_id' => $id])['data'] ?? null;
        } catch (RuntimeException) {
            return null;
        }

        return $data ? $this->fromMaster($data + ['product_name' => $data['name'] ?? '']) : null;
    }

    public function findProductIdBySkus(array $skus): string
    {
        foreach ($skus as $sku) {
            $found = $this->client->post('/products/v1/master', [
                'filters' => (object) [], 'page' => 1, 'per_page' => 20, 'search_key' => (string) $sku, 'sort' => 'desc',
            ], ['download' => 'false'])['data'] ?? [];

            foreach ($found as $product) {
                if (($product['master_sku'] ?? null) === $sku) {
                    return (string) $product['id'];
                }
            }
        }

        return '';
    }

    public function createProduct(array $product): array
    {
        $firstId = null;

        foreach ($product['variants'] as $variant) {
            // There is no update, so a SKU that is already there is left as it is.
            $known = $this->findProductIdBySkus([$variant['sku']]);
            if ($known !== '') {
                $firstId ??= $known;
                continue;
            }

            $body = array_filter([
                'name'   => $variant['name'] ?: $product['name'],
                'sku'    => $variant['sku'],
                'weight' => isset($variant['weight']) ? (string) $variant['weight'] : null,
                'eanupc' => $variant['barcodes'][0]['value'] ?? $variant['gtin'] ?? $variant['upc'] ?? null,
                'hsn'      => $variant['hsn'] ?? null,
                'price'    => $variant['price'] ?? null,
                'tax_rate' => isset($variant['tax_rate']) ? (string) $variant['tax_rate'] : null,
                'product_image' => $variant['image_url'] ?? null,
                'category_name' => $product['category'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');

            if (!empty($variant['dimension'])) {
                $d = $variant['dimension'];
                $body['dimensions'] = [
                    'length'  => (string) ($d['length'] ?? ''),
                    'breadth' => (string) ($d['width'] ?? $d['breadth'] ?? ''),
                    'height'  => (string) ($d['height'] ?? ''),
                ];
            }

            $result = $this->client->post('/products/v1/add_sku', $body);

            if (empty($result['id'])) {
                throw new RuntimeException("WareIQ did not return a product id for SKU {$variant['sku']}.");
            }

            $firstId ??= (string) $result['id'];
        }

        return ['id' => $firstId];
    }

    public function updateProduct(string $id, array $product): array
    {
        // A new size or colour can still be added.
        $this->createProduct($product);

        throw new \App\Services\Ecom\ProductChangeNotSentException(
            "Changed in the ERP, but WareIQ's API cannot change a product (#{$id}). Edit it in the WareIQ dashboard if the change matters.",
            $id
        );
    }

    // ── Orders ────────────────────────────────────────────────────────────

    public function listOrders(int $page, int $limit): array
    {
        $result = $this->client->post('/orders/v2/orders/b2c/all', [
            'filters' => (object) [], 'page' => $page, 'per_page' => $limit,
        ]);

        return array_map(fn (array $o) => $this->withIds($o), $result['data'] ?? []);
    }

    public function getOrder(string $id): array
    {
        $order = $this->client->post('/orders/v2/' . rawurlencode($id))['data'] ?? null;

        if (!$order) {
            throw new RuntimeException("WareIQ order #{$id} was not found.");
        }

        return $this->withIds($order);
    }

    public function findOrderByReference(string $referenceId): ?array
    {
        $found = $this->client->post('/orders/v2/orders/b2c/all', [
            'search'  => ['order_details' => $referenceId, 'exact_search' => true],
            'filters' => (object) [], 'page' => 1, 'per_page' => 10,
        ])['data'] ?? [];

        foreach ($found as $order) {
            if ((string) ($order['order_id'] ?? '') === $referenceId) {
                return $this->withIds($order);
            }
        }

        return null;
    }

    public function createOrder(array $order): array
    {
        $recipient = (array) $order['recipient'];
        $address   = (array) ($recipient['address'] ?? []);
        $products  = [];
        $total     = 0.0;

        // Same-state sales split GST into CGST + SGST; other sales are IGST.
        // The sender's state is set with WAREIQ_ORIGIN_STATE (e.g. "MH").
        $origin    = mb_strtolower(trim((string) config('connectors.ecom.3pl.providers.wareiq.origin_state', '')));
        $sameState = $origin !== '' && $origin === mb_strtolower(trim((string) ($address['state'] ?? '')));

        foreach ($order['products'] as $line) {
            $price    = (float) ($line['unit_price'] ?? 0);
            $amount   = $price * (int) $line['quantity'];
            $discount = (float) ($line['discount'] ?? 0);
            $rate     = (float) ($line['tax_rate'] ?? 0) * 100; // 0.18 -> 18 (%)
            $total   += ($amount - $discount) * (1 + $rate / 100);

            $taxLines = [];
            if ($rate > 0) {
                $taxLines = $sameState
                    ? [['title' => 'CGST', 'rate' => round($rate / 2, 2)], ['title' => 'SGST', 'rate' => round($rate / 2, 2)]]
                    : [['title' => 'IGST', 'rate' => round($rate, 2)]];
            }

            $products[] = array_filter([
                'sku'       => $line['sku'],
                'name'      => $line['name'] ?? $line['sku'],
                'price'     => (string) $price,
                'amount'    => (string) $amount,
                'quantity'  => (int) $line['quantity'],
                'hsn'       => $line['hsn'] ?? null,
                'item_discount' => $discount > 0 ? (string) $discount : null,
                'tax_lines' => $taxLines,
            ], fn ($v) => $v !== null && $v !== '' && $v !== []);
        }
        $shipping = (float) ($order['shipping_charges'] ?? 0);

        // The ERP's own total (tax, discounts and delivery included) is what a COD parcel collects.
        // WareIQ adds shipping_charges on top of total, so the delivery part is taken out of total.
        $total = round(isset($order['total']) ? (float) $order['total'] - $shipping : $total, 2);

        $body = array_filter([
            'order_id'       => $order['reference_id'],
            'full_name'      => $recipient['name'],
            'address1'       => $address['address1'] ?? '',
            'address2'       => $address['address2'] ?? '',
            'city'           => $address['city'] ?? '',
            'pincode'        => $address['zip_code'] ?? '',
            'state'          => $address['state'] ?? '',
            'country'        => $address['country'] ?? '',
            'customer_phone' => $recipient['phone_number'] ?? '',
            'customer_email' => $recipient['email'] ?? '',
            'order_date'     => Carbon::parse($order['purchase_date'])->format('Y-m-d H:i:s'),
            'total'            => (string) $total,
            'shipping_charges' => $shipping > 0 ? (string) $shipping : null,
            'payment_method' => $order['payment_method'] ?? 'prepaid',
            'warehouse'      => $order['warehouse'] ?? $this->pickupPrefix(),
            'products'       => $products,
        ], fn ($v) => $v !== null && $v !== '');

        $result = $this->client->post('/orders/v2/forward/create', $body);
        $data   = $result['data'] ?? $result;

        if (empty($data['unique_id'])) {
            throw new RuntimeException('WareIQ did not return an order id.');
        }

        return $data + ['id' => (string) $data['unique_id'], 'reference_id' => $order['reference_id']];
    }

    /**
     * Pickup point the order ships from: WAREIQ_PICKUP_PREFIX when set, else the
     * only active pickup point of the account. With several and none chosen,
     * nothing is sent and WareIQ keeps the order unassigned.
     */
    private function pickupPrefix(): ?string
    {
        $chosen = trim((string) config('connectors.ecom.3pl.providers.wareiq.pickup_prefix', ''));
        if ($chosen !== '') {
            return $chosen;
        }

        $rows   = $this->client->get('/warehouses/v1/pickups_and_returns')['data']['data'] ?? [];
        $active = array_values(array_filter($rows, fn ($r) => !empty($r['active']) && !empty($r['pickup_warehouse_prefix'])));

        return count($active) === 1 ? (string) $active[0]['pickup_warehouse_prefix'] : null;
    }

    public function cancelOrder(string $id): void
    {
        $result = $this->client->post('/orders/v2/cancel', ['orders' => [['unique_id' => (int) $id]]]);
        $done   = array_map('strval', $result['data']['successful_unique_ids'] ?? []);

        if (!in_array($id, $done, true)) {
            // Already cancelled (e.g. in the WareIQ dashboard): nothing left to do.
            if (strtoupper((string) ($this->getOrder($id)['status'] ?? '')) === 'CANCELED') {
                return;
            }

            throw new RuntimeException("WareIQ could not cancel order #{$id}. It may already be shipped; check it in the WareIQ dashboard.");
        }
    }

    // ── Stock and shipments ───────────────────────────────────────────────

    public function inventoryLevels(array $inventoryIds): array
    {
        $rows = [];

        foreach ($inventoryIds as $sku) {
            try {
                $data = $this->client->get('/products/v1/inventory_details', ['sku' => $sku])['data'] ?? [];
            } catch (RuntimeException $e) {
                if (str_contains($e->getMessage(), 'not found')) {
                    continue; // WareIQ has no stock record for this SKU
                }
                throw $e;
            }

            foreach ($data as $product) {
                $stock = array_filter((array) ($product['inventory'] ?? []), fn ($w) => $w['warehouse'] !== null
                    || ($w['total_quantity'] ?? $w['current_quantity'] ?? $w['available_quantity'] ?? null) !== null);

                // No warehouse stock yet: skip, so the ERP is not set to 0 by mistake.
                if ($stock === []) {
                    continue;
                }

                $onHand    = array_sum(array_map(fn ($w) => (int) ($w['current_quantity'] ?? $w['total_quantity'] ?? 0), $stock));
                $available = array_sum(array_map(fn ($w) => (int) ($w['available_quantity'] ?? 0), $stock));

                $rows[] = [
                    'inventory_id'               => (string) $sku,
                    'sku'                        => (string) ($product['sku'] ?? $sku),
                    'name'                       => (string) ($product['name'] ?? ''),
                    'total_on_hand_quantity'     => $onHand,
                    'total_fulfillable_quantity' => $available,
                    'total_sellable_quantity'    => $available,
                    'total_committed_quantity'   => max(0, $onHand - $available),
                ];
            }
        }

        return $rows;
    }

    /** WareIQ's order list gives no hold reason. */
    public function orderProblem(string $id): ?string
    {
        return null;
    }

    /** WareIQ has no returns list; a return to the sender (RTO) comes from orderOutcome(). */
    public function returns(): array
    {
        return [];
    }

    public function shipmentOrderId(string $shipmentId): ?string
    {
        return null;
    }

    public function orderOutcome(string $id): ?string
    {
        $status = strtoupper(trim((string) ($this->getOrder($id)['status'] ?? '')));

        return match (true) {
            $status === ''                                                => null,
            $status === 'DELIVERED'                                       => 'delivered',
            str_starts_with($status, 'RTO'), str_contains($status, 'RETURN') => 'returned',
            in_array($status, ['CANCELED', 'CANCELLED'], true)            => 'cancelled',
            default                                                       => null,
        };
    }

    /** A WareIQ order is one parcel, so it ships whole: either nothing or everything. */
    public function shipments(string $orderId): array
    {
        $order = $this->getOrder($orderId);

        if (!in_array(strtoupper((string) ($order['status'] ?? '')), self::SHIPPED_STATUSES, true)) {
            return ['shipments' => [], 'complete' => false];
        }

        $shipping = (array) ($order['shipping_details'] ?? []);

        return ['complete' => true, 'shipments' => [[
            'id'              => (string) $order['id'],
            'shipped_at'      => $this->dateOf($order['manifest_time'] ?? null) ?? $this->dateOf($order['order_date'] ?? null),
            'tracking_number' => $shipping['awb'] ?? null,
            'carrier'         => $shipping['courier'] ?? $shipping['shipping_provider'] ?? $order['shipping_provider'] ?? null,
            'tracking_url'    => $shipping['tracking_link'] ?? null,
            'lines'           => array_map(fn (array $p) => [
                'sku'      => (string) ($p['sku'] ?? ''),
                'quantity' => (int) ($p['quantity'] ?? 0),
            ], $order['product_details'] ?? []),
        ]]];
    }

    /**
     * WareIQ posts status updates to one URL set in its dashboard (Settings ->
     * API/Webhooks). order_id there is the reference we sent, the ERP order number.
     */
    public function webhookTarget(array $headers, array $payload): ?array
    {
        $reference = trim((string) ($payload['order_id'] ?? ''));

        return $reference === '' ? null : ['reference' => $reference];
    }

    /** WareIQ does not sign calls: it sends the custom header set in its dashboard, which must equal the secret. */
    public function verifyWebhook(string $rawBody, array $headers, string $secret): bool
    {
        $name = strtolower((string) config('connectors.ecom.3pl.webhook_header', 'X-Webhook-Token'));

        return $secret !== '' && hash_equals($secret, (string) ($headers[$name] ?? ''));
    }

    public function acceptsProductImages(): bool
    {
        return true;
    }

    public function canUpdateOrders(): bool
    {
        return (bool) config('connectors.ecom.3pl.providers.wareiq.send_address_changes', false);
    }

    public function orderContents(string $id): array
    {
        $order    = $this->getOrder($id);
        $customer = (array) ($order['customer_details'] ?? []);

        // No name: WareIQ reads back only the first name, so it cannot be compared.
        $recipient = [
            'address' => [
                'address1' => (string) ($customer['address_one'] ?? ''),
                'address2' => (string) ($customer['address_two'] ?? ''),
                'city'     => (string) ($customer['city'] ?? ''),
                'state'    => (string) ($customer['state'] ?? ''),
                'zip_code' => (string) ($customer['pincode'] ?? ''),
                'country'  => (string) ($customer['country'] ?? ''),
            ],
        ];

        // WareIQ hides part of the email and phone; a hidden value is left out.
        foreach (['email' => 'email', 'phone_number' => 'phone'] as $field => $key) {
            $value = (string) ($customer[$key] ?? '');
            if (!str_contains(strtolower($value), 'xxx')) {
                $recipient[$field] = $value;
            }
        }

        return [
            'recipient' => $recipient,
            'products'  => array_map(fn (array $p) => [
                'sku'      => (string) ($p['sku'] ?? ''),
                'quantity' => (int) ($p['quantity'] ?? 0),
            ], $order['product_details'] ?? []),
        ];
    }

    /** WareIQ's API has no call that changes the items of an order. */
    public function updateOrderItems(string $id, array $products): void
    {
        throw new OrderChangeNotSentException(
            "WareIQ cannot change the items of order #{$id}. Change it in the WareIQ dashboard if it matters."
        );
    }

    public function updateOrderAddress(string $id, array $recipient): void
    {
        $status = strtoupper(trim((string) ($this->getOrder($id)['status'] ?? '')));

        if (!in_array($status, self::ADDRESS_STATUSES, true)) {
            throw new OrderChangeNotSentException(
                "WareIQ order #{$id} is {$status}, so its address was not changed. Change it in the WareIQ dashboard if it matters."
            );
        }

        $address = (array) ($recipient['address'] ?? []);
        $body    = array_filter([
            'full_name'      => $recipient['name'] ?? null,
            'customer_email' => $recipient['email'] ?? null,
            'customer_phone' => $recipient['phone_number'] ?? null,
            'address1'       => $address['address1'] ?? null,
            'city'           => $address['city'] ?? null,
            'pincode'        => $address['zip_code'] ?? null,
            'state'          => $address['state'] ?? null,
            'country'        => $address['country'] ?? null,
        ], fn ($value) => $value !== null && $value !== '');

        // The second line is always sent, so a removed one is cleared.
        $result = $this->client->post('/orders/v2/update/customer_info', [
            'unique_id' => (int) $id,
            'address2'  => (string) ($address['address2'] ?? ''),
        ] + $body);

        if (strtolower((string) ($result['status'] ?? '')) !== 'success') {
            throw new OrderChangeNotSentException(
                "WareIQ did not change the address of order #{$id}: " . ($result['msg'] ?? $result['message'] ?? 'no reason given')
            );
        }
    }

    public function canUpdateProducts(): bool
    {
        return false;
    }

    /** The WareIQ docs have no API for webhook subscriptions: the address is entered in its dashboard. */
    public function canRegisterWebhooks(): bool
    {
        return false;
    }

    public function registerWebhook(string $url): array
    {
        throw new RuntimeException('WareIQ has no API for webhooks. Enter the address in the WareIQ dashboard (Settings, API/Webhooks).');
    }

    public function webhookSubscriptions(): array
    {
        return [];
    }

    public function removeWebhook(string $id): void
    {
        throw new RuntimeException('WareIQ has no API for webhooks. Remove it in the WareIQ dashboard.');
    }

    public function takeWireLog(): array
    {
        return $this->client->takeWireLog();
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    /** A WareIQ master product in the standard read-back format. */
    private function fromMaster(array $product): array
    {
        $sku  = (string) ($product['master_sku'] ?? '');
        $name = (string) ($product['product_name'] ?? $product['name'] ?? '');

        return $product + [
            'name'     => $name,
            'title'    => $name,
            'variants' => [[
                'id'                => $product['id'] ?? null,
                'sku'               => $sku,
                'name'              => $name,
                'inventory_item_id' => $sku,
            ]],
        ];
    }

    private function withIds(array $order): array
    {
        return $order + [
            'id'           => (string) ($order['unique_id'] ?? ''),
            'reference_id' => (string) ($order['order_id'] ?? ''),
        ];
    }

    /** WareIQ writes dates like "25 Oct 2024, 07:19 AM". */
    private function dateOf(mixed $value): ?string
    {
        if (empty($value) || !is_string($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return null;
        }
    }
}
