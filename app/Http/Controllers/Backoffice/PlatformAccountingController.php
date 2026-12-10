<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Backoffice\Officine\AccountingController;
use Illuminate\Http\Request;

/**
 * Comptabilité propre de MUZAYA (routes /accounting/muzaya/…) : mêmes écrans et mêmes règles que celle d'une officine
 * (dépenses jamais supprimées, clôture, plan de comptes SYSCOHADA), recettes = paiements des abonnements.
 * Droits : accounting.view / accounting.manage / accounting.settings (middleware backoffice).
 */
class PlatformAccountingController extends AccountingController
{
    protected function ledger(Request $request): ?int
    {
        return null;
    }

    protected function auditPrefix(): string
    {
        return '';
    }

    protected function ledgerName(?int $shopId): string
    {
        return 'MUZAYA';
    }
}
