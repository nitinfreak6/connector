@extends('dashboard.layout')
@section('page-title', 'Mapping Defaults')

@section('content')

@include('dashboard.settings._flash')

<div class="mb-6">
    <h1 class="text-2xl font-bold text-gray-800">Mapping Defaults</h1>
    <p class="text-sm text-gray-500 mt-1 max-w-3xl">
        Global fallbacks for all {{ $ecomDisplayName }} × {{ $erpDisplayName }} account pairs.
        When a warehouse, category, or other mapped value has <strong>no matching row</strong> in
        <a href="{{ route('dashboard.mappings.index', 'warehouse') }}" class="text-indigo-600 hover:underline">Mappings</a>,
        sync uses the defaults below — for both directions (ecom → erp and erp → ecom).
    </p>
</div>

<form method="POST" action="{{ route('dashboard.settings.mapping-defaults.update') }}" id="mapping-defaults-form">
    @csrf
    @method('PUT')

    <div class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden mb-6">
        <div class="px-5 py-3 border-b border-gray-100 bg-gray-50">
            <h2 class="text-sm font-semibold text-gray-700">Fallback values</h2>
            <p class="text-xs text-gray-400 mt-0.5">
                Example: Shopify category “Electronics” is not mapped → use default ERP category “Products”.
                ERP warehouse “Stores - S” is not mapped → use default Shopify location.
            </p>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-100 bg-gray-50/80">
                        <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">Mapping type</th>
                        <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">
                            Default ERP value
                            <span class="block font-normal normal-case text-gray-400">ecom → erp fallback</span>
                        </th>
                        <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">
                            Default Ecom value
                            <span class="block font-normal normal-case text-gray-400">erp → ecom fallback</span>
                        </th>
                        <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase w-28">Load options</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($types as $type)
                        @php
                            $row = $configured[$type] ?? ['erp' => null, 'ecom' => null];
                            $label = app(\App\Services\MappingDefaultService::class)->typeLabel($type);
                        @endphp
                        <tr class="border-b border-gray-50 hover:bg-gray-50/50" data-type="{{ $type }}">
                            <td class="px-4 py-3 font-medium text-gray-800 align-top">{{ $label }}</td>
                            <td class="px-4 py-3 align-top">
                                <select name="mapping_defaults[{{ $type }}][erp]"
                                        id="default-erp-{{ $type }}"
                                        class="w-full min-w-[200px] border border-gray-200 rounded-lg px-2 py-1.5 text-sm default-select"
                                        data-side="erp">
                                    <option value="">— None —</option>
                                    @if($row['erp'])
                                        <option value="{{ $row['erp'] }}" selected>{{ $row['erp'] }}</option>
                                    @endif
                                </select>
                                <input type="text"
                                       placeholder="Or type ERP id / name"
                                       value="{{ $row['erp'] ?? '' }}"
                                       class="mt-1 w-full border border-gray-100 rounded px-2 py-1 text-xs text-gray-600"
                                       data-target="default-erp-{{ $type }}"
                                       oninput="syncDefaultInput(this)">
                            </td>
                            <td class="px-4 py-3 align-top">
                                <select name="mapping_defaults[{{ $type }}][ecom]"
                                        id="default-ecom-{{ $type }}"
                                        class="w-full min-w-[200px] border border-gray-200 rounded-lg px-2 py-1.5 text-sm default-select"
                                        data-side="ecom">
                                    <option value="">— None —</option>
                                    @if($row['ecom'])
                                        <option value="{{ $row['ecom'] }}" selected>{{ $row['ecom'] }}</option>
                                    @endif
                                </select>
                                <input type="text"
                                       placeholder="Or type ecom id / label"
                                       value="{{ $row['ecom'] ?? '' }}"
                                       class="mt-1 w-full border border-gray-100 rounded px-2 py-1 text-xs text-gray-600"
                                       data-target="default-ecom-{{ $type }}"
                                       oninput="syncDefaultInput(this)">
                            </td>
                            <td class="px-4 py-3 align-top">
                                <button type="button"
                                        class="text-xs text-indigo-600 hover:underline load-erp-btn"
                                        data-type="{{ $type }}">ERP list</button>
                                <span class="text-gray-300 mx-1">|</span>
                                <button type="button"
                                        class="text-xs text-indigo-600 hover:underline load-ecom-btn"
                                        data-type="{{ $type }}">Ecom list</button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-5 py-8 text-center text-gray-400 text-sm">
                                No mapping types available — enable product, inventory, customer, or order sync in Global Settings.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @include('dashboard.settings._save-bar')
</form>

<script>
const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '{{ csrf_token() }}';

function syncDefaultInput(input) {
    const sel = document.getElementById(input.dataset.target);
    if (!sel) return;
    const val = input.value;
    if (val === '') {
        sel.value = '';
        return;
    }
    let opt = [...sel.options].find(o => o.value === val);
    if (!opt) {
        opt = document.createElement('option');
        opt.value = val;
        opt.textContent = val;
        sel.appendChild(opt);
    }
    sel.value = val;
}

function fillSelect(selectId, fields, currentValue) {
    const sel = document.getElementById(selectId);
    if (!sel) return;
    const keep = currentValue || sel.value;
    sel.innerHTML = '<option value="">— None —</option>';
    (fields || []).forEach(f => {
        const opt = document.createElement('option');
        opt.value = f.id;
        opt.textContent = f.label ? `${f.label} (${f.id})` : f.id;
        if (keep && keep === f.id) opt.selected = true;
        sel.appendChild(opt);
    });
    if (keep && ![...sel.options].some(o => o.value === keep)) {
        const opt = document.createElement('option');
        opt.value = keep;
        opt.textContent = keep;
        opt.selected = true;
        sel.appendChild(opt);
    }
    const textInput = sel.closest('td')?.querySelector('input[data-target]');
    if (textInput) textInput.value = sel.value;
}

async function postJson(url) {
    const res = await fetch(url, {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
    });
    return res.json();
}

document.querySelectorAll('.load-erp-btn').forEach(btn => {
    btn.addEventListener('click', async () => {
        const type = btn.dataset.type;
        btn.disabled = true;
        btn.textContent = '…';
        try {
            const data = await postJson(`{{ url('/dashboard/mappings') }}/${type}/fetch-erp-fields`);
            if (data.error) alert(data.error);
            fillSelect(`default-erp-${type}`, data.fields, document.getElementById(`default-erp-${type}`)?.value);
        } catch (e) {
            alert('Failed to load ERP options.');
        } finally {
            btn.disabled = false;
            btn.textContent = 'ERP list';
        }
    });
});

document.querySelectorAll('.load-ecom-btn').forEach(btn => {
    btn.addEventListener('click', async () => {
        const type = btn.dataset.type;
        btn.disabled = true;
        btn.textContent = '…';
        try {
            const data = await postJson(`{{ url('/dashboard/mappings') }}/${type}/fetch-ecom-fields`);
            if (data.error) alert(data.error);
            fillSelect(`default-ecom-${type}`, data.fields, document.getElementById(`default-ecom-${type}`)?.value);
        } catch (e) {
            alert('Failed to load ecom options.');
        } finally {
            btn.disabled = false;
            btn.textContent = 'Ecom list';
        }
    });
});

document.querySelectorAll('.default-select').forEach(sel => {
    sel.addEventListener('change', () => {
        const text = sel.closest('td')?.querySelector('input[data-target]');
        if (text) text.value = sel.value;
    });
});
</script>

@endsection
