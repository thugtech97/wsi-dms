<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $super = Role::firstOrCreate(['name' => User::SUPER_ADMIN]);
        Role::firstOrCreate(['name' => User::OFFICE_ADMIN]);
        Role::firstOrCreate(['name' => 'user']);

        // The first account runs the whole system.
        $firstUser = User::first();
        if ($firstUser) {
            $firstUser->syncRoles([$super]);
        }
    }
}
