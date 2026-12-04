<?php

namespace App\Services\Ecom\ThreePl;

use App\Models\EcomAccount;
use App\Services\Ecom\EcomAccountHandler;

/** 3PL account: shop holds the environment, access_token the API token. */
class ThreePlAccountHandler implements EcomAccountHandler
{
    public function rules(?EcomAccount $existing): array
    {
        return [
            'name'         => 'required|string|max:120',
            'shop'         => 'required|in:' . implode(',', array_keys(ShipBobClient::HOSTS)),
            'access_token' => ($existing ? 'nullable' : 'required') . '|string|max:4000',
            'sync_from'    => 'required|date',
        ];
    }

    public function attributes(array $data): array
    {
        return ['api_version' => ShipBobClient::VERSION];
    }

    public function test(EcomAccount $account): array
    {
        try {
            $channels = (new ShipBobClient((string) $account->shop, (string) $account->decryptedAccessToken()))
                ->get('/channel')['items'] ?? [];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'Connection test failed: ' . $e->getMessage()];
        }

        $canOrder = collect($channels)->contains(
            fn ($c) => in_array('orders_write', $c['scopes'] ?? [], true)
        );

        return $canOrder
            ? ['ok' => true, 'message' => 'Connection to the 3PL works.']
            : ['ok' => false, 'message' => 'The token connects but has no permission to create orders.'];
    }
}
