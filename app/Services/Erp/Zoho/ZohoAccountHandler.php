<?php

namespace App\Services\Erp\Zoho;

use App\Models\ErpAccount;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Field rules and connection for the Zoho Inventory account screen. A code from
 * Zoho's API console is exchanged once for a refresh token; the organization is
 * read from Zoho.
 */
class ZohoAccountHandler
{
    /** @return array<string, mixed> */
    public function validated(Request $request, ?ErpAccount $existing = null): array
    {
        $new = $existing === null;

        $input = $request->validate([
            'name'          => 'required|string|max:120',
            'data_centre'   => 'required|in:' . implode(',', array_keys(ZohoClient::dataCentres())),
            'client_id'     => 'required|string|max:200',
            'client_secret' => ($new ? 'required' : 'nullable') . '|string|max:200',
            'grant_code'    => ($new ? 'required' : 'nullable') . '|string|max:200',
            'timeout'       => 'nullable|integer|min:5|max:300',
        ], [], [
            'client_id'     => 'Client ID',
            'client_secret' => 'Client Secret',
            'grant_code'    => 'code',
        ]);

        $host = ZohoClient::apiHost($input['data_centre']);
        $data = [
            'name'       => $input['name'],
            'driver'     => 'zoho',
            'url'        => $host,
            'username'   => trim($input['client_id']),
            'timeout'    => (int) ($input['timeout'] ?? 30),
            'is_active'  => $request->boolean('is_active'),
            'is_default' => $request->boolean('is_default'),
        ];

        $secret = trim((string) ($input['client_secret'] ?? ''));
        $code   = trim((string) ($input['grant_code'] ?? ''));

        if ($secret !== '') {
            $data['api_secret'] = $secret;
        }

        // Another client or data centre needs its own refresh token.
        if (!$new && $code === '' && ($existing->username !== $data['username'] || $existing->url !== $host)) {
            throw ValidationException::withMessages(['grant_code' => 'Generate a new code for the changed Client ID or data centre.']);
        }

        if ($code === '') {
            return $data;
        }

        try {
            $tokens = ZohoClient::exchangeCode($host, $data['username'], $secret !== '' ? $secret : (string) $existing?->decryptedApiSecret(), $code);
            $all    = ZohoClient::organizations($host, $tokens['access_token']);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['grant_code' => $e->getMessage()]);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw ValidationException::withMessages(['grant_code' => 'Zoho could not be reached. Try again with a new code.']);
        }

        $organization = collect($all)->firstWhere('is_default_org', true) ?? $all[0];

        return $data + [
            'api_key' => $tokens['refresh_token'],
            'db_name' => (string) $organization['organization_id'],
            'company' => (string) ($organization['name'] ?? ''),
        ];
    }
}
