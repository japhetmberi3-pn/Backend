<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Permissions d'officine de la comptabilité (§3.3, §3.7). */
return new class extends Migration
{
    private const PERMS = [
        'officine.accounting.view' => ['Consulter la comptabilité : recettes, dépenses, résultat, trésorerie, exports', ['titulaire', 'comptable']],
        'officine.accounting.manage' => ['Saisir et annuler des dépenses', ['titulaire', 'comptable']],
        'officine.accounting.settings' => ['Paramétrer la comptabilité : catégories, comptes, exercice, clôture', ['titulaire']],
    ];

    public function up(): void
    {
        foreach (self::PERMS as $slug => [$label, $roles]) {
            $id = DB::table('permissions')->insertGetId(['slug' => $slug, 'scope' => 'pharmacy', 'label' => $label, 'group' => 'Comptabilité']);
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
