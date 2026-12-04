<?php

namespace App\Services\Odoo;

use App\Models\ProductFieldConfig;
use App\Services\FieldMappingService;
use Illuminate\Support\Collection;

class OdooInventoryService
{
    /** Always request these on stock.quant — Odoo 17+ may omit computed qty fields from fields_get bulk lists. */
    private const QUANT_REQUIRED = [
        'id', 'product_id', 'location_id', 'quantity', 'reserved_quantity',
        'inventory_quantity', 'available_quantity', 'write_date',
    ];

    public function __construct(
        private readonly OdooService $odoo,
        private readonly FieldMappingService $fieldMapping,
    ) {}

    /**
     * Get inventory quants modified since write_date, filtered to internal locations only.
     */
    public function getModifiedSince(string $writeDate, ?int $locationId = null, ?array $fields = null): array
    {
        $domain = [
            ['write_date', '>', $writeDate],
            ['location_id.usage', '=', 'internal'],
        ];

        if ($locationId) {
            $domain[] = ['location_id', '=', $locationId];
        }

        return $this->odoo->searchRead(
            'stock.quant',
            $domain,
            $fields ?? $this->quantFields(),
            ['order' => 'write_date asc', 'limit' => 1000]
        );
    }

    /**
     * Get all quants for active products (full sync).
     */
    public function getAllForProducts(array $productIds, ?array $fields = null): array
    {
        return $this->odoo->searchRead(
            'stock.quant',
            [
                ['product_id', 'in', $productIds],
                ['location_id.usage', '=', 'internal'],
            ],
            $fields ?? $this->quantFields()
        );
    }

    /**
     * Calculate the sellable qty from a raw quant record.
     */
    public function availableQty(array $quant): int
    {
        if (array_key_exists('available_quantity', $quant) && is_numeric($quant['available_quantity'])) {
            return (int) max(0, (float) $quant['available_quantity']);
        }

        if (array_key_exists('inventory_quantity', $quant) && is_numeric($quant['inventory_quantity'])) {
            $reserved = (float) ($quant['reserved_quantity'] ?? 0);

            return (int) max(0, (float) $quant['inventory_quantity'] - $reserved);
        }

        $qty      = (float) ($quant['quantity'] ?? 0);
        $reserved = (float) ($quant['reserved_quantity'] ?? 0);

        return (int) max(0, $qty - $reserved);
    }

    /**
     * Live on-hand qty at a warehouse — used when no stock.quant row exists yet (synthetic bootstrap).
     */
    public function getStockBalance(string $productRef, string $warehouseRef): float
    {
        $productRef   = trim($productRef);
        $warehouseRef = trim($warehouseRef);

        if ($productRef === '') {
            return 0.0;
        }

        $productId = $this->resolveStockProductId($productRef);
        if ($productId === null) {
            return 0.0;
        }

        if ($warehouseRef !== '') {
            $locationId = $this->resolveStockLocationId($warehouseRef);
            if ($locationId !== null) {
                $quants = $this->odoo->searchRead(
                    'stock.quant',
                    [
                        ['product_id', '=', $productId],
                        ['location_id', '=', $locationId],
                    ],
                    $this->quantReadFields(),
                    ['limit' => 1]
                );

                if ($quants !== []) {
                    $qty = (float) $this->availableQty($quants[0]);
                    if ($qty > 0) {
                        return $qty;
                    }
                }
            }
        }

        return $this->sumInternalStockForProduct($productId);
    }

    /**
     * Odoo product card "On Hand" — qty_available on product.product.
     */
    public function getProductAvailableQty(string $productRef): float
    {
        $productId = $this->resolveStockProductId(trim($productRef));
        if ($productId === null) {
            return 0.0;
        }

        try {
            $rows = $this->odoo->read('product.product', [$productId], [
                'qty_available', 'free_qty', 'virtual_available',
            ]);
        } catch (\Throwable) {
            return 0.0;
        }

        if ($rows === []) {
            return 0.0;
        }

        foreach (['qty_available', 'free_qty', 'virtual_available'] as $field) {
            if (array_key_exists($field, $rows[0]) && is_numeric($rows[0][$field])) {
                $qty = (float) $rows[0][$field];
                if ($qty > 0) {
                    return $qty;
                }
            }
        }

        foreach (['qty_available', 'free_qty', 'virtual_available'] as $field) {
            if (array_key_exists($field, $rows[0]) && is_numeric($rows[0][$field])) {
                return max(0.0, (float) $rows[0][$field]);
            }
        }

        return 0.0;
    }

