<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ordonnance jointe à une commande (photo ou PDF), vérifiée par la pharmacie.
 * Donnée de santé : fichier privé, lu seulement par le client, la pharmacie concernée et l'administration,
 * effacé automatiquement après le délai de conservation (Paramètres).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_prescriptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('path', 255)->nullable()->comment('vidé à l’effacement du fichier');
            $t->string('mime', 60);
            $t->unsignedInteger('size');
            $t->string('status', 10)->default('pending')->comment('pending, accepted, rejected');
            $t->string('rejection_reason', 500)->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamp('purged_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_prescriptions');
    }
};
