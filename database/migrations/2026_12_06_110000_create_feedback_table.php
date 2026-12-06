<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retours sur la plateforme (suggestion, bug, plainte, compliment),
 * envoyés par un visiteur ou un utilisateur connecté, avec réponse de l'admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            // Copie pour les visiteurs (et si le compte change d'e-mail).
            $table->string('name')->nullable();
            $table->string('email')->nullable();

            $table->string('type', 20);                       // suggestion | bug | plainte | compliment | autre
            $table->unsignedTinyInteger('rating')->nullable(); // satisfaction 1 à 5
            $table->text('message');
            $table->string('page')->nullable();                // page d'où le retour a été envoyé

            $table->string('status', 20)->default('new');      // new | in_progress | resolved
            $table->text('admin_reply')->nullable();
            $table->timestamp('replied_at')->nullable();

            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feedback');
    }
};