    /**
     * ERP stock row with the highest on-hand qty for a product — fetch only, no channel mappings.
     *
     * @return array<string, mixed>|null
     */
    public function findBestStockBinForProduct(string $productRef): ?array
    {
        $productId = $this->resolveStockProductId(trim($productRef));
        if ($productId === null) {
            return null;
        }

        $quants = $this->odoo->searchRead(
            'stock.quant',
            [
                ['product_id', '=', $productId],
                ['location_id.usage', '=', 'internal'],
            ],
            $this->quantReadFields()
        );

        if ($quants === []) {
            return null;
        }

        $best    = null;
        $bestQty = -1.0;

        foreach ($quants as $quant) {
            $qty = (float) $this->availableQty($quant);
            if ($qty > $bestQty) {
                $bestQty = $qty;
                $best    = $quant;
            }
        }

        return $best;
    }

    /**
     * Set on-hand quantity for a product at a location — 100% field-config driven.
     * Mapped payload keys match active inventory ecom→erp erp_field names.
     */
    public function updateLevel(array $payload): void
    {
        $configs = $this->fieldMapping->getInventoryEcomToErpConfigs();

        if ($configs->isEmpty()) {
            throw new \RuntimeException(
                'Odoo inventory push aborted: no active ecom→erp inventory field configs.'
            );
        }

        ['productId' => $productId, 'locationId' => $locationId, 'qty' => $qty] = $this->extractWriteValues($payload, $configs);

        if (!$productId || !$locationId) {
            throw new \InvalidArgumentException('updateLevel requires product_id and location_id in mapped payload');
        }

        $quants = $this->odoo->searchRead('stock.quant', [
            ['product_id', '=', $productId],
            ['location_id', '=', $locationId],
        ], ['id', 'quantity'], ['limit' => 1]);

        if ($quants !== []) {
            $this->odoo->executeKw('stock.quant', 'write', [[$quants[0]['id']], ['inventory_quantity' => $qty]]);
            try {
                $this->odoo->executeKw('stock.quant', 'action_apply_inventory', [[$quants[0]['id']]]);
            } catch (\Throwable) {
                // Expected marshal noise on Odoo SaaS 17/18
            }

            return;
        }

        try {
            $quantId = $this->odoo->create('stock.quant', [
                'product_id'         => $productId,
                'location_id'        => $locationId,
                'inventory_quantity' => $qty,
            ]);
            try {
                $this->odoo->executeKw('stock.quant', 'action_apply_inventory', [[$quantId]]);
            } catch (\Throwable) {
                // Expected marshal noise on Odoo SaaS 17/18
            }
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), 'consumables or services')) {
                throw new \RuntimeException("Product #{$productId} is not storable — stock quant not applicable.");
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  Collection<int, ProductFieldConfig>  $configs
     * @return array{productId: int, locationId: int, qty: int}
     */
    private function extractWriteValues(array $payload, Collection $configs): array
    {
        $productId  = 0;
        $locationId = 0;
        $qty        = null;

        foreach ($configs as $config) {
            $erpField = trim($config->erp_field ?? '');
            if ($erpField === '' || !array_key_exists($erpField, $payload)) {
                continue;
            }

            $value = $payload[$erpField];

            if ($this->isProductIdentityConfig($config)) {
                $productId = $this->asInt($value);
                continue;
            }

            if ($this->isLocationConfig($config)) {
                $locationId = $this->asInt($value);
                continue;
            }

            if ($config->field_type === 'custom') {
                continue;
            }

            if ($this->isQuantityConfig($config) && is_numeric($value)) {
                $qty = (int) $value;
            }
        }

        if ($qty === null) {
            $qtyKeys = $configs
                ->filter(fn ($c) => $this->isQuantityConfig($c))
                ->map(fn ($c) => $c->erp_field)
                ->filter()
                ->values()
                ->all();

            throw new \InvalidArgumentException(
                'updateLevel requires quantity in mapped payload. Missing or empty key(s): '
                . implode(', ', $qtyKeys ?: FieldMappingService::INVENTORY_QTY_ERP_FIELDS)
            );
        }

        return [
            'productId'  => $productId,
            'locationId' => $locationId,
            'qty'        => $qty,
        ];
    }

    private function isProductIdentityConfig(ProductFieldConfig $config): bool
    {
        return in_array(trim($config->erp_field ?? ''), ['product_id', 'id'], true);
    }

    private function isLocationConfig(ProductFieldConfig $config): bool
    {
        $transform = strtolower(FieldMappingService::effectiveSystemTransform($config->transform, $config->reverse_transform) ?? '');

        if ($transform === 'channel_map:warehouse') {
            return true;
        }

        return str_contains(strtolower(trim($config->erp_field ?? '')), 'location');
    }

    private function isQuantityConfig(ProductFieldConfig $config): bool
    {
        if ($this->isProductIdentityConfig($config) || $this->isLocationConfig($config)) {
            return false;
        }

        if ($config->field_type === 'custom') {
            return false;
        }

        return FieldMappingService::isInventoryQuantityErpField(trim($config->erp_field ?? ''));
    }

    private function asInt(mixed $value): int
    {
        if (is_array($value)) {
            return (int) ($value[0] ?? 0);
        }

        return (int) $value;
    }

    private function resolveStockProductId(string $productRef): ?int
    {
        if (is_numeric($productRef)) {
            return (int) $productRef;
        }

        return $this->resolveProductIdByReference($productRef);
    }

    private function resolveStockLocationId(string $warehouseRef): ?int
    {
        if (is_numeric($warehouseRef)) {
            return (int) $warehouseRef;
        }

        $rows = $this->odoo->searchRead(
            'stock.location',
            [
                ['usage', '=', 'internal'],
                '|',
                ['complete_name', '=', $warehouseRef],
                ['name', '=', $warehouseRef],
            ],
            ['id'],
            ['limit' => 1]
        );

        return isset($rows[0]['id']) ? (int) $rows[0]['id'] : null;
    }

    /**
     * Resolve Odoo product.product ID from SKU / default_code.
     */
    public function resolveProductIdByReference(string $reference): ?int
    {
        if ($reference === '') {
            return null;
        }

        $results = $this->odoo->searchRead(
            'product.product',
            [['default_code', '=', $reference]],
            ['id'],
            ['limit' => 1]
        );

        return isset($results[0]['id']) ? (int) $results[0]['id'] : null;
    }

    /** @param  array<string, mixed>  $quant */
    public function normalizeQuant(array $quant): array
    {
        $available = $this->availableQty($quant);
        $targetField = $this->availableQuantityErpField('erp_to_ecom');

        if ($targetField !== null) {
            $current = $quant[$targetField] ?? null;
            $shouldSet = $current === null
                || $current === ''
                || ((float) $current === 0.0 && $available > 0);

            if ($shouldSet) {
                $quant[$targetField] = $available;
            }
        }

        if ($available > 0 && ! array_key_exists('quantity', $quant)) {
            $quant['quantity'] = $available;
        }

        return $quant;
    }

    /** @param  array<string, mixed>  $quant */
    public function productKeyFromQuant(array $quant): string
    {
        $field = $this->productErpField('erp_to_ecom') ?? $this->productErpField('ecom_to_erp') ?? 'product_id';

        return $this->relationKey($quant[$field] ?? null);
    }

    /** @param  array<string, mixed>  $quant */
    public function locationKeyFromQuant(array $quant): string
    {
        $field = $this->locationErpField('erp_to_ecom') ?? $this->locationErpField('ecom_to_erp') ?? 'location_id';

        return $this->relationKey($quant[$field] ?? null);
    }

    /** @param  array<string, mixed>  $quant */
    public function inventorySyncErpIdFromQuant(array $quant): string
    {
        return $this->productKeyFromQuant($quant);
    }

    public function defaultInventoryFetchLocationId(): ?int
    {
        $id = app(\App\Services\ChannelMappingService::class)->defaultWarehouseOdooId();

        if ($id === null || $id === '' || !is_numeric($id)) {
            return null;
        }

        return (int) $id;
    }

    public function formatInventoryLocationForWrite(mixed $locationId): int|string
    {
        $value = (string) $locationId;

        return is_numeric($value) ? (int) $value : $value;
    }

    /** @return list<string> */
    private function quantFields(): array
    {
        $names = app(\App\Services\Odoo\OdooFieldNormalizer::class)->getSearchReadFieldNames('stock.quant');

        return array_values(array_unique(array_merge(self::QUANT_REQUIRED, $names)));
    }

    /** @return list<string> */
    private function quantReadFields(): array
    {
        return $this->quantFields();
    }

    private function sumInternalStockForProduct(int $productId): float
    {
        $quants = $this->odoo->searchRead(
            'stock.quant',
            [
                ['product_id', '=', $productId],
                ['location_id.usage', '=', 'internal'],
            ],
            $this->quantReadFields()
        );

        $total = 0.0;
        foreach ($quants as $quant) {
            $total += $this->availableQty($quant);
        }

        if ($total > 0) {
            return $total;
        }

        return $this->getProductAvailableQty((string) $productId);
    }

    /** @return Collection<int, ProductFieldConfig> */
    private function inventoryConfigs(string $direction): Collection
    {
        return $this->fieldMapping->getMappings(
            'inventory',
            app(\App\Services\SettingsService::class)->ecomDriver(),
            app(\App\Services\SettingsService::class)->erpDriver(),
            'default',
            $direction,
        );
    }

    public function defaultProductErpField(string $direction = 'erp_to_ecom'): string
    {
        return $this->productErpField($direction) ?? 'product_id';
    }

    public function defaultLocationErpField(string $direction = 'erp_to_ecom'): string
    {
        return $this->locationErpField($direction) ?? 'location_id';
    }

    private function productErpField(string $direction): ?string
    {
        $config = $this->inventoryConfigs($direction)->first(function (ProductFieldConfig $config) {
            if (($config->field_type ?? '') === 'custom') {
                return false;
            }

            $erpRoot = $this->configErpRoot($config);
            if ($erpRoot === '') {
                return false;
            }

            $ecom = strtolower(trim((string) ($config->ecom_field ?? '')));
            $transform = FieldMappingService::effectiveSystemTransform(
                $config->transform,
                $config->reverse_transform,
            );

            return FieldMappingService::isInventoryProductErpField($erpRoot)
                || $ecom === 'sku'
                || in_array($transform, ['resolve_product_by_sku', 'resolve_product_by_reference'], true);
        });

        $root = $config ? $this->configErpRoot($config) : null;

        return $root !== '' ? $root : null;
    }

    private function locationErpField(string $direction): ?string
    {
        $config = $this->inventoryConfigs($direction)->first(function (ProductFieldConfig $config) {
            $transform = FieldMappingService::effectiveSystemTransform(
                $config->transform,
                $config->reverse_transform,
            );

            return $transform === 'channel_map:warehouse'
                || FieldMappingService::isInventoryLocationErpField($this->configErpRoot($config));
        });

        $root = $config ? $this->configErpRoot($config) : null;

        return $root !== '' ? $root : null;
    }

    private function availableQuantityErpField(string $direction): ?string
    {
        $config = $this->inventoryConfigs($direction)->first(
            fn (ProductFieldConfig $config) => trim((string) ($config->ecom_field ?? '')) === 'quantities.0.quantity'
        );

        $root = $config ? $this->configErpRoot($config) : null;

        return $root !== '' ? $root : null;
    }

    private function configErpRoot(ProductFieldConfig $config): string
    {
        return trim(explode('.', (string) ($config->erp_field ?? $config->odoo_field ?? ''))[0]);
    }

    private function relationKey(mixed $value): string
    {
        if (is_array($value)) {
            return (string) ($value[0] ?? '');
        }

        return $value !== null && $value !== '' ? (string) $value : '';
    }
}
