<?php

namespace App\Http\Controllers\Backoffice\Officine;

use App\Http\Controllers\Concerns\CashRegisterEndpoints;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Caisse de l'officine dans le back-office (routes /officine/{shop}/cash/…, droits vérifiés par le middleware officine). */
class CashController extends OfficineController
{
    use CashRegisterEndpoints;

    protected function cashShop(Request $request): Shop
    {
        return Shop::findOrFail($this->shopId($request));
    }

    protected function cashActor(Request $request): array
    {
        return ['name' => $request->user()->name, 'via' => 'backoffice'];
    }

    protected function cashAudit(Request $request, string $action, ?Model $target, ?array $new, ?string $reason = null): void
    {
        StaffAuditLog::record($action, $target, null, $new, $reason);
    }
}
