<?php

namespace App\Services\Ecom\ThreePl;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Minimal client for the WareIQ API (https://documenter.getpostman.com/view/17076115/U16nM5Tu).
 * Every call sends "Authorization: Token <api key>"; keys come from WareIQ
 * Settings -> API/Webhooks.
 */
class WareIqClient
{
    /** @var list<array<string, mixed>> */
    private array $wireLog = [];

    public function __construct(private readonly string $host, private readonly string $token) {}

    public function get(string $path, array $query = []): array
    {
        return $this->send('GET', $path, $query, null);
    }

    /** WareIQ rejects a POST without a body, so an empty one is sent as {}. */
    public function post(string $path, array $body = [], array $query = []): array
    {
        return $this->send('POST', $path, $query, $body);
    }

    /** @return list<array<string, mixed>> */
    public function takeWireLog(): array
    {
        $log           = $this->wireLog;
        $this->wireLog = [];

        return $log;
    }

    private function send(string $method, string $path, array $query, ?array $body): array
    {
        $url = rtrim($this->host, '/') . '/' . ltrim($path, '/');
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }

        for ($attempt = 1; ; $attempt++) {
            $request  = Http::withHeaders(['Authorization' => 'Token ' . $this->token])->acceptJson()->timeout(60);
            $response = $body !== null
                ? $request->withBody($body === [] ? '{}' : json_encode($body), 'application/json')->send($method, $url)
                : $request->send($method, $url);

            if ($response->status() !== 429 || $attempt >= 3) {
                break;
            }

            Sleep::for(min(60, max(1, (int) $response->header('Retry-After'))))->seconds();
        }

        $this->wireLog[] = [
            'action'    => "{$method} {$url}",
            'query'     => null,
            'variables' => $body,
            'response'  => $response->json() ?? mb_substr($response->body(), 0, 500),
        ];

        if ($response->failed()) {
            throw new RuntimeException($this->errorMessage($method, $path, $response));
        }

        return $response->json() ?? [];
    }

    private function errorMessage(string $method, string $path, Response $response): string
    {
        if (in_array($response->status(), [401, 403], true)) {
            return "WareIQ refused the API key ({$response->status()}). Check the key and its permissions in WareIQ Settings -> API/Webhooks.";
        }

        $json   = $response->json();
        $detail = is_array($json) ? (string) ($json['msg'] ?? $json['message'] ?? '') : '';
        $detail = $detail !== '' ? $detail : mb_substr(trim(strip_tags($response->body())), 0, 300);
        $path   = strtok($path, '?');

        return "WareIQ API error {$response->status()} on {$method} {$path}" . ($detail !== '' ? ": {$detail}" : '.');
    }
}
