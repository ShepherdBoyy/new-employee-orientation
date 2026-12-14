<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $adminPassword = User::generateTemporaryPassword();

        User::create([
            'name' => 'System Admin',
            'email' => 'admin@neo.com',
            'password' => $adminPassword,
            'role' => 'admin',
            'company_id' => null,
            'expires_at' => null,
        ]);

        $this->command?->warn("Admin account created: admin@neo.com / {$adminPassword}");
        $this->command?->warn("This password is shown only now. Log in and change it from the Profile page.");

        $this->call([CompanyJobPositionSeeder::class]);

        $this->call([FolderSeeder::class]);
    }
}