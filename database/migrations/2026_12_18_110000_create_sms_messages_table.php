<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SMS envoyés aux clients : un par événement de commande (jamais deux fois le même). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $t->string('event', 30);
            $t->string('to', 20);
            $t->string('body', 480);
            $t->string('provider', 30);
            $t->string('status', 10)->comment('sent ou failed');
            $t->string('provider_id', 100)->nullable();
            $t->string('error', 255)->nullable();
            $t->timestamps();
            $t->unique(['order_id', 'event']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_messages');
    }
};
