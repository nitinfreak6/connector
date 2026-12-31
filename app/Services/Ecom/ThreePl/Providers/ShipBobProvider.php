<?php

namespace App\Services\Ecom\ThreePl\Providers;

use App\Services\Ecom\ThreePl\ShipBobClient;
use App\Services\Ecom\ThreePl\ThreePlProvider;
use Illuminate\Support\Facades\Cache;
use App\Services\Ecom\OrderChangeNotSentException;
use RuntimeException;

/**
 * ShipBob API, also used by Jetpack. Docs: https://developer.shipbob.com/
 * The standard 3PL format was modelled on ShipBob, so little is translated here.
 */
class ShipBobProvider implements ThreePlProvider
{
    /** Shipment states that never leave the warehouse. */
    private const DEAD_SHIPMENTS = ['Cancelled', 'CleanSweeped'];

    private readonly ShipBobClient $client;

    public function __construct(private readonly string $host, private readonly string $token, string $version = '')
    {
        $this->client = new ShipBobClient($host, $token, $version);
    }

    public function apiVersion(): string
    {
        return $this->client->version();
    }

    public function testConnection(): array
    {
        try {
            $channels = $this->client->get('/channel')['items'] ?? [];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'Connection test failed: ' . $e->getMessage()];
        }

        $canOrder = collect($channels)->contains(
            fn ($c) => in_array('orders_write', $c['scopes'] ?? [], true)
        );

