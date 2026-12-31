<?php

namespace App\Services\Ecom\ThreePl;

use App\Models\EcomAccount;
use App\Models\SyncMapping;
use App\Services\ConnectorAccountContext;
use App\Services\Ecom\EcomInterface;
use App\Services\Erp\ErpInterface;
use App\Services\FieldMappingService;
use App\Services\ProductImageStore;
use App\Services\SettingsService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use App\Services\Sync\SyncPayloadStore;
use RuntimeException;

/**
 * 3PL warehouse in the e-commerce slot. The API calls go to the provider of
 * the 3PL account (ShipBob, ...), see ThreePlProvider; checks shared by all
 * providers stay here.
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

    private ?ThreePlProvider $provider = null;
    private ?string $providerKey = null;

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
        return $this->provider?->takeWireLog() ?? [];
    }

    // ── Products ──────────────────────────────────────────────────────────

    public function getProducts(array $filters = []): array
    {
        $limit = (int) ($filters['limit'] ?? 0);

        return $this->provider()->listProducts($limit > 0 ? $limit : null);
    }

    public function getProduct(string|int $id): ?array
    {
        return $this->provider()->getProduct((string) $id);
    }

    public function createProduct(array $payload): array
    {
        $product = $this->productBody($payload);

        if ($this->provider()->acceptsProductImages()) {
            $product['variants'] = $this->withImages($product['variants']);
        }

        return $this->provider()->createProduct($product);
    }

    /**
     * Each variant with the public address of its ERP image. A missing image never
     * stops the product from being created.
     *
     * @param  list<array<string, mixed>>  $variants
     * @return list<array<string, mixed>>
     */
    private function withImages(array $variants): array
    {
        if (!config('connectors.ecom.3pl.product_images') || !self::isPublicAddress(url('/'))) {
            return $variants;
        }

        $erp = app(ErpInterface::class);

        if (!method_exists($erp, 'getProductImageBySku')) {
            return $variants;
        }

        foreach ($variants as &$variant) {
            try {
                $address = app(ProductImageStore::class)->publish($erp->getProductImageBySku($variant['sku']));

                if ($address !== null) {
                    $variant['image_url'] = $address;
                }
            } catch (\Throwable $e) {
                Log::warning("3PL product {$variant['sku']}: image not sent: " . $e->getMessage());
            }
        }

        return $variants;
    }

    /** An https address that systems on the internet can reach. */
    public static function isPublicAddress(string $url): bool
    {
        return str_starts_with($url, 'https://') && !preg_match('#^https://(localhost|127\.|\[::1\])#', $url);
    }

    public function updateProduct(string|int $id, array $payload): array
    {
        return $this->provider()->updateProduct((string) $id, $this->productBody($payload));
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

        // Avoid a duplicate when the SKU already exists in the 3PL. A 3PL that cannot
        // change products goes through createProduct(), which adds only the missing SKUs.
        if ($productId === '' && $this->provider()->canUpdateProducts()) {
            $productId = $this->provider()->findProductIdBySkus(array_column($body['variants'], 'sku'));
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
        return $this->provider()->listOrders((int) ($filters['page'] ?? 1), (int) ($filters['limit'] ?? 50));
    }

    public function getOrder(string|int $id): array
    {
        return $this->provider()->getOrder((string) $id);
    }

    public function createOrder(array $orderData): array
    {
        $body = $this->orderBody($orderData);

        // Never send an order twice: return it if the 3PL already has it.
        $existing = $this->provider()->findOrderByReference($body['reference_id']);

        if ($existing !== null) {
            return $existing;
        }

        $result = $this->provider()->createOrder($body);

        if (empty($result['id'])) {
            throw new RuntimeException('3PL did not return an order id.');
        }

        $this->rememberSent((string) $result['id'], $body);

        return $result;
    }

    /**
     * Pass on changed items or a changed address. The ERP also writes to an order
     * for other reasons (invoice, tracking), so only a real difference is sent.
     */
    public function updateOrder(string|int $id, array $updates): array
    {
        $id = (string) $id;

        if (!$this->provider()->canUpdateOrders()) {
            throw new \App\Services\Ecom\OrderChangeNotSentException(
                "Changed in the ERP after it was sent to the 3PL (#{$id}). The 3PL order was not changed; "
                . 'change it in the 3PL dashboard if the change matters.'
            );
        }

        $body = $this->orderBody($updates);
        // Compare with what was last sent; a 3PL rewrites addresses its own way.
        $sent = SyncPayloadStore::get('sales_order', 'threepl', $this->sentKey($id));
        $last = $sent ?? $this->provider()->orderContents($id);

        $want    = $this->comparable($body);
        $have    = $this->comparable($last);
        $changed = [];

        // A value the 3PL hides (no key in its reply) cannot be compared.
        if ($sent === null) {
            foreach (['name' => 'name', 'email' => 'email', 'phone' => 'phone_number'] as $field => $key) {
                if (!array_key_exists($key, (array) ($last['recipient'] ?? []))) {
                    unset($want['address'][$field], $have['address'][$field]);
                }
            }
        }
        $steps   = [];

        if ($want['items'] !== $have['items']) {
            $steps['items'] = fn () => $this->provider()->updateOrderItems($id, array_map(
                fn ($sku, $quantity) => ['sku' => (string) $sku, 'quantity' => $quantity],
                array_keys($want['items']),
                $want['items']
            ));
        }
        if ($want['address'] !== $have['address']) {
            $steps['address'] = fn () => $this->provider()->updateOrderAddress($id, $body['recipient']);
        }

        // One being refused does not stop the other.
        $refused = [];
        foreach ($steps as $part => $send) {
            try {
                $send();
                $changed[] = $part;
            } catch (\App\Services\Ecom\OrderChangeNotSentException $e) {
                $refused[$e->getMessage()] = $e->getMessage();
            }
        }

        // A refusal is remembered too: reported once, not on every later ERP write.
        $this->rememberSent($id, $body);

        if ($refused !== []) {
            throw new \App\Services\Ecom\OrderChangeNotSentException(implode(' ', $refused));
        }

        return ['id' => $id, 'changed' => $changed];
    }

    /** @return array{items: array<string, int>, address: array<string, string>} */
    private function comparable(array $order): array
    {
        $items = [];
        foreach ($order['products'] ?? [] as $product) {
            $sku = (string) ($product['sku'] ?? $product['reference_id'] ?? '');
            $items[$sku] = ($items[$sku] ?? 0) + (int) ($product['quantity'] ?? 0);
        }
        ksort($items);

        $recipient = (array) ($order['recipient'] ?? []);
        $address   = (array) ($recipient['address'] ?? []);
        $fields    = ['name' => $recipient['name'] ?? '', 'email' => $recipient['email'] ?? '', 'phone' => $recipient['phone_number'] ?? ''];
        foreach (['company_name', 'address1', 'address2', 'city', 'state', 'zip_code', 'country'] as $field) {
            $fields[$field] = $address[$field] ?? '';
        }

        $fields = array_map(fn ($v) => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $v)), $fields);

        if ($fields['country'] === 'us') {
            $fields['zip_code'] = substr($fields['zip_code'], 0, 5);
        }

        return ['items' => $items, 'address' => $fields];
    }

    private function sentKey(string $orderId): string
    {
        return 'e' . $this->account()->id . '-' . $orderId;
    }

    private function rememberSent(string $orderId, array $body): void
    {
        SyncPayloadStore::put('sales_order', 'threepl', $this->sentKey($orderId), [
            'recipient' => $body['recipient'] ?? [],
            'products'  => $body['products'] ?? [],
        ]);
    }

    public function cancelOrder(string|int $id, ?string $reason = null): void
    {
        $this->provider()->cancelOrder((string) $id);
    }

    /** 'delivered', 'returned', 'cancelled' once the 3PL order is final, else null. */
    public function orderOutcome(string|int $id): ?string
    {
        return $this->provider()->orderOutcome((string) $id);
    }

    public function orderProblem(string|int $id): ?string
    {
        return $this->provider()->orderProblem((string) $id);
    }

    /** @return list<array<string, mixed>> see ThreePlProvider::returns() */
    public function returns(): array
    {
        return $this->provider()->returns();
    }

    public function shipmentOrderId(string $shipmentId): ?string
    {
        return $this->provider()->shipmentOrderId($shipmentId);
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

        $levels = $this->provider()->inventoryLevels(array_map('strval', $inventoryItemIds));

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

    // ── Webhooks ──────────────────────────────────────────────────────────
    // A 3PL calls one URL per account (routes/api.php, ThreePlWebhookController).
    // Where the 3PL has an API for subscriptions (ShipBob) it is registered here
    // (php artisan threepl:webhooks); otherwise the address is entered in the 3PL's
    // own dashboard. The scheduled sync keeps polling, so a missed call only delays an update.

    /** The address a 3PL account's webhooks go to. */
    public static function webhookUrl(int $accountId): string
    {
        return url('/api/webhooks/3pl/' . $accountId);
    }

    /**
     * Subscribe the account's 3PL to its webhook address and save the signing secret
     * on the account. The topics of the Shopify-style interface are not used: each 3PL
     * chooses its own events. The old subscription is removed after the new one exists.
     */
    public function registerWebhooks(array $topics): array
    {
        $provider = $this->provider();

        if (!$provider->canRegisterWebhooks()) {
            throw new RuntimeException(
                'This 3PL has no API for webhooks. Enter the webhook address in its dashboard (shown on the 3PL account screen).'
            );
        }

        $account = $this->account();
        $url     = self::webhookUrl($account->id);

        // 3PLs only call https addresses that are reachable from the internet.
        if (!self::isPublicAddress($url)) {
            throw new RuntimeException("The 3PL can only call a public https address, not {$url}. Set APP_URL to the live address.");
        }

        $old = array_filter($provider->webhookSubscriptions(), fn (array $w) => $w['url'] === $url);

        $created = $provider->registerWebhook($url);
        $account->update(['webhook_secret' => $created['secret']]);

        foreach ($old as $subscription) {
            $provider->removeWebhook($subscription['id']);
        }

        return array_map(fn (string $topic) => ['topic' => $topic, 'id' => $created['id']], $created['topics']);
    }

    /** Remove this account's subscriptions (those that point at its webhook address). */
    public function unregisterAllWebhooks(): void
    {
        $provider = $this->provider();

        if (!$provider->canRegisterWebhooks()) {
            return;
        }

        $url = self::webhookUrl($this->account()->id);

        foreach ($provider->webhookSubscriptions() as $subscription) {
            if ($subscription['url'] === $url) {
                $provider->removeWebhook($subscription['id']);
            }
        }
    }

    /** @return list<array{id: string, topic: string, address: string}> every subscription of the 3PL account, with its events */
    public function listWebhooks(): array
    {
        $provider = $this->provider();

        if (!$provider->canRegisterWebhooks()) {
            return [];
        }

        return array_map(fn (array $w) => [
            'id'      => $w['id'],
            'topic'   => implode(', ', $w['topics']),
            'address' => $w['url'],
        ], $provider->webhookSubscriptions());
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
     * One fulfillment per parcel that has left the warehouse, so a partly
     * shipped order is posted to the ERP as it ships (the ERP keeps the rest as
     * a backorder). With connectors.ecom.3pl.partial_shipments off, one combined
     * fulfillment is reported, and only once the whole order has shipped.
     *
     * Every fulfillment carries order_complete: true when nothing is left to ship.
     */
    public function getFulfillmentsForOrder(string|int $orderId): array
    {
        $result    = $this->provider()->shipments((string) $orderId);
        $shipments = $result['shipments'];

        if ($shipments === []) {
            return [];
        }

        if (!self::partialShipmentsOn()) {
            return $result['complete'] ? [$this->fulfillmentOf($shipments, true)] : [];
        }

        return array_map(fn (array $shipment) => $this->fulfillmentOf([$shipment], $result['complete']), $shipments);
    }

    /** Whether parcels of a partly shipped order are posted one by one. */
    public static function partialShipmentsOn(): bool
    {
        return (bool) config('connectors.ecom.3pl.partial_shipments', true);
    }

    /**
     * One ERP fulfillment from one or more parcels (quantities per SKU added up).
     *
     * @param  list<array<string, mixed>>  $shipments
     * @return array<string, mixed>
     */
    private function fulfillmentOf(array $shipments, bool $orderComplete): array
    {
        $lines = [];
        $dates = [];
        $tracking = ['number' => [], 'company' => [], 'url' => []];

        foreach ($shipments as $shipment) {
            $dates[] = $shipment['shipped_at'] ?? null;

            $tracking['number'][]  = $shipment['tracking_number'] ?? null;
            $tracking['company'][] = $shipment['carrier'] ?? null;
            $tracking['url'][]     = $shipment['tracking_url'] ?? null;

            foreach ($shipment['lines'] ?? [] as $line) {
                $sku = (string) ($line['sku'] ?? '');

                $lines[$sku] ??= ['sku' => $sku, 'quantity' => 0];
                $lines[$sku]['quantity'] += (int) ($line['quantity'] ?? 0);
            }
        }

        $join   = fn (array $values) => implode(', ', array_unique(array_filter($values)));
        $number = $join($tracking['number']);
        $dates  = array_filter($dates);

        return [
            'id'              => (string) min(array_column($shipments, 'id')),
            'status'          => 'success',
            'createdAt'       => $dates !== [] ? max($dates) : null,
            'tracking_number' => $number,
            'carrier'         => $join($tracking['company']),
            'tracking_url'    => $join($tracking['url']),
            'trackingInfo'    => ['number' => $number, 'company' => $join($tracking['company'])],
            'line_items'      => array_values($lines),
            'location_id'     => self::LOCATION_ID,
            'order_complete'  => $orderComplete,
        ];
    }

    // ── Field discovery (powers the field-config / mapping menus) ─────────

    public function getAvailableFields(string $entityType): array
    {
        $fields = [
            'product' => [
                'template' => ['name'],
                'variant'  => ['sku', 'name', 'barcode', 'gtin', 'upc', 'weight', 'hsn', 'price', 'tax_rate',
                    'dimension.length', 'dimension.width', 'dimension.height'],
            ],
            'sales_order' => [
                'header' => ['reference_id', 'order_number', 'purchase_date', 'shipping_method', 'type',
                    'gift_message', 'payment_method', 'total', 'shipping_charges', 'recipient.name', 'recipient.email', 'recipient.phone_number',
                    'recipient.address.address1', 'recipient.address.address2',
                    'recipient.address.company_name', 'recipient.address.city',
                    'recipient.address.state', 'recipient.address.zip_code',
                    'recipient.address.country', 'line_items'],
                'line'   => ['line_items.reference_id', 'line_items.quantity', 'line_items.name',
                    'line_items.sku', 'line_items.unit_price', 'line_items.hsn', 'line_items.tax_rate', 'line_items.discount'],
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

    /** The API of the account's provider, rebuilt when the account changes. */
    private function provider(): ThreePlProvider
    {
        $account   = $this->account();
        $providers = app(ThreePlProviders::class);
        $key       = implode('|', [
            $account->id,
            $providers->keyFor($account),
            $account->shop,
            md5((string) $account->decryptedAccessToken()),
        ]);

        if ($this->provider === null || $this->providerKey !== $key) {
            $this->provider    = $providers->for($account);
            $this->providerKey = $key;
        }

        return $this->provider;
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
            // India: HSN code, selling price and sales tax rate (0.18 = 18%).
            if (!empty($row['hsn'])) {
                $variant['hsn'] = trim((string) $row['hsn']);
            }
            if (isset($row['price']) && is_numeric($row['price'])) {
                $variant['price'] = (float) $row['price'];
            }
            if (isset($row['tax_rate']) && is_numeric($row['tax_rate'])) {
                $variant['tax_rate'] = (float) $row['tax_rate'];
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

        // Sizes, colours and so on need names of their own: the warehouse picks by
        // name, and ShipBob refuses variants that share one.
        if (count($variants) > 1) {
            $counts = array_count_values(array_column($variants, 'name'));
            foreach ($variants as &$variant) {
                if ($variant['name'] === $name || $counts[$variant['name']] > 1) {
                    $variant['name'] .= " - {$variant['sku']}";
                }
            }
            unset($variant);
        }

        // Optional; a provider that has no category by name drops it.
        $category = trim((string) (is_scalar($template['category'] ?? null) ? $template['category'] : ''));

        return ['name' => $name, 'variants' => $variants] + ($category === '' ? [] : ['category' => $category]);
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
                'hsn'          => !empty($line['hsn']) ? trim((string) $line['hsn']) : null,
                'tax_rate'     => isset($line['tax_rate']) && is_numeric($line['tax_rate']) ? (float) $line['tax_rate'] : null,
                'discount'     => isset($line['discount']) && is_numeric($line['discount']) && (float) $line['discount'] > 0 ? round((float) $line['discount'], 2) : null,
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
            'payment_method'  => $this->paymentMethod($data['payment_method'] ?? null),
            'total'           => isset($data['total']) && is_numeric($data['total']) ? round((float) $data['total'], 2) : null,
            'shipping_charges' => isset($data['shipping_charges']) && is_numeric($data['shipping_charges']) && (float) $data['shipping_charges'] > 0
                ? round((float) $data['shipping_charges'], 2) : null,
            'recipient'       => array_filter([
                'name'         => (string) $recipient['name'],
                'email'        => $email,
                'phone_number' => $phone,
                'address'      => $address,
            ]),
            'products'        => $products,
        ]);
    }

    /**
     * 'cod' when the payment term names cash on delivery (words from
     * connectors.ecom.<driver>.cod_keywords), otherwise 'prepaid'.
     */
    private function paymentMethod(mixed $paymentTerm): string
    {
        $term     = mb_strtolower(trim((string) $paymentTerm));
        $keywords = (array) config("connectors.ecom.{$this->driverName()}.cod_keywords", []);

        foreach ($keywords as $keyword) {
            $keyword = mb_strtolower(trim((string) $keyword));
            if ($keyword !== '' && $term !== '' && preg_match('/(?<![[:alnum:]_])' . preg_quote($keyword, '/') . '(?![[:alnum:]_])/u', $term)) {
                return 'cod';
            }
        }

        return 'prepaid';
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
            throw new \App\Services\Ecom\OrderSkippedException(
                "Order {$referenceId} is dated {$date->toDateString()}, before the 3PL start date "
                . "{$start->toDateString()}. It was not sent."
            );
        }

        return $date->format('Y-m-d\TH:i:s\Z');
    }
}
