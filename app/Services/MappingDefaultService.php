<?php

namespace App\Services;

use App\Models\ChannelMapping;

/**
 * Per-account fallbacks for warehouse and category when channel_mappings has no matching row.
 * ERP account: defaults used on ecom → erp sync.
 * Ecom account: defaults used on erp → ecom sync.
 */
class MappingDefaultService
{
    public const TYPES = [
        ChannelMapping::TYPE_WAREHOUSE,
        ChannelMapping::TYPE_CATEGORY,
    ];

    /** ERP-side default — ecom → erp when lookup finds no mapping. */
    public function erpDefault(string $type): ?string
    {
        $type = strtolower(trim($type));

        if (!in_array($type, self::TYPES, true)) {
            return null;
        }

        $account = app(ConnectorAccountContext::class)->erpAccount();
        if ($account === null) {
            return null;
        }

        if ($type === ChannelMapping::TYPE_WAREHOUSE) {
            $value = trim((string) ($account->warehouse ?? ''));

            return $value !== '' ? $value : null;
        }

        $value = trim((string) ($account->default_mapping_category ?? ''));

        return $value !== '' ? $value : null;
    }

    /** Ecom-side default — erp → ecom when lookup finds no mapping. */
    public function ecomDefault(string $type): ?string
    {
        $type = strtolower(trim($type));

        if (!in_array($type, self::TYPES, true)) {
            return null;
        }

        $account = app(ConnectorAccountContext::class)->ecomAccount();
        if ($account === null) {
            return null;
        }

        $column = $type === ChannelMapping::TYPE_WAREHOUSE
            ? 'default_mapping_warehouse'
            : 'default_mapping_category';

        $value = trim((string) ($account->{$column} ?? ''));

        return $value !== '' ? $value : null;
    }

    public function supports(string $type): bool
    {
        return in_array(strtolower(trim($type)), self::TYPES, true);
    }
}
