<?php

namespace App\Services\Erp\Zoho;

use App\Services\Erp\ErpInterface;
use App\Services\Erp\TakesProductVariants;
use App\Services\SettingsService;
use Carbon\Carbon;
use RuntimeException;

/**
 * Zoho Inventory as the ERP.
 *
 * Records are handed to the sync core in the same shape and field names the
 * core already works with (name, default_code, order_line, shipping_address,
 * ...), so field mappings and the 3PL flow need nothing Zoho-specific.
 *
 * Read: products, stock, sales orders (note, cancel check) and shipments back
 * from a 3PL. Written from a web shop: products, customers and sales orders.
 */
class ZohoErpAdapter implements ErpInterface, TakesProductVariants, \App\Services\Erp\CreatesProductCategories
{
    /** Stands for "the organization's only stock" when Zoho has no locations. */
    private const MAIN_STOCK = '1';

    /** Seconds a list read is reused within one adapter instance. */
    private const MEMO_SECONDS = 30;

    /** @var array<string, array{at: int, value: mixed}> */
    private array $memo = [];

    public function __construct(private readonly ZohoClient $zoho) {}

    // ── Products ─────────────────────────────────────────────────────────

    public function getProductsModifiedSince(string $writeDate): array
    {
        $changed = array_filter($this->templates(), fn (array $t) => (string) $t['write_date'] > $writeDate);
        usort($changed, fn (array $a, array $b) => strcmp((string) $a['write_date'], (string) $b['write_date']));

        return array_values($changed);
    }

    public function getAllActiveProducts(int $offset = 0, int $limit = 100): array
    {
        $active = array_values(array_filter($this->templates(), fn (array $t) => $t['active']));

        return array_slice($active, $offset, $limit);
    }

    public function getProductById(int|string $erpId): ?array
    {
        foreach ($this->templates() as $template) {
            if ((string) $template['id'] === (string) $erpId || $template['default_code'] === (string) $erpId) {
                return $template;
            }
        }

        return null;
    }

    public function getProductByIdFull(int|string $erpId): ?array
    {
        return $this->getProductById($erpId);
    }

    public function getVariantsForProducts(array $productIds): array
    {
        $wanted   = array_map('strval', $productIds);
        $variants = [];

        foreach ($this->items() as $item) {
            if (in_array($this->templateIdOf($item), $wanted, true)) {
                // Weight, tax and HSN are only in the full record.
                $variants[] = $this->variant($this->item((string) $item['item_id']));
            }
        }

        return $variants;
    }

    public function resolveTemplateIdForVariant(int|string $variantId): ?string
    {
        foreach ($this->items() as $item) {
            if ((string) $item['item_id'] === (string) $variantId) {
                return $this->templateIdOf($item);
            }
        }

        return null;
    }

    public function getAttributeValues(array $valueIds): array
    {
        return [];
    }

    public function getCategory(int $categoryId): ?array
    {
        return null;
    }

    /** Base64 picture of the item with this SKU, for 3PLs that take pictures. */
    public function getProductImageBySku(string $sku): ?string
    {
        $item = $this->itemBySku($sku);

        if ($item === null || (empty($item['image_document_id']) && empty($item['image_name']))) {
            return null;
        }

        $bytes = $this->zoho->download("items/{$item['item_id']}/image");

        return $bytes === null ? null : base64_encode($bytes);
    }

    public function createProduct(array $data): int
    {
        return (int) $this->upsertProduct($data);
    }

    /**
     * One Zoho item per variant, found again by SKU. A new product with several
     * variants becomes an item group.
     *
     * @return int|string the item group id, or the item id of a single item
     */
    public function upsertProduct(array $productData): int|string
    {
        $this->memo = [];

        $name     = trim((string) ($productData['name'] ?? ''));
        $variants = ($productData['_variants'] ?? []) ?: [$productData];
        $known    = (string) ($productData['id'] ?? '');

        if ($name === '') {
            throw new RuntimeException('Zoho needs a product name. Map the product title in Field Config.');
        }

        $old = [];
        $new = [];

        foreach ($variants as $variant) {
            $sku = trim((string) ($variant['default_code'] ?? ''));
            if ($sku === '') {
                throw new RuntimeException("\"{$name}\": every variant needs a SKU before it can go to Zoho.");
            }

            $item = $this->itemBySku($sku);
            if ($item === null) {
                $new[] = $variant;
                continue;
            }

            // A product not linked yet, whose SKU is one variant of a bigger one, is another product.
            if ($known === '' && $this->groupSize($item) > count($variants)) {
                throw new RuntimeException("SKU {$sku} of \"{$name}\" is already used by \"{$item['name']}\" in Zoho. Give this product its own SKU.");
            }

            $old[] = [$item, $variant];
        }

        $ids = [];

        foreach ($old as [$item, $variant]) {
            $body = $this->itemBody($variant, $productData);
            // One variant among several keeps the name its group gave it.
            if ($this->groupSize($item) === 1) {
                $body['name'] = $this->itemName($name, $variant, count($variants));
            }
            $this->zoho->put("items/{$item['item_id']}", $body);
            $ids[] = $this->templateIdOf($item);
        }

        if (count($new) > 1 && $old === []) {
            $ids[] = $this->createItemGroup($name, $new, $productData);
        } else {
            foreach ($new as $variant) {
                $body  = $this->itemBody($variant, $productData);
                $item  = $this->postUnique('items', $body + [
                    'name'      => $this->itemName($name, $variant, count($variants)),
                    'item_type' => 'inventory',
                ], 'name', $body['sku'])['item'];
                // Zoho puts a single item in a group of its own.
                $ids[] = $this->templateIdOf($item);
            }
        }

        $this->memo = [];
        $this->sendPicture($ids[0], (string) ($productData['image_url'] ?? ''), $old === []);

        return $known !== '' && in_array($known, $ids, true) ? $known : $ids[0];
    }

    /** Zoho wants names unique, a web shop does not: a taken name gets the SKU added. */
    private function postUnique(string $path, array $body, string $nameKey, string $sku): array
    {
        try {
            return $this->zoho->post($path, $body);
        } catch (RuntimeException $e) {
            if (!str_contains(strtolower($e->getMessage()), 'already exists')) {
                throw $e;
            }

            $body[$nameKey] .= " ({$sku})";

            return $this->zoho->post($path, $body);
        }
    }

    private function groupSize(array $item): int
    {
        $group = $this->templateIdOf($item);

        return count(array_filter($this->items(), fn (array $i) => $this->templateIdOf($i) === $group));
    }

    private function itemName(string $product, array $variant, int $count): string
    {
        $options = implode(' / ', array_filter(array_column($variant['_options'] ?? [], 'value')));

        return $count > 1 && $options !== '' ? "{$product} - {$options}" : $product;
    }

