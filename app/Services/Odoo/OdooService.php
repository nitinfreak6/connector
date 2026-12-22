<?php

namespace App\Services\Odoo;

use App\Exceptions\OdooApiException;
use App\Services\ConnectorAccountContext;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PhpXmlRpc\Client;
use PhpXmlRpc\Encoder;
use PhpXmlRpc\Request;
use PhpXmlRpc\Value;

class OdooService
{
    private Encoder $encoder;

    private string $url = '';

    private string $db = '';

    private string $username = '';

    private string $apiKey = '';

    private int $timeout = 30;

    /** @var list<int> */
    private array $retryDelays;

    /** Stable key for auth cache — changes when active ERP account / credentials change. */
    private string $credentialFingerprint = '';

    /** @var array<int, array<string, mixed>> Captured RPC calls for sync detail pages */
    private array $wireLog = [];

    public function __construct()
    {
        $this->encoder = new Encoder();

        $raw = config('odoo.retry_delays', '10,30,90');
        $this->retryDelays = array_map('intval', explode(',', $raw));
    }

    /**
     * Reload URL / DB / credentials from ConnectorAccountContext + SettingsService
     * before each RPC (multi Odoo account support — same pattern as ErpNextService).
     */
    private function refreshCredentials(): void
    {
        $settings = app(SettingsService::class);
        $ctx      = app(ConnectorAccountContext::class);

        $url      = $this->normalizeOdooBaseUrl($settings->odooUrl() ?: config('odoo.url', ''));
        $db       = (string) ($settings->odooDb() ?: config('odoo.db') ?? '');
        $username = (string) ($settings->odooUsername() ?: config('odoo.username') ?? '');
        $apiKey   = (string) ($settings->odooApiKey() ?: config('odoo.api_key') ?? '');
        $timeout  = $settings->odooTimeout();

        $accountId = $ctx->erpAccountId();
        $fingerprint = hash('sha256', implode('|', [
            (string) ($accountId ?? 'legacy'),
            $url,
            $db,
            $username,
            $apiKey,
        ]));

        if ($fingerprint !== $this->credentialFingerprint) {
            $this->credentialFingerprint = $fingerprint;
        }

        $this->url      = $url;
        $this->db       = $db;
        $this->username = $username;
        $this->apiKey   = $apiKey;
        $this->timeout  = max(5, $timeout);
    }

    private function authCacheKey(): string
    {
        return 'odoo_uid:' . $this->accountCacheScope();
    }

    /** Stable scope for per-ERP-account caches (fields_get, auth, etc.). */
    public function accountCacheScope(): string
    {
        $this->refreshCredentials();

        return $this->credentialFingerprint !== '' ? $this->credentialFingerprint : 'default';
    }

    /**
     * Normalize the configured Odoo base URL.
     * Odoo SaaS / Odoo.sh reject plain HTTP with a 303 redirect to HTTPS, which
     * breaks XML-RPC clients that expect a 200 response body.
     */
    private function normalizeOdooBaseUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        $url = preg_replace('#/web(/.*)?$#', '', rtrim($url, '/')) ?? rtrim($url, '/');
        $url = preg_replace('#/public/?$#', '', $url) ?? $url;

        $parsed = parse_url($url);
        if (!$parsed || empty($parsed['host'])) {
            return rtrim($url, '/');
        }

        $host   = strtolower($parsed['host']);
        $scheme = strtolower($parsed['scheme'] ?? 'https');
        $port   = isset($parsed['port']) ? ':' . $parsed['port'] : '';
        $path   = isset($parsed['path']) ? rtrim($parsed['path'], '/') : '';

        if ($scheme === 'http' && $this->hostRequiresHttps($host)) {
            $scheme = 'https';
            Log::info('OdooService: upgraded HTTP to HTTPS for Odoo cloud host', ['host' => $host]);
        }

        $normalized = "{$scheme}://{$host}{$port}{$path}";

        if (str_contains($path, 'public') || str_contains($path, 'dashboard')) {
            Log::warning('OdooService: ERP URL looks like the connector app, not Odoo', [
                'url'  => $normalized,
                'hint' => 'ERP Accounts → Base URL must be your Odoo server (e.g. https://mycompany.odoo.com).',
            ]);
        }

