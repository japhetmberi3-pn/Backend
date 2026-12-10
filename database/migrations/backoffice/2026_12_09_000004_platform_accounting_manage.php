<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Comptabilité de MUZAYA : saisie des dépenses et paramètres (le responsable financier ; le super administrateur a tout). */
return new class extends Migration
{
    private const PERMS = [
        ['accounting.manage', 'Saisir et annuler les dépenses de MUZAYA'],
        ['accounting.settings', 'Paramétrer la comptabilité de MUZAYA (exercice, clôture, plan de comptes)'],
    ];

    public function up(): void
    {
        foreach (self::PERMS as [$slug, $label]) {
            DB::table('permissions')->insertOrIgnore(['slug' => $slug, 'scope' => 'platform', 'label' => $label, 'group' => 'Comptabilité']);
        }
        $role = DB::table('roles')->where('slug', 'finance')->value('id');
        if ($role) {
            $ids = DB::table('permissions')->whereIn('slug', array_column(self::PERMS, 0))->pluck('id');
            DB::table('permission_role')->insertOrIgnore($ids->map(fn ($p) => ['role_id' => $role, 'permission_id' => $p])->all());
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', array_column(self::PERMS, 0))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
