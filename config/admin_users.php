<?php

/*
| Logins created by AdminUserSeeder. Set the passwords in .env; a new user
| without one gets a random password, printed once by the seeder.
*/

return [
    'admin' => [
        'name'     => 'Admin',
        'email'    => env('ADMIN_EMAIL', 'admin@connector.local'),
        'password' => env('ADMIN_PASSWORD'),
    ],
    'manager' => [
        'name'     => 'Manager',
        'email'    => env('MANAGER_EMAIL', 'manager@connector.local'),
        'password' => env('MANAGER_PASSWORD'),
    ],
    'viewer' => [
        'name'     => 'Viewer',
        'email'    => env('VIEWER_EMAIL', 'viewer@connector.local'),
        'password' => env('VIEWER_PASSWORD'),
    ],
];
