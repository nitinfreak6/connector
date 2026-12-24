<?php

namespace App\Services;

use App\Models\AccountPair;
use App\Models\EcomAccount;
use App\Models\ErpAccount;
use App\Models\ProductFieldConfig;
use Illuminate\Support\Collection;

/**
 * Multi-account runtime scope: (ecom store + ERP account) pairs from field config only.
 */
class ConnectorAccountContext
{
    private ?EcomAccount $ecomAccount = null;
    private ?ErpAccount $erpAccount = null;
    /** Shop type a run or a screen is working on while no account is selected. */
    private ?string $ecomDriverScope = null;

    public function ecomDriverScope(): ?string
    {
        return $this->ecomDriverScope;
    }

    public function setEcomDriverScope(?string $driver): void
    {
        $this->ecomDriverScope = $driver ?: null;
    }

    public function withEcomDriver(string $driver, callable $callback): mixed
    {
        $previous = $this->ecomDriverScope;
        $this->setEcomDriverScope($driver);

        try {
            return $callback();
        } finally {
            $this->ecomDriverScope = $previous;
        }
    }

    /**
     * Shop types to sync and to offer on screen: the one from Global Settings,
     * then every other one that has an active account.
     *
     * @return list<string>
     */
    public function activeEcomDrivers(): array
    {
        $registry = app(ConnectorRegistry::class);

        return EcomAccount::active()->distinct()->orderBy('driver')->pluck('driver')
            ->prepend(app(SettingsService::class)->primaryEcomDriver())
            ->map(fn ($driver) => strtolower(trim((string) $driver)))
            ->unique()
            ->filter(fn (string $driver) => $registry->hasAdapter($driver))
            ->values()
            ->all();
    }

    /** @var list<bool> per running job: did it take over a queued selection */
    private array $jobRestores = [];

    /**
     * What a queued job needs to work on the same shop type and accounts.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return array_filter([
            'ecom_driver'     => $this->ecomAccount?->driver ?: $this->ecomDriverScope,
            'ecom_account_id' => $this->ecomAccount?->id,
            'erp_account_id'  => $this->erpAccount?->id,
        ]);
    }

    /** Before a job: a queue worker has nothing selected, so take over what was queued with it. */
    public function enterJob(array $snapshot): void
    {
        $restore = $snapshot !== [] && $this->snapshot() === [];
        $this->jobRestores[] = $restore;

        if (!$restore) {
            return;
        }

        $this->ecomDriverScope = $snapshot['ecom_driver'] ?? null;
        $this->ecomAccount     = isset($snapshot['ecom_account_id']) ? EcomAccount::find($snapshot['ecom_account_id']) : null;
        $this->erpAccount      = isset($snapshot['erp_account_id']) ? ErpAccount::find($snapshot['erp_account_id']) : null;
    }

    public function leaveJob(): void
    {
        if (array_pop($this->jobRestores)) {
            $this->clear();
            $this->ecomDriverScope = null;
        }
    }

    public function ecomAccount(): ?EcomAccount
    {
        return $this->ecomAccount;
    }

    public function erpAccount(): ?ErpAccount
    {
        return $this->erpAccount;
    }

    public function ecomAccountId(): ?int
    {
        return $this->ecomAccount?->id;
    }

    public function erpAccountId(): ?int
    {
        return $this->erpAccount?->id;
    }

    public function setEcomAccount(?EcomAccount $account): void
    {
        $this->ecomAccount = $account;
    }

    public function setErpAccount(?ErpAccount $account): void
    {
        $this->erpAccount = $account;
    }

    public function setPairIds(int $ecomAccountId, int $erpAccountId): void
    {
        $this->ecomAccount = EcomAccount::find($ecomAccountId);
        $this->erpAccount  = ErpAccount::find($erpAccountId);
    }

    public function clear(): void
    {
        $this->ecomAccount = null;
        $this->erpAccount  = null;
    }

