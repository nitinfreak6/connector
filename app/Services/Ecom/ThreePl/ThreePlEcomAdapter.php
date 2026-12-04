<?php

namespace App\Services\Ecom\ThreePl;

use App\Models\EcomAccount;
use App\Models\SyncMapping;
use App\Services\ConnectorAccountContext;
use App\Services\Ecom\EcomInterface;
use App\Services\FieldMappingService;
use App\Services\SettingsService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * 3PL warehouse (Jetpack / ShipBob API) in the e-commerce slot.
 *
 * ERP -> 3PL: products and sales orders.
 * 3PL -> ERP: stock levels and shipments with tracking.
 *
 * Credentials come from the 3PL account (ecom_accounts of the active driver):
 * shop = environment, access_token = API token, sync_from = oldest order to send.
 */
class ThreePlEcomAdapter implements EcomInterface
{
    /** Stock is reported across all 3PL warehouses, so there is one location. */
    public const LOCATION_ID = '3PL';

    /** Shipment states that never leave the warehouse. */
    private const DEAD_SHIPMENTS = ['Cancelled', 'CleanSweeped'];

    private ?ShipBobClient $client = null;
    private ?string $clientKey = null;

    /** The key this adapter is registered under in config/connectors.php. */
    public function driverName(): string
    {
        return app(SettingsService::class)->ecomDriver();
    }

    public function defaultLocationId(): string
    {
        return self::LOCATION_ID;
    }

    /** @return list<array<string, mixed>> */
    public function takeWireLog(): array
    {
        return $this->client?->takeWireLog() ?? [];
    }

    // ── Products ──────────────────────────────────────────────────────────

    public function getProducts(array $filters = []): array
    {
        $limit = (int) ($filters['limit'] ?? 0);

        if ($limit > 0 && $limit <= 250) {
            $items = $this->client()->get('/product', ['PageSize' => $limit])['items'] ?? [];
        } else {
            $items = $this->client()->items('/product', ['PageSize' => 250]);
        }

        return array_map(fn (array $p) => $this->normalizeProduct($p), $items);
    }

    public function getProduct(string|int $id): ?array
    {
        $items = $this->client()->get('/product', ['ProductId' => $id])['items'] ?? [];

        foreach ($items as $item) {
            if ((string) ($item['id'] ?? '') === (string) $id) {
                return $this->normalizeProduct($item);
            }
        }

        return null;
    }

    public function createProduct(array $payload): array
    {
        return $this->client()->post('/product', $this->productBody($payload) + ['type_id' => 1]);
    }

    public function updateProduct(string|int $id, array $payload): array
    {
        $body     = $this->productBody($payload);
        $existing = $this->getProduct($id);

        if ($existing === null) {
            throw new RuntimeException("3PL product #{$id} was not found.");
        }

        // The 3PL needs the variant id to update an existing variant.
        $idsBySku = array_column($existing['variants'], 'id', 'sku');
        foreach ($body['variants'] as &$variant) {
            if (isset($idsBySku[$variant['sku']])) {
                $variant['id'] = (int) $idsBySku[$variant['sku']];
            }
        }
        unset($variant);

        return $this->client()->patch('/product/' . rawurlencode((string) $id), $body);
    }

    public function deleteProduct(string|int $id): void
    {
        throw new RuntimeException('Deleting products in the 3PL is not supported. Deactivate it in the 3PL dashboard.');
    }

    public function deleteCustomer(string|int $id): void
    {
        throw new RuntimeException('The 3PL has no customer records.');
    }

    public function deleteOrder(string|int $id): void
    {
        $this->cancelOrder($id, 'Deleted from sync connector');
    }

    public function getVariants(array $productIds): array
    {
        $variants = [];
        foreach ($productIds as $productId) {
            $variants = array_merge($variants, $this->getProduct($productId)['variants'] ?? []);
        }

        return $variants;
    }

