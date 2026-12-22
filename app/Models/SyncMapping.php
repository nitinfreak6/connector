<?php

namespace App\Models;

use App\Services\Sync\SyncPayloadStore;
use Illuminate\Database\Eloquent\Model;

class SyncMapping extends Model
{
    protected $fillable = [
        'entity_type',
        'erp_driver',
        'ecom_driver',
        'ecom_account_id',
        'erp_account_id',
        'erp_id',
        'ecom_id',
        'ecom_secondary_id',
        'erp_reference',
        'ecom_handle',
        'metadata',
        'last_synced_at',
        'erp_updated_at',
        'ecom_updated_at',
        'last_sync_direction',
		'ecom_status',
        'order_complete',
        'sync_message',
        'odoo_id',
        'shopify_id',
        'shopify_secondary_id',
        'odoo_reference',
        'shopify_handle',
    ];

    protected $casts = [
        'order_complete' => 'boolean',
        'last_synced_at' => 'datetime',
        'erp_updated_at' => 'datetime',
        'ecom_updated_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::deleting(function (SyncMapping $mapping) {
            $mapping->deletePayloadFile();
        });
    }

    /**
     * Fetched source payload from disk (or legacy inline JSON in metadata column).
     */
    public function payload(): ?array
    {
        $side = $this->payloadSide();

        if ($side) {
            foreach ($this->payloadLookupIds($side) as $lookupId) {
                foreach ($this->payloadEntityTypes() as $entityType) {
                    $fromFile = SyncPayloadStore::get($entityType, $side, $lookupId);
                    if ($fromFile !== null) {
                        return $fromFile;
                    }
                }
            }
        }

        $raw = $this->getAttributes()['metadata'] ?? null;
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && $raw !== '' && !str_starts_with($raw, SyncPayloadStore::BASE . '/')) {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }

    public function hasPayload(): bool
    {
        return $this->payload() !== null;
    }

    public function storePayload(array $data): void
    {
        $side = $this->payloadSide();
        $id   = $this->payloadId($side);

        if (!$side || !$id) {
            return;
        }

        SyncPayloadStore::put($this->canonicalEntityType(), $side, $id, $data);
    }

    /** @return list<string> */
    private function payloadEntityTypes(): array
    {
        $type = (string) ($this->entity_type ?? '');

        if (in_array($type, ['order', 'sales_order'], true)) {
            return array_values(array_unique([$type, 'sales_order', 'order']));
        }

        return $type !== '' ? [$type] : [];
    }

    private function canonicalEntityType(): string
    {
        $type = (string) ($this->entity_type ?? '');

        return in_array($type, ['order', 'sales_order'], true) ? 'sales_order' : $type;
    }

    public function deletePayloadFile(): void
    {
        $side = $this->payloadSide();
        $id   = $this->payloadId($side);

        if ($this->entity_type && $side && $id) {
            SyncPayloadStore::delete($this->entity_type, $side, $id);
        }
    }

    /** @deprecated Use payload() — kept so existing call sites keep working. */
    public function getMetadataAttribute($value): ?array
    {
        return $this->payload();
    }

    public function payloadSide(): ?string
    {
        $direction = $this->attributes['last_sync_direction'] ?? null;

        if ($direction) {
            return SyncPayloadStore::sideForDirection($direction);
        }

        if (!empty($this->attributes['ecom_id']) && empty($this->attributes['erp_id'])) {
            return 'ecom';
        }

        if (!empty($this->attributes['erp_id'])) {
            return 'erp';
        }

        return !empty($this->attributes['ecom_id']) ? 'ecom' : null;
    }

    public function payloadId(?string $side = null): ?string
    {
        $side ??= $this->payloadSide();

        $base = match ($side) {
            'ecom'  => !empty($this->attributes['ecom_id']) ? (string) $this->attributes['ecom_id'] : null,
            'erp'   => !empty($this->attributes['erp_id']) ? (string) $this->attributes['erp_id'] : null,
            default => null,
        };

        if ($base === null) {
            return null;
        }

        $ecomAcctId = (int) ($this->attributes['ecom_account_id'] ?? 0);
        $erpAcctId  = (int) ($this->attributes['erp_account_id'] ?? 0);

        if ($ecomAcctId > 0 && $erpAcctId > 0) {
            return "e{$ecomAcctId}-r{$erpAcctId}-{$base}";
        }

        if ($erpAcctId > 0 && $side === 'erp') {
            return "r{$erpAcctId}-{$base}";
        }

        if ($ecomAcctId > 0 && $side === 'ecom') {
            return "e{$ecomAcctId}-{$base}";
        }

        return $base;
    }

    /**
     * Payload file ids to try — pair-scoped row first, then store-level fetch path.
     *
     * @return list<string>
     */
    private function payloadLookupIds(string $side): array
    {
        $ids = [];

        $primary = $this->payloadId($side);
        if ($primary) {
            $ids[] = $primary;
        }

        $base = match ($side) {
            'ecom'  => !empty($this->attributes['ecom_id']) ? (string) $this->attributes['ecom_id'] : null,
            'erp'   => !empty($this->attributes['erp_id']) ? (string) $this->attributes['erp_id'] : null,
            default => null,
        };

        $ecomAcctId = (int) ($this->attributes['ecom_account_id'] ?? 0);
        $erpAcctId  = (int) ($this->attributes['erp_account_id'] ?? 0);

        if ($base) {
            if ($erpAcctId > 0 && $side === 'erp') {
                $erpScoped = "r{$erpAcctId}-{$base}";
                if (!in_array($erpScoped, $ids, true)) {
                    $ids[] = $erpScoped;
                }
            }

            if ($ecomAcctId > 0 && $side === 'ecom') {
                $ecomScoped = "e{$ecomAcctId}-{$base}";
                if (!in_array($ecomScoped, $ids, true)) {
                    $ids[] = $ecomScoped;
                }
            }

            // Legacy unscoped path only when no store account is set — avoids cross-account bleed.
            $hasAccountScope = ($side === 'erp' && $erpAcctId > 0) || ($side === 'ecom' && $ecomAcctId > 0);
            if (!$hasAccountScope && !in_array($base, $ids, true)) {
                $ids[] = $base;
            }
        }

        return $ids;
    }

    // Entity type constants
    const TYPE_PRODUCT          = 'product';
    const TYPE_PRODUCT_VARIANT  = 'product_variant';
    const TYPE_CUSTOMER         = 'customer';
    const TYPE_ORDER            = 'order';
    const TYPE_INVENTORY_ITEM   = 'inventory_item';

    public function scopeOfType($query, string $type)
    {
        return $query->where('entity_type', $type);
    }

    // ══════════════════════════════════════════════════════════════════════
    // BACKWARDS COMPATIBILITY ACCESSORS & MUTATORS
    // ══════════════════════════════════════════════════════════════════════
    
    /**
     * Backwards compatibility: shopify_id → ecom_id (GET)
     */
    public function getShopifyIdAttribute()
    {
        return $this->attributes['ecom_id'] ?? null;
    }

    /**
     * Backwards compatibility: shopify_id → ecom_id (SET)
     */
    public function setShopifyIdAttribute($value)
    {
        $this->attributes['ecom_id'] = $value;
    }

    /**
     * Backwards compatibility: odoo_id → erp_id (GET)
     */
    public function getOdooIdAttribute()
    {
        return $this->attributes['erp_id'] ?? null;
    }

    /**
     * Backwards compatibility: odoo_id → erp_id (SET)
     */
    public function setOdooIdAttribute($value)
    {
        $this->attributes['erp_id'] = $value;
    }

    /**
     * Backwards compatibility: shopify_secondary_id → ecom_secondary_id (GET)
     */
    public function getShopifySecondaryIdAttribute()
    {
        return $this->attributes['ecom_secondary_id'] ?? null;
    }

    /**
     * Backwards compatibility: shopify_secondary_id → ecom_secondary_id (SET)
     */
    public function setShopifySecondaryIdAttribute($value)
    {
        $this->attributes['ecom_secondary_id'] = $value;
    }

    /**
     * Backwards compatibility: odoo_reference → erp_reference (GET)
     */
    public function getOdooReferenceAttribute()
    {
        return $this->attributes['erp_reference'] ?? null;
    }

    /**
     * Backwards compatibility: odoo_reference → erp_reference (SET)
     */
    public function setOdooReferenceAttribute($value)
    {
        $this->attributes['erp_reference'] = $value;
    }

    /**
     * Backwards compatibility: shopify_handle → ecom_handle (GET)
     */
    public function getShopifyHandleAttribute()
    {
        return $this->attributes['ecom_handle'] ?? null;
    }

    /**
     * Backwards compatibility: shopify_handle → ecom_handle (SET)
     */
    public function setShopifyHandleAttribute($value)
    {
        $this->attributes['ecom_handle'] = $value;
    }

    /** Limit queries to the account pair set in ConnectorAccountContext. */
    public function scopeForCurrentAccounts($query)
    {
        $ctx       = app(\App\Services\ConnectorAccountContext::class);
        $ecomId    = $ctx->ecomAccountId();
        $erpId     = $ctx->erpAccountId();

        if (!$ecomId && !$erpId) {
            return $query;
        }

        return $query->where(function ($q) use ($ecomId, $erpId) {
            if ($ecomId) {
                $q->where(function ($inner) use ($ecomId) {
                    $inner->where('ecom_account_id', $ecomId)->orWhereNull('ecom_account_id');
                });
            }

            if ($erpId) {
                $q->where(function ($inner) use ($erpId) {
                    $inner->where('erp_account_id', $erpId)->orWhereNull('erp_account_id');
                });
            }
        });
    }

    public function erpAccount()
    {
        return $this->belongsTo(ErpAccount::class);
    }

    public function ecomAccount()
    {
        return $this->belongsTo(EcomAccount::class);
    }

    /** Human-readable Shopify store name for listing tables. */
    public function ecomStoreLabel(): string
    {
        if (str_starts_with((string) ($this->entity_type ?? ''), 'amazon')) {
            return 'Amazon';
        }

        if ($this->relationLoaded('ecomAccount') && $this->ecomAccount) {
            return $this->ecomAccount->name ?: $this->ecomAccount->shopHandle();
        }

        if ($this->ecom_account_id) {
            $account = EcomAccount::find($this->ecom_account_id);

            return $account ? ($account->name ?: $account->shopHandle()) : '—';
        }

        $driver    = $this->ecom_driver ?: app(\App\Services\SettingsService::class)->ecomDriver();
        $accounts  = EcomAccount::active()->forDriver($driver)->get();
        if ($accounts->count() === 1) {
            $account = $accounts->first();

            return $account->name ?: $account->shopHandle();
        }

        return '—';
    }

    /** Human-readable ERP account name for listing tables. */
    public function erpAccountLabel(): string
    {
        if ($this->relationLoaded('erpAccount') && $this->erpAccount) {
            return $this->erpAccount->displayLabel();
        }

        if ($this->erp_account_id) {
            $account = ErpAccount::find($this->erp_account_id);

            return $account ? $account->displayLabel() : '—';
        }

        $driver   = $this->erp_driver ?: app(\App\Services\SettingsService::class)->erpDriver();
        $accounts = ErpAccount::active()->forDriver($driver)->get();
        if ($accounts->count() === 1) {
            return $accounts->first()->displayLabel();
        }

        return '—';
    }

    public function pairLabel(): string
    {
        $ecom = $this->ecomStoreLabel();
        $erp  = '—';

        if ($this->relationLoaded('erpAccount') && $this->erpAccount) {
            $erp = $this->erpAccount->displayLabel();
        } elseif ($this->erp_account_id) {
            $account = ErpAccount::find($this->erp_account_id);
            $erp     = $account ? $account->displayLabel() : '—';
        }

        if ($ecom === '—' && $erp === '—') {
            return '—';
        }

        return "{$ecom} → {$erp}";
    }

    /** Bind this row's store + ERP onto the runtime account context (for push/fetch). */
    public function bindToContext(?string $directionOverride = null): void
    {
        $ctx = app(\App\Services\ConnectorAccountContext::class);
        $ctx->clear();

        if ($this->ecom_account_id) {
            $ctx->setEcomAccount(EcomAccount::find($this->ecom_account_id));
        }

        if ($this->erp_account_id) {
            $ctx->setErpAccount(ErpAccount::find($this->erp_account_id));
        }

        $entityType = (string) ($this->entity_type ?? 'product');
        $direction  = $directionOverride ?? $this->resolveContextDirection();

        if (!$this->ecom_account_id && $this->erp_account_id) {
            $ecomId = $ctx->ecomAccountIdForEntityErp(
                $entityType,
                $direction,
                (int) $this->erp_account_id
            );
            if ($ecomId) {
                $ctx->setEcomAccount(EcomAccount::find($ecomId));
            }

            return;
        }

        if (!$this->erp_account_id && $this->ecom_account_id) {
            $erpId = $ctx->erpAccountIdForEntityStore(
                $entityType,
                $direction,
                (int) $this->ecom_account_id
            ) ?? $ctx->resolvePushErpAccountForStore(
                $entityType,
                $direction,
                (int) $this->ecom_account_id
            );

            if ($erpId) {
                $ctx->setErpAccount(ErpAccount::find($erpId));
            }
        }
    }

    /** Resolve store×ERP context from a product erp_id before fetch/push. */
    public static function bindProductContextForErpId(
        int|string $erpId,
        string $direction = 'erp_to_ecom',
        ?int $erpAccountId = null,
    ): void {
        $ctx = app(\App\Services\ConnectorAccountContext::class);

        // A store + ERP pair already chosen by the caller stays. Another store can have a
        // row for the same product, and switching to it would send the product there.
        if ($ctx->ecomAccountId() && $ctx->erpAccountId()
            && (!$erpAccountId || (int) $ctx->erpAccountId() === $erpAccountId)) {
            return;
        }

        if ($erpAccountId) {
            app(\App\Services\ConnectorAccountContext::class)
                ->setErpAccount(ErpAccount::find($erpAccountId));
        }

        $mapping = self::findProductMappingForContext($erpId, $erpAccountId);
        if ($mapping) {
            $mapping->bindToContext($direction);

            return;
        }

        $ctx = app(\App\Services\ConnectorAccountContext::class);
        if ($ctx->ecomAccountId() && $ctx->erpAccountId()) {
            return;
        }

        $pairs = $ctx->configuredEntityPairs('product', $direction);
        if ($erpAccountId) {
            $pair = $pairs->first(fn ($p) => (int) $p->erp_account_id === $erpAccountId);
            if ($pair) {
                $ctx->setPairIds($pair->ecom_account_id, $pair->erp_account_id);

                return;
            }
        }

        if ($pairs->count() === 1) {
            $pair = $pairs->first();
            $ctx->setPairIds($pair->ecom_account_id, $pair->erp_account_id);
        }
    }

    /** Prefer a sync row scoped to both store and ERP when resolving push/fetch context. */
    public static function findProductMappingForContext(int|string $erpId, ?int $erpAccountId = null): ?self
    {
        foreach (self::productErpIdLookups($erpId) as $lookup) {
            $base = self::query()
                ->where('entity_type', 'product')
                ->where('erp_id', $lookup);

            if ($erpAccountId) {
                $accountScoped = (clone $base)
                    ->where('erp_account_id', $erpAccountId)
                    ->whereNotNull('ecom_account_id')
                    ->orderByDesc('last_synced_at')
                    ->first();

                if ($accountScoped) {
                    return $accountScoped;
                }

                $fetchRow = (clone $base)
                    ->where('erp_account_id', $erpAccountId)
                    ->orderByDesc('last_synced_at')
                    ->first();

                if ($fetchRow) {
                    return $fetchRow;
                }

                continue;
            }

            $scoped = (clone $base)
                ->whereNotNull('erp_account_id')
                ->whereNotNull('ecom_account_id')
                ->orderByDesc('last_synced_at')
                ->first();

            if ($scoped) {
                return $scoped;
            }

            $mapping = (clone $base)
                ->whereNotNull('erp_account_id')
                ->orderByDesc('last_synced_at')
                ->first();

            if ($mapping) {
                return $mapping;
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function productErpIdLookups(int|string $erpId): array
    {
        $lookup     = (string) $erpId;
        $lookups    = [$lookup];
        $normalized = (string) \App\Support\ErpId::normalize($erpId);

        if ($normalized !== $lookup) {
            $lookups[] = $normalized;
        }

        return $lookups;
    }

    private function resolveContextDirection(): string
    {
        $direction = (string) ($this->last_sync_direction ?? '');

        if (in_array($direction, ['shopify_to_erp', 'shopify_to_odoo'], true)) {
            return 'ecom_to_erp';
        }

        if (in_array($direction, ['odoo_to_shopify', 'erp_to_shopify'], true)) {
            return 'erp_to_ecom';
        }

        if (in_array($direction, ['ecom_to_erp', 'erp_to_ecom'], true)) {
            return $direction;
        }

        return 'erp_to_ecom';
    }

    /** @return array<string, int> */
    public static function currentAccountAttributes(): array
    {
        return app(\App\Services\ConnectorAccountContext::class)->accountKey();
    }

    /** @return list<string> */
    public static function entityTypesFor(string $entityType): array
    {
        return in_array($entityType, ['order', 'sales_order'], true)
            ? ['order', 'sales_order']
            : [$entityType];
    }

    public static function bindAccountPair(?int $ecomAccountId = null, ?int $erpAccountId = null): void
    {
        if (!$ecomAccountId && !$erpAccountId) {
            return;
        }

        $ctx = app(\App\Services\ConnectorAccountContext::class);

        if ($ecomAccountId && $erpAccountId) {
            $ctx->setPairIds($ecomAccountId, $erpAccountId);

            return;
        }

        if ($erpAccountId) {
            $ctx->setErpAccount(ErpAccount::find($erpAccountId));
        }

        if ($ecomAccountId) {
            $ctx->setEcomAccount(EcomAccount::find($ecomAccountId));
        }
    }

    /**
     * Resolve a sync_mappings row by business id within the store×ERP pair when account ids are known.
     */
    public static function resolveEntityRow(
        string $entityType,
        string $id,
        ?array $directions = null,
        ?int $ecomAccountId = null,
        ?int $erpAccountId = null,
        ?string $preferIdKey = null,
    ): ?self {
        self::bindAccountPair($ecomAccountId, $erpAccountId);

        $ctx   = app(\App\Services\ConnectorAccountContext::class);
        $types = self::entityTypesFor($entityType);

        $base = self::query()->whereIn('entity_type', $types);

        if ($directions !== null && $directions !== []) {
            $base->whereIn('last_sync_direction', $directions);
        }

        $applyScope = function ($query) use ($ctx): void {
            if ($ctx->ecomAccountId() || $ctx->erpAccountId()) {
                self::applyAccountScopeStrict($query);
            }
        };

        if ($preferIdKey === 'ecom_id' || $preferIdKey === 'erp_id') {
            $preferred = (clone $base)->where($preferIdKey, (string) $id);
            $applyScope($preferred);
            $row = $preferred->orderByDesc('last_synced_at')->first();
            if ($row) {
                return $row;
            }
        }

        $query = (clone $base)->where(function ($q) use ($id) {
            $q->where('erp_id', (string) $id)->orWhere('ecom_id', (string) $id);
        });
        $applyScope($query);

        if ($ctx->ecomAccountId() || $ctx->erpAccountId()) {
            return $query->orderByDesc('last_synced_at')->first();
        }

        $rows = $query->orderByDesc('last_synced_at')->get();
        if ($rows->isEmpty()) {
            return null;
        }

        $pairKeys = $rows->map(
            fn (self $row) => ($row->ecom_account_id ?? 0) . ':' . ($row->erp_account_id ?? 0)
        )->unique();

        return $pairKeys->count() === 1 ? $rows->first() : null;
    }

    private static function applyAccountScope($query): void
    {
        $ctx    = app(\App\Services\ConnectorAccountContext::class);
        $ecomId = $ctx->ecomAccountId();
        $erpId  = $ctx->erpAccountId();

        if ($ecomId) {
            $query->where(function ($q) use ($ecomId) {
                $q->where('ecom_account_id', $ecomId)->orWhereNull('ecom_account_id');
            });
        } elseif ($erpId) {
            self::scopeToShopType($query);
        }

        if ($erpId) {
            $query->where(function ($q) use ($erpId) {
                $q->where('erp_account_id', $erpId)->orWhereNull('erp_account_id');
            });
        }
    }

    /** With no store selected, leave the other shop types' records alone. */
    public static function scopeToShopType($query): void
    {
        $others = EcomAccount::where('driver', '!=', app(\App\Services\SettingsService::class)->ecomDriver())
            ->pluck('id');

        if ($others->isNotEmpty()) {
            $query->where(fn ($q) => $q->whereNull('ecom_account_id')->orWhereNotIn('ecom_account_id', $others));
        }
    }

    private static function applyAccountScopeStrict($query): void
    {
        $ctx    = app(\App\Services\ConnectorAccountContext::class);
        $ecomId = $ctx->ecomAccountId();
        $erpId  = $ctx->erpAccountId();

        if ($ecomId) {
            $query->where('ecom_account_id', $ecomId);
        } else {
            self::scopeToShopType($query);
        }

        if ($erpId) {
            $query->where('erp_account_id', $erpId);
        } elseif ($ecomId) {
            $query->whereNull('erp_account_id');
        }
    }

    /**
     * Resolve a mapping for the active ecom account (prefers account row, falls back to legacy null).
     */
    public static function findForAccount(string $entityType, array $keys): ?self
    {
        $lookup = array_merge(
            ['entity_type' => $entityType],
            array_filter($keys, fn ($v) => $v !== null && $v !== '')
        );

        $types = in_array($entityType, ['order', 'sales_order'], true)
            ? ['order', 'sales_order']
            : [$entityType];

        $query = self::query()->whereIn('entity_type', $types);
        foreach ($lookup as $column => $value) {
            if ($column === 'entity_type') {
                continue;
            }
            $query->where($column, $value);
        }

        $accountId = app(\App\Services\ConnectorAccountContext::class)->ecomAccountId();
        if (!$accountId && !app(\App\Services\ConnectorAccountContext::class)->erpAccountId()) {
            return $query->first();
        }

        self::applyAccountScope($query);

        return $query->orderByDesc('ecom_account_id')->orderByDesc('erp_account_id')->first();
    }

    /** Same as findForAccountStrict but resolves the canonical store-level row during fetch. */
    public static function findStoreEntityRow(
        string $entityType,
        array $keys,
        string $direction = 'ecom_to_erp'
    ): ?self {
        $ctx = app(\App\Services\ConnectorAccountContext::class);
        $ecomAccountId = $ctx->ecomAccountId();

        $lookup = array_merge(
            ['entity_type' => $entityType],
            array_filter($keys, fn ($v) => $v !== null && $v !== '')
        );

        $types = in_array($entityType, ['order', 'sales_order'], true)
            ? ['order', 'sales_order']
            : [$entityType];

        $query = self::query()->whereIn('entity_type', $types);
        foreach ($lookup as $column => $value) {
            if ($column === 'entity_type') {
                continue;
            }
            $query->where($column, $value);
        }

        if (!$ecomAccountId) {
            return $query->orderByDesc('last_synced_at')->first();
        }

        $query->where('ecom_account_id', $ecomAccountId);

        $fetchRow = (clone $query)->whereNull('erp_account_id')->first();
        if ($fetchRow) {
            return $fetchRow;
        }

        $validErps = $ctx->configuredEntityPairs($entityType, $direction)
            ->where('ecom_account_id', $ecomAccountId)
            ->pluck('erp_account_id');

        if ($validErps->isEmpty()) {
            return $query->orderByDesc('last_synced_at')->first();
        }

        return $query->whereIn('erp_account_id', $validErps)
            ->orderByDesc('last_synced_at')
            ->first();
    }

    /** @deprecated Use findStoreEntityRow() */
    public static function findStoreProductRow(string $entityType, array $keys): ?self
    {
        return self::findStoreEntityRow($entityType, $keys, 'ecom_to_erp');
    }

    /** Same as findForAccount but never falls back to legacy null-account rows. */
    public static function findForAccountStrict(string $entityType, array $keys): ?self
    {
        $ctx = app(\App\Services\ConnectorAccountContext::class);
        if (!$ctx->ecomAccountId() && !$ctx->erpAccountId()) {
            return self::findForAccount($entityType, $keys);
        }

        $lookup = array_merge(
            ['entity_type' => $entityType],
            array_filter($keys, fn ($v) => $v !== null && $v !== '')
        );

        $types = in_array($entityType, ['order', 'sales_order'], true)
            ? ['order', 'sales_order']
            : [$entityType];

        $query = self::query()->whereIn('entity_type', $types);
        foreach ($lookup as $column => $value) {
            if ($column === 'entity_type') {
                continue;
            }
            $query->where($column, $value);
        }

        self::applyAccountScopeStrict($query);

        return $query->first();
    }

    public static function hasMappingsForCurrentAccount(string $entityType): bool
    {
        $ctx = app(\App\Services\ConnectorAccountContext::class);
        $query = self::query()->where('entity_type', $entityType);

        if (!$ctx->ecomAccountId() && !$ctx->erpAccountId()) {
            return $query->exists();
        }

        self::applyAccountScopeStrict($query);

        return $query->exists();
    }

    /** ERP fetch row: erp_id scoped to current ERP account, no ecom store yet. */
    public static function findForErpFetch(string $entityType, array $keys): ?self
    {
        $ctx = app(\App\Services\ConnectorAccountContext::class);

        $lookup = array_merge(
            ['entity_type' => $entityType],
            array_filter($keys, fn ($v) => $v !== null && $v !== '')
        );

        $types = in_array($entityType, ['order', 'sales_order'], true)
            ? ['order', 'sales_order']
            : [$entityType];

        $query = self::query()->whereIn('entity_type', $types)->whereNull('ecom_account_id');
        foreach ($lookup as $column => $value) {
            if ($column === 'entity_type') {
                continue;
            }
            $query->where($column, $value);
        }

        if ($ctx->erpAccountId()) {
            $query->where('erp_account_id', $ctx->erpAccountId());
        }

        return $query->orderByDesc('last_synced_at')->first();
    }

    /**
     * ERP import row for fetch — prefers an existing store×ERP pair row, else ERP-only fetch row.
     */
    public static function findForErpImport(string $entityType, array $keys): ?self
    {
        $ctx = app(\App\Services\ConnectorAccountContext::class);

        $lookup = array_merge(
            ['entity_type' => $entityType],
            array_filter($keys, fn ($v) => $v !== null && $v !== '')
        );

        $types = in_array($entityType, ['order', 'sales_order'], true)
            ? ['order', 'sales_order']
            : [$entityType];

        $pairQuery = self::query()->whereIn('entity_type', $types);
        foreach ($lookup as $column => $value) {
            if ($column === 'entity_type') {
                continue;
            }
            $pairQuery->where($column, $value);
        }

        if ($ctx->erpAccountId()) {
            $pairQuery->where('erp_account_id', $ctx->erpAccountId())
                ->whereNotNull('ecom_account_id');
        }

        $paired = $pairQuery->orderByDesc('last_synced_at')->first();
        if ($paired) {
            return $paired;
        }

        return self::findForErpFetch($entityType, $keys);
    }

    /** Create/update an erp→ecom fetch row (ERP account only — ecom store set on push). */
    public static function upsertForErpFetch(string $entityType, array $keys, array $attributes): self
    {
        $ctx          = app(\App\Services\ConnectorAccountContext::class);
        $erpAccountId = $ctx->erpAccountId();

        if (!$erpAccountId) {
            $erpAccountId = ErpAccount::active()
                ->forDriver(app(\App\Services\SettingsService::class)->erpDriver())
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->value('id');
        }

        $lookup = array_merge(
            ['entity_type' => $entityType],
            array_filter($keys, fn ($v) => $v !== null && $v !== '')
        );

        if ($erpAccountId) {
            $lookup['erp_account_id'] = $erpAccountId;
        }

        $merged = array_merge($attributes, [
            'ecom_account_id' => null,
        ]);

        if ($erpAccountId) {
            $merged['erp_account_id'] = $erpAccountId;
        }

        $existing = self::findForErpFetch($entityType, $keys);
        if ($existing) {
            $existing->update($merged);

            return $existing->fresh();
        }

        return self::create(array_merge($lookup, $merged));
    }

    /** Claim an ERP fetch row for the current store×ERP pair before push to Shopify. */
    public static function claimErpFetchForCurrentPair(string $entityType, array $keys): ?self
    {
        $existing = self::findForAccountStrict($entityType, $keys);
        if ($existing) {
            return $existing;
        }

        $ctx = app(\App\Services\ConnectorAccountContext::class);
        if (!$ctx->ecomAccountId() || !$ctx->erpAccountId()) {
            return self::findForErpFetch($entityType, $keys);
        }

        if (!self::pairAllowedForEntity($entityType, $ctx->ecomAccountId(), $ctx->erpAccountId())) {
            return null;
        }

        $fetchRow = self::findForErpFetch($entityType, $keys);
        if (!$fetchRow) {
            return null;
        }

        $fetchRow->update(self::currentAccountAttributes());

        return $fetchRow->fresh();
    }

    /** Create/update a row scoped to the current store×ERP pair when set. */
    public static function upsertWithAccount(string $entityType, array $keys, array $attributes): self
    {
        $accountAttrs = self::currentAccountAttributes();
        $lookup       = array_merge(
            ['entity_type' => $entityType],
            array_filter($keys, fn ($v) => $v !== null && $v !== '')
        );

        if ($accountAttrs === []) {
            return self::updateOrCreate($lookup, $attributes);
        }

        $lookupWithAccounts = array_merge($lookup, $accountAttrs);
        $merged             = array_merge($attributes, $accountAttrs);

        return self::updateOrCreate($lookupWithAccounts, $merged);
    }

    /**
     * Resolve the sync row for the current store×ERP pair (claims a store-level fetch row on first push).
     */
    public static function ensureForCurrentPair(string $entityType, array $keys): ?self
    {
        $existing = self::findForAccountStrict($entityType, $keys);
        if ($existing) {
            return $existing;
        }

        $ctx = app(\App\Services\ConnectorAccountContext::class);
        if (!$ctx->ecomAccountId()) {
            return self::findForAccount($entityType, $keys);
        }

        if ($ctx->erpAccountId()
            && !self::pairAllowedForEntity($entityType, $ctx->ecomAccountId(), $ctx->erpAccountId())) {
            return null;
        }

        $lookup = array_merge(
            ['entity_type' => $entityType],
            array_filter($keys, fn ($v) => $v !== null && $v !== '')
        );

        $fetchRow = self::query()
            ->where($lookup)
            ->where('ecom_account_id', $ctx->ecomAccountId())
            ->whereNull('erp_account_id')
            ->first();

        if ($fetchRow && $ctx->erpAccountId()) {
            $direction = in_array($fetchRow->last_sync_direction, ['erp_to_ecom'], true)
                ? 'erp_to_ecom'
                : 'ecom_to_erp';

            $erpTargetCount = $ctx->erpAccountIdsForEntityStore(
                $entityType,
                $direction,
                $ctx->ecomAccountId()
            )->count();

            if ($erpTargetCount > 1) {
                return self::create(array_merge(
                    $fetchRow->only([
                        'ecom_driver', 'ecom_id', 'ecom_handle', 'ecom_secondary_id',
                        'last_sync_direction', 'ecom_updated_at',
                    ]),
                    $lookup,
                    self::currentAccountAttributes(),
                    [
                        'erp_id'       => null,
                        'erp_driver'   => $fetchRow->erp_driver,
                        'ecom_status'  => in_array($fetchRow->ecom_status, ['sent', 'synced', 'success'], true)
                            ? 'pending'
                            : ($fetchRow->ecom_status ?? 'pending'),
                        'sync_message' => null,
                    ]
                ));
            }

            $fetchRow->update(['erp_account_id' => $ctx->erpAccountId()]);

            return $fetchRow->fresh();
        }

        if ($fetchRow) {
            return $fetchRow;
        }

        if (!$ctx->erpAccountId()) {
            return null;
        }

        $sibling = self::query()
            ->where($lookup)
            ->where('ecom_account_id', $ctx->ecomAccountId())
            ->orderByDesc('last_synced_at')
            ->first();

        if (!$sibling) {
            return null;
        }

        return self::create(array_merge(
            $sibling->only([
                'ecom_driver', 'ecom_id', 'ecom_handle', 'ecom_secondary_id',
                'last_sync_direction', 'ecom_updated_at',
            ]),
            $lookup,
            self::currentAccountAttributes(),
            [
                'erp_id'       => null,
                'erp_driver'   => $sibling->erp_driver,
                'ecom_status'  => 'pending',
                'sync_message' => null,
            ]
        ));
    }

    private static function pairAllowedForEntity(string $entityType, int $ecomAccountId, int $erpAccountId): bool
    {
        $ctx = app(\App\Services\ConnectorAccountContext::class);

        if ($ctx->isConfiguredEntityPair($entityType, 'ecom_to_erp', $ecomAccountId, $erpAccountId)
            || $ctx->isConfiguredEntityPair($entityType, 'erp_to_ecom', $ecomAccountId, $erpAccountId)) {
            return true;
        }

        return AccountPair::active()
            ->where('ecom_account_id', $ecomAccountId)
            ->where('erp_account_id', $erpAccountId)
            ->exists();
    }
}
