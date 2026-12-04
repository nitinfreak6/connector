<?php

namespace App\Services;

use App\Models\SyncMapping;
use Illuminate\Support\Facades\DB;

class MappingService
{
    // ── ERP lookups ──────────────────────────────────────────────────────

    public function findByErpId(string $entityType, string $erpId): ?SyncMapping
    {
        return SyncMapping::resolveEntityRow($entityType, $erpId, null, null, null, 'erp_id');
    }

    /**
     * Product mapping for inventory push — scoped to store×ERP pair when account ids are known.
     *
     * @param  list<string>  $erpIds
     */
    public function findProductForAccountPair(
        ?string $ecomProductId,
        array $erpIds,
        ?int $erpAccountId = null,
        ?int $ecomAccountId = null,
    ): ?SyncMapping {
        $ctx = app(\App\Services\ConnectorAccountContext::class);
        $erpAccountId  = $erpAccountId ?? $ctx->erpAccountId();
        $ecomAccountId = $ecomAccountId ?? $ctx->ecomAccountId();

        $query = SyncMapping::query()->where('entity_type', 'product');

        $ecomProductId = trim((string) ($ecomProductId ?? ''));
        if ($ecomProductId !== '') {
            $query->where('ecom_id', $ecomProductId);
        } else {
            $erpIds = array_values(array_unique(array_filter(array_map(
                fn ($id) => trim((string) $id),
                $erpIds,
            ), fn ($id) => $id !== '' && $id !== '0')));

            if ($erpIds === []) {
                return null;
            }

            $query->where(function ($q) use ($erpIds) {
                foreach ($erpIds as $erpId) {
                    $q->orWhere('erp_id', $erpId);
                }
            });
        }

        if ($erpAccountId) {
            $query->where('erp_account_id', $erpAccountId);
        }
        if ($ecomAccountId) {
            $query->where('ecom_account_id', $ecomAccountId);
        }

        return $query->orderByDesc('last_synced_at')->first();
    }

    /** @deprecated Use findByErpId() */
    public function findByOdooId(string $entityType, string $odooId): ?SyncMapping
    {
        return $this->findByErpId($entityType, $odooId);
    }

    public function findByErpReference(string $entityType, string $reference): ?SyncMapping
    {
        return SyncMapping::where('entity_type', $entityType)
            ->where('erp_reference', $reference)
            ->first();
    }

    /** @deprecated Use findByErpReference() */
    public function findByOdooReference(string $entityType, string $reference): ?SyncMapping
    {
        return $this->findByErpReference($entityType, $reference);
    }

    // ── E-commerce lookups ───────────────────────────────────────────────

    public function findByEcomId(string $entityType, string $ecomId, ?string $ecomDriver = null): ?SyncMapping
    {
        $row = SyncMapping::resolveEntityRow($entityType, $ecomId, null, null, null, 'ecom_id');

        if (!$row || !$ecomDriver) {
            return $row;
        }

        return ($row->ecom_driver ?? '') === $ecomDriver ? $row : null;
    }

    /** @deprecated Use findByEcomId() */
    public function findByShopifyId(string $entityType, string $shopifyId): ?SyncMapping
    {
        return $this->findByEcomId($entityType, $shopifyId, 'shopify');
    }

    // ── Create/Update ────────────────────────────────────────────────────

    /**
     * Create or update a mapping record.
     * 
     * @param string $entityType Entity type (product, order, customer, etc.)
     * @param string $erpId ERP system's ID
     * @param string $ecomId E-commerce platform's ID
     * @param array $extra Additional fields (ecom_driver, last_sync_direction, etc.)
     */
    public function upsert(
        string $entityType,
        string $erpId,
        string $ecomId,
        array $extra = []
    ): SyncMapping {
        // Set ecom_driver from SettingsService if not provided
        if (!isset($extra['ecom_driver'])) {
            $extra['ecom_driver'] = app(\App\Services\SettingsService::class)->ecomDriver();
        }

        return SyncMapping::updateOrCreate(
            [
                'entity_type' => $entityType,
                'ecom_driver' => $extra['ecom_driver'],
                'erp_id' => $erpId
            ],
            array_merge([
                'ecom_id' => $ecomId,
                'last_synced_at' => now(),
            ], $extra)
        );
    }

    public function touchSyncTime(SyncMapping $mapping): void
    {
        $mapping->update(['last_synced_at' => now()]);
    }

    // ── Bulk operations ──────────────────────────────────────────────────

    /**
     * Resolve multiple ERP IDs to Ecom IDs in one query.
     * Returns [erp_id => ecom_id]
     */
    public function bulkResolveErpToEcom(string $entityType, array $erpIds, ?string $ecomDriver = null): array
    {
        $query = SyncMapping::where('entity_type', $entityType)
            ->whereIn('erp_id', $erpIds);
        
        if ($ecomDriver) {
            $query->where('ecom_driver', $ecomDriver);
        }
        
        return $query->pluck('ecom_id', 'erp_id')->toArray();
    }

    /** @deprecated Use bulkResolveErpToEcom() */
    public function bulkResolveOdooToShopify(string $entityType, array $odooIds): array
    {
        return $this->bulkResolveErpToEcom($entityType, $odooIds, 'shopify');
    }

    /**
     * Resolve multiple Ecom IDs to ERP IDs in one query.
     * Returns [ecom_id => erp_id]
     */
    public function bulkResolveEcomToErp(string $entityType, array $ecomIds, ?string $ecomDriver = null): array
    {
        $query = SyncMapping::where('entity_type', $entityType)
            ->whereIn('ecom_id', $ecomIds);
        
        if ($ecomDriver) {
            $query->where('ecom_driver', $ecomDriver);
        }
        
        return $query->pluck('erp_id', 'ecom_id')->toArray();
    }
}