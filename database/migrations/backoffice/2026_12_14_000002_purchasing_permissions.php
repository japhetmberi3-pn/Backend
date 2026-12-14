<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Permissions d'officine des achats (§3.3, §3.4, §3.7, §9). */
return new class extends Migration
{
    private const PERMS = [
        'officine.purchases.view' => ['Consulter les fournisseurs, commandes fournisseurs, livraisons et factures', ['titulaire', 'gestionnaire', 'comptable']],
        'officine.purchases.manage' => ['Gérer les fournisseurs, passer les commandes fournisseurs et réceptionner les livraisons', ['titulaire', 'gestionnaire']],
        'officine.invoices.manage' => ['Enregistrer et régler les factures fournisseurs', ['titulaire', 'comptable']],
    ];

    public function up(): void
    {
        foreach (self::PERMS as $slug => [$label, $roles]) {
            $id = DB::table('permissions')->insertGetId(['slug' => $slug, 'scope' => 'pharmacy', 'label' => $label, 'group' => 'Achats']);
            foreach (DB::table('roles')->where('scope', 'pharmacy')->whereIn('slug', $roles)->pluck('id') as $roleId) {
                DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $id]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', array_keys(self::PERMS))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
