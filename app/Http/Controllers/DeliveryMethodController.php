<?php

namespace App\Http\Controllers;

use App\Models\Backoffice\StaffAuditLog;
use App\Models\Courier;
use App\Models\DeliveryMethod;
use App\Support\AppContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Services de livraison : liste publique (commande) et gestion par PharmaConnect (back-office). */
class DeliveryMethodController extends Controller
{
    /** Client : les services actifs, du premier au dernier. */
    public function available(): JsonResponse
    {
        return response()->json(DeliveryMethod::where('active', true)->with('courier')->orderBy('position')->orderBy('price')->get()->map->publicRow()->values());
    }

    public function index(): JsonResponse
    {
        return response()->json([
            'methods' => DeliveryMethod::with('courier:id,name,kind')->orderBy('position')->orderBy('id')->get()->map(fn ($m) => [
                ...$m->toArray(), 'partner' => $m->courier?->name,
                'orders' => \App\Models\Order::where('delivery_method_id', $m->id)->count(),
            ]),
            'partners' => Courier::whereNull('shop_id')->where('active', true)->orderBy('name')->get(['id', 'name', 'kind']),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $m = DeliveryMethod::create($request->validate($this->rules()) + ['position' => (int) DeliveryMethod::max('position') + 1]);
        StaffAuditLog::record('delivery_method.created', $m, null, $m->only(['name', 'price', 'delay_label']), null, $m->name);

        return response()->json(['message' => "« {$m->name} » est proposé aux clients.", 'method' => $m], 201);
    }

    public function update(Request $request): JsonResponse
    {
        $m = DeliveryMethod::findOrFail((int) $request->route('method'));
        $old = $m->only(['name', 'price', 'delay_label', 'active']);
        $m->update($request->validate(collect($this->rules())->map(fn ($r) => ['sometimes', ...$r])->all() + ['position' => ['sometimes', 'integer', 'min:0', 'max:1000']]));
        StaffAuditLog::record('delivery_method.updated', $m, $old, $m->only(['name', 'price', 'delay_label', 'active']), null, $m->name);

        return response()->json(['message' => 'Service de livraison mis à jour.', 'method' => $m]);
    }

    /** Supprimer : seulement s'il n'a jamais servi (sinon le désactiver, pour l'historique des commandes). */
    public function destroy(Request $request): JsonResponse
    {
        $m = DeliveryMethod::findOrFail((int) $request->route('method'));
        abort_if(\App\Models\Order::where('delivery_method_id', $m->id)->exists(), 422, "« {$m->name} » a déjà servi pour des commandes : désactivez-le plutôt.");
        if ($m->logo_path) {
            Storage::disk('public')->delete($m->logo_path);
        }
        StaffAuditLog::record('delivery_method.deleted', $m, $m->only(['name', 'price']), null, null, $m->name);
        $m->delete();

        return response()->json(['message' => "« {$m->name} » est supprimé."]);
    }

    /** Logo (PNG, JPEG ou WebP ; le SVG est refusé : il peut contenir du code). */
    public function logo(Request $request): JsonResponse
    {
        $m = DeliveryMethod::findOrFail((int) $request->route('method'));
        $request->validate(['logo' => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:1024', 'dimensions:min_width=32,min_height=32,max_width=2000,max_height=2000']]);
        $old = $m->logo_path;
        $m->update(['logo_path' => $request->file('logo')->store(AppContext::storageDir('delivery-logos'), 'public')]);
        if ($old) {
            Storage::disk('public')->delete($old);
        }

        return response()->json(['message' => 'Logo enregistré.', 'method' => $m->fresh()]);
    }

    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'price' => ['required', 'integer', 'min:0', 'max:100000'],
            'delay_label' => ['nullable', 'string', 'max:60'],
            'kind' => ['nullable', Rule::in(array_keys(DeliveryMethod::KINDS))],
            'courier_id' => ['nullable', 'integer', Rule::exists(Courier::class, 'id')->whereNull('shop_id')],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
