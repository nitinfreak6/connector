@php
    $linkClass = fn (bool $active) => 'flex items-center gap-2.5 px-2 py-1.5 text-xs rounded-lg transition-colors '
        . ($active
            ? 'bg-indigo-600 text-white font-medium'
            : 'text-indigo-200 hover:bg-indigo-700/50 hover:text-white');
@endphp

<a href="{{ route('dashboard.settings') }}"
   class="{{ $linkClass(request()->routeIs('dashboard.settings') && !request()->routeIs('dashboard.settings.erp*') && !request()->routeIs('dashboard.settings.ecom*')) }}">
    <svg class="w-3 h-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
    </svg>
    Global Settings
</a>

<a href="{{ route('dashboard.settings.erp.accounts.index') }}"
   class="{{ $linkClass(request()->routeIs('dashboard.settings.erp*')) }}">
    <svg class="w-3 h-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
    </svg>
    {{ $erpDisplayName ?? 'ERP' }} Accounts
</a>

<a href="{{ route('dashboard.settings.ecom.accounts.index') }}"
   class="{{ $linkClass(request()->routeIs('dashboard.settings.ecom*')) }}">
    <svg class="w-3 h-3 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
    </svg>
    {{ $ecomDisplayName ?? 'Ecom' }} Accounts
</a>
