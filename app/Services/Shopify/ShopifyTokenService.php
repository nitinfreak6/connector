<?php

namespace App\Services\Shopify;

use App\Exceptions\ShopifyApiException;
use App\Models\EcomAccount;
use Illuminate\Support\Facades\Http;

/**
 * Access token of one Shopify account.
 *
 * Dev Dashboard apps only give tokens that expire (24 hours), fetched with the
 * app's Client ID and secret. Accounts that have those two values get a new
 * token when the saved one is about to run out; accounts with a fixed token
 * keep using it.
 */
class ShopifyTokenService
{
    private const RENEW_BEFORE_SECONDS = 300;
    private const DEFAULT_LIFETIME_SECONDS = 86399;

    public function tokenFor(EcomAccount $account): string
    {
        if (!$account->usesClientCredentials()) {
            return $account->decryptedAccessToken() ?? '';
        }

        if ($this->isFresh($account)) {
            return $account->decryptedAccessToken() ?? '';
        }

        // Another job may have renewed it since this account was loaded.
        $stored = $account->exists ? $account->fresh() : null;

        if ($stored && $this->isFresh($stored)) {
            $account->setRawAttributes(array_merge($account->getAttributes(), [
                'access_token'     => $stored->getAttributes()['access_token'],
                'token_expires_at' => $stored->getAttributes()['token_expires_at'],
            ]));

            return $account->decryptedAccessToken() ?? '';
        }

        return $this->renew($account);
    }

    private function isFresh(EcomAccount $account): bool
    {
        return (string) $account->decryptedAccessToken() !== ''
            && $account->token_expires_at !== null
            && $account->token_expires_at->gt(now()->addSeconds(self::RENEW_BEFORE_SECONDS));
    }

    private function renew(EcomAccount $account): string
    {
        $response = Http::asForm()
            ->acceptJson()
            ->timeout(30)
            ->post("https://{$account->shopHandle()}.myshopify.com/admin/oauth/access_token", [
                'grant_type'    => 'client_credentials',
                'client_id'     => trim((string) $account->client_id),
                'client_secret' => (string) $account->decryptedClientSecret(),
            ]);

        $token = (string) $response->json('access_token');

        if (!$response->successful() || $token === '') {
            throw new ShopifyApiException(
                "Shopify did not give a token for \"{$account->name}\" (HTTP {$response->status()}). "
                    . 'Check the Client ID and secret, and that the app is installed on this store.',
                $response->status(),
                'oauth/access_token'
            );
        }

        $account->access_token     = $token;
        $account->token_expires_at = now()->addSeconds((int) $response->json('expires_in') ?: self::DEFAULT_LIFETIME_SECONDS);

        if ($account->exists) {
            $account->save();
        }

        return $token;
    }
}
