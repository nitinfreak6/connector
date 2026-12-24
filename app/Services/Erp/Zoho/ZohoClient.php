<?php

namespace App\Services\Erp\Zoho;

use App\Models\ErpAccount;
use App\Services\ConnectorAccountContext;
use App\Services\SettingsService;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Zoho Inventory REST API, for the ERP account in use.
 *
 * The account stores: url = API host of its data centre, username = client id,
 * api_secret = client secret, api_key = refresh token, db_name = organization id.
 */
class ZohoClient
{
    /** @var list<array<string, mixed>> Writes made, for the sync log. */
    private array $wireLog = [];

    public function __construct(
        private readonly ConnectorAccountContext $context,
        private readonly SettingsService $settings,
    ) {}

    public static function apiHost(string $dataCentre): string
    {
        return "https://www.zohoapis.{$dataCentre}";
    }

    /** The sign-in server that belongs to an API host. */
    public static function accountsHost(string $apiHost): string
    {
        return str_replace('www.zohoapis.', 'accounts.zoho.', rtrim($apiHost, '/'));
    }

    public static function dataCentre(?string $apiHost): string
    {
        $tld = preg_replace('#^https?://www\.zohoapis\.#', '', rtrim((string) $apiHost, '/'));

        return array_key_exists($tld, self::dataCentres()) ? $tld : 'in';
    }

    /** @return array<string, string> */
    public static function dataCentres(): array
    {
        return (array) config('connectors.erp.zoho.data_centres', []);
    }

    /**
     * Turn a code generated in Zoho's API console into a refresh token.
     *
     * @return array{refresh_token: string, access_token: string}
     */
    public static function exchangeCode(string $apiHost, string $clientId, string $clientSecret, string $code): array
    {
        $body = Http::asForm()->timeout(30)->post(self::accountsHost($apiHost) . '/oauth/v2/token', [
            'grant_type'    => 'authorization_code',
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'code'          => $code,
        ])->json() ?? [];

        if (empty($body['refresh_token']) || empty($body['access_token'])) {
            throw new RuntimeException(self::authError((string) ($body['error'] ?? '')));
        }

        return ['refresh_token' => $body['refresh_token'], 'access_token' => $body['access_token']];
    }

    /** @return list<array<string, mixed>> */
    public static function organizations(string $apiHost, string $accessToken): array
    {
        $response = Http::withHeaders(['Authorization' => "Zoho-oauthtoken {$accessToken}"])
            ->timeout(30)->get(rtrim($apiHost, '/') . '/inventory/v1/organizations');
        $body = $response->json() ?? [];

        if (!$response->successful() || empty($body['organizations'])) {
            throw new RuntimeException('Zoho returned no organization: ' . ($body['message'] ?? "HTTP {$response->status()}"));
        }

        return $body['organizations'];
    }

    private static function authError(string $error): string
    {
        return match ($error) {
            'invalid_code'          => 'Zoho did not accept the code. A code works once and expires within minutes: generate a new one.',
            'invalid_client'        => 'Zoho does not know this Client ID. Check that the data centre is the one the client was created in.',
            'invalid_client_secret' => 'Zoho did not accept the Client Secret.',
            'Access Denied'         => 'Zoho refused: too many token requests. Wait a few minutes and try again.',
            default                 => 'Zoho sign-in failed' . ($error !== '' ? ": {$error}" : '.'),
        };
    }

    public function account(): ErpAccount
    {
        $account = $this->context->erpAccount();

        if ($account === null || $account->driver !== 'zoho') {
            $account = ErpAccount::active()->forDriver('zoho')->orderByDesc('is_default')->orderBy('id')->first();
        }

        if ($account === null) {
            throw new RuntimeException('No active ' . $this->settings->erpDisplayName() . ' account. Add one under ERP Accounts.');
        }

        return $account;
    }

    public function baseUrl(): string
    {
        return rtrim((string) $this->account()->url, '/') . '/inventory/v1';
    }