    public function usesAccounts(): bool
    {
        return EcomAccount::active()->exists() || ErpAccount::active()->exists();
    }

    public function hasMultipleAccounts(): bool
    {
        return $this->configuredPairs()->count() > 1
            || EcomAccount::active()->count() > 1
            || ErpAccount::active()->count() > 1;
    }

    /**
     * Distinct (ecom, erp) pairs for an entity from field config only.
     *
     * @return Collection<int, object{ecom_account_id: int, erp_account_id: int}>
     */
    public function configuredEntityPairs(string $entityType, string $direction): Collection
    {
        return $this->queryFieldConfigPairs()
            ->filter(fn ($pair) => $this->pairMatchesEntityDirection($pair, $entityType, $direction))
            ->values();
    }

    /**
     * Store×ERP pairs for push: field config plus active account pairs (deduped).
     *
     * @return Collection<int, object{ecom_account_id: int, erp_account_id: int}>
     */
    public function activePushPairs(string $entityType, string $direction): Collection
    {
        $configured = $this->configuredEntityPairs($entityType, $direction);

        if (!AccountPair::query()->exists()) {
            return $configured;
        }

        // Only the shop type and ERP in view: another shop type's pair must not join in.
        $settings = app(SettingsService::class);

        $fromAccountPairs = AccountPair::active()
            ->whereIn('ecom_account_id', EcomAccount::active()->forDriver($settings->ecomDriver())->pluck('id'))
            ->whereIn('erp_account_id', ErpAccount::active()->forDriver($settings->erpDriver())->pluck('id'))
            ->get()
            ->map(fn ($pair) => (object) [
                'ecom_account_id' => (int) $pair->ecom_account_id,
                'erp_account_id'  => (int) $pair->erp_account_id,
            ]);

        return $configured
            ->merge($fromAccountPairs)
            ->unique(fn ($pair) => $pair->ecom_account_id . ':' . $pair->erp_account_id)
            ->values();
    }

    public function isConfiguredEntityPair(
        string $entityType,
        string $direction,
        int $ecomAccountId,
        int $erpAccountId
    ): bool {
        return $this->configuredEntityPairs($entityType, $direction)->contains(
            fn ($pair) => $pair->ecom_account_id === $ecomAccountId
                && $pair->erp_account_id === $erpAccountId
        );
    }

    /** @return Collection<int, int> Distinct ERP account ids configured for a store (any count). */
    public function erpAccountIdsForEntityStore(
        string $entityType,
        string $direction,
        int $ecomAccountId
    ): Collection {
        return $this->configuredEntityPairs($entityType, $direction)
            ->where('ecom_account_id', $ecomAccountId)
            ->pluck('erp_account_id')
            ->unique()
            ->values();
    }

    /**
     * Single ERP for a store only when field config defines exactly one target.
     * Returns null when multiple ERPs are configured (caller must use explicit pair context).
     */
    public function erpAccountIdForEntityStore(string $entityType, string $direction, int $ecomAccountId): ?int
    {
        $erpIds = $this->erpAccountIdsForEntityStore($entityType, $direction, $ecomAccountId);

        if ($erpIds->count() === 1) {
            return (int) $erpIds->first();
        }

        if ($erpIds->isEmpty()) {
            $pair = AccountPair::active()
                ->where('ecom_account_id', $ecomAccountId)
                ->first();

            return $pair?->erp_account_id ? (int) $pair->erp_account_id : null;
        }

        return null;
    }

    /**
     * Resolve which ERP account should receive a push for a store.
     * When field config lists multiple ERP targets, Account Pair must match one of them.
     */
    public function resolvePushErpAccountForStore(string $entityType, string $direction, int $ecomAccountId): ?int
    {
        $configuredErps = $this->erpAccountIdsForEntityStore($entityType, $direction, $ecomAccountId);

        if ($configuredErps->count() === 1) {
            return (int) $configuredErps->first();
        }

        if ($configuredErps->isEmpty()) {
            $pair = AccountPair::active()
                ->where('ecom_account_id', $ecomAccountId)
                ->first();

            return $pair?->erp_account_id ? (int) $pair->erp_account_id : null;
        }

        $accountPair = AccountPair::active()
            ->where('ecom_account_id', $ecomAccountId)
            ->first();

        if ($accountPair && $configuredErps->contains($accountPair->erp_account_id)) {
            return (int) $accountPair->erp_account_id;
        }

        return null;
    }

