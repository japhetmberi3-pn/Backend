<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Permissions des modules Support, Notifications, Contenus, Rapports (Paramètres : settings.manage existe déjà). */
return new class extends Migration
{
    private const PLATFORM = [
        ['support.manage', 'Répondre aux tickets, les attribuer et les clôturer', 'Support'],
        ['notifications.send', 'Envoyer des annonces aux pharmacies et utilisateurs', 'Notifications'],
        ['contents.manage', 'Gérer les pages, la FAQ et le bandeau du site', 'Contenus'],
        ['reports.view', 'Consulter et exporter les rapports', 'Rapports'],
    ];

    public function up(): void
    {
        foreach (self::PLATFORM as [$slug, $label, $group]) {
            DB::table('permissions')->insertOrIgnore(['slug' => $slug, 'scope' => 'platform', 'label' => $label, 'group' => $group]);
        }
        DB::table('permissions')->insertOrIgnore(['slug' => 'officine.support', 'scope' => 'pharmacy', 'label' => 'Contacter l’assistance MUZAYA', 'group' => 'Officine']);

        $p = DB::table('permissions')->pluck('id', 'slug');
        $roles = DB::table('roles')->pluck('id', 'slug');
        $grant = [
            'admin_general' => ['support.manage', 'notifications.send', 'contents.manage', 'reports.view'],
            'support' => ['support.manage'],
            'commercial' => ['notifications.send', 'reports.view'],
            'finance' => ['reports.view'],
            'technique' => ['support.view', 'support.manage', 'reports.view'],
            // Toutes les officines peuvent contacter l'assistance.
            'titulaire' => ['officine.support'], 'gestionnaire' => ['officine.support'], 'caissier' => ['officine.support'],
            'preparateur' => ['officine.support'], 'comptable' => ['officine.support'],
        ];
        foreach ($grant as $role => $perms) {
            if (isset($roles[$role])) {
                DB::table('permission_role')->insertOrIgnore(array_map(fn ($s) => ['role_id' => $roles[$role], 'permission_id' => $p[$s]], $perms));
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', [...array_column(self::PLATFORM, 0), 'officine.support'])->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