    public function syncProduct(array $erpTemplate, array $variants, array $attributeValues, array $related = []): string
    {
        $erpId    = (string) ($erpTemplate['id'] ?? '');
        $settings = app(SettingsService::class);

        $payload = app(FieldMappingService::class)->buildErpToEcomProductPayload(
            $erpTemplate,
            $variants,
            $attributeValues,
            related: $related
        );

        if ($payload === []) {
            throw new RuntimeException("No product field mappings for the 3PL (ERP product #{$erpId}).");
        }

        $body    = $this->productBody($payload);
        $keys    = ['erp_id' => $erpId, 'erp_driver' => $settings->erpDriver()];
        $mapping = SyncMapping::findForAccountStrict('product', $keys)
            ?? SyncMapping::findForErpFetch('product', $keys);

        $productId = $mapping?->ecom_driver === $this->driverName() ? (string) ($mapping->ecom_id ?? '') : '';

        // Avoid a duplicate when the SKU already exists in the 3PL.
        if ($productId === '') {
            $productId = $this->findProductIdBySkus(array_column($body['variants'], 'sku'));
        }

        $result = $productId !== ''
            ? $this->updateProduct($productId, $payload)
            : $this->createProduct($payload);

        $productId = (string) ($result['id'] ?? $productId);

        if ($productId === '') {
            throw new RuntimeException('3PL did not return a product id.');
        }

        return $productId;
    }

    // ── Orders ────────────────────────────────────────────────────────────

    public function getOrders(array $filters = []): array
    {
        return $this->client()->get('/order', array_filter([
            'Page'  => $filters['page'] ?? 1,
            'Limit' => $filters['limit'] ?? 50,
        ]));
    }

    public function getOrder(string|int $id): array
    {
        return $this->client()->get('/order/' . rawurlencode((string) $id));
    }

    public function createOrder(array $orderData): array
    {
        $body = $this->orderBody($orderData);

        // reference_id is unique in the 3PL: return the order if it is already there.
        foreach ($this->client()->get('/order', ['ReferenceIds' => $body['reference_id']]) as $existing) {
            if (($existing['reference_id'] ?? null) === $body['reference_id']) {
                return array_merge($existing, ['id' => (string) $existing['id']]);
            }
        }

        $result = $this->client()->post('/order', $body, $this->channelHeader());

        if (empty($result['id'])) {
            throw new RuntimeException('3PL did not return an order id.');
        }

        return array_merge($result, ['id' => (string) $result['id']]);
    }

    public function updateOrder(string|int $id, array $updates): array
    {
        throw new RuntimeException(
            "Order was already sent to the 3PL (#{$id}) and cannot be edited from here. "
            . 'Cancel or change it in the 3PL dashboard.'
        );
    }

    public function cancelOrder(string|int $id, ?string $reason = null): void
    {
        $result = $this->client()->post(
            '/order/' . rawurlencode((string) $id) . ':cancel',
            null,
            $this->channelHeader()
        );

        if (($result['status'] ?? '') !== 'Success') {
            throw new RuntimeException("3PL could not fully cancel order #{$id}. Check it in the 3PL dashboard.");
        }
    }

    // ── Inventory ─────────────────────────────────────────────────────────

    public function updateInventory(string|int $variantId, int $quantity, ?string $locationId = null, ?array $mappedPayload = null): void
    {
        throw new RuntimeException('Stock is owned by the 3PL. Set inventory sync direction to 3PL → ERP.');
    }

    public function getInventoryLevels(array $inventoryItemIds, string $locationId): array
    {
        if ($inventoryItemIds === []) {
            return [];
        }

        $levels = $this->client()->items('/inventory-level', [
            'InventoryIds' => implode(',', $inventoryItemIds),
            'PageSize'     => 250,
        ]);

        return array_map(fn (array $level) => $level + [
            '_sync_entity_id' => (string) ($level['inventory_id'] ?? ''),
            'location_id'     => $locationId,
        ], $levels);
    }

    // ── Customers (a 3PL has none; recipients travel on the order) ────────

    public function getCustomers(array $filters = []): array
    {
        return [];
    }

    public function createCustomer(array $customerData): array
    {
        throw new RuntimeException('The 3PL has no customer records. Turn customer sync off.');
    }

    public function updateCustomer(string|int $id, array $customerData): array
    {
        throw new RuntimeException('The 3PL has no customer records. Turn customer sync off.');
    }

    // ── Webhooks (not used yet: the scheduled sync polls the 3PL) ─────────

    public function registerWebhooks(array $topics): array
    {
        throw new RuntimeException('3PL webhooks are not set up yet. The scheduled sync fetches updates.');
    }

