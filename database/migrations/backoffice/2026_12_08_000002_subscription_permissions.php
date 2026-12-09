<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Permissions du module Abonnements (§13). */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([['subscriptions.view', 'Consulter les abonnements et paiements'], ['subscriptions.manage', 'Gérer offres, abonnements et paiements']] as [$slug, $label]) {
            DB::table('permissions')->insert(['slug' => $slug, 'scope' => 'platform', 'label' => $label, 'group' => 'Abonnements']);
        }
        $view = DB::table('permissions')->where('slug', 'subscriptions.view')->value('id');
        $manage = DB::table('permissions')->where('slug', 'subscriptions.manage')->value('id');
        $roles = DB::table('roles')->pluck('id', 'slug');

        foreach (['admin_general' => [$view], 'commercial' => [$view, $manage], 'finance' => [$view, $manage]] as $role => $perms) {
            if (isset($roles[$role])) {
                DB::table('permission_role')->insertOrIgnore(array_map(fn ($p) => ['role_id' => $roles[$role], 'permission_id' => $p], $perms));
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', ['subscriptions.view', 'subscriptions.manage'])->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
