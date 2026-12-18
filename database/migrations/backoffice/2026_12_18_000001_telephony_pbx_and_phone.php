<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Téléphonie sans Ringover : standard téléphonique (3CX, Yeastar, FreePBX…) et appels passés
 * avec le téléphone de l'appareil. Le journal des appels reste le même.
 */
return new class extends Migration
{
    protected $connection = 'backoffice';

    public function up(): void
    {
        Schema::table('staff_users', function (Blueprint $t) {
            $t->string('phone_extension', 20)->nullable()->unique()->after('ringover_number')->comment('poste sur le standard téléphonique');
        });
        Schema::table('ringover_calls', function (Blueprint $t) {
            $t->string('call_id', 80)->change();
            $t->string('source', 10)->default('ringover')->after('call_id')->comment('ringover, pbx (standard) ou phone (téléphone de l’appareil)');
        });
    }

    public function down(): void
    {
        Schema::table('ringover_calls', fn (Blueprint $t) => $t->dropColumn('source'));
        Schema::table('staff_users', function (Blueprint $t) {
            $t->dropUnique(['phone_extension']);
            $t->dropColumn('phone_extension');
        });
    }
};
