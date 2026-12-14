<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Services de livraison proposés au client à la commande (comme DHL, Chronopost… sur les grands sites) :
 * nom, logo, délai, prix, et le transporteur partenaire qui l'assure.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_methods', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->string('description', 255)->nullable();
            $t->unsignedInteger('price')->default(0);
            $t->string('delay_label', 60)->nullable(); // « En 1 à 2 h », « Dans la journée »
            $t->string('kind', 20)->default('standard'); // standard | express | scheduled | night
            $t->unsignedBigInteger('courier_id')->nullable(); // transporteur partenaire (affiché « Livré par … »)
            $t->string('logo_path')->nullable();
            $t->boolean('active')->default(true);
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
        });
        Schema::table('orders', function (Blueprint $t) {
            $t->unsignedBigInteger('delivery_method_id')->nullable()->after('delivery_fee');
            $t->string('delivery_method_name', 80)->nullable()->after('delivery_method_id');
        });

        // Aucun prix inventé : PharmaConnect crée ses services dans Livraisons → Services de livraison.
        // Seule exception : un tarif déjà réglé à la main dans les Paramètres est repris tel quel.
        $db = DB::connection($this->getConnection());
        $fee = $db->getSchemaBuilder()->hasTable('settings') ? $db->table('settings')->where('key', 'delivery_fee')->value('value') : null;
        if ($fee === null) {
            return;
        }
        $fee = (int) $fee;
        DB::connection($this->getConnection())->table('delivery_methods')->insert([
            'name' => 'Livraison standard', 'description' => 'Un livreur vous apporte la commande à domicile.',
            'price' => $fee, 'delay_label' => 'Dans la journée', 'kind' => 'standard', 'active' => true, 'position' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['delivery_method_id', 'delivery_method_name']));
        Schema::dropIfExists('delivery_methods');
    }
};
