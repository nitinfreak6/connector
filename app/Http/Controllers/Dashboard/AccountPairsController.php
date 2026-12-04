<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\AccountPair;
use App\Models\EcomAccount;
use App\Models\ErpAccount;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AccountPairsController extends Controller
{
    public function __construct(private readonly SettingsService $settings) {}

    public function index()
    {
        $pairs = AccountPair::with(['ecomAccount', 'erpAccount'])
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        return view('dashboard.accounts.pairs.index', compact('pairs'));
    }

    public function create()
    {
        return view('dashboard.accounts.pairs.form', [
            'pair'         => null,
            'ecomAccounts' => $this->ecomOptions(),
            'erpAccounts'  => $this->erpOptions(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        if ($request->boolean('is_default')) {
            $this->clearDefaultFlags();
        }

        AccountPair::create($data);

        return redirect()->route('dashboard.settings.pairs.index')
            ->with('success', 'Account connection created.');
    }

    public function edit(AccountPair $pair)
    {
        return view('dashboard.accounts.pairs.form', [
            'pair'         => $pair,
            'ecomAccounts' => $this->ecomOptions(),
            'erpAccounts'  => $this->erpOptions(),
        ]);
    }

    public function update(Request $request, AccountPair $pair)
    {
        $data = $this->validated($request, $pair);

        if ($request->boolean('is_default')) {
            $this->clearDefaultFlags();
        }

        $pair->update($data);

        return redirect()->route('dashboard.settings.pairs.index')
            ->with('success', 'Account connection updated.');
    }

    public function destroy(AccountPair $pair)
    {
        $pair->delete();

        return back()->with('success', 'Account connection deleted.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?AccountPair $existing = null): array
    {
        $data = $request->validate([
            'name'             => 'nullable|string|max:160',
            'ecom_account_id'  => ['required', 'integer', Rule::exists('ecom_accounts', 'id')],
            'erp_account_id'   => ['required', 'integer', Rule::exists('erp_accounts', 'id')],
            'is_active'        => 'boolean',
            'is_default'       => 'boolean',
        ]);

        $data['is_active']  = $request->boolean('is_active', true);
        $data['is_default'] = $request->boolean('is_default', false);

        $duplicate = AccountPair::where('ecom_account_id', $data['ecom_account_id'])
            ->where('erp_account_id', $data['erp_account_id'])
            ->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))
            ->exists();

        if ($duplicate) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'ecom_account_id' => 'This Shopify store and ERP account pair already exists.',
            ]);
        }

        if (empty($data['name'])) {
            $ecom = EcomAccount::find($data['ecom_account_id']);
            $erp  = ErpAccount::find($data['erp_account_id']);
            $data['name'] = ($ecom?->name ?: $ecom?->shopHandle() ?: 'Shopify')
                . ' → '
                . ($erp?->displayLabel() ?: 'ERP');
        }

        return $data;
    }

    private function clearDefaultFlags(): void
    {
        AccountPair::query()->update(['is_default' => false]);
    }

    private function ecomOptions()
    {
        return EcomAccount::where('driver', $this->settings->ecomDriver())
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();
    }

    private function erpOptions()
    {
        return ErpAccount::where('driver', $this->settings->erpDriver())
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();
    }
}