        return $canOrder
            ? ['ok' => true, 'message' => 'Connection to the 3PL works.']
            : ['ok' => false, 'message' => 'The token connects but has no permission to create orders.'];
    }

    // ── Products ──────────────────────────────────────────────────────────

    public function listProducts(?int $limit = null): array
    {
        $items = $limit !== null && $limit > 0 && $limit <= 250
            ? $this->client->get('/product', ['PageSize' => $limit])['items'] ?? []
            : $this->client->items('/product', ['PageSize' => 250]);

        return array_map(fn (array $p) => $this->normalizeProduct($p), $items);
    }

    public function getProduct(string $id): ?array
    {
        foreach ($this->client->get('/product', ['ProductId' => $id])['items'] ?? [] as $item) {
            if ((string) ($item['id'] ?? '') === $id) {
                return $this->normalizeProduct($item);
            }
        }

        return null;
    }

    public function findProductIdBySkus(array $skus): string
    {
        foreach ($skus as $sku) {
            foreach ($this->client->get('/product', ['SKU' => $sku])['items'] ?? [] as $product) {
                if (in_array($sku, array_column($product['variants'] ?? [], 'sku'), true)) {
                    return (string) $product['id'];
                }
            }
        }

        return '';
    }

    public function createProduct(array $product): array
    {
        $product             = $this->shipBobProduct($product);
        $product['variants'] = array_map(fn (array $v) => $this->withPackaging($v), $product['variants']);

        return $this->client->post('/product', $product + ['type_id' => 1]);
    }

    public function updateProduct(string $id, array $product): array
    {
        $existing = $this->getProduct($id);

        if ($existing === null) {
            throw new RuntimeException("3PL product #{$id} was not found.");
        }

        $product = $this->shipBobProduct($product);

        // ShipBob needs the variant id to update an existing variant.
        // A preference already chosen (e.g. in the ShipBob dashboard) is left alone.
        $bySku = array_column($existing['variants'], null, 'sku');

        // A new size takes the packaging of the ones already there: ShipBob refuses
        // packaging that does not suit the product's category.
        $packed = collect($existing['variants'])->first(
            fn ($v) => !empty($v['packaging_requirement']['id']) && !empty($v['packaging_material_type']['id'])
        );
        $sibling = $packed === null ? [] : [
            'packaging_requirement_id'   => (int) $packed['packaging_requirement']['id'],
            'packaging_material_type_id' => (int) $packed['packaging_material_type']['id'],
        ];

        foreach ($product['variants'] as &$variant) {
            $current = $bySku[$variant['sku']] ?? null;

            if (isset($current['id'])) {
                $variant['id'] = (int) $current['id'];
            }

            // Customs details typed in ShipBob (country, value) are kept; a code already there wins.
            if (isset($variant['customs'], $current['customs'])) {
                if (!empty($current['customs']['hs_tariff_code'])) {
                    unset($variant['customs']);
                } else {
                    $variant['customs'] += array_filter($current['customs'], fn ($value) => $value !== null && $value !== '');
                }
            }

            if (empty($current['packaging_material_type']) && empty($current['packaging_requirement'])) {
                $variant = $this->withPackaging($current === null ? $variant + $sibling : $variant);
            }
        }
        unset($variant);

        return $this->client->patch('/product/' . rawurlencode($id), $product);
    }

    // ── Orders ────────────────────────────────────────────────────────────

    public function listOrders(int $page, int $limit): array
    {
        return $this->client->get('/order', ['Page' => $page, 'Limit' => $limit]);
    }

    public function getOrder(string $id): array
    {
        return $this->client->get('/order/' . rawurlencode($id));
    }

    public function findOrderByReference(string $referenceId): ?array
    {
        foreach ($this->client->get('/order', ['ReferenceIds' => $referenceId]) as $existing) {
            if (($existing['reference_id'] ?? null) === $referenceId) {
                return array_merge($existing, ['id' => (string) $existing['id']]);
            }
        }

        return null;
    }

    public function createOrder(array $order): array
    {
        $result = $this->client->post('/order', $this->shipBobOrder($order), $this->channelHeader());

        if (empty($result['id'])) {
            throw new RuntimeException('3PL did not return an order id.');
        }

        return array_merge($result, ['id' => (string) $result['id']]);
    }

    public function cancelOrder(string $id): void
    {
        $result = $this->client->post('/order/' . rawurlencode($id) . ':cancel', null, $this->channelHeader());

        if (($result['status'] ?? '') !== 'Success') {
            throw new RuntimeException("3PL could not fully cancel order #{$id}. Check it in the 3PL dashboard.");
        }
    }

    // ── Changing a sent order ─────────────────────────────────────────────
    // ShipBob has no order update: the address and the items are changed on the
    // shipment, until it is packed.

    public function canUpdateOrders(): bool
    {
        return true;
    }

    public function orderContents(string $id): array
    {
        $shipments = $this->openShipments($id);
        $products  = [];

        foreach ($shipments as $shipment) {
            foreach ($shipment['products'] ?? [] as $product) {
                $products[] = [
                    'sku'      => (string) ($product['sku'] ?? $product['reference_id'] ?? ''),
                    'quantity' => (int) array_sum(array_column($product['inventory_items'] ?? [], 'quantity')),
                ];
            }
        }

        return ['recipient' => (array) ($shipments[0]['recipient'] ?? []), 'products' => $products];
    }

    public function updateOrderItems(string $id, array $products): void
    {
        $shipments = $this->openShipments($id);

        // Which parcel an item belongs to cannot be decided from here.
        if (count($shipments) !== 1) {
            throw $this->notChanged($id, 'it is split into several shipments');
        }

        $this->changeShipment($id, fn () => $this->client->post(
            '/shipment/' . rawurlencode((string) $shipments[0]['id']) . ':updateLineItemsBySku',
            ['items' => $products]
        ));
    }

    public function updateOrderAddress(string $id, array $recipient): void
    {
        $address = (array) ($recipient['address'] ?? []);
        $body    = array_filter([
            'recipient_name'  => $recipient['name'] ?? null,
            'company_name'    => $address['company_name'] ?? null,
            'street_address1' => $address['address1'] ?? null,
            'city'            => $address['city'] ?? null,
            'state'           => $address['state'] ?? null,
            'zip_code'        => $address['zip_code'] ?? null,
            'country_code'    => $address['country'] ?? null,
            'email'           => $recipient['email'] ?? null,
            'phone_number'    => $recipient['phone_number'] ?? null,
        ], fn ($value) => $value !== null && $value !== '');
        // Always sent, so a removed second line is cleared.
        $body['street_address2'] = (string) ($address['address2'] ?? '');

        foreach ($this->openShipments($id) as $shipment) {
            $this->changeShipment($id, fn () => $this->client->put(
                '/shipment/' . rawurlencode((string) $shipment['id']) . ':updateAddress',
                $body
            ));
        }
    }

    /** @return non-empty-list<array<string, mixed>> the parcels that are not cancelled */
    private function openShipments(string $id): array
    {
        $shipments = array_values(array_filter(
            (array) ($this->getOrder($id)['shipments'] ?? []),
            fn ($s) => is_array($s) && !in_array($s['status'] ?? '', self::DEAD_SHIPMENTS, true)
        ));

        if ($shipments === []) {
            throw $this->notChanged($id, 'it has no open shipment');
        }

        return $shipments;
    }

    /** ShipBob answers 200 with is_success false, or an error naming the shipment's state. */
    private function changeShipment(string $id, \Closure $call): void
    {
        try {
            $result = $call();
        } catch (RuntimeException $e) {
            if (preg_match('/already.?(packed|shipped|picked)|shipment.?(packed|shipped|cancelled|completed)/i', $e->getMessage(), $match)) {
                throw $this->notChanged($id, strtolower(str_replace('_', ' ', $match[0])));
            }
            throw $e;
        }

        if (($result['is_success'] ?? false) !== true) {
            $error = $result['error'] ?? null;
            throw $this->notChanged($id, is_array($error)
                ? (string) ($error['message'] ?? $error['error_code'] ?? $error['code'] ?? json_encode($error))
                : 'no reason given');
        }
    }

    private function notChanged(string $id, string $reason): OrderChangeNotSentException
    {
        return new OrderChangeNotSentException(
            "3PL could not change order #{$id} ({$reason}). Change it in the 3PL dashboard if it matters."
        );
    }

    // ── Stock and shipments ───────────────────────────────────────────────

    public function inventoryLevels(array $inventoryIds): array
    {
        return $this->client->items('/inventory-level', [
            'InventoryIds' => implode(',', $inventoryIds),
            'PageSize'     => 250,
        ]);
    }

    public function shipments(string $orderId): array
    {
        $order  = $this->getOrder($orderId);
        $status = (string) ($order['status'] ?? '');

        // Nothing has left the warehouse before the order is (partly) fulfilled, or a parcel arrived.
        if (!in_array($status, ['Fulfilled', 'PartiallyFulfilled'], true)
            && array_filter((array) ($order['shipments'] ?? []), fn ($s) => is_array($s) && $this->wasDelivered($s)) === []) {
            return ['shipments' => [], 'complete' => false];
        }

        $live = array_values(array_filter(
            $this->client->get('/order/' . rawurlencode($orderId) . '/shipment'),
            fn (array $s) => !in_array($s['status'] ?? '', self::DEAD_SHIPMENTS, true)
        ));
        $sent = array_values(array_filter($live, fn (array $s) => ($s['status'] ?? '') === 'Completed' || $this->wasDelivered($s)));

        return [
            'shipments' => $this->shipmentRows($sent),
            'complete'  => $status !== 'PartiallyFulfilled' && $live !== [] && count($sent) === count($live),
        ];
    }

    /**
     * ShipBob signs calls the "Standard Webhooks" way (API version 2026-07): HMAC-SHA256,
     * base64, over "<webhook-id>.<webhook-timestamp>.<raw body>". The key is the base64
     * part of the subscription secret after "whsec_" (a secret without that prefix is used
     * as it is). webhook-signature lists "v1,<signature>" entries; one must match.
     * The older 1.0/2.0 webhooks have no documented signature and are refused.
     */
    public function verifyWebhook(string $rawBody, array $headers, string $secret): bool
    {
        $id        = (string) ($headers['webhook-id'] ?? '');
        $timestamp = (string) ($headers['webhook-timestamp'] ?? '');
        $signature = trim((string) ($headers['webhook-signature'] ?? ''));

        if ($secret === '' || $id === '' || $timestamp === '' || $signature === '') {
            return false;
        }

        $key = str_starts_with($secret, 'whsec_') ? base64_decode(substr($secret, 6), true) : $secret;
        if ($key === false || $key === '') {
            return false;
        }

        $expected = base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$rawBody}", $key, true));

        foreach (preg_split('/\s+/', $signature) as $entry) {
            [$version, $value] = array_pad(explode(',', $entry, 2), 2, '');

            if ($version === 'v1' && hash_equals($expected, $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Only order and shipment topics matter (not returns, billing, inbound). ShipBob's docs
     * do not show the event body, so the order is looked for under the likely names;
     * when none is found, every open order of the account is checked instead.
     */
    public function webhookTarget(array $headers, array $payload): ?array
    {
        $topic = strtolower((string) ($headers['x-webhook-topic'] ?? $headers['shipbob-topic'] ?? ''));

        if ($topic !== '' && !preg_match('/^(order|shipment)[._]/', $topic)) {
            return null;
        }

        $find = function (array $names) use ($payload): ?string {
            foreach ($names as $name) {
                $value = data_get($payload, $name);

                if ((is_string($value) || is_int($value)) && trim((string) $value) !== '') {
                    return trim((string) $value);
                }
            }

            return null;
        };

        return array_filter([
            'reference' => $find(['reference_id', 'order_reference_id', 'order.reference_id', 'data.reference_id', 'data.order.reference_id']),
            'order_id'  => $find(['order_id', 'shipbob_order_id', 'order.id', 'data.order_id', 'data.order.id']),
        ]);
    }

    /** @return list<array<string, mixed>> */
    /** A delivery date proves the parcel left, even while the status fields lag (seen on the sandbox). */
    private function wasDelivered(array $shipment): bool
    {
        return trim((string) ($shipment['delivery_date'] ?? '')) !== '';
    }

    private function shipmentRows(array $shipments): array
    {
        return array_map(fn (array $s) => [
            'id'              => (string) ($s['id'] ?? ''),
            'shipped_at'      => $s['actual_fulfillment_date'] ?? $s['created_date'] ?? null,
            'tracking_number' => $s['tracking']['tracking_number'] ?? null,
            'carrier'         => $s['tracking']['carrier'] ?? null,
            'tracking_url'    => $s['tracking']['tracking_url'] ?? null,
            'lines'           => array_map(fn (array $p) => [
                'sku'      => (string) ($p['sku'] ?? $p['reference_id'] ?? ''),
                'quantity' => array_sum(array_column($p['inventory_items'] ?? [], 'quantity')),
            ], $s['products'] ?? []),
        ], $shipments);
    }

    /**
     * Cancelled comes from the order status. ShipBob has no delivered order status, but
     * every shipment carries a delivery_date once it reached the customer: the order is
     * delivered when it is fulfilled and all its live shipments have one.
     */
    /** The order orderOutcome() just read, so orderProblem() does not read it twice. */
    private ?array $lastOrder = null;

    /** Shipment or order statuses that need someone to act in ShipBob. */
    private const HELD = ['Exception', 'OnHold'];

    public function orderProblem(string $id): ?string
    {
        $order = (string) ($this->lastOrder['id'] ?? '') === $id ? $this->lastOrder : $this->getOrder($id);
        $held  = array_filter(
            (array) ($order['shipments'] ?? []),
            fn ($s) => is_array($s) && in_array($s['status'] ?? '', self::HELD, true)
        );

        if ($held === [] && !in_array($order['status'] ?? '', self::HELD, true)) {
            return null;
        }

        // ShipBob names its reasons like "PackagePreferenceNotSet".
        $reasons = [];
        foreach ($held as $shipment) {
            foreach ((array) ($shipment['status_details'] ?? []) as $detail) {
                $name = trim((string) ($detail['name'] ?? ''));
                if ($name !== '') {
                    $reasons[$name] = ucfirst(strtolower(trim(preg_replace('/(?<!^)(?=[A-Z])/', ' ', $name))));
                }
            }
        }

        return $reasons === [] ? 'no reason given' : implode(', ', $reasons);
    }

    public function orderOutcome(string $id): ?string
    {
        $order  = $this->lastOrder = $this->getOrder($id);
        $status = strtolower(trim((string) ($order['status'] ?? '')));

        if (in_array($status, ['cancelled', 'canceled'], true)) {
            return 'cancelled';
        }

        // "Processing" too: the delivery dates can be there before ShipBob moves the order on.
        if (!in_array($status, ['fulfilled', 'processing'], true)) {
            return null;
        }

        $live = array_filter(
            (array) ($order['shipments'] ?? []),
            fn ($s) => is_array($s) && !in_array($s['status'] ?? '', self::DEAD_SHIPMENTS, true)
        );

        foreach ($live as $shipment) {
            if (!$this->wasDelivered($shipment)) {
                return null;
            }
        }

        return $live === [] ? null : 'delivered';
    }

    // ── Returns ───────────────────────────────────────────────────────────

    /** ShipBob return status => stage. */
    private const RETURN_STAGES = [
        'awaitingarrival' => 'expected',
        'arrived'         => 'arrived',
        'processing'      => 'arrived',
        'completed'       => 'completed',
        'cancelled'       => 'cancelled',
    ];

    public function returns(): array
    {
        // Returns created in this period; older ones are settled and not read again.
        $days = max(1, (int) config('connectors.ecom.3pl.providers.shipbob.returns_days', 90));
        $rows = [];

        foreach ($this->client->items('/return', ['StartDate' => now()->subDays($days)->toDateString(), 'Limit' => 100]) as $return) {
            $stage = self::RETURN_STAGES[$this->plainWord($return['status'] ?? '')] ?? null;
            if ($stage === null || empty($return['id'])) {
                continue;
            }

            $rows[] = [
                'id'              => (string) $return['id'],
                'stage'           => $stage,
                'to_sender'       => in_array($this->plainWord($return['return_type'] ?? ''), ['rts', 'returntosender'], true),
                'shipment_id'     => (string) ($return['original_shipment_id'] ?? ''),
                'reference'       => (string) ($return['store_order_id'] ?? ''),
                'tracking_number' => $return['tracking_number'] ?? null,
                'items'           => array_map(fn (array $item) => [
                    'sku'      => (string) ($item['sku'] ?? ''),
                    'name'     => (string) ($item['name'] ?? $item['sku'] ?? ''),
                    'quantity' => (int) ($item['quantity'] ?? 0),
                    'actions'  => $this->returnActions((array) ($item['action_taken'] ?? [])),
                ], array_values((array) ($return['inventory'] ?? []))),
            ];
        }

        return $rows;
    }

    public function shipmentOrderId(string $shipmentId): ?string
    {
        $orderId = $this->client->get('/shipment/' . rawurlencode($shipmentId))['order_id'] ?? null;

        return $orderId ? (string) $orderId : null;
    }

    /** "Awaiting Arrival" and "AwaitingArrival" are the same value; ShipBob sends both forms. */
    private function plainWord(mixed $value): string
    {
        return (string) preg_replace('/[^a-z]/', '', strtolower((string) $value));
    }

    /** @return list<string> e.g. ["Restock 2", "Dispose 1"]; action numbers without a name are left out */
    private function returnActions(array $taken): array
    {
        $actions = [];

        foreach ($taken as $done) {
            $action = trim((string) ($done['action'] ?? ''));
            if ($action !== '' && !is_numeric($action)) {
                $actions[] = trim($action . ' ' . ($done['quantity_processed'] ?? ''));
            }
        }

        return $actions;
    }

    // ── Webhook subscriptions (API 2026-07: POST/GET/DELETE /webhook) ─────

    /** Events that change what the connector reports: shipped, delivered, cancelled. */
    private const WEBHOOK_TOPICS = [
        'order.shipped',
        'order.delivered',
        'order.shipment.delivered',
        'order.shipment.cancelled',
    ];

    /** ShipBob's API has no image upload; images are added in its dashboard. */
    public function acceptsProductImages(): bool
    {
        return false;
    }

    public function canUpdateProducts(): bool
    {
        return true;
    }

    public function canRegisterWebhooks(): bool
    {
        return true;
    }

    /**
     * ShipBob signs with a secret shaped "whsec_" + 32 base64 characters, which is the
     * base64 of 24 random bytes. We choose it, send it, and keep what ShipBob returns.
     */
    public function registerWebhook(string $url): array
    {
        $secret  = 'whsec_' . base64_encode(random_bytes(24));
        $created = $this->client->post('/webhook', [
            'topics'      => self::WEBHOOK_TOPICS,
            'url'         => $url,
            'description' => 'ERP connector: order shipped, delivered, cancelled',
            'secret'      => $secret,
        ]);

        if (trim((string) ($created['id'] ?? '')) === '') {
            throw new RuntimeException('The 3PL accepted the webhook but returned no id.');
        }

        return [
            'id'     => (string) $created['id'],
            'topics' => array_values($created['topics'] ?? self::WEBHOOK_TOPICS),
            'secret' => trim((string) ($created['secret'] ?? '')) !== '' ? (string) $created['secret'] : $secret,
        ];
    }

    public function webhookSubscriptions(): array
    {
        return array_map(fn (array $w) => [
            'id'     => (string) ($w['id'] ?? ''),
            'url'    => (string) ($w['url'] ?? ''),
            'topics' => array_values($w['topics'] ?? []),
        ], $this->client->items('/webhook', ['RecordsPerPage' => 100]));
    }

    public function removeWebhook(string $id): void
    {
        $this->client->delete('/webhook/' . rawurlencode($id));
    }

    public function takeWireLog(): array
    {
        return $this->client->takeWireLog();
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    /** Orders must be sent with the id of a channel the token may write to. */
    private function channelHeader(): array
    {
        $key = 'threepl_channel_' . md5($this->host . '|' . $this->token);

        $channelId = Cache::remember($key, 3600, function () {
            foreach ($this->client->get('/channel')['items'] ?? [] as $channel) {
                if (in_array('orders_write', $channel['scopes'] ?? [], true)) {
                    return (int) $channel['id'];
                }
            }

            throw new RuntimeException('The 3PL token has no channel with permission to create orders.');
        });

        return ['shipbob_channel_id' => (string) $channelId];
    }

    /**
     * The standard product in ShipBob's terms: weight in ounces, the HSN/HS code as
     * the customs tariff code. It has no price or tax fields, and no API for images.
     */
    private function shipBobProduct(array $product): array
    {
        // ShipBob's categories are its own numbered list, not names.
        unset($product['category']);

        $factor = (float) config('connectors.ecom.3pl.providers.shipbob.weight_factor', 0);

        $product['variants'] = array_map(function (array $v) use ($factor) {
            if (isset($v['weight']) && $factor > 0) {
                $v['weight'] = round((float) $v['weight'] * $factor, 2);
            }
            if (!empty($v['hsn'])) {
                $v['customs'] = ['hs_tariff_code' => (string) $v['hsn']];
            }

            return array_diff_key($v, array_flip(['hsn', 'price', 'tax_rate']));
        }, $product['variants'] ?? []);

        return $product;
    }

    /** The configured packaging preference, without which ShipBob holds the order. */
    private function withPackaging(array $variant): array
    {
        $packaging = (array) config('connectors.ecom.3pl.providers.shipbob.packaging', []);

        return $variant + array_filter([
            'packaging_requirement_id'   => (int) ($packaging['requirement_id'] ?? 0),
            'packaging_material_type_id' => (int) ($packaging['material_type_id'] ?? 0),
        ]);
    }

    /** ShipBob has no payment method or tax fields (India); drop what it would reject. */
    private function shipBobOrder(array $order): array
    {
        unset($order['payment_method'], $order['total'], $order['shipping_charges']);
        $order['products'] = array_map(
            fn (array $p) => array_diff_key($p, array_flip(['hsn', 'tax_rate', 'discount'])),
            $order['products'] ?? []
        );

        return $order;
    }

    private function normalizeProduct(array $product): array
    {
        $product['title']    = $product['name'] ?? '';
        $product['variants'] = array_map(fn (array $v) => $v + [
            'inventory_item_id' => $v['inventory']['inventory_id'] ?? null,
        ], $product['variants'] ?? []);

        return $product;
    }
}