        return $normalized;
    }

    private function hostRequiresHttps(string $host): bool
    {
        return str_ends_with($host, '.odoo.com')
            || str_ends_with($host, '.odoo.sh')
            || $host === 'odoo.com';
    }

    private function configureClient(Client $client): void
    {
        $client->setSSLVerifyPeer(true);
        $client->setCurlOptions([
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
        ]);
    }

    public function authenticate(): int
    {
        $this->refreshCredentials();

        $response = $this->sendAuthenticateRequest();

        if ($response->faultCode()) {
            $faultString = $response->faultString();

            if ($this->faultStringIsRedirect($faultString) && str_starts_with($this->url, 'http://')) {
                $this->url = 'https://' . substr($this->url, 7);
                Cache::forget($this->authCacheKey());
                Log::info('OdooService: retrying authentication over HTTPS after redirect', ['url' => $this->url]);
                $response = $this->sendAuthenticateRequest();
                $faultString = $response->faultString();
            }

            if ($response->faultCode()) {
                throw new OdooApiException(
                    $this->formatAuthFaultMessage($faultString),
                    $response->faultCode(),
                    '/xmlrpc/2/common'
                );
            }
        }

        $uid = $response->value()->scalarval();

        if (!$uid || !is_numeric($uid)) {
            throw new OdooApiException(
                'Odoo authentication returned invalid UID: ' . var_export($uid, true),
                0,
                '/xmlrpc/2/common'
            );
        }

        $uid = (int) $uid;

        Log::info('Odoo authenticated', ['uid' => $uid, 'url' => $this->url]);

        return $uid;
    }

    private function sendAuthenticateRequest(): \PhpXmlRpc\Response
    {
        $client = new Client($this->url . '/xmlrpc/2/common');
        $this->configureClient($client);

        $request = new Request('authenticate', [
            new Value($this->db,       'string'),
            new Value($this->username, 'string'),
            new Value($this->apiKey,   'string'),
            new Value([],              'struct'),
        ]);

        return $this->sendWithRetry($client, $request, '/xmlrpc/2/common');
    }

    private function formatAuthFaultMessage(string $faultString): string
    {
        if ($this->faultStringIsRedirect($faultString)) {
            return 'Odoo authentication fault: the ERP URL redirected instead of responding to XML-RPC (HTTP 303). '
                . 'In ERP Accounts, use your Odoo server base URL only (e.g. https://yourcompany.odoo.com) — '
                . 'no /web, no /public, and not http://. '
                . 'Do not use this connector app URL. Attempted: ' . $this->url;
        }

        return 'Odoo authentication fault: ' . $faultString;
    }

    /** Company of the connected Odoo user (new records belong to it). */
    public function userCompanyId(): ?int
    {
        $company = $this->read('res.users', [$this->getUid()], ['company_id'])[0]['company_id'] ?? null;

        return is_array($company) ? (int) $company[0] : null;
    }

    private function getUid(): int
    {
        $this->refreshCredentials();

        return Cache::remember($this->authCacheKey(), now()->addHours(8), function () {
            return $this->authenticate();
        });
    }

    public function executeKw(string $model, string $method, array $args = [], array $kwargs = []): mixed
    {
        $this->refreshCredentials();

        $uid       = $this->getUid();
        $lastError = null;

        $attempts = count($this->retryDelays) + 1;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                return $this->doExecute($model, $method, $args, $kwargs, $uid);
            } catch (\Throwable $e) {
                $lastError = $e;
                $is429     = $this->is429($e);

                if ($this->isNonRetryable($e)) {
                    throw $e;
                }

                Log::warning("OdooService: attempt {$attempt}/{$attempts} failed", [
                    'model'  => $model,
                    'method' => $method,
                    'error'  => $e->getMessage(),
                    'is_429' => $is429,
                ]);

                if ($attempt === $attempts) {
                    break;
                }

                $delay  = $this->retryDelays[$attempt - 1] ?? end($this->retryDelays);
                $jitter = random_int(0, (int) round($delay * 0.2));
                $sleep  = $delay + $jitter;

                Log::info("OdooService: waiting {$sleep}s before retry (attempt {$attempt})...");
                sleep($sleep);

                Cache::forget($this->authCacheKey());
                try {
                    $uid = $this->authenticate();
                } catch (\Throwable $authEx) {
                    Log::warning('OdooService: re-auth also failed: ' . $authEx->getMessage());
                }
            }
        }

        throw $lastError;
    }

    private function doExecute(string $model, string $method, array $args, array $kwargs, int $uid): mixed
    {
        if ($uid <= 0) {
            throw new OdooApiException('Invalid UID supplied to Odoo: ' . $uid);
        }

        $client = new Client($this->url . '/xmlrpc/2/object');
        $this->configureClient($client);

        $request = new Request('execute_kw', [
            new Value($this->db,     'string'),
            new Value($uid,          'int'),
            new Value($this->apiKey, 'string'),
            new Value($model,        'string'),
            new Value($method,       'string'),
            $this->encoder->encode($args),
            $this->encoder->encode($kwargs),
        ]);

        $response = $this->sendWithRetry($client, $request, '/xmlrpc/2/object');

        if ($response->faultCode()) {
            $faultString = $response->faultString();

            // Odoo's XML-RPC cannot send None back (stock.picking.do_unreserve returns
            // it). The fault is raised while writing the answer, after the method has
            // run and been saved, so this is a successful call with no result.
            if (str_contains($faultString, 'cannot marshal None')) {
                $this->recordWireCall($model, $method, $args, $kwargs, null);

                return null;
            }

            $fullMessage = "Odoo {$model}.{$method} failed: " . $faultString;

            Log::warning('OdooService RPC fault', [
                'model'  => $model,
                'method' => $method,
                'fault'  => strlen($faultString) > 2000 ? substr($faultString, 0, 2000) . '…' : $faultString,
            ]);

            throw new OdooApiException(
                $fullMessage,
                $response->faultCode(),
                '/xmlrpc/2/object'
            );
        }

        $result = $this->encoder->decode($response->value());

        if (in_array($method, ['read', 'search_read'], true) && is_array($result)) {
            $result = array_map(fn ($row) => is_array($row) ? $this->plainBinaryFields($row) : $row, $result);
        }

        $this->recordWireCall($model, $method, $args, $kwargs, $result);

        return $result;
    }

    /**
     * Odoo 20 sends a picture or file field as {content, size}; older versions send
     * the base64 text itself. The connector works with the text.
     */
    private function plainBinaryFields(array $row): array
    {
        return array_map(
            fn ($value) => is_array($value) && count($value) === 2 && isset($value['content'], $value['size'])
                ? $value['content'] : $value,
            $row
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function takeWireLog(): array
    {
        $log           = $this->wireLog;
        $this->wireLog = [];

        return $log;
    }

    private function recordWireCall(string $model, string $method, array $args, array $kwargs, mixed $result): void
    {
        $this->wireLog[] = [
            'endpoint' => $this->url . '/xmlrpc/2/object',
            'model'    => $model,
            'method'   => $method,
            'args'     => $args,
            'kwargs'   => $kwargs,
            'result'   => $result,
        ];
    }

    private function sendWithRetry(Client $client, Request $request, string $endpoint): \PhpXmlRpc\Response
    {
        $attempts = count($this->retryDelays) + 1;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $response = $client->send($request);

            if (!$response->faultCode()) {
                return $response;
            }

            $faultString = $response->faultString();

            if (!$this->faultStringIs429($faultString)) {
                return $response;
            }

            if ($attempt === $attempts) {
                Log::error("OdooService: 429 on {$endpoint} after {$attempts} attempts, giving up.");
                return $response;
            }

            $delay  = $this->retryDelays[$attempt - 1] ?? end($this->retryDelays);
            $jitter = random_int(0, (int) round($delay * 0.2));
            $sleep  = $delay + $jitter;

            Log::warning("OdooService: 429 on {$endpoint} (attempt {$attempt}/{$attempts}), sleeping {$sleep}s...");
            sleep($sleep);
        }

        return $client->send($request);
    }

    private function is429(\Throwable $e): bool
    {
        return $this->faultStringIs429($e->getMessage());
    }

    private function isNonRetryable(\Throwable $e): bool
    {
        return $this->isNonRetryableMessage($e->getMessage());
    }

    private function isNonRetryableMessage(string $msg): bool
    {
        $lower = strtolower($msg);

        return str_contains($msg, 'cannot marshal None')
            || str_contains($msg, 'allow_none is enabled')
            || str_contains($msg, 'Quants cannot be created for consumables or services')
            || str_contains($msg, 'Record does not exist or has been deleted')
            || str_contains($msg, 'Invalid field')
            || str_contains($msg, 'Invalid ERP field')
            || str_contains($msg, 'ValueError:')
            || str_contains($msg, 'UserError:')
            || str_contains($msg, 'ValidationError')
            || str_contains($msg, 'AccessError:')
            || str_contains($msg, 'KeyError:')
            || str_contains($msg, 'Traceback')
            || str_contains($msg, 'Wrong value for')
            || str_contains($msg, 'invalid input syntax for type integer')
            || str_contains($msg, 'InvalidTextRepresentation')
            || str_contains($msg, '.write failed:')
            || str_contains($msg, '.create failed:')
            || str_contains($msg, '.unlink failed:')
            || str_contains($msg, 'The operation cannot be completed')
            || str_contains($msg, 'foreign key constraint')
            || str_contains($msg, 'violates RESTRICT')
            || str_contains($msg, 'MissingError')
            || str_contains($lower, 'integrityerror')
            || str_contains($lower, 'still linked')
            || str_contains($lower, 'cannot be deleted')
            || str_contains($lower, 'linked to');
    }

    private function faultStringIs429(string $text): bool
    {
        return str_contains($text, '429')
            || str_contains(strtolower($text), 'too many requests')
            || str_contains(strtolower($text), 'rate limit');
    }

    private function faultStringIsRedirect(string $text): bool
    {
        return str_contains($text, '303')
            || str_contains($text, '302')
            || str_contains($text, '301')
            || str_contains(strtolower($text), 'redirect');
    }

    public function search(string $model, array $domain = [], array $options = []): array
    {
        return $this->executeKw($model, 'search', [$domain], $options);
    }

    public function searchRead(string $model, array $domain = [], array $fields = [], array $options = []): array
    {
        $attemptFields = $fields;

        while (true) {
            try {
                $kwargs = array_merge(['fields' => $attemptFields], $options);

                return $this->executeKw($model, 'search_read', [$domain], $kwargs);
            } catch (OdooApiException $e) {
                if ($attemptFields === [] || !preg_match("/Invalid field '([^']+)' on/m", $e->getMessage(), $matches)) {
                    throw $e;
                }

                $badField = $matches[1];
                $attemptFields = array_values(array_filter(
                    $attemptFields,
                    static fn (string $name) => $name !== $badField
                ));

                Log::warning("OdooService: dropping invalid search_read field '{$badField}' on {$model}", [
                    'account_scope' => $this->accountCacheScope(),
                ]);

                app(OdooFieldNormalizer::class)->forgetFieldDefinitions($model);

                if ($attemptFields === []) {
                    throw $e;
                }
            }
        }
    }

    public function read(string $model, array $ids, array $fields = []): array
    {
        return $this->executeKw($model, 'read', [$ids], ['fields' => $fields]);
    }

    public function create(string $model, array $values): int
    {
        return (int) $this->executeKw($model, 'create', [$values]);
    }

    public function write(string $model, array $ids, array $values): bool
    {
        return (bool) $this->executeKw($model, 'write', [$ids, $values]);
    }

    public function unlink(string $model, array $ids): bool
    {
        return (bool) $this->executeKw($model, 'unlink', [$ids]);
    }

    public function getModifiedSince(string $model, string $writeDate, array $fields = [], array $extraDomain = []): array
    {
        $domain = array_merge(
            [['date_order', '>', $writeDate]],
            $extraDomain
        );

        return $this->searchRead($model, $domain, $fields, [
            'order' => 'date_order asc',
        ]);
    }

    public function clearSession(): void
    {
        $this->refreshCredentials();
        Cache::forget($this->authCacheKey());
    }

    public function getBaseUrl(): string
    {
        $this->refreshCredentials();

        return $this->url;
    }

    private function phpToValue($data, bool $isStruct = false): Value
    {
        if (is_array($data)) {
            if ($isStruct) {
                $struct = [];
                foreach ($data as $key => $value) {
                    $struct[$key] = $this->phpToValue($value);
                }

                return new Value($struct, 'struct');
            }

            $arr = [];
            foreach ($data as $value) {
                $arr[] = $this->phpToValue($value);
            }

            return new Value($arr, 'array');
        }

        if (is_int($data)) {
            return new Value($data, 'int');
        }
        if (is_bool($data)) {
            return new Value($data, 'boolean');
        }

        return new Value((string) $data, 'string');
    }
}