    public function unregisterAllWebhooks(): void
    {
    }

    public function listWebhooks(): array
    {
        return [];
    }

    // No incoming webhooks yet, so every one is rejected.
    public function verifyWebhook(string $payload, string $signature): bool
    {
        return false;
    }

    // ── Fulfillment ───────────────────────────────────────────────────────

    public function createFulfillment(string|int $orderId, array $fulfillmentData): array
    {
        throw new RuntimeException('The 3PL creates shipments. Dispatch syncs 3PL → ERP only.');
    }

    public function updateFulfillment(string|int $fulfillmentId, array $updates): void
    {
        throw new RuntimeException('The 3PL creates shipments. Dispatch syncs 3PL → ERP only.');
    }

    /**
     * One combined fulfillment, reported only when the whole order has shipped,
     * so the ERP delivery is never closed for a partly shipped order.
     */
    public function getFulfillmentsForOrder(string|int $orderId): array
    {
        $order = $this->getOrder($orderId);

        if (($order['status'] ?? '') !== 'Fulfilled') {
            return [];
        }

        $shipments = $this->client()->get('/order/' . rawurlencode((string) $orderId) . '/shipment');
        $shipments = array_values(array_filter(
            $shipments,
            fn (array $s) => !in_array($s['status'] ?? '', self::DEAD_SHIPMENTS, true)
        ));

        if ($shipments === [] || array_filter($shipments, fn (array $s) => ($s['status'] ?? '') !== 'Completed')) {
            return [];
        }

        $lines = [];
        $dates = [];
        $tracking = ['number' => [], 'company' => [], 'url' => []];

        foreach ($shipments as $shipment) {
            $dates[] = $shipment['actual_fulfillment_date'] ?? $shipment['created_date'] ?? null;

            $tracking['number'][]  = $shipment['tracking']['tracking_number'] ?? null;
            $tracking['company'][] = $shipment['tracking']['carrier'] ?? null;
            $tracking['url'][]     = $shipment['tracking']['tracking_url'] ?? null;

            foreach ($shipment['products'] ?? [] as $product) {
                $sku = (string) ($product['sku'] ?? $product['reference_id'] ?? '');
                $qty = array_sum(array_column($product['inventory_items'] ?? [], 'quantity'));

                $lines[$sku] ??= ['sku' => $sku, 'quantity' => 0];
                $lines[$sku]['quantity'] += $qty;
            }
        }

        $join   = fn (array $values) => implode(', ', array_unique(array_filter($values)));
        $number = $join($tracking['number']);
        $dates  = array_filter($dates);

        return [[
            'id'              => (string) min(array_column($shipments, 'id')),
            'status'          => 'success',
            'createdAt'       => $dates !== [] ? max($dates) : null,
            'tracking_number' => $number,
            'carrier'         => $join($tracking['company']),
            'tracking_url'    => $join($tracking['url']),
            'trackingInfo'    => ['number' => $number, 'company' => $join($tracking['company'])],
            'line_items'      => array_values($lines),
            'location_id'     => self::LOCATION_ID,
        ]];
    }

    // ── Field discovery (powers the field-config / mapping menus) ─────────

    public function getAvailableFields(string $entityType): array
    {
        $fields = [
            'product' => [
                'template' => ['name'],
                'variant'  => ['sku', 'name', 'barcode', 'gtin', 'upc', 'weight',
                    'dimension.length', 'dimension.width', 'dimension.height'],
            ],
            'sales_order' => [
                'header' => ['reference_id', 'order_number', 'purchase_date', 'shipping_method', 'type',
                    'gift_message', 'recipient.name', 'recipient.email', 'recipient.phone_number',
                    'recipient.address.address1', 'recipient.address.address2',
                    'recipient.address.company_name', 'recipient.address.city',
                    'recipient.address.state', 'recipient.address.zip_code',
                    'recipient.address.country', 'line_items'],
                'line'   => ['line_items.reference_id', 'line_items.quantity', 'line_items.name',
                    'line_items.sku', 'line_items.unit_price'],
            ],
            'inventory' => [
                'default' => ['sku', 'name', 'inventory_id', 'location_id', 'total_on_hand_quantity',
                    'total_fulfillable_quantity', 'total_committed_quantity', 'total_sellable_quantity'],
            ],
            'dispatch' => [
                'header' => ['tracking_number', 'carrier', 'tracking_url', 'createdAt', 'line_items'],
                'line'   => ['line_items.sku', 'line_items.quantity'],
            ],
        ];

        $list = [];
        foreach ($fields[$entityType] ?? [] as $scope => $keys) {
            foreach ($keys as $key) {
                $list[] = ['key' => $key, 'label' => $key, 'scope' => $scope];
            }
        }

        return $list;
    }

