@php
    /** @var \App\Services\SettingsService $ss */
    $ss        = app(\App\Services\SettingsService::class);
    $context   = app(\App\Services\ConnectorAccountContext::class);
    $primary   = $ss->primaryEcomDriver();
    $erpLabel  = $ss->erpDisplayName();
    [$ecomLabel, $productMode, $inventoryMode, $customerMode, $salesMode, $inventoryOn] = $context->withEcomDriver($primary, fn () => [
        $ss->ecomDisplayName(),
        $ss->productSyncMode(),
        $ss->inventorySyncMode(),
        $ss->customerSyncMode(),
        $ss->salesOrderSyncMode(),
        $ss->isInventorySyncEnabled(),
    ]);

    // Every other connected shop type keeps its own directions.
    $otherTypes = collect($context->activeEcomDrivers())->reject(fn ($driver) => $driver === $primary)
        ->map(fn ($driver) => $context->withEcomDriver($driver, fn () => [
            'driver' => $driver,
            'label'  => $ss->ecomDisplayName(),
            'modes'  => [
                'product_sync_mode'     => ['Products', $ss->productSyncMode()],
                'inventory_sync_mode'   => ['Inventory', $ss->get("{$driver}.inventory_sync_enabled") === '0' ? 'off' : $ss->inventorySyncMode()],
                'customer_sync_mode'    => ['Customers', $ss->customerSyncMode()],
                'sales_order_sync_mode' => ['Sales orders', $ss->salesOrderSyncMode()],
            ],
        ]));
@endphp

