<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Backoffice\Officine\AccountingController;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Comptabilité de MA pharmacie, depuis l'espace pharmacie du site (le propriétaire = titulaire, tous les droits).
 * Mêmes calculs et mêmes règles que dans le back-office ; la pharmacie est TOUJOURS celle du compte connecté.
 */
class ShopAccountingController extends AccountingController
{
    protected function ledger(Request $request): ?int
    {
        $id = $request->user()->shop()->value('id');
        abort_unless($id, 404, 'Vous n’avez pas encore de ' . \App\Support\AppContext::shopNoun() . '.');

        return (int) $id;
    }

    protected function audit(string $action, ?Model $target = null, ?array $old = null, ?array $new = null, ?string $reason = null): void
    {
        // Journal d'activité du site : chaque appel est déjà enregistré par le middleware LogActivity.
    }
}
