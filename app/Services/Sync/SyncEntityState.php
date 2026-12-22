<?php



namespace App\Services\Sync;



use App\Models\ProductCache;

use App\Models\SyncMapping;

use App\Services\ConnectorAccountContext;

use Carbon\Carbon;

use Illuminate\Support\Facades\Log;



/**

 * Unified sync status rules for all entity types (product, sales_order, inventory).

 *

 * Product sync vocabulary (UI):

 *   pending  — fetched from source, not yet pushed (or last push failed)

 *   updated  — source changed since last successful push

 *   sent     — successfully pushed to target

 */

class SyncEntityState

{

    public const STATUS_PENDING = 'pending';

    public const STATUS_UPDATED = 'updated';

    public const STATUS_SENT    = 'sent';

    /** @deprecated Stored as pending + sync_message for products. */

    public const STATUS_SYNCED  = 'synced';

    /** @deprecated Stored as pending + sync_message for products. */

    public const STATUS_FAILED  = 'failed';



    /** How an order can end at a 3PL (set by ThreePlStatusSync). Nothing is left to send. */

    public const ENDED_AT_3PL = ['delivered', 'returned', 'cancelled_at_3pl'];

    /** Legacy values treated as sent. */

    public const SYNCED_ALIASES = ['synced', 'posted', 'sent', ...self::ENDED_AT_3PL];



    /** Statuses that should be included in push-all queries. */

    public const PUSHABLE_STATUSES = [

        self::STATUS_PENDING,

        self::STATUS_UPDATED,

        self::STATUS_FAILED,

    ];



    /** Stored on dispatch SyncMapping rows (stock.picking fulfillments). */

    public const DISPATCH_PENDING = 'pending_dispatch';

    public const DISPATCH_SENT    = 'dispatched';

    public const DISPATCH_UPDATED = 'updated';



    /** @var list<string> */

    public const DISPATCH_PUSHABLE = [

        self::DISPATCH_PENDING,

        self::DISPATCH_UPDATED,

    ];



    public const DISPATCH_MSG_NO_UPDATE = 'No fulfillment updated';



    /** Map dispatch mapping ecom_status → UI display bucket (pending / sent / updated). */

    public static function normalizeDispatchDisplayStatus(?string $status): ?string

    {

        if ($status === null || $status === '') {

            return null;

        }



        return match ($status) {

            self::DISPATCH_PENDING => self::STATUS_PENDING,

            self::DISPATCH_SENT    => self::STATUS_SENT,

            self::DISPATCH_UPDATED => self::STATUS_UPDATED,

            default                => null,

        };

    }



    public static function dispatchDisplayLabel(?string $dispatchStatus): string

    {

        $normalized = self::normalizeDispatchDisplayStatus($dispatchStatus);

        if ($normalized === null) {

            return 'Not dispatched';

        }



        return self::displayLabel($normalized);

    }



    public static function dispatchBadgeClass(?string $dispatchStatus): string

    {

        $normalized = self::normalizeDispatchDisplayStatus($dispatchStatus);

        if ($normalized === null) {

            return 'bg-gray-100 text-gray-400';

        }



        return self::badgeClass($normalized);

    }



    /**

     * Pick the most actionable dispatch status when an order has multiple pickings.

     *

     * @param  iterable<string|SyncMapping>  $statuses

     */

    public static function aggregateDispatchStatus(iterable $statuses): ?string

    {

        $hasPending = false;

        $hasUpdated = false;

        $hasSent    = false;



        foreach ($statuses as $item) {

            $status = $item instanceof SyncMapping

                ? (string) ($item->ecom_status ?? '')

                : (string) $item;



            match ($status) {

                self::DISPATCH_PENDING => $hasPending = true,

                self::DISPATCH_UPDATED => $hasUpdated = true,

                self::DISPATCH_SENT    => $hasSent = true,

                default                => null,

            };

        }



        if ($hasPending) {

            return self::DISPATCH_PENDING;

        }

        if ($hasUpdated) {

            return self::DISPATCH_UPDATED;

        }

        if ($hasSent) {

            return self::DISPATCH_SENT;

        }



        return null;

    }



