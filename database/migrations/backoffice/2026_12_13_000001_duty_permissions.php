<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Permission du module « Pharmacies de garde ». */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore(['slug' => 'duty.manage', 'scope' => 'platform', 'label' => 'Gérer et publier les pharmacies de garde', 'group' => 'Pharmacies']);
        $id = DB::table('permissions')->where('slug', 'duty.manage')->value('id');
        $roles = DB::table('roles')->whereIn('slug', ['admin_general', 'commercial', 'support'])->pluck('id');
        DB::table('permission_role')->insertOrIgnore($roles->map(fn ($r) => ['role_id' => $r, 'permission_id' => $id])->all());
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('slug', 'duty.manage')->value('id');
        DB::table('permission_role')->where('permission_id', $id)->delete();
        DB::table('permissions')->where('id', $id)->delete();
    }
};
