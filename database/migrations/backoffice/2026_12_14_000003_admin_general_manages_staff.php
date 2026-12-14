<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Module « Personnel » : l'administrateur général enregistre aussi chaque personne (avec le super administrateur). */
return new class extends Migration
{
    public function up(): void
    {
        $perm = DB::table('permissions')->where('slug', 'admins.manage')->value('id');
        $role = DB::table('roles')->where('slug', 'admin_general')->value('id');
        DB::table('permissions')->where('id', $perm)->update(['label' => 'Enregistrer le personnel (équipe et officines), attribuer les rôles']);
        if ($perm && $role && DB::table('permission_role')->where(['role_id' => $role, 'permission_id' => $perm])->doesntExist()) {
            DB::table('permission_role')->insert(['role_id' => $role, 'permission_id' => $perm]);
        }
    }

    public function down(): void
    {
        $perm = DB::table('permissions')->where('slug', 'admins.manage')->value('id');
        $role = DB::table('roles')->where('slug', 'admin_general')->value('id');
        DB::table('permission_role')->where(['role_id' => $role, 'permission_id' => $perm])->delete();
    }
};
