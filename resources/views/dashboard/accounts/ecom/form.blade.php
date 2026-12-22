@extends('dashboard.layout')
@section('page-title', isset($account)
    ? (($settingsReadOnly ?? false) ? 'View ' : 'Edit ') . $driverLabel . ' Account'
    : 'Add ' . $driverLabel . ' Account')

@section('content')
<div class="mb-6">
    <a href="{{ route('dashboard.settings.ecom.accounts.index') }}" class="text-sm text-indigo-600 hover:underline">← {{ $driverLabel }} Accounts</a>
    <h1 class="text-2xl font-bold text-gray-800 mt-2">
        {{ isset($account) ? (($settingsReadOnly ?? false) ? 'View' : 'Edit') : 'Add' }} {{ $driverLabel }} Account
    </h1>
    <p class="text-sm text-gray-500 mt-1">{{ $erpDisplayName }} credentials stay in <a href="{{ route('dashboard.settings.erp.accounts.index') }}" class="text-indigo-600 hover:underline">{{ $erpDisplayName }} Accounts</a>. Link stores to ERP in <a href="{{ route('dashboard.product-field-config.index') }}" class="text-indigo-600 hover:underline">Field Config</a>.</p>
</div>

@if($settingsReadOnly ?? false)
<div class="mb-4 px-4 py-3 bg-amber-50 border border-amber-200 text-amber-800 rounded-lg text-sm">
    View only — account details are read-only.
</div>
@endif

@if(session('success'))
<div class="mb-4 px-4 py-3 bg-emerald-50 border border-emerald-200 text-emerald-700 rounded-lg text-sm">{{ session('success') }}</div>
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
    <fieldset @if($settingsReadOnly ?? false) disabled style="border:none;margin:0;padding:0" @endif>

    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">{{ $driverLabel }} Name <span class="text-red-500">*</span></label>
        <input type="text" name="name" value="{{ old('name', $account->name ?? '') }}" required
               placeholder="e.g. US Store, UK Store"
               class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
    </div>

    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Shop handle <span class="text-red-500">*</span></label>
        <input type="text" name="shop" value="{{ old('shop', $account->shop ?? '') }}" required
               placeholder="my-store (without .myshopify.com)"
               class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono">
    </div>

    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Admin API access token @if(!isset($account) && empty($credentialFields))<span class="text-red-500">*</span>@endif</label>
        <input type="password" name="access_token" autocomplete="new-password"
               placeholder="{{ isset($account) ? 'Leave blank to keep current' : 'shpat_...' }}"
               class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono">
    </div>

    @if(!empty($credentialFields))
        @include($credentialFields, ['account' => $account ?? null])
    @endif

    <div class="grid grid-cols-2 gap-4">
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">API version</label>
            <input type="text" name="api_version" value="{{ old('api_version', $account->api_version ?? '2024-01') }}"
                   class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono">
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Webhook secret</label>
            <input type="password" name="webhook_secret" autocomplete="new-password"
                   placeholder="{{ isset($account) ? 'Leave blank to keep current' : '' }}"
                   class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono">
        </div>
    </div>

    @include('dashboard.accounts._mapping-defaults', ['side' => 'ecom', 'account' => $account ?? null])

    @include('dashboard.accounts._guest-customer', ['account' => $account ?? null])

    <div class="flex gap-6 pt-2">
        <label class="flex items-center gap-2 text-sm text-gray-700">
            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $account->is_active ?? true)) class="rounded text-indigo-600">
            Active
        </label>
        <label class="flex items-center gap-2 text-sm text-gray-700">
            <input type="checkbox" name="is_default" value="1" @checked(old('is_default', $account->is_default ?? false)) class="rounded text-indigo-600">
            Default account
        </label>
    </div>

    </fieldset>

    <div class="flex gap-3 pt-4 border-t border-gray-100">
        @unless($settingsReadOnly ?? false)
        <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white px-5 py-2 rounded-lg text-sm font-medium">Save</button>
        @endunless
        <a href="{{ route('dashboard.settings.ecom.accounts.index') }}" class="text-sm text-gray-500 hover:text-gray-700 px-4 py-2 border border-gray-300 rounded-lg">{{ ($settingsReadOnly ?? false) ? 'Back' : 'Cancel' }}</a>
    </div>
</form>
@endsection
