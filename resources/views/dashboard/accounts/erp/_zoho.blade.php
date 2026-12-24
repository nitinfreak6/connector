@php $dataCentre = old('data_centre', \App\Services\Erp\Zoho\ZohoClient::dataCentre($account->url ?? null)); @endphp

@if(!isset($account))
<div class="border border-indigo-200 bg-indigo-50/60 rounded-lg p-4 text-sm text-gray-700">
    <p class="font-semibold text-gray-800 mb-1">Get the three values from Zoho's API console</p>
    <ol class="list-decimal list-inside space-y-1">
        <li>Open <a href="https://api-console.zoho.{{ $dataCentre }}/" target="_blank" rel="noopener" class="text-indigo-600 hover:underline">api-console.zoho.{{ $dataCentre }}</a>, choose <strong>Self Client</strong>, then Create.</li>
        <li>Copy the <strong>Client ID</strong> and <strong>Client Secret</strong> (tab "Client Secret") into this form.</li>
        <li>On the tab "Generate Code", enter the scope <code class="bg-white px-1 rounded">ZohoInventory.FullAccess.all</code>, a description, 10 minutes, then Create.</li>
        <li>Choose your organization if asked, paste the <strong>code</strong> here and press Save before the 10 minutes are over.</li>
    </ol>
</div>
@else
<div class="text-sm text-gray-600">Connected to organization <strong>{{ $account->company ?: $account->db_name }}</strong>.</div>
@endif

<div>
    <label class="block text-sm font-medium text-gray-700 mb-1">Data centre <span class="text-red-500">*</span></label>
    <select name="data_centre" class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
        @foreach(\App\Services\Erp\Zoho\ZohoClient::dataCentres() as $tld => $label)
            <option value="{{ $tld }}" @selected($dataCentre === $tld)>{{ $label }} (zoho.{{ $tld }})</option>
        @endforeach
    </select>
    <p class="text-xs text-gray-400 mt-1">The ending of the address you see when signed in to Zoho.</p>
</div>

<div class="grid grid-cols-2 gap-4">
    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Client ID <span class="text-red-500">*</span></label>
        <input type="text" name="client_id" value="{{ old('client_id', $account->username ?? '') }}" required autocomplete="off"
               class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono">
    </div>
    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Client Secret @if(!isset($account))<span class="text-red-500">*</span>@endif</label>
        <input type="password" name="client_secret" autocomplete="new-password" @required(!isset($account))
               placeholder="{{ isset($account) ? 'Leave blank to keep current' : '' }}"
               class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono">
    </div>
</div>

<div>
    <label class="block text-sm font-medium text-gray-700 mb-1">Code from "Generate Code" @if(!isset($account))<span class="text-red-500">*</span>@endif</label>
    <input type="password" name="grant_code" autocomplete="off" @required(!isset($account))
           placeholder="{{ isset($account) ? 'Only needed to connect again' : '' }}"
           class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono">
</div>
