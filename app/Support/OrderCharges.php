<?php

namespace App\Support;

/**
 * Tax, discount, delivery charge and total of a store order, in one shape for every ERP.
 * Reads both the GraphQL (camelCase) and REST (snake_case) field names.
 */
class OrderCharges
{
    /**
     * @return array{
     *   taxes_included: bool,
     *   line_taxes: list<list<array{title: string, rate: float}>>|null,
     *   line_discounts: list<array{unit_price: float, qty: float, amount: float}>|null,
     *   shipping: list<array{title: string, amount: float, taxes: list<array{title: string, rate: float}>}>,
     *   total: float|null
     * }
     * line_taxes / line_discounts are null when the order carries no such information at all.
     * A line discount is everything taken off that line, order-wide codes included.
     */
    public static function fromOrder(array $order): array
    {
        $lineTaxes = [];
        $hasTaxData = false;
        $lineDiscounts = [];
        $hasDiscountData = false;

        foreach (array_values((array) ($order['lineItems'] ?? $order['line_items'] ?? [])) as $line) {
            $key = isset($line['taxLines']) ? 'taxLines' : (isset($line['tax_lines']) ? 'tax_lines' : null);
            $hasTaxData = $hasTaxData || $key !== null;
            $lineTaxes[] = $key === null ? [] : self::taxes((array) $line[$key]);

            $discount = self::discount((array) $line);
            $hasDiscountData = $hasDiscountData || $discount !== null;
            $lineDiscounts[] = [
                'unit_price' => (float) (data_get($line, 'originalUnitPriceSet.shopMoney.amount') ?? $line['price'] ?? 0),
                'qty'        => (float) ($line['quantity'] ?? 1),
                'amount'     => $discount ?? 0.0,
            ];
        }

        $shipping = [];
        foreach ((array) ($order['shippingLines'] ?? $order['shipping_lines'] ?? []) as $line) {
            // Original price less every discount on it; else whatever discounted price is given.
            $discount = self::discount((array) $line);
            $original = data_get($line, 'originalPriceSet.shopMoney.amount') ?? $line['price'] ?? null;
            $amount   = $discount && $original !== null
                ? round((float) $original - $discount, 2)
                : (float) (data_get($line, 'discountedPriceSet.shopMoney.amount') ?? $line['discounted_price'] ?? $original ?? 0);

            if ($amount <= 0) {
                continue;
            }

            $shipping[] = [
                'title'  => trim((string) ($line['title'] ?? '')) ?: 'Standard',
                'amount' => $amount,
                'taxes'  => self::taxes((array) ($line['taxLines'] ?? $line['tax_lines'] ?? [])),
            ];
        }

        $total = data_get($order, 'currentTotalPriceSet.shopMoney.amount')
            ?? $order['current_total_price']
            ?? $order['total_price']
            ?? null;

        return [
            'taxes_included' => (bool) ($order['taxesIncluded'] ?? $order['taxes_included'] ?? false),
            'line_taxes'     => $hasTaxData ? $lineTaxes : null,
            'line_discounts' => $hasDiscountData ? $lineDiscounts : null,
            'shipping'       => $shipping,
            'total'          => is_numeric($total) ? (float) $total : null,
        ];
    }

    /** Sum of a line's discount allocations; null when it carries no such list. */
    private static function discount(array $line): ?float
    {
        $allocations = $line['discountAllocations'] ?? $line['discount_allocations'] ?? null;

        if (!is_array($allocations)) {
            return null;
        }

        return round(array_sum(array_map(
            fn ($a) => (float) (data_get($a, 'allocatedAmountSet.shopMoney.amount') ?? data_get($a, 'amount') ?? 0),
            $allocations
        )), 2);
    }

    /** @return list<array{title: string, rate: float}> */
    private static function taxes(array $taxLines): array
    {
        $taxes = [];

        foreach ($taxLines as $tax) {
            $rate = (float) ($tax['rate'] ?? 0);
            if ($rate > 0) {
                $taxes[] = ['title' => trim((string) ($tax['title'] ?? '')), 'rate' => $rate];
            }
        }

        return $taxes;
    }
}
