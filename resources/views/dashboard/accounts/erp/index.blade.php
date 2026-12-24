@extends('dashboard.layout')
@section('page-title', $driverLabel . ' Accounts')

@section('content')
<div class="flex items-center justify-between mb-6">
    <div>
        <h1 class="text-2xl font-bold text-gray-800">{{ $driverLabel }} Accounts</h1>
        <p class="text-sm text-gray-500 mt-1">
            ERP credentials per client/instance. Connect stores to ERP accounts in
            <a href="{{ route('dashboard.product-field-config.index') }}" class="text-indigo-600 hover:underline">Field Config</a>.
        </p>
    </div>
    @unless($settingsReadOnly ?? false)
    <div class="flex items-center gap-2">
        @foreach($extraDrivers as $slug => $label)
            @if($slug !== $activeDriver)
            <a href="{{ route('dashboard.settings.erp.accounts.create', ['driver' => $slug]) }}"
               class="inline-flex items-center gap-1.5 border border-indigo-600 text-indigo-600 hover:bg-indigo-50 px-4 py-2 rounded-lg text-sm font-medium">
                + Add {{ $label }} Account
            </a>
            @endif
        @endforeach
        <a href="{{ route('dashboard.settings.erp.accounts.create') }}"
           class="inline-flex items-center gap-1.5 bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium">
            + Add ERP Account
        </a>
    </div>
    @endunless
</div>

@if($settingsReadOnly ?? false)
<div class="mb-4 px-4 py-3 bg-amber-50 border border-amber-200 text-amber-800 rounded-lg text-sm">
    View only — account data is visible in the table below. You cannot add, edit, or delete.
</div>
@endif

@if(session('success'))
    <div class="mb-4 px-4 py-3 bg-emerald-50 border border-emerald-200 text-emerald-700 rounded-lg text-sm">{{ session('success') }}</div>
@endif

<div class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
    <table class="w-full text-sm">
        <thead class="bg-gray-50 border-b border-gray-100">
            <tr>
                <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase">#</th>
                <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Name</th>
                <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase">URL</th>
                <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Status</th>
                @unless($settingsReadOnly ?? false)
                <th class="px-5 py-3 text-right text-xs font-semibold text-gray-500 uppercase">Actions</th>
                @endunless
            </tr>
        </thead>
        <tbody>
            @forelse($accounts as $i => $account)
            <tr class="border-b border-gray-50 hover:bg-gray-50">
                <td class="px-5 py-3 text-gray-400">{{ $i + 1 }}</td>
                <td class="px-5 py-3 font-medium text-gray-800">
                    {{ $account->name }}
                    @if($account->driver !== $activeDriver)
                        <span class="ml-1 text-xs bg-amber-100 text-amber-800 px-1.5 py-0.5 rounded">{{ $extraDrivers[$account->driver] ?? $account->driver }} · not syncing</span>
                    @endif
                    @if($account->is_default)
                        <span class="ml-1 text-xs bg-indigo-100 text-indigo-700 px-1.5 py-0.5 rounded">Default</span>
                    @endif
                </td>
                <td class="px-5 py-3 text-gray-600 font-mono text-xs truncate max-w-xs">{{ $account->url }}</td>
                <td class="px-5 py-3">
                    @if($account->is_active)
                        <span class="text-xs bg-emerald-100 text-emerald-700 px-2 py-0.5 rounded-full">Active</span>
                    @else
                        <span class="text-xs bg-gray-100 text-gray-600 px-2 py-0.5 rounded-full">Inactive</span>
                    @endif
                </td>
                @unless($settingsReadOnly ?? false)
                <td class="px-5 py-3 text-right space-x-2">
                    <a href="{{ route('dashboard.settings.erp.accounts.edit', $account) }}"
                       class="inline-flex items-center justify-center w-8 h-8 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg" title="Edit">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                    </a>
                    <form method="POST" action="{{ route('dashboard.settings.erp.accounts.destroy', $account) }}" class="inline"
                          onsubmit="return confirm('Delete this ERP account?')">
                        @csrf @method('DELETE')
                        <button type="submit" class="inline-flex items-center justify-center w-8 h-8 bg-red-600 hover:bg-red-700 text-white rounded-lg" title="Delete">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                        </button>
                    </form>
                </td>
                @endunless
            </tr>
            @empty
            <tr>
                <td colspan="{{ ($settingsReadOnly ?? false) ? 4 : 5 }}" class="px-5 py-8 text-center text-gray-400">
                    No ERP accounts yet.
                    @unless($settingsReadOnly ?? false)
                    <a href="{{ route('dashboard.settings.erp.accounts.create') }}" class="text-indigo-600 hover:underline ml-1">Add one →</a>
                    @endunless
                </td>
            </tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection
