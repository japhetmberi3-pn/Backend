<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pharmacies de garde : périodes saisies par l'équipe PharmaConnect, publiées sur le site. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('duty_shifts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');
            $t->string('note', 255)->nullable();
            $t->boolean('published')->default(true);
            $t->string('created_by_name', 120)->nullable();
            $t->timestamps();
            $t->index(['starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('duty_shifts');
    }
};
