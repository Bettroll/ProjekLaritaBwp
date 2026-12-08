<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Membuat akun admin awal (halaman register hanya membuat member).
     * Email & password diambil dari ADMIN_EMAIL / ADMIN_PASSWORD.
     *
     * Contoh di cloud:  php artisan db:seed --force  (lewat Cloud Run Job)
     */
    public function run(): void
    {
        $email    = env('ADMIN_EMAIL', 'admin@larita.test');
        $password = env('ADMIN_PASSWORD');

        if (! $password) {
            $this->command->warn('ADMIN_PASSWORD kosong: akun admin tidak dibuat.');
            return;
        }

        User::updateOrCreate(
            ['email' => $email],
            [
                'name'     => 'Admin Larita',
                'password' => Hash::make($password),
                'role'     => 'admin',
                'points'   => 0,
                'status'   => 'active',
            ]
        );

        $this->command->info("Akun admin siap: {$email}");
    }
}
