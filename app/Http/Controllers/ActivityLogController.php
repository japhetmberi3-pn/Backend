<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Journal d'activité (admin) : statistiques + liste filtrée et paginée.
 */
class ActivityLogController extends Controller
{
    public const CATEGORIES = [
        'auth', 'commande', 'catalogue', 'panier', 'messagerie',
        'pharmacie', 'profil', 'admin', 'systeme',
    ];

    /**
     * Filtres :
     * ?level=info|warning|error
     * ?category=auth|commande|…
     * ?role=client|vendeur|admin
     * ?from=AAAA-MM-JJ&to=AAAA-MM-JJ
     * ?q=texte   description, chemin, IP, nom ou e-mail de l'utilisateur
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'level' => ['nullable', 'in:info,warning,error'],
            'category' => ['nullable', 'in:' . implode(',', self::CATEGORIES)],
            'role' => ['nullable', 'in:client,vendeur,admin'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $query = ActivityLog::query()
            ->with('user:id,name,email,role')
            ->latest('id');

        foreach (['level', 'category'] as $field) {
            if (!empty($validated[$field])) {
                $query->where($field, $validated[$field]);
            }
        }

        if (!empty($validated['role'])) {
            $query->whereHas('user', fn ($u) => $u->where('role', $validated['role']));
        }

        if (!empty($validated['from'])) {
            $query->where('created_at', '>=', $validated['from'] . ' 00:00:00');
        }
        if (!empty($validated['to'])) {
            $query->where('created_at', '<=', $validated['to'] . ' 23:59:59');
        }

        if (!empty($validated['q'])) {
            $search = $validated['q'];

            $query->where(function ($q) use ($search) {
                $q->where('description', 'like', "%{$search}%")
                    ->orWhere('path', 'like', "%{$search}%")
                    ->orWhere('ip', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%"));
            });
        }

        return response()->json([
            'stats' => $this->stats(),
            'logs' => $query->paginate($validated['per_page'] ?? 25),
        ]);
    }

    private function stats(): array
    {
        $today = now()->startOfDay();

        return [
            'total' => ActivityLog::count(),
            'today' => ActivityLog::where('created_at', '>=', $today)->count(),
            'logins_today' => ActivityLog::where('created_at', '>=', $today)
                ->whereIn('action', ['auth.login', 'auth.google'])
                ->where('level', ActivityLog::INFO)
                ->count(),
            'warnings' => ActivityLog::where('level', ActivityLog::WARNING)->count(),
            'errors' => ActivityLog::where('level', ActivityLog::ERROR)->count(),
            'by_category' => ActivityLog::query()
                ->selectRaw('category, count(*) as total')
                ->groupBy('category')
                ->pluck('total', 'category'),
        ];
    }
}
