<?php

use App\Models\EcomAccount;
use App\Models\ProductFieldConfig;
use App\Services\ConnectorRegistry;
use Illuminate\Database\Migrations\Migration;

/**
 * 3PL accounts created before HSN, price, tax rate and payment method existed
 * get those starting mappings added. Only these rows are added, and only to
 * groups that already have mappings; nothing else in Field Config is touched.
 */
return new class extends Migration
{
    private const NEW_FIELDS = [
        'hsn', 'price', 'tax_rate', 'payment_method', 'line_items.hsn', 'line_items.tax_rate',
    ];

    public function up(): void
    {
        $registry = app(ConnectorRegistry::class);

        foreach (EcomAccount::all() as $account) {
            $key = $registry->defaultMappingsKey((string) $account->driver);
            if ($key === null) {
                continue;
            }

            foreach ((array) config($key, []) as $erpDriver => $groups) {
                foreach ((array) $groups as $group => $rows) {
                    [$entityType, $direction] = explode('|', $group);

                    $pair = [
                        'entity_type'     => $entityType,
                        'direction'       => $direction,
                        'ecom_driver'     => $account->driver,
                        'erp_driver'      => $erpDriver,
                        'ecom_account_id' => $account->id,
                    ];

                    $existing = ProductFieldConfig::where($pair)->get();
                    if ($existing->isEmpty()) {
                        continue;
                    }

                    $template = $existing->first();
                    $next     = (int) $existing->max('sort_order');

                    foreach ($rows as $row) {
                        [$scope, $erpField, $ecomField, $transform, $default, $type] = $row + [3 => null, 4 => null, 5 => 'default'];

                        if (!in_array($ecomField, self::NEW_FIELDS, true)
                            || $existing->contains(fn ($c) => $c->scope === $scope && $c->ecom_field === $ecomField)) {
                            continue;
                        }

                        ProductFieldConfig::create($pair + [
                            'erp_account_id'   => $template->erp_account_id,
                            'scope'            => $scope,
                            'erp_field'        => $erpField,
                            'erp_field_label'  => $erpField,
                            'ecom_field'       => $ecomField,
                            'ecom_field_label' => $ecomField,
                            'transform'        => $transform,
                            'default_value'    => $default,
                            'field_type'       => $type,
                            'is_active'        => true,
                            'sort_order'       => $next += 10,
                        ]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        // The added rows cannot be told apart from rows edited by hand; nothing to undo.
    }
};