    private function accessToken(bool $fresh = false): string
    {
        $account = $this->account();
        $refresh = (string) $account->decryptedApiKey();
        $key     = "zoho.token.{$account->id}." . md5($refresh);

        if ($fresh) {
            Cache::forget($key);
        }

        if ($token = Cache::get($key)) {
            return $token;
        }

        $body = Http::asForm()->timeout((int) ($account->timeout ?: 30))
            ->post(self::accountsHost((string) $account->url) . '/oauth/v2/token', [
                'grant_type'    => 'refresh_token',
                'client_id'     => $account->username,
                'client_secret' => $account->decryptedApiSecret(),
                'refresh_token' => $refresh,
            ])->json() ?? [];

        if (empty($body['access_token'])) {
            throw new RuntimeException(self::authError((string) ($body['error'] ?? '')));
        }

        Cache::put($key, $body['access_token'], max(60, (int) ($body['expires_in'] ?? 3600) - 120));

        return $body['access_token'];
    }

    private function request(bool $freshToken = false): PendingRequest
    {
        return Http::withHeaders(['Authorization' => 'Zoho-oauthtoken ' . $this->accessToken($freshToken)])
            ->acceptJson()
            ->timeout((int) ($this->account()->timeout ?: 30));
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    public function call(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $url = $this->baseUrl() . '/' . ltrim($path, '/')
            . '?' . http_build_query($query + ['organization_id' => $this->account()->db_name]);

        $send = fn (PendingRequest $request) => $body === null
            ? $request->send($method, $url)
            : $request->send($method, $url, ['json' => $body]);

        $response = $send($this->request());

        // Access token revoked or expired early.
        if ($response->status() === 401) {
            $response = $send($this->request(true));
        }

        // 100 requests a minute per organization.
        if ($response->status() === 429 && (int) $response->json('code') !== 45) {
            sleep(min(60, (int) ($response->header('Retry-After') ?: 60)));
            $response = $send($this->request());
        }

        $data = $response->json() ?? [];

        if ($method !== 'GET') {
            $this->wireLog[] = ['method' => $method, 'path' => $path, 'body' => $body, 'response' => $data['message'] ?? $response->status()];
        }

        if (!$response->successful() || (int) ($data['code'] ?? 0) !== 0) {
            throw new RuntimeException("Zoho {$method} {$path}: " . ($data['message'] ?? "HTTP {$response->status()}"), $response->status());
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function get(string $path, array $query = []): array
    {
        return $this->call('GET', $path, $query);
    }

    /** @return array<string, mixed> */
    public function post(string $path, ?array $body = null, array $query = []): array
    {
        return $this->call('POST', $path, $query, $body);
    }

    /** @return array<string, mixed> */
    public function put(string $path, ?array $body = null, array $query = []): array
    {
        return $this->call('PUT', $path, $query, $body);
    }

    /** Send a file, such as an item's picture. */
    public function upload(string $path, string $field, string $bytes, string $filename): void
    {
        $url = $this->baseUrl() . '/' . ltrim($path, '/')
            . '?' . http_build_query(['organization_id' => $this->account()->db_name]);

        $response = $this->request()->attach($field, $bytes, $filename)->post($url);

        $this->wireLog[] = ['method' => 'POST', 'path' => $path, 'body' => $filename, 'response' => $response->json('message') ?? $response->status()];

        if (!$response->successful() || (int) ($response->json('code') ?? 0) !== 0) {
            throw new RuntimeException("Zoho POST {$path}: " . ($response->json('message') ?? "HTTP {$response->status()}"), $response->status());
        }
    }

    /**
     * Every record of a list endpoint.
     *
     * @return list<array<string, mixed>>
     */
    public function all(string $path, string $key, array $query = [], int $maxPages = 25): array
    {
        $rows = [];

        for ($page = 1; $page <= $maxPages; $page++) {
            $data = $this->get($path, $query + ['page' => $page, 'per_page' => 200]);
            $rows = array_merge($rows, $data[$key] ?? []);

            if (empty($data['page_context']['has_more_page'])) {
                break;
            }
        }

        return $rows;
    }

    /** A file, such as an item's picture; null when there is none. */
    public function download(string $path): ?string
    {
        $response = $this->request()->get($this->baseUrl() . '/' . ltrim($path, '/'), [
            'organization_id' => $this->account()->db_name,
        ]);

        return $response->successful() && str_starts_with((string) $response->header('Content-Type'), 'image/')
            ? $response->body()
            : null;
    }

    /** @return list<array<string, mixed>> */
    public function takeWireLog(): array
    {
        $log = $this->wireLog;
        $this->wireLog = [];

        return $log;
    }
}
