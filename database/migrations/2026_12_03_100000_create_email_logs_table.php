<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suivi des e-mails de commande :
 * envoyé ou non, ouvert ou non (pixel de suivi).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            // Copie au moment de l'envoi (l'utilisateur peut changer d'email).
            $table->string('email');
            $table->string('audience', 20); // client | admin | vendeur

            // sent = accepté par Gmail | pending = échec, renvoi automatique | failed = abandonné
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('sent_at')->nullable();

            // Jeton secret du pixel de suivi d'ouverture.
            $table->string('tracking_token', 64)->unique();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('last_opened_at')->nullable();
            $table->unsignedInteger('open_count')->default(0);

            $table->timestamps();

            $table->unique(['order_id', 'user_id']);
            $table->index(['status', 'opened_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_logs');
    }
};
