<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Double authentification (§17) et « mot de passe oublié » des comptes du back-office. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_users', function (Blueprint $table) {
            $table->text('two_factor_secret')->nullable();          // chiffré (clé de l'application)
            $table->text('two_factor_recovery_codes')->nullable();  // chiffré, codes hachés
            $table->timestamp('two_factor_confirmed_at')->nullable();
        });

        Schema::create('staff_password_resets', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');      // haché
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_password_resets');
        Schema::table('staff_users', fn (Blueprint $t) => $t->dropColumn(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']));
    }
};
