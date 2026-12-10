<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1. Comptabilité propre de MUZAYA : mêmes tables que les officines, avec shop_id NULL.
 * 2. Numéros de comptes SYSCOHADA sur les catégories de dépenses et les comptes de trésorerie (export comptable).
 */
return new class extends Migration
{
    private const TABLES = ['accounting_accounts', 'expense_categories', 'expenses', 'accounting_settings'];

    public function up(): void
    {
        foreach (self::TABLES as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->unsignedBigInteger('shop_id')->nullable()->change());
        }
        Schema::table('expense_categories', fn (Blueprint $t) => $t->string('code', 10)->nullable()->after('name'));
        Schema::table('accounting_accounts', fn (Blueprint $t) => $t->string('code', 10)->nullable()->after('name'));

        foreach (\App\Services\Accounting::CATEGORY_CODES as $name => $code) {
            DB::table('expense_categories')->where('name', $name)->whereNull('code')->update(['code' => $code]);
        }
        foreach (\App\Services\Accounting::ACCOUNT_CODES as $key => $code) {
            DB::table('accounting_accounts')->where('method_key', $key)->whereNull('code')->update(['code' => $code]);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $t) {
            DB::table($t)->whereNull('shop_id')->delete();
        }
        Schema::table('expense_categories', fn (Blueprint $t) => $t->dropColumn('code'));
        Schema::table('accounting_accounts', fn (Blueprint $t) => $t->dropColumn('code'));
        foreach (self::TABLES as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->unsignedBigInteger('shop_id')->nullable(false)->change());
        }
    }
};
