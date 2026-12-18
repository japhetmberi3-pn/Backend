<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Pas d'enregistrement ni de transcription des appels : colonnes et permission retirées. */
return new class extends Migration
{
    protected $connection = 'backoffice';

    public function up(): void
    {
        Schema::table('ringover_calls', fn (Blueprint $t) => $t->dropColumn(['record_url', 'summary', 'transcription']));
        $id = DB::table('permissions')->where('slug', 'calls.recordings')->value('id');
        if ($id) {
            DB::table('permission_role')->where('permission_id', $id)->delete();
            DB::table('permissions')->where('id', $id)->delete();
        }
        DB::table('permissions')->where('slug', 'calls.configure')->update(['label' => 'Configurer la téléphonie (standard, Ringover, lignes de l’équipe)']);
    }

    public function down(): void
    {
        Schema::table('ringover_calls', function (Blueprint $t) {
            $t->string('record_url', 600)->nullable();
            $t->text('summary')->nullable();
            $t->mediumText('transcription')->nullable();
        });
        $id = DB::table('permissions')->insertGetId(['slug' => 'calls.recordings', 'scope' => 'platform', 'label' => 'Écouter les enregistrements et lire les transcriptions', 'group' => 'Téléphonie']);
        foreach (DB::table('roles')->whereIn('slug', ['super_admin', 'admin_general'])->pluck('id') as $role) {
            DB::table('permission_role')->insertOrIgnore(['role_id' => $role, 'permission_id' => $id]);
        }
        DB::table('permissions')->where('slug', 'calls.configure')->update(['label' => 'Configurer Ringover (utilisateurs, numéros)']);
    }
};
