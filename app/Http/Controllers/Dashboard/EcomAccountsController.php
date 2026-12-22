<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\EcomAccount;
use App\Models\ErpAccount;
use App\Services\ConnectorAccountContext;
use App\Services\ConnectorRegistry;
use App\Services\Ecom\DefaultFieldMappings;
use App\Services\Ecom\EcomAccountHandler;
use App\Services\Erp\ErpInterface;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class EcomAccountsController extends Controller
{
    /** Appended to the saved message when a guest customer was set. */
    private string $guestNote = '';

    public function __construct(private readonly SettingsService $settings) {}

    public function index()
    {
        $accounts = EcomAccount::where('driver', $this->settings->ecomDriver())
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        return view('dashboard.accounts.ecom.index', [
            'accounts'    => $accounts,
            'driverLabel' => $this->settings->ecomDisplayName(),
            'shopColumnLabel' => $this->accountConfig()['shop_label'] ?? 'Shop / Store',
        ]);
    }

    public function create()
    {
        return view($this->formView(), [
            'account'         => null,
            'driverLabel'     => $this->settings->ecomDisplayName(),
            'erpDisplayName'  => $this->settings->erpDisplayName(),
            'credentialFields' => $this->accountConfig()['credential_fields'] ?? null,
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $this->rejectDuplicate($data);

        if ($request->boolean('is_default')) {
            $this->clearDefaultFlags();
        }

        $account = EcomAccount::create($data);

        $note = $this->installDefaultMappings($account) . $this->afterSave($account) . $this->guestNote;

        if ($handler = $this->handler()) {
            return $this->redirectWithConnectionTest($handler, $account, 'created' . $note);
        }

        return redirect()->route('dashboard.settings.ecom.accounts.index')
            ->with('success', "Shopify account created{$note}.");
    }

    public function edit(EcomAccount $account)
    {
        if (auth()->user() && !auth()->user()->hasPermission('manage-settings')) {
            return redirect()->route('dashboard.settings.ecom.accounts.index');
        }

        return view($this->formView(), [
            'account'         => $account,
            'driverLabel'     => $this->settings->ecomDisplayName(),
            'erpDisplayName'  => $this->settings->erpDisplayName(),
            'credentialFields' => $this->accountConfig()['credential_fields'] ?? null,
        ]);
    }

    public function update(Request $request, EcomAccount $account)
    {
        $data = $this->validated($request, $account);
        $this->rejectDuplicate($data, $account);

        if ($request->boolean('is_default')) {
            $this->clearDefaultFlags();
        }

        $account->update($data);

        $note = $this->installDefaultMappings($account) . $this->afterSave($account) . $this->guestNote;

        if ($handler = $this->handler()) {
            return $this->redirectWithConnectionTest($handler, $account, 'updated' . $note);
        }

        return redirect()->route('dashboard.settings.ecom.accounts.edit', $account)
            ->with('success', "Shopify account updated{$note}.");
    }

    public function destroy(EcomAccount $account)
    {
        $account->delete();

        return back()->with('success', $this->settings->ecomDisplayName() . ' account deleted.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?EcomAccount $existing = null): array
    {
        return array_merge(
            $this->validatedAccount($request, $existing),
            $this->guestCustomerAttributes($request, $existing),
        );
    }

    /**
     * Guest customer per ERP account. A new id must exist in that ERP account.
     *
     * @return array<string, mixed>
     */
    private function guestCustomerAttributes(Request $request, ?EcomAccount $existing): array
    {
        if (!$request->has('guest_customers')) {
            return [];
        }

        $input = $request->validate([
            'guest_customers'   => 'array',
            'guest_customers.*' => 'nullable|string|max:140',
        ])['guest_customers'];

        $saved    = $existing?->guest_customers ?? [];
        $context  = app(ConnectorAccountContext::class);
        $previous = $context->erpAccount();

        try {
            foreach ($input as $erpAccountId => $customerId) {
                $customerId = trim((string) $customerId);

                if ($customerId === '') {
                    unset($saved[$erpAccountId]);
                    continue;
                }

                if (($saved[$erpAccountId] ?? null) === $customerId) {
                    continue;
                }

                $erpAccount = ErpAccount::where('driver', $this->settings->erpDriver())->find($erpAccountId);
                if (!$erpAccount) {
                    continue;
                }

                $context->setErpAccount($erpAccount);
                $name = $this->guestCustomerName($erpAccount, $customerId);

                $saved[$erpAccountId] = $customerId;
                $this->guestNote .= "; guest customer for {$erpAccount->displayLabel()}: {$name}";
            }
        } finally {
            $context->setErpAccount($previous);
        }

        return ['guest_customers' => $saved ?: null];
    }

    private function guestCustomerName(ErpAccount $erpAccount, string $customerId): string
    {
        $field = 'guest_customers.' . $erpAccount->id;
        $where = $this->settings->erpDisplayName() . " account {$erpAccount->displayLabel()}";

        try {
            $record = app(ErpInterface::class)->getCustomer($customerId);
        } catch (\TypeError) {
            $record = null; // the driver uses numeric ids and this is not one
        } catch (\Throwable $e) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                $field => "Could not check the guest customer in {$where}: {$e->getMessage()}",
            ]);
        }

        if (!$record) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                $field => "No customer with ID {$customerId} in {$where}.",
            ]);
        }

        return (string) ($record['name'] ?? $record['customer_name'] ?? $customerId);
    }

    /** @return array<string, mixed> */
    private function validatedAccount(Request $request, ?EcomAccount $existing = null): array
    {
        if ($handler = $this->handler()) {
            return $this->validatedByHandler($handler, $request, $existing);
        }

        $data = $request->validate([
            'name'           => 'required|string|max:120',
            'shop'           => 'required|string|max:120',
            'access_token'   => 'nullable|string|max:500',
            'api_version'    => 'nullable|string|max:20',
            'webhook_secret' => 'nullable|string|max:500',
            'is_active'                  => 'boolean',
            'is_default'                 => 'boolean',
            'default_mapping_warehouse'  => 'nullable|string|max:255',
            'default_mapping_category'   => 'nullable|string|max:255',
        ]);

        $data['driver']     = $this->settings->ecomDriver();
        $data['shop']       = preg_replace('/\.myshopify\.com$/', '', trim($data['shop']));
        $data['is_active']  = $request->boolean('is_active', true);
        $data['is_default'] = $request->boolean('is_default', false);

        if (empty($data['access_token']) || str_contains($data['access_token'], '•')) {
            unset($data['access_token']);
        }

        if (empty($data['webhook_secret']) || str_contains($data['webhook_secret'], '•')) {
            unset($data['webhook_secret']);
        }

        if ($existing === null && empty($data['access_token'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'access_token' => 'Access token is required for a new account.',
            ]);
        }

        $data['api_version'] = $data['api_version'] ?: '2024-01';

        return $data;
    }

    private function formView(): string
    {
        return $this->accountConfig()['form'] ?? 'dashboard.accounts.ecom.form';
    }

    /** Account screen settings of the active driver (config/connectors.php). */
    private function accountConfig(): array
    {
        return app(ConnectorRegistry::class)->account($this->settings->ecomDriver());
    }

    private function handler(): ?EcomAccountHandler
    {
        $class = $this->accountConfig()['handler'] ?? null;

        return $class ? app($class) : null;
    }

    /** @return array<string, mixed> */
    private function validatedByHandler(EcomAccountHandler $handler, Request $request, ?EcomAccount $existing): array
    {
        $data = $request->validate($handler->rules($existing));

        // An empty secret field on edit keeps the saved value.
        foreach (['access_token', 'client_secret', 'webhook_secret'] as $secret) {
            if (empty($data[$secret])) {
                unset($data[$secret]);
            } else {
                $data[$secret] = trim($data[$secret]);
            }
        }

        $data['driver']     = $this->settings->ecomDriver();
        $data['is_active']  = $request->boolean('is_active');
        $data['is_default'] = $request->boolean('is_default');

        return array_merge($data, $handler->attributes($data));
    }

    /** Extra settings a driver saves with the account (its handler's optional afterSave()). */
    private function afterSave(EcomAccount $account): string
    {
        $handler = $this->handler();

        return $handler && method_exists($handler, 'afterSave') ? $handler->afterSave($account) : '';
    }

    /** Starting field mappings for this account; returns a note for the message. */
    private function installDefaultMappings(EcomAccount $account): string
    {
        $mappings = app(DefaultFieldMappings::class);
        $erpName  = $this->settings->erpDisplayName();

        try {
            $created = $mappings->installFor($account);
        } catch (\Throwable $e) {
            Log::warning("Default mappings for account #{$account->id} failed: " . $e->getMessage());

            return ' (field mappings could not be created; save again later)';
        }

        $note = match (true) {
            $created === null => " (add an {$erpName} account and save again to create field mappings)",
            $created > 0      => " with {$created} default field mappings",
            default           => '',
        };

        return $mappings->warning === null
            ? $note
            : "{$note} ({$erpName} did not answer, so the warehouse is not mapped yet: save again when it works)";
    }

    /**
     * One account per name and per connection. Editing is only checked for what
     * changes, so accounts that were already doubled can still be edited.
     *
     * @param  array<string, mixed>  $data
     */
    private function rejectDuplicate(array $data, ?EcomAccount $existing = null): void
    {
        $others = EcomAccount::where('driver', $data['driver'])
            ->when($existing, fn ($q) => $q->whereKeyNot($existing->id))
            ->get();

        $name = mb_strtolower(trim((string) $data['name']));
        if (($existing === null || mb_strtolower(trim($existing->name)) !== $name)
            && $others->contains(fn (EcomAccount $a) => mb_strtolower(trim($a->name)) === $name)) {
            throw ValidationException::withMessages(['name' => 'An account with this name already exists.']);
        }

        $token   = $data['access_token'] ?? $existing?->decryptedAccessToken();
        $changed = $existing === null
            || (string) ($data['shop'] ?? '') !== (string) $existing->shop
            || (isset($data['provider']) && $data['provider'] !== (string) $existing->provider && $existing->provider !== null)
            || isset($data['access_token']);

        if (!$changed) {
            return;
        }

        $handler = $this->handler();
        $same    = $others->first(fn (EcomAccount $a) => $handler
            ? $handler->sameConnection($a, $data, $token)
            : $a->shop === ($data['shop'] ?? '') && $token !== null && $a->decryptedAccessToken() === $token);

        if ($same) {
            throw ValidationException::withMessages([
                'name' => "This connection is already saved as \"{$same->name}\". Edit that account instead.",
            ]);
        }
    }

    /** Saving is kept even when the test fails, so the token can be corrected. */
    private function redirectWithConnectionTest(EcomAccountHandler $handler, EcomAccount $account, string $verb): \Illuminate\Http\RedirectResponse
    {
        $test = $handler->test($account);

        return redirect()->route('dashboard.settings.ecom.accounts.edit', $account)
            ->with($test['ok'] ? 'success' : 'error', "Account {$verb}. {$test['message']}");
    }

    private function clearDefaultFlags(): void
    {
        EcomAccount::where('driver', $this->settings->ecomDriver())->update(['is_default' => false]);
    }
}
