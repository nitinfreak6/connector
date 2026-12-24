@extends('dashboard.layout')
@section('page-title', isset($account)
    ? (($settingsReadOnly ?? false) ? 'View ' : 'Edit ') . $driverLabel . ' Account'
    : 'Add ' . $driverLabel . ' Account')

@section('content')
<div class="mb-6">
    <a href="{{ route('dashboard.settings.erp.accounts.index') }}" class="text-sm text-indigo-600 hover:underline">← {{ $driverLabel }} Accounts</a>
    <h1 class="text-2xl font-bold text-gray-800 mt-2">
        {{ isset($account) ? (($settingsReadOnly ?? false) ? 'View' : 'Edit') : 'Add' }} {{ $driverLabel }} Account
    </h1>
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
      action="{{ isset($account) ? route('dashboard.settings.erp.accounts.update', $account) : route('dashboard.settings.erp.accounts.store') }}"
      class="bg-white rounded-xl border border-gray-200 shadow-sm p-6 max-w-2xl space-y-4">
    @csrf
    @if(isset($account)) @method('PUT') @endif
    <input type="hidden" name="driver" value="{{ $erpDriver }}">
    @php $ownForm = config("connectors.erp.{$erpDriver}.account.form"); @endphp
    <fieldset @if($settingsReadOnly ?? false) disabled style="border:none;margin:0;padding:0" @endif>

    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Account name <span class="text-red-500">*</span></label>
        <input type="text" name="name" value="{{ old('name', $account->name ?? '') }}" required
               placeholder="e.g. erpnext1, Client A ERP"
               class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
    </div>

    @if($ownForm)
        @include($ownForm, ['account' => $account ?? null])
    @else
    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Base URL <span class="text-red-500">*</span></label>
        <input type="url" name="url" value="{{ old('url', $account->url ?? '') }}" required
               placeholder="https://erp.example.com"
               class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono">
    </div>

    @if($erpDriver === 'odoo')
    <div class="grid grid-cols-2 gap-4">
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Database <span class="text-red-500">*</span></label>
            <input type="text" name="db_name" value="{{ old('db_name', $account->db_name ?? '') }}" required
                   class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono">
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Username <span class="text-red-500">*</span></label>
            <input type="text" name="username" value="{{ old('username', $account->username ?? '') }}" required
                   class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
        </div>
    </div>
    @endif

    <div class="grid grid-cols-2 gap-4">
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">API key @if(!isset($account))<span class="text-red-500">*</span>@endif</label>
            <input type="password" name="api_key" autocomplete="new-password"
                   placeholder="{{ isset($account) ? 'Leave blank to keep current' : '' }}"
                   class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono">
        </div>
        @if($erpDriver === 'erpnext')
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">API secret</label>
            <input type="password" name="api_secret" autocomplete="new-password"
                   placeholder="{{ isset($account) ? 'Leave blank to keep current' : '' }}"
                   class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono">
        </div>
        @endif
    </div>

    @if($erpDriver === 'erpnext')
    <div class="grid grid-cols-2 gap-4">
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Company</label>
            <input type="text" name="company" value="{{ old('company', $account->company ?? '') }}"
                   class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Selling price list</label>
            <input type="text" name="selling_price_list" value="{{ old('selling_price_list', $account->selling_price_list ?? 'Standard Selling') }}"
                   class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
        </div>
    </div>
    @endif

    @include('dashboard.accounts._mapping-defaults', ['side' => 'erp', 'account' => $account ?? null])
    @endif

    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Timeout (seconds)</label>
        <input type="number" name="timeout" min="5" max="300" value="{{ old('timeout', $account->timeout ?? 30) }}"
               class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
    </div>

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
        <a href="{{ route('dashboard.settings.erp.accounts.index') }}" class="text-sm text-gray-500 hover:text-gray-700 px-4 py-2 border border-gray-300 rounded-lg">{{ ($settingsReadOnly ?? false) ? 'Back' : 'Cancel' }}</a>
    </div>
</form>
@endsection
