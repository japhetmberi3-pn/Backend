<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Journal d'audit : QUI a fait QUOI, QUAND, sur QUEL élément, avec les valeurs
 * avant / après. Rempli automatiquement par le trait App\Models\Concerns\Auditable.
 * Table en ajout seul : le modèle AuditLog refuse toute modification ou suppression.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();

            // Auteur. Nom, e-mail et rôle sont copiés : l'audit reste lisible
            // même si le compte est modifié ou supprimé ensuite.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor_name')->nullable();
            $table->string('actor_email')->nullable();
            $table->string('actor_role', 20)->nullable();

            $table->string('event', 10);                 // created | updated | deleted
            $table->string('auditable_type', 40);        // Order, Product, User…
            $table->unsignedBigInteger('auditable_id');
            $table->string('auditable_label')->nullable(); // « Commande #12 », « Doliprane 500 »…

            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();

            $table->string('ip', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->string('url')->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->index(['auditable_type', 'auditable_id']);
            $table->index(['user_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
