<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Permissions d'officine de la caisse (§3.5, §10) : vendre, gérer la caisse, annuler une vente.
 * La consultation des ventes et du rapport du jour utilise « officine.finance.view » (déjà existante).
 */
return new class extends Migration
{
    private const PERMS = [
        'officine.sales.sell' => ['Enregistrer des ventes au comptoir et éditer les reçus', ['titulaire', 'caissier']],
        'officine.cash.manage' => ['Ouvrir et fermer la caisse, entrées et sorties d’espèces', ['titulaire', 'caissier']],
        'officine.sales.cancel' => ['Annuler une vente au comptoir (remet le stock)', ['titulaire']],
    ];

    public function up(): void
    {
        foreach (self::PERMS as $slug => [$label, $roles]) {
            $id = DB::table('permissions')->insertGetId(['slug' => $slug, 'scope' => 'pharmacy', 'label' => $label, 'group' => 'Caisse']);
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
