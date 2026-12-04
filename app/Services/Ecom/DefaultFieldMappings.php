<?php

namespace App\Services\Ecom;

use App\Models\AccountPair;
use App\Models\EcomAccount;
use App\Models\EntityDefinition;
use App\Models\ErpAccount;
use App\Models\ProductFieldConfig;
use App\Services\ConnectorRegistry;
use App\Services\SettingsService;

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