    /** Human-readable list of configured ERP targets for a store (for error messages). */
    public function configuredErpTargetLabelsForStore(string $entityType, string $direction, int $ecomAccountId): string
    {
        return $this->configuredEntityPairs($entityType, $direction)
            ->where('ecom_account_id', $ecomAccountId)
            ->map(fn ($pair) => ErpAccount::find($pair->erp_account_id)?->displayLabel() ?? "ERP #{$pair->erp_account_id}")
            ->unique()
            ->values()
            ->join(', ');
    }

    /**
     * E-commerce store paired with an ERP account in field config (erp→ecom push).
     */
    public function ecomAccountIdForEntityErp(string $entityType, string $direction, int $erpAccountId): ?int
    {
        $ecomIds = $this->configuredEntityPairs($entityType, $direction)
            ->where('erp_account_id', $erpAccountId)
            ->pluck('ecom_account_id')
            ->unique()
            ->values();

        if ($ecomIds->isEmpty()) {
            return null;
        }

        return (int) $ecomIds->first();
    }

    /**
     * Distinct (ecom, erp) product pairs from product field config only (ecom_to_erp).
     *
     * @return Collection<int, object{ecom_account_id: int, erp_account_id: int}>
     */
    public function configuredProductPairs(): Collection
    {
        return $this->configuredEntityPairs('product', 'ecom_to_erp');
    }

    public function isConfiguredProductPair(int $ecomAccountId, int $erpAccountId): bool
    {
        return $this->isConfiguredEntityPair('product', 'ecom_to_erp', $ecomAccountId, $erpAccountId);
    }

    /** @deprecated Prefer erpAccountIdForEntityStore() — only valid when a single ERP is configured. */
    public function erpAccountIdForProductStore(int $ecomAccountId): ?int
    {
        return $this->erpAccountIdForEntityStore('product', 'ecom_to_erp', $ecomAccountId);
    }

    /**
     * Run once per distinct ecom store from entity field config (fetch — no ERP loop).
     */
    public function runForEachConfiguredEntityStore(
        string $entityType,
        string $direction,
        callable $callback
    ): void {
        $ecomIds = $this->configuredEntityPairs($entityType, $direction)
            ->pluck('ecom_account_id')
            ->merge($this->activePushPairs($entityType, $direction)->pluck('ecom_account_id'))
            ->unique()
            ->values();

        if ($ecomIds->isEmpty()) {
            $this->runForEachConfiguredEcomStore($callback);

            return;
        }

        foreach ($ecomIds as $ecomId) {
            $this->setEcomAccount(EcomAccount::find($ecomId));
            $this->setErpAccount(null);

            try {
                $callback($this->ecomAccount());
            } finally {
                $this->clear();
            }
        }
    }

    /**
     * Run once per distinct ERP account in entity field config (fetch from ERP).
     */
    public function runForEachConfiguredEntityErpAccount(
        string $entityType,
        string $direction,
        callable $callback
    ): void {
        $erpIds = $this->configuredEntityPairs($entityType, $direction)
            ->pluck('erp_account_id')
            ->unique()
            ->values();

        if ($erpIds->isEmpty()) {
            foreach ($this->activeErpAccounts(app(SettingsService::class)->erpDriver()) as $erp) {
                $this->clear();
                $this->setErpAccount($erp);

                try {
                    $callback($erp);
                } finally {
                    $this->clear();
                }
            }

            return;
        }

        foreach ($erpIds as $erpAccountId) {
            $this->clear();
            $this->setErpAccount(ErpAccount::find((int) $erpAccountId));

            try {
                $callback($this->erpAccount);
            } finally {
                $this->clear();
            }
        }
    }

