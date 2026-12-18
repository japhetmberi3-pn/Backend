<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Permission du module « Codes promo ». */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore(['slug' => 'promo.manage', 'scope' => 'platform', 'label' => 'Créer et suspendre les codes promo', 'group' => 'Commandes']);
        $id = DB::table('permissions')->where('slug', 'promo.manage')->value('id');
        $roles = DB::table('roles')->whereIn('slug', ['admin_general', 'commercial', 'superviseur_commercial'])->pluck('id');
        DB::table('permission_role')->insertOrIgnore($roles->map(fn ($r) => ['role_id' => $r, 'permission_id' => $id])->all());
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('slug', 'promo.manage')->value('id');
        DB::table('permission_role')->where('permission_id', $id)->delete();
        DB::table('permissions')->where('id', $id)->delete();
    }
};
