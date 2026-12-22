<?php

namespace App\Services\Ecom\ThreePl;

use App\Models\EcomAccount;
use App\Services\Ecom\EcomAccountHandler;

/** 3PL account: provider = which 3PL, shop = environment, access_token = API token. */
class ThreePlAccountHandler implements EcomAccountHandler
{
    public function __construct(private readonly ThreePlProviders $providers) {}

    public function rules(?EcomAccount $existing): array
    {
        $provider = (string) request()->input('provider', $this->providers->keyFor($existing));
        $envs     = array_keys(isset($this->providers->options()[$provider]) ? $this->providers->environments($provider) : []);

        return [
            'name'         => 'required|string|max:120',
            'provider'     => 'required|in:' . implode(',', array_keys($this->providers->options())),
            'shop'         => 'required|in:' . implode(',', $envs),
            'access_token' => ($existing && $this->providers->keyFor($existing) === $provider ? 'nullable' : 'required') . '|string|max:4000',
            'sync_from'    => 'required|date',
            'webhook_secret' => 'nullable|string|max:200',
        ];
    }

    /** Runs after the account and its mappings are saved; returns a note for the message. */
    public function afterSave(EcomAccount $account): string
    {
        $input = request()->validate(['order_warehouse' => 'array', 'order_warehouse.*' => 'nullable|string|max:40']);

        return app(ThreePlOrderRouting::class)->save($account, $input['order_warehouse'] ?? []);
    }

    public function attributes(array $data): array
    {
        return ['api_version' => $this->providers->apiVersion((string) $data['provider'])];
    }

    /** The same 3PL, environment and token: one 3PL account added twice. */
    public function sameConnection(EcomAccount $other, array $data, ?string $token): bool
    {
        return $this->providers->keyFor($other) === ($data['provider'] ?? '')
            && $other->shop === ($data['shop'] ?? '')
            && $token !== null && $other->decryptedAccessToken() === $token;
    }

    public function test(EcomAccount $account): array
    {
        try {
            return $this->providers->for($account)->testConnection();
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'Connection test failed: ' . $e->getMessage()];
        }
    }
}
