<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Order;
use App\Models\PromoCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Back-office : codes promo (création, suspension, suivi des utilisations). Tout est journalisé. */
class PromoCodeController extends Controller
{
    public function index(): JsonResponse
    {
        // Utilisations et remises (commandes non annulées), en une requête.
        $stats = Order::whereNotNull('promo_code_id')->where('status', '!=', 'cancelled')
            ->groupBy('promo_code_id')->select('promo_code_id', DB::raw('COUNT(*) as uses'), DB::raw('SUM(discount) as discounts'))->get()->keyBy('promo_code_id');

        $codes = PromoCode::with('shop:id,name')->latest()->get()->map(fn (PromoCode $p) => $p->toArray() + [
            'uses' => (int) ($stats[$p->id]->uses ?? 0),
            'discounts' => (int) round((float) ($stats[$p->id]->discounts ?? 0)),
            'state' => !$p->active ? 'suspendu' : ($p->ends_at?->isPast() ? 'expiré' : ($p->starts_at?->isFuture() ? 'à venir' : 'actif')),
        ]);

        return response()->json(['codes' => $codes]);
    }

    public function store(Request $request): JsonResponse
    {
        $promo = PromoCode::create($this->validated($request) + ['created_by_name' => $request->user()?->name]);
        StaffAuditLog::record('promo.created', $promo, null, $promo->only($this->fields()), null, $promo->code);

        return response()->json(['message' => "Code {$promo->code} créé.", 'code' => $promo], 201);
    }

    public function update(Request $request, PromoCode $promoCode): JsonResponse
    {
        $old = $promoCode->only($this->fields());
        $promoCode->update($this->validated($request, $promoCode));
        StaffAuditLog::record('promo.updated', $promoCode, $old, $promoCode->only($this->fields()), null, $promoCode->code);

        return response()->json(['message' => 'Code promo modifié.']);
    }

    public function destroy(PromoCode $promoCode): JsonResponse
    {
        // Déjà utilisé : on le suspend pour garder la trace sur les commandes.
        if ($promoCode->orders()->exists()) {
            $promoCode->update(['active' => false]);
            StaffAuditLog::record('promo.updated', $promoCode, ['active' => true], ['active' => false], null, $promoCode->code);

            return response()->json(['message' => 'Code déjà utilisé : il est suspendu (les commandes gardent la remise).']);
        }
        StaffAuditLog::record('promo.deleted', $promoCode, $promoCode->only($this->fields()), null, null, $promoCode->code);
        $promoCode->delete();

        return response()->json(['message' => 'Code promo supprimé.']);
    }

    private function fields(): array
    {
        return ['code', 'label', 'type', 'value', 'min_amount', 'max_discount', 'max_uses', 'per_user', 'shop_id', 'first_order_only', 'starts_at', 'ends_at', 'active'];
    }

    private function validated(Request $request, ?PromoCode $current = null): array
    {
        $request->merge(['code' => PromoCode::normalize($request->input('code', $current?->code))]);
        $data = $request->validate([
            'code' => ['required', 'string', 'min:3', 'max:40', 'regex:/^[A-Z0-9_-]+$/', Rule::unique('promo_codes', 'code')->ignore($current?->id)],
            'label' => ['nullable', 'string', 'max:255'],
            'type' => [$current ? 'sometimes' : 'required', Rule::in(['percent', 'fixed'])],
            'value' => [$current ? 'sometimes' : 'required', 'integer', 'min:1', 'max:10000000'],
            'min_amount' => ['nullable', 'integer', 'min:0'],
            'max_discount' => ['nullable', 'integer', 'min:1'],
            'max_uses' => ['nullable', 'integer', 'min:1'],
            'per_user' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'shop_id' => ['nullable', 'integer', 'exists:shops,id'],
            'first_order_only' => ['sometimes', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'active' => ['sometimes', 'boolean'],
        ], [
            'code.regex' => 'Lettres, chiffres, - et _ uniquement (sans espace).',
            'code.unique' => 'Ce code existe déjà.',
            'ends_at.after' => 'La fin doit être après le début.',
        ]);
        if (($data['type'] ?? $current?->type) === 'percent' && ($data['value'] ?? $current?->value) > 100) {
            throw \Illuminate\Validation\ValidationException::withMessages(['value' => 'Un pourcentage ne dépasse pas 100.']);
        }
        $data['min_amount'] ??= 0;
        $data['per_user'] ??= 1;

        return $data;
    }
}
