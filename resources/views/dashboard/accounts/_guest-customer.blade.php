{{-- Guest customer per store x ERP account, used only for orders with no email and no name. --}}
@php
    $guestSettings    = app(\App\Services\SettingsService::class);
    $guestErpName     = $guestSettings->erpDisplayName();
    $guestErpAccounts = \App\Models\ErpAccount::where('driver', $guestSettings->erpDriver())
        ->where('is_active', true)->orderBy('id')->get();
@endphp

@if($guestErpAccounts->isNotEmpty())
<div class="pt-2 border-t border-gray-100">
    <p class="text-sm font-medium text-gray-700 mt-3">Guest customer <span class="font-normal text-gray-400">(optional)</span></p>
    <p class="text-xs text-gray-400 mb-2">
        Enter the {{ $guestErpName }} customer ID that receives orders with no email and no name.
        Leave empty to stop such orders with an error.
    </p>

    @foreach($guestErpAccounts as $guestErp)
    <div class="mb-2">
        <label class="block text-xs text-gray-600 mb-1">{{ $guestErpName }} account: {{ $guestErp->displayLabel() }}</label>
        <input type="text" name="guest_customers[{{ $guestErp->id }}]"
               value="{{ old('guest_customers.' . $guestErp->id, $account?->guestCustomerFor($guestErp->id)) }}"
               placeholder="{{ $guestErpName }} customer ID"
               class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono">
    </div>
    @endforeach
</div>
@endif
