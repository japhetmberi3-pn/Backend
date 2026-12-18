<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Paiements en ligne (Mobile Money) d'une commande : une ligne par tentative. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('provider', 30);
            $t->string('operator', 10)->comment('mtn ou airtel');
            $t->string('phone', 20)->comment('numéro débité, format international sans +');
            $t->decimal('amount', 12, 2);
            $t->string('currency', 3)->default('XAF');
            $t->uuid('reference')->unique()->comment('notre référence, transmise au fournisseur');
            $t->string('provider_reference', 100)->nullable()->index();
            $t->string('status', 12)->default('pending')->index()->comment('pending, success, failed, expired');
            $t->string('failure_reason', 255)->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
