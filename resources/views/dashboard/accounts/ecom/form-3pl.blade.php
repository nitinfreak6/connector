@extends('dashboard.layout')
@section('page-title', isset($account)
    ? (($settingsReadOnly ?? false) ? 'View ' : 'Edit ') . $driverLabel . ' Account'
    : 'Add ' . $driverLabel . ' Account')

@section('content')
@php
    $threePl     = app(\App\Services\Ecom\ThreePl\ThreePlProviders::class);
    $providerNow = old('provider', $threePl->keyFor($account ?? null));
    $envLabels   = ['sandbox' => 'Sandbox (testing)', 'production' => 'Production (real shipments)'];
    $envsBy      = collect($threePl->options())->mapWithKeys(fn ($label, $key) => [$key => array_keys($threePl->environments($key))]);
    $envNow      = old('shop', $account->shop ?? 'sandbox');
@endphp
<div class="mb-6">
    <a href="{{ route('dashboard.settings.ecom.accounts.index') }}" class="text-sm text-indigo-600 hover:underline">← {{ $driverLabel }} Accounts</a>
    <h1 class="text-2xl font-bold text-gray-800 mt-2">
        {{ isset($account) ? (($settingsReadOnly ?? false) ? 'View' : 'Edit') : 'Add' }} {{ $driverLabel }} Account
    </h1>
    <p class="text-sm text-gray-500 mt-1">API token for the 3PL warehouse. {{ $erpDisplayName }} credentials stay in <a href="{{ route('dashboard.settings.erp.accounts.index') }}" class="text-indigo-600 hover:underline">{{ $erpDisplayName }} Accounts</a>.</p>
</div>

@if($settingsReadOnly ?? false)
<div class="mb-4 px-4 py-3 bg-amber-50 border border-amber-200 text-amber-800 rounded-lg text-sm">
    View only — account details are read-only.
</div>
@endif

@if(session('success'))
<div class="mb-4 px-4 py-3 bg-emerald-50 border border-emerald-200 text-emerald-700 rounded-lg text-sm">{{ session('success') }}</div>
@endif

@if(session('error'))
<div class="mb-4 px-4 py-3 bg-red-50 border border-red-200 text-red-700 rounded-lg text-sm break-words">{{ session('error') }}</div>
@endif

@if($errors->any())
<div class="mb-4 bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg text-sm">
    <ul class="list-disc list-inside">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
</div>
@endif

