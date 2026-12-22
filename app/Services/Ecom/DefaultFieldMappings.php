<?php

namespace App\Services\Ecom;

use App\Models\AccountPair;
use App\Models\ChannelMapping;
use App\Models\EcomAccount;
use App\Models\EntityDefinition;
use App\Models\ErpAccount;
use App\Models\ProductFieldConfig;
use App\Models\SyncMapping;
use App\Services\ConnectorAccountContext;
use App\Services\ConnectorRegistry;
use App\Services\Erp\ErpInterface;
use App\Services\SettingsService;
use App\Services\Sync\SyncEntityState;
use Illuminate\Support\Facades\Log;

/**
 * Writes a driver's starting field mappings as normal Field Config rows.
 *
 * Which rows exist is data: the driver names a config key in
 * config/connectors.php ('default_mappings') and the rows live there per ERP.
 *
 * Field configs are tied to an account pair, so they are created when an
 * account is saved. A group (entity + direction) that already has rows for the
 * pair is left alone, so edits made in Field Config are never overwritten.
 */
class DefaultFieldMappings
{
    /** Set when the warehouse could not be mapped because the ERP did not answer. */
    public ?string $warning = null;

    public function __construct(
        private readonly ConnectorRegistry $registry,
        private readonly SettingsService $settings,
    ) {}

    /**
     * @return int|null Rows created, or null when there is no ERP account to pair with.
     */
    public function installFor(EcomAccount $account): ?int
    {
        $erpDriver = $this->settings->erpDriver();
        $groups    = $this->groupsFor((string) $account->driver, $erpDriver);

        if ($groups === []) {
            return 0;
        }

        $erp = $this->erpAccountFor($account, $erpDriver);

        if ($erp === null) {
            return null;
        }

        $created = 0;

        // The account is already saved and the field mappings need no ERP call.
        $this->warning = null;
        try {
            $this->installWarehouseMapping($account, $erp);
        } catch (\Throwable $e) {
            $this->warning = $e->getMessage();
            Log::warning("Warehouse mapping for account #{$account->id} skipped: {$this->warning}");
        }

        foreach ($groups as $group => $rows) {
            [$entityType, $direction] = explode('|', $group);

            $pair = [
                'entity_type'     => $entityType,
                'direction'       => $direction,
                'ecom_driver'     => $account->driver,
                'erp_driver'      => $erpDriver,
                'ecom_account_id' => $account->id,
                'erp_account_id'  => $erp->id,
            ];

            if (ProductFieldConfig::where($pair)->exists()) {
                continue;
            }

            // An entity with mappings has to be switched on to be usable.
            EntityDefinition::where('entity_type', $entityType)->update(['is_active' => true]);

            foreach ($rows as $index => $row) {
                [$scope, $erpField, $ecomField, $transform, $default, $type] = $row + [3 => null, 4 => null, 5 => 'default'];

                ProductFieldConfig::create($pair + [
                    'scope'            => $scope,
                    'erp_field'        => $erpField,
                    'erp_field_label'  => $erpField,
                    'ecom_field'       => $ecomField,
                    'ecom_field_label' => $ecomField,
                    'transform'        => $transform,
                    'default_value'    => $default,
                    'field_type'       => $type,
                    'is_active'        => true,
                    'sort_order'       => ($index + 1) * 10,
                ]);
                $created++;
            }
        }

        return $created;
    }

    /**
     * A 3PL reports stock for all its locations as one ("3PL"). Map that to the
     * ERP's main stock location, so fetched stock can be written without a manual
     * Mappings -> Warehouse step. Skipped when the driver has no such single
     * location, when the account already has a warehouse mapping, or when the ERP
     * has no default stock location.
     */
    public function installWarehouseMapping(EcomAccount $account, ErpAccount $erp): bool
    {
        $class = $this->registry->adapterClass((string) $account->driver);

        if ($class === null || !method_exists($class, 'defaultLocationId')) {
            return false;
        }

        $external = (string) app($class)->defaultLocationId();

        // Each ERP the account is paired with needs its own row (location ids differ per database).
        $exists = ChannelMapping::where([
            'type'            => ChannelMapping::TYPE_WAREHOUSE,
            'ecom_account_id' => $account->id,
        ])->where(fn ($q) => $q->where('erp_account_id', $erp->id)->orWhereNull('erp_account_id'))->exists();

        if ($exists || $external === '') {
            return false;
        }

        [$locationId, $label] = $this->erpStockLocation($account, $erp);

        if ($locationId === null) {
            return false;
        }

        ChannelMapping::create([
            'type'            => ChannelMapping::TYPE_WAREHOUSE,
            'channel'         => ChannelMapping::CHANNEL_SHOPIFY,
            'ecom_account_id' => $account->id,
            'erp_account_id'  => $erp->id,
            'odoo_id'         => (string) $locationId,
            'odoo_label'      => $label,
            'external_id'     => $external,
            'external_label'  => config("connectors.ecom.{$account->driver}.label", $external) . ' warehouse',
            'is_active'       => true,
        ]);

        return true;
    }

