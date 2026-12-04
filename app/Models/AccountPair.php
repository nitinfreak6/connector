<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccountPair extends Model
{
    protected $fillable = [
        'name',
        'ecom_account_id',
        'erp_account_id',
        'is_active',
        'is_default',
    ];

    protected $casts = [
        'is_active'  => 'boolean',
        'is_default' => 'boolean',
    ];

    public function ecomAccount()
    {
        return $this->belongsTo(EcomAccount::class);
    }

    public function erpAccount()
    {
        return $this->belongsTo(ErpAccount::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function displayLabel(): string
    {
        if (filled($this->name)) {
            return (string) $this->name;
        }

        $ecom = $this->relationLoaded('ecomAccount') ? $this->ecomAccount : EcomAccount::find($this->ecom_account_id);
        $erp  = $this->relationLoaded('erpAccount') ? $this->erpAccount : ErpAccount::find($this->erp_account_id);

        $ecomLabel = $ecom ? ($ecom->name ?: $ecom->shopHandle()) : 'Ecom';
        $erpLabel  = $erp ? $erp->displayLabel() : 'ERP';

        return "{$ecomLabel} → {$erpLabel}";
    }
}