    /**
     * Run once per entity field-config (store×ERP) pair (push / ERP-scoped fetch).
     */
    public function runForEachConfiguredEntityPair(
        string $entityType,
        string $direction,
        callable $callback
    ): void {
        $pairs = $this->configuredEntityPairs($entityType, $direction);

        if ($pairs->isNotEmpty()) {
            foreach ($pairs as $pair) {
                $this->setPairIds($pair->ecom_account_id, $pair->erp_account_id);

                try {
                    $callback($pair);
                } finally {
                    $this->clear();
                }
            }

            return;
        }

        $this->runForEachActivePair($callback);
    }

    /**
     * All distinct (ecom, erp) pairs from field config (every entity / direction).
     *
     * @return Collection<int, object{ecom_account_id: int, erp_account_id: int}>
     */
    public function configuredPairs(): Collection
    {
        return $this->queryFieldConfigPairs();
    }

    /** @return Collection<int, object{ecom_account_id: int, erp_account_id: int, entity_type: string, direction: string}> */
    private function queryFieldConfigPairs(): Collection
    {
        $settings = app(SettingsService::class);

        return ProductFieldConfig::query()
            ->active()
            ->where('ecom_driver', $settings->ecomDriver())
            ->where('erp_driver', $settings->erpDriver())
            ->whereNotNull('ecom_account_id')
            ->whereNotNull('erp_account_id')
            ->select('ecom_account_id', 'erp_account_id', 'entity_type', 'direction')
            ->distinct()
            ->get()
            ->map(fn ($row) => (object) [
                'ecom_account_id' => (int) $row->ecom_account_id,
                'erp_account_id'  => (int) $row->erp_account_id,
                'entity_type'     => (string) $row->entity_type,
                'direction'       => (string) $row->direction,
            ])
            ->filter(function ($pair) use ($settings) {
                $ecom = EcomAccount::active()
                    ->forDriver($settings->ecomDriver())
                    ->find($pair->ecom_account_id);
                $erp = ErpAccount::active()
                    ->forDriver($settings->erpDriver())
                    ->find($pair->erp_account_id);

                return $ecom && $erp;
            })
            ->unique(fn ($row) => $row->ecom_account_id . ':' . $row->erp_account_id . ':' . $row->entity_type . ':' . $row->direction)
            ->values();
    }

    private function pairMatchesEntityDirection(object $pair, string $entityType, string $direction): bool
    {
        return ($pair->entity_type ?? '') === $entityType
            && ($pair->direction ?? '') === $direction;
    }

    /** @return Collection<int, EcomAccount> */
    public function activeEcomAccounts(string $driver): Collection
    {
        return EcomAccount::active()
            ->forDriver($driver)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();
    }

    /** @return Collection<int, ErpAccount> */
    public function activeErpAccounts(string $driver): Collection
    {
        return ErpAccount::active()
            ->forDriver($driver)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();
    }

    public function runForEachConfiguredProductStore(callable $callback): void
    {
        $this->runForEachConfiguredEntityStore('product', 'ecom_to_erp', $callback);
    }

    public function runForEachConfiguredProductPair(callable $callback): void
    {
        $this->runForEachConfiguredEntityPair('product', 'ecom_to_erp', $callback);
    }

    /**
     * Run callback once per distinct ecom store that appears in any field config row.
     */
    public function runForEachConfiguredEcomStore(callable $callback): void
    {
        $ecomIds = $this->configuredPairs()
            ->pluck('ecom_account_id')
            ->unique()
            ->values();

        if ($ecomIds->isEmpty()) {
            $ecomIds = $this->activeEcomAccounts(app(SettingsService::class)->ecomDriver())->pluck('id');
        }

        if ($ecomIds->isEmpty()) {
            $callback(null);

            return;
        }

        foreach ($ecomIds as $ecomId) {
            $this->setEcomAccount(EcomAccount::find($ecomId));
            $this->setErpAccount(null);

            try {
                $callback($this->ecomAccount());
            } finally {
                $this->clear();
            }
        }
    }

