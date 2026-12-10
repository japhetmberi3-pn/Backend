<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Permission plateforme : comptabilité consolidée de toutes les officines (consultation seule). */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore(['slug' => 'accounting.view', 'scope' => 'platform', 'label' => 'Consulter la comptabilité des officines', 'group' => 'Comptabilité']);
        $perm = DB::table('permissions')->where('slug', 'accounting.view')->value('id');
        $roles = DB::table('roles')->whereIn('slug', ['admin_general', 'finance'])->pluck('id');
        DB::table('permission_role')->insertOrIgnore($roles->map(fn ($r) => ['role_id' => $r, 'permission_id' => $perm])->all());
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('slug', 'accounting.view')->value('id');
        DB::table('permission_role')->where('permission_id', $id)->delete();
        DB::table('permissions')->where('id', $id)->delete();
    }
};
