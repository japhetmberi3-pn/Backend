<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Journal d'audit (admin) : qui a fait quoi, quand, sur quel élément.
 */
class AuditLogController extends Controller
{
    /**
     * Filtres :
     * ?event=created|updated|deleted
     * ?type=Order|Product|…  et  ?id=12   historique d'un élément
     * ?user_id=5                         actions d'un membre de l'équipe
     * ?role=client|vendeur|admin
     * ?from=AAAA-MM-JJ&to=AAAA-MM-JJ
     * ?q=texte                           auteur (nom, e-mail) ou élément
     */
    public function index(Request $request): JsonResponse
    {
        $query = $this->filtered($request);

        $today = now()->startOfDay();

        return response()->json([
            'stats' => [
                'total' => AuditLog::count(),
                'today' => AuditLog::where('created_at', '>=', $today)->count(),
                'actors_today' => AuditLog::where('created_at', '>=', $today)->whereNotNull('user_id')->distinct()->count('user_id'),
                'deleted' => AuditLog::where('event', AuditLog::DELETED)->count(),
                'types' => AuditLog::query()->distinct()->orderBy('auditable_type')->pluck('auditable_type'),
            ],
            'logs' => $query->paginate((int) $request->input('per_page', 25)),
        ]);
    }

    /**
     * Export CSV (ouvrable dans Excel) avec les mêmes filtres. L'export lui-même est journalisé.
     */
    public function export(Request $request): StreamedResponse
    {
        $query = $this->filtered($request);

        ActivityLog::record('admin.audit_export', "Export du journal d'audit", [
            'meta' => ['filtres' => array_filter($request->only(['event', 'type', 'id', 'user_id', 'role', 'from', 'to', 'q']))],
        ]);

        $filename = 'audit-' . now()->format('Y-m-d-His') . '.csv';

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM : accents corrects dans Excel
            fputcsv($out, ['Date', 'Auteur', 'E-mail', 'Rôle', 'Action', 'Type', 'ID', 'Élément', 'Avant', 'Après', 'IP', 'Requête'], ';');

            $query->chunk(500, function ($logs) use ($out) {
                foreach ($logs as $log) {
                    fputcsv($out, array_map([$this, 'csvSafe'], [
                        $log->created_at?->format('Y-m-d H:i:s'),
                        $log->actor_name ?? 'Système',
                        $log->actor_email,
                        $log->actor_role,
                        $log->event,
                        $log->auditable_type,
                        $log->auditable_id,
                        $log->auditable_label,
                        $log->old_values ? json_encode($log->old_values, JSON_UNESCAPED_UNICODE) : '',
                        $log->new_values ? json_encode($log->new_values, JSON_UNESCAPED_UNICODE) : '',
                        $log->ip,
                        $log->url,
                    ]), ';');
                }
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Neutralise l'injection de formules dans Excel : une cellule qui commence
     * par = + - @ (ex. un nom d'utilisateur piégé) serait exécutée comme formule.
     */
    public function csvSafe(mixed $value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $value : $value;
    }

    private function filtered(Request $request): Builder
    {
        $v = $request->validate([
            'event' => ['nullable', 'in:created,updated,deleted'],
            'type' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z]+$/'],
            'id' => ['nullable', 'integer', 'min:1'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'role' => ['nullable', 'in:client,vendeur,admin'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $query = AuditLog::query()->latest('id');

        if (!empty($v['event'])) {
            $query->where('event', $v['event']);
        }
        if (!empty($v['type'])) {
            $query->where('auditable_type', $v['type']);
        }
        if (!empty($v['id'])) {
            $query->where('auditable_id', $v['id']);
        }
        if (!empty($v['user_id'])) {
            $query->where('user_id', $v['user_id']);
        }
        if (!empty($v['role'])) {
            $query->where('actor_role', $v['role']);
        }
        if (!empty($v['from'])) {
            $query->where('created_at', '>=', $v['from'] . ' 00:00:00');
        }
        if (!empty($v['to'])) {
            $query->where('created_at', '<=', $v['to'] . ' 23:59:59');
        }
        if (!empty($v['q'])) {
            $search = $v['q'];
            $query->where(fn ($q) => $q
                ->where('actor_name', 'like', "%{$search}%")
                ->orWhere('actor_email', 'like', "%{$search}%")
                ->orWhere('auditable_label', 'like', "%{$search}%"));
        }

        return $query;
    }
}
