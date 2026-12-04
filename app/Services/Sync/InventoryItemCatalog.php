<?php

namespace App\Services\Sync;

/**
 * Resolve Shopify variant → inventory item IDs from cached/live product payloads.
 */
final class InventoryItemCatalog
{
    /**
     * @return array{0: list<string>, 1: array<string, array{ecom_id: string, sku: string|null}>}
     */
    public static function collectForDriver(string $driver, ?\App\Services\Ecom\EcomInterface $ecom = null): array
    {
        $inventoryItemIds = [];
        $itemToProduct    = [];

        $ecomAccountId = app(\App\Services\ConnectorAccountContext::class)->ecomAccountId();

        $productMappings = \App\Models\SyncMapping::query()
            ->where('entity_type', 'product')
            ->where('ecom_driver', $driver)
            ->whereNotNull('ecom_id')
            ->when($ecomAccountId, fn ($q) => $q->where('ecom_account_id', $ecomAccountId))
            ->get();

        $scopedProductIds = $productMappings->pluck('ecom_id')
            ->map(fn ($id) => (string) $id)
            ->filter(fn ($id) => $id !== '')
            ->unique()
            ->values()
            ->all();

        $cacheQuery = \App\Models\ProductCache::query()
            ->where(function ($q) {
                $q->whereNotNull('ecom_product_id')
                    ->orWhereNotNull('shopify_product_id');
            });

        if ($scopedProductIds !== []) {
            $cacheQuery->where(function ($q) use ($scopedProductIds) {
                $q->whereIn('ecom_product_id', $scopedProductIds)
                    ->orWhereIn('shopify_product_id', $scopedProductIds);
            });
        } elseif ($ecomAccountId) {
            $cacheQuery->whereRaw('1 = 0');
        }

        foreach ($cacheQuery->get() as $cache) {
            $ecomId = (string) ($cache->ecom_product_id ?? $cache->shopify_product_id ?? '');
            if ($ecomId === '') {
                continue;
            }

            self::mergeVariantsFromPayload(
                $cache->readCache(),
                $ecomId,
                $inventoryItemIds,
                $itemToProduct
            );
        }

        foreach ($productMappings as $mapping) {
            $ecomId  = (string) $mapping->ecom_id;
            $payload = $mapping->payload();

            if (!$payload) {
                $cache = \App\Models\ProductCache::query()
                    ->where(function ($q) use ($ecomId) {
                        $q->where('ecom_product_id', $ecomId)
                            ->orWhere('shopify_product_id', $ecomId);
                    })
                    ->first();
                $payload = $cache !== null ? $cache->readCache() : null;
            }

            self::mergeVariantsFromPayload($payload, $ecomId, $inventoryItemIds, $itemToProduct);
        }

        if ($inventoryItemIds === [] && $ecom !== null && $productMappings->isNotEmpty()) {
            foreach ($productMappings as $mapping) {
                $ecomId  = (string) $mapping->ecom_id;
                $product = $ecom->getProduct($ecomId);

                if ($product) {
                    self::mergeVariantsFromPayload($product, $ecomId, $inventoryItemIds, $itemToProduct);
                }
            }
        }

        return [$inventoryItemIds, $itemToProduct];
    }

    /**
     * Inventory item ids for all configured store×ERP pairs (multi-store listing filter).
     *
     * @return list<string>
     */
    public static function collectItemIdsForConfiguredStores(string $driver, string $direction = 'ecom_to_erp'): array
    {
        $ctx    = app(\App\Services\ConnectorAccountContext::class);
        $stores = $ctx->configuredEntityPairs('inventory', $direction);

        if ($stores->isEmpty()) {
            $stores = $ctx->configuredEntityPairs('product', $direction);
        }

        $ids = [];

        foreach ($stores->pluck('ecom_account_id')->unique() as $ecomAccountId) {
            $account = \App\Models\EcomAccount::find($ecomAccountId);
            if (!$account) {
                continue;
            }

            $ctx->setEcomAccount($account);
            $ctx->setErpAccount(null);

            try {
                [$itemIds] = self::collectForDriver($driver);
                array_push($ids, ...$itemIds);
            } finally {
                $ctx->clear();
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return array{ecom_id: string, sku: string|null}|null */
    public static function productForInventoryItem(string $inventoryItemId, string $driver): ?array
    {
        [, $itemToProduct] = self::collectForDriver($driver);

        return $itemToProduct[$inventoryItemId] ?? null;
    }

    public static function variantInventoryItemId(array $variant): ?string
    {
        $raw = $variant['inventory_item_id']
            ?? $variant['inventoryItemId']
            ?? null;

        if (($raw === null || $raw === '') && isset($variant['inventoryItem']) && is_array($variant['inventoryItem'])) {
            $raw = $variant['inventoryItem']['id'] ?? null;
        }

        if ($raw === null || $raw === '') {
            return null;
        }

        return (string) $raw;
    }

    /**
     * @param  list<string>  $inventoryItemIds
     * @param  array<string, array{ecom_id: string, sku: string|null}>  $itemToProduct
     */
    public static function mergeVariantsFromPayload(
        ?array $meta,
        string $ecomProductId,
        array &$inventoryItemIds,
        array &$itemToProduct
    ): void {
        if (!$meta) {
            return;
        }

        $product  = $meta['product'] ?? $meta;
        $variants = $product['variants'] ?? $meta['variants'] ?? [];

        if (!is_array($variants)) {
            return;
        }

        foreach ($variants as $variant) {
            if (!is_array($variant)) {
                continue;
            }

            $itemId = self::variantInventoryItemId($variant);
            if ($itemId === null) {
                continue;
            }
  
            $inventoryItemIds[] = $itemId;
            $itemToProduct[$itemId] = [
                'ecom_id' => $ecomProductId,
                'sku'     => $variant['sku'] ?? null,
            ];
        }
    }
}
