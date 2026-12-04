<?php

namespace App\Services\Sync;

use App\Models\ProductCache;
use App\Models\ProductFieldConfig;
use App\Models\SyncLog;
use App\Models\SyncMapping;
use App\Services\ConnectorAccountContext;
use App\Services\ChannelMappingService;
use App\Services\Ecom\EcomInterface;
use App\Services\Erp\ErpInterface;
use App\Services\Config\NestedFieldResolver;
use App\Services\FieldMappingService;
use App\Services\MappingService;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Log;

/**
 * Inventory sync — field-config driven via UniversalSyncService.
 */
class InventorySyncService
{
    private ?string $lastCollectEmptyReason = null;

    public function __construct(
        private readonly ErpInterface         $erp,
        private readonly EcomInterface        $ecom,
        private readonly UniversalSyncService $universalSync,
        private readonly MappingService       $mappings,
        private readonly SettingsService      $settings,
        private readonly ChannelMappingService $channelMappings,
        private readonly FieldMappingService $fieldMapping,
        private readonly NestedFieldResolver $fields,
    ) {}

    public function isEnabled(): bool
    {
        return $this->settings->isInventorySyncEnabled();
    }

    /**
     * Build the payload stored on fetch and passed to inventory field configs on post.
     * Values are written only at each active ecom_to_erp config's ecom_field path.
     *
     * @param  array<string, mixed>  $shopifyLevel  Row from EcomInterface::getInventoryLevels()
     * @param  array<string, mixed>  $context       Optional fallbacks keyed by exact ecom_field paths
     * @return array<string, mixed>
     */
    public function buildMappingSourcePayload(
        array $shopifyLevel,
        string $shopifyLocationId,
        array $context = []
    ): array {
        $configs = $this->fieldMapping->getInventoryEcomToErpConfigs();
        $source  = $this->normalizeStoredInventoryPayload($shopifyLevel);
        $payload = [];

        foreach ($configs as $config) {
            if ($config->field_type === 'custom' && empty(trim($config->erp_field ?? ''))) {
                continue;
            }

            $path = trim($config->ecom_field ?? $config->shopify_field ?? '');
            if ($path === '') {
                continue;
            }

            $value = $this->fieldMapping->readEcomFieldValue($source, $source, $path);
            if (!$this->isStorableFetchValue($value) && $path !== '' && array_key_exists($path, $context)) {
                $value = $context[$path];
            }

            if ($this->isStorableFetchValue($value)) {
                $this->fields->set($payload, $path, $this->normalizeFetchScalar($value));
            }
        }

        if (!empty($shopifyLevel['_ecom_graphql_raw']) && is_array($shopifyLevel['_ecom_graphql_raw'])) {
            $payload['_ecom_graphql_raw'] = $shopifyLevel['_ecom_graphql_raw'];
        }

        if (!empty($shopifyLevel['_sync_entity_id'])) {
            $payload['_sync_entity_id'] = (string) $shopifyLevel['_sync_entity_id'];
        }

        foreach (['product_ecom_id', 'sku', 'template_erp_id'] as $linkKey) {
            if (
                !array_key_exists($linkKey, $payload)
                && array_key_exists($linkKey, $context)
                && $context[$linkKey] !== null
                && $context[$linkKey] !== ''
            ) {
                $payload[$linkKey] = $context[$linkKey];
            }
        }

        return $this->normalizeStoredInventoryPayload($payload);
    }

    /**
     * Flatten GraphQL inventoryLevel.quantities into legacy paths (quantities.0.quantity).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function normalizeStoredInventoryPayload(array $payload): array
    {
        $payload = $this->fieldMapping->enrichEcomPayloadForMapping($payload);

        $level = is_array($payload['inventoryLevel'] ?? null) ? $payload['inventoryLevel'] : [];
        $quantities = $level['quantities'] ?? null;

        if (is_array($quantities) && $quantities !== []) {
            $list = array_values($quantities);

            if (!isset($payload['quantities']) || !is_array($payload['quantities'])) {
                $payload['quantities'] = $list;
            }

            foreach ($list as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                if (($entry['name'] ?? '') === 'available' && isset($entry['quantity'])) {
                    $payload['quantity'] = $entry['quantity'];
                    break;
                }
            }

            if (!isset($payload['quantity']) && isset($list[0]['quantity'])) {
                $payload['quantity'] = $list[0]['quantity'];
            }
        }

        $item = is_array($payload['inventoryItem'] ?? null) ? $payload['inventoryItem'] : [];
        if ($item !== [] && empty($payload['sku']) && isset($item['sku'])) {
            $payload['sku'] = $item['sku'];
        }

        return $payload;
    }

    /**
     * Sync entity key for inventory rows (SyncMapping.ecom_id) — internal adapter field, not a business mapping path.
     */
    public function resolveSyncEntityEcomId(array $level, ?SyncMapping $mapping = null): string
    {
        if ($mapping?->ecom_id) {
            return (string) $mapping->ecom_id;
        }

        $syncId = $level['_sync_entity_id'] ?? '';
        if ($syncId !== '') {
            return (string) $syncId;
        }

        return '';
    }

    /** Qty from stored fetch payload using active ecom_to_erp field config ecom_field paths. */
    public function qtyFromStoredPayload(array $stored): int
    {
        $stored = $this->normalizeStoredInventoryPayload($stored);

        foreach ($this->fieldMapping->getInventoryEcomToErpConfigs() as $config) {
            if ($this->isInventoryLocationConfig($config)
                || $this->isInventoryWireOnlyConfig($config)
                || $this->isInventoryProductIdentityConfig($config)) {
                continue;
            }

            if (empty(trim($config->erp_field ?? ''))) {
                continue;
            }

            $path = trim($config->ecom_field ?? $config->shopify_field ?? '');
            if ($path === '') {
                continue;
            }

            $value = $this->fieldMapping->readEcomFieldValue($stored, $stored, $path);
            if ($value !== null && $value !== '' && is_numeric($value)) {
                return (int) $value;
            }
        }

        return 0;
    }

    /** Qty from stored payload with store×ERP context from a sync_mappings row (multi-account listing). */
    public function qtyFromStoredPayloadForMapping(SyncMapping $mapping, array $stored): int
    {
        return (int) ($this->withMappingAccountContext(
            $mapping,
            'ecom_to_erp',
            fn () => $this->qtyFromStoredPayload($stored)
        ) ?? 0);
    }

    /** Shopify location id from stored fetch payload (warehouse config ecom_field path). */
    public function shopifyLocationFromStoredPayload(array $stored): ?string
    {
        return $this->extractShopifyLocationFromStoredLevel(
            $this->stripInternalInventoryKeys($stored)
        );
    }

    /** Shopify location from stored payload with store×ERP context from a sync_mappings row. */
    public function shopifyLocationFromStoredPayloadForMapping(SyncMapping $mapping, array $stored): ?string
    {
        return $this->withMappingAccountContext(
            $mapping,
            'ecom_to_erp',
            fn () => $this->shopifyLocationFromStoredPayload($stored)
        );
    }

