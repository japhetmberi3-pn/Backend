<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffLoginLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Journal des activités (§18) : actions du back-office, connexions au back-office,
 * et journal d'audit de la plateforme PharmaConnect.
 */
class AuditController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'source' => ['nullable', 'in:backoffice,logins,platform'],
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        $like = '%' . addcslashes($v['q'] ?? '', '%_\\') . '%';
        $dates = fn ($q) => $q->when($v['from'] ?? null, fn ($w, $d) => $w->whereDate('created_at', '>=', $d))
            ->when($v['to'] ?? null, fn ($w, $d) => $w->whereDate('created_at', '<=', $d));

        $query = match ($v['source'] ?? 'backoffice') {
            'logins' => StaffLoginLog::query()->when($v['q'] ?? null, fn ($w) => $w->where('email', 'like', $like)),
            'platform' => AuditLog::query()->when($v['q'] ?? null, fn ($w) => $w->where(fn ($x) => $x->where('actor_name', 'like', $like)
                ->orWhere('auditable_label', 'like', $like)->orWhere('event', 'like', $like))),
            default => StaffAuditLog::query()->when($v['q'] ?? null, fn ($w) => $w->where(fn ($x) => $x->where('actor_name', 'like', $like)
                ->orWhere('action', 'like', $like)->orWhere('target_label', 'like', $like)->orWhere('reason', 'like', $like))),
        };

        return response()->json($dates($query)->latest('created_at')->latest('id')->paginate($v['per_page'] ?? 30));
    }
}
