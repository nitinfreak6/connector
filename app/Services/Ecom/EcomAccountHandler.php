<?php

namespace App\Services\Ecom;

use App\Models\EcomAccount;

/**
 * Account screen rules of one driver. A driver names its handler in
 * config/connectors.php ('account' => ['handler' => ...]); drivers without
 * one use the default account rules in EcomAccountsController.
 */
interface EcomAccountHandler
{
    /**
     * Validation rules for the account form.
     *
     * @return array<string, string>
     */
    public function rules(?EcomAccount $existing): array;

    /**
     * Values the driver sets itself, on top of what the form posted.
     *
     * @return array<string, mixed>
     */
    public function attributes(array $data): array;

    /**
     * Whether the posted values would connect to the same place as another account.
     *
     * @param  array<string, mixed>  $data   values about to be saved
     * @param  ?string               $token  the access token that would be saved
     */
    public function sameConnection(EcomAccount $other, array $data, ?string $token): bool;

    /**
     * Connection test run after saving.
     *
     * @return array{ok: bool, message: string}
     */
    public function test(EcomAccount $account): array;
}
