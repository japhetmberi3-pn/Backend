<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modules Support, Notifications, Contenus et Paramètres du back-office.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Support : tickets d'assistance (pharmacies, utilisateurs du site) et leurs échanges.
        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20)->unique();
            $table->unsignedBigInteger('shop_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();       // compte du site
            $table->unsignedBigInteger('staff_user_id')->nullable()->index(); // employé d'officine (back-office)
            $table->string('requester_name', 150);
            $table->string('requester_email', 255)->nullable();
            $table->string('subject', 200);
            $table->string('category', 30)->index();
            $table->string('priority', 20)->default('normale')->index();
            $table->string('status', 20)->default('open')->index();
            $table->unsignedBigInteger('assigned_to')->nullable()->index();
            $table->string('assigned_name', 150)->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
        Schema::create('support_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('support_tickets')->cascadeOnDelete();
            $table->string('author_type', 20); // requester | staff
            $table->string('author_name', 150);
            $table->text('body');
            $table->boolean('internal')->default(false); // note de l'équipe, invisible du demandeur
            $table->timestamp('created_at')->useCurrent();
        });

        // Notifications : annonces envoyées par MUZAYA.
        Schema::create('broadcasts', function (Blueprint $table) {
            $table->id();
            $table->string('title', 150);
            $table->text('message');
            $table->string('audience', 30);
            $table->unsignedBigInteger('shop_id')->nullable();
            $table->boolean('email')->default(false);
            $table->unsignedInteger('recipients')->default(0);
            $table->unsignedInteger('emails_sent')->default(0);
            $table->string('sent_by', 150)->nullable();
            $table->timestamps();
        });

        // Contenus du site : pages, FAQ, bandeau d'annonce.
        Schema::create('contents', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20)->index(); // page | faq | banner
            $table->string('slug', 120)->unique();
            $table->string('title', 200);
            $table->text('body')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->boolean('published')->default(false)->index();
            $table->timestamp('published_at')->nullable();
            $table->string('updated_by', 150)->nullable();
            $table->timestamps();
        });

        // Paramètres de la plateforme (clé / valeur).
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 80)->primary();
            $table->text('value')->nullable();
            $table->string('updated_by', 150)->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['settings', 'contents', 'broadcasts', 'support_messages', 'support_tickets'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