    public function getMappingOptions(string $type, ?string $search = null): array
    {
        return $type === 'warehouse'
            ? [['id' => self::LOCATION_ID, 'label' => '3PL warehouse (all locations)']]
            : [];
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function account(): EcomAccount
    {
        $account = app(ConnectorAccountContext::class)->ecomAccount();

        if ($account === null || $account->driver !== $this->driverName()) {
            $account = EcomAccount::active()
                ->forDriver($this->driverName())
                ->orderByDesc('is_default')
                ->first();
        }

        if ($account === null || !$account->decryptedAccessToken()) {
            throw new RuntimeException('No active 3PL account with an API token. Add one in 3PL Accounts.');
        }

        return $account;
    }

    private function client(): ShipBobClient
    {
        $account = $this->account();
        $key     = $account->id . '|' . $account->shop . '|' . md5((string) $account->decryptedAccessToken());

        if ($this->client === null || $this->clientKey !== $key) {
            $this->client    = new ShipBobClient((string) $account->shop, (string) $account->decryptedAccessToken());
            $this->clientKey = $key;
        }

        return $this->client;
    }

    /** Orders must be sent with the id of a channel the token may write to. */
    private function channelHeader(): array
    {
        $this->client();

        $channelId = Cache::remember('threepl_channel_' . md5((string) $this->clientKey), 3600, function () {
            foreach ($this->client()->get('/channel')['items'] ?? [] as $channel) {
                if (in_array('orders_write', $channel['scopes'] ?? [], true)) {
                    return (int) $channel['id'];
                }
            }

            throw new RuntimeException('The 3PL token has no channel with permission to create orders.');
        });

        return ['shipbob_channel_id' => (string) $channelId];
    }

    private function normalizeProduct(array $product): array
    {
        $product['title']    = $product['name'] ?? '';
        $product['variants'] = array_map(fn (array $v) => $v + [
            'inventory_item_id' => $v['inventory']['inventory_id'] ?? null,
        ], $product['variants'] ?? []);

        return $product;
    }

    private function findProductIdBySkus(array $skus): string
    {
        foreach ($skus as $sku) {
            foreach ($this->client()->get('/product', ['SKU' => $sku])['items'] ?? [] as $product) {
                if (in_array($sku, array_column($product['variants'] ?? [], 'sku'), true)) {
                    return (string) $product['id'];
                }
            }
        }

        return '';
    }

    /** Turn the field-config output into the 3PL product format. */
    private function productBody(array $payload): array
    {
        // The mapping engine nests template-level fields under "product".
        $template = (array) ($payload['product'] ?? []) + $payload;
        $name     = trim((string) ($template['name'] ?? $template['title'] ?? ''));
        $variants = [];

        foreach ($payload['variants'] ?? [$payload] as $row) {
            $sku = trim((string) ($row['sku'] ?? ''));
            if ($sku === '') {
                throw new RuntimeException(
                    'Product "' . $name . '" has a variant without SKU. Set an Internal Reference in the ERP.'
                );
            }

            $variant = ['sku' => $sku, 'name' => trim((string) ($row['name'] ?? '')) ?: $name];

            foreach (['barcode', 'gtin', 'upc'] as $field) {
                if (!empty($row[$field])) {
                    $variant[$field] = (string) $row[$field];
                }
            }
            if (!empty($row['weight'])) {
                $variant['weight'] = (float) $row['weight'];
            }
            if (!empty($row['dimension']) && is_array($row['dimension'])) {
                $variant['dimension'] = array_map('floatval', $row['dimension']);
            }
            if (!empty($row['barcode'])) {
                $variant['barcodes'] = [['value' => (string) $row['barcode']]];
                unset($variant['barcode']);
            }

            $variants[] = $variant;
        }

        if ($name === '') {
            throw new RuntimeException('Product name is missing. Map the ERP product name to "name".');
        }

        return ['name' => $name, 'variants' => $variants];
    }

    /** Turn the field-config output into the 3PL order format. */
    private function orderBody(array $data): array
    {
        $referenceId = trim((string) ($data['reference_id'] ?? ''));
        if ($referenceId === '') {
            throw new RuntimeException('Order reference_id is missing. Map the ERP order number to "reference_id".');
        }

        $purchased = $this->assertOrderIsRecentEnough($data['purchase_date'] ?? null, $referenceId);

        $recipient = (array) ($data['recipient'] ?? []);
        $address   = array_filter((array) ($recipient['address'] ?? []));
        $email     = $recipient['email'] ?? $data['email'] ?? null;
        $phone     = $recipient['phone_number'] ?? $data['phone'] ?? null;

        $missing = [];
        if (empty($recipient['name'])) {
            $missing[] = 'recipient name';
        }
        foreach (['address1' => 'street', 'city' => 'city', 'country' => 'country'] as $field => $label) {
            if (empty($address[$field])) {
                $missing[] = $label;
            }
        }
        if ($missing !== []) {
            throw new RuntimeException(
                "Order {$referenceId}: delivery " . implode(', ', $missing) . ' missing. Check the delivery address in the ERP.'
            );
        }

        $address = array_map(fn ($v) => (string) $v, $address);
        $address['country'] = strtoupper($address['country']);

        $products = [];
        foreach ($data['line_items'] ?? [] as $line) {
            $sku      = trim((string) ($line['reference_id'] ?? $line['sku'] ?? ''));
            $raw      = (float) ($line['quantity'] ?? 0);
            $quantity = (int) $raw;

            if ($raw <= 0) {
                continue;
            }
            if (abs($raw - $quantity) > 0.00001) {
                throw new RuntimeException("Order {$referenceId}: quantity {$raw} of {$sku} is not a whole number.");
            }
            if ($sku === '') {
                throw new RuntimeException("Order {$referenceId}: a line has no SKU. Set an Internal Reference on the product.");
            }

            $products[] = array_filter([
                'reference_id' => $sku,
                'sku'          => $sku,
                'quantity'     => $quantity,
                'name'         => $line['name'] ?? null,
                'unit_price'   => isset($line['unit_price']) ? (float) $line['unit_price'] : null,
            ], fn ($v) => $v !== null && $v !== '');
        }

        if ($products === []) {
            throw new RuntimeException("Order {$referenceId} has no shippable lines.");
        }

        return array_filter([
            'reference_id'    => $referenceId,
            'order_number'    => (string) ($data['order_number'] ?? $referenceId),
            'type'            => (string) ($data['type'] ?? 'DTC'),
            'shipping_method' => (string) ($data['shipping_method'] ?? 'Standard'),
            'purchase_date'   => $purchased,
            'gift_message'    => $data['gift_message'] ?? null,
            'recipient'       => array_filter([
                'name'         => (string) $recipient['name'],
                'email'        => $email,
                'phone_number' => $phone,
                'address'      => $address,
            ]),
            'products'        => $products,
        ]);
    }

    /** Guard against shipping old ERP orders again when a 3PL is first connected. */
    private function assertOrderIsRecentEnough(mixed $purchaseDate, string $referenceId): string
    {
        $account = $this->account();

        if (empty($account->sync_from)) {
            throw new RuntimeException('Set "Send orders from" on the 3PL account before sending orders.');
        }

        if (empty($purchaseDate)) {
            throw new RuntimeException(
                "Order {$referenceId}: order date is missing. Map the ERP order date to \"purchase_date\"."
            );
        }

        $date  = Carbon::parse((string) $purchaseDate, 'UTC');
        $start = Carbon::parse($account->sync_from, 'UTC')->startOfDay();

        if ($date->lt($start)) {
            throw new RuntimeException(
                "Order {$referenceId} is dated {$date->toDateString()}, before the 3PL start date "
                . "{$start->toDateString()}. It was not sent."
            );
        }

        return $date->format('Y-m-d\TH:i:s\Z');
    }
}