    /** @return array<string, mixed> the item fields a web shop owns */
    private function itemBody(array $variant, array $product): array
    {
        $weight = (float) ($variant['weight'] ?? 0) * match (strtoupper((string) ($variant['weight_unit'] ?? ''))) {
            'GRAMS'  => 0.001,
            'POUNDS' => 0.45359237,
            'OUNCES' => 0.028349523,
            default  => 1,
        };

        return array_filter([
            'sku'              => trim((string) ($variant['default_code'] ?? '')),
            'rate'             => (float) ($variant['list_price'] ?? 0),
            'description'      => mb_substr(trim(html_entity_decode(strip_tags((string) ($product['description_sale'] ?? '')))), 0, 2000),
            // Zoho takes a barcode only as a 12-digit UPC or a 13-digit EAN.
            'upc'              => preg_match('/^\d{12}$/', (string) ($variant['barcode'] ?? '')) ? (string) $variant['barcode'] : null,
            'ean'              => preg_match('/^\d{13}$/', (string) ($variant['barcode'] ?? '')) ? (string) $variant['barcode'] : null,
            'hsn_or_sac'       => (string) ($variant['l10n_in_hsn_code'] ?? ''),
            'category_id'      => (string) ($product['categ_id'] ?? ''),
            'product_type'     => 'goods',
            'unit'             => 'pcs',
            'package_details'  => $weight > 0 ? ['weight' => round($weight, 3), 'weight_unit' => 'kg'] : null,
        ], fn ($v) => $v !== '' && $v !== null);
    }

    private function createItemGroup(string $name, array $variants, array $product): string
    {
        $attributes = array_slice(array_values(array_filter(array_column($variants[0]['_options'] ?? [], 'name'))), 0, 3);
        $attributes = $attributes ?: ['Variant'];
        $group      = ['group_name' => $name, 'unit' => 'pcs', 'items' => []];

        foreach ($attributes as $i => $attribute) {
            $group['attribute_name' . ($i + 1)] = $attribute;
        }

        foreach ($variants as $variant) {
            $item = $this->itemBody($variant, $product) + [
                'name'      => $this->itemName($name, $variant, count($variants)),
                'item_type' => 'inventory',
            ];
            foreach ($attributes as $i => $attribute) {
                $item['attribute_option_name' . ($i + 1)] = (string) ($variant['_options'][$i]['value'] ?? $item['sku']);
            }
            $group['items'][] = $item;
        }

        $response = $this->postUnique('itemgroups', $group, 'group_name', $group['items'][0]['sku']);

        return (string) ($response['item_group']['group_id'] ?? $response['item_group']['item_group_id']);
    }

