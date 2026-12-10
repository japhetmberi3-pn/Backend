<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Images du carrousel de l'accueil : photo et lien facultatif sur les contenus. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contents', function (Blueprint $table) {
            $table->string('image', 255)->nullable()->after('body');
            $table->string('link', 255)->nullable()->after('image');
        });
    }

    public function down(): void
    {
        Schema::table('contents', fn (Blueprint $t) => $t->dropColumn(['image', 'link']));
    }
};
