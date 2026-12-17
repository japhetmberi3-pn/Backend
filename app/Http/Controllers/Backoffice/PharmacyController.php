<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Backoffice\Concerns\ShopDetails;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Backoffice\StaffPharmacy;
use App\Models\Backoffice\StaffUser;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shop;
use App\Services\Crm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Gestion des pharmacies (§5) : liste, dossier, validation des inscriptions,
 * suspension / réactivation, modification des informations administratives.
 */
class PharmacyController extends Controller
{
    use ShopDetails;

    public const VERIFICATION = ['pending', 'verified', 'rejected', 'documents_requested'];

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'verification' => ['nullable', Rule::in(self::VERIFICATION)],
            'account' => ['nullable', Rule::in(['active', 'suspended'])],
            'certified' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $like = '%' . addcslashes($v['q'] ?? '', '%_\\') . '%';

        $page = Shop::with('user')->withCount('products')
            ->when($v['q'] ?? null, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('description', 'like', $like)
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like))))
            ->when($v['verification'] ?? null, fn ($q, $s) => $q->where('verification_status', $s))
            ->when($v['account'] ?? null, fn ($q, $s) => $q->where('account_status', $s))
            ->when(isset($v['certified']), fn ($q) => $v['certified'] ? $q->whereNotNull('certified_at') : $q->whereNull('certified_at'))
            ->latest()
            ->paginate($v['per_page'] ?? 20);

        return response()->json([
            ...$page->toArray(),
            'data' => collect($page->items())->map(fn ($s) => $this->shopRow($s)),
            'counts' => Shop::selectRaw('verification_status, COUNT(*) as n')->groupBy('verification_status')->pluck('n', 'verification_status'),
        ]);
    }

    /** Dossier complet d'une pharmacie (§5.2). */
    public function show(Shop $shop): JsonResponse
    {
        $shop->load('user')->loadCount('products');

        $orderIds = Order::whereHas('items.product', fn ($p) => $p->where('shop_id', $shop->id))->pluck('id');
        $orders = Order::with('user:id,name,email')->whereIn('id', $orderIds)->latest()->limit(20)->get()
            ->map(fn ($o) => [
                'id' => $o->id,
                'tracking_number' => $o->tracking_number,
                'client' => $o->user?->name,
                'order_type' => $o->order_type,
                'status' => $o->status,
                'payment_status' => $o->payment_status,
                'total' => (float) $o->items()->whereHas('product', fn ($p) => $p->where('shop_id', $shop->id))->sum(DB::raw('price * quantity')),
                'created_at' => $o->created_at,
            ]);

        $products = Product::where('shop_id', $shop->id)->orderBy('name')->limit(200)
            ->get(['id', 'name', 'price', 'stock', 'archived_at', 'updated_at', 'image', 'prescription_required']);

        return response()->json([
            'pharmacy' => $this->shopRow($shop),
            'certification' => [
                'certified_at' => $shop->certified_at,
                'products_on_sale' => \App\Services\PharmacyCertification::productCount($shop->id),
                'threshold' => \App\Services\PharmacyCertification::threshold(),
            ],
            'stats' => [
                'products' => $shop->products_count,
                'out_of_stock' => $products->where('stock', '<=', 0)->count(),
                'low_stock' => $products->whereBetween('stock', [1, \App\Models\StockReport::lowStock()])->count(),
                'orders' => $orderIds->count(),
                'reservations' => Order::whereIn('id', $orderIds)->where('order_type', 'purchase')->count(),
                'revenue' => (float) DB::table('order_items')->join('products', 'products.id', '=', 'order_items.product_id')
                    ->join('orders', 'orders.id', '=', 'order_items.order_id')
                    ->where('products.shop_id', $shop->id)->where('orders.status', 'delivered')
                    ->sum(DB::raw('order_items.price * order_items.quantity')),
            ],
            'products' => $products,
            'orders' => $orders,
            'history' => $this->history($shop),
            // Équipe de l'officine dans le back-office (titulaire, employés).
            'team' => StaffPharmacy::with(['staff', 'role'])->where('shop_id', $shop->id)->get()->map(fn ($m) => [
                'id' => $m->id, 'name' => $m->staff->name, 'email' => $m->staff->email,
                'role' => $m->role->only(['slug', 'name']), 'active' => $m->active && $m->staff->active, 'last_login_at' => $m->staff->last_login_at,
            ])->values(),
        ]);
    }

    /** Valider, refuser (motif) ou demander des documents complémentaires (§5.3). */
    public function verify(Request $request, Shop $shop): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['verified', 'rejected', 'documents_requested'])],
            'note' => ['required_unless:decision,verified', 'nullable', 'string', 'max:2000'],
        ], ['note.required_unless' => 'Indiquez le motif ou les documents demandés.']);

        $old = $shop->only(['verification_status', 'verification_note']);
        $shop->forceFill([
            'verification_status' => $data['decision'],
            'verification_note' => $data['note'] ?? null,
            'verified_at' => $data['decision'] === 'verified' ? now() : null,
            'verified_by' => $request->user()->name,
        ])->save();

        StaffAuditLog::record('pharmacy.' . $data['decision'], $shop, $old, $shop->only(['verification_status', 'verification_note']), $data['note'] ?? null);

        return response()->json(['message' => match ($data['decision']) {
            'verified' => 'Inscription validée.',
            'rejected' => 'Inscription refusée.',
            default => 'Documents complémentaires demandés.',
        }, 'pharmacy' => $this->shopRow($shop->load('user'))]);
    }

    /** Suspendre (motif obligatoire) : ses produits disparaissent du site. */
    public function suspend(Request $request, Shop $shop): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:2000']]);
        abort_if($shop->account_status === 'suspended', 422, 'Cette pharmacie est déjà suspendue.');

        $shop->forceFill(['account_status' => 'suspended', 'suspension_reason' => $data['reason']])->save();
        StaffAuditLog::record('pharmacy.suspended', $shop, ['account_status' => 'active'], ['account_status' => 'suspended'], $data['reason']);
        Crm::safely(fn () => Crm::shopStatusChanged($shop, $data['reason'], $request->user()));

        return response()->json(['message' => 'Pharmacie suspendue.', 'pharmacy' => $this->shopRow($shop->load('user'))]);
    }

    public function reactivate(Request $request, Shop $shop): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000']]);
        abort_if($shop->account_status === 'active', 422, 'Cette pharmacie est déjà active.');

        $shop->forceFill(['account_status' => 'active', 'suspension_reason' => null])->save();
        StaffAuditLog::record('pharmacy.reactivated', $shop, ['account_status' => 'suspended'], ['account_status' => 'active'], $data['reason']);
        Crm::safely(fn () => Crm::shopStatusChanged($shop, $data['reason'], $request->user()));

        return response()->json(['message' => 'Pharmacie réactivée.', 'pharmacy' => $this->shopRow($shop->load('user'))]);
    }

    /** Informations administratives autorisées : nom et fiche (adresse, téléphone, horaires). */
    public function update(Request $request, Shop $shop): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $changes = collect($data)->only(['name', 'description'])->all();
        $old = $shop->only(array_keys($changes));
        $shop->update($changes);
        StaffAuditLog::record('pharmacy.updated', $shop, $old, $changes, $data['reason']);

        return response()->json(['message' => 'Informations mises à jour.', 'pharmacy' => $this->shopRow($shop->load('user'))]);
    }

    /**
     * Inscrire une pharmacie (seul moyen sur PharmaConnect) : crée le compte du pharmacien
     * responsable sur le site et sa pharmacie, déjà vérifiée par MUZAYA.
     * Le mot de passe provisoire est renvoyé UNE seule fois, pour être transmis au pharmacien.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'address' => ['required', 'string', 'max:200'],
            'neighborhood' => ['nullable', 'string', 'max:100'],
            'city' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^[0-9 +().-]{6,30}$/'],
            'hours' => ['nullable', 'string', 'max:120'],
            'about' => ['nullable', 'string', 'max:2000'],
            'owner_name' => ['required', 'string', 'min:2', 'max:255'],
            'owner_email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['nullable', Password::min(10)->letters()->numbers()],
            // Prospect du CRM à l'origine de l'inscription.
            'crm_account_id' => ['nullable', 'integer'],
        ], [
            'owner_email.unique' => 'Un compte existe déjà avec cette adresse e-mail sur le site.',
            'phone.regex' => 'Numéro de téléphone invalide.',
        ]);

        $password = $data['password'] ?? self::temporaryPassword();
        $address = implode(', ', array_filter([trim($data['address']), trim($data['neighborhood'] ?? ''), trim($data['city'])]));
        $description = implode("\n", array_filter([
            'Adresse : ' . $address,
            'Téléphone : ' . trim($data['phone']),
            !empty($data['hours']) ? 'Horaires : ' . trim($data['hours']) : null,
            !empty($data['about']) ? trim($data['about']) : null,
        ]));

        $shop = DB::transaction(function () use ($data, $password, $description, $request) {
            $owner = \App\Models\User::create([
                'name' => $data['owner_name'],
                'email' => Str::lower($data['owner_email']),
                'password' => \Illuminate\Support\Facades\Hash::make($password),
                'role' => 'vendeur',
            ]);
            $shop = Shop::create(['user_id' => $owner->id, 'name' => $data['name'], 'description' => $description]);
            $shop->forceFill(['verification_status' => 'verified', 'verified_at' => now(), 'verified_by' => $request->user()->name])->save();

            return $shop;
        });

        StaffAuditLog::record('pharmacy.created', $shop, null, ['pharmacie' => $shop->name, 'responsable' => $data['owner_name'] . ' <' . Str::lower($data['owner_email']) . '>']);
        Crm::safely(fn () => Crm::linkShop($shop->load('user'), $data['crm_account_id'] ?? null, $request->user()));

        return response()->json([
            'message' => 'Pharmacie inscrite. Transmettez ses identifiants au pharmacien.',
            'pharmacy' => $this->shopRow($shop->load('user')),
            'credentials' => ['email' => Str::lower($data['owner_email']), 'password' => $password],
        ], 201);
    }

    /** Mot de passe provisoire lisible (sans 0/O ni 1/l/I), avec lettres et chiffres. */
    public static function temporaryPassword(): string
    {
        $letters = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ';
        $digits = '23456789';
        $chars = $letters . $digits;
        $out = $letters[random_int(0, strlen($letters) - 1)] . $digits[random_int(0, strlen($digits) - 1)];
        for ($i = 0; $i < 10; $i++) {
            $out .= $chars[random_int(0, strlen($chars) - 1)];
        }

        // Mélange avec random_int (str_shuffle n'est pas cryptographique).
        $chars = str_split($out);
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    /** Position sur la carte (plan d'accès, itinéraire, « Autour de moi »). */
    public function location(Request $request, Shop $shop): JsonResponse
    {
        $data = $request->validate([
            'latitude' => ['present', 'nullable', 'required_with:longitude', 'numeric', 'between:-5.2,3.9'],
            'longitude' => ['present', 'nullable', 'required_with:latitude', 'numeric', 'between:11,18.7'],
            'reason' => ['nullable', 'string', 'max:500'],
        ], [
            'latitude.between' => 'La position doit se trouver en République du Congo.',
            'longitude.between' => 'La position doit se trouver en République du Congo.',
        ]);

        $old = $shop->only(['latitude', 'longitude']);
        $shop->forceFill(['latitude' => $data['latitude'], 'longitude' => $data['longitude']])->save();
        StaffAuditLog::record('pharmacy.location', $shop, $old, $shop->only(['latitude', 'longitude']), $data['reason'] ?? null);

        return response()->json(['message' => $data['latitude'] === null ? 'Position retirée.' : 'Position enregistrée.', 'pharmacy' => $this->shopRow($shop->load('user'))]);
    }

    /**
     * Nommer le pharmacien titulaire (§3.3) : crée son compte du back-office, ou rattache un compte
     * existant ; il gère ensuite lui-même ses employés dans l'espace de son officine.
     */
    public function appointOwner(Request $request, Shop $shop): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['nullable', Password::min(10)->letters()->numbers()],
        ]);
        $role = Role::where('slug', Role::TITULAIRE)->firstOrFail();
        $email = Str::lower($data['email']);
        $staff = StaffUser::where('email', $email)->first();

        if ($staff?->isSuperAdmin()) {
            return response()->json(['message' => 'Ce compte est celui d’un super administrateur.'], 422);
        }
        if (!$staff && empty($data['password'])) {
            return response()->json(['message' => 'Indiquez un mot de passe provisoire.', 'errors' => ['password' => ['Indiquez un mot de passe provisoire.']]], 422);
        }
        $staff ??= StaffUser::create(['name' => $data['name'], 'email' => $email, 'password' => $data['password'], 'role_id' => null, 'active' => true]);
        StaffPharmacy::updateOrCreate(['staff_user_id' => $staff->id, 'shop_id' => $shop->id], ['role_id' => $role->id, 'active' => true]);
        StaffAuditLog::record('pharmacy.owner_appointed', $shop, null, ['titulaire' => $staff->name . ' <' . $staff->email . '>']);

        return response()->json(['message' => $staff->wasRecentlyCreated ? 'Compte du titulaire créé.' : 'Compte existant nommé titulaire.'], 201);
    }

    private function history(Shop $shop): array
    {
        $platform = AuditLog::where('auditable_type', 'Shop')->where('auditable_id', $shop->id)->latest('created_at')->limit(30)->get()
            ->map(fn ($a) => ['source' => 'plateforme', 'at' => $a->created_at, 'actor' => $a->actor_name, 'action' => $a->event, 'old' => $a->old_values, 'new' => $a->new_values, 'reason' => null]);
        $backoffice = StaffAuditLog::where('target_type', 'Shop')->where('target_id', $shop->id)->latest('created_at')->limit(30)->get()
            ->map(fn ($a) => ['source' => 'back-office', 'at' => $a->created_at, 'actor' => $a->actor_name, 'action' => $a->action, 'old' => $a->old_values, 'new' => $a->new_values, 'reason' => $a->reason]);

        return $platform->concat($backoffice)->sortByDesc('at')->values()->all();
    }
}
