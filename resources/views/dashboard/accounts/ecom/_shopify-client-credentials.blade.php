<div class="border border-gray-200 rounded-lg p-4 space-y-3">
    <p class="text-sm text-gray-600">
        <span class="font-medium text-gray-700">Using a Dev Dashboard app?</span>
        Enter its Client ID and secret and leave the token empty. These tokens last 24 hours, and the connector renews them itself.
    </p>

    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Client ID</label>
        <input type="text" name="client_id" value="{{ old('client_id', $account->client_id ?? '') }}" autocomplete="off"
               class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono">
    </div>

    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1">Client secret</label>
        <input type="password" name="client_secret" autocomplete="new-password"
               placeholder="{{ $account?->usesClientCredentials() ? 'Leave blank to keep current' : '' }}"
               class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono">
    </div>
</div>