<form method="POST" data-lock-submit
      action="{{ isset($account) ? route('dashboard.settings.ecom.accounts.update', $account) : route('dashboard.settings.ecom.accounts.store') }}"
      class="bg-white rounded-xl border border-gray-200 shadow-sm p-6 max-w-2xl space-y-4">
    @csrf
    @if(isset($account)) @method('PUT') @endif
    <fieldset class="space-y-4" @if($settingsReadOnly ?? false) disabled style="border:none;margin:0;padding:0" @endif>

    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Account name <span class="text-red-500">*</span></label>
        <input type="text" name="name" value="{{ old('name', $account->name ?? '') }}" required
               placeholder="e.g. Jetpack"
               class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
    </div>

    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">3PL provider <span class="text-red-500">*</span></label>
        <select name="provider" id="threepl-provider" class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
            @foreach($threePl->options() as $key => $label)
            <option value="{{ $key }}" @selected($providerNow === $key)>{{ $label }}</option>
            @endforeach
        </select>
        @if(isset($account))
        <p class="text-xs text-gray-400 mt-1">Changing the provider needs that provider's API token.</p>
        @endif
    </div>

    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Environment <span class="text-red-500">*</span></label>
        <select name="shop" id="threepl-env" class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
            @foreach($envsBy[$providerNow] ?? [] as $env)
            <option value="{{ $env }}" @selected($envNow === $env)>{{ $envLabels[$env] ?? ucfirst($env) }}</option>
            @endforeach
        </select>
    </div>

    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">API token @if(!isset($account))<span class="text-red-500">*</span>@endif</label>
        <input type="password" name="access_token" autocomplete="new-password"
               placeholder="{{ isset($account) ? 'Leave blank to keep current' : 'Paste the token' }}"
               class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono">
        <p class="text-xs text-gray-400 mt-1">Create it in the 3PL's own dashboard (for ShipBob: Integrations → API Tokens). Stored encrypted.</p>
    </div>

    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Webhook secret <span class="text-gray-400 font-normal">(optional)</span></label>
        <input type="password" name="webhook_secret" autocomplete="new-password"
               placeholder="{{ isset($account) && $account->decryptedWebhookSecret() ? 'Leave blank to keep current' : 'A long random text of your choice' }}"
               class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono">
        <p class="text-xs text-gray-400 mt-1">
            For instant updates, give the 3PL this webhook address
            @if(isset($account))
            <code class="bg-gray-100 px-1 rounded">{{ url('/api/webhooks/3pl/' . $account->id) }}</code>
            @else
            <span>(shown here after the account is saved)</span>
            @endif
            <br><strong>WareIQ:</strong> Settings → API/Webhooks: set it as the webhook URL, and add a custom header
            <code class="bg-gray-100 px-1 rounded">{{ config('connectors.ecom.3pl.webhook_header') }}</code> with the secret you enter here.
            <br><strong>ShipBob:</strong> leave the secret empty and run
            <code class="bg-gray-100 px-1 rounded">php artisan threepl:webhooks {{ $account->id ?? '' }}</code>:
            it creates the subscription at ShipBob and saves the secret here. (Or create it by hand in Integrations → Webhooks and enter the
            <code class="bg-gray-100 px-1 rounded">whsec_</code> secret here.)
            <br>Without it the scheduled sync still picks up every update. Stored encrypted.
        </p>
    </div>

    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Send orders from <span class="text-red-500">*</span></label>
        <input type="date" name="sync_from" required
               value="{{ old('sync_from', isset($account) ? substr((string) $account->sync_from, 0, 10) : now()->toDateString()) }}"
               class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
        <p class="text-xs text-gray-400 mt-1">{{ $erpDisplayName }} orders dated before this day are never sent to the warehouse.</p>
    </div>

    @foreach(app(\App\Services\Ecom\ThreePl\ThreePlOrderRouting::class)->formOptions($account ?? null) as $route)
    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Orders from warehouse <span class="text-gray-400 font-normal">({{ $route['erp']->displayLabel() }})</span></label>
        @if($route['error'])
        <p class="text-xs text-amber-700">{{ $route['error'] }}</p>
        @else
        <select name="order_warehouse[{{ $route['erp']->id }}]" class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
            <option value="">All warehouses not taken by another 3PL account</option>
            @foreach($route['warehouses'] as $warehouse)
            <option value="{{ $warehouse['id'] }}" @selected(old('order_warehouse.' . $route['erp']->id, $route['selected']) === $warehouse['id'])>{{ $warehouse['name'] }}</option>
            @endforeach
        </select>
        <p class="text-xs text-gray-400 mt-1">Only needed with more than one 3PL: choose the {{ $erpDisplayName }} warehouse whose orders this one ships. Its stock is then written into that warehouse.</p>
        @endif
    </div>
    @endforeach

    <div class="flex gap-6 pt-2">
        <label class="flex items-center gap-2 text-sm text-gray-700">
            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $account->is_active ?? true)) class="rounded text-indigo-600">
            Active
        </label>
        <label class="flex items-center gap-2 text-sm text-gray-700">
            <input type="checkbox" name="is_default" value="1" @checked(old('is_default', $account->is_default ?? true)) class="rounded text-indigo-600">
            Default account
        </label>
    </div>

    </fieldset>

    <div class="flex gap-3 pt-4 border-t border-gray-100">
        @unless($settingsReadOnly ?? false)
        <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white px-5 py-2 rounded-lg text-sm font-medium">Save and test connection</button>
        @endunless
        <a href="{{ route('dashboard.settings.ecom.accounts.index') }}" class="text-sm text-gray-500 hover:text-gray-700 px-4 py-2 border border-gray-300 rounded-lg">{{ ($settingsReadOnly ?? false) ? 'Back' : 'Cancel' }}</a>
    </div>
</form>

<script>
(() => {
    const envsBy = @json($envsBy);
    const labels = @json($envLabels);
    const provider = document.getElementById('threepl-provider');
    const env = document.getElementById('threepl-env');

    provider?.addEventListener('change', () => {
        const current = env.value;
        env.innerHTML = '';
        (envsBy[provider.value] || []).forEach(key => {
            const option = new Option(labels[key] || key, key, false, key === current);
            env.add(option);
        });
    });
})();
</script>
@endsection
