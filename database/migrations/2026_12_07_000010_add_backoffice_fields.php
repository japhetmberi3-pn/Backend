<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Champs administrés depuis le back-office PharmaConnect :
 * - pharmacies : vérification de l'inscription (§5.3) et suspension du compte ;
 * - utilisateurs : suspension avec motif (§6) ;
 * - produits : fiche réglementaire (§7) et archivage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            // pending | verified | rejected | documents_requested
            $table->string('verification_status', 30)->default('pending')->index();
            $table->text('verification_note')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('verified_by', 150)->nullable();
            // active | suspended
            $table->string('account_status', 20)->default('active')->index();
            $table->text('suspension_reason')->nullable();
        });

        // Les pharmacies déjà en ligne sont considérées comme vérifiées.
        DB::connection(Schema::getConnection()->getName())->table('shops')->update([
            'verification_status' => 'verified',
            'verified_at' => now(),
            'verified_by' => 'Reprise des données',
        ]);

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable();
            $table->text('suspension_reason')->nullable();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('dci', 150)->nullable();
            $table->string('dosage', 60)->nullable();
            $table->string('form', 60)->nullable();
            $table->string('packaging', 100)->nullable();
            $table->string('laboratory', 120)->nullable();
            $table->string('barcode', 32)->nullable()->index();
            $table->boolean('prescription_required')->default(false);
            $table->timestamp('archived_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['dci', 'dosage', 'form', 'packaging', 'laboratory', 'barcode', 'prescription_required', 'archived_at']));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['suspended_at', 'suspension_reason']));
        Schema::table('shops', fn (Blueprint $t) => $t->dropColumn(['verification_status', 'verification_note', 'verified_at', 'verified_by', 'account_status', 'suspension_reason']));
    }
};