    /** The shop's main picture, for a new product. A picture that fails does not fail the product. */
    private function sendPicture(string $id, string $url, bool $isNew): void
    {
        if (!$isNew || !str_starts_with($url, 'https://')) {
            return;
        }

        try {
            $response = \Illuminate\Support\Facades\Http::timeout(30)->get($url);
            if (!$response->successful()) {
                return;
            }

            $item = collect($this->items())->first(fn (array $i) => (string) $i['item_id'] === $id || (string) ($i['group_id'] ?? '') === $id);
            if ($item !== null) {
                $file = basename((string) parse_url($url, PHP_URL_PATH)) ?: 'picture.jpg';
                $this->zoho->upload("items/{$item['item_id']}/image", 'image', $response->body(), $file);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Zoho picture not sent: ' . $e->getMessage());
        }
    }

    public function deleteProduct(int|string $productId): bool
    {
        return false;
    }

    public function prepareProductWriteValue(string $field, mixed $value): mixed
    {
        return $value;
    }

    // ── Inventory ────────────────────────────────────────────────────────

    public function getInventoryModifiedSince(string $writeDate, ?int $locationId = null): array
    {
        $quants = [];

        foreach ($this->items() as $item) {
            $written = $this->utc($item['last_modified_time'] ?? null);
            if ($written > $writeDate && array_key_exists('stock_on_hand', $item)) {
                $quants[] = $this->quant($item, $locationId);
            }
        }

        return $quants;
    }

    public function getInventoryForProducts(array $productIds): array
    {
        $wanted = array_map('strval', $productIds);

        return array_values(array_map(
            fn (array $item) => $this->quant($item, null),
            array_filter($this->items(), fn (array $item) => in_array((string) $item['item_id'], $wanted, true))
        ));
    }

    public function availableQty(array $quant): int
    {
        return max(0, (int) floor((float) ($quant['quantity'] ?? 0) - (float) ($quant['reserved_quantity'] ?? 0)));
    }

    /** Set an item's stock to a quantity, by the adjustment that gets it there. */
    public function updateInventoryLevel(array $payload): void
    {
        $itemId = (string) ($this->extractRelationId($payload['product_id'] ?? null) ?? '');
        if ($itemId === '' || !isset($payload['quantity'])) {
            throw new RuntimeException('Zoho stock update needs product_id and quantity.');
        }

        $item = $this->item($itemId);
        if (($item['item_type'] ?? 'inventory') !== 'inventory') {
            throw new RuntimeException("\"{$item['name']}\" does not track stock in Zoho. Enable inventory tracking on the item.");
        }

        $locationId = (string) ($payload['location_id'] ?? '');
        $locationId = $locationId === self::MAIN_STOCK ? '' : $locationId;
        $current    = (float) ($item['stock_on_hand'] ?? 0);

        if ($locationId !== '') {
            $rows = collect($item['locations'] ?? []);
            $row  = $rows->firstWhere('location_id', $locationId);

            if ($rows->isEmpty()) {
                $locationId = '';   // No stock per location: the item has one total.
            } else {
                $current = (float) ($row['location_stock_on_hand'] ?? 0);
            }
        }

        $change = (float) $payload['quantity'] - $current;
        if (abs($change) < 0.0001) {
            return;
        }

        $line = ['item_id' => $itemId, 'quantity_adjusted' => $change];
        if ($locationId !== '') {
            $line['location_id'] = $locationId;
        }

        $this->zoho->post('inventoryadjustments', [
            'date'            => now()->toDateString(),
            'reason'          => '3PL stock sync',
            'adjustment_type' => 'quantity',
            'line_items'      => [$line],
        ] + ($locationId !== '' ? ['location_id' => $locationId] : []));

        $this->memo = [];
    }

    public function normalizeInventoryQuant(array $quant): array
    {
        return $quant;
    }

    public function inventoryProductKeyFromQuant(array $quant): string
    {
        return (string) ($this->extractRelationId($quant['product_id'] ?? null) ?? '');
    }

    public function inventoryLocationKeyFromQuant(array $quant): string
    {
        return (string) ($this->extractRelationId($quant['location_id'] ?? null) ?? '');
    }

    public function inventorySyncErpIdFromQuant(array $quant): string
    {
        return $this->inventoryProductKeyFromQuant($quant);
    }

    public function defaultInventoryProductErpField(): string
    {
        return 'product_id';
    }

    public function defaultInventoryLocationErpField(): string
    {
        return 'location_id';
    }

    public function defaultInventoryFetchLocationId(): ?int
    {
        return null;
    }

    public function formatInventoryLocationForWrite(mixed $locationId): int|string
    {
        return is_numeric($locationId) ? (int) $locationId : (string) $locationId;
    }

    public function resolveProductIdByReference(string $reference): int|string|null
    {
        $item = $this->itemBySku($reference);

        return $item === null ? null : (int) $item['item_id'];
    }

    public function mainStockLocationId(): ?int
    {
        return (int) $this->warehouses()[0]['id'];
    }

    /** @return list<array{id: string, name: string, stock_location_id: ?int}> primary first */
    public function warehouses(): array
    {
        return $this->remember('warehouses', function () {
            try {
                $rows = $this->zoho->get('locations')['locations'] ?? [];
            } catch (\Throwable) {
                $rows = [];   // Locations are off (or not in the plan): one stock only.
            }

            $rows = array_values(array_filter($rows, fn ($row) => ($row['is_location_active'] ?? true) !== false));

            usort($rows, fn ($a, $b) => (int) !empty($b['is_primary_location']) <=> (int) !empty($a['is_primary_location']));

            $list = array_map(fn (array $row) => [
                'id'                => (string) $row['location_id'],
                'name'              => (string) ($row['location_name'] ?? $row['location_id']),
                'stock_location_id' => (int) $row['location_id'],
            ], $rows);

            return $list !== [] ? $list : [['id' => self::MAIN_STOCK, 'name' => 'Main stock', 'stock_location_id' => 1]];
        });
    }

    /** The location a sales order ships from. */
    public function orderWarehouseId(array $order): ?string
    {
        $id = $this->extractRelationId($order['warehouse_id'] ?? null);

        return $id ? (string) $id : null;
    }

    // ── Orders ───────────────────────────────────────────────────────────

    /** Confirmed (or later) and voided orders; drafts are not ready to ship. */
    public function getOrdersModifiedSince(string $writeDate, bool $onlyErpOrigin = false): array
    {
        $orders = [];

        foreach ($this->salesOrders() as $row) {
            $written = $this->utc($row['last_modified_time'] ?? null);
            if ($written <= $writeDate || $this->stateOf($row) === 'draft') {
                continue;
            }

            $order = $this->getOrder((string) $row['salesorder_id']);
            if ($order !== null) {
                $orders[] = $order;
            }
        }

        usort($orders, fn ($a, $b) => strcmp((string) $a['write_date'], (string) $b['write_date']));

        return $orders;
    }

    public function getOrder(int|string $orderId): ?array
    {
        try {
            $so = $this->salesOrder((string) $orderId);
        } catch (RuntimeException $e) {
            if ($e->getCode() === 404) {
                return null;
            }
            throw $e;
        }

        if ($so === null) {
            return null;
        }

        $customer = $this->contact((string) ($so['customer_id'] ?? ''));
        $person   = collect($customer['contact_persons'] ?? [])->firstWhere('is_primary_contact', true)
            ?? ($customer['contact_persons'][0] ?? []);
        $email    = trim((string) ($customer['email'] ?? '')) ?: ($person['email'] ?? null);

        $address = array_filter((array) ($so['shipping_address'] ?? []), fn ($v) => $v !== '' && $v !== null);
        if (empty($address['address'])) {
            $address = array_filter((array) ($customer['shipping_address'] ?? []), fn ($v) => $v !== '' && $v !== null);
        }

        $phone = ($address['phone'] ?? null) ?: ($customer['mobile'] ?? null) ?: ($customer['phone'] ?? null)
            ?: ($person['mobile'] ?? null) ?: ($person['phone'] ?? null);
        $country = $this->resolveCountryCode($address['country_code'] ?? ($address['country'] ?? null));

        $shipped = strtolower((string) ($so['shipped_status'] ?? ''));
        $status  = strtolower((string) ($so['status'] ?? ''));
        $total   = is_numeric($so['total'] ?? null) ? (float) $so['total'] : null;

        $location = (string) ($so['location_id'] ?? ($so['line_items'][0]['location_id'] ?? ($so['line_items'][0]['warehouse_id'] ?? '')));

        return [
            'id'                => (int) $so['salesorder_id'],
            'name'              => (string) $so['salesorder_number'],
            'state'             => $this->stateOf($so),
            'delivery_status'   => match (true) {
                in_array($shipped, ['shipped', 'fulfilled'], true) || $status === 'fulfilled' => 'full',
                $shipped === 'partially_shipped'                                             => 'partial',
                default                                                                      => 'pending',
            },
            'date_order'        => $this->utc($so['created_time'] ?? ($so['date'] ?? null)),
            'write_date'        => $this->utc($so['last_modified_time'] ?? null),
            'client_order_ref'  => (string) ($so['reference_number'] ?? ''),
            'partner_id'        => [(int) ($so['customer_id'] ?? 0), (string) ($so['customer_name'] ?? '')],
            'partner_name'      => (string) ($so['customer_name'] ?? ''),
            'partner_email'     => $email,
            'warehouse_id'      => $location !== '' ? [(int) $location, ''] : false,
            'amount_total'      => $total,
            'order_total'       => $total,
            'shipping_charges'  => (float) ($so['shipping_charge'] ?? 0),
            'payment_term_name' => (string) ($so['payment_terms_label'] ?? ''),
            'shipping_address'  => [
                'name'         => ($address['attention'] ?? null) ?: ($so['customer_name'] ?? null),
                'street'       => $address['address'] ?? null,
                'street2'      => $address['street2'] ?? null,
                'city'         => $address['city'] ?? null,
                'zip'          => $address['zip'] ?? null,
                'state_code'   => $this->stateCode($address['state_code'] ?? ($address['state'] ?? null), $country),
                'country_code' => $country,
                'phone'        => $phone,
                'email'        => $email,
            ],
            'order_line'        => $this->shippableLines($so),
            'picking_ids'       => [],
        ];
    }

    public function getOrderById(int|string $orderId): ?array
    {
        return $this->getOrder($orderId);
    }

    public function getOrderLines(array $lineIds): array
    {
        return [];
    }

    public function getLinesForOrder(int|string $orderId): array
    {
        $so = $this->salesOrder((string) $orderId);

        return $so === null ? [] : $this->shippableLines($so);
    }

    /**
     * @param  list<int|string>  $orderIds
     * @return list<string>
     */
    public function cancelledOrderIds(array $orderIds): array
    {
        $wanted = array_map('strval', $orderIds);

        return array_values(array_map(
            fn (array $row) => (string) $row['salesorder_id'],
            array_filter($this->salesOrders(), fn (array $row) => in_array((string) $row['salesorder_id'], $wanted, true)
                && $this->stateOf($row) === 'cancel')
        ));
    }

    /** Leaves a comment on the order that staff see in Zoho. */
    public function postOrderNote(int|string $orderId, string $text): void
    {
        $this->zoho->post("salesorders/{$orderId}/comments", ['description' => $text]);
    }

    /** A confirmed sales order; a shop order already in Zoho is not made twice. */
    public function createOrder(array $orderData, array $sourceOrder = []): int|string
    {
        $this->memo = [];

        $data       = \Illuminate\Support\Arr::undot($orderData);
        $customerId = $this->orderCustomer($data, $sourceOrder);
        $reference  = trim((string) ($data['client_order_ref'] ?? ''));

        if ($reference !== '') {
            $existing = collect($this->salesOrders())->first(fn (array $o) => (string) ($o['reference_number'] ?? '') === $reference
                && (string) ($o['customer_id'] ?? '') === $customerId
                && $this->stateOf($o) !== 'cancel');

            if ($existing !== null) {
                return (int) $existing['salesorder_id'];
            }
        }

        $taxes = $this->storeTaxes()->forOrder($sourceOrder);
        $lines = $this->orderLinesToWrite((array) ($data['order_line'] ?? []), $reference, $sourceOrder, $taxes['lines']);
        $date  = !empty($data['date_order']) ? Carbon::parse((string) $data['date_order']) : now();

        [$reply, $taxLeftOut] = $this->writeWithTax(fn (array $body) => $this->zoho->post('salesorders', $body), array_filter([
            'customer_id'      => $customerId,
            'reference_number' => $reference,
            'date'             => $date->toDateString(),
            'line_items'       => $lines,
            'shipping_charge'  => (float) ($data['shipping_charges'] ?? 0) ?: null,
            'is_inclusive_tax' => $taxes['inclusive'] ?: null,
            'shipping_charge_tax_id' => (float) ($data['shipping_charges'] ?? 0) > 0 ? $taxes['shipping'] : null,
        ]));

        $order = $reply['salesorder'];
        $id    = (string) $order['salesorder_id'];

        $this->setShippingAddress($id, (array) ($data['shipping_address'] ?? []));
        $this->confirmOrder($id);

        if (!empty($sourceOrder['cancelledAt'])) {
            $this->cancelOrder($id);
        }

        // Taxes and discounts Zoho was not given must not pass unnoticed.
        $shop = (float) ($data['order_total'] ?? 0);
        $zoho = (float) ($order['total'] ?? 0);
        $notes = [];
        if ($shop > 0 && abs($shop - $zoho) >= 0.01) {
            $missing = $taxes['missing'] === [] ? '' : ' No Zoho tax for ' . implode('; ', $taxes['missing']) . ': add it in Zoho or map it under Mappings.';
            $notes[] = "Check the total: the web shop order is {$shop}, this Zoho order is {$zoho}.{$missing}";
        }
        // Said even when the total matches (prices with tax included), as no tax is shown.
        if ($taxLeftOut) {
            $notes[] = 'Tax was not added: tax (GST) is switched off in Zoho. Switch it on in the Zoho tax settings.';
        }
        if ($notes !== []) {
            $this->postOrderNote($id, implode(' ', $notes));
        }

        $this->memo = [];

        return (int) $id;
    }

    /** A cancelled shop order is voided; otherwise the delivery address follows until it ships. */
    public function updateOrder(int|string $orderId, array $orderData, array $sourceOrder = []): bool
    {
        $this->memo = [];
        $order      = $this->salesOrder((string) $orderId) ?? throw new RuntimeException("Zoho sales order {$orderId} not found.");

        if ($this->stateOf($order) === 'cancel') {
            return true;
        }

        if (!empty($sourceOrder['cancelledAt'])) {
            return $this->cancelOrder($orderId);
        }

        if (empty($order['packages'])) {
            $data = \Illuminate\Support\Arr::undot($orderData);
            $this->updateOrderLines($order, $data, $sourceOrder);
            $this->setShippingAddress((string) $orderId, (array) ($data['shipping_address'] ?? []));
            $this->memo = [];
        }

        return true;
    }

    private function orderCustomer(array $data, array $source): string
    {
        $value = $this->extractRelationId($data['partner_id'] ?? null);

        if (is_numeric($value)) {
            return (string) $value;
        }

        $address = (array) ($data['shipping_address'] ?? []);
        $email   = is_string($value) && str_contains($value, '@') ? $value : trim((string) ($address['email'] ?? ($source['email'] ?? '')));
        $found   = $email !== '' ? $this->findCustomerByEmail($email) : null;

        if ($found !== null) {
            return (string) $found['id'];
        }

        return (string) $this->createCustomer([
            'name'  => (string) ($address['name'] ?? '') ?: $email,
            'email' => $email,
        ] + $address);
    }

    public function productCategoryId(string $name): int|string
    {
        foreach ($this->categories() as $category) {
            if (mb_strtolower((string) $category['name']) === mb_strtolower($name)) {
                return (int) $category['category_id'];
            }
        }

        $created = $this->zoho->post('categories', ['name' => $name, 'parent_category_id' => -1]);
        unset($this->memo['categories']);

        return (int) ($created['category']['category_id']
            ?? throw new RuntimeException("Zoho did not return the new category \"{$name}\"."));
    }

    /** @return list<array<string, mixed>> Real categories only, without Zoho's ROOT. */
    private function categories(): array
    {
        return $this->memo['categories'] ??= array_values(array_filter(
            (array) ($this->zoho->get('categories')['categories'] ?? []),
            fn (array $c) => (string) $c['category_id'] !== '-1'
        ));
    }

    private function storeTaxes(): ZohoStoreTaxes
    {
        return new ZohoStoreTaxes($this->zoho, app(\App\Services\ChannelMappingService::class), app(\App\Services\SettingsService::class));
    }

    /** Lines added, removed or changed in the shop, while nothing is packed yet. */
    private function updateOrderLines(array $order, array $data, array $source): void
    {
        if (empty($data['order_line'])) {
            return;
        }

        $taxes = $this->storeTaxes()->forOrder($source);
        $lines = $this->orderLinesToWrite((array) $data['order_line'], (string) ($order['reference_number'] ?? ''), $source, $taxes['lines']);
        $key   = fn (array $l) => (string) ($l['item_id'] ?? '') ?: (string) ($l['name'] ?? '');
        $sign  = fn (array $rows) => collect($rows)
            ->map(fn (array $l) => $key($l) . ':' . (float) $l['quantity'] . ':' . round((float) ($l['rate'] ?? 0), 2) . ':' . ($l['tax_id'] ?? ''))
            ->sort()->values()->all();

        if ($sign($lines) === $sign($order['line_items'] ?? [])) {
            return;
        }

        // A line that stays keeps its id; one left out is removed by Zoho. The same item
        // can be on two lines, so each id is handed out once.
        $ids = [];
        foreach ($order['line_items'] ?? [] as $line) {
            $ids[$key($line)][] = $line['line_item_id'];
        }
        foreach ($lines as $i => $line) {
            if (!empty($ids[$key($line)])) {
                $lines[$i] = ['line_item_id' => array_shift($ids[$key($line)])] + $line;
            }
        }

        $this->writeWithTax(fn (array $body) => $this->zoho->put("salesorders/{$order['salesorder_id']}", $body), array_filter([
            'customer_id'      => (string) $order['customer_id'],
            'line_items'       => $lines,
            'is_inclusive_tax' => $taxes['inclusive'] ?: null,
        ]));
    }

    /**
     * A Zoho organization can hold tax rates while tax is switched off (India: GST),
     * and then refuses any order that carries one. The order must still arrive, so it
     * is written again without tax.
     *
     * @return array{0: array<string, mixed>, 1: bool} Zoho's reply and whether tax was left out
     */
    private function writeWithTax(\Closure $write, array $body): array
    {
        try {
            return [$write($body), false];
        } catch (RuntimeException $e) {
            if (!preg_match('/tax related operations|enable (GST|tax)/i', $e->getMessage())) {
                throw $e;
            }

            \Illuminate\Support\Facades\Log::warning('Zoho has tax switched off, order written without tax: ' . $e->getMessage());

            unset($body['is_inclusive_tax'], $body['shipping_charge_tax_id']);
            $body['line_items'] = array_map(fn (array $line) => array_diff_key($line, ['tax_id' => true]), $body['line_items']);

            return [$write($body), true];
        }
    }

    /** @return list<array<string, mixed>> */
    private function orderLinesToWrite(array $rows, string $reference, array $source = [], array $taxIds = []): array
    {
        $lines = [];

        // What is left of each line after items were removed in the shop. A cancelled
        // order has nothing left, but is still written in full before it is voided.
        $sourceLines = array_values((array) ($source['lineItems'] ?? $source['line_items'] ?? []));
        $current     = empty($source['cancelledAt']) && count($sourceLines) === count($rows)
            ? array_map(fn ($l) => $l['currentQuantity'] ?? $l['current_quantity'] ?? null, $sourceLines)
            : [];

        foreach (array_values($rows) as $i => $row) {
            // Plain rows, or the [0, 0, values] commands the sync core builds.
            $row      = is_array($row) && array_is_list($row) ? ($row[2] ?? []) : (array) $row;
            $itemId   = (string) ($this->extractRelationId($row['product_id'] ?? null) ?? '');
            $quantity = (float) ($row['product_uom_qty'] ?? 0);

            if ($quantity <= 0) {
                continue;
            }

            // A one-off line typed in the shop has no SKU and no product: it goes as a text line.
            $oneOff = $itemId === '' && isset($sourceLines[$i]) && count($sourceLines) === count($rows)
                && trim((string) ($sourceLines[$i]['sku'] ?? '')) === '' && empty($sourceLines[$i]['variant']) && empty($sourceLines[$i]['variant_id']);

            if ($itemId === '' && !$oneOff) {
                throw new RuntimeException("Order {$reference}: \"" . ($row['name'] ?? 'a line') . '" has no matching item in Zoho. Sync the product (same SKU) first.');
            }

            $discount = (float) ($row['discount_amount'] ?? 0);
            $rate     = round((float) ($row['price_unit'] ?? 0) - $discount / $quantity, 2);
            $left     = (float) ($current[$i] ?? $quantity);

            if ($left <= 0) {
                continue;
            }

            $lines[] = array_filter([
                'item_id'  => $itemId,
                'name'     => (string) ($row['name'] ?? ''),
                'quantity' => $left,
                'rate'     => $rate,
                'tax_id'   => count($sourceLines) === count($rows) ? ($taxIds[$i] ?? '') : '',
            ], fn ($v) => $v !== '');
        }

        if ($lines === []) {
            throw new RuntimeException("Order {$reference} has no lines. Map the order lines in Field Config.");
        }

        return $lines;
    }

    private function setShippingAddress(string $orderId, array $address): void
    {
        $body = $this->addressBody($address);

        if (!empty($body['address'])) {
            $this->zoho->put("salesorders/{$orderId}/address/shipping", $body + ['is_one_off_address' => true]);
        }
    }

    /** @return array<string, string> a Zoho address; keeps within Zoho's lengths */
    private function addressBody(array $a): array
    {
        $country = strtoupper(trim((string) ($a['country_code'] ?? '')));

        return array_filter([
            'attention' => mb_substr(trim((string) ($a['name'] ?? '')), 0, 100),
            'address'   => mb_substr(trim((string) ($a['street'] ?? '')), 0, 500),
            'street2'   => mb_substr(trim((string) ($a['street2'] ?? '')), 0, 100),
            'city'      => trim((string) ($a['city'] ?? '')),
            'state'     => trim((string) ($a['state_code'] ?? ($a['state'] ?? ''))),
            'zip'       => trim((string) ($a['zip'] ?? '')),
            'country'   => strlen($country) === 2 ? (string) \Locale::getDisplayRegion("-{$country}", 'en') : trim((string) ($a['country'] ?? '')),
            'phone'     => trim((string) ($a['phone'] ?? '')),
        ], fn ($v) => $v !== '');
    }

    public function confirmOrder(int|string $orderId): bool
    {
        $this->zoho->post("salesorders/{$orderId}/status/confirmed");

        return true;
    }

    public function cancelOrder(int|string $orderId): bool
    {
        $this->zoho->post("salesorders/{$orderId}/status/void");

        return true;
    }

    public function deleteOrder(int|string $orderId): bool
    {
        return false;
    }

    // ── Shipments ────────────────────────────────────────────────────────

    public function getFulfilledOrders(?string $sinceDate = null): array
    {
        return [];
    }

    public function getPickings(array $pickingIds): array
    {
        return [];
    }

    public function getMoves(array $moveIds, ?array $fields = null): array
    {
        return [];
    }

    public function normalizePicking(array $picking): array
    {
        return $picking;
    }

    public function deleteDispatch(int|string $pickingId): bool
    {
        return false;
    }

    public function dispatchFulfillmentRequiresMappedPayload(): bool
    {
        return true;
    }

    /**
     * A 3PL parcel becomes a package on the sales order, shipped with its tracking.
     *
     * @return array{picking_id: int, wire: list<array<string, mixed>>}
     */
    public function applyFulfillmentToSaleOrder(int|string $saleOrderId, array $mappedPayload, array $sourceFulfillment): array
    {
        $orderId  = (string) $saleOrderId;
        $this->memo = [];
        $so       = $this->salesOrder($orderId) ?? throw new RuntimeException("Zoho sales order {$orderId} not found.");
        $tracking = trim((string) ($mappedPayload['tracking_number'] ?? ($sourceFulfillment['tracking_number'] ?? '')));
        $packages = $so['packages'] ?? [];

        $shipment = fn (array $p) => (string) ($p['shipment_id'] ?? ($p['shipment_order']['shipment_id'] ?? ''));
        $number   = fn (array $p) => (string) ($p['tracking_number'] ?? ($p['shipment_order']['tracking_number'] ?? ''));

        // Already recorded (an earlier run that did not finish its bookkeeping).
        foreach ($packages as $package) {
            if ($tracking !== '' && $number($package) === $tracking) {
                return ['picking_id' => (int) $package['package_id'], 'wire' => $this->zoho->takeWireLog()];
            }
        }

        $lines = $this->packageLines($so, $mappedPayload, $sourceFulfillment);

        if ($lines !== []) {
            // Zoho wants the numbers given to it, unique per order and parcel.
            $package   = $this->zoho->post('packages', [
                'package_number' => 'PKG-' . ($sourceFulfillment['id'] ?? $so['salesorder_number']),
                'date'           => now()->toDateString(),
                'line_items'     => $lines,
            ], ['salesorder_id' => $orderId, 'ignore_auto_number_generation' => 'true']);
            $packageId = (string) $package['package']['package_id'];
        } else {
            // Packed before but not shipped: ship that package.
            $waiting   = collect($packages)->first(fn (array $p) => $shipment($p) === '');
            $packageId = (string) ($waiting['package_id'] ?? '');

            if ($packageId === '') {
                throw new RuntimeException("Nothing left to ship on Zoho order {$so['salesorder_number']}.");
            }
        }

        $carrier = trim((string) ($sourceFulfillment['carrier'] ?? ''));

        $this->zoho->post('shipmentorders', array_filter([
            'shipment_number' => 'SH-' . ($sourceFulfillment['id'] ?? $packageId),
            'date'            => now()->toDateString(),
            'delivery_method' => $carrier !== '' ? $carrier : '3PL',
            'tracking_number' => $tracking !== '' ? $tracking : 'not given',
        ]), ['salesorder_id' => $orderId, 'package_ids' => $packageId, 'ignore_auto_number_generation' => 'true']);

        $this->memo = [];

        return ['picking_id' => (int) $packageId, 'wire' => $this->zoho->takeWireLog()];
    }

    /** @return list<array{so_line_item_id: string, quantity: float}> what of this parcel is still unpacked */
    private function packageLines(array $so, array $mapped, array $source): array
    {
        $parcel = [];

        foreach ((array) ($mapped['line_items'] ?? []) as $line) {
            $line = is_array($line) && array_is_list($line) ? ($line[2] ?? []) : $line;
            $id   = (string) ($this->extractRelationId($line['product_id'] ?? null) ?? '');
            if ($id !== '') {
                $parcel[$id] = ($parcel[$id] ?? 0) + (float) ($line['quantity'] ?? 0);
            }
        }

        if ($parcel === []) {
            foreach ($source['line_items'] ?? [] as $line) {
                $id = (string) ($this->resolveProductIdByReference((string) ($line['sku'] ?? '')) ?? '');
                if ($id !== '') {
                    $parcel[$id] = ($parcel[$id] ?? 0) + (float) ($line['quantity'] ?? 0);
                }
            }
        }

        $lines = [];
        foreach ($so['line_items'] ?? [] as $line) {
            $id   = (string) ($line['item_id'] ?? '');
            $open = (float) ($line['quantity'] ?? 0) - (float) ($line['quantity_packed'] ?? 0);
            $take = min($open, $parcel[$id] ?? 0);

            if ($take > 0) {
                $lines[]     = ['so_line_item_id' => (string) $line['line_item_id'], 'quantity' => $take];
                $parcel[$id] -= $take;
            }
        }

        return $lines;
    }

    // ── Customers ────────────────────────────────────────────────────────

    public function getCustomersModifiedSince(string $writeDate): array
    {
        $rows = $this->zoho->all('contacts', 'contacts', ['contact_type' => 'customer']);

        return array_values(array_map(
            fn (array $row) => $this->normalizeCustomer($row),
            array_filter($rows, fn (array $row) => $this->utc($row['last_modified_time'] ?? null) > $writeDate)
        ));
    }

    public function getCustomer(int|string $erpId): ?array
    {
        $contact = $this->contact((string) $erpId);

        return $contact === [] ? null : $this->normalizeCustomer($contact);
    }

    public function findCustomerByEmail(string $email): ?array
    {
        $row = $this->zoho->get('contacts', ['email' => $email])['contacts'][0] ?? null;

        return $row === null ? null : $this->normalizeCustomer($row);
    }

    /** A customer with the same email is updated instead of added again. */
    public function createCustomer(array $data, array $sourceCustomer = []): int|string
    {
        $email = trim((string) ($data['email'] ?? ''));
        $found = $email !== '' ? $this->findCustomerByEmail($email) : null;

        if ($found !== null) {
            $this->updateCustomer($found['id'], $data);

            return $found['id'];
        }

        $name = trim((string) ($data['name'] ?? '')) ?: $email;
        if ($name === '') {
            throw new RuntimeException('Zoho needs a customer name or email.');
        }

        [$first, $last] = array_pad(explode(' ', $name, 2), 2, '');
        $body = $this->contactBody($data) + [
            'contact_name'    => $name,
            'contact_type'    => 'customer',
            'contact_persons' => [array_filter([
                'first_name'         => $first,
                'last_name'          => $last,
                'email'              => $email,
                'phone'              => trim((string) ($data['phone'] ?? '')),
                'is_primary_contact' => true,
            ], fn ($v) => $v !== '')],
        ];

        try {
            $contact = $this->zoho->post('contacts', $body)['contact'];
        } catch (RuntimeException $e) {
            // Zoho wants names unique: two people may share one.
            if ($email === '' || !str_contains(strtolower($e->getMessage()), 'already exists')) {
                throw $e;
            }
            $contact = $this->zoho->post('contacts', ['contact_name' => "{$name} ({$email})"] + $body)['contact'];
        }

        $this->memo = [];

        return (int) $contact['contact_id'];
    }

    public function updateCustomer(int|string $customerId, array $data, array $sourceCustomer = []): bool
    {
        $body = $this->contactBody($data);

        if ($body !== []) {
            $this->zoho->put("contacts/{$customerId}", $body);
            $this->memo = [];
        }

        return true;
    }

    private function contactBody(array $data): array
    {
        $address = $this->addressBody(['name' => $data['name'] ?? '', 'phone' => $data['phone'] ?? ''] + $data);

        return empty($address['address']) ? [] : ['billing_address' => $address, 'shipping_address' => $address];
    }

    public function deleteCustomer(int|string $customerId): bool
    {
        return false;
    }

    public function resolveCountryLabel(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function resolveCountry(string $iso2): ?int
    {
        return null;
    }

    public function resolveState(int $countryId, string $code): ?int
    {
        return null;
    }

    public function resolveCountryReference(mixed $value): ?int
    {
        return null;
    }

    public function resolveStateReference(mixed $stateValue, mixed $countryReference = null): ?int
    {
        return null;
    }

    /** Zoho keeps country names; 3PLs want the two-letter code. */
    public function resolveCountryCode(mixed $countryReference): ?string
    {
        $value = trim((string) (is_array($countryReference) ? ($countryReference[1] ?? '') : $countryReference));

        if ($value === '' || strlen($value) === 2) {
            return $value === '' ? null : strtoupper($value);
        }

        $wanted = mb_strtolower($value);
        $alias  = ['usa' => 'US', 'u.s.a.' => 'US', 'u.s.a' => 'US', 'uk' => 'GB', 'u.k.' => 'GB'];
        if (isset($alias[$wanted])) {
            return $alias[$wanted];
        }

        foreach (range('A', 'Z') as $first) {
            foreach (range('A', 'Z') as $second) {
                if (mb_strtolower((string) \Locale::getDisplayRegion("-{$first}{$second}", 'en')) === $wanted) {
                    return $first . $second;
                }
            }
        }

        return $value;
    }

    public function resolveStateCode(mixed $stateReference, mixed $countryReference = null): ?string
    {
        return $this->stateCode(
            is_array($stateReference) ? ($stateReference[1] ?? null) : $stateReference,
            $this->resolveCountryCode($countryReference)
        );
    }

    public function resolveDefaultCostCenter(?string $company = null): ?string
    {
        return null;
    }

    public function resolveCompanyForWarehouse(string $warehouseName): ?string
    {
        return null;
    }

    public function resolveCompanyForWarehouseOrDefault(string $warehouseName): string
    {
        return '';
    }

    public function extractRelationId(mixed $value): int|string|null
    {
        if (is_array($value)) {
            $value = $value[0] ?? ($value['id'] ?? null);
        }

        return is_int($value) || (is_string($value) && $value !== '') ? $value : null;
    }

    public function resolvePartnerReference(string $role, mixed $value): int|string|null
    {
        return null;
    }

    // ── Normalisation ────────────────────────────────────────────────────

    public function normalizeProduct(array $raw): array
    {
        return [
            'erp_id'        => $raw['id'] ?? null,
            'name'          => $raw['name'] ?? '',
            'sku'           => $raw['default_code'] ?? '',
            'barcode'       => $raw['barcode'] ?? null,
            'price'         => $raw['list_price'] ?? 0,
            'cost'          => $raw['standard_price'] ?? 0,
            'weight'        => $raw['weight'] ?? 0,
            'category_id'   => $raw['categ_id'][0] ?? null,
            'category_name' => $raw['categ_id'][1] ?? null,
            'description'   => $raw['description_sale'] ?? '',
            'is_published'  => $raw['active'] ?? true,
            'meta_keywords' => '',
            'image_base64'  => null,
            'write_date'    => $raw['write_date'] ?? null,
            'active'        => $raw['active'] ?? true,
            'sale_ok'       => $raw['sale_ok'] ?? true,
        ];
    }

    public function normalizeVariant(array $raw): array
    {
        return [
            'erp_id'          => $raw['id'] ?? null,
            'name'            => $raw['name'] ?? '',
            'sku'             => $raw['default_code'] ?? '',
            'barcode'         => $raw['barcode'] ?? null,
            'price'           => $raw['lst_price'] ?? 0,
            'cost'            => $raw['standard_price'] ?? 0,
            'weight'          => $raw['weight'] ?? 0,
            'template_erp_id' => $raw['product_tmpl_id'][0] ?? null,
            'active'          => $raw['active'] ?? true,
            'write_date'      => $raw['write_date'] ?? null,
            'product_template_attribute_value_ids' => [],
        ];
    }

    public function normalizeCustomer(array $raw): array
    {
        $address = (array) ($raw['shipping_address'] ?? ($raw['billing_address'] ?? []));
        $country = $this->resolveCountryCode($address['country'] ?? null);

        return [
            'id'           => (int) ($raw['contact_id'] ?? 0),
            'erp_id'       => (int) ($raw['contact_id'] ?? 0),
            'name'         => $raw['contact_name'] ?? '',
            'email'        => $raw['email'] ?? '',
            'phone'        => $raw['phone'] ?? ($raw['mobile'] ?? ''),
            'street'       => $address['address'] ?? '',
            'street2'      => $address['street2'] ?? '',
            'city'         => $address['city'] ?? '',
            'zip'          => $address['zip'] ?? '',
            'country_code' => $country,
            'state_code'   => $this->stateCode($address['state'] ?? null, $country),
            'is_company'   => ($raw['customer_sub_type'] ?? '') === 'business',
            'write_date'   => $this->utc($raw['last_modified_time'] ?? null),
        ];
    }

    public function normalizeOrder(array $raw): array
    {
        return [
            'erp_id'      => $raw['id'] ?? null,
            'name'        => $raw['name'] ?? '',
            'state'       => $raw['state'] ?? '',
            'origin'      => $raw['client_order_ref'] ?? '',
            'partner_id'  => $raw['partner_id'][0] ?? null,
            'order_lines' => $raw['order_line'] ?? [],
            'picking_ids' => [],
            'date_order'  => $raw['date_order'] ?? '',
            'write_date'  => $raw['write_date'] ?? '',
            '_raw'        => $raw,
        ];
    }

    public function enrichOrderForSync(array $order): array
    {
        return $order;
    }

    // ── Field discovery ──────────────────────────────────────────────────

    public function getAvailableFields(string $entityType): array
    {
        $fields = [
            'product' => [
                'template' => ['name', 'description_sale', 'categ_id', 'default_code', 'list_price'],
                'variant'  => ['default_code', 'name', 'barcode', 'lst_price', 'standard_price', 'weight', 'tax_rate', 'l10n_in_hsn_code'],
            ],
            'sales_order' => [
                'header' => ['name', 'date_order', 'client_order_ref', 'partner_id', 'order_total', 'shipping_charges',
                    'payment_term_name', 'shipping_address.name', 'shipping_address.email', 'shipping_address.phone',
                    'shipping_address.street', 'shipping_address.street2', 'shipping_address.city',
                    'shipping_address.state_code', 'shipping_address.zip', 'shipping_address.country_code', 'order_line'],
                'line'   => ['product_sku', 'name', 'product_uom_qty', 'price_unit', 'hsn', 'tax_rate', 'discount_amount'],
            ],
            'inventory' => ['default' => ['product_id', 'quantity', 'location_id']],
            'dispatch'  => ['header' => ['tracking_number', 'line_items'], 'line' => ['product_id', 'quantity']],
            'customer'  => ['default' => ['name', 'email', 'phone', 'street', 'street2', 'city', 'zip', 'country_code', 'state_code']],
        ];

        $list = [];
        foreach ($fields[$entityType === 'order' ? 'sales_order' : $entityType] ?? [] as $scope => $keys) {
            foreach ($keys as $key) {
                $list[] = ['key' => $key, 'label' => $key, 'scope' => $scope];
            }
        }

        return $list;
    }

    public function getMappingOptions(string $type, ?string $search = null): array
    {
        if ($type === \App\Models\ChannelMapping::TYPE_CATEGORY) {
            try {
                return array_map(fn (array $c) => ['id' => (string) $c['category_id'], 'label' => $c['name']], $this->categories());
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Zoho categories could not be read: ' . $e->getMessage());

                return [];
            }
        }

        if ($type === \App\Models\ChannelMapping::TYPE_TAX) {
            try {
                return $this->storeTaxes()->options();
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Zoho taxes could not be read: ' . $e->getMessage());

                return [];
            }
        }

        if ($type !== \App\Models\ChannelMapping::TYPE_WAREHOUSE && $type !== \App\Models\ChannelMapping::TYPE_ORDER_WAREHOUSE) {
            return [];
        }

        try {
            return array_map(fn (array $w) => ['id' => $w['id'], 'label' => $w['name']], $this->warehouses());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Zoho locations could not be read: ' . $e->getMessage());

            return [];
        }
    }

    public function normalizeFetchFieldList(string $entityType, array $fields, string $direction = 'erp_to_ecom'): array
    {
        return array_values(array_unique(array_merge(['id'], $fields)));
    }

    public function salesOrderCustomerFieldKey(string $direction = 'ecom_to_erp'): string
    {
        return 'partner_id';
    }

    // ── Meta ─────────────────────────────────────────────────────────────

    public function apiBaseUrl(): ?string
    {
        try {
            return $this->zoho->baseUrl();
        } catch (\Throwable) {
            return null;
        }
    }

    public function driverName(): string
    {
        return 'zoho';
    }

    public function takeWireLog(): array
    {
        return $this->zoho->takeWireLog();
    }

    // ── Reading Zoho ─────────────────────────────────────────────────────

    private function remember(string $key, callable $read): mixed
    {
        $key = $this->zoho->account()->id . ':' . $key;

        if (!isset($this->memo[$key]) || time() - $this->memo[$key]['at'] > self::MEMO_SECONDS) {
            $this->memo[$key] = ['at' => time(), 'value' => $read()];
        }

        return $this->memo[$key]['value'];
    }

    /** @return list<array<string, mixed>> */
    private function items(): array
    {
        return $this->remember('items', function () {
            $items = $this->zoho->all('items', 'items');

            // A 3PL only stores goods.
            if (app(SettingsService::class)->isFulfillmentProvider()) {
                $items = array_values(array_filter($items, fn (array $i) => ($i['product_type'] ?? 'goods') !== 'service'));
            }

            return $items;
        });
    }

    /** @return array<string, mixed> */
    private function item(string $itemId): array
    {
        return $this->remember("item:{$itemId}", fn () => $this->zoho->get("items/{$itemId}")['item']);
    }

    private function itemBySku(string $sku): ?array
    {
        $sku = trim($sku);
        if ($sku === '') {
            return null;
        }

        foreach ($this->items() as $item) {
            if (strcasecmp((string) ($item['sku'] ?? ''), $sku) === 0) {
                return $this->item((string) $item['item_id']);
            }
        }

        return null;
    }

    /** Sizes and colours of one product share an item group. */
    private function templateIdOf(array $item): string
    {
        return (string) (!empty($item['group_id']) ? $item['group_id'] : $item['item_id']);
    }

    /** One template per item group, or per single item. @return list<array<string, mixed>> */
    private function templates(): array
    {
        $groups = [];
        foreach ($this->items() as $item) {
            $groups[$this->templateIdOf($item)][] = $item;
        }

        $templates = [];
        foreach ($groups as $id => $items) {
            $first   = $items[0];
            $grouped = !empty($first['group_id']) && count($items) > 1;

            $templates[] = [
                'id'               => (int) $id,
                'name'             => (string) ($grouped ? ($first['group_name'] ?? $first['name']) : $first['name']),
                'default_code'     => count($items) === 1 ? (string) ($first['sku'] ?? '') : '',
                'barcode'          => count($items) === 1 ? (($first['upc'] ?? '') ?: ($first['ean'] ?? '')) : '',
                'list_price'       => (float) ($first['rate'] ?? 0),
                'description_sale' => (string) ($first['description'] ?? ''),
                'categ_id'         => !empty($first['category_id']) && (string) $first['category_id'] !== '-1'
                    ? [(int) $first['category_id'], (string) ($first['category_name'] ?? '')]
                    : false,
                'active'           => collect($items)->contains(fn ($i) => ($i['status'] ?? 'active') === 'active'),
                'sale_ok'          => true,
                'write_date'       => collect($items)->map(fn ($i) => $this->utc($i['last_modified_time'] ?? null))->max(),
            ];
        }

        return $templates;
    }

    /** @return array<string, mixed> */
    private function variant(array $item): array
    {
        $package = (array) ($item['package_details'] ?? []);
        $weight  = (float) ($package['weight'] ?? ($item['weight'] ?? 0));
        $unit    = strtolower((string) ($package['weight_unit'] ?? ($item['weight_unit'] ?? 'kg')));
        $tax     = $item['tax_percentage'] ?? null;

        return array_filter([
            'id'               => (int) $item['item_id'],
            'product_tmpl_id'  => [(int) $this->templateIdOf($item), (string) ($item['group_name'] ?? $item['name'])],
            'name'             => (string) $item['name'],
            'default_code'     => (string) ($item['sku'] ?? ''),
            'barcode'          => ($item['upc'] ?? '') ?: ($item['ean'] ?? ''),
            'lst_price'        => (float) ($item['rate'] ?? 0),
            'standard_price'   => (float) ($item['purchase_rate'] ?? 0),
            // Kilograms, as the 3PL mappings expect.
            'weight'           => round($weight * match ($unit) {
                'g'       => 0.001,
                'lb'      => 0.45359237,
                'oz'      => 0.028349523,
                default   => 1,
            }, 4),
            'tax_rate'         => is_numeric($tax) && (float) $tax > 0 ? round((float) $tax / 100, 4) : null,
            'l10n_in_hsn_code' => ($item['hsn_or_sac'] ?? '') ?: null,
            'active'           => ($item['status'] ?? 'active') === 'active',
            'write_date'       => $this->utc($item['last_modified_time'] ?? null),
        ], fn ($v) => $v !== null) + ['product_template_attribute_value_ids' => []];
    }

    private function quant(array $item, ?int $locationId): array
    {
        return [
            'id'                => (int) $item['item_id'],
            'product_id'        => [(int) $item['item_id'], (string) ($item['name'] ?? '')],
            'location_id'       => $locationId ?? (int) self::MAIN_STOCK,
            'quantity'          => (float) ($item['stock_on_hand'] ?? 0),
            'reserved_quantity' => 0,
            'write_date'        => $this->utc($item['last_modified_time'] ?? null),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function salesOrders(): array
    {
        return $this->remember('salesorders', fn () => $this->zoho->all('salesorders', 'salesorders'));
    }

    private function salesOrder(string $id): ?array
    {
        return $this->remember("salesorder:{$id}", fn () => $this->zoho->get("salesorders/{$id}")['salesorder'] ?? null);
    }

    private function contact(string $id): array
    {
        if ($id === '') {
            return [];
        }

        return $this->remember("contact:{$id}", fn () => $this->zoho->get("contacts/{$id}")['contact'] ?? []);
    }

    private function stateOf(array $so): string
    {
        $status = strtolower((string) (($so['order_status'] ?? '') ?: ($so['status'] ?? '')));

        return match (true) {
            in_array($status, ['void', 'cancelled'], true)                              => 'cancel',
            in_array($status, ['draft', 'pending_approval', 'rejected', 'onhold'], true) => 'draft',
            default                                                                     => 'sale',
        };
    }

    /** Lines a warehouse can ship: items (not services), with the SKU each. */
    private function shippableLines(array $so): array
    {
        $lines = [];

        foreach ($so['line_items'] ?? [] as $line) {
            $itemId = (string) ($line['item_id'] ?? '');
            if ($itemId === '' || ($line['product_type'] ?? '') === 'service') {
                continue;
            }

            $sku = (string) ($line['sku'] ?? '');
            if ($sku === '') {
                $sku = (string) ($this->item($itemId)['sku'] ?? '');
            }

            $quantity = (float) ($line['quantity'] ?? 0);
            $rate     = (float) ($line['rate'] ?? 0);
            $discount = isset($line['item_total']) ? round($rate * $quantity - (float) $line['item_total'], 2) : 0;
            $tax      = (float) ($line['tax_percentage'] ?? 0);

            $lines[] = [
                'id'              => (int) $line['line_item_id'],
                'product_id'      => [(int) $itemId, (string) ($line['name'] ?? '')],
                'product_sku'     => $sku,
                'name'            => (string) ($line['name'] ?? $sku),
                'product_uom_qty' => $quantity,
                'price_unit'      => $rate,
                'discount_amount' => max(0, $discount),
                'tax_rate'        => $tax > 0 ? round($tax / 100, 4) : null,
                'hsn'             => ($line['hsn_or_sac'] ?? '') ?: null,
            ];
        }

        return $lines;
    }

    /** State names to codes for the countries whose 3PL addresses need codes. */
    private function stateCode(mixed $state, ?string $country): ?string
    {
        $state = trim((string) $state);
        if ($state === '' || strlen($state) <= 3) {
            return $state === '' ? null : strtoupper($state);
        }

        $codes = (array) config('connectors.erp.zoho.state_codes.' . ($country ?? ''), []);

        return $codes[mb_strtolower($state)] ?? $state;
    }

    private function utc(mixed $time): string
    {
        return empty($time) ? '' : Carbon::parse((string) $time)->utc()->format('Y-m-d H:i:s');
    }
}
