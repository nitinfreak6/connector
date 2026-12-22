<?php

namespace App\Services\Sync;

use App\Models\SyncMapping;
use App\Services\ConnectorAccountContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Field-config store×ERP scoping shared by products, inventory, customers, orders.
 * All routing comes from product_field_configs — no fixed account counts.
 */
final class EntityPairScope
{
    /** @param  Builder<SyncMapping>  $query */
    public static function applyListingFilter(Builder $query, string $entityType, string $direction): void
    {
        $ctx        = app(ConnectorAccountContext::class);
        $validPairs = $ctx->configuredEntityPairs($entityType, $direction);

        if ($validPairs->isEmpty() && $entityType === 'inventory') {
            $validPairs = $ctx->configuredEntityPairs('product', $direction);
        }

        if ($validPairs->isEmpty()) {
            return;
        }

        $isEcomToErp = in_array($direction, ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo'], true);

        $query->where(function ($q) use ($validPairs, $isEcomToErp) {
            foreach ($validPairs as $pair) {
                $q->orWhere(function ($inner) use ($pair) {
                    $inner->where('sync_mappings.ecom_account_id', $pair->ecom_account_id)
                        ->where('sync_mappings.erp_account_id', $pair->erp_account_id);
                });
            }

            // E-com fetch rows are store-scoped (erp_account_id null until first push).
            if ($isEcomToErp) {
                foreach ($validPairs->pluck('ecom_account_id')->unique() as $ecomId) {
                    $q->orWhere(function ($inner) use ($ecomId) {
                        $inner->where('sync_mappings.ecom_account_id', $ecomId)
                            ->whereNull('sync_mappings.erp_account_id');
                    });
                }
            } else {
                foreach ($validPairs->pluck('erp_account_id')->unique() as $erpId) {
                    $q->orWhere(function ($inner) use ($erpId) {
                        $inner->where('sync_mappings.erp_account_id', $erpId)
                            ->whereNull('sync_mappings.ecom_account_id');
                    });
                }
            }
        });

        if ($isEcomToErp) {
            // Prefer pair-scoped rows; hide store-fetch rows only when a valid pair row exists.
            $query->whereNotExists(function ($sub) use ($validPairs) {
                $sub->selectRaw('1')
                    ->from('sync_mappings as paired')
                    ->whereColumn('paired.entity_type', 'sync_mappings.entity_type')
                    ->whereColumn('paired.ecom_id', 'sync_mappings.ecom_id')
                    ->whereColumn('paired.ecom_account_id', 'sync_mappings.ecom_account_id')
                    ->whereNotNull('paired.erp_account_id')
                    ->whereNotNull('paired.last_sync_direction')
                    ->whereNull('sync_mappings.erp_account_id')
                    ->where(function ($valid) use ($validPairs) {
                        foreach ($validPairs as $pair) {
                            $valid->orWhere(function ($p) use ($pair) {
                                $p->where('paired.ecom_account_id', $pair->ecom_account_id)
                                    ->where('paired.erp_account_id', $pair->erp_account_id);
                            });
                        }
                    });
            });
        } else {
            $query->whereNotExists(function ($sub) {
                $sub->selectRaw('1')
                    ->from('sync_mappings as paired')
                    ->whereColumn('paired.entity_type', 'sync_mappings.entity_type')
                    ->whereColumn('paired.erp_id', 'sync_mappings.erp_id')
                    ->whereColumn('paired.erp_account_id', 'sync_mappings.erp_account_id')
                    ->whereNotNull('paired.ecom_account_id')
                    ->whereNull('sync_mappings.ecom_account_id');
            });
        }
    }

    public static function pruneInvalidRows(
        string $entityType,
        string $direction,
        array $keys,
        ?string $ecomIdKey = 'ecom_id',
        ?string $driverKey = 'ecom_driver'
    ): void {
        $ctx = app(ConnectorAccountContext::class);
        $ecomAccountId = $ctx->ecomAccountId();

        if (!$ecomAccountId || !isset($keys[$ecomIdKey])) {
            return;
        }

        $validErps = $ctx->erpAccountIdsForEntityStore($entityType, $direction, $ecomAccountId)->all();

        if ($validErps !== []) {
            $deleteQuery = SyncMapping::query()
                ->where('entity_type', $entityType)
                ->where($ecomIdKey, $keys[$ecomIdKey])
                ->where('ecom_account_id', $ecomAccountId)
                ->whereNotNull('erp_account_id')
                ->whereNotIn('erp_account_id', $validErps)
                // A row that links two real records is never clutter: deleting it
                // makes the next run create the record a second time.
                ->where(fn ($q) => $q->whereNull('erp_id')->orWhere('erp_id', ''));

            if ($driverKey && isset($keys[$driverKey])) {
                $deleteQuery->where($driverKey, $keys[$driverKey]);
            }

            $deleteQuery->delete();
        }

        // Only collapse pending pair rows when field config maps this store to a single ERP.
        if (count($validErps) !== 1) {
            return;
        }

        $hasStoreRow = SyncMapping::query()
            ->where('entity_type', $entityType)
            ->where($ecomIdKey, $keys[$ecomIdKey])
            ->where('ecom_account_id', $ecomAccountId)
            ->whereNull('erp_account_id')
            ->exists();

        if (!$hasStoreRow) {
            return;
        }

        $pendingDelete = SyncMapping::query()
            ->where('entity_type', $entityType)
            ->where($ecomIdKey, $keys[$ecomIdKey])
            ->where('ecom_account_id', $ecomAccountId)
            ->whereNotNull('erp_account_id')
            ->whereNotIn('ecom_status', SyncEntityState::SYNCED_ALIASES)
            ->where(fn ($q) => $q->whereNull('erp_id')->orWhere('erp_id', ''));

        if ($driverKey && isset($keys[$driverKey])) {
            $pendingDelete->where($driverKey, $keys[$driverKey]);
        }

        $pendingDelete->delete();
    }

    /** Remove invalid ERP-side rows after erp_to_ecom fetch. */
    public static function pruneInvalidErpRows(
        string $entityType,
        string $direction,
        array $keys,
        string $erpIdKey = 'erp_id',
        ?string $driverKey = 'erp_driver'
    ): void {
        $ctx = app(ConnectorAccountContext::class);
        $erpAccountId = $ctx->erpAccountId();

        if (!$erpAccountId || !isset($keys[$erpIdKey])) {
            return;
        }

        $validEcoms = $ctx->configuredEntityPairs($entityType, $direction)
            ->where('erp_account_id', $erpAccountId)
            ->pluck('ecom_account_id')
            ->unique()
            ->all();

        if ($validEcoms === []) {
            return;
        }  
  
        $deleteQuery = SyncMapping::query()
            ->where('entity_type', $entityType)
            ->where($erpIdKey, $keys[$erpIdKey])
            ->where('erp_account_id', $erpAccountId)
            ->whereNotNull('ecom_account_id')
            ->whereNotIn('ecom_account_id', $validEcoms)
            // Another store's link to this record (e.g. the shop the order came from) stays.
            ->where(fn ($q) => $q->whereNull('ecom_id')->orWhere('ecom_id', ''));

        if ($driverKey && isset($keys[$driverKey])) {
            $deleteQuery->where($driverKey, $keys[$driverKey]);
        }

        $deleteQuery->delete();
    }
}
