<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! User::where('role', 'admin')->exists()) {
            $password = env('ESKY_ADMIN_PASSWORD');
            if (! $password || strlen($password) < 12) {
                throw new \RuntimeException('Set ESKY_ADMIN_PASSWORD (at least 12 characters) in .env before seeding.');
            }
            User::create(['email' => 'admin@esky.local', 'name' => 'Administrator', 'password' => $password, 'role' => 'admin', 'is_active' => true]);
            $this->command?->info('Created admin@esky.local.');
        } else {
            $this->command?->info('Existing administrator and password preserved.');
        }
        $this->call([ToeicQuestionSeeder::class, ToeicTestTwoSeeder::class]);
    }
}
