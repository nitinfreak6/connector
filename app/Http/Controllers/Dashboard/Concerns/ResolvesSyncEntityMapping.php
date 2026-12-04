<?php

namespace App\Http\Controllers\Dashboard\Concerns;

use App\Models\SyncMapping;
use Illuminate\Http\Request;

trait ResolvesSyncEntityMapping
{
    /** @return array{ecom_account_id: ?int, erp_account_id: ?int} */
    protected function accountIdsFromRequest(Request $request): array
    {
        $ecom = $request->query('ecom_account_id') ?? $request->input('ecom_account_id');
        $erp  = $request->query('erp_account_id') ?? $request->input('erp_account_id');

        return [
            'ecom_account_id' => is_numeric($ecom) ? (int) $ecom : null,
            'erp_account_id'  => is_numeric($erp) ? (int) $erp : null,
        ];
    }

    protected function bindAccountContextFromRequest(Request $request): void
    {
        $ids = $this->accountIdsFromRequest($request);
        SyncMapping::bindAccountPair($ids['ecom_account_id'], $ids['erp_account_id']);
    }

    protected function resolveEntityMapping(
        string $entityType,
        string $id,
        ?array $directions = null,
        ?Request $request = null,
        ?string $preferIdKey = null,
    ): ?SyncMapping {
        $ecomAccountId = null;
        $erpAccountId  = null;

        if ($request) {
            $ids           = $this->accountIdsFromRequest($request);
            $ecomAccountId = $ids['ecom_account_id'];
            $erpAccountId  = $ids['erp_account_id'];
        }

        return SyncMapping::resolveEntityRow(
            $entityType,
            $id,
            $directions,
            $ecomAccountId,
            $erpAccountId,
            $preferIdKey,
        );
    }

    /** @return array<string, int> */
    protected function accountQueryParams(?SyncMapping $mapping): array
    {
        if (!$mapping) {
            return [];
        }

        $params = [];

        if ($mapping->ecom_account_id) {
            $params['ecom_account_id'] = (int) $mapping->ecom_account_id;
        }

        if ($mapping->erp_account_id) {
            $params['erp_account_id'] = (int) $mapping->erp_account_id;
        }

        return $params;
    }
}
