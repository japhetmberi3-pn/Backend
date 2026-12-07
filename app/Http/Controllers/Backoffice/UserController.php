<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\AuditLog;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Utilisateurs de PharmaConnect (§6) : clients, pharmaciens, administrateurs du site.
 * Suspension avec motif : connexion refusée et sessions fermées.
 */
class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::in(['client', 'vendeur', 'admin'])],
            'status' => ['nullable', Rule::in(['active', 'suspended'])],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $like = '%' . addcslashes($v['q'] ?? '', '%_\\') . '%';

        $page = User::with('shop:id,user_id,name')->withCount('orders')
            ->when($v['q'] ?? null, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like)))
            ->when($v['role'] ?? null, fn ($q, $r) => $r === 'vendeur' ? $q->whereIn('role', ['vendeur', 'seller']) : $q->where('role', $r))
            ->when(($v['status'] ?? null) === 'suspended', fn ($q) => $q->whereNotNull('suspended_at'))
            ->when(($v['status'] ?? null) === 'active', fn ($q) => $q->whereNull('suspended_at'))
            ->latest()
            ->paginate($v['per_page'] ?? 20);

        return response()->json([
            ...$page->toArray(),
            'data' => collect($page->items())->map(fn ($u) => $this->row($u)),
        ]);
    }

    public function show(User $user): JsonResponse
    {
        $user->load('shop:id,user_id,name,verification_status,account_status')->loadCount('orders');

        return response()->json([
            'user' => $this->row($user),
            'orders' => $user->orders()->with('items')->latest()->limit(20)->get()->map(fn ($o) => [
                'id' => $o->id,
                'tracking_number' => $o->tracking_number,
                'status' => $o->status,
                'order_type' => $o->order_type,
                'total' => (float) $o->items->sum(fn ($i) => $i->price * $i->quantity),
                'created_at' => $o->created_at,
            ]),
            // Historique des connexions (journal d'activité PharmaConnect).
            'logins' => ActivityLog::where('user_id', $user->id)->whereIn('action', ['auth.login', 'auth.google', 'auth.register', 'auth.logout'])
                ->latest('created_at')->limit(30)->get(['action', 'status', 'ip', 'user_agent', 'created_at']),
            'history' => AuditLog::where(fn ($q) => $q->where('user_id', $user->id)->orWhere(fn ($w) => $w->where('auditable_type', 'User')->where('auditable_id', $user->id)))
                ->latest('created_at')->limit(30)->get(['actor_name', 'event', 'auditable_type', 'auditable_label', 'created_at'])
                ->concat(StaffAuditLog::where('target_type', 'User')->where('target_id', $user->id)->latest('created_at')->limit(30)->get()
                    ->map(fn ($a) => ['actor_name' => $a->actor_name, 'event' => $a->action, 'auditable_type' => 'User', 'auditable_label' => $a->reason, 'created_at' => $a->created_at]))
                ->sortByDesc('created_at')->values(),
        ]);
    }

    public function suspend(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:2000']]);
        abort_if($user->suspended_at, 422, 'Ce compte est déjà suspendu.');

        $user->forceFill(['suspended_at' => now(), 'suspension_reason' => $data['reason']])->save();
        $user->tokens()->delete(); // déconnexion immédiate
        StaffAuditLog::record('user.suspended', $user, ['suspended' => false], ['suspended' => true], $data['reason'], $user->name . ' <' . $user->email . '>');

        return response()->json(['message' => 'Compte suspendu : l’utilisateur a été déconnecté.', 'user' => $this->row($user)]);
    }

    public function reactivate(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000']]);
        abort_unless($user->suspended_at, 422, 'Ce compte n’est pas suspendu.');

        $user->forceFill(['suspended_at' => null, 'suspension_reason' => null])->save();
        StaffAuditLog::record('user.reactivated', $user, ['suspended' => true], ['suspended' => false], $data['reason'], $user->name . ' <' . $user->email . '>');

        return response()->json(['message' => 'Compte réactivé.', 'user' => $this->row($user)]);
    }

    private function row(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'role' => in_array($u->role, ['vendeur', 'seller']) ? 'vendeur' : $u->role,
            'profile_photo_url' => $u->profile_photo_url,
            'google' => (bool) $u->google_id,
            'email_verified' => (bool) $u->email_verified_at,
            'shop' => $u->shop ? $u->shop->only(['id', 'name', 'verification_status', 'account_status']) : null,
            'orders_count' => $u->orders_count ?? null,
            'suspended_at' => $u->suspended_at,
            'suspension_reason' => $u->suspension_reason,
            'last_seen_at' => $u->last_seen_at,
            'created_at' => $u->created_at,
        ];
    }
}