    public static function dispatchNeedsPush(?string $dispatchStatus): bool

    {

        return in_array($dispatchStatus, self::DISPATCH_PUSHABLE, true);

    }



    public static function normalizeStatus(?string $status): string

    {

        if ($status === null || $status === '') {

            return self::STATUS_PENDING;

        }



        if (in_array($status, self::SYNCED_ALIASES, true)) {

            return self::STATUS_SENT;

        }



        if (in_array($status, [self::STATUS_PENDING, self::STATUS_UPDATED, self::STATUS_FAILED], true)) {

            return $status === self::STATUS_FAILED ? self::STATUS_PENDING : $status;

        }



        return self::STATUS_PENDING;

    }



    public static function displayLabel(?string $status): string

    {

        return match (self::normalizeDisplayStatus($status)) {

            self::STATUS_PENDING => 'Pending',

            self::STATUS_UPDATED => 'Updated',

            self::STATUS_SENT    => 'Sent',

            self::STATUS_FAILED  => 'Failed',

            default              => 'Pending',

        };

    }



    public static function badgeClass(?string $status): string

    {

        return match (self::normalizeDisplayStatus($status)) {

            self::STATUS_SENT    => 'bg-emerald-100 text-emerald-700',

            self::STATUS_UPDATED => 'bg-blue-100 text-blue-700',

            self::STATUS_FAILED  => 'bg-red-100 text-red-700',

            default              => 'bg-amber-100 text-amber-700',

        };

    }



    public static function normalizeDisplayStatus(?string $status): string

    {

        if ($status === null || $status === '') {

            return self::STATUS_PENDING;

        }



        if (in_array($status, self::SYNCED_ALIASES, true)) {

            return self::STATUS_SENT;

        }

 

        if ($status === self::STATUS_UPDATED) {

            return self::STATUS_UPDATED;

        }



        if ($status === self::STATUS_FAILED) {

            return self::STATUS_FAILED;

        }



        if ($status === self::STATUS_PENDING) {

            return self::STATUS_PENDING;

        }



        return self::STATUS_PENDING;

    }



    public static function needsPush(?SyncMapping $mapping): bool

    {

        if (!$mapping) {

            return true;

        }



        if (!self::hasTargetId($mapping)) {

            return true;

        }



        return in_array(

            self::normalizeDisplayStatus($mapping->ecom_status),

            [self::STATUS_PENDING, self::STATUS_UPDATED, self::STATUS_FAILED],

            true

        );

    }



    public static function hasTargetId(?SyncMapping $mapping): bool

