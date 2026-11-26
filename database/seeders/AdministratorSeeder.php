<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class AdministratorSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $password = config('auth.admin_password');

        if (! is_string($password) || $password === '') {
            throw new RuntimeException('Set ADMIN_PASSWORD before seeding the administrator.');
        }

        User::query()->firstOrCreate(
            ['email' => config('auth.admin_email')],
            ['name' => 'Administrator', 'password' => Hash::make($password)],
        );
    }
}
