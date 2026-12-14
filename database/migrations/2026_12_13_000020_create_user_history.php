<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historique personnel (façon « Mon activité » de Google) : recherches, médicaments et pharmacies
 * consultés, commandes passées. Effacé automatiquement après 30 jours.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20); // search | product | pharmacy | order
            $table->unsignedBigInteger('ref_id')->nullable();
            $table->string('label', 160);
            $table->string('detail', 160)->nullable();
            $table->string('url', 255);
            $table->timestamps();
            $table->index(['user_id', 'updated_at']);
            $table->index(['user_id', 'type', 'ref_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_history');
    }
};
