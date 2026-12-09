<?php

namespace App\Services\Ecom\ThreePl\Providers;

use App\Services\Ecom\ThreePl\ShipBobClient;
use App\Services\Ecom\ThreePl\ThreePlProvider;
use Illuminate\Support\Facades\Cache;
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
        return $this->client->post('/product', $this->shipBobProduct($product) + ['type_id' => 1]);
    }

    public function updateProduct(string $id, array $product): array
    {
        $existing = $this->getProduct($id);

        if ($existing === null) {
            throw new RuntimeException("3PL product #{$id} was not found.");
        }

        $product = $this->shipBobProduct($product);

        // ShipBob needs the variant id to update an existing variant.
        $idsBySku = array_column($existing['variants'], 'id', 'sku');
        foreach ($product['variants'] as &$variant) {
            if (isset($idsBySku[$variant['sku']])) {
                $variant['id'] = (int) $idsBySku[$variant['sku']];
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

    // ── Stock and shipments ───────────────────────────────────────────────

    public function inventoryLevels(array $inventoryIds): array
    {
        return $this->client->items('/inventory-level', [
            'InventoryIds' => implode(',', $inventoryIds),
            'PageSize'     => 250,
        ]);
    }

    public function completedShipments(string $orderId): ?array
    {
        if (($this->getOrder($orderId)['status'] ?? '') !== 'Fulfilled') {
            return null;
        }

        $shipments = array_values(array_filter(
            $this->client->get('/order/' . rawurlencode($orderId) . '/shipment'),
            fn (array $s) => !in_array($s['status'] ?? '', self::DEAD_SHIPMENTS, true)
        ));

        if ($shipments === [] || array_filter($shipments, fn (array $s) => ($s['status'] ?? '') !== 'Completed')) {
            return null;
        }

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

    public function orderOutcome(string $id): ?string
    {
        // Only cancellations are read from ShipBob's order status.
        $status = strtolower(trim((string) ($this->getOrder($id)['status'] ?? '')));

        return in_array($status, ['cancelled', 'canceled'], true) ? 'cancelled' : null;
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

    /** ShipBob has no HSN, price or tax fields (India); drop what it would reject. */
    private function shipBobProduct(array $product): array
    {
        $product['variants'] = array_map(
            fn (array $v) => array_diff_key($v, array_flip(['hsn', 'price', 'tax_rate'])),
            $product['variants'] ?? []
        );

        return $product;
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
