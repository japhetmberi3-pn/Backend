<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Back-office unique multi-rôles et multi-pharmacies (cahier des charges v1.0, §3, §4, §19).
 *
 * - Rôles et permissions ont une portée : « platform » (équipe MUZAYA) ou « pharmacy » (équipe d'une officine).
 * - Un compte peut être rattaché à une ou plusieurs pharmacies, avec un rôle d'officine par pharmacie.
 * - Le journal du back-office note la pharmacie concernée (activité des employés).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', fn (Blueprint $t) => $t->string('scope', 20)->default('platform')->after('slug')->index());
        Schema::table('permissions', fn (Blueprint $t) => $t->string('scope', 20)->default('platform')->after('slug')->index());

        // Un employé d'officine n'a pas de rôle « plateforme ».
        Schema::table('staff_users', fn (Blueprint $t) => $t->unsignedBigInteger('role_id')->nullable()->change());

        Schema::create('staff_pharmacy', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_user_id')->constrained()->cascadeOnDelete();
            // Pharmacie de la base PharmaConnect (autre base : pas de clé étrangère possible).
            $table->unsignedBigInteger('shop_id')->index();
            $table->foreignId('role_id')->constrained()->restrictOnDelete();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['staff_user_id', 'shop_id']);
        });

        Schema::table('staff_audit_logs', fn (Blueprint $t) => $t->unsignedBigInteger('shop_id')->nullable()->after('staff_user_id')->index());

        $this->seed();
    }

    private function seed(): void
    {
        $permissions = [
            ['officine.dashboard', 'Voir le tableau de bord de l’officine', 'Officine'],
            ['officine.products.view', 'Consulter les produits', 'Produits'],
            ['officine.products.manage', 'Ajouter, modifier, archiver des produits', 'Produits'],
            ['officine.stock.view', 'Consulter les stocks, lots et mouvements', 'Stocks'],
            ['officine.stock.manage', 'Entrées, sorties, ajustements, inventaires', 'Stocks'],
            ['officine.orders.view', 'Consulter les commandes et réservations', 'Commandes'],
            ['officine.orders.manage', 'Confirmer, préparer, remettre, annuler', 'Commandes'],
            ['officine.finance.view', 'Consulter ventes, recettes et rapports financiers', 'Finances'],
            ['officine.staff.manage', 'Gérer les employés et leurs rôles', 'Équipe'],
            ['officine.settings', 'Modifier informations, horaires et position', 'Officine'],
        ];
        foreach ($permissions as [$slug, $label, $group]) {
            DB::table('permissions')->insert(['slug' => $slug, 'scope' => 'pharmacy', 'label' => $label, 'group' => $group]);
        }
        $ids = DB::table('permissions')->where('scope', 'pharmacy')->pluck('id', 'slug');

        $roles = [
            'titulaire' => ['Pharmacien titulaire', 'Responsable de l’officine : équipe, produits, stocks, commandes, finances.', ['*']],
            'gestionnaire' => ['Gestionnaire de pharmacie', 'Produits, stocks, lots, péremptions, approvisionnements.', [
                'officine.dashboard', 'officine.products.view', 'officine.products.manage', 'officine.stock.view', 'officine.stock.manage', 'officine.orders.view',
            ]],
            'caissier' => ['Caissier', 'Remise des commandes, encaissements et reçus.', [
                'officine.dashboard', 'officine.products.view', 'officine.orders.view', 'officine.orders.manage', 'officine.finance.view',
            ]],
            'preparateur' => ['Préparateur', 'Préparation des commandes et mise à jour des statuts.', [
                'officine.products.view', 'officine.stock.view', 'officine.orders.view', 'officine.orders.manage',
            ]],
            'comptable' => ['Comptable', 'Ventes, recettes et rapports financiers (consultation).', [
                'officine.dashboard', 'officine.orders.view', 'officine.finance.view', 'officine.stock.view',
            ]],
        ];
        foreach ($roles as $slug => [$name, $description, $perms]) {
            $roleId = DB::table('roles')->insertGetId([
                'slug' => $slug, 'scope' => 'pharmacy', 'name' => $name, 'description' => $description, 'is_system' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $pick = $perms === ['*'] ? $ids->values() : collect($perms)->map(fn ($p) => $ids[$p]);
            DB::table('permission_role')->insert($pick->map(fn ($id) => ['role_id' => $roleId, 'permission_id' => $id])->all());
        }
    }

    public function down(): void
    {
        $roleIds = DB::table('roles')->where('scope', 'pharmacy')->pluck('id');
        Schema::dropIfExists('staff_pharmacy');
        DB::table('permission_role')->whereIn('role_id', $roleIds)->delete();
        DB::table('roles')->whereIn('id', $roleIds)->delete();
        DB::table('permissions')->where('scope', 'pharmacy')->delete();
        Schema::table('staff_audit_logs', fn (Blueprint $t) => $t->dropColumn('shop_id'));
        Schema::table('roles', fn (Blueprint $t) => $t->dropColumn('scope'));
        Schema::table('permissions', fn (Blueprint $t) => $t->dropColumn('scope'));
    }
};
