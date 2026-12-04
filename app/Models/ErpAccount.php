<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class ErpAccount extends Model
{
    protected $fillable = [
        'name',
        'driver',
        'url',
        'api_key',
        'api_secret',
        'db_name',
        'username',
        'company',
        'warehouse',
        'default_mapping_category',
        'selling_price_list',
        'timeout',
        'meta',
        'is_active',
        'is_default',
    ];

    protected $casts = [
        'meta'       => 'array',
        'is_active'  => 'boolean',
        'is_default' => 'boolean',
        'timeout'    => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeForDriver($query, string $driver)
    {
        return $query->where('driver', $driver);
    }

    public function pairs()
    {
        return $this->hasMany(AccountPair::class);
    }

    public function decryptedApiKey(): ?string
    {
        return $this->decryptSecret($this->attributes['api_key'] ?? null);
    }

    public function decryptedApiSecret(): ?string
    {
        return $this->decryptSecret($this->attributes['api_secret'] ?? null);
    }

    public function setApiKeyAttribute(?string $value): void
    {
        $this->attributes['api_key'] = $this->encryptSecret($value, 'api_key');
    }

    public function setApiSecretAttribute(?string $value): void
    {
        $this->attributes['api_secret'] = $this->encryptSecret($value, 'api_secret');
    }

    public function displayLabel(): string
    {
        return $this->name ?: ('ERP #' . $this->id);
    }

    /** @return array<string, string> */
    public function warehouseMap(): array
    {
        return (array) ($this->meta['warehouse_map'] ?? []);
    }

    /** @return array<string, string> */
    public function locationMap(): array
    {
        return (array) ($this->meta['location_map'] ?? []);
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