<div class="dir-grid">

    <div class="dir-card">
        <div class="dir-pill"><span>−</span> Product Settings</div>
        <div class="dir-body">
            <div class="dir-row" x-data="{ on: {{ $ss->isProductSyncEnabled() ? 'true' : 'false' }} }">
                <div class="dir-label">Enable Product</div>
                <div class="toggle-wrap" style="padding-top:0">
                    <div class="toggle-track" :class="on?'on':''" @click="on=!on"><div class="toggle-thumb"></div></div>
                    <span class="toggle-label" x-text="on?'On':'Off'" :style="on?'color:#f97316;font-weight:700':''"></span>
                    <template x-if="on"><input type="hidden" name="product_sync_enabled" value="1"></template>
                    <template x-if="!on"><input type="hidden" name="product_sync_enabled" value="0"></template>
                </div>
            </div>
            <div class="dir-row" style="flex-direction:column;align-items:flex-start;gap:10px;" x-data="{ mode: '{{ $productMode }}' }">
                <div class="dir-label">Sync Direction</div>
                <input type="hidden" name="product_sync_mode" :value="mode">
                <div class="sync-mode-group">
                    <button type="button" :class="mode==='erp_to_ecom' ? 'smode-btn active' : 'smode-btn'" @click="mode='erp_to_ecom'">
                        <span class="smode-arrow">→</span> {{ $erpLabel }} → {{ $ecomLabel }}
                    </button>
                    <button type="button" :class="mode==='ecom_to_erp' ? 'smode-btn active' : 'smode-btn'" @click="mode='ecom_to_erp'">
                        <span class="smode-arrow">→</span> {{ $ecomLabel }} → {{ $erpLabel }}
                    </button>
                </div>
                <div class="flow-diagram" x-show="mode==='erp_to_ecom'">
                    <span class="flow-node">{{ $erpLabel }}</span><span class="flow-arrow">→</span><span class="flow-node">{{ $ecomLabel }}</span>
                </div>
                <div class="flow-diagram" x-show="mode==='ecom_to_erp'">
                    <span class="flow-node">{{ $ecomLabel }}</span><span class="flow-arrow">→</span><span class="flow-node">{{ $erpLabel }}</span>
                </div>
            </div>
        </div>
    </div>

    <div class="dir-card">
        <div class="dir-pill"><span>−</span> Inventory Settings</div>
        <div class="dir-body">
            <div class="dir-row" x-data="{ on: {{ $inventoryOn ? 'true' : 'false' }} }">
                <div class="dir-label">Enable Inventory</div>
                <div class="toggle-wrap" style="padding-top:0">
                    <div class="toggle-track" :class="on?'on':''" @click="on=!on"><div class="toggle-thumb"></div></div>
                    <span class="toggle-label" x-text="on?'On':'Off'" :style="on?'color:#f97316;font-weight:700':''"></span>
                    <template x-if="on"><input type="hidden" name="inventory_sync_enabled" value="1"></template>
                    <template x-if="!on"><input type="hidden" name="inventory_sync_enabled" value="0"></template>
                </div>
            </div>
            <div class="dir-row" style="flex-direction:column;align-items:flex-start;gap:10px;" x-data="{ mode: '{{ $inventoryMode }}' }">
                <div class="dir-label">Inventory Sync Direction</div>
                <input type="hidden" name="inventory_sync_mode" :value="mode">
                <div class="sync-mode-group">
                    <button type="button" :class="mode==='erp_to_ecom' ? 'smode-btn active' : 'smode-btn'" @click="mode='erp_to_ecom'">
                        <span class="smode-arrow">→</span> {{ $erpLabel }} → {{ $ecomLabel }}
                    </button>
                    <button type="button" :class="mode==='ecom_to_erp' ? 'smode-btn active' : 'smode-btn'" @click="mode='ecom_to_erp'">
                        <span class="smode-arrow">→</span> {{ $ecomLabel }} → {{ $erpLabel }}
                    </button>
                </div>
                <div class="flow-diagram" x-show="mode==='erp_to_ecom'">
                    <span class="flow-node">{{ $erpLabel }}</span><span class="flow-arrow">→</span><span class="flow-node">{{ $ecomLabel }}</span>
                </div>
                <div class="flow-diagram" x-show="mode==='ecom_to_erp'">
                    <span class="flow-node">{{ $ecomLabel }}</span><span class="flow-arrow">→</span><span class="flow-node">{{ $erpLabel }}</span>
                </div>
            </div>
        </div>
    </div>

    <div class="dir-card">
        <div class="dir-pill"><span>−</span> Customer Settings</div>
        <div class="dir-body">
            <div class="dir-row" x-data="{ on: {{ $ss->isCustomerSyncEnabled() ? 'true' : 'false' }} }">
                <div class="dir-label">Enable Customer</div>
                <div class="toggle-wrap" style="padding-top:0">
                    <div class="toggle-track" :class="on?'on':''" @click="on=!on"><div class="toggle-thumb"></div></div>
                    <span class="toggle-label" x-text="on?'On':'Off'" :style="on?'color:#f97316;font-weight:700':''"></span>
                    <template x-if="on"><input type="hidden" name="customer_sync_enabled" value="1"></template>
                    <template x-if="!on"><input type="hidden" name="customer_sync_enabled" value="0"></template>
                </div>
            </div>
            <div class="dir-row" style="flex-direction:column;align-items:flex-start;gap:10px;" x-data="{ mode: '{{ $customerMode }}' }">
                <div class="dir-label">Sync Direction</div>
                <input type="hidden" name="customer_sync_mode" :value="mode">
                <div class="sync-mode-group">
                    <button type="button" :class="mode==='erp_to_ecom' ? 'smode-btn active' : 'smode-btn'" @click="mode='erp_to_ecom'">
                        <span class="smode-arrow">→</span> {{ $erpLabel }} → {{ $ecomLabel }}
                    </button>
                    <button type="button" :class="mode==='ecom_to_erp' ? 'smode-btn active' : 'smode-btn'" @click="mode='ecom_to_erp'">
                        <span class="smode-arrow">→</span> {{ $ecomLabel }} → {{ $erpLabel }}
                    </button>
                </div>
                <div class="flow-diagram" x-show="mode==='erp_to_ecom'">
                    <span class="flow-node">{{ $erpLabel }}</span><span class="flow-arrow">→</span><span class="flow-node">{{ $ecomLabel }}</span>
                </div>
                <div class="flow-diagram" x-show="mode==='ecom_to_erp'">
                    <span class="flow-node">{{ $ecomLabel }}</span><span class="flow-arrow">→</span><span class="flow-node">{{ $erpLabel }}</span>
                </div>
            </div>
        </div>
    </div>

    <div class="dir-card">
        <div class="dir-pill"><span>−</span> Sales Settings</div>
        <div class="dir-body">
            <div class="dir-row" x-data="{ on: {{ $ss->isSalesOrderSyncEnabled() ? 'true' : 'false' }} }">
                <div class="dir-label">Enable Sales Order</div>
                <div class="toggle-wrap" style="padding-top:0">
                    <div class="toggle-track" :class="on?'on':''" @click="on=!on"><div class="toggle-thumb"></div></div>
                    <span class="toggle-label" x-text="on?'On':'Off'" :style="on?'color:#f97316;font-weight:700':''"></span>
                    <template x-if="on"><input type="hidden" name="sales_order_sync_enabled" value="1"></template>
                    <template x-if="!on"><input type="hidden" name="sales_order_sync_enabled" value="0"></template>
                </div>
            </div>
            <div class="dir-row" style="flex-direction:column;align-items:flex-start;gap:10px;" x-data="{ mode: '{{ $salesMode }}' }">
                <div class="dir-label">Sales Order Sync Direction</div>
                <input type="hidden" name="sales_order_sync_mode" :value="mode">
                <div class="sync-mode-group">
                    <button type="button" :class="mode==='erp_to_ecom' ? 'smode-btn active' : 'smode-btn'" @click="mode='erp_to_ecom'">
                        <span class="smode-arrow">→</span> {{ $erpLabel }} → {{ $ecomLabel }}
                    </button>
                    <button type="button" :class="mode==='ecom_to_erp' ? 'smode-btn active' : 'smode-btn'" @click="mode='ecom_to_erp'">
                        <span class="smode-arrow">→</span> {{ $ecomLabel }} → {{ $erpLabel }}
                    </button>
                </div>
                <div class="flow-diagram" x-show="mode==='erp_to_ecom'">
                    <span class="flow-node">{{ $erpLabel }}</span><span class="flow-arrow">→</span><span class="flow-node">{{ $ecomLabel }}</span>
                </div>
                <div class="flow-diagram" x-show="mode==='ecom_to_erp'">
                    <span class="flow-node">{{ $ecomLabel }}</span><span class="flow-arrow">→</span><span class="flow-node">{{ $erpLabel }}</span>
                </div>
            </div>
        </div>
    </div>

</div>

@foreach($otherTypes as $type)
<div class="dir-grid">
    <div class="dir-card">
        <div class="dir-pill"><span>−</span> {{ $type['label'] }} Sync Direction</div>
        <div class="dir-body">
            <p class="text-xs text-gray-500 px-1 pb-2">{{ $type['label'] }} is also connected, so it has its own directions. The On/Off switches above apply to all; its stock sync can also be set to Off here.</p>
            @foreach($type['modes'] as $key => [$name, $mode])
            <div class="dir-row">
                <div class="dir-label">{{ $name }}</div>
                <select name="other_sync_modes[{{ $type['driver'] }}][{{ $key }}]" class="text-sm border border-gray-300 rounded-lg px-3 py-2">
                    <option value="erp_to_ecom" @selected($mode === 'erp_to_ecom')>{{ $erpLabel }} → {{ $type['label'] }}</option>
                    <option value="ecom_to_erp" @selected($mode === 'ecom_to_erp')>{{ $type['label'] }} → {{ $erpLabel }}</option>
                    @if($key === 'inventory_sync_mode')
                    <option value="off" @selected($mode === 'off')>Off</option>
                    @endif
                </select>
            </div>
            @endforeach
        </div>
    </div>
</div>
@endforeach
