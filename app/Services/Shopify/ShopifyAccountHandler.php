<?php

namespace App\Services\Shopify;

use App\Models\EcomAccount;
use App\Services\Ecom\EcomAccountHandler;
use Illuminate\Support\Facades\Http;

/**
 * Shopify account: either a fixed Admin API access token, or the Client ID and
 * secret of a Dev Dashboard app (the connector then fetches the tokens itself).
 */
class ShopifyAccountHandler implements EcomAccountHandler
{
    public function __construct(private readonly ShopifyTokenService $tokens) {}

    public function rules(?EcomAccount $existing): array
    {
        $clientId = trim((string) request()->input('client_id', ''));

        $needsToken  = $clientId === '' && ($existing === null || $existing->usesClientCredentials());
        $needsSecret = $clientId !== ''
            && !($existing && $existing->usesClientCredentials() && $existing->client_id === $clientId);

        return [
            'name'                      => 'required|string|max:120',
            'shop'                      => 'required|string|max:120',
            'access_token'              => ($needsToken ? 'required' : 'nullable') . '|string|max:500',
            'client_id'                 => 'nullable|string|max:255',
            'client_secret'             => ($needsSecret ? 'required' : 'nullable') . '|string|max:500',
            'api_version'               => 'nullable|string|max:20',
            'webhook_secret'            => 'nullable|string|max:500',
            'is_active'                 => 'boolean',
            'is_default'                => 'boolean',
            'default_mapping_warehouse' => 'nullable|string|max:255',
            'default_mapping_category'  => 'nullable|string|max:255',
        ];
    }

    public function attributes(array $data): array
    {
        $shop     = preg_replace('#^https?://#', '', trim((string) $data['shop']));
        $clientId = trim((string) ($data['client_id'] ?? ''));

        $attributes = [
            'shop'        => preg_replace('/\.myshopify\.com$/', '', rtrim($shop, '/')),
            'api_version' => ($data['api_version'] ?? '') ?: '2024-01',
            'client_id'   => $clientId === '' ? null : $clientId,
            // A saved app token is fetched again, so changed details are checked now.
            'token_expires_at' => null,
        ];

        if ($clientId === '') {
            $attributes['client_secret'] = null;
        }

        return $attributes;
    }

    /** A store is added once, whichever token or app it uses. */
    public function sameConnection(EcomAccount $other, array $data, ?string $token): bool
    {
        return strcasecmp((string) $other->shop, (string) ($data['shop'] ?? '')) === 0;
    }

    public function test(EcomAccount $account): array
    {
        try {
            $version  = $account->api_version ?: '2024-01';
            $response = Http::withHeaders(['X-Shopify-Access-Token' => $this->tokens->tokenFor($account)])
                ->acceptJson()
                ->timeout(30)
                ->post("https://{$account->shopHandle()}.myshopify.com/admin/api/{$version}/graphql.json", [
                    'query' => '{ shop { name } }',
                ]);

            $name = $response->json('data.shop.name');

            if (!$response->successful() || $name === null) {
                return [
                    'ok'      => false,
                    'message' => "Connection test failed: Shopify answered HTTP {$response->status()}. Check the shop handle and the token.",
                ];
            }

            return [
                'ok'      => true,
                'message' => "Connected to {$name}." . ($account->usesClientCredentials() ? ' The token renews itself.' : ''),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'Connection test failed: ' . $e->getMessage()];
        }
    }
}
