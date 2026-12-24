<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\ErpAccount;
use App\Services\SettingsService;
use Illuminate\Http\Request;

class ErpAccountsController extends Controller
{
    public function __construct(private readonly SettingsService $settings) {}

    public function index()
    {
        $extra    = $this->extraDrivers();
        $accounts = ErpAccount::whereIn('driver', array_merge([$this->settings->erpDriver()], array_keys($extra)))
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        return view('dashboard.accounts.erp.index', [
            'accounts'     => $accounts,
            'driverLabel'  => $this->settings->erpDisplayName(),
            'extraDrivers' => $extra,
            'activeDriver' => $this->settings->erpDriver(),
        ]);
    }

    public function create(Request $request)
    {
        $driver = $this->driverFor($request->query('driver'));

        return view('dashboard.accounts.erp.form', [
            'account'     => null,
            'driverLabel' => $this->labelFor($driver),
            'erpDriver'   => $driver,
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $this->rejectDuplicate($data);

        if ($request->boolean('is_default')) {
            $this->clearDefaultFlags($data['driver']);
        }

        ErpAccount::create($data);

        return redirect()->route('dashboard.settings.erp.accounts.index')
            ->with('success', 'ERP account created.');
    }

    public function edit(ErpAccount $account)
    {
        if (auth()->user() && !auth()->user()->hasPermission('manage-settings')) {
            return redirect()->route('dashboard.settings.erp.accounts.index');
        }

        return view('dashboard.accounts.erp.form', [
            'account'     => $account,
            'driverLabel' => $this->labelFor($account->driver),
            'erpDriver'   => $account->driver,
        ]);
    }

    public function update(Request $request, ErpAccount $account)
    {
        $data = $this->validated($request, $account);
        $this->rejectDuplicate($data, $account);

        if ($request->boolean('is_default')) {
            $this->clearDefaultFlags($data['driver']);
        }

        $account->update($data);

        return redirect()->route('dashboard.settings.erp.accounts.edit', $account)
            ->with('success', 'ERP account updated.');
    }

    public function destroy(ErpAccount $account)
    {
        $account->delete();

        return back()->with('success', 'ERP account deleted.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?ErpAccount $existing = null): array
    {
        $driver = $existing?->driver ?? $this->driverFor($request->input('driver'));

        // An ERP that connects its own way has its own field rules.
        if ($handler = config("connectors.erp.{$driver}.account.handler")) {
            return app($handler)->validated($request, $existing);
        }

        $rules = [
            'name'                => 'required|string|max:120',
            'url'                 => 'required|string|max:255',
            'api_key'             => 'nullable|string|max:500',
            'api_secret'          => 'nullable|string|max:500',
            'company'             => 'nullable|string|max:120',
            'warehouse'                => 'nullable|string|max:120',
            'default_mapping_category' => 'nullable|string|max:255',
            'selling_price_list'         => 'nullable|string|max:120',
            'timeout'             => 'nullable|integer|min:5|max:300',
            'is_active'           => 'boolean',
            'is_default'          => 'boolean',
        ];

        if ($driver === 'odoo') {
            $rules['db_name']  = 'required|string|max:120';
            $rules['username'] = 'required|string|max:120';
        }

        $data = $request->validate($rules);

        $data['driver']     = $driver;
        $data['is_active']  = $request->boolean('is_active', true);
        $data['is_default'] = $request->boolean('is_default', false);
        $data['timeout']    = (int) ($data['timeout'] ?? 30);
        $data['url']        = rtrim(trim($data['url']), '/');

        if (empty($data['api_key']) || str_contains((string) $data['api_key'], '•')) {
            unset($data['api_key']);
        }

        if (empty($data['api_secret']) || str_contains((string) ($data['api_secret'] ?? ''), '•')) {
            unset($data['api_secret']);
        }

        if ($existing === null && empty($data['api_key'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'api_key' => 'API key is required for a new account.',
            ]);
        }

        return $data;
    }

    /**
     * One account per name and per ERP database (address, database, user, company).
     * Editing is only checked for what changes.
     *
     * @param  array<string, mixed>  $data
     */
    private function rejectDuplicate(array $data, ?ErpAccount $existing = null): void
    {
        $others = ErpAccount::where('driver', $data['driver'])
            ->when($existing, fn ($q) => $q->whereKeyNot($existing->id))
            ->get();

        $lower = fn ($v) => mb_strtolower(rtrim(trim((string) $v), '/'));
        $name  = $lower($data['name']);

        if (($existing === null || $lower($existing->name) !== $name)
            && $others->contains(fn (ErpAccount $a) => $lower($a->name) === $name)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['name' => 'An account with this name already exists.']);
        }

        // With its own sign-in, the organization is the connection, whichever client signs in.
        $parts = config("connectors.erp.{$data['driver']}.account.handler")
            ? ['url', 'db_name']
            : ['url', 'db_name', 'username', 'company'];
        $key = fn ($row) => implode('|', array_map(fn ($part) => $lower(data_get($row, $part)), $parts));

        // An edit without a new sign-in keeps its organization.
        if ($existing !== null && (!array_key_exists('db_name', $data) || $key($existing) === $key($data))) {
            return;
        }

        $same = $others->first(fn (ErpAccount $a) => $key($a) === $key($data));

        if ($same) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'url' => "This connection is already saved as \"{$same->name}\". Edit that account instead.",
            ]);
        }
    }

    private function clearDefaultFlags(string $driver): void
    {
        ErpAccount::where('driver', $driver)->update(['is_default' => false]);
    }

    /** @return array<string, string> ERPs whose accounts can be added while not selected */
    private function extraDrivers(): array
    {
        return collect(config('connectors.erp', []))
            ->filter(fn ($config) => !empty($config['add_anytime']))
            ->map(fn ($config) => $config['label'])
            ->all();
    }

    private function driverFor(mixed $requested): string
    {
        return is_string($requested) && array_key_exists($requested, $this->extraDrivers())
            ? $requested
            : $this->settings->erpDriver();
    }

    private function labelFor(string $driver): string
    {
        return $driver === $this->settings->erpDriver()
            ? $this->settings->erpDisplayName()
            : (string) config("connectors.erp.{$driver}.label", ucfirst($driver));
    }
}
