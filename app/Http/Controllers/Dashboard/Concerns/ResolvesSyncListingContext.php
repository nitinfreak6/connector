<?php

namespace App\Http\Controllers\Dashboard\Concerns;

use App\Services\SettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Listing pages must follow Global Settings sync direction — not stale ?direction= URLs.
 */
trait ResolvesSyncListingContext
{
    /**
     * Strip ?direction= when sync mode is unidirectional (bookmark from bidirectional era).
     */
    protected function redirectIfStaleListingDirection(
        Request $request,
        string $entityType,
        string $routeName
    ): ?RedirectResponse {
        $settings = app(SettingsService::class);
        $syncMode = $settings->syncModeForEntity($entityType);

        if ($syncMode === 'bidirectional' || !$request->has('direction')) {
            return null;
        }

        $query = $request->query();
        unset($query['direction']);

        return redirect()->route($routeName, $query);
    }

    /** @return array<string, mixed> */
    protected function syncListingFilters(Request $request, string $entityType): array
    {
        $settings  = app(SettingsService::class);
        $syncMode  = $settings->syncModeForEntity($entityType);
        $direction = $settings->listDirectionForEntity($entityType, $request->input('direction'));

        return [
            'syncMode'        => $syncMode,
            'direction'       => $direction,
            'isErpToEcomList' => $settings->isErpToEcomList($entityType, $request->input('direction')),
            'search'          => $request->input('search', ''),
            'status'          => $request->input('status', 'all'),
            'perPage'         => (int) $request->input('per_page', 25),
            'erpDisplayName'  => $settings->erpDisplayName(),
            'ecomDisplayName' => $settings->ecomDisplayName(),
            'ecomDriver'      => $settings->ecomDriver(),
            'erpDriver'       => $settings->erpDriver(),
        ];
    }
}
