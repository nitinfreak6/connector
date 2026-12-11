<?php

namespace App\Services\Erp\Odoo;

use App\Services\ChannelMappingService;
use App\Services\Odoo\OdooService;
use App\Services\SettingsService;
use App\Support\OrderCharges;
use Illuminate\Support\Facades\Log;

/**
 * Carries a store order's discounts, tax and delivery charge onto the Odoo sale order.
 *
 * Taxes: Mappings (tax title -> Odoo tax) first, otherwise the Odoo sales tax
 * with the same rate. Setting ecom_order_tax_mode = "erp" leaves taxes to Odoo.
 * Delivery: one line per store shipping line, using the mapped delivery
 * method's product when there is one.
 *
 * Nothing is created in Odoo's configuration; what cannot be matched is written
 * on the order so it can be fixed there.
 */
class OdooStoreCharges
{
    private const TOTAL_TOLERANCE = 0.05;
    private const SHIPPING_PREFIX = 'Shipping: ';

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(
        private readonly OdooService $odoo,
        private readonly ChannelMappingService $mappings,
        private readonly SettingsService $settings,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  sale.order values with order_line commands
     * @param  array<string, mixed>  $source   the store order
     * @return array<string, mixed>
     */
    public function apply(array $payload, array $source): array
    {
        $this->warnings = [];
        $charges = OrderCharges::fromOrder($source);
        $lines   = $payload['order_line'] ?? [];

        // Without product lines (e.g. a header-only update) there is nothing to price.
        if ($lines === []
            || ($charges['line_taxes'] === null && $charges['line_discounts'] === null && $charges['shipping'] === [])) {
            return $payload;
        }

        // Before taxes, which may convert the price between tax-included and excluded.
        if ($charges['line_discounts'] !== null) {
            $lines = $this->withDiscounts($lines, $charges['line_discounts']);
        }

        $fields   = $this->lineFields();
        $taxField = isset($fields['tax_ids']) ? 'tax_ids' : 'tax_id';
        $setTaxes = $charges['line_taxes'] !== null
            && $this->settings->get('ecom_order_tax_mode', 'store') !== 'erp';
        $saleTaxes = $setTaxes ? $this->saleTaxes($payload) : [];

        if ($setTaxes && count($lines) !== count($charges['line_taxes'])) {
            $this->warnings[] = 'Taxes were not set: the order lines do not match the store lines one to one.';
        } elseif ($setTaxes) {
            foreach (array_values($lines) as $i => $command) {
                // A tax already chosen by field config wins.
                if (!isset($command[2]) || isset($command[2]['tax_ids']) || isset($command[2]['tax_id'])) {
                    continue;
                }

                $lines[$i][2] = $this->withTax($command[2], $charges['line_taxes'][$i], $charges['taxes_included'], $saleTaxes, $taxField);
            }
        }

        if (!$this->hasShippingLine($lines)) {
            foreach ($charges['shipping'] as $shipping) {
                $line = [
                    'name'            => self::SHIPPING_PREFIX . $shipping['title'],
                    'product_uom_qty' => 1,
                    'price_unit'      => $shipping['amount'],
                ];

                if ($productId = $this->deliveryProduct($shipping['title'])) {
                    $line['product_id'] = $productId;
                }
                if (isset($fields['is_delivery'])) {
                    $line['is_delivery'] = true;
                }
                if ($setTaxes) {
                    $line = $this->withTax($line, $shipping['taxes'], $charges['taxes_included'], $saleTaxes, $taxField);
                }

                $lines[] = [0, 0, $line];
            }
        }

        $payload['order_line'] = array_values($lines);

        return $payload;
    }

    /** Writes a note on the order when Odoo's total is not the store's total. */
    public function checkTotal(int $orderId, array $source): void
    {
        $total = OrderCharges::fromOrder($source)['total'];

        try {
            $order = $total === null ? null : ($this->odoo->read('sale.order', [$orderId], ['amount_total'])[0] ?? null);

            if ($order === null || abs((float) $order['amount_total'] - $total) <= self::TOTAL_TOLERANCE) {
                return;
            }

            $note = sprintf('Total differs from the store: store %.2f, Odoo %.2f.', $total, (float) $order['amount_total']);
            $note = trim($note . ' ' . implode(' ', array_unique($this->warnings)));

            Log::warning("OdooStoreCharges: sale.order {$orderId}: {$note}");
            $this->odoo->executeKw('sale.order', 'message_post', [[$orderId]], ['body' => $note]);
        } catch (\Throwable $e) {
            Log::warning("OdooStoreCharges: could not check the total of sale.order {$orderId}: {$e->getMessage()}");
        }
    }

    /**
     * @param  list<array{unit_price: float, qty: float, amount: float}>  $discounts
     */
    private function withDiscounts(array $lines, array $discounts): array
    {
        if (count($lines) !== count($discounts)) {
            if (array_sum(array_column($discounts, 'amount')) > 0) {
                $this->warnings[] = 'Discounts were not set: the order lines do not match the store lines one to one.';
            }

            return $lines;
        }

        foreach (array_values($lines) as $i => $command) {
            $line  = $command[2] ?? null;
            $store = $discounts[$i];

            // A discount from field config wins, and so does a price that is not the
            // store's list price (field config may already map the discounted one).
            if ($line === null || isset($line['discount']) || !isset($line['price_unit'])
                || abs((float) $line['price_unit'] - $store['unit_price']) > 0.005) {
                continue;
            }

            $line['discount'] = 0.0;
            $gross = $store['unit_price'] * $store['qty'];

            if ($store['amount'] > 0 && $gross > 0) {
                $percent = round($store['amount'] / $gross * 100, 2);

                if (abs($gross * $percent / 100 - $store['amount']) < 0.005) {
                    $line['discount'] = $percent;
                } else {
                    // Odoo keeps two decimals on the percentage; a lower price keeps the amount right.
                    $line['price_unit'] = round(($gross - $store['amount']) / $store['qty'], 6);
                }
            }

            $lines[$i][2] = $line;
        }

        return $lines;
    }

    /**
     * @param  list<array{title: string, rate: float}>  $taxes
     * @param  array<int, array<string, mixed>>  $saleTaxes
     */
    private function withTax(array $line, array $taxes, bool $included, array $saleTaxes, string $taxField): array
    {
        if ($taxes === []) {
            // The store charged no tax, so Odoo's product default must not add one.
            $line[$taxField] = [[6, 0, []]];

            return $line;
        }

        $ids = $this->matchTaxes($taxes, $included, $saleTaxes);

        if ($ids === null) {
            $names = implode(', ', array_map(fn ($t) => trim($t['title'] . ' ' . round($t['rate'] * 100, 3) . '%'), $taxes));
            $this->warnings[] = "No Odoo sales tax for {$names}: create it in Odoo or map it under Mappings.";

            return $line;
        }

        $line[$taxField] = [[6, 0, $ids]];

        // The store price and the Odoo tax may disagree on "tax included".
        $odooIncluded = (bool) ($saleTaxes[$ids[0]]['price_include'] ?? $included);
        $rate         = array_sum(array_column($taxes, 'rate'));

        if ($included !== $odooIncluded && isset($line['price_unit'])) {
            $line['price_unit'] = round(
                $included ? (float) $line['price_unit'] / (1 + $rate) : (float) $line['price_unit'] * (1 + $rate),
                6
            );
        }

        return $line;
    }

    /**
     * @param  list<array{title: string, rate: float}>  $taxes
     * @param  array<int, array<string, mixed>>  $saleTaxes  by id
     * @return list<int>|null
     */
    private function matchTaxes(array $taxes, bool $included, array $saleTaxes): ?array
    {
        $driver = $this->settings->ecomDriver();
        $mapped = [];

        foreach ($taxes as $tax) {
            $id = $tax['title'] !== '' ? (int) $this->mappings->resolveReverse('tax', $driver, $tax['title']) : 0;
            if (isset($saleTaxes[$id])) {
                $mapped[] = $id;
            }
        }

        if (count($mapped) === count($taxes)) {
            return array_values(array_unique($mapped));
        }

        // One tax for the whole rate, e.g. 18% for two 9% store lines.
        if ($whole = $this->taxWithRate(array_sum(array_column($taxes, 'rate')), $included, $saleTaxes)) {
            return [$whole];
        }

        $each = [];
        foreach ($taxes as $tax) {
            $each[] = $this->taxWithRate($tax['rate'], $included, $saleTaxes);
        }

        // Two lines landing on the same Odoo tax would charge it only once.
        return !in_array(null, $each, true) && count(array_unique($each)) === count($each) ? $each : null;
    }

    private function taxWithRate(float $rate, bool $included, array $saleTaxes): ?int
    {
        $fallback = null;

        foreach ($saleTaxes as $id => $tax) {
            if (($tax['amount_type'] ?? '') !== 'percent' || abs((float) $tax['amount'] - $rate * 100) > 0.001) {
                continue;
            }
            if ((bool) ($tax['price_include'] ?? false) === $included) {
                return $id;
            }
            $fallback ??= $id;
        }

        return $fallback;
    }

    /** @return array<int, array<string, mixed>> Sales taxes of the order's company, by id. */
    private function saleTaxes(array $payload): array
    {
        $domain  = [['type_tax_use', '=', 'sale'], ['active', '=', true]];
        $company = (int) ($payload['company_id'] ?? 0) ?: $this->odoo->userCompanyId();

        if ($company) {
            $domain[] = ['company_id', '=', $company];
        }

        $rows = $this->odoo->searchRead('account.tax', $domain, ['amount', 'amount_type', 'price_include']);

        return array_column($rows, null, 'id');
    }

    private function deliveryProduct(string $title): ?int
    {
        $carrierId = (int) $this->mappings->resolveReverse('shipping', $this->settings->ecomDriver(), $title);

        if (!$carrierId) {
            return null;
        }

        try {
            $product = $this->odoo->read('delivery.carrier', [$carrierId], ['product_id'])[0]['product_id'] ?? null;

            return is_array($product) ? (int) $product[0] : null;
        } catch (\Throwable $e) {
            Log::warning("OdooStoreCharges: delivery method {$carrierId} not usable: {$e->getMessage()}");

            return null;
        }
    }

    private function hasShippingLine(array $commands): bool
    {
        foreach ($commands as $command) {
            $line = $command[2] ?? [];
            if (!empty($line['is_delivery']) || str_starts_with((string) ($line['name'] ?? ''), self::SHIPPING_PREFIX)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function lineFields(): array
    {
        return (array) $this->odoo->executeKw('sale.order.line', 'fields_get', [], ['attributes' => ['type']]);
    }
}
