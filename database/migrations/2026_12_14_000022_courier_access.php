<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Espace livreur : un lien personnel + un code PIN, sans compte ni mot de passe.
 * Seules des empreintes (SHA-256 / bcrypt) sont gardées, jamais le lien ni le PIN en clair.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('couriers', function (Blueprint $t) {
            $t->char('access_hash', 64)->nullable()->unique()->after('notes');
            $t->string('pin_hash')->nullable()->after('access_hash');
            $t->unsignedTinyInteger('pin_failures')->default(0)->after('pin_hash');
            $t->char('session_hash', 64)->nullable()->unique()->after('pin_failures');
            $t->timestamp('session_expires_at')->nullable()->after('session_hash');
            $t->timestamp('access_created_at')->nullable()->after('session_expires_at');
            $t->timestamp('last_seen_at')->nullable()->after('access_created_at');
        });
    }

    public function down(): void
    {
        Schema::table('couriers', fn (Blueprint $t) => $t->dropColumn(['access_hash', 'pin_hash', 'pin_failures', 'session_hash', 'session_expires_at', 'access_created_at', 'last_seen_at']));
    }
};