    {

        if (!$mapping) {

            return false;

        }



        $direction = $mapping->last_sync_direction ?? 'ecom_to_erp';



        if (in_array($direction, ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo'], true)) {

            return (bool) ($mapping->erp_id && $mapping->erp_id !== '0');

        }



        return (bool) ($mapping->ecom_id && $mapping->ecom_id !== '0');

    }

    /** Reject empty / zero ERP ids (would violate sync_mappings_entity_ecom_erp_unique). */
    public static function requireErpId(mixed $id, string $context = 'ERP id'): string
    {
        $normalized = trim((string) $id);

        if ($normalized === '' || $normalized === '0') {
            $erpName = app(\App\Services\SettingsService::class)->erpDisplayName();

            throw new \RuntimeException(
                "{$context} was missing or invalid after fulfillment push. Check sync logs for {$erpName} errors."
            );
        }

        return $normalized;
    }

    /** Qty-based change reader for Shopify inventory (no updated_at on levels). */
    public static function inventoryQtyReader(): callable
    {
        return fn (array $d): string => (string) app(InventorySyncService::class)->qtyFromStoredPayload($d);
    }

    /** Qty reader for Odoo stock.quant payloads (available = quantity − reserved). */
    public static function erpInventoryQtyReader(): callable
    {
        return fn (array $d): string => (string) app(InventorySyncService::class)->qtyFromErpQuantPayload($d);
    }

    public static function inventoryQtyReaderForDirection(string $direction): callable
    {
        return in_array($direction, ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo'], true)
            ? self::inventoryQtyReader()
            : self::erpInventoryQtyReader();
    }

    /** Display qty for inventory list rows. */
    public static function displayInventoryQty(array $meta, string $syncMode): ?int
    {
        if ($syncMode === 'erp_to_ecom') {
            if (array_key_exists('available_quantity', $meta)) {
                return (int) $meta['available_quantity'];
            }

            if (array_key_exists('available', $meta)) {
                return (int) $meta['available'];
            }

            $qty      = (float) ($meta['quantity'] ?? 0);
            $reserved = (float) ($meta['reserved_quantity'] ?? 0);

            if ($qty > 0 || $reserved > 0 || array_key_exists('quantity', $meta)) {
                return (int) max(0, $qty - $reserved);
            }

            return isset($meta['qty']) ? (int) $meta['qty'] : null;
        }

        return (int) app(InventorySyncService::class)->qtyFromStoredPayload($meta);
    }

    public static function inventorySourceChanged(?SyncMapping $existing, array $source, string $direction): bool
    {
        if (! $existing) {
            return true;
        }

        $inventorySync = app(InventorySyncService::class);

        if ($inventorySync->inventoryPayloadNeedsRefresh($existing, $direction)) {
            return true;
        }

        $meta   = $existing->payload() ?? [];

        if (($meta['_synthetic'] ?? false) !== ($source['_synthetic'] ?? false)) {
            return true;
        }

        $reader = self::inventoryQtyReaderForDirection($direction);

        if ($reader($meta) !== $reader($source)) {
            return true;
        }

        foreach ($inventorySync->inventoryChangeTrackingErpFieldRoots($direction) as $field) {
            if (array_key_exists($field, $meta) || array_key_exists($field, $source)) {
                if ((string) ($meta[$field] ?? '') !== (string) ($source[$field] ?? '')) {
                    return true;
                }
            }
        }

        if (! in_array($direction, ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo'], true)) {
            $prevWrite = self::normalizeTimestamp($meta['write_date'] ?? null);
            $newWrite  = self::normalizeTimestamp($source['write_date'] ?? null);

            if ($prevWrite && $newWrite && $prevWrite !== $newWrite) {
                return true;
            }
        }

        return false;
    }

    private static function inventoryFetchUsesPairAccounts(): bool
    {
        $ctx = app(\App\Services\ConnectorAccountContext::class);

        return $ctx->ecomAccountId() && $ctx->erpAccountId();
    }

    public static function normalizeTimestamp(?string $value): ?string

    {

        if ($value === null || $value === '') {

            return null;

        }



        try {

            return Carbon::parse($value)->format('Y-m-d H:i:s');

        } catch (\Throwable) {

            return null;

        }

    }



    /**

     * @param  callable(array): ?string  $updatedAtReader  Extract updated-at from source payload

     */

    public static function changedSinceLastSync(

        ?SyncMapping $existing,

        array $sourceData,

        callable $updatedAtReader

    ): bool {

        $updatedAt = $updatedAtReader($sourceData);



        if (!$existing) {

            return true;

        }



        if (!self::hasTargetId($existing)) {

            if (!$updatedAt) {
                return false;
            }

            if ($existing->ecom_updated_at) {
                $prev = self::normalizeTimestamp($existing->ecom_updated_at);
                $next = self::normalizeTimestamp($updatedAt);

                return $prev && $next ? $next > $prev : Carbon::parse($updatedAt)->gt(Carbon::parse($existing->ecom_updated_at));
            }

            $meta = $existing->payload() ?? [];

            $prev = $updatedAtReader($meta);

            if ($prev && $updatedAt) {

                return Carbon::parse($updatedAt)->gt(Carbon::parse($prev));

            }

            return false;

        }



        if (!$updatedAt) {

            return false;

        }



        if (!$existing->ecom_updated_at) {

            $meta = $existing->payload() ?? [];

            $prev = $updatedAtReader($meta);

            if ($prev && $updatedAt) {

                return Carbon::parse($updatedAt)->gt(Carbon::parse($prev));

            }

            if ($updatedAt) {

                return true;

            }

            return !self::hasTargetId($existing);

        }



        $prev = self::normalizeTimestamp($existing->ecom_updated_at);
        $next = self::normalizeTimestamp($updatedAt);

        if ($prev && $next) {
            return $next > $prev;
        }

        return Carbon::parse($updatedAt)->gt(Carbon::parse($existing->ecom_updated_at));

    }

    /**
     * Shopify bumps updated_at when fulfillments ship — skip re-queueing ERP push
     * for orders already linked and successfully synced to Odoo.
     */
    public static function isShopifyFulfillmentOnlyRefresh(?SyncMapping $existing, array $shopifyOrder): bool
    {
        if (!$existing || !$existing->erp_id) {
            return false;
        }

        $display = self::normalizeDisplayStatus($existing->ecom_status ?? '');
        if ($display !== self::STATUS_SENT && !in_array($existing->ecom_status, self::SYNCED_ALIASES, true)) {
            return false;
        }

        $fulfillment = strtolower((string) ($shopifyOrder['fulfillment_status'] ?? ''));

        return in_array($fulfillment, ['fulfilled', 'partial', 'shipped'], true);
    }

    /**
     * Odoo bumps write_date when a delivery is validated — skip re-queueing Shopify push
     * for orders already sent to e-commerce.
     */
    public static function isOdooDeliveryOnlyRefresh(?SyncMapping $existing, array $odooOrder): bool
    {
        if (!$existing || !$existing->ecom_id) {
            return false;
        }

        // Delivered, returned or cancelled at the 3PL: whatever changed the order, there is nothing to send.
        if (in_array($existing->ecom_status, self::ENDED_AT_3PL, true)) {
            return true;
        }

        $display = self::normalizeDisplayStatus($existing->ecom_status ?? '');
        if ($display !== self::STATUS_SENT && !in_array($existing->ecom_status, self::SYNCED_ALIASES, true)) {
            return false;
        }

        $state    = (string) ($odooOrder['state'] ?? '');
        $delivery = (string) ($odooOrder['delivery_status'] ?? '');

        return in_array($state, ['sale', 'done'], true)
            && in_array($delivery, ['full', 'partial'], true);
    }

    /**
     * @param  callable(array): ?string  $updatedAtReader
     */
    public static function fetchStatus(

        ?SyncMapping $existing,

        array $sourceData,

        callable $updatedAtReader

    ): ?string {

        if (!self::changedSinceLastSync($existing, $sourceData, $updatedAtReader)) {

            return null;

        }



        return $existing ? self::STATUS_UPDATED : self::STATUS_PENDING;

    }



    public static function markFetched(

        string $entityType,

        array $keys,

        array $sourceData,

        ?SyncMapping $existing,

        string $direction,

        ?callable $updatedAtReader = null,

        bool $erpFetchOnly = false,

        bool $forceRefresh = false

    ): bool {

        if ($entityType === 'inventory') {

            return self::markInventoryFetched($entityType, $keys, $sourceData, $existing, $direction, $erpFetchOnly, $forceRefresh);

        }

        $reader      = $updatedAtReader ?? fn (array $d) => $d['updatedAt'] ?? $d['updated_at'] ?? $d['write_date'] ?? null;

        $changed     = self::changedSinceLastSync($existing, $sourceData, $reader);

        if (!$changed) {
            return false;
        }

        $fetchStatus = self::fetchStatus($existing, $sourceData, $reader);

        $updatedAt   = $reader($sourceData);

        if ($entityType !== 'product') {
            $side      = SyncPayloadStore::sideForDirection($direction);
            $payloadId = SyncPayloadStore::idFromKeys($side, $keys);
            if ($payloadId) {
                SyncPayloadStore::put($entityType, $side, $payloadId, $sourceData);
            }
        }

        $mappingFields = array_merge($keys, [

            'metadata'            => null,

            'last_synced_at'      => now(),

            'last_sync_direction' => $direction,

            'ecom_updated_at'     => self::normalizeTimestamp($updatedAt),

        ]);



        if ($fetchStatus !== null) {

            $mappingFields['ecom_status']  = $fetchStatus;

            $mappingFields['sync_message'] = null;

        }



        if ($existing !== null) {

            if ($erpFetchOnly && !$existing->ecom_account_id) {
                $mappingFields['ecom_account_id'] = null;
            }

            $existing->update($mappingFields);

        } else {

            if ($erpFetchOnly) {
                SyncMapping::upsertForErpFetch($entityType, $keys, $mappingFields);
            } else {
                SyncMapping::upsertWithAccount($entityType, $keys, $mappingFields);
            }

        }



        return $changed;

    }



    public static function markInventoryFetched(

        string $entityType,

        array $keys,

        array $sourceData,

        ?SyncMapping $existing,

        string $direction,

        bool $erpFetchOnly = false,

        bool $forceRefresh = false

    ): bool {

        if ($erpFetchOnly && self::inventoryFetchUsesPairAccounts()) {
            $erpFetchOnly = false;
        }

        $changed = $forceRefresh
            || self::inventorySourceChanged($existing, $sourceData, $direction);

        $side      = SyncPayloadStore::sideForDirection($direction);
        $payloadId = SyncPayloadStore::idFromKeys($side, $keys);

        if ($payloadId) {
            SyncPayloadStore::put($entityType, $side, $payloadId, $sourceData);
        }

        if (! $changed) {
            if ($existing !== null) {
                $touch = array_merge($keys, [
                    'last_synced_at'      => now(),
                    'last_sync_direction' => $direction,
                ]);
                if ($erpFetchOnly) {
                    $touch['ecom_account_id'] = null;
                }
                $existing->update($touch);
            } else {
                $createPayload = array_merge($keys, [
                    'last_synced_at'      => now(),
                    'last_sync_direction' => $direction,
                ]);
                if ($erpFetchOnly) {
                    SyncMapping::upsertForErpFetch($entityType, $keys, $createPayload);
                } else {
                    SyncMapping::upsertWithAccount($entityType, $keys, $createPayload);
                }
            }

            return false;
        }

        // Same rule as products: first fetch → Pending, re-fetch with changes → Updated.
        $fetchStatus = $existing ? self::STATUS_UPDATED : self::STATUS_PENDING;

        $updatedAt = in_array($direction, ['ecom_to_erp', 'shopify_to_erp', 'shopify_to_odoo'], true)

            ? null

            : ($sourceData['write_date'] ?? null);

        $mappingFields = array_merge($keys, [

            'metadata'            => null,

            'last_synced_at'      => now(),

            'last_sync_direction' => $direction,

            'ecom_status'         => $fetchStatus,

            'sync_message'        => null,

        ]);

        if ($updatedAt) {

            $mappingFields['ecom_updated_at'] = self::normalizeTimestamp($updatedAt);

        }

        if ($existing !== null) {
            if ($erpFetchOnly) {
                $mappingFields['ecom_account_id'] = null;
            }
            $existing->update($mappingFields);
        } else {
            if ($erpFetchOnly) {
                SyncMapping::upsertForErpFetch($entityType, $keys, $mappingFields);
            } else {
                SyncMapping::upsertWithAccount($entityType, $keys, $mappingFields);
            }
        }

        return true;

    }



    public static function markSynced(

        string $entityType,

        array $keys,

        ?string $updatedAt = null

    ): void {

        $updates = [

            'ecom_status'  => self::STATUS_SENT,

            'sync_message' => null,

        ];

        $normalized = self::normalizeTimestamp($updatedAt);

        if ($normalized) {

            $updates['ecom_updated_at'] = $normalized;

        }



        self::updateMapping($entityType, $keys, $updates);



        if ($entityType === 'product') {

            self::updateProductCacheStatus($keys, self::STATUS_SENT, null);

        }

        if ($entityType === 'product' && isset($keys['ecom_id'])) {
            self::tryCollapseStaleProductFetchRows(
                (string) $keys['ecom_id'],
                isset($keys['ecom_driver']) ? (string) $keys['ecom_driver'] : null
            );
        }

        if (in_array($entityType, ['order', 'sales_order'], true) && isset($keys['ecom_id'])) {
            self::tryCollapseStaleOrderFetchRows((string) $keys['ecom_id']);
        }

    }

    /**
     * After a successful product push, update the current pair row and drop stale store-fetch rows.
     */
    public static function markProductSynced(
        string $ecomId,
        string $erpId = '',
        ?string $updatedAt = null,
        ?string $ecomDriver = null
    ): void {
        if ($ecomId === '') {
            return;
        }

        $ctx = app(ConnectorAccountContext::class);

        $updates = [
            'ecom_status'         => self::STATUS_SENT,
            'sync_message'        => null,
            'last_synced_at'      => now(),
            'last_sync_direction' => 'ecom_to_erp',
        ];

        if ($erpId !== '' && $erpId !== '0') {
            $updates['erp_id'] = $erpId;
        }

        $normalized = self::normalizeTimestamp($updatedAt);
        if ($normalized) {
            $updates['ecom_updated_at'] = $normalized;
        }

        $keys = array_filter([
            'ecom_id'     => $ecomId,
            'ecom_driver' => $ecomDriver,
        ]);

        if ($ctx->ecomAccountId() || $ctx->erpAccountId()) {
            $row = SyncMapping::findForAccountStrict('product', $keys);
            if ($row) {
                $row->update($updates);
            } else {
                SyncMapping::upsertWithAccount('product', $keys, $updates);
            }
        } else {
            self::updateMapping('product', $keys, $updates);
        }

        self::updateProductCacheStatus(['ecom_id' => $ecomId], self::STATUS_SENT, null);
        self::tryCollapseStaleProductFetchRows($ecomId, $ecomDriver);
    }

    /** Best-effort cleanup — must not fail a successful ERP push. */
    private static function tryCollapseStaleProductFetchRows(string $ecomId, ?string $ecomDriver = null): void
    {
        try {
            self::collapseStaleProductFetchRows($ecomId, $ecomDriver);
        } catch (\Throwable $e) {
            Log::warning('collapseStaleProductFetchRows failed (non-fatal): ' . $e->getMessage(), [
                'ecom_id' => $ecomId,
            ]);
        }
    }

    /** Remove store-fetch rows superseded by a successful pair-scoped product push. */
    public static function collapseStaleProductFetchRows(string $ecomId, ?string $ecomDriver = null): void
    {
        if ($ecomId === '') {
            return;
        }

        $pairedQuery = SyncMapping::where('entity_type', 'product')
            ->where('ecom_id', $ecomId)
            ->whereNotNull('erp_account_id')
            ->whereNotNull('ecom_account_id')
            ->whereNotNull('erp_id');

        if ($ecomDriver) {
            $pairedQuery->where('ecom_driver', $ecomDriver);
        }

        $pairedStores = $pairedQuery->pluck('ecom_account_id')->unique()->all();

        if ($pairedStores === []) {
            return;
        }

        $deleteQuery = SyncMapping::where('entity_type', 'product')
            ->where('ecom_id', $ecomId)
            ->whereNull('erp_account_id')
            ->whereIn('ecom_account_id', $pairedStores);

        if ($ecomDriver) {
            $deleteQuery->where('ecom_driver', $ecomDriver);
        }

        $deleteQuery->delete();
    }

    /**
     * After a successful order push, sync every mapping row for the ecom order id.
     */
    public static function markOrderSynced(
        string $ecomId,
        string $erpId,
        ?string $updatedAt = null,
        ?string $ecomDriver = null
    ): void {
        if ($ecomId === '') {
            return;
        }

        $updates = [
            'ecom_status'         => self::STATUS_SENT,
            'sync_message'        => null,
            'erp_id'              => $erpId,
            'last_synced_at'      => now(),
            'last_sync_direction' => 'ecom_to_erp',
        ];

        $normalized = self::normalizeTimestamp($updatedAt);
        if ($normalized) {
            $updates['ecom_updated_at'] = $normalized;
        }

        $query = SyncMapping::whereIn('entity_type', ['order', 'sales_order'])
            ->where('ecom_id', $ecomId);

        if ($ecomDriver) {
            $query->where('ecom_driver', $ecomDriver);
        }

        $ctx = app(\App\Services\ConnectorAccountContext::class);
        if ($ctx->ecomAccountId()) {
            $query->where('ecom_account_id', $ctx->ecomAccountId());
        }
        if ($ctx->erpAccountId()) {
            $query->where('erp_account_id', $ctx->erpAccountId());
        }

        $query->update($updates);

        self::tryCollapseStaleOrderFetchRows($ecomId);
    }

    /** Best-effort cleanup — must not fail a successful ERP push. */
    private static function tryCollapseStaleOrderFetchRows(string $ecomId): void
    {
        try {
            self::collapseStaleOrderFetchRows($ecomId);
        } catch (\Throwable $e) {
            Log::warning('collapseStaleOrderFetchRows failed (non-fatal): ' . $e->getMessage(), [
                'ecom_id' => $ecomId,
            ]);
        }
    }

    /** Remove store-fetch rows superseded by a pair-scoped row for the same store×order. */
    public static function collapseStaleOrderFetchRows(string $ecomId): void
    {
        if ($ecomId === '') {
            return;
        }

        $types = ['order', 'sales_order'];

        $pairedStores = SyncMapping::whereIn('entity_type', $types)
            ->where('ecom_id', $ecomId)
            ->whereNotNull('erp_account_id')
            ->whereNotNull('ecom_account_id')
            ->pluck('ecom_account_id')
            ->unique()
            ->all();

        if ($pairedStores === []) {
            return;
        }

        SyncMapping::whereIn('entity_type', $types)
            ->where('ecom_id', $ecomId)
            ->whereNull('erp_account_id')
            ->whereIn('ecom_account_id', $pairedStores)
            ->delete();
    }

    /** Mirror failed state on every mapping row for an ecom order id. */
    public static function markOrderFailed(string $ecomId, ?string $message = null, ?string $ecomDriver = null): void
    {
        if ($ecomId === '') {
            return;
        }

        $truncated = self::truncateMessage(
            self::prefixAccountMessage(
                is_string($message) ? (SyncErrorFormatter::short($message) ?? $message) : null
            )
        );

        $query = SyncMapping::whereIn('entity_type', ['order', 'sales_order'])
            ->where('ecom_id', $ecomId);

        if ($ecomDriver) {
            $query->where('ecom_driver', $ecomDriver);
        }

        $ctx = app(\App\Services\ConnectorAccountContext::class);
        if ($ctx->ecomAccountId()) {
            $query->where('ecom_account_id', $ctx->ecomAccountId());
        }
        if ($ctx->erpAccountId()) {
            $query->where('erp_account_id', $ctx->erpAccountId());
        }

        $query->update([
            'ecom_status'  => self::STATUS_FAILED,
            'sync_message' => $truncated,
        ]);
    }



    public static function markFailed(string $entityType, array $keys, ?string $message = null): void

    {

        $truncated = self::truncateMessage(
            self::prefixAccountMessage(
                is_string($message) ? (SyncErrorFormatter::short($message) ?? $message) : null
            )
        );

        $updates = [
            'ecom_status'  => self::STATUS_FAILED,
            'sync_message' => $truncated,
        ];

        $ctx = app(ConnectorAccountContext::class);

        if ($ctx->ecomAccountId() && !empty($keys['ecom_id'])) {
            $storeRow = SyncMapping::findStoreEntityRow(
                $entityType,
                array_filter([
                    'ecom_id'     => $keys['ecom_id'],
                    'ecom_driver' => $keys['ecom_driver'] ?? null,
                ]),
                'ecom_to_erp'
            );

            if ($storeRow && !filled($storeRow->erp_id)) {
                $storeRow->update($updates);

                if ($ctx->erpAccountId()) {
                    SyncMapping::query()
                        ->where('entity_type', $entityType)
                        ->where('ecom_id', $keys['ecom_id'])
                        ->where('ecom_account_id', $ctx->ecomAccountId())
                        ->where('erp_account_id', $ctx->erpAccountId())
                        ->whereNull('erp_id')
                        ->where('id', '!=', $storeRow->id)
                        ->delete();
                }

                if ($entityType === 'product') {
                    self::updateProductCacheStatus($keys, self::STATUS_PENDING, $truncated);
                }

                return;
            }
        }

        if ($ctx->erpAccountId() && !empty($keys['erp_id'])) {
            $fetchRow = SyncMapping::findForErpFetch(
                $entityType,
                array_filter([
                    'erp_id'     => $keys['erp_id'],
                    'erp_driver' => $keys['erp_driver'] ?? null,
                ])
            );

            if ($fetchRow && !filled($fetchRow->ecom_id)) {
                $fetchRow->update($updates);

                if ($entityType === 'product') {
                    self::updateProductCacheStatus($keys, self::STATUS_PENDING, $truncated);
                }

                return;
            }
        }

        if ($ctx->accountKey() !== []) {
            SyncMapping::upsertWithAccount($entityType, $keys, $updates);
        } else {
            self::updateMapping($entityType, $keys, $updates);
        }



        if ($entityType === 'product') {

            self::updateProductCacheStatus($keys, self::STATUS_PENDING, $truncated);

        }

    }

    public static function prefixAccountMessage(?string $message): ?string
    {
        if ($message === null || $message === '') {
            return $message;
        }

        $label = app(ConnectorAccountContext::class)->pairLabel();
        if (!$label) {
            $account = app(ConnectorAccountContext::class)->ecomAccount();
            if ($account) {
                $label = $account->name ?: $account->shopHandle();
            }
        }

        if (!$label) {
            return $message;
        }

        $prefix = "[{$label}]";

        if (str_starts_with($message, $prefix)) {
            return $message;
        }

        return "{$prefix} {$message}";
    }



    public static function displayStatus(?SyncMapping $mapping): string
    {
        if (!$mapping) {
            return self::STATUS_PENDING;
        }

        if ($mapping->ecom_status !== null && $mapping->ecom_status !== '') {
            return self::normalizeDisplayStatus($mapping->ecom_status);
        }

        return self::hasTargetId($mapping) && !filled($mapping->sync_message ?? null)
            ? self::STATUS_SENT
            : self::STATUS_PENDING;
    }



    private static function updateProductCacheStatus(array $keys, string $status, ?string $message): void

    {

        $payload = [

            'ecom_status'    => $status,

            'shopify_status' => $status,

            'ecom_message'   => $message,

            'shopify_message'=> $message,

        ];



        if ($status === self::STATUS_SENT) {

            $payload['ecom_synced_at']    = now();

            $payload['shopify_synced_at'] = now();

        }



        if (isset($keys['ecom_id'])) {

            ProductCache::where('ecom_product_id', $keys['ecom_id'])->update($payload);

        }



        if (isset($keys['erp_id'])) {

            $col = ProductCache::erpIdColumn();

            ProductCache::where($col, $keys['erp_id'])->update($payload);

        }

    }



    public static function truncateMessage(?string $message): ?string

    {

        if ($message === null || $message === '') {

            return null;

        }



        return strlen($message) > 2000 ? substr($message, 0, 2000) . '…' : $message;

    }



    private static function updateMapping(string $entityType, array $keys, array $updates): void
    {
        SyncMapping::findForAccount($entityType, $keys)?->update($updates);
    }

    private static function mappingQuery(string $entityType, array $keys): \Illuminate\Database\Eloquent\Builder

    {

        $types = in_array($entityType, ['order', 'sales_order'], true)
            ? ['order', 'sales_order']
            : [$entityType];

        $query = SyncMapping::whereIn('entity_type', $types);

        foreach ($keys as $column => $value) {

            if ($value === null || $value === '') {
                continue;
            }

            $query->where($column, $value);

        }



        return $query;

    }

}


