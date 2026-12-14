<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Notifications du back-office : cloche, alertes sur l'appareil (Web Push) et réglages par catégorie. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_notifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('staff_user_id')->constrained('staff_users')->cascadeOnDelete();
            $t->string('type', 40);
            $t->string('title', 160);
            $t->string('message', 500);
            $t->string('url', 255)->nullable();
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
            $t->index(['staff_user_id', 'read_at']);
        });

        Schema::create('staff_push_subscriptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('staff_user_id')->constrained('staff_users')->cascadeOnDelete();
            $t->text('endpoint');
            $t->char('endpoint_hash', 64)->unique();
            $t->string('p256dh', 120);
            $t->string('auth', 40);
            $t->string('device', 120)->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
        });

        Schema::table('staff_users', fn (Blueprint $t) => $t->json('notification_preferences')->nullable());
    }

    public function down(): void
    {
        Schema::table('staff_users', fn (Blueprint $t) => $t->dropColumn('notification_preferences'));
        Schema::dropIfExists('staff_push_subscriptions');
        Schema::dropIfExists('staff_notifications');
    }
};
