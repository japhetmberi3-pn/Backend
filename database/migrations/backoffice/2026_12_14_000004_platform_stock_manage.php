<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Module « Stocks » : l'équipe PharmaConnect peut aussi gérer le stock des pharmacies (entrées, corrections, inventaires, retraits). */
return new class extends Migration
{
    public function up(): void
    {
        $id = DB::table('permissions')->insertGetId(['slug' => 'stock.manage', 'scope' => 'platform', 'label' => 'Gérer les médicaments et le stock des pharmacies (ajouter un médicament, réapprovisionner, corriger, retirer un lot)', 'group' => 'Pharmacies']);
        foreach (DB::table('roles')->whereIn('slug', ['super_admin', 'admin_general'])->pluck('id') as $roleId) {
            DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $id]);
        }
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('slug', 'stock.manage')->value('id');
        DB::table('permission_role')->where('permission_id', $id)->delete();
        DB::table('permissions')->where('id', $id)->delete();
    }
};
