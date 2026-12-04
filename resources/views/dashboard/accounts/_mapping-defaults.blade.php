@php
    $side = $side ?? 'erp';
    $accountId = $account->id ?? null;
@endphp

<div class="border border-amber-200 bg-amber-50/60 rounded-lg p-4 space-y-4">
    <div>
        <h3 class="text-sm font-semibold text-gray-800">Mapping fallbacks</h3>
        <p class="text-xs text-gray-500 mt-1">
            Used only when a warehouse or category has <strong>no matching row</strong> in
            <a href="{{ route('dashboard.mappings.index', 'warehouse') }}" class="text-indigo-600 hover:underline">Mappings</a>.
            Mapped values always win (e.g. Baby → Apparel). Unmapped values use these defaults — sync will not fail.
        </p>
    </div>

    @if($side === 'erp')
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Default warehouse</label>
            <div class="flex gap-2">
                <input type="text" name="warehouse"
                       value="{{ old('warehouse', $account->warehouse ?? '') }}"
                       placeholder="e.g. Stores - S"
                       class="flex-1 text-sm border border-gray-300 rounded-lg px-3 py-2">
                @if($accountId)
                    <button type="button" class="load-erp-mapping-options text-xs text-indigo-600 hover:underline px-2 py-2 whitespace-nowrap"
                            data-type="warehouse" data-target="warehouse" data-account-id="{{ $accountId }}">Load list</button>
                @endif
            </div>
            <p class="text-xs text-gray-400 mt-1">Fallback ERP warehouse when Shopify location is not mapped (ecom → erp).</p>
        </div>

        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Default category</label>
            <div class="flex gap-2">
                <input type="text" name="default_mapping_category"
                       value="{{ old('default_mapping_category', $account->default_mapping_category ?? '') }}"
                       placeholder="e.g. Products"
                       class="flex-1 text-sm border border-gray-300 rounded-lg px-3 py-2">
                @if($accountId)
                    <button type="button" class="load-erp-mapping-options text-xs text-indigo-600 hover:underline px-2 py-2 whitespace-nowrap"
                            data-type="category" data-target="default_mapping_category" data-account-id="{{ $accountId }}">Load list</button>
                @endif
            </div>
            <p class="text-xs text-gray-400 mt-1">Fallback ERP item group when Shopify category is not mapped (ecom → erp).</p>
        </div>
    @else
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Default warehouse (Shopify location)</label>
            <div class="flex gap-2">
                <input type="text" name="default_mapping_warehouse"
                       value="{{ old('default_mapping_warehouse', $account->default_mapping_warehouse ?? '') }}"
                       placeholder="gid://shopify/Location/… or numeric id"
                       class="flex-1 text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono text-xs">
                @if($accountId)
                    <button type="button" class="load-ecom-mapping-options text-xs text-indigo-600 hover:underline px-2 py-2 whitespace-nowrap"
                            data-type="warehouse" data-target="default_mapping_warehouse" data-account-id="{{ $accountId }}">Load list</button>
                @endif
            </div>
            <p class="text-xs text-gray-400 mt-1">Fallback Shopify location when ERP warehouse is not mapped (erp → ecom).</p>
        </div>

        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Default category</label>
            <div class="flex gap-2">
                <input type="text" name="default_mapping_category"
                       value="{{ old('default_mapping_category', $account->default_mapping_category ?? '') }}"
                       placeholder="Taxonomy GID or category path"
                       class="flex-1 text-sm border border-gray-300 rounded-lg px-3 py-2 font-mono text-xs">
                @if($accountId)
                    <button type="button" class="load-ecom-mapping-options text-xs text-indigo-600 hover:underline px-2 py-2 whitespace-nowrap"
                            data-type="category" data-target="default_mapping_category" data-account-id="{{ $accountId }}">Load list</button>
                @endif
            </div>
            <p class="text-xs text-gray-400 mt-1">Fallback Shopify category when ERP item group is not mapped (erp → ecom).</p>
        </div>
    @endif
</div>

@if($accountId)
<script>
(function () {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '{{ csrf_token() }}';

    function pickOption(fields, targetName) {
        if (!fields?.length) {
            alert('No options returned.');
            return;
        }
        const labels = fields.map((f, i) => `${i + 1}. ${f.label} (${f.id})`).join('\n');
        const choice = prompt(`Enter number to select:\n\n${labels}`);
        if (!choice) return;
        const idx = parseInt(choice, 10) - 1;
        if (idx < 0 || idx >= fields.length) return;
        const input = document.querySelector(`[name="${targetName}"]`);
        if (input) input.value = fields[idx].id;
    }

    document.querySelectorAll('.load-erp-mapping-options').forEach(btn => {
        btn.addEventListener('click', async () => {
            btn.disabled = true;
            try {
                const res = await fetch(`{{ url('/dashboard/mappings') }}/${btn.dataset.type}/fetch-erp-fields?erp_account_id=${btn.dataset.accountId}`, {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                });
                const data = await res.json();
                if (data.error) alert(data.error);
                else pickOption(data.fields, btn.dataset.target);
            } catch (e) {
                alert('Failed to load ERP options.');
            } finally {
                btn.disabled = false;
            }
        });
    });

    document.querySelectorAll('.load-ecom-mapping-options').forEach(btn => {
        btn.addEventListener('click', async () => {
            btn.disabled = true;
            try {
                const res = await fetch(`{{ url('/dashboard/mappings') }}/${btn.dataset.type}/fetch-ecom-fields?ecom_account_id=${btn.dataset.accountId}`, {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                });
                const data = await res.json();
                if (data.error) alert(data.error);
                else pickOption(data.fields, btn.dataset.target);
            } catch (e) {
                alert('Failed to load ecom options.');
            } finally {
                btn.disabled = false;
            }
        });
    });
})();
</script>
@endif
