<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Shop;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Services\PharmacyCertification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Abonnements des pharmacies (§13) : offres et tarifs, activation, renouvellement avec paiement,
 * suspension, résiliation, échéances. Une offre peut être réservée aux pharmacies certifiées.
 */
class SubscriptionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(Subscription::STATUSES)],
            'expiring' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $like = '%' . addcslashes($v['q'] ?? '', '%_\\') . '%';
        $today = now()->toDateString();

        $page = Subscription::with(['plan', 'shop:id,name,certified_at', 'payments'])
            ->when($v['q'] ?? null, fn ($q) => $q->whereHas('shop', fn ($s) => $s->where('name', 'like', $like)))
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($request->boolean('expiring'), fn ($q) => $q->where('status', 'active')->whereBetween('ends_at', [$today, now()->addDays(Subscription::alertDays())->toDateString()]))
            ->orderBy('ends_at')->paginate($v['per_page'] ?? 25);

        $subscribed = Subscription::whereIn('status', ['active', 'suspended'])->pluck('shop_id');

        return response()->json([
            ...$page->toArray(),
            'data' => collect($page->items())->map(fn ($s) => $this->row($s)),
            'counts' => Subscription::selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
            'expiring' => Subscription::where('status', 'active')->whereBetween('ends_at', [$today, now()->addDays(Subscription::alertDays())->toDateString()])->count(),
            'revenue_month' => (int) SubscriptionPayment::where('paid_at', '>=', now()->startOfMonth())->sum('amount'),
            // Pharmacies sans abonnement en cours (pour en activer un).
            'without' => Shop::whereNotIn('id', $subscribed)->orderBy('name')->get(['id', 'name', 'certified_at']),
        ]);
    }

    public function show(Subscription $subscription): JsonResponse
    {
        $subscription->load(['plan', 'shop:id,name,certified_at', 'payments']);

        return response()->json(['subscription' => [
            ...$this->row($subscription),
            'payments' => $subscription->payments->map(fn ($p) => [...$p->only(['id', 'amount', 'method', 'reference', 'recorded_by']), 'method_label' => SubscriptionPayment::METHODS[$p->method] ?? $p->method, 'period_start' => $p->period_start->toDateString(), 'period_end' => $p->period_end->toDateString(), 'paid_at' => $p->paid_at]),
        ]]);
    }

    /** Activer un abonnement pour une pharmacie (paiement de la première période facultatif). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shop_id' => ['required', 'integer', 'exists:shops,id'],
            'plan_id' => ['required', 'integer', Rule::exists('subscription_plans', 'id')->where('active', true)],
            'started_at' => ['nullable', 'date'],
            'auto_renew' => ['sometimes', 'boolean'],
            ...$this->paymentRules('nullable'),
        ]);
        $shop = Shop::findOrFail($data['shop_id']);
        $plan = SubscriptionPlan::findOrFail($data['plan_id']);

        abort_if(Subscription::where('shop_id', $shop->id)->whereIn('status', ['active', 'suspended'])->exists(), 422, 'Cette pharmacie a déjà un abonnement en cours.');
        abort_unless($shop->certified_at, 422, 'Abonnement réservé aux pharmacies certifiées (' . PharmacyCertification::threshold() . ' produits en vente).');

        $start = Carbon::parse($data['started_at'] ?? now())->startOfDay();
        $sub = DB::transaction(function () use ($shop, $plan, $start, $data, $request) {
            $sub = Subscription::create([
                'shop_id' => $shop->id, 'plan_id' => $plan->id, 'status' => 'active',
                'started_at' => $start, 'ends_at' => $start->copy()->addMonthsNoOverflow($plan->duration_months), 'auto_renew' => $data['auto_renew'] ?? false,
            ]);
            if (!empty($data['amount'])) {
                $this->pay($sub, $data, $start, $sub->ends_at, $request);
            }

            return $sub;
        });
        StaffAuditLog::record('subscription.activated', $shop, null, ['offre' => $plan->name, 'échéance' => $sub->ends_at->toDateString()], null, $shop->name);

        return response()->json(['message' => "Abonnement « {$plan->name} » activé jusqu’au " . $sub->ends_at->format('d/m/Y') . '.', 'subscription' => $this->row($sub->load(['plan', 'shop', 'payments']))], 201);
    }

    /** Renouveler une période (paiement obligatoire) : l'échéance repart de la plus tardive entre aujourd'hui et l'échéance actuelle. */
    public function renew(Request $request, Subscription $subscription): JsonResponse
    {
        $data = $request->validate($this->paymentRules('required'));
        abort_if($subscription->status === 'cancelled', 422, 'Abonnement résilié : activez-en un nouveau.');

        $plan = $subscription->plan;
        $from = $subscription->ends_at->isFuture() ? $subscription->ends_at->copy() : now()->startOfDay();
        $to = $from->copy()->addMonthsNoOverflow($plan->duration_months);

        DB::transaction(function () use ($subscription, $data, $from, $to, $request) {
            $this->pay($subscription, $data, $from, $to, $request);
            $subscription->update(['ends_at' => $to, 'status' => $subscription->status === 'suspended' ? 'suspended' : 'active']);
        });
        StaffAuditLog::record('subscription.renewed', $subscription->shop, null, ['échéance' => $to->toDateString(), 'montant' => $data['amount']], null, $subscription->shop?->name);

        return response()->json(['message' => 'Abonnement renouvelé jusqu’au ' . $to->format('d/m/Y') . '.', 'subscription' => $this->row($subscription->fresh(['plan', 'shop', 'payments']))]);
    }

    /** Suspendre, réactiver ou résilier (motif obligatoire). */
    public function status(Request $request, Subscription $subscription): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['active', 'suspended', 'cancelled'])],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        abort_if($subscription->status === 'cancelled', 422, 'Abonnement déjà résilié.');
        abort_if($data['status'] === 'active' && $subscription->ends_at->isPast(), 422, 'Échéance dépassée : renouvelez l’abonnement.');

        $old = $subscription->status;
        $subscription->update(['status' => $data['status'], 'suspension_reason' => $data['status'] === 'suspended' ? $data['reason'] : null]);
        StaffAuditLog::record('subscription.' . $data['status'], $subscription->shop, ['statut' => $old], ['statut' => $data['status']], $data['reason'], $subscription->shop?->name);

        return response()->json(['message' => match ($data['status']) { 'active' => 'Abonnement réactivé.', 'suspended' => 'Abonnement suspendu.', default => 'Abonnement résilié.' }, 'subscription' => $this->row($subscription->fresh(['plan', 'shop', 'payments']))]);
    }

    /* ---------- Offres ---------- */

    public function plans(): JsonResponse
    {
        return response()->json([
            'default_plan_id' => \App\Services\SelfServiceSubscription::defaultPlan()?->id,
            'plans' => SubscriptionPlan::orderBy('price')->get()->map(fn ($p) => [...$p->toArray(), 'subscribers' => Subscription::where('plan_id', $p->id)->whereIn('status', ['active', 'suspended'])->count()]),
            'methods' => SubscriptionPayment::METHODS,
            'certification_threshold' => PharmacyCertification::threshold(),
        ]);
    }

    public function storePlan(Request $request): JsonResponse
    {
        $plan = SubscriptionPlan::create($request->validate($this->planRules(true)));
        $this->keepSingleDefault($plan);
        StaffAuditLog::record('subscription.plan_created', $plan, null, $plan->only(['name', 'price', 'duration_months']));

        return response()->json(['message' => 'Offre créée.', 'plan' => $plan], 201);
    }

    public function updatePlan(Request $request, SubscriptionPlan $plan): JsonResponse
    {
        $data = $request->validate($this->planRules(false));
        $old = $plan->only(array_keys($data));
        $plan->update($data);
        $this->keepSingleDefault($plan);
        StaffAuditLog::record('subscription.plan_updated', $plan, $old, $data);

        return response()->json(['message' => 'Offre mise à jour. Les nouveaux tarifs s’appliquent aux prochains renouvellements.', 'plan' => $plan]);
    }

    private function planRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'price' => [$req, 'integer', 'min:0', 'max:100000000'],
            'duration_months' => [$req, 'integer', Rule::in([1, 3, 6, 12])],
            'features' => ['sometimes', 'array', 'max:20'],
            'features.*' => ['string', 'max:150'],
            'requires_certification' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'],
            // Offre attribuée automatiquement à la certification (une seule).
            'is_default' => ['sometimes', 'boolean'],
        ];
    }

    private function keepSingleDefault(SubscriptionPlan $plan): void
    {
        if ($plan->is_default) {
            SubscriptionPlan::whereKeyNot($plan->id)->where('is_default', true)->update(['is_default' => false]);
        }
    }

    private function paymentRules(string $presence): array
    {
        return [
            'amount' => [$presence, 'integer', 'min:1', 'max:100000000'],
            'method' => ['required_with:amount', 'nullable', Rule::in(array_keys(SubscriptionPayment::METHODS))],
            'reference' => ['nullable', 'string', 'max:100'],
        ];
    }

    private function pay(Subscription $sub, array $data, Carbon $from, Carbon $to, Request $request): void
    {
        SubscriptionPayment::create([
            'subscription_id' => $sub->id, 'amount' => $data['amount'], 'method' => $data['method'], 'reference' => $data['reference'] ?? null,
            'period_start' => $from, 'period_end' => $to, 'recorded_by' => $request->user()->name, 'paid_at' => now(),
        ]);
    }

    private function row(Subscription $s): array
    {
        $last = $s->payments->first();

        return [
            'id' => $s->id,
            'shop' => $s->shop ? ['id' => $s->shop->id, 'name' => $s->shop->name, 'certified_at' => $s->shop->certified_at] : null,
            'plan' => $s->plan?->only(['id', 'name', 'price', 'duration_months', 'requires_certification']),
            'status' => $s->status,
            'started_at' => $s->started_at->toDateString(),
            'ends_at' => $s->ends_at->toDateString(),
            'days_left' => (int) now()->startOfDay()->diffInDays($s->ends_at, false),
            'auto_renew' => $s->auto_renew,
            'suspension_reason' => $s->suspension_reason,
            'last_payment' => $last ? ['amount' => $last->amount, 'method' => SubscriptionPayment::METHODS[$last->method] ?? $last->method, 'paid_at' => $last->paid_at] : null,
            'total_paid' => (int) $s->payments->sum('amount'),
        ];
    }
}
