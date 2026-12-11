<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class EcomAccount extends Model
{
    protected $fillable = [
        'name',
        'driver',
        'provider',
        'shop',
        'access_token',
        'client_id',
        'client_secret',
        'token_expires_at',
        'api_version',
        'webhook_secret',
        'is_active',
        'is_default',
        'default_mapping_warehouse',
        'default_mapping_category',
        'sync_from',
        'guest_customers',
    ];

    protected $casts = [
        'is_active'       => 'boolean',
        'is_default'      => 'boolean',
        'guest_customers' => 'array',
        'token_expires_at' => 'datetime',
    ];

    /** True when the access token is fetched (and renewed) with an app's Client ID and secret. */
    public function usesClientCredentials(): bool
    {
        return trim((string) $this->client_id) !== '' && (string) $this->decryptedClientSecret() !== '';
    }

    public function decryptedClientSecret(): ?string
    {
        return $this->decryptSecret($this->attributes['client_secret'] ?? null);
    }

    public function setClientSecretAttribute(?string $value): void
    {
        $this->attributes['client_secret'] = $this->encryptSecret($value, 'client_secret');
    }

    /** ERP customer id that receives orders without customer details, for one ERP account. */
    public function guestCustomerFor(int $erpAccountId): ?string
    {
        $id = trim((string) (($this->guest_customers ?? [])[$erpAccountId] ?? ''));

        return $id === '' ? null : $id;
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeForDriver($query, string $driver)
    {
        return $query->where('driver', $driver);
    }

    public function decryptedAccessToken(): ?string
    {
        return $this->decryptSecret($this->attributes['access_token'] ?? null);
    }

    public function decryptedWebhookSecret(): ?string
    {
        return $this->decryptSecret($this->attributes['webhook_secret'] ?? null);
    }

    public function setAccessTokenAttribute(?string $value): void
    {
        $this->attributes['access_token'] = $this->encryptSecret($value, 'access_token');
    }

    public function setWebhookSecretAttribute(?string $value): void
    {
        $this->attributes['webhook_secret'] = $this->encryptSecret($value, 'webhook_secret');
    }

    public function shopHandle(): string
    {
        return trim((string) ($this->shop ?? ''));
    }

    private function encryptSecret(?string $value, string $column): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (str_contains($value, '•')) {
            return $this->attributes[$column] ?? null;
        }

        return Crypt::encryptString($value);
    }

    private function decryptSecret(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            return $value;
        }
    }
}
