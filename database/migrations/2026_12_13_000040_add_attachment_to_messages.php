<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pièce jointe d'un message (photo, image, document) : fichier privé, servi après contrôle d'accès. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $t) {
            $t->string('attachment_path')->nullable()->after('message');
            $t->string('attachment_name', 160)->nullable()->after('attachment_path');
            $t->string('attachment_mime', 100)->nullable()->after('attachment_name');
            $t->unsignedInteger('attachment_size')->nullable()->after('attachment_mime');
        });
    }

    public function down(): void
    {
        Schema::table('messages', fn (Blueprint $t) => $t->dropColumn(['attachment_path', 'attachment_name', 'attachment_mime', 'attachment_size']));
    }
};