    /** ERP warehouse/location from stored fetch payload (active inventory location erp_field). */
    public function erpLocationFromStoredPayload(array $stored): ?string
    {
        $root = $this->inventoryLocationErpFieldRoot();
        if ($root !== null) {
            $value = $this->readDocumentErpRoot($stored, $root);
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Resolve ERP location for a list/detail row — binds store×ERP context from the mapping row.
     *
     * @param  array<string, mixed>  $stored
     */
    public function erpLocationForMapping(SyncMapping $mapping, array $stored): ?string
    {
        $fromConfig = $this->withMappingAccountContext(
            $mapping,
            'erp_to_ecom',
            fn () => $this->erpLocationFromStoredPayload($stored)
        );

        if ($fromConfig !== null && $fromConfig !== '') {
            return $fromConfig;
        }

        return $this->erpLocationFromStoredPayloadFallback($stored);
    }

    /**
     * Run a callback with store×ERP context inferred from a sync_mappings row.
     *
     * @template T
     * @param  callable(): T  $callback
     * @return T|null
     */
    public function withMappingAccountContext(SyncMapping $mapping, string $direction, callable $callback): mixed
    {
        $ctx = app(ConnectorAccountContext::class);
        $savedEcom = $ctx->ecomAccount();
        $savedErp = $ctx->erpAccount();

        $ecomId = (int) ($mapping->ecom_account_id ?? 0);
        $erpId = (int) ($mapping->erp_account_id ?? 0);

        if ($erpId > 0 && $ecomId <= 0 && $direction === 'erp_to_ecom') {
            $resolved = $ctx->ecomAccountIdForEntityErp('inventory', $direction, $erpId);
            if ($resolved) {
                $ecomId = $resolved;
            }
        } elseif ($ecomId > 0 && $erpId <= 0 && $direction === 'ecom_to_erp') {
            $resolved = $ctx->erpAccountIdForEntityStore('inventory', $direction, $ecomId);
            if ($resolved) {
                $erpId = $resolved;
            }
        }

        if ($ecomId > 0 && $erpId > 0) {
            try {
                $ctx->setPairIds($ecomId, $erpId);

                return $callback();
            } finally {
                $ctx->setEcomAccount($savedEcom);
                $ctx->setErpAccount($savedErp);
            }
        }

        try {
            return $callback();
        } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(), 'store×ERP account context')) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * Display-only fallback when field configs cannot be loaded (no pair context).
     *
     * @param  array<string, mixed>  $stored
     */
    private function erpLocationFromStoredPayloadFallback(array $stored): ?string
    {
        foreach ($stored as $key => $value) {
            if (! is_string($key) || ! preg_match('/warehouse|location/i', $key)) {
                continue;
            }

            if (is_array($value)) {
                $label = trim((string) ($value[1] ?? $value[0] ?? ''));
                if ($label !== '') {
                    return $label;
                }
            } else {
                $label = trim((string) $value);
                if ($label !== '') {
                    return $label;
                }
            }
        }

        return null;
    }

    /** Qty from ERP quant/bin payload using active erp→ecom inventory field configs. */
    public function qtyFromErpQuantPayload(array $stored): int
    {
        $configuredQty = null;

        foreach ($this->fieldMapping->getInventoryErpToEcomConfigs() as $config) {
            if (!$this->isInventoryQuantityConfig($config)) {
                continue;
            }

            $root = $this->inventoryConfigErpFieldRoot($config);
            if ($root === '') {
                continue;
            }

            $value = $this->readDocumentErpRoot($stored, $root);
            if ($value !== '' && is_numeric($value)) {
                $configuredQty = (int) (float) $value;
                break;
            }
        }

        $odooQty = $this->odooQuantAvailableFromPayload($stored);

        // Prefer raw Odoo stock.quant math when the mapped slot was bootstrapped as 0.
        if ($odooQty !== null && ($configuredQty === null || ($configuredQty === 0 && $odooQty > 0))) {
            return $odooQty;
        }

        if ($configuredQty !== null) {
            return $configuredQty;
        }

        if (array_key_exists('available_quantity', $stored)) {
            return (int) $stored['available_quantity'];
        }

        if (array_key_exists('available', $stored) && ! array_key_exists('quantity', $stored)) {
            return (int) $stored['available'];
        }

        return $odooQty ?? 0;
    }

    /** @param  array<string, mixed>  $stored */
    private function odooQuantAvailableFromPayload(array $stored): ?int
    {
        if (! array_key_exists('quantity', $stored) && ! array_key_exists('reserved_quantity', $stored)) {
            return null;
        }

        $qty      = (float) ($stored['quantity'] ?? 0);
        $reserved = (float) ($stored['reserved_quantity'] ?? 0);

        return (int) max(0, $qty - $reserved);
    }

    /** Re-fetch when a failed row or incomplete stored payload needs a fresh ERP pull. */
    public function inventoryPayloadNeedsRefresh(?SyncMapping $existing, string $direction = 'erp_to_ecom'): bool
    {
        if ($existing === null) {
            return false;
        }

        if (filled($existing->sync_message) || $existing->ecom_status === SyncEntityState::STATUS_FAILED) {
            return true;
        }

        if ($direction !== 'erp_to_ecom') {
            return false;
        }

        $meta = $existing->payload() ?? [];

        if (($meta['_synthetic'] ?? false) === true) {
            return true;
        }

        if ($this->storedPayloadMissingQty($meta)) {
            return true;
        }

        if ($this->storedPayloadHasForeignShopifyLocation($meta)) {
            return true;
        }

        $location = $this->erpLocationForMapping($existing, $meta);
        if ($location === null || $location === '') {
            return true;
        }

        return false;
    }

    /** @param  array<string, mixed>  $meta */
    private function storedPayloadMissingQty(array $meta): bool
    {
        if (array_key_exists('quantity', $meta) || array_key_exists('inventory_quantity', $meta)) {
            return false;
        }

        return ! array_key_exists('available_quantity', $meta);
    }

    /** @param  array<string, mixed>  $meta */
    private function storedPayloadHasForeignShopifyLocation(array $meta): bool
    {
        foreach (['location_id', 'odoo_location_id'] as $key) {
            if (! array_key_exists($key, $meta)) {
                continue;
            }

            $value = $meta[$key];
            if (is_array($value)) {
                $value = $value[0] ?? null;
            }

            $str = trim((string) ($value ?? ''));
            if ($str === '' || ! $this->looksLikeShopifyLocationNumericId($str)) {
                continue;
            }

            if (! $this->shopifyLocationMappedForCurrentPair($str)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Exact payload object used by buildEcomToErpInventoryPayload() on post (internal keys removed).
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    public function payloadForFieldConfig(array $stored): array
    {
        return $this->stripInternalInventoryKeys(
            $this->fieldMapping->enrichEcomPayloadForMapping(
                $this->prepareLevelForPost($stored)
            )
        );
    }

    /**
     * @param  array<string, mixed>  $level
     * @return array<string, mixed>
     */
    public function prepareLevelForPost(array $level): array
    {
        return $this->normalizeStoredInventoryPayload(
            $this->ensureStoredLevelHasWarehouseLocation($level)
        );
    }

    /**
     * Ensure warehouse ecom_field path is populated before mapping (re-fetch or legacy payloads).
     *
     * @param  array<string, mixed>  $level
     * @return array<string, mixed>
     */
    private function ensureStoredLevelHasWarehouseLocation(array $level): array
    {
        if ($this->extractShopifyLocationFromStoredLevel($level) !== null) {
            return $level;
        }

        $warehouseConfig = $this->fieldMapping->getInventoryEcomToErpConfigs()
            ->first(fn ($c) => $this->isInventoryLocationConfig($c));

        $path = trim($warehouseConfig?->ecom_field ?? $warehouseConfig?->shopify_field ?? '');
        if ($path === '') {
            return $level;
        }

        $defaultLocation = $this->channelMappings->defaultShopifyWarehouseLocationId();
        if ($defaultLocation === null || $defaultLocation === '') {
            return $level;
        }

        $this->fields->set($level, $path, $defaultLocation);

        return $level;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function stripInternalInventoryKeys(array $payload): array
    {
        $out = [];
        foreach ($payload as $key => $value) {
            if (is_string($key) && str_starts_with($key, '_')) {
                continue;
            }
            $out[$key] = $value;
        }

        return $out;
    }

    /**
     * Manual Fetch Stock (erp→ecom): load quants for products already synced to e-commerce.
     * Uses mapped warehouse only; bootstraps qty 0 when no stock.quant exists yet (new products).
     *
     * @return list<array<string, mixed>>
     */
    public function lastCollectEmptyReason(): ?string
    {
        return $this->lastCollectEmptyReason;
    }

    public function collectQuantsForSyncedErpProducts(?string $onlyTemplateErpId = null): array
    {
        $this->lastCollectEmptyReason = null;
        $erpDriver = $this->settings->erpDriver();
        $ctx       = app(ConnectorAccountContext::class);

        $productMappings = SyncMapping::query()
            ->where('entity_type', 'product')
            ->where('erp_driver', $erpDriver)
            ->whereNotNull('erp_id')
            ->whereNotNull('ecom_id')
            ->when($ctx->erpAccountId(), fn ($q) => $q->where('erp_account_id', $ctx->erpAccountId()))
            ->when($ctx->ecomAccountId(), fn ($q) => $q->where('ecom_account_id', $ctx->ecomAccountId()))
            ->when($onlyTemplateErpId !== null, fn ($q) => $q->where('erp_id', (string) $onlyTemplateErpId))
            ->get();

        if ($productMappings->isEmpty()) {
            if ($ctx->ecomAccountId() && $ctx->erpAccountId()) {
                $this->lastCollectEmptyReason = 'error:no_synced_products';

                return [];
            }

            $productMappings = ProductCache::query()
                ->whereNotNull('ecom_product_id')
                ->where('ecom_product_id', '!=', '')
                ->when($ctx->erpAccountId(), fn ($q) => $q->where('erp_account_id', $ctx->erpAccountId()))
                ->when($onlyTemplateErpId !== null, function ($q) use ($onlyTemplateErpId) {
                    $col = ProductCache::erpIdColumn();
                    $q->where($col, (string) $onlyTemplateErpId);
                })
                ->get()
                ->map(fn (ProductCache $cache) => new SyncMapping([
                    'entity_type' => 'product',
                    'erp_id'      => (string) ($cache->erp_id ?? $cache->odoo_id),
                    'ecom_id'     => (string) $cache->ecom_product_id,
                    'erp_driver'  => $erpDriver,
                ]))
                ->filter(fn (SyncMapping $m) => $m->erp_id !== '' && $m->erp_id !== '0' && $m->ecom_id !== '');
        }

        if ($productMappings->isEmpty()) {
            $this->lastCollectEmptyReason = 'error:no_synced_products';

            return [];
        }

        $templateToEcom = [];
        foreach ($productMappings as $productMapping) {
            $erpId  = (string) $productMapping->erp_id;
            $ecomId = (string) $productMapping->ecom_id;
            if ($erpId === '' || $erpId === '0' || $ecomId === '') {
                continue;
            }
            $templateToEcom[$erpId] = $ecomId;
            $resolvedTemplate = $this->erp->resolveTemplateIdForVariant($erpId);
            if ($resolvedTemplate !== null && $resolvedTemplate !== '' && (string) $resolvedTemplate !== $erpId) {
                $templateToEcom[(string) $resolvedTemplate] = $ecomId;
            }
        }

        $templateIds = collect($templateToEcom)
            ->keys()
            ->map(fn ($id) => (string) $id)
            ->filter(fn ($id) => $id !== '' && $id !== '0')
            ->values()
            ->all();

        if ($templateIds === []) {
            return [];
        }

        $lookupIds = [];
        foreach ($templateIds as $erpId) {
            $resolvedTemplate = $this->erp->resolveTemplateIdForVariant($erpId);
            $lookupIds[] = ($resolvedTemplate !== null && $resolvedTemplate !== '' && (string) $resolvedTemplate !== '0')
                ? (string) $resolvedTemplate
                : $erpId;
        }
        $lookupIds = array_values(array_unique($lookupIds));

        $variants = $this->erp->getVariantsForProducts($lookupIds);

        if ($variants === []) {
            Log::warning('InventorySyncService: no variants for synced templates', [
                'template_ids' => $templateIds,
            ]);
            $this->lastCollectEmptyReason = 'error:no_variants';

            return [];
        }

        $variantIds        = [];
        $variantToTemplate = [];
        $variantByKey      = [];

        foreach ($variants as $variant) {
            $variantId = $variant['id'] ?? null;
            if ($variantId === null || $variantId === '' || $variantId === 0 || $variantId === '0') {
                continue;
            }

            $variantKey = (string) $variantId;
            $templateId = $variant['product_tmpl_id'][0] ?? $variant['product_tmpl_id'] ?? null;
            if ($templateId === null) {
                $templateId = $this->erp->resolveTemplateIdForVariant($variantKey);
            }
            $variantIds[] = $variantKey;
            $variantToTemplate[$variantKey] = $templateId !== null ? (string) $templateId : null;
            $variantByKey[$variantKey]      = $variant;
        }

        if ($variantIds === []) {
            return [];
        }

        $productLookupKeys = [];
        $productRoot       = $this->inventoryProductErpFieldRoot();
        foreach ($variantIds as $variantKey) {
            $productLookupKeys[] = $variantKey;
            $ref = $this->readDocumentErpRoot($variantByKey[$variantKey] ?? [], $productRoot);
            if ($ref !== '' && $ref !== $variantKey) {
                $productLookupKeys[] = $ref;
            }
        }

        $quants = $this->erp->getInventoryForProducts(array_values(array_unique($productLookupKeys)));

        $result              = [];
        $skippedNoWarehouse  = 0;

        foreach ($variantIds as $variantKey) {
            $templateId = $variantToTemplate[$variantKey] ?? null;
            $rootErpId  = ($templateId !== null && $templateId !== '')
                ? $templateId
                : ($this->erp->resolveTemplateIdForVariant($variantKey) ?? $variantKey);

            $row = $this->resolveQuantForErpProduct($quants, $variantKey);
            if ($row === null && (string) $rootErpId !== (string) $variantKey) {
                $row = $this->resolveQuantForErpProduct($quants, $rootErpId);
            }

            if ($row === null && method_exists($this->erp, 'findBestStockBinForProduct')) {
                $productFieldRoot = $this->inventoryProductErpFieldRoot() ?? $this->defaultInventoryProductErpFieldRoot();
                $productRef       = $this->readDocumentErpRoot($variantByKey[$variantKey] ?? [], $productFieldRoot);
                if ($productRef === '') {
                    $productRef = $variantKey;
                }

                $row = $this->erp->findBestStockBinForProduct($productRef);
            }

            if ($row === null) {
                $locationKey = $this->resolveFetchWarehouseLocationKey();
                if ($locationKey === '') {
                    $skippedNoWarehouse++;
                    Log::warning('InventorySyncService: no stock row and no warehouse mapping for variant', [
                        'variant_id'  => $variantKey,
                        'template_id' => $rootErpId,
                    ]);
                    continue;
                }

                $row = $this->buildSyntheticInventoryQuant(
                    $variantByKey[$variantKey] ?? [],
                    $variantKey,
                    $rootErpId,
                    $rootErpId !== null ? ($templateToEcom[$rootErpId] ?? null) : null,
                    $locationKey,
                );
            }

            $row['template_erp_id'] = $rootErpId;
            $row['product_ecom_id'] = $templateToEcom[$rootErpId ?? '']
                ?? $templateToEcom[$variantKey]
                ?? null;

            $variantDoc = $variantByKey[$variantKey] ?? [];
            if (! empty($variantDoc['name'])) {
                $row['erp_product_name'] = (string) $variantDoc['name'];
            }
            $sku = $variantDoc['default_code'] ?? $variantDoc['item_code'] ?? null;
            if ($sku !== null && $sku !== '') {
                $row['erp_product_sku'] = (string) $sku;
            }

            $result[] = $this->enrichInventoryQuantData($row);
        }

        if ($result === [] && $skippedNoWarehouse > 0) {
            $this->lastCollectEmptyReason = 'error:no_warehouse_mapping';
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $quants
     * @param  list<string>  $locationKeys
     * @return list<array<string, mixed>>
     */
    private function filterQuantsByLocation(array $quants, array $locationKeys): array
    {
        if ($locationKeys === []) {
            return $quants;
        }

        return array_values(array_filter($quants, function (array $quant) use ($locationKeys) {
            $loc = $this->quantLocationKey($quant);
            if ($loc === '') {
                return false;
            }

            $locStr = (string) $loc;

            foreach ($locationKeys as $key) {
                $keyStr = (string) $key;
                if ($keyStr === $locStr) {
                    return true;
                }
                if (is_numeric($keyStr) && is_numeric($locStr) && (int) $keyStr === (int) $locStr) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * @param  list<array<string, mixed>>  $quants
     * @param  list<int>  $locationIds
     * @return list<array<string, mixed>>
     */
    private function filterQuantsByOdooLocation(array $quants, array $locationIds): array
    {
        return $this->filterQuantsByLocation(
            $quants,
            array_map('strval', $locationIds)
        );
    }

    /** @param array<string, mixed> $quant */
    public function inventorySyncErpIdFromQuant(array $quant): string
    {
        $templateId = (string) ($quant['template_erp_id'] ?? '');
        if ($templateId !== '' && $templateId !== '0') {
            return $templateId;
        }

        return $this->erp->inventorySyncErpIdFromQuant($quant);
    }

    /** @param array<string, mixed> $quant */
    private function enrichInventoryQuantData(array $quant): array
    {
        $quant = $this->ensureInventoryQuantHasReadableQty($quant);
        $quant = $this->preserveOdooWarehouseIdentityOnQuant($quant);
        $quant = $this->erp->normalizeInventoryQuant($quant);
        $quant = $this->ensureInventoryWarehouseOnQuant($quant);

        if ($this->erp->inventoryProductKeyFromQuant($quant) === '') {
            $productRef = (string) ($quant['template_erp_id'] ?? '');
            if ($productRef !== '') {
                $quant = $this->ensureInventoryProductIdentityOnQuant($quant, $productRef);
            }
        }

        return $quant;
    }

    /**
     * Keep the ERP warehouse key separate from Shopify location ids written after push.
     *
     * @param  array<string, mixed>  $quant
     * @return array<string, mixed>
     */
    private function preserveOdooWarehouseIdentityOnQuant(array $quant): array
    {
        $locKey = $this->quantLocationKey($quant);
        if ($locKey === '' || $this->looksLikeShopifyLocationNumericId($locKey)) {
            return $quant;
        }

        $quant['odoo_location_id'] = $locKey;

        return $quant;
    }

    private function looksLikeShopifyLocationNumericId(string $value): bool
    {
        $value = trim($value);

        return $value !== ''
            && ctype_digit($value)
            && strlen($value) > 8;
    }

    private function shopifyLocationMappedForCurrentPair(string $locationId): bool
    {
        $locationId = trim($locationId);
        if ($locationId === '') {
            return false;
        }

        $candidates = [$locationId, "gid://shopify/Location/{$locationId}"];

        $query = \App\Models\ChannelMapping::query()
            ->where('type', \App\Models\ChannelMapping::TYPE_WAREHOUSE)
            ->where('is_active', true)
            ->whereIn('external_id', $candidates);

        $ctx = app(\App\Services\ConnectorAccountContext::class);
        if ($ctx->ecomAccountId() || $ctx->erpAccountId()) {
            $query->forCurrentAccounts()->preferAccountSpecific();
        }

        return $query->exists();
    }

    /**
     * Odoo 17+ stock.quant reads may omit computed qty columns — backfill from live ERP reads.
     *
     * @param  array<string, mixed>  $quant
     * @return array<string, mixed>
     */
    private function ensureInventoryQuantHasReadableQty(array $quant): array
    {
        if ($this->quantStockSortKey($quant) > 0) {
            return $quant;
        }

        $productRef = $this->erp->inventoryProductKeyFromQuant($quant);
        if ($productRef === '') {
            $productRef = (string) ($quant['template_erp_id'] ?? '');
        }

        if ($productRef === '') {
            return $quant;
        }

        if (method_exists($this->erp, 'findBestStockBinForProduct')) {
            $best = $this->erp->findBestStockBinForProduct($productRef);
            if (is_array($best) && $this->quantStockSortKey($best) > 0) {
                return array_merge($quant, $best);
            }
        }

        if (method_exists($this->erp, 'getProductAvailableQty')) {
            $liveQty = (float) $this->erp->getProductAvailableQty($productRef);
            if ($liveQty > 0) {
                $quant['quantity'] = $liveQty;
            }
        }

        return $quant;
    }

    /**
     * erp_field roots from active inventory configs — used for fetch change detection.
     *
     * @return list<string>
     */
    public function inventoryChangeTrackingErpFieldRoots(string $direction = 'erp_to_ecom'): array
    {
        $configs = $direction === 'erp_to_ecom'
            ? $this->fieldMapping->getInventoryErpToEcomConfigs()
            : $this->fieldMapping->getInventoryEcomToErpConfigs();

        $roots = [];

        foreach ($configs as $config) {
            if (!$config->is_active) {
                continue;
            }

            $root = $this->inventoryConfigErpFieldRoot($config);
            if ($root === '') {
                continue;
            }

            if ($this->isInventoryQuantityConfig($config)
                || $this->isInventoryLocationConfig($config)
                || (($config->field_type ?? '') === 'custom' && $root !== '')) {
                $roots[] = $root;
            }
        }

        return array_values(array_unique($roots));
    }

    /**
     * Populate a quant row from active erp→ecom inventory field configs when no ERP stock row exists.
     *
     * @param  array<string, mixed>  $variant  Normalized ERP product/variant document
     * @return array<string, mixed>
     */
    private function buildSyntheticInventoryQuant(
        array $variant,
        string $variantKey,
        ?string $rootErpId,
        ?string $productEcomId,
        string $locationKey,
    ): array {
        $quant = [
            'template_erp_id' => $rootErpId,
            'product_ecom_id' => $productEcomId,
            '_synthetic'      => true,
            'write_date'      => now()->format('Y-m-d H:i:s'),
        ];

        $productFieldRoot = $this->inventoryProductErpFieldRoot() ?? $this->defaultInventoryProductErpFieldRoot();
        $productRef       = $this->readDocumentErpRoot($variant, $productFieldRoot);
        if ($productRef === '') {
            $productRef = $variantKey;
        }

        $stockQty = 0.0;
        if ($locationKey !== '' && method_exists($this->erp, 'getStockBalance')) {
            $stockQty = $this->fetchErpStockBalance($productRef, $locationKey);
        }

        if ($stockQty <= 0 && method_exists($this->erp, 'getProductAvailableQty')) {
            $stockQty = (float) $this->erp->getProductAvailableQty($productRef);
        }

        foreach ($this->fieldMapping->getInventoryErpToEcomConfigs() as $config) {
            if (!$config->is_active) {
                continue;
            }

            $root = $this->inventoryConfigErpFieldRoot($config);
            if ($root === '') {
                continue;
            }

            if ($this->isInventoryProductIdentityConfig($config)) {
                $quant[$root] = $productRef;
            } elseif ($this->isInventoryLocationConfig($config)) {
                $quant[$root] = $locationKey;
            } elseif ($this->isInventoryQuantityConfig($config)) {
                $quant[$root] = $stockQty;
            }
        }

        $locationRoot = $this->resolveInventoryWarehouseErpFieldRoot() ?? $this->defaultInventoryLocationErpFieldRoot();
        if ($locationKey !== '' && $this->readDocumentErpRoot($quant, $locationRoot) === '') {
            $quant[$locationRoot] = $locationKey;
        }

        return $this->ensureInventoryProductIdentityOnQuant($quant, $productRef);
    }

    private function inventoryConfigErpFieldRoot(ProductFieldConfig $config): string
    {
        return trim(explode('.', (string) ($config->erp_field ?? $config->odoo_field ?? ''))[0]);
    }

    private function inventoryProductErpFieldRoot(): ?string
    {
        $config = $this->fieldMapping->getInventoryErpToEcomConfigs()
            ->first(fn (ProductFieldConfig $c) => $this->isInventoryProductIdentityConfig($c));

        $root = $config ? $this->inventoryConfigErpFieldRoot($config) : '';

        return $root !== '' ? $root : null;
    }

    private function defaultInventoryProductErpFieldRoot(): string
    {
        return $this->erp->defaultInventoryProductErpField();
    }

    private function defaultInventoryLocationErpFieldRoot(): string
    {
        return $this->erp->defaultInventoryLocationErpField();
    }

    /** @param array<string, mixed> $quant */
    private function ensureInventoryProductIdentityOnQuant(array $quant, string $productRef): array
    {
        if ($productRef === '' || $this->erp->inventoryProductKeyFromQuant($quant) !== '') {
            return $quant;
        }

        $root = $this->inventoryProductErpFieldRoot() ?? $this->defaultInventoryProductErpFieldRoot();
        $quant[$root] = $productRef;

        return $quant;
    }

    private function inventoryLocationErpFieldRoot(): ?string
    {
        return $this->resolveInventoryWarehouseErpFieldRoot();
    }

    private function resolveInventoryWarehouseErpFieldRoot(): ?string
    {
        $config = $this->fieldMapping->getInventoryErpToEcomConfigs()
            ->first(fn (ProductFieldConfig $c) => $this->isInventoryLocationConfig($c));

        $root = $config ? $this->inventoryConfigErpFieldRoot($config) : '';
        if ($root !== '') {
            return $root;
        }

        $mapped = $this->fieldMapping->erpFieldForChannelMap(
            'warehouse',
            ['inventory'],
            'default',
            null,
            null,
            'erp_to_ecom',
        );

        return $mapped !== null && $mapped !== '' ? $mapped : null;
    }

    /** @param  array<string, mixed>  $doc */
    private function readDocumentErpRoot(array $doc, ?string $root): string
    {
        if ($root === null || $root === '') {
            return '';
        }

        $value = $doc[$root] ?? null;

        if (is_array($value)) {
            return trim((string) ($value[0] ?? $value[1] ?? ''));
        }

        return trim((string) ($value ?? ''));
    }

    /**
     * Ensure the configured warehouse/location erp_field is populated before mapping.
     *
     * @param  array<string, mixed>  $quant
     * @return array<string, mixed>
     */
    private function ensureInventoryWarehouseOnQuant(array $quant): array
    {
        $locationRoot = $this->resolveInventoryWarehouseErpFieldRoot();
        if ($locationRoot === null) {
            return $quant;
        }

        if ($this->readDocumentErpRoot($quant, $locationRoot) !== '') {
            return $quant;
        }

        $fromKey = $this->quantLocationKey($quant);
        if ($fromKey !== '') {
            $quant[$locationRoot] = $fromKey;

            return $quant;
        }

        return $quant;
    }

    private function fetchErpStockBalance(string $productRef, string $warehouseRef): float
    {
        if (!method_exists($this->erp, 'getStockBalance')) {
            return 0.0;
        }

        return (float) $this->erp->getStockBalance($productRef, $warehouseRef);
    }

    /** Mapped ERP warehouse/location key for manual fetch when no stock row exists yet. */
    private function resolveFetchWarehouseLocationKey(): string
    {
        $mappedWarehouse = $this->channelMappings->defaultWarehouseOdooId();
        if ($mappedWarehouse !== null && $mappedWarehouse !== '' && (string) $mappedWarehouse !== '0') {
            return (string) $mappedWarehouse;
        }

        $shopifyLocationId = $this->channelMappings->defaultShopifyWarehouseLocationId();
        if ($shopifyLocationId !== null && $shopifyLocationId !== '') {
            $fromShopify = $this->channelMappings->odooWarehouse((string) $shopifyLocationId);
            if ($fromShopify !== null && $fromShopify !== '' && (string) $fromShopify !== '0') {
                return (string) $fromShopify;
            }
        }

        $erpDefault = app(\App\Services\MappingDefaultService::class)
            ->erpDefault(\App\Models\ChannelMapping::TYPE_WAREHOUSE);

        return $erpDefault !== null && $erpDefault !== '' ? (string) $erpDefault : '';
    }

    /** @param array<string, mixed> $quant */
    private function quantProductKey(array $quant): string
    {
        return $this->erp->inventoryProductKeyFromQuant($quant);
    }

    /** @param array<string, mixed> $quant */
    private function quantLocationKey(array $quant): string
    {
        return $this->erp->inventoryLocationKeyFromQuant($quant);
    }

    /**
     * Pick the ERP stock row for a product — highest on-hand qty wins (fetch-only, no channel mappings).
     *
     * @param  list<array<string, mixed>>  $quants
     * @return array<string, mixed>|null
     */
    public function resolveQuantForErpProduct(array $quants, int|string $erpProductId): ?array
    {
        $productQuants = collect($quants)->filter(function (array $q) use ($erpProductId) {
            if ((string) $this->quantProductKey($q) === (string) $erpProductId) {
                return true;
            }

            $templateId = $q['template_erp_id'] ?? null;

            return $templateId !== null && (string) $templateId === (string) $erpProductId;
        });

        if ($productQuants->isEmpty()) {
            return null;
        }

        return $productQuants
            ->sortByDesc(fn (array $q) => $this->quantStockSortKey($q))
            ->first();
    }

    /** @param  array<string, mixed>  $quant */
    private function quantStockSortKey(array $quant): float
    {
        foreach (['actual_qty', 'available_quantity', 'inventory_quantity', 'quantity', 'qty'] as $field) {
            if (array_key_exists($field, $quant) && is_numeric($quant[$field])) {
                return (float) $quant[$field];
            }
        }

        return 0.0;
    }

    /**
     * Shopify location for inventory read/write — uses warehouse channel mapping for the Odoo quant.
     */
    public function resolveShopifyLocationForInventory(?array $quant = null): ?string
    {
        $erpLocationKey = null;
        if (is_array($quant)) {
            $erpLocationKey = $this->erp->inventoryLocationKeyFromQuant($quant);
            $erpLocationKey = $erpLocationKey !== '' ? $erpLocationKey : null;
        }

        return $this->channelMappings->defaultShopifyWarehouseLocationId($erpLocationKey);
    }

    /**
     * ERP quant → E-commerce stock level (erp_to_ecom).
     */
    public function syncInventoryToEcom(array $quant, ?SyncMapping $inventoryMapping = null): array
    {
        if ($inventoryMapping !== null) {
            return $this->withMappingAccountContext(
                $inventoryMapping,
                'erp_to_ecom',
                fn () => $this->syncInventoryToEcomWithContext($quant, $inventoryMapping),
            ) ?? [];
        }

        return $this->syncInventoryToEcomWithContext($quant, null);
    }

    private function syncInventoryToEcomWithContext(array $quant, ?SyncMapping $inventoryMapping): array
    {
        $syncErpId = $this->inventorySyncErpIdFromQuant($quant);
        $log = null;

        try {
            if (!$this->isEnabled()) {
                return [];
            }

            $this->requireFieldConfigs('inventory', 'erp_to_ecom');

            if ($syncErpId === '' || $syncErpId === '0') {
                throw new \InvalidArgumentException('Inventory quant missing ERP product reference');
            }

            $productKey = $this->erp->inventoryProductKeyFromQuant($quant);
            $productMapping = $this->resolveProductEcomMapping(
                $productKey !== '' ? $productKey : $syncErpId,
                $quant,
                $inventoryMapping,
            );
            if (!$productMapping?->ecom_id) {
                throw new \RuntimeException("No e-commerce product mapping for ERP product #{$syncErpId}");
            }

            if (empty($quant['product_ecom_id'])) {
                $quant['product_ecom_id'] = $productMapping->ecom_id;
            }

            $quant = $this->ensureInventoryWarehouseOnQuant($quant);

            $payload = $this->universalSync->buildEcomPayloadForEntity('inventory', $quant, 'default', [
                'product_ecom_id' => $quant['product_ecom_id'] ?? $productMapping->ecom_id,
                'erp_product_id'  => $productKey !== '' ? $productKey : $syncErpId,
                'template_erp_id' => $quant['template_erp_id'] ?? $productMapping->erp_id,
            ]);

            if ($payload === []) {
                throw new \RuntimeException(
                    'Inventory push aborted: empty mapped payload. '
                    . 'Add active erp→ecom inventory field configs and re-run Fetch Stock.'
                );
            }

            $payloadForLog = $payload;

            $log = SyncLog::create([
                'direction'       => SyncLog::DIRECTION_ERP_TO_ECOM,
                'entity_type'     => 'inventory',
                'entity_id'       => $syncErpId,
                'action'          => 'update',
                'status'          => SyncLog::STATUS_PROCESSING,
                'request_payload' => json_encode(
                    $payloadForLog,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                ),
            ]);

            $this->ecom->updateInventory($productMapping->ecom_id, 0, null, $payloadForLog);
            $wire = method_exists($this->ecom, 'takeWireLog') ? $this->ecom->takeWireLog() : [];
            $this->persistInventoryWireLog($log, $wire, [
                'driver'  => $this->ecom->driverName(),
                'ecom_id' => $productMapping->ecom_id,
            ], successMessage: 'Inventory pushed via field-config payload', mappedPayload: $payloadForLog);

            $this->persistInventoryPushMetadata($inventoryMapping, $quant, $payloadForLog, $syncErpId);

            $this->markInventorySynced(
                $inventoryMapping,
                $syncErpId,
                null,
                'erp_to_ecom',
                $quant['write_date'] ?? null
            );

            Log::info("InventorySyncService: ERP #{$syncErpId} → ecom #{$productMapping->ecom_id}", [
                'payload' => $payloadForLog,
            ]);

            return ['ecom_id' => $productMapping->ecom_id, 'payload' => $payloadForLog];
        } catch (\Throwable $e) {
            $wire = method_exists($this->ecom, 'takeWireLog') ? $this->ecom->takeWireLog() : [];
            $this->recordInventoryPushFailure(
                $log,
                $syncErpId !== '' ? $syncErpId : null,
                null,
                $inventoryMapping,
                SyncLog::DIRECTION_ERP_TO_ECOM,
                $e,
                $wire,
                'update'
            );
            throw $e;
        }
    }

    /**
     * E-commerce inventory level → ERP stock.quant (ecom_to_erp).
     */
    public function syncInventoryToErp(array $level, ?SyncMapping $inventoryMapping = null): array
    {
        $inventoryItemId = $this->resolveSyncEntityEcomId($level, $inventoryMapping);
        $log = null;
        $erpPayload = null;

        try {
            if (!$this->isEnabled()) {
                return [];
            }

            $configs = $this->requireFieldConfigs('inventory', 'ecom_to_erp');
            $this->assertValidInventoryEcomToErpConfigs($configs);

            $level = $this->prepareLevelForPost($level);

            $erpPayload = $this->universalSync->buildErpPayloadForEntity('inventory', $level, 'default');
            $erpPayload = $this->ensureErpPayloadHasQuantity($erpPayload, $level, $configs);

            $productField = $this->inventoryProductFieldName($configs);
            if (empty($erpPayload[$productField])) {
                throw new \RuntimeException(
                    "Inventory push aborted: {$productField} not in mapped payload. "
                    . 'Enable an inventory ecom → erp field config that maps to product_id (e.g. resolve_product_by_sku).'
                );
            }

            $hasQty = $this->payloadHasMappedQty($erpPayload, $configs, 'ecom_to_erp');

            if (!$hasQty) {
                throw new \RuntimeException(
                    'Inventory push aborted: quantity not in mapped payload. '
                    . 'Enable an inventory ecom → erp field config that maps quantity to the ERP qty field.'
                );
            }

            $odooLocationId = $this->resolveMappedOdooLocationId($erpPayload, $configs, $level);

            if (!$odooLocationId) {
                throw new \RuntimeException(
                    'Inventory push aborted: no Odoo location in mapped payload. '
                    . 'Add an inventory ecom → erp field config with transform channel_map:warehouse on the location field.'
                );
            }

            $locationField = trim($configs->first(fn ($c) => $this->isInventoryLocationConfig($c))?->erp_field ?? 'location_id');
            if ($locationField !== '' && (!array_key_exists($locationField, $erpPayload) || $erpPayload[$locationField] === null || $erpPayload[$locationField] === '' || (string) $erpPayload[$locationField] === '0')) {
                $erpPayload[$locationField] = $this->erp->formatInventoryLocationForWrite($odooLocationId);
            }

            $payloadForLog = $erpPayload;

            $log = SyncLog::create([
                'direction'       => SyncLog::DIRECTION_ECOM_TO_ERP,
                'entity_type'     => 'inventory',
                'entity_id'       => $inventoryItemId ?: (string) ($erpPayload['product_id'] ?? 'unknown'),
                'action'          => 'update_stock',
                'status'          => SyncLog::STATUS_PROCESSING,
                'request_payload' => json_encode(
                    $payloadForLog,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                ),
            ]);

            $this->erp->updateInventoryLevel($erpPayload);
            $wire = method_exists($this->erp, 'takeWireLog') ? $this->erp->takeWireLog() : [];
            $this->persistInventoryWireLog($log, $wire, [
                'driver'     => $this->settings->erpDriver(),
                'product_id' => $erpPayload[$productField],
            ], successMessage: json_encode(['product_id' => $erpPayload[$productField], 'location_id' => $odooLocationId, 'payload' => $erpPayload]), mappedPayload: $payloadForLog);

            $this->markInventorySynced(
                $inventoryMapping,
                null,
                $inventoryItemId ?: null,
                'ecom_to_erp',
                $level['updated_at'] ?? $level['updatedAt'] ?? null
            );

            Log::info("InventorySyncService: ecom inventory → ERP product#{$erpPayload[$productField]}");

            return ['erp_id' => $erpPayload[$productField]];
        } catch (\Throwable $e) {
            $wire = method_exists($this->erp, 'takeWireLog') ? $this->erp->takeWireLog() : [];
            $productField = isset($configs) ? $this->inventoryProductFieldName($configs) : 'product_id';
            $this->recordInventoryPushFailure(
                $log,
                isset($erpPayload[$productField]) ? (string) $erpPayload[$productField] : null,
                $inventoryItemId ?: null,
                $inventoryMapping,
                SyncLog::DIRECTION_ECOM_TO_ERP,
                $e,
                $wire,
                'update_stock'
            );
            throw $e;
        }
    }

    public function syncBatch(array $records, string $direction = 'erp_to_ecom'): array
    {
        $results = [];

        foreach ($records as $record) {
            try {
                $results[] = $direction === 'erp_to_ecom'
                    ? $this->syncInventoryToEcom($record)
                    : $this->syncInventoryToErp($record);
            } catch (\Throwable $e) {
                Log::warning('InventorySyncService: batch item failed', [
                    'error' => $e->getMessage(),
                    'direction' => $direction,
                ]);
            }
        }

        return $results;
    }

    public function getFieldConfigs(string $entityType, string $direction)
    {
        return ProductFieldConfig::query()
            ->where('entity_type', $entityType)
            ->where('ecom_driver', $this->settings->ecomDriver())
            ->where('erp_driver', $this->settings->erpDriver())
            ->where('is_active', true)
            ->when($direction === 'ecom_to_erp', fn ($q) => $q->where(function ($q) {
                $q->where('direction', 'ecom_to_erp')->orWhereNull('direction');
            }))
            ->when($direction === 'erp_to_ecom', fn ($q) => $q->where(function ($q) {
                $q->whereNull('direction')->orWhere('direction', '!=', 'ecom_to_erp');
            }))
            ->ordered()
            ->get();
    }

    /** @return \Illuminate\Support\Collection<int, ProductFieldConfig> */
    private function requireFieldConfigs(string $entityType, string $direction): \Illuminate\Support\Collection
    {
        $configs = $this->getFieldConfigs($entityType, $direction);

        if ($configs->isEmpty()) {
            $arrow = $direction === 'ecom_to_erp' ? 'ecom → erp' : 'erp → ecom';
            throw new \RuntimeException(
                "Inventory push aborted: no active field configs for {$arrow}. "
                . 'Enable inventory rows in Field Configuration for this sync direction.'
            );
        }

        return $configs;
    }

    /**
     * Quantity comes ONLY from mapped payload paths defined in active field configs.
     */
    private function ensureErpPayloadHasQuantity(
        array $erpPayload,
        array $level,
        \Illuminate\Support\Collection $configs
    ): array {
        $source = $this->payloadForFieldConfig($level);

        foreach ($configs as $config) {
            if (!$this->isInventoryQuantityConfig($config)) {
                continue;
            }

            $erpField = trim($config->erp_field ?? '');
            if ($erpField === '') {
                continue;
            }

            if (array_key_exists($erpField, $erpPayload) && is_numeric($erpPayload[$erpField])) {
                continue;
            }

            $ecomPath = trim($config->ecom_field ?? $config->shopify_field ?? '');
            $raw      = $ecomPath !== ''
                ? $this->fieldMapping->readEcomFieldValue($source, $source, $ecomPath)
                : null;

            $erpPayload[$erpField] = ($raw !== null && $raw !== '' && is_numeric($raw))
                ? (int) $raw
                : 0;
        }

        return $erpPayload;
    }

    /**
     * Quantity comes ONLY from mapped payload paths defined in active field configs.
     */
    private function resolveMappedQty(array $payload, \Illuminate\Support\Collection $configs, string $direction): int
    {
        foreach ($configs as $config) {
            if (!$this->isInventoryQuantityConfig($config)) {
                continue;
            }

            $path = $this->inventoryPayloadPath($config, $direction);
            if ($path === '') {
                continue;
            }

            if (array_key_exists($path, $payload) && is_numeric($payload[$path])) {
                return (int) $payload[$path];
            }

            $value = $this->fields->get($payload, $path);
            if ($value !== null && $value !== '' && is_numeric($value)) {
                return (int) $value;
            }
        }

        $mappedPaths = $configs
            ->filter(fn ($c) => $this->isInventoryQuantityConfig($c))
            ->map(fn ($c) => $this->inventoryPayloadPath($c, $direction))
            ->filter()
            ->values()
            ->all();

        throw new \RuntimeException(
            'Inventory push aborted: quantity not resolved from field config. '
            . 'Mapped qty path(s) missing or empty in payload: '
            . implode(', ', $mappedPaths ?: ['none'])
            . '. Re-run Fetch Stock after verifying the Odoo source field on each mapping.'
        );
    }

    private function payloadHasMappedQty(array $payload, \Illuminate\Support\Collection $configs, string $direction): bool
    {
        try {
            $this->resolveMappedQty($payload, $configs, $direction);
            return true;
        } catch (\RuntimeException) {
            return false;
        }
    }

    private function isInventoryWireOnlyConfig(ProductFieldConfig $config): bool
    {
        return $config->field_type === 'custom' && empty(trim($config->erp_field ?? ''));
    }

    private function isInventoryLocationConfig(ProductFieldConfig $config): bool
    {
        $transform = strtolower(FieldMappingService::effectiveSystemTransform($config->transform, null) ?? '');
        if ($transform === 'channel_map:warehouse' || str_starts_with($transform, 'channel_map:warehouse')) {
            return true;
        }

        $erpField = strtolower(trim($config->erp_field ?? ''));
        $ecomField = strtolower(trim($config->ecom_field ?? $config->shopify_field ?? ''));

        return FieldMappingService::isInventoryLocationErpField($erpField)
            && (str_contains($ecomField, 'location') || str_contains($transform, 'channel_map'));
    }

    private function isInventoryProductIdentityConfig(ProductFieldConfig $config): bool
    {
        $erpField = strtolower(trim($config->erp_field ?? ''));

        if (in_array($erpField, ['product_id', 'id', 'item_code'], true)) {
            return true;
        }

        $transform = strtolower(FieldMappingService::effectiveSystemTransform($config->transform, null) ?? '');

        return in_array($transform, ['resolve_product_by_sku', 'resolve_product_by_reference'], true);
    }

    private function isInventoryQuantityConfig(ProductFieldConfig $config): bool
    {
        if ($this->isInventoryLocationConfig($config)
            || $this->isInventoryWireOnlyConfig($config)
            || $this->isInventoryProductIdentityConfig($config)) {
            return false;
        }

        return FieldMappingService::isInventoryQuantityErpField(trim($config->erp_field ?? ''));
    }

    /**
     * Inventory erp_field names label mapped-payload slots — they are not arbitrary Odoo column names.
     * Odoo stock.quant writes always use inventory_quantity internally.
     */
    private function assertValidInventoryEcomToErpConfigs(\Illuminate\Support\Collection $configs): void
    {
        foreach ($configs as $config) {
            $erpField = trim($config->erp_field ?? '');
            if ($erpField === '') {
                continue;
            }

            if ($this->isInventoryProductIdentityConfig($config)) {
                if (!FieldMappingService::isInventoryProductErpField($erpField)) {
                    throw new \RuntimeException(
                        "Inventory SKU mapping must use erp_field product_id (got \"{$erpField}\")."
                    );
                }
                continue;
            }

            if ($this->isInventoryLocationConfig($config)) {
                if (!FieldMappingService::isInventoryLocationErpField($erpField)) {
                    throw new \RuntimeException(
                        "Inventory warehouse mapping must use erp_field location_id or warehouse (got \"{$erpField}\")."
                    );
                }
                continue;
            }

            if ($this->isInventoryWireOnlyConfig($config)) {
                continue;
            }

            if (!FieldMappingService::isInventoryQuantityErpField($erpField)) {
                throw new \RuntimeException(
                    "Inventory quantity mapping must use erp_field quantity (got \"{$erpField}\"). "
                    . 'This names the qty slot in the mapped payload; Odoo is updated via inventory_quantity.'
                );
            }
        }

        if (!$configs->contains(fn ($c) => $this->isInventoryQuantityConfig($c))) {
            throw new \RuntimeException(
                'Inventory push requires an active quantity mapping with erp_field quantity '
                . '(e.g. inventoryLevel.quantities.0.quantity → quantity).'
            );
        }
    }

    private function inventoryProductFieldName(\Illuminate\Support\Collection $configs): string
    {
        $config = $configs->first(fn ($c) => $this->isInventoryProductIdentityConfig($c));

        return trim($config?->erp_field ?? '') ?: 'product_id';
    }

    private function inventoryPayloadPath(ProductFieldConfig $config, string $direction): string
    {
        if ($direction === 'erp_to_ecom') {
            return $this->fieldMapping->resolveConfigWritePath($config);
        }

        return trim($config->erp_field ?? '');
    }

    private function isStorableFetchValue(mixed $value): bool
    {
        if ($value === 0 || $value === 0.0 || $value === '0') {
            return true;
        }

        if ($value === null || $value === '' || $value === false) {
            return false;
        }

        if (is_array($value)) {
            return $value !== [];
        }

        return true;
    }

    private function normalizeFetchScalar(mixed $value): mixed
    {
        if (is_string($value) && str_starts_with($value, 'gid://')) {
            return (string) last(explode('/', $value));
        }

        return $value;
    }

    private function resolveProductEcomMapping(
        string $erpProductId,
        ?array $quant = null,
        ?SyncMapping $inventoryMapping = null,
    ): ?SyncMapping {
        $erpAccountId  = $inventoryMapping?->erp_account_id;
        $ecomAccountId = $inventoryMapping?->ecom_account_id;
        $ecomProductId = trim((string) ($quant['product_ecom_id'] ?? ''));

        $erpCandidates = array_values(array_unique(array_filter([
            $erpProductId,
            (string) ($quant['template_erp_id'] ?? ''),
            $this->erp->inventoryProductKeyFromQuant($quant ?? []),
        ], fn ($id) => $id !== '' && $id !== '0')));

        foreach ($erpCandidates as $candidate) {
            $templateId = $this->erp->resolveTemplateIdForVariant($candidate);
            if ($templateId !== null && $templateId !== '' && (string) $templateId !== $candidate) {
                $erpCandidates[] = (string) $templateId;
            }
        }
        $erpCandidates = array_values(array_unique($erpCandidates));

        $scoped = $this->mappings->findProductForAccountPair(
            $ecomProductId !== '' ? $ecomProductId : null,
            $erpCandidates,
            $erpAccountId ? (int) $erpAccountId : null,
            $ecomAccountId ? (int) $ecomAccountId : null,
        );

        if ($scoped !== null) {
            return $scoped;
        }

        // Legacy single-account rows without account ids on product mappings.
        if ($ecomProductId !== '') {
            return SyncMapping::query()
                ->where('entity_type', 'product')
                ->where('ecom_id', $ecomProductId)
                ->orderByDesc('last_synced_at')
                ->first();
        }

        return SyncMapping::query()
            ->where('entity_type', 'product')
            ->whereIn('erp_id', $erpCandidates)
            ->orderByDesc('last_synced_at')
            ->first();
    }

    /**
     * Resolve Shopify location ID from mapped payload (field config + channel_map:warehouse transform).
     */
    private function resolveMappedLocationId(
        array $payload,
        \Illuminate\Support\Collection $configs,
        array $quant
    ): ?string {
        foreach ($configs as $config) {
            if (!$this->isInventoryLocationConfig($config)) {
                continue;
            }

            $path = $this->inventoryPayloadPath($config, 'erp_to_ecom');
            if ($path !== '') {
                $value = $this->fields->get($payload, $path);
                if ($value !== null && $value !== '' && !is_array($value)) {
                    $strVal = (string) $value;
                    if ($strVal !== '' && $strVal !== '0') {
                        return $strVal;
                    }
                }
            }

            if ($config->field_type === 'custom' && $config->default_value) {
                return (string) $config->default_value;
            }
        }

        $odooLocationId = $this->extractOdooLocationId($quant, $payload);

        if ($odooLocationId !== null) {
            throw new \RuntimeException(
                "Inventory push aborted: no warehouse mapping for Odoo location #{$odooLocationId}. "
                . 'Add Channel Mapping → Warehouse and enable channel_map:warehouse on the location field config.'
            );
        }

        return null;
    }

    private function extractOdooLocationId(array $quant, array $payload): ?string
    {
        foreach ($this->fieldMapping->getInventoryErpToEcomConfigs() as $config) {
            if (!$this->isInventoryLocationConfig($config)) {
                continue;
            }

            $path = trim($config->erp_field ?? '');
            if ($path === '') {
                continue;
            }

            foreach ([$payload, $quant] as $source) {
                $value = $this->fields->get($source, $path);

                if ($value === null || $value === '') {
                    continue;
                }

                if (is_array($value)) {
                    $id = $value[0] ?? null;
                    if ($id !== null && $id !== '' && (string) $id !== '0') {
                        return (string) $id;
                    }

                    continue;
                }

                $strVal = (string) $value;
                if ($strVal !== '' && $strVal !== '0') {
                    return $strVal;
                }
            }
        }

        return null;
    }

    /**
     * Extract Shopify location ID from stored fetch payload at the warehouse config ecom_field path.
     */
    private function extractShopifyLocationFromStoredLevel(array $level): ?string
    {
        $level = $this->fieldMapping->enrichEcomPayloadForMapping($level);

        foreach ($this->fieldMapping->getInventoryEcomToErpConfigs() as $config) {
            if (!$this->isInventoryLocationConfig($config)) {
                continue;
            }

            $path = trim($config->ecom_field ?? $config->shopify_field ?? '');
            if ($path === '') {
                continue;
            }

            $value = $this->fields->get($level, $path);
            if ($value === null || $value === '' || is_array($value)) {
                continue;
            }

            $strVal = (string) $this->normalizeFetchScalar($value);

            if ($strVal !== '' && $strVal !== '0') {
                return $strVal;
            }
        }

        return null;
    }

    /**
     * Resolve Odoo location ID from mapped payload (field config + channel_map:warehouse transform).
     */
    private function resolveMappedOdooLocationId(
        array $payload,
        \Illuminate\Support\Collection $configs,
        array $level
    ): ?string {
        foreach ($configs as $config) {
            if (!$this->isInventoryLocationConfig($config)) {
                continue;
            }

            $key = $config->erp_field;
            if ($key && array_key_exists($key, $payload)) {
                $value = $payload[$key];
                if (is_array($value)) {
                    $id = $value[0] ?? null;
                    if ($id !== null && $id !== '' && (string) $id !== '0') {
                        return (string) $id;
                    }

                    continue;
                }

                if ($value !== null && $value !== '' && (string) $value !== '0') {
                    return (string) $value;
                }
            }

            if ($config->field_type === 'custom' && $config->default_value) {
                return (string) $config->default_value;
            }
        }

        $warehouseConfig = $configs->first(fn ($c) => $this->isInventoryLocationConfig($c))
            ?? $this->fieldMapping->getInventoryEcomToErpConfigs()->first(fn ($c) => $this->isInventoryLocationConfig($c));
        $ecomPath          = trim($warehouseConfig?->ecom_field ?? $warehouseConfig?->shopify_field ?? '');
        $shopifyLocationId = $this->extractShopifyLocationFromStoredLevel($level);

        if ($shopifyLocationId !== null) {
            $odooId = $this->channelMappings->resolveWarehouseOdooIdForShopifyLocation($shopifyLocationId)
                ?? $this->channelMappings->odooWarehouse($shopifyLocationId, null);

            if ($odooId !== null && $odooId !== '' && (string) $odooId !== '0') {
                return (string) $odooId;
            }

            $diagnostic = $this->channelMappings->warehouseLookupDiagnostic($shopifyLocationId);
            $pathHint   = $ecomPath !== '' ? "ecom_field \"{$ecomPath}\"" : 'the warehouse location ecom_field';

            throw new \RuntimeException(
                "Inventory push aborted: no warehouse mapping for Shopify location #{$shopifyLocationId}. "
                . "{$diagnostic} Add Mappings → Warehouse with external id {$shopifyLocationId} "
                . "(or gid://shopify/Location/{$shopifyLocationId}) → Odoo stock.location id, "
                . "and set inventory {$pathHint} transform to channel_map:warehouse."
            );
        }

        return null;
    }

    /** @param array<int, array<string, mixed>> $wire */
    private function recordInventoryPushFailure(
        ?SyncLog $log,
        ?string $erpId,
        ?string $ecomId,
        ?SyncMapping $mapping,
        string $direction,
        \Throwable $e,
        array $wire = [],
        string $action = 'update'
    ): void {
        if (!$log) {
            SyncLog::create([
                'direction'       => $direction,
                'entity_type'     => 'inventory',
                'entity_id'       => $erpId ?? $ecomId ?? 'unknown',
                'action'          => $action,
                'status'          => SyncLog::STATUS_FAILED,
                'error_message'   => $e->getMessage(),
                'request_payload' => json_encode([
                    'error' => $e->getMessage(),
                    'phase' => 'pre_push',
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
                'synced_at'       => now(),
            ]);
        } else {
            $log->markFailed($e->getMessage());
            if ($wire !== []) {
                $driver = $direction === SyncLog::DIRECTION_ERP_TO_ECOM
                    ? $this->ecom->driverName()
                    : $this->settings->erpDriver();

                $this->persistInventoryWireLog($log, $wire, [
                    'driver' => $driver,
                    'error'  => $e->getMessage(),
                ], failed: true, mappedPayload: $this->extractMappedPayloadFromLog($log));
            }
        }

        $this->markInventoryFailed($mapping, $erpId, $ecomId, $e->getMessage());
    }

    /** @param array<int, array<string, mixed>> $wire */
    private function persistInventoryWireLog(
        SyncLog $log,
        array $wire,
        array $meta,
        ?string $successMessage = null,
        bool $failed = false,
        ?array $mappedPayload = null,
    ): void {
        $mappedPayload ??= $this->extractMappedPayloadFromLog($log);

        if ($wire === []) {
            if ($mappedPayload !== null) {
                $log->update([
                    'request_payload' => json_encode(
                        $mappedPayload,
                        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    ),
                ]);
            }
            if ($successMessage !== null && !$failed) {
                $log->markSuccess($successMessage);
            }
            return;
        }

        $apiCalls = array_map(fn ($w) => [
            'action'    => $w['action'] ?? null,
            'query'     => $w['query'] ?? null,
            'variables' => $w['variables'] ?? null,
            'endpoint'  => $w['endpoint'] ?? null,
            'model'     => $w['model'] ?? null,
            'method'    => $w['method'] ?? null,
            'args'      => $w['args'] ?? null,
            'kwargs'    => $w['kwargs'] ?? null,
            'response'  => $w['response'] ?? $w['result'] ?? null,
        ], $wire);

        $responses = array_map(fn ($w) => [
            'action'   => $w['action'] ?? ($w['model'] ?? null),
            'response' => $w['response'] ?? $w['result'] ?? null,
        ], $wire);

        $log->update([
            'status'           => $failed ? SyncLog::STATUS_FAILED : SyncLog::STATUS_SUCCESS,
            'request_payload'  => json_encode(
                array_filter([
                    'mapped_payload' => $mappedPayload,
                    'wire_input'     => $this->extractWireInputFromApiCalls($apiCalls),
                    'api_calls'      => $apiCalls,
                ], fn ($v) => $v !== null && $v !== []),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            'response_payload' => json_encode(
                array_merge($meta, [
                    'mutations'  => $responses,
                    'api_calls'  => $apiCalls,
                ]),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            'synced_at'        => $failed ? $log->synced_at : now(),
            'error_message'    => $failed ? ($meta['error'] ?? $log->error_message) : null,
        ]);
    }

    /** @param array<int, array<string, mixed>> $apiCalls */
    private function extractWireInputFromApiCalls(array $apiCalls): ?array
    {
        foreach (array_reverse($apiCalls) as $call) {
            if (!empty($call['wire_input']) && is_array($call['wire_input'])) {
                return $call['wire_input'];
            }
        }

        return null;
    }

    private function extractMappedPayloadFromLog(SyncLog $log): ?array
    {
        $existing = json_decode($log->request_payload ?? '', true);
        if (!is_array($existing)) {
            return null;
        }

        if (isset($existing['mapped_payload']) && is_array($existing['mapped_payload'])) {
            return $existing['mapped_payload'];
        }

        if ($this->looksLikeInventoryWireLog($existing)) {
            return null;
        }

        return $existing;
    }

    private function looksLikeInventoryWireLog(array $payload): bool
    {
        if ($payload === []) {
            return false;
        }

        $first = $payload[array_key_first($payload)] ?? null;

        return is_array($first)
            && (isset($first['query']) || isset($first['model']) || isset($first['action']));
    }

    private function markInventorySynced(
        ?SyncMapping $mapping,
        ?string $erpId,
        ?string $ecomId,
        string $direction,
        ?string $updatedAt = null
    ): void {
        if ($mapping) {
            SyncEntityState::markSynced('inventory', $this->inventoryKeysFromMapping($mapping), $updatedAt);
            return;
        }

        $keys = array_filter([
            'erp_id'      => $erpId,
            'ecom_id'     => $ecomId,
            'erp_driver'  => $direction === 'erp_to_ecom' ? $this->settings->erpDriver() : null,
            'ecom_driver' => $direction === 'ecom_to_erp' ? $this->settings->ecomDriver() : null,
        ]);

        if (count($keys) >= 2) {
            SyncEntityState::markSynced('inventory', $keys, $updatedAt);
        }
    }

    private function markInventoryFailed(?SyncMapping $mapping, ?string $erpId, ?string $ecomId, ?string $message = null): void
    {
        $truncated = SyncEntityState::truncateMessage(
            SyncEntityState::prefixAccountMessage(
                is_string($message) ? (\App\Services\Sync\SyncErrorFormatter::short($message) ?? $message) : null
            )
        );

        if ($mapping) {
            $mapping->update([
                'ecom_status'  => SyncEntityState::STATUS_FAILED,
                'sync_message' => $truncated,
            ]);

            return;
        }

        $keys = array_filter([
            'erp_id'      => $erpId,
            'ecom_id'     => $ecomId,
            'erp_driver'  => $erpId ? $this->settings->erpDriver() : null,
            'ecom_driver' => $ecomId ? $this->settings->ecomDriver() : null,
        ]);

        if ($keys === []) {
            return;
        }

        $row = SyncMapping::findForErpFetch('inventory', $keys)
            ?? SyncMapping::findForAccountStrict('inventory', $keys);

        if ($row) {
            $row->update([
                'ecom_status'  => SyncEntityState::STATUS_FAILED,
                'sync_message' => $truncated,
            ]);

            return;
        }

        SyncEntityState::markFailed('inventory', $keys, $message);
    }

    /** @return array<string, string> */
    private function inventoryKeysFromMapping(SyncMapping $mapping): array
    {
        return array_filter([
            'erp_id'      => $mapping->erp_id,
            'ecom_id'     => $mapping->ecom_id,
            'erp_driver'  => $mapping->erp_driver,
            'ecom_driver' => $mapping->ecom_driver,
        ]);
    }

    /**
     * Keep stored ERP quant metadata aligned with the Shopify location that was actually pushed.
     *
     * @param  array<string, mixed>  $quant
     * @param  array<string, mixed>  $payload
     */
    private function persistInventoryPushMetadata(
        ?SyncMapping $mapping,
        array $quant,
        array $payload,
        string $erpProductId
    ): void {
        $shopifyLocationId = $this->extractShopifyLocationFromPayload($payload);
        if ($shopifyLocationId === null) {
            return;
        }

        $stored = $quant;
        $stored['shopify_location_id'] = $shopifyLocationId;

        if (!$mapping) {
            return;
        }

        $label = \App\Models\ChannelMapping::ofType(\App\Models\ChannelMapping::TYPE_WAREHOUSE)
            ->forChannel($this->settings->ecomDriver())
            ->active()
            ->when($mapping->ecom_account_id, fn ($q) => $q->where('ecom_account_id', $mapping->ecom_account_id))
            ->where(function ($q) use ($shopifyLocationId) {
                $q->where('external_id', $shopifyLocationId)
                    ->orWhere('external_id', "gid://shopify/Location/{$shopifyLocationId}");
            })
            ->value('external_label');

        if ($label) {
            $stored['shopify_location_label'] = $label;
        }

        $mapping->storePayload($stored);
    }

    /** @param  array<string, mixed>  $payload */
    private function extractShopifyLocationFromPayload(array $payload): ?string
    {
        foreach ($this->fieldMapping->getInventoryErpToEcomConfigs() as $config) {
            if (!$this->isInventoryLocationConfig($config)) {
                continue;
            }

            $path = trim($config->ecom_field ?? $config->shopify_field ?? '');
            if ($path === '') {
                continue;
            }

            $value = $this->fields->get($payload, $path);
            if ($value === null || $value === '' || is_array($value)) {
                continue;
            }

            $str = (string) $value;

            return str_starts_with($str, 'gid://')
                ? (string) last(explode('/', $str))
                : $str;
        }

        return null;
    }
}
