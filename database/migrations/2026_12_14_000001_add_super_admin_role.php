<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Super Admin and Office Admin.
 *
 *  - super_admin is the new unrestricted role: every office, every setting.
 *  - admin becomes an Office Admin: the admin pages, but only for the office
 *    on their own account. Everyone who was an admin until now had full
 *    access, so they all move to super_admin and nobody loses anything.
 *  - Each office now adds its own document types, so a type name only has to
 *    be unique within its office (two offices may both have a "Memo").
 *
 * Runs on MySQL and SQL Server alike.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now   = now();
        $guard = config('auth.defaults.guard', 'web');

        $superId = DB::table('roles')->where('name', 'super_admin')->where('guard_name', $guard)->value('id')
            ?? DB::table('roles')->insertGetId(['name' => 'super_admin', 'guard_name' => $guard, 'created_at' => $now, 'updated_at' => $now]);

        $adminId = DB::table('roles')->where('name', 'admin')->where('guard_name', $guard)->value('id');

        if ($adminId) {
            DB::table('model_has_roles')->where('role_id', $adminId)->update(['role_id' => $superId]);
        }

        Schema::table('document_types', function (Blueprint $table) {
            $table->dropUnique(['name']);
            $table->unique(['folder_id', 'name']);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('document_types', function (Blueprint $table) {
            $table->dropUnique(['folder_id', 'name']);
            $table->unique('name');
        });

        $guard   = config('auth.defaults.guard', 'web');
        $superId = DB::table('roles')->where('name', 'super_admin')->where('guard_name', $guard)->value('id');

        if ($superId) {
            $adminId = DB::table('roles')->where('name', 'admin')->where('guard_name', $guard)->value('id')
                ?? DB::table('roles')->insertGetId(['name' => 'admin', 'guard_name' => $guard, 'created_at' => now(), 'updated_at' => now()]);

            // Office Admins and Super Admins were both "admin" before this.
            DB::table('model_has_roles')->where('role_id', $adminId)->delete();
            DB::table('model_has_roles')->where('role_id', $superId)->update(['role_id' => $adminId]);
            DB::table('roles')->where('id', $superId)->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
