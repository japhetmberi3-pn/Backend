<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Livraisons : organiser les livraisons (livreurs, attribution, suivi). */
return new class extends Migration
{
    public function up(): void
    {
        $id = DB::table('permissions')->insertGetId(['slug' => 'deliveries.manage', 'scope' => 'platform', 'label' => 'Organiser les livraisons (livreurs, attribution, suivi, remise)', 'group' => 'Commandes']);
        foreach (DB::table('roles')->whereIn('slug', ['super_admin', 'admin_general', 'support'])->pluck('id') as $roleId) {
            DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $id]);
        }
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('slug', 'deliveries.manage')->value('id');
        DB::table('permission_role')->where('permission_id', $id)->delete();
        DB::table('permissions')->where('id', $id)->delete();
    }
};
