<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CRM commercial (prospects, pharmacies partenaires, échanges, relances) et journal des appels Ringover.
 * Données internes de MUZAYA : base du back-office. Les pharmacies, clients et tickets restent dans
 * la base PharmaConnect (simples identifiants ici, pas de clé étrangère entre deux bases).
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        ['crm.view', 'Consulter ses prospects, pharmacies partenaires et relances', 'CRM'],
        ['crm.manage', 'Ajouter et suivre ses prospects (échanges, étapes, relances)', 'CRM'],
        ['crm.supervise', 'Superviser : tout le portefeuille, attribution, performances de chaque commercial', 'CRM'],
        ['calls.use', 'Téléphoner et voir ses appels', 'Téléphonie'],
        ['calls.view_all', 'Voir tous les appels de l’équipe', 'Téléphonie'],
        ['calls.recordings', 'Écouter les enregistrements et lire les transcriptions', 'Téléphonie'],
        ['calls.configure', 'Configurer Ringover (utilisateurs, numéros)', 'Téléphonie'],
    ];

    private const GRANTS = [
        'super_admin' => ['crm.view', 'crm.manage', 'crm.supervise', 'calls.use', 'calls.view_all', 'calls.recordings', 'calls.configure'],
        'admin_general' => ['crm.view', 'crm.manage', 'crm.supervise', 'calls.use', 'calls.view_all', 'calls.recordings', 'calls.configure'],
        'superviseur_commercial' => ['dashboard.view', 'pharmacies.view', 'reports.view', 'support.view', 'crm.view', 'crm.manage', 'crm.supervise', 'calls.use', 'calls.view_all'],
        'commercial' => ['crm.view', 'crm.manage', 'calls.use'],
        'support' => ['calls.use', 'calls.view_all'],
        'technique' => ['calls.configure'],
    ];

    public function up(): void
    {
        Schema::create('crm_accounts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('shop_id')->nullable()->unique()->comment('pharmacie inscrite (base pharmaconnect)');
            $t->string('name', 255);
            $t->string('stage', 30)->default('nouveau')->index();
            $t->timestamp('stage_changed_at')->nullable();
            $t->string('contact_name', 150)->nullable();
            $t->string('contact_role', 100)->nullable();
            $t->string('phone', 30)->nullable();
            $t->string('phone_e164', 20)->nullable()->index();
            $t->string('phone2', 30)->nullable();
            $t->string('phone2_e164', 20)->nullable()->index();
            $t->string('email', 255)->nullable();
            $t->string('address', 200)->nullable();
            $t->string('neighborhood', 100)->nullable();
            $t->string('city', 100)->nullable()->index();
            $t->string('source', 30)->nullable();
            $t->text('observations')->nullable();
            $t->date('integrated_at')->nullable();
            $t->string('closed_reason', 500)->nullable();
            $t->foreignId('owner_id')->nullable()->constrained('staff_users')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $t->timestamp('last_contact_at')->nullable();
            $t->unsignedSmallInteger('unanswered_count')->default(0)->comment('tentatives sans réponse depuis le dernier contact abouti');
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
        });

        Schema::create('ringover_calls', function (Blueprint $t) {
            $t->id();
            $t->string('call_id', 30)->unique()->comment('identifiant Ringover (entier 64 bits, gardé en texte)');
            $t->string('direction', 10);
            $t->string('status', 15)->index();
            $t->string('from_number', 30)->nullable();
            $t->string('to_number', 30)->nullable();
            $t->string('contact_number', 20)->nullable()->index();
            $t->string('contact_label', 255)->nullable();
            $t->foreignId('crm_account_id')->nullable()->constrained('crm_accounts')->nullOnDelete();
            $t->unsignedBigInteger('shop_id')->nullable()->index();
            $t->unsignedBigInteger('user_id')->nullable()->index()->comment('client du site');
            $t->unsignedBigInteger('ringover_user_id')->nullable();
            $t->foreignId('staff_user_id')->nullable()->constrained('staff_users')->nullOnDelete();
            $t->timestamp('started_at')->nullable()->index();
            $t->timestamp('answered_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->unsignedInteger('duration')->nullable()->comment('secondes de conversation');
            $t->string('missed_reason', 60)->nullable();
            $t->text('report')->nullable();
            $t->string('outcome', 20)->nullable();
            $t->unsignedBigInteger('ticket_id')->nullable();
            $t->string('record_url', 600)->nullable();
            $t->text('summary')->nullable();
            $t->mediumText('transcription')->nullable();
            $t->timestamp('handled_at')->nullable();
            $t->foreignId('handled_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('crm_activities', function (Blueprint $t) {
            $t->id();
            $t->foreignId('crm_account_id')->constrained('crm_accounts')->cascadeOnDelete();
            $t->foreignId('staff_user_id')->nullable()->constrained('staff_users')->nullOnDelete();
            $t->string('staff_name', 150)->nullable();
            $t->string('type', 20)->index();
            $t->string('outcome', 20)->nullable();
            $t->text('body')->nullable();
            $t->json('meta')->nullable();
            $t->foreignId('call_id')->nullable()->unique()->constrained('ringover_calls')->nullOnDelete();
            $t->timestamp('occurred_at')->index();
            $t->timestamps();
        });

        Schema::create('crm_followups', function (Blueprint $t) {
            $t->id();
            $t->foreignId('crm_account_id')->constrained('crm_accounts')->cascadeOnDelete();
            $t->foreignId('assigned_to')->nullable()->constrained('staff_users')->nullOnDelete();
            $t->string('type', 20);
            $t->timestamp('due_at')->nullable();
            $t->string('note', 1000)->nullable();
            $t->string('status', 10)->default('pending');
            $t->timestamp('reminded_at')->nullable();
            $t->timestamp('done_at')->nullable();
            $t->foreignId('done_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $t->string('result', 1000)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $t->timestamps();
            $t->index(['status', 'due_at']);
        });

        Schema::table('staff_users', function (Blueprint $t) {
            $t->unsignedBigInteger('ringover_user_id')->nullable()->unique();
            $t->string('ringover_number', 20)->nullable();
        });

        DB::table('roles')->insertOrIgnore([
            'slug' => 'superviseur_commercial', 'scope' => 'platform', 'name' => 'Gestionnaire commercial',
            'description' => 'Suit l’activité des commerciaux : portefeuille complet, attribution, performances et rapports.',
            'is_system' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (self::PERMISSIONS as [$slug, $label, $group]) {
            DB::table('permissions')->insertOrIgnore(['slug' => $slug, 'scope' => 'platform', 'label' => $label, 'group' => $group]);
        }
        $p = DB::table('permissions')->pluck('id', 'slug');
        foreach (DB::table('roles')->whereIn('slug', array_keys(self::GRANTS))->pluck('id', 'slug') as $slug => $roleId) {
            DB::table('permission_role')->insertOrIgnore(array_map(fn ($s) => ['role_id' => $roleId, 'permission_id' => $p[$s]], self::GRANTS[$slug]));
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', array_column(self::PERMISSIONS, 0))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        $role = DB::table('roles')->where('slug', 'superviseur_commercial')->value('id');
        if ($role && DB::table('staff_users')->where('role_id', $role)->doesntExist()) {
            DB::table('permission_role')->where('role_id', $role)->delete();
            DB::table('roles')->where('id', $role)->delete();
        }
        Schema::table('staff_users', function (Blueprint $t) {
            $t->dropUnique(['ringover_user_id']);
            $t->dropColumn(['ringover_user_id', 'ringover_number']);
        });
        foreach (['crm_followups', 'crm_activities', 'ringover_calls', 'crm_accounts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
