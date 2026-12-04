<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\ChannelMapping;
use App\Models\EcomAccount;
use App\Models\ErpAccount;
use App\Services\ConnectorAccountContext;
use App\Services\Erp\ErpInterface;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class MappingController extends Controller
{
    private array $validTypes;

    public function __construct(private readonly SettingsService $settings)
    {
        $this->validTypes = array_keys(ChannelMapping::typeLabels());
    }

    /**
     * Show mappings for a given type.
     */
    public function index(Request $request, string $type): View
    {
        abort_unless(in_array($type, $this->validTypes), 404);
        $this->assertMappingTypeEnabled($type);

        $channel  = $request->query('channel', 'all');
        $search   = $request->query('search');
        $perPage  = (int) $request->query('per_page', 20);

        $ecomAccounts = EcomAccount::where('driver', $this->settings->ecomDriver())
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        $ecomAccountId = $request->query('ecom_account_id');
        $erpAccountId  = $request->query('erp_account_id');

        $erpAccounts = ErpAccount::where('driver', $this->settings->erpDriver())
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        $query = ChannelMapping::ofType($type)
            ->when($channel !== 'all', fn ($q) => $q->forChannel($channel))
            ->when($ecomAccountId !== null && $ecomAccountId !== '', function ($q) use ($ecomAccountId) {
                $q->where('ecom_account_id', (int) $ecomAccountId);
            })
            ->when($erpAccountId !== null && $erpAccountId !== '', function ($q) use ($erpAccountId) {
                $q->where('erp_account_id', (int) $erpAccountId);
            })
            ->when($search, fn ($q) => $q->where(function ($q) use ($search) {
                $q->where('odoo_label', 'like', "%{$search}%")
                  ->orWhere('external_label', 'like', "%{$search}%")
                  ->orWhere('odoo_id', 'like', "%{$search}%")
                  ->orWhere('external_id', 'like', "%{$search}%");
            }))
            ->orderBy('odoo_label');

        $mappings = $query->with(['ecomAccount', 'erpAccount'])->paginate($perPage)->withQueryString();
        $labels   = ChannelMapping::typeLabels();
        $icons    = ChannelMapping::typeIcons();
		
		$typeNoun = ucfirst($type);

        $defaultEcomAccountId = ($ecomAccountId !== null && $ecomAccountId !== '')
            ? (string) $ecomAccountId
            : (string) ($ecomAccounts->firstWhere('is_default', true)?->id ?? $ecomAccounts->first()?->id ?? '');

        $defaultErpAccountId = ($erpAccountId !== null && $erpAccountId !== '')
            ? (string) $erpAccountId
            : (string) ($erpAccounts->firstWhere('is_default', true)?->id ?? $erpAccounts->first()?->id ?? '');

        return view('dashboard.mappings.index', compact(
            'type', 'channel', 'search', 'mappings', 'typeNoun', 'labels', 'icons', 'perPage',
            'ecomAccounts', 'erpAccounts', 'ecomAccountId', 'erpAccountId',
            'defaultEcomAccountId', 'defaultErpAccountId'
        ));
    }

    /**
     * Store a new mapping.
     */
    public function store(Request $request, string $type): RedirectResponse
    {
        abort_unless(in_array($type, $this->validTypes), 404);
        $this->assertMappingTypeEnabled($type);

        $data = $request->validate([
            'channel'              => 'required|in:shopify,amazon,both',
            'ecom_account_id'      => 'nullable|integer|exists:ecom_accounts,id',
            'erp_account_id'       => 'nullable|integer|exists:erp_accounts,id',
            'odoo_id'              => 'required|string|max:100',
            'odoo_label'           => 'nullable|string|max:255',
            'external_id'          => 'required|string|max:100',
            'external_label'       => 'nullable|string|max:255',
            'odoo_value_field'     => 'nullable|string|max:255',
            'external_value_field' => 'nullable|string|max:255',
            'default_value'        => 'nullable|string|max:500',
            'min_length'           => 'nullable|string|max:50',
            'max_length'           => 'nullable|string|max:50',
            'is_active'            => 'boolean',
        ]);

        ChannelMapping::create([
            'type'          => $type,
            'channel'       => $data['channel'],
            'ecom_account_id' => $data['ecom_account_id'] ?? null,
            'erp_account_id'  => $data['erp_account_id'] ?? null,
            'odoo_id'       => $data['odoo_id'],
            'odoo_label'    => $data['odoo_label'] ?? null,
            'external_id'   => $data['external_id'],
            'external_label'=> $data['external_label'] ?? null,
            'is_active'     => $request->boolean('is_active', true),
            'meta'          => array_filter([
                'odoo_value_field'     => $data['odoo_value_field']     ?? null,
                'external_value_field' => $data['external_value_field'] ?? null,
                'default_value'        => $data['default_value']        ?? null,
                'min_length'           => $data['min_length']           ?? null,
                'max_length'           => $data['max_length']           ?? null,
            ]),
        ]);

        return back()->with('success', 'Mapping added successfully.');
    }

    /**
     * Update an existing mapping.
     */
    public function update(Request $request, string $type, ChannelMapping $mapping): RedirectResponse
    {
        abort_unless($mapping->type === $type, 404);
        $this->assertMappingTypeEnabled($type);

        $data = $request->validate([
            'channel'              => 'required|in:shopify,amazon,both',
            'ecom_account_id'      => 'nullable|integer|exists:ecom_accounts,id',
            'erp_account_id'       => 'nullable|integer|exists:erp_accounts,id',
            'odoo_id'              => 'required|string|max:100',
            'odoo_label'           => 'nullable|string|max:255',
            'external_id'          => 'required|string|max:100',
            'external_label'       => 'nullable|string|max:255',
            'odoo_value_field'     => 'nullable|string|max:255',
            'external_value_field' => 'nullable|string|max:255',
            'default_value'        => 'nullable|string|max:500',
            'min_length'           => 'nullable|string|max:50',
            'max_length'           => 'nullable|string|max:50',
            'is_active'            => 'boolean',
        ]);

        $mapping->update([
            'channel'       => $data['channel'],
            'ecom_account_id' => $data['ecom_account_id'] ?? null,
            'erp_account_id'  => $data['erp_account_id'] ?? null,
            'odoo_id'       => $data['odoo_id'],
            'odoo_label'    => $data['odoo_label'] ?? null,
            'external_id'   => $data['external_id'],
            'external_label'=> $data['external_label'] ?? null,
            'is_active'     => $request->boolean('is_active', true),
            'meta'          => array_filter([
                'odoo_value_field'     => $data['odoo_value_field']     ?? null,
                'external_value_field' => $data['external_value_field'] ?? null,
                'default_value'        => $data['default_value']        ?? null,
                'min_length'           => $data['min_length']           ?? null,
                'max_length'           => $data['max_length']           ?? null,
            ]),
        ]);

        return back()->with('success', 'Mapping updated.');
    }

    /**
     * Delete a mapping.
     */
    public function destroy(string $type, ChannelMapping $mapping): RedirectResponse
    {
        abort_unless($mapping->type === $type, 404);
        $this->assertMappingTypeEnabled($type);
        $mapping->delete();

        return back()->with('success', 'Mapping deleted.');
    }

    /**
     * Toggle active state.
     */
    public function toggle(string $type, ChannelMapping $mapping): RedirectResponse
    {
        abort_unless($mapping->type === $type, 404);
        $this->assertMappingTypeEnabled($type);
        $mapping->update(['is_active' => !$mapping->is_active]);

        return back()->with('success', $mapping->is_active ? 'Mapping enabled.' : 'Mapping disabled.');
    }

    /**
     * Bulk import via JSON paste.
     */
    public function import(Request $request, string $type): RedirectResponse
    {
        abort_unless(in_array($type, $this->validTypes), 404);
        $this->assertMappingTypeEnabled($type);

        $request->validate([
            'json_data'       => 'required|string',
            'ecom_account_id' => 'nullable|integer|exists:ecom_accounts,id',
        ]);

        $rows = json_decode($request->input('json_data'), true);
        $ecomAccountId = $request->input('ecom_account_id') ?: null;

        if (!is_array($rows)) {
            return back()->withErrors(['json_data' => 'Invalid JSON format.']);
        }

        $created = 0;
        foreach ($rows as $row) {
            if (empty($row['odoo_id']) || empty($row['external_id'])) continue;

            ChannelMapping::updateOrCreate(
                [
                    'type'            => $type,
                    'odoo_id'         => $row['odoo_id'],
                    'channel'         => $row['channel'] ?? 'shopify',
                    'ecom_account_id' => $ecomAccountId,
                ],
                [
                    'odoo_label'     => $row['odoo_label'] ?? null,
                    'external_id'    => $row['external_id'],
                    'external_label' => $row['external_label'] ?? null,
                    'is_active'      => $row['is_active'] ?? true,
                ]
            );
            $created++;
        }

        return back()->with('success', "Imported {$created} mappings.");
    }


    /**
     * Fetch ERP-side options for a mapping type (driver-agnostic via ErpInterface).
     */
    public function fetchErpFields(Request $request, string $type): \Illuminate\Http\JsonResponse
    {
        abort_unless(in_array($type, $this->validTypes), 404);
        $this->assertMappingTypeEnabled($type);

        $accountContext = app(ConnectorAccountContext::class);
        $ecomAccountId  = $request->input('ecom_account_id') ?: $request->query('ecom_account_id');
        $erpAccountId   = $request->input('erp_account_id') ?: $request->query('erp_account_id');

        if ($ecomAccountId) {
            $ecom = EcomAccount::find($ecomAccountId);
            if ($ecom) {
                $accountContext->setEcomAccount($ecom);
            }
        }

        $boundErp = null;
        if ($erpAccountId) {
            $boundErp = ErpAccount::find($erpAccountId);
            if (!$boundErp) {
                return response()->json([
                    'error'  => 'ERP account not found.',
                    'fields' => [],
                ], 422);
            }
            $accountContext->setErpAccount($boundErp);
        } else {
            $boundErp = ErpAccount::active()
                ->forDriver($this->settings->erpDriver())
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->first();
            if ($boundErp) {
                $accountContext->setErpAccount($boundErp);
            }
        }

        try {
            $erp    = app(ErpInterface::class);
            $fields = $erp->getMappingOptions($type, $request->query('q'));

            return response()->json([
                'fields'         => $fields,
                'driver'         => $erp->driverName(),
                'type'           => $type,
                'erp_account_id' => $boundErp?->id,
                'erp_url'        => $boundErp?->url,
                'erp_company'    => $boundErp?->company,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage(), 'fields' => []], 422);
        } finally {
            $accountContext->clear();
        }
    }

    /**
     * Fetch Shopify/Ecom fields for a mapping type (static definitions).
     */
    public function fetchEcomFields(Request $request, string $type): \Illuminate\Http\JsonResponse
	{
		abort_unless(in_array($type, $this->validTypes), 404);
		$this->assertMappingTypeEnabled($type);

        $accountContext = app(ConnectorAccountContext::class);
        $accountId      = $request->input('ecom_account_id') ?: $request->query('ecom_account_id');
        $erpAccountId   = $request->input('erp_account_id') ?: $request->query('erp_account_id');
        if ($accountId) {
            $account = EcomAccount::find($accountId);
            if ($account) {
                $accountContext->setEcomAccount($account);
            }
        } elseif (EcomAccount::active()->forDriver($this->settings->ecomDriver())->exists()) {
            $fallback = EcomAccount::active()
                ->forDriver($this->settings->ecomDriver())
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->first();
            if ($fallback) {
                $accountContext->setEcomAccount($fallback);
            }
        }

        if ($erpAccountId) {
            $erp = ErpAccount::find($erpAccountId);
            if ($erp) {
                $accountContext->setErpAccount($erp);
            }
        } else {
            $erpFallback = ErpAccount::active()
                ->forDriver($this->settings->erpDriver())
                ->orderByDesc('is_default')
                ->first();
            if ($erpFallback) {
                $accountContext->setErpAccount($erpFallback);
            }
        }

        try {
            $fields = app(\App\Services\Ecom\EcomInterface::class)
                        ->getMappingOptions($type, $request->query('q'));

            return response()->json(['fields' => $fields, 'type' => $type]);
        } catch (\Throwable $e) {
            return response()->json([
                'error'  => $this->formatEcomMappingFetchError($e->getMessage(), $type),
                'fields' => [],
            ], 422);
        } finally {
            $accountContext->clear();
        }
	}

    private function assertMappingTypeEnabled(string $type): void
    {
        abort_unless($this->settings->isMappingTypeEnabled($type), 403);
    }

    private function formatEcomMappingFetchError(string $message, string $type): string
    {
        if ($type === 'warehouse' && (
            stripos($message, 'read_locations') !== false
            || stripos($message, 'Access denied') !== false && stripos($message, 'location') !== false
        )) {
            return $message . ' Add the read_locations scope to your Shopify app (Dev Dashboard → Configuration → Admin API scopes), save, reinstall the app, then click Refresh.';
        }

        if (stripos($message, '401') !== false || stripos($message, 'Invalid API key') !== false) {
            return $message . ' Check the Admin API access token for this store under Shopify Accounts.';
        }

        return $message;
    }

}