<?php

namespace App\Support;

/**
 * Reads the billing or shipping address of an ecommerce order, whichever
 * key style the platform uses (billingAddress / billing_address, zip / pincode ...).
 */
class OrderAddress
{
    /**
     * @param  array<string, mixed>  $order
     * @return array<string, string> empty when the order has no usable address of that kind
     */
    public static function fromOrder(array $order, string $kind): array
    {
        $raw = $order[$kind . 'Address'] ?? $order[$kind . '_address'] ?? null;

        if (!is_array($raw)) {
            return [];
        }

        $read = static function (string ...$keys) use ($raw): string {
            foreach ($keys as $key) {
                if (is_scalar($raw[$key] ?? null) && trim((string) $raw[$key]) !== '') {
                    return trim((string) $raw[$key]);
                }
            }

            return '';
        };

        $firstName = $read('firstName', 'first_name');
        $lastName  = $read('lastName', 'last_name');
        $country   = $read('countryCodeV2', 'countryCode', 'country_code', 'country');

        $address = array_filter([
            'firstName'     => $firstName,
            'lastName'      => $lastName,
            'name'          => trim("{$firstName} {$lastName}") ?: $read('name'),
            'address1'      => $read('address1'),
            'address2'      => $read('address2'),
            'city'          => $read('city'),
            'zip'           => $read('zip', 'pincode', 'postcode'),
            'province'      => $read('province'),
            'provinceCode'  => $read('provinceCode', 'province_code'),
            'countryCode'   => $country,
            'countryCodeV2' => $country,
            'country_code'  => $country,
            'phone'         => $read('phone'),
        ], static fn ($v) => $v !== '');

        // A name or phone on its own is not an address.
        return isset($address['address1']) || isset($address['city']) || isset($address['zip']) ? $address : [];
    }
}
