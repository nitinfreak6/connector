<?php

namespace App\Services\Ecom\ThreePl;

use App\Models\AccountPair;
use App\Models\ChannelMapping;
use App\Models\EcomAccount;
use App\Models\ErpAccount;
use App\Models\ProductFieldConfig;
use App\Services\ConnectorAccountContext;
use App\Services\Ecom\DefaultFieldMappings;
use App\Services\Erp\ErpInterface;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Log;

/**
 * Which 3PL account ships which ERP order, by the order's warehouse.
 *
 * Each 3PL account may name one warehouse per ERP account. It then ships that
 * warehouse's orders only. An account with none named ships every warehouse no
 * other 3PL account has named, so a single 3PL needs no setup.
 */
class ThreePlOrderRouting
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly DefaultFieldMappings $mappings,
    ) {}

    /** Why the current account pair must not send this order, or null when it may. */
    public function skipReason(array $order): ?string
    {
        $context = app(ConnectorAccountContext::class);
        $ecomId  = $context->ecomAccountId();
        $erpId   = $context->erpAccountId();

        if (!$ecomId || !$erpId) {
            return null;
        }

        $chosen = $this->choices((int) $erpId);
        $mine   = $chosen->firstWhere('ecom_account_id', $ecomId);
        $others = $chosen->where('ecom_account_id', '!=', $ecomId);

        if ($mine === null && $others->isEmpty()) {
            return null;
        }

        $erp = app(ErpInterface::class);
        if (!method_exists($erp, 'orderWarehouseId')) {
            return null;
        }
        $warehouse = $erp->orderWarehouseId($order);

        if ($mine !== null) {
            return $warehouse === (string) $mine->odoo_id ? null
                : "Not sent: this 3PL ships orders of warehouse {$mine->odoo_label} only.";
        }

        $taken = $others->firstWhere('odoo_id', $warehouse);

        return $taken === null ? null
            : "Not sent: orders of warehouse {$taken->odoo_label} are shipped by "
                . (EcomAccount::find($taken->ecom_account_id)?->name ?? 'another 3PL account') . '.';
    }

    /**
     * What the account screen offers: one entry per ERP account the 3PL account
     * is linked to. Empty when the ERP driver has no warehouses to choose from.
     *
     * @return list<array{erp: ErpAccount, warehouses: list<array<string, mixed>>, selected: ?string, error: ?string}>
     */
    public function formOptions(?EcomAccount $account): array
    {
        $options = [];

        foreach ($this->linkedErpAccounts($account) as $erp) {
            $selected = $account ? $this->choices($erp->id)->firstWhere('ecom_account_id', $account->id) : null;

            try {
                $warehouses = $this->warehouses($erp);
                $error      = null;
            } catch (\Throwable $e) {
                Log::warning("Warehouses of ERP account #{$erp->id} could not be read: " . $e->getMessage());
                $warehouses = [];
                $error      = 'Could not read its warehouses, so the saved choice is kept.';
            }

            if ($warehouses === null) {
                continue;
            }

            $options[] = [
                'erp'        => $erp,
                'warehouses' => $warehouses,
                'selected'   => $selected?->odoo_id,
                'error'      => $error,
            ];
        }

        return $options;
    }

    /**
     * Save the choices from the account screen and move the 3PL's stock location
     * into the chosen warehouse.
     *
     * @param  array<int|string, ?string>  $input  ERP account id => warehouse id ('' = all others)
     * @return string note for the "saved" message
     */
    public function save(EcomAccount $account, array $input): string
    {
        $note = '';

        foreach ($this->linkedErpAccounts($account) as $erp) {
            if (!array_key_exists($erp->id, $input)) {
                continue;
            }

            $wanted = (string) ($input[$erp->id] ?? '');
            $key    = [
                'type'            => ChannelMapping::TYPE_ORDER_WAREHOUSE,
                'ecom_account_id' => $account->id,
                'erp_account_id'  => $erp->id,
            ];
            $current = (string) (ChannelMapping::where($key)->value('odoo_id') ?? '');

            try {
                if ($wanted !== $current) {
                    if ($wanted === '') {
                        ChannelMapping::where($key)->delete();
                    } else {
                        $warehouse = collect($this->warehouses($erp) ?? [])->firstWhere('id', $wanted);
                        if ($warehouse === null) {
                            continue;
                        }
                        ChannelMapping::updateOrCreate($key, [
                            'channel'    => ChannelMapping::CHANNEL_SHOPIFY,
                            'odoo_id'    => $wanted,
                            'odoo_label' => $warehouse['name'],
                            'is_active'  => true,
                        ]);
                    }

                    $moved = $this->mappings->moveWarehouseMapping($account, $erp);
                    if ($moved !== null) {
                        $note .= "; its stock now goes to {$moved} (stock already in the old location stays there)";
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("Order warehouse of account #{$account->id} on ERP #{$erp->id}: " . $e->getMessage());
                $note .= "; the stock location in {$erp->displayLabel()} could not be updated, save again";
            }

            $note .= $this->overlapNote($account, $erp);
        }

        return $note;
    }

    /** Warns when another active 3PL account would receive the same orders. */
    private function overlapNote(EcomAccount $account, ErpAccount $erp): string
    {
        $chosen = $this->choices($erp->id)->pluck('odoo_id', 'ecom_account_id');
        $mine   = $chosen[$account->id] ?? null;

        $linked = ProductFieldConfig::where('erp_account_id', $erp->id)->distinct()->pluck('ecom_account_id');
        $same   = EcomAccount::forDriver($this->settings->ecomDriver())->active()
            ->whereIn('id', $linked)->where('id', '!=', $account->id)->get()
            ->filter(fn (EcomAccount $other) => ($chosen[$other->id] ?? null) === $mine);

        return $account->is_active && $same->isNotEmpty()
            ? "; note: {$same->pluck('name')->implode(', ')} gets the same {$erp->displayLabel()} orders, so they would ship twice. Choose a different warehouse"
            : '';
    }

    /** @return \Illuminate\Support\Collection<int, ChannelMapping> */
    private function choices(int $erpAccountId): \Illuminate\Support\Collection
    {
        return ChannelMapping::where('type', ChannelMapping::TYPE_ORDER_WAREHOUSE)
            ->where('erp_account_id', $erpAccountId)
            // Deleted accounts leave rows behind; a paused one still keeps its warehouse.
            ->whereIn('ecom_account_id', EcomAccount::pluck('id'))
            ->get();
    }

    /** @return list<ErpAccount> */
    private function linkedErpAccounts(?EcomAccount $account): array
    {
        $query = ErpAccount::active()->forDriver($this->settings->erpDriver());

        $ids = $account === null ? collect() : ProductFieldConfig::where('ecom_account_id', $account->id)
            ->distinct()->pluck('erp_account_id')
            ->merge(AccountPair::active()->where('ecom_account_id', $account->id)->pluck('erp_account_id'));

        if ($ids->isEmpty()) {
            return (clone $query)->orderByDesc('is_default')->limit(1)->get()->all();
        }

        return $query->whereIn('id', $ids)->orderByDesc('is_default')->get()->all();
    }

    /**
     * @return list<array<string, mixed>>|null null when the ERP driver cannot list warehouses
     */
    private function warehouses(ErpAccount $erp): ?array
    {
        $context  = app(ConnectorAccountContext::class);
        $previous = $context->erpAccount();
        $context->setErpAccount($erp);

        try {
            $adapter = app(ErpInterface::class);

            return method_exists($adapter, 'warehouses') ? $adapter->warehouses() : null;
        } finally {
            $context->setErpAccount($previous);
        }
    }
}
