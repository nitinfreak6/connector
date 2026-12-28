<?php

namespace App\Services\Erp\Zoho;

use App\Services\ChannelMappingService;
use App\Services\SettingsService;
use App\Support\OrderCharges;

/**
 * Picks the Zoho tax for each line of a store order.
 *
 * Mappings (tax title -> Zoho tax) first, otherwise a Zoho tax with the same
 * total rate. Setting ecom_order_tax_mode = "erp" leaves taxes to Zoho.
 * Nothing is created in Zoho's tax settings; what cannot be matched is reported.
 */
class ZohoStoreTaxes
{
    /** @var list<array<string, mixed>>|null */
    private ?array $taxes = null;

    public function __construct(
        private readonly ZohoClient $zoho,
        private readonly ChannelMappingService $mappings,
        private readonly SettingsService $settings,
    ) {}

    /**
     * @return array{
     *   lines: array<int, string>, shipping: string|null, inclusive: bool, missing: list<string>
     * }  lines is keyed by the store line's position.
     */
    public function forOrder(array $source): array
    {
        $result = ['lines' => [], 'shipping' => null, 'inclusive' => false, 'missing' => []];

        if ($source === [] || $this->settings->get('ecom_order_tax_mode', 'store') === 'erp') {
            return $result;
        }

        $charges = OrderCharges::fromOrder($source);
        $pick = function (array $taxLines) use (&$result): ?string {
            if ($taxLines === []) {
                return null;
            }

            $id = $this->match($taxLines);

            if ($id === null) {
                $result['missing'][] = implode(', ', array_map(
                    fn (array $t) => trim($t['title'] . ' ' . round($t['rate'] * 100, 3) . '%'),
                    $taxLines
                ));
            }

            return $id;
        };

        foreach ($charges['line_taxes'] ?? [] as $i => $taxLines) {
            if ($id = $pick($taxLines)) {
                $result['lines'][$i] = $id;
            }
        }

        foreach ($charges['shipping'] as $shipping) {
            $result['shipping'] ??= $pick($shipping['taxes']);
        }

        $result['inclusive'] = $charges['taxes_included'] && ($result['lines'] !== [] || $result['shipping'] !== null);
        $result['missing']   = array_values(array_unique($result['missing']));

        return $result;
    }

    /** @return list<array{id: string, label: string}> */
    public function options(): array
    {
        return array_map(fn (array $t) => [
            'id'    => (string) $t['tax_id'],
            'label' => $t['tax_name'] . ' (' . (float) $t['tax_percentage'] . '%)',
        ], $this->taxes());
    }

    /** @param  list<array{title: string, rate: float}>  $taxLines */
    private function match(array $taxLines): ?string
    {
        $all    = collect($this->taxes())->keyBy(fn (array $t) => (string) $t['tax_id']);
        $driver = $this->settings->ecomDriver();

        // Every store tax mapped to the same Zoho tax (or the only one is mapped).
        $mapped = array_unique(array_map(
            fn (array $t) => (string) ($t['title'] !== '' ? $this->mappings->resolveReverse('tax', $driver, $t['title']) : ''),
            $taxLines
        ));

        if (count($mapped) === 1 && $all->has($mapped[0])) {
            return $mapped[0];
        }

        $rate  = array_sum(array_column($taxLines, 'rate')) * 100;
        $same  = $all->filter(fn (array $t) => abs((float) $t['tax_percentage'] - $rate) < 0.001);
        $group = count($taxLines) > 1;

        // Several store lines (CGST + SGST) belong to a tax group; one line to a single tax.
        $title = $group ? '' : $taxLines[0]['title'];
        $best  = $same->sortByDesc(fn (array $t) => (((($t['tax_type'] ?? 'tax') === 'tax_group') === $group) ? 2 : 0)
                + ($title !== '' && stripos((string) $t['tax_name'], $title) !== false ? 1 : 0))
            ->first();

        return $best ? (string) $best['tax_id'] : null;
    }

    /** @return list<array<string, mixed>> */
    private function taxes(): array
    {
        return $this->taxes ??= array_values((array) ($this->zoho->get('settings/taxes')['taxes'] ?? []));
    }
}