    /**
     * Point an account's existing warehouse mapping at the ERP stock location the
     * driver is configured to use (the 3PL's own location, see
     * connectors.ecom.<driver>.erp_stock_location). Used for accounts set up before
     * that location existed. Returns the location label, or null when nothing changed.
     */
    public function moveWarehouseMapping(EcomAccount $account, ErpAccount $erp): ?string
    {
        $mapping = ChannelMapping::where([
            'type'            => ChannelMapping::TYPE_WAREHOUSE,
            'ecom_account_id' => $account->id,
            'erp_account_id'  => $erp->id,
        ])->first();

        if ($mapping === null) {
            return null;
        }

        [$locationId, $label] = $this->erpStockLocation($account, $erp);

        if ($locationId === null || (string) $mapping->odoo_id === (string) $locationId) {
            return null;
        }

        $old = (string) $mapping->odoo_id;
        $mapping->update(['odoo_id' => (string) $locationId, 'odoo_label' => $label]);
        $this->resendStock($account, $erp, $old);

        return (string) $label;
    }

    /**
     * Unchanged stock is normally not written again, so after a location move the
     * moved account, and any account that shared the old location, write theirs anew.
     */
    private function resendStock(EcomAccount $account, ErpAccount $erp, string $oldLocation): void
    {
        $sharing = ChannelMapping::where([
            'type'           => ChannelMapping::TYPE_WAREHOUSE,
            'erp_account_id' => $erp->id,
            'odoo_id'        => $oldLocation,
        ])->pluck('ecom_account_id')->push($account->id);

        SyncMapping::where('entity_type', 'inventory')
            ->where('erp_account_id', $erp->id)
            ->whereIn('ecom_account_id', $sharing)
            ->whereIn('ecom_status', SyncEntityState::SYNCED_ALIASES)
            ->update(['ecom_status' => SyncEntityState::STATUS_UPDATED]);
    }

    /**
     * Where the driver's stock goes in the ERP: its own location under the stock
     * location of the account's order warehouse (else the main one) when configured
     * and the ERP can create one, else the main stock location. The ERP is read
     * through the account pair's connection; the current account selection is put
     * back afterwards.
     *
     * @return array{0: ?int, 1: ?string} location id and label
     */
    private function erpStockLocation(EcomAccount $account, ErpAccount $erp): array
    {
        $context  = app(ConnectorAccountContext::class);
        $previous = [$context->ecomAccount(), $context->erpAccount()];
        $context->setPairIds($account->id, $erp->id);

        try {
            $erpAdapter = app(ErpInterface::class);
            $own        = trim((string) config("connectors.ecom.{$account->driver}.erp_stock_location", ''));

            $warehouse  = ChannelMapping::where([
                'type'            => ChannelMapping::TYPE_ORDER_WAREHOUSE,
                'ecom_account_id' => $account->id,
                'erp_account_id'  => $erp->id,
            ])->value('odoo_id');
            $parent     = $warehouse === null || !method_exists($erpAdapter, 'warehouses') ? null
                : (collect($erpAdapter->warehouses())->firstWhere('id', (string) $warehouse)['stock_location_id'] ?? null);

            $locationId = $own !== '' && method_exists($erpAdapter, 'ensureStockLocation') ? $erpAdapter->ensureStockLocation($own, $parent) : null;
            $locationId ??= $parent;
            $locationId ??= method_exists($erpAdapter, 'mainStockLocationId') ? $erpAdapter->mainStockLocationId() : null;
            $label      = $locationId === null ? null : (collect($erpAdapter->getMappingOptions(ChannelMapping::TYPE_WAREHOUSE))
                ->firstWhere('id', (string) $locationId)['label'] ?? (string) $locationId);
        } finally {
            $context->setEcomAccount($previous[0]);
            $context->setErpAccount($previous[1]);
        }

        return [$locationId, $label];
    }

    /** @return array<string, list<array<int, ?string>>> */
    private function groupsFor(string $ecomDriver, string $erpDriver): array
    {
        $key = $this->registry->defaultMappingsKey($ecomDriver);

        return $key === null ? [] : (array) config("{$key}.{$erpDriver}", []);
    }

    private function erpAccountFor(EcomAccount $account, string $erpDriver): ?ErpAccount
    {
        $paired = AccountPair::active()->where('ecom_account_id', $account->id)->value('erp_account_id');
        $query  = ErpAccount::active()->forDriver($erpDriver);

        return ($paired ? (clone $query)->find($paired) : null)
            ?? $query->orderByDesc('is_default')->first();
    }
}
