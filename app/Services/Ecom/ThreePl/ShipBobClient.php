<?php

namespace App\Services\Ecom\ThreePl;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Minimal client for the ShipBob API, which Jetpack runs on.
 * Docs: https://developer.shipbob.com/
 */
class ShipBobClient
{
    /** API version used when config gives none. */
    public const VERSION = '2026-07';

    /** @var list<array<string, mixed>> */
    private array $wireLog = [];

    private readonly string $version;

    /** @param string $host API address of the account's environment, from config/connectors.php. */
    public function __construct(private readonly string $host, private readonly string $token, string $version = '')
    {
        $this->version = $version !== '' ? $version : self::VERSION;
    }

    public function version(): string
    {
        return $this->version;
    }

    public function get(string $path, array $query = [], array $headers = []): array
    {
        return $this->send('GET', $path, $query, null, $headers);
    }

    public function post(string $path, ?array $body = null, array $headers = []): array
    {
        return $this->send('POST', $path, [], $body, $headers);
    }

    public function patch(string $path, array $body, array $headers = []): array
    {
        return $this->send('PATCH', $path, [], $body, $headers);
    }

    public function put(string $path, array $body, array $headers = []): array
    {
        return $this->send('PUT', $path, [], $body, $headers);
    }

    public function delete(string $path): array
    {
        return $this->send('DELETE', $path, [], null, []);
    }

    /**
     * Collect the "items" of a paged list by following its "next" links.
     *
     * @return list<array<string, mixed>>
     */
    public function items(string $path, array $query = [], int $maxPages = 40): array
    {
        $items = [];

        for ($page = 0; $page < $maxPages; $page++) {
            $data  = $this->get($path, $query);
            $items = array_merge($items, $data['items'] ?? []);
            $next  = trim((string) ($data['next'] ?? ''));

            if ($next === '') {
                return $items;
            }

            // The next link carries its own query string.
            $path  = $this->nextPath($path, $next);
            $query = [];
        }

        throw new RuntimeException('3PL list is longer than expected; stopped to avoid an endless loop.');
    }

    /** @return list<array<string, mixed>> */
    public function takeWireLog(): array
    {
        $log           = $this->wireLog;
        $this->wireLog = [];

        return $log;
    }

    /** Reduce a "next" link to a path under this API version. The token never goes to another host. */
    private function nextPath(string $current, string $next): string
    {
        if (str_starts_with($next, '?')) {
            return strtok($current, '?') . $next;
        }

        $path  = (string) parse_url($next, PHP_URL_PATH);
        $query = (string) parse_url($next, PHP_URL_QUERY);
        // ShipBob may write the link with another API version (the returns list does).
        $path  = preg_replace('#^/?(\d{4}-\d{2}|[12]\.0)(?=/|$)#', '', $path);

        return '/' . ltrim((string) $path, '/') . ($query !== '' ? "?{$query}" : '');
    }

    private function send(string $method, string $path, array $query, ?array $body, array $headers): array
    {
        $url = rtrim($this->host, '/') . '/' . $this->version . '/' . ltrim($path, '/');
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }

        for ($attempt = 1; ; $attempt++) {
            $request = Http::withToken($this->token)->acceptJson()->withHeaders($headers)->timeout(60);
            $options = $body !== null ? ['json' => $body] : [];
            $response = $request->send($method, $url, $options);

            if ($response->status() !== 429 || $attempt >= 3) {
                break;
            }

            Sleep::for(min(60, max(1, (int) $response->header('x-retry-after'))))->seconds();
        }

        // The sync log must never keep a webhook signing secret.
        $this->wireLog[] = [
            'action'    => "{$method} {$url}",
            'query'     => null,
            'variables' => $this->withoutSecret($body),
            'response'  => $this->withoutSecret($response->json()) ?? $response->body(),
        ];

        if ($response->failed()) {
            throw new RuntimeException($this->errorMessage($method, $path, $response));
        }

        // Some replies are a bare string or number; those carry nothing to read.
        $data = $response->json();

        return is_array($data) ? $data : [];
    }

    private function withoutSecret(mixed $data): mixed
    {
        if (is_array($data) && array_key_exists('secret', $data)) {
            $data['secret'] = '(hidden)';
        }

        return $data;
    }

    private function errorMessage(string $method, string $path, Response $response): string
    {
        if ($response->status() === 401) {
            return '3PL rejected the API token (401). Check the token and environment on the 3PL account.';
        }

        $detail = mb_substr(trim($response->body()), 0, 500);
        $path   = strtok($path, '?');

        return "3PL API error {$response->status()} on {$method} {$path}" . ($detail !== '' ? ": {$detail}" : '.');
    }
}