    /**
     * Run callback once per (ecom, erp) pair from field config (legacy / non-entity callers).
     */
    public function runForEachActivePair(callable $callback): void
    {
        $pairs = $this->configuredPairs()
            ->map(fn ($pair) => (object) [
                'ecom_account_id' => $pair->ecom_account_id,
                'erp_account_id'  => $pair->erp_account_id,
            ])
            ->unique(fn ($row) => $row->ecom_account_id . ':' . $row->erp_account_id)
            ->values();

        if ($pairs->isNotEmpty()) {
            foreach ($pairs as $pair) {
                $this->setPairIds($pair->ecom_account_id, $pair->erp_account_id);

                try {
                    $callback($pair);
                } finally {
                    $this->clear();
                }
            }

            return;
        }

        $this->runForEachActiveEcomAccount($callback);
    }

    /** @deprecated Use runForEachActivePair() */
    public function runForEachActiveEcomAccount(callable $callback): void
    {
        $accounts = $this->activeEcomAccounts(app(SettingsService::class)->ecomDriver());

        if ($accounts->isEmpty()) {
            $callback(null);

            return;
        }

        foreach ($accounts as $ecom) {
            $this->setEcomAccount($ecom);
            $this->setErpAccount($this->resolveDefaultErpAccount());

            try {
                $callback($ecom);
            } finally {
                $this->clear();
            }
        }
    }

    public function bindFromShopDomain(?string $shopDomain): void
    {
        $shopDomain = trim((string) $shopDomain);

        if ($shopDomain === '') {
            return;
        }

        $shopHandle = strtolower(preg_replace('/\.myshopify\.com$/', '', $shopDomain));

        $account = EcomAccount::active()
            ->forDriver(app(SettingsService::class)->ecomDriver())
            ->where(function ($query) use ($shopHandle, $shopDomain) {
                $query->whereRaw('LOWER(shop) = ?', [$shopHandle])
                    ->orWhereRaw('LOWER(shop) = ?', [strtolower($shopDomain)]);
            })
            ->first();

        if (!$account) {
            return;
        }

        $this->setEcomAccount($account);

        $erpIds = $this->configuredPairs()
            ->where('ecom_account_id', $account->id)
            ->pluck('erp_account_id')
            ->unique()
            ->values();

        if ($erpIds->count() === 1) {
            $this->setErpAccount(ErpAccount::find((int) $erpIds->first()));
        }
    }

    /** @return array<string, int> */
    public function accountKey(): array
    {
        $keys = [];

        if ($this->ecomAccountId()) {
            $keys['ecom_account_id'] = $this->ecomAccountId();
        }

        if ($this->erpAccountId()) {
            $keys['erp_account_id'] = $this->erpAccountId();
        }

        return $keys;
    }

    /** @return array<string, int> */
    public function ecomAccountKey(): array
    {
        return $this->ecomAccountId()
            ? ['ecom_account_id' => $this->ecomAccountId()]
            : [];
    }

    public function pairLabel(): ?string
    {
        $ecom = $this->ecomAccount;
        $erp  = $this->erpAccount;

        if (!$ecom && !$erp) {
            return null;
        }

        $ecomLabel = $ecom ? ($ecom->name ?: $ecom->shopHandle()) : 'Ecom';
        $erpLabel  = $erp ? $erp->displayLabel() : 'ERP';

        return "{$ecomLabel} → {$erpLabel}";
    }

    private function resolveDefaultErpAccount(): ?ErpAccount
    {
        return ErpAccount::active()
            ->forDriver(app(SettingsService::class)->erpDriver())
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->first();
    }
}
