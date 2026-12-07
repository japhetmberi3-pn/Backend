<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Base du back-office (connexion « backoffice ») : à lancer avec
 *   php artisan migrate --database=backoffice --path=database/migrations/backoffice
 * (script : ./backoffice migrate).
 *
 * Comptes de l'équipe MUZAYA, rôles et permissions (cahier des charges §3),
 * jetons de session, historique des connexions et journal des actions (§18).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 50)->unique();
            $table->string('name', 100);
            $table->string('description', 255)->nullable();
            // Rôle prévu par le cahier des charges : ni renommable ni supprimable.
            $table->boolean('is_system')->default(false);
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 60)->unique();
            $table->string('label', 150);
            $table->string('group', 60);
        });

        Schema::create('permission_role', function (Blueprint $table) {
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $table->primary(['role_id', 'permission_id']);
        });

        Schema::create('staff_users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->foreignId('role_id')->constrained()->restrictOnDelete();
            $table->boolean('active')->default(true);
            $table->string('deactivation_reason', 255)->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip', 45)->nullable();
            $table->timestamp('password_changed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('staff_login_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('email');
            $table->boolean('success');
            $table->string('reason', 100)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('staff_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('staff_user_id')->nullable()->index();
            $table->string('actor_name')->nullable();
            $table->string('actor_role', 50)->nullable();
            $table->string('action', 80)->index();
            $table->string('target_type', 50)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('target_label', 255)->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->text('reason')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['target_type', 'target_id']);
        });

        $this->seedRolesAndPermissions();
    }

    /** Rôles et permissions du cahier des charges (§3). */
    private function seedRolesAndPermissions(): void
    {
        $permissions = [
            ['dashboard.view', 'Voir le tableau de bord', 'Tableau de bord'],
            ['pharmacies.view', 'Consulter les pharmacies', 'Pharmacies'],
            ['pharmacies.validate', 'Valider / refuser les inscriptions', 'Pharmacies'],
            ['pharmacies.suspend', 'Suspendre / réactiver une pharmacie', 'Pharmacies'],
            ['pharmacies.edit', 'Modifier les informations administratives', 'Pharmacies'],
            ['users.view', 'Consulter les utilisateurs', 'Utilisateurs'],
            ['users.suspend', 'Suspendre / réactiver un utilisateur', 'Utilisateurs'],
            ['products.view', 'Consulter le catalogue', 'Catalogue'],
            ['products.manage', 'Ajouter, modifier, archiver des produits', 'Catalogue'],
            ['orders.view', 'Consulter les commandes', 'Commandes'],
            ['orders.manage', 'Intervenir sur une commande', 'Commandes'],
            ['reservations.view', 'Consulter les réservations', 'Réservations'],
            ['reservations.manage', 'Annuler une réservation, libérer le stock', 'Réservations'],
            ['finance.view', 'Consulter les transactions et revenus', 'Finances'],
            ['support.view', 'Consulter les demandes d’assistance', 'Support'],
            ['audit.view', 'Consulter les journaux d’activité et de sécurité', 'Sécurité'],
            ['admins.manage', 'Gérer les comptes administrateurs', 'Administration'],
            ['roles.manage', 'Gérer les rôles et permissions', 'Administration'],
            ['settings.manage', 'Gérer les paramètres', 'Administration'],
        ];

        foreach ($permissions as [$slug, $label, $group]) {
            DB::table('permissions')->insert(compact('slug', 'label', 'group'));
        }

        $roles = [
            'super_admin' => ['Super administrateur', 'Accès global à l’administration.', ['*']],
            'admin_general' => ['Administrateur général', 'Pharmacies, clients, commandes, réclamations, statistiques.', [
                'dashboard.view', 'pharmacies.view', 'pharmacies.validate', 'pharmacies.suspend', 'pharmacies.edit',
                'users.view', 'users.suspend', 'products.view', 'products.manage', 'orders.view', 'orders.manage',
                'reservations.view', 'reservations.manage', 'support.view',
            ]],
            'commercial' => ['Responsable commercial', 'Pharmacies partenaires et performances commerciales.', [
                'dashboard.view', 'pharmacies.view', 'products.view', 'orders.view', 'finance.view',
            ]],
            'finance' => ['Responsable financier', 'Transactions, commissions, remboursements et rapports.', [
                'dashboard.view', 'orders.view', 'reservations.view', 'finance.view',
            ]],
            'support' => ['Responsable support', 'Demandes d’assistance et réclamations.', [
                'users.view', 'pharmacies.view', 'orders.view', 'reservations.view', 'support.view',
            ]],
            'technique' => ['Responsable technique', 'Services, journaux techniques et intégrations.', [
                'dashboard.view', 'audit.view', 'settings.manage',
            ]],
        ];

        $all = DB::table('permissions')->pluck('id', 'slug');

        foreach ($roles as $slug => [$name, $description, $perms]) {
            $roleId = DB::table('roles')->insertGetId([
                'slug' => $slug, 'name' => $name, 'description' => $description, 'is_system' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $ids = $perms === ['*'] ? $all->values() : collect($perms)->map(fn ($p) => $all[$p]);
            DB::table('permission_role')->insert($ids->map(fn ($id) => ['role_id' => $roleId, 'permission_id' => $id])->all());
        }
    }

    public function down(): void
    {
        foreach (['staff_audit_logs', 'staff_login_logs', 'personal_access_tokens', 'staff_users', 'permission_role', 'permissions', 'roles'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
