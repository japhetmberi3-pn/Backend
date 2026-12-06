<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Journal d'activité : qui a fait quoi, quand, et avec quel résultat.
 * Rempli par le middleware LogActivity et par quelques appels explicites
 * (connexion Google). Aucun corps de requête n'est stocké (mots de passe, etc.).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            $table->string('level', 10)->default('info');   // info | warning | error
            $table->string('category', 20);                  // auth | commande | catalogue | …
            $table->string('action', 60);                    // ex. auth.login, order.create
            $table->string('description');

            $table->string('method', 8)->nullable();
            $table->string('path')->nullable();
            $table->unsignedSmallInteger('status')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->json('meta')->nullable();

            $table->timestamp('created_at')->useCurrent();

            $table->index('created_at');
            $table->index(['level', 'created_at']);
            $table->index(['category', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
    }
};
