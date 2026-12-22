<?php

namespace App\Services\Ecom\ThreePl;

use App\Models\EcomAccount;
use App\Services\SettingsService;
use RuntimeException;

/**
 * The 3PL providers listed in config/connectors.php (ecom.<driver>.providers).
 * Each 3PL account names its provider; accounts saved before providers existed
 * use 'default_provider'.
 */
class ThreePlProviders
{
    public function __construct(private readonly SettingsService $settings) {}

    /** @return array<string, string> provider key => label */
    public function options(): array
    {
        return array_map(fn (array $p) => (string) ($p['label'] ?? ''), $this->all());
    }

    public function defaultKey(): string
    {
        $key = (string) $this->config('default_provider', '');

        return isset($this->all()[$key]) ? $key : (string) array_key_first($this->all());
    }

    /** Provider of an account, or the default one. */
    public function keyFor(?EcomAccount $account): string
    {
        $key = (string) ($account?->provider ?? '');

        return $key !== '' ? $key : $this->defaultKey();
    }

    /** @return array<string, string> environment => API address */
    public function environments(string $provider): array
    {
        return array_filter((array) ($this->definition($provider)['api_hosts'] ?? []));
    }

    public function label(string $provider): string
    {
        return (string) ($this->definition($provider)['label'] ?? $provider);
    }

    public function apiVersion(string $provider): string
    {
        return (string) ($this->definition($provider)['api_version'] ?? '');
    }

    /** API client for one account, built from its provider, environment and token. */
    public function for(EcomAccount $account): ThreePlProvider
    {
        $key   = $this->keyFor($account);
        $class = $this->definition($key)['class'] ?? null;
        $hosts = $this->environments($key);
        $env   = (string) $account->shop;

        if (!$class || !is_subclass_of($class, ThreePlProvider::class)) {
            throw new RuntimeException("3PL provider \"{$key}\" has no valid class in config/connectors.php.");
        }

        if (!isset($hosts[$env])) {
            throw new RuntimeException(
                "3PL account environment \"{$env}\" is not valid for {$this->label($key)}. Choose "
                . implode(' or ', array_keys($hosts)) . '.'
            );
        }

        return new $class(rtrim($hosts[$env], '/'), (string) $account->decryptedAccessToken(), $this->apiVersion($key));
    }

    /** @return array<string, array<string, mixed>> */
    private function all(): array
    {
        $providers = array_filter((array) $this->config('providers', []), fn ($p) => is_array($p) && ($p['enabled'] ?? true));

        if ($providers === []) {
            throw new RuntimeException('No 3PL providers are set up in config/connectors.php.');
        }

        return $providers;
    }

    /** @return array<string, mixed> */
    private function definition(string $provider): array
    {
        return $this->all()[$provider]
            ?? throw new RuntimeException("3PL provider \"{$provider}\" is not set up in config/connectors.php.");
    }

    private function config(string $key, mixed $default): mixed
    {
        $driver = $this->settings->ecomDriver();

        // Asked from outside a 3PL sync (its webhook, a command): use the 3PL driver.
        if (config("connectors.ecom.{$driver}.fulfillment_provider") !== true) {
            $driver = collect((array) config('connectors.ecom'))
                ->search(fn ($entry) => ($entry['fulfillment_provider'] ?? false) === true) ?: $driver;
        }

        return config("connectors.ecom.{$driver}.{$key}", $default);
    }
}
