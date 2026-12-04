<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            'admin'   => User::ROLE_ADMIN,
            'manager' => User::ROLE_MANAGER,
            'viewer'  => User::ROLE_VIEWER,
        ];

        foreach ($roles as $key => $role) {
            $login = config("admin_users.{$key}");

            $user = User::firstOrNew(['email' => $login['email']]);
            $user->fill(['name' => $login['name'], 'role' => $role, 'is_active' => true]);

            if (filled($login['password'])) {
                $user->password = Hash::make($login['password']);
            } elseif (! $user->exists) {
                $password = Str::password(16, symbols: false);
                $user->password = Hash::make($password);
                $this->command?->warn("Created {$login['email']} with password: {$password}");
            }

            $user->save();
        }
    }
}
