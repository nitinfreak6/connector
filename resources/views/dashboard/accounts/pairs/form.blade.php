@extends('dashboard.layout')
@section('page-title', isset($pair) ? 'Edit Connection' : 'Add Connection')

@section('content')
<div class="mb-6">
    <a href="{{ route('dashboard.settings.pairs.index') }}" class="text-sm text-indigo-600 hover:underline">← Account Connections</a>
    <h1 class="text-2xl font-bold text-gray-800 mt-2">{{ isset($pair) ? 'Edit' : 'Add' }} Connection</h1>
</div>

@if($errors->any())
<div class="mb-4 bg-red-50 border border-red-200 text-red-700 px-4 py-3 rounded-lg text-sm">
    <ul class="list-disc list-inside">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
</div>
@endif

<form method="POST" data-lock-submit
      action="{{ isset($pair) ? route('dashboard.settings.pairs.update', $pair) : route('dashboard.settings.pairs.store') }}"
      class="bg-white rounded-xl border border-gray-200 shadow-sm p-6 max-w-2xl space-y-4">
    @csrf
    @if(isset($pair)) @method('PUT') @endif

    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Label (optional)</label>
        <input type="text" name="name" value="{{ old('name', $pair->name ?? '') }}"
               placeholder="Auto-generated from store names if blank"
               class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
    </div>

    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">{{ $ecomDisplayName }} store <span class="text-red-500">*</span></label>
        <select name="ecom_account_id" required class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
            <option value="">Select store…</option>
            @foreach($ecomAccounts as $ecom)
                <option value="{{ $ecom->id }}" @selected(old('ecom_account_id', $pair->ecom_account_id ?? '') == $ecom->id)>
                    {{ $ecom->name ?: $ecom->shopHandle() }}
                </option>
            @endforeach
        </select>
    </div>

    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">{{ $erpDisplayName }} account <span class="text-red-500">*</span></label>
        <select name="erp_account_id" required class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
            <option value="">Select ERP account…</option>
            @foreach($erpAccounts as $erp)
                <option value="{{ $erp->id }}" @selected(old('erp_account_id', $pair->erp_account_id ?? '') == $erp->id)>
                    {{ $erp->displayLabel() }}
                </option>
            @endforeach
        </select>
    </div>

    <div class="flex gap-6 pt-2">
        <label class="flex items-center gap-2 text-sm text-gray-700">
            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $pair->is_active ?? true)) class="rounded text-indigo-600">
            Active
        </label>
        <label class="flex items-center gap-2 text-sm text-gray-700">
            <input type="checkbox" name="is_default" value="1" @checked(old('is_default', $pair->is_default ?? false)) class="rounded text-indigo-600">
            Default connection
        </label>
    </div>

    <div class="flex gap-3 pt-4 border-t border-gray-100">
        <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white px-5 py-2 rounded-lg text-sm font-medium">Save</button>
        <a href="{{ route('dashboard.settings.pairs.index') }}" class="text-sm text-gray-500 hover:text-gray-700 px-4 py-2 border border-gray-300 rounded-lg">Cancel</a>
    </div>
</form>
@endsection
