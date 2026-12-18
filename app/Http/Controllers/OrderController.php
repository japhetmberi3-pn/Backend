<?php

namespace App\Http\Controllers;

use App\Models\Cart;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\User;
use App\Notifications\ProductPurchasedNotification;
use App\Services\OrderMailer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    /**
     * Afficher les commandes selon le rôle de l'utilisateur connecté.
     *
     * Client  : ses propres commandes
     * Admin   : toutes les commandes
     * Vendeur : commandes contenant ses produits
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $query = Order::with([
            'user:id,name,email,role,profile_photo',
            'items.product.user:id,name,email,role,profile_photo',
            'items.product.shop',
        ])->latest();
        // État de l'ordonnance (sans le fichier) pour les listes de la pharmacie et du client.
        if (\Illuminate\Support\Facades\Schema::hasTable('order_prescriptions')) {
            $query->with('prescription:id,order_id,status');
        }

        // CLIENT
        if ($user->role === 'client') {
            $query->where('user_id', $user->id)->visibleToClient();
        }

        // VENDEUR
        elseif (
            $user->role === 'vendeur' ||
            $user->role === 'seller'
        ) {
            $query->whereHas('items.product', function ($productQuery) use ($user) {
                $productQuery->where('user_id', $user->id);
            });

            // Le vendeur ne voit que ses propres articles,
            // pas ceux des autres vendeurs de la même commande.
            $query->with([
                'items' => $this->onlySellerItems($user->id),
            ]);
        }

        // ADMIN
        elseif ($user->role === 'admin') {
            // L'admin voit toutes les commandes.
        }

        // Rôle inconnu
        else {
            return response()->json([
                'message' => 'Rôle utilisateur non autorisé.',
            ], 403);
        }

        return response()->json(
            $query->get()
        );
    }

    /**
     * Afficher une commande spécifique.
     */
    public function show(Request $request, Order $order)
    {
        if (!$this->canView($request->user(), $order)) {
            return response()->json([
                'message' => 'Vous n’êtes pas autorisé à voir cette commande.',
            ], 403);
        }

        $order->load($this->relationsFor($request->user()));
        // Ordonnance : état seulement (le fichier se lit par /orders/{id}/prescription).
        $order->setAttribute('awaiting_payment', $order->awaitingPayment());
        $order->setAttribute('prescription_info', \Illuminate\Support\Facades\Schema::hasTable('order_prescriptions') ? $order->prescription()->first()?->summary() : null);

        // Livraison : le client voit son code de remise et son livreur (nom, téléphone).
        if ($order->user_id === $request->user()->id && $order->order_type === 'delivery') {
            $order->makeVisible('delivery_code');
            $order->setAttribute('courier', $order->courier_id
                ? \App\Models\Courier::query()->select(['id', 'name', 'phone', 'vehicle'])->find($order->courier_id)
                : null);
        }

        return response()->json($order);
    }

    /**
     * Reçu PDF de la commande (mPDF). Même contrôle d'accès que show() :
     * le client, la pharmacie concernée (ses articles seulement) ou l'admin.
     * ?download=1 force le téléchargement, sinon le PDF s'affiche dans le navigateur.
     */
    public function receipt(Request $request, Order $order)
    {
        if (!$this->canView($request->user(), $order)) {
            return response()->json([
                'message' => 'Vous n’êtes pas autorisé à voir cette commande.',
            ], 403);
        }

        return $this->pdfResponse($order->load($this->relationsFor($request->user())), $request->boolean('download'));
    }

    /**
     * Aperçu du modèle de reçu (HTML du même gabarit que le PDF), montré avant l'impression.
     */
    public function receiptPreview(Request $request, Order $order)
    {
        if (!$this->canView($request->user(), $order)) {
            return response()->json([
                'message' => 'Vous n’êtes pas autorisé à voir cette commande.',
            ], 403);
        }

        $order->load($this->relationsFor($request->user()));

        return response()->json([
            'tracking_number' => $order->tracking_number,
            'html' => app(\App\Services\OrderReceiptPdf::class)->previewHtml($order),
        ]);
    }

    /**
     * Lien signé, valable 5 minutes, vers le PDF du reçu : le front l'ouvre dans un
     * nouvel onglet (lecteur PDF du navigateur), comme les impressions d'Eduverse.
     */
    public function receiptLink(Request $request, Order $order)
    {
        if (!$this->canView($request->user(), $order)) {
            return response()->json([
                'message' => 'Vous n’êtes pas autorisé à voir cette commande.',
            ], 403);
        }

        $params = ['order' => $order->id, 'u' => $request->user()->id];
        if (\App\Support\AppContext::isPharma()) {
            $params['app'] = \App\Support\AppContext::PHARMA;
        }
        if ($request->boolean('download')) {
            $params['download'] = 1;
        }

        return response()->json([
            'url' => \Illuminate\Support\Facades\URL::temporarySignedRoute('orders.receipt.signed', now()->addMinutes(5), $params),
        ]);
    }

    /**
     * PDF du reçu via le lien signé. Les droits de l'utilisateur sont revérifiés.
     */
    public function signedReceipt(Request $request, Order $order)
    {
        $user = \App\Models\User::find($request->query('u'));

        if (!$user || !$this->canView($user, $order)) {
            abort(403, 'Vous n’êtes pas autorisé à voir cette commande.');
        }

        return $this->pdfResponse($order->load($this->relationsFor($user)), $request->boolean('download'));
    }

    private function pdfResponse(Order $order, bool $download)
    {
        $pdf = app(\App\Services\OrderReceiptPdf::class)->render($order);
        $name = 'recu-' . ($order->tracking_number ?? $order->id) . '.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($download ? 'attachment' : 'inline') . '; filename="' . $name . '"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Le client voit ses commandes, l'admin toutes, le vendeur celles
     * qui contiennent au moins un de ses produits.
     */
    public function canView($user, Order $order): bool
    {
        if ($user->role === 'client') {
            // Après 30 jours, une commande terminée sort de l'historique du client (PharmaConnect).
            return $order->user_id === $user->id && $order->visibleToClient();
        }

        if ($user->role === 'admin') {
            return true;
        }

        if ($user->role === 'vendeur' || $user->role === 'seller') {
            return $order->items()
                ->whereHas('product', function ($productQuery) use ($user) {
                    $productQuery->where('user_id', $user->id);
                })
                ->exists();
        }

        return false;
    }

    private function relationsFor($user): array
    {
        $relations = [
            'user:id,name,email,role,profile_photo',
            'items.product.user:id,name,email,role,profile_photo',
            'items.product.shop',
        ];

        // Le vendeur ne voit que ses propres articles.
        if ($user->role === 'vendeur' || $user->role === 'seller') {
            $relations['items'] = $this->onlySellerItems($user->id);
        }

        return $relations;
    }

    /**
     * Restreint les articles d'une commande
     * à ceux d'un vendeur donné.
     */
    private function onlySellerItems(int $sellerId): \Closure
    {
        return function ($itemsQuery) use ($sellerId) {
            $itemsQuery->whereHas(
                'product',
                function ($productQuery) use ($sellerId) {
                    $productQuery->where('user_id', $sellerId);
                }
            );
        };
    }

    /**
     * Créer une commande.
     *
     * purchase = achat immédiat, sans livraison
     * delivery = commande avec livraison
     */
    /**
     * Envoie les e-mails de commande (immédiatement).
     *
     * Une erreur d'envoi ne fait jamais échouer la commande :
     * le mail est mis en attente puis renvoyé automatiquement.
     */
    /** Nouvelle commande à traiter : e-mails, pharmacies, livraison. */
    public function announce(Order $order): void
    {
        $this->sendOrderEmails($order);
        $this->notifySellers($order);
        rescue(fn () => \App\Services\Deliveries::placed($order), report: true);
    }

    /** Chaque pharmacien concerné est prévenu de la nouvelle commande (cloche + appareil). */
    private function notifySellers(Order $order): void
    {
        rescue(function () use ($order) {
            $order->loadMissing(['user', 'items.product.user']);
            $order->items
                ->groupBy(fn ($item) => $item->product?->user?->id)
                ->each(function ($items) use ($order) {
                    $seller = $items->first()->product?->user;
                    if ($seller && in_array($seller->role, ['vendeur', 'seller'], true)) {
                        $seller->notify(new \App\Notifications\NewOrderNotification($order, $items->count(), $order->user?->name ?? 'un client'));
                        // Équipe de l'officine dans le back-office (PharmaConnect).
                        $shopId = \App\Support\AppContext::isPharma() ? $seller->shop?->id : null;
                        if ($shopId) {
                            \App\Services\StaffNotifier::toPharmacy($shopId, 'officine.orders.view', 'orders', "Nouvelle commande #{$order->id}", ($order->user?->name ?? 'Un client') . ' · ' . $items->count() . ' produit' . ($items->count() > 1 ? 's' : ''), "/admin/officine/{$shopId}/orders");
                        }
                    }
                });
        }, report: true);
    }

    private function sendOrderEmails(Order $order): void
    {
        try {
            $order->loadMissing([
                'user',
                'items.product.user',
            ]);

            $recipients = collect();

            // Client
            if ($order->user?->email) {
                $recipients->push([$order->user, 'client']);
            }

            // Administrateurs
            User::where('role', 'admin')
                ->whereNotNull('email')
                ->get()
                ->each(fn ($admin) => $recipients->push([$admin, 'admin']));

            // Vendeurs dont un produit est dans la commande
            $order->items
                ->map(fn ($item) => $item->product?->user)
                ->filter(fn ($seller) => $seller && $seller->role === 'vendeur' && $seller->email)
                ->unique('id')
                ->each(fn ($seller) => $recipients->push([$seller, 'vendeur']));

            // Un même utilisateur ne reçoit qu'un seul mail
            $recipients
                ->unique(fn ($entry) => $entry[0]->id)
                ->each(function ($entry) use ($order) {
                    [$user, $audience] = $entry;

                    // Un échec est conservé (pending_emails) et renvoyé plus tard.
                    app(OrderMailer::class)->send($order, $user, $audience);
                });
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Service de livraison : celui choisi (s'il est actif), sinon le premier proposé. */
    private function deliveryMethod(?int $id): ?\App\Models\DeliveryMethod
    {
        if (!\App\Support\AppContext::isPharma() || !\Illuminate\Support\Facades\Schema::connection((new Order)->getConnectionName() ?? config('database.default'))->hasTable('delivery_methods')) {
            return null;
        }
        $active = \App\Models\DeliveryMethod::where('active', true);
        if ($id !== null) {
            $m = (clone $active)->find($id);
            if (!$m) {
                throw \Illuminate\Validation\ValidationException::withMessages(['delivery_method_id' => 'Ce service de livraison n’est plus proposé : choisissez-en un autre.']);
            }

            return $m;
        }

        return $active->orderBy('position')->orderBy('price')->first()
            ?? throw \Illuminate\Validation\ValidationException::withMessages(['order_type' => 'La livraison n’est pas encore disponible : choisissez le retrait en pharmacie.']);
    }

    public function store(Request $request)
    {
        // Règles de la plateforme (module Paramètres du back-office).
        abort_if(\App\Services\Settings::bool('maintenance_mode'), 503, 'La plateforme est en maintenance : les commandes reprendront très bientôt.');
        if ($request->input('order_type') === 'delivery' && !\App\Services\Settings::bool('delivery_enabled')) {
            return response()->json(['message' => 'La livraison n’est pas proposée pour le moment : choisissez le retrait en pharmacie.', 'errors' => ['order_type' => ['Livraison indisponible.']]], 422);
        }

        $validated = $request->validate([
            // =========================================================
            // PRODUITS
            // =========================================================
            'items' => [
                'required',
                'array',
                'min:1',
            ],

            'items.*.product_id' => [
                'required',
                'integer',
                'exists:products,id',
            ],

            'items.*.quantity' => [
                'required',
                'integer',
                'min:1',
                'max:' . (int) \App\Services\Settings::get('max_quantity_per_item'),
            ],

            // =========================================================
            // TYPE DE COMMANDE
            // =========================================================
            'order_type' => [
                'required',
                'in:purchase,delivery',
            ],

            // =========================================================
            // MODE DE PAIEMENT
            // Facultatif : à défaut, le premier mode activé.
            // =========================================================
            'payment_method' => [
                'nullable',
                'string',
                Rule::exists('payment_methods', 'code')
                    ->where('enabled', true),
            ],

            // =========================================================
            // DESTINATAIRE
            // Obligatoire uniquement pour delivery
            // =========================================================
            'recipient_name' => [
                'required_if:order_type,delivery',
                'nullable',
                'string',
                'max:255',
            ],

            'phone' => [
                'required_if:order_type,delivery',
                'nullable',
                'string',
                'max:30',
            ],

            // =========================================================
            // ADRESSE
            // Obligatoire uniquement pour delivery
            // =========================================================
            'city' => [
                'required_if:order_type,delivery',
                'nullable',
                'string',
                'max:255',
            ],

            'neighborhood' => [
                'required_if:order_type,delivery',
                'nullable',
                'string',
                'max:255',
            ],

            'address' => [
                'required_if:order_type,delivery',
                'nullable',
                'string',
                'max:1000',
            ],

            'address_details' => [
                'nullable',
                'string',
                'max:1000',
            ],

            // =========================================================
            // POSITION GPS
            // Obligatoire uniquement pour delivery
            // =========================================================
            // Position GPS facultative (l'adresse reste obligatoire)
            'latitude' => [
                'nullable',
                'numeric',
                'between:-90,90',
                'required_with:longitude',
            ],

            // Position GPS facultative (l'adresse reste obligatoire)
            'longitude' => [
                'nullable',
                'numeric',
                'between:-180,180',
                'required_with:latitude',
            ],

            // =========================================================
            // INFORMATIONS LIVRAISON
            // =========================================================
            'delivery_note' => [
                'nullable',
                'string',
                'max:2000',
            ],

            // Service de livraison choisi par le client (PharmaConnect)
            'delivery_method_id' => ['nullable', 'integer'],

            // Code promo (facultatif), vérifié sur les articles de la commande.
            'promo_code' => ['nullable', 'string', 'max:40'],

            'delivery_date' => [
                'required_if:order_type,delivery',
                'nullable',
                'date',
                'after_or_equal:today',
            ],

            // Heure au format HH:MM (colonne TIME en base)
            'delivery_time' => [
                'required_if:order_type,delivery',
                'nullable',
                'date_format:H:i,H:i:s',
            ],
        ]);

        $items = $validated['items'];
        $client = $request->user();

        // Montant minimum d'une commande (prix actuels des produits).
        $minimum = (int) \App\Services\Settings::get('min_order_amount');
        if ($minimum > 0) {
            $prices = \App\Models\Product::whereIn('id', collect($items)->pluck('product_id'))->pluck('price', 'id');
            $amount = collect($items)->sum(fn ($i) => (float) ($prices[$i['product_id']] ?? 0) * (int) $i['quantity']);
            if ($amount < $minimum) {
                return response()->json(['message' => 'Montant minimum d’une commande : ' . number_format($minimum, 0, ',', ' ') . ' FCFA.'], 422);
            }
        }

        $paymentMethod = $validated['payment_method']
            ?? PaymentMethod::enabled()->value('code');

        if (!$paymentMethod) {
            return response()->json([
                'message' => 'Aucun mode de paiement n’est disponible pour le moment.',
            ], 422);
        }
        if ($paymentMethod === 'mobile_money' && !\App\Services\Payments\MobileMoney::configured()) {
            return response()->json(['message' => 'Le paiement Mobile Money n’est pas disponible pour le moment : choisissez un autre mode.'], 422);
        }

        // Service de livraison choisi (vérifié avant tout enregistrement).
        $deliveryMethod = $validated['order_type'] === 'delivery' ? $this->deliveryMethod($validated['delivery_method_id'] ?? null) : null;

        try {
            $order = DB::transaction(function () use (
                $items,
                $validated,
                $client,
                $paymentMethod,
                $deliveryMethod
            ) {
                // =====================================================
                // CRÉER LA COMMANDE
                // =====================================================
                $order = new Order([
                    'user_id' => $client->id,
                    'status' => 'pending',

                    // Type :
                    // purchase = achat immédiat
                    // delivery = livraison
                    'order_type' => $validated['order_type'],

                    // Paiement : encaissé plus tard (à la livraison)
                    'payment_method' => $paymentMethod,
                    'payment_status' => 'pending',

                    // Informations du destinataire
                    'recipient_name' => $validated['recipient_name'] ?? null,
                    'phone' => $validated['phone'] ?? null,

                    // Adresse
                    'city' => $validated['city'] ?? null,
                    'neighborhood' => $validated['neighborhood'] ?? null,
                    'address' => $validated['address'] ?? null,
                    'address_details' => $validated['address_details'] ?? null,

                    // GPS
                    'latitude' => $validated['latitude'] ?? null,
                    'longitude' => $validated['longitude'] ?? null,

                    // Informations complémentaires
                    'delivery_note' => $validated['delivery_note'] ?? null,

                    // Livraison
                    'delivery_date' => $validated['delivery_date'] ?? null,
                    'delivery_time' => $validated['delivery_time'] ?? null,
                ]);
                // Service de livraison choisi : son prix devient les frais de livraison.
                if ($deliveryMethod) {
                    $order->forceFill(['delivery_method_id' => $deliveryMethod->id, 'delivery_method_name' => $deliveryMethod->name, 'delivery_fee' => $deliveryMethod->price]);
                }
                $order->save();

                // =====================================================
                // RÉCUPÉRER LE PANIER DU CLIENT
                // =====================================================
                $cart = Cart::where(
                    'user_id',
                    $client->id
                )->first();

                // =====================================================
                // TRAITER CHAQUE PRODUIT
                // =====================================================
                foreach ($items as $itemData) {
                    // Verrouiller le produit pendant la transaction
                    // Produit archivé ou pharmacie suspendue : plus commandable,
                    // même par un appel direct à l'API.
                    $product = Product::publiclyVisible()
                        ->lockForUpdate()
                        ->find($itemData['product_id']);

                    if (!$product) {
                        abort(
                            422,
                            'Ce produit n’est plus disponible à la vente.'
                        );
                    }

                    $quantity = $itemData['quantity'];

                    // =================================================
                    // VÉRIFIER LE STOCK
                    // =================================================
                    if ($product->stock < $quantity) {
                        abort(
                            422,
                            'Stock insuffisant pour le produit "' .
                            $product->name .
                            '". Stock disponible : ' .
                            $product->stock .
                            '.'
                        );
                    }

                    // =================================================
                    // AJOUTER LE PRODUIT À LA COMMANDE
                    // =================================================
                    $order->items()->create([
                        'product_id' => $product->id,
                        'quantity' => $quantity,
                        'price' => $product->price,
                    ]);

                    // =================================================
                    // DIMINUER LE STOCK
                    // =================================================
                    $product->decrement(
                        'stock',
                        $quantity
                    );

                    // =================================================
                    // METTRE À JOUR LE PANIER
                    // =================================================
                    if ($cart) {
                        $cartItem = $cart->items()
                            ->where(
                                'product_id',
                                $product->id
                            )
                            ->first();

                        if ($cartItem) {
                            if ($quantity >= $cartItem->quantity) {
                                $cartItem->delete();
                            } else {
                                $cartItem->decrement(
                                    'quantity',
                                    $quantity
                                );
                            }
                        }
                    }

                    // =================================================
                    // NOTIFICATION DU CLIENT
                    // =================================================
                    $client->notify(
                        new ProductPurchasedNotification(
                            $product->id,
                            $product->name,
                            $quantity,
                            $client->name
                        )
                    );

                    // =================================================
                    // NOTIFICATION DE L'ADMIN
                    // =================================================
                    $admin = User::where(
                        'role',
                        'admin'
                    )->first();

                    if ($admin) {
                        $admin->notify(
                            new ProductPurchasedNotification(
                                $product->id,
                                $product->name,
                                $quantity,
                                $client->name
                            )
                        );
                    }
                }

                // Code promo : vérifié sur les articles enregistrés (prix du jour), ligne verrouillée.
                if (filled($validated['promo_code'] ?? null)) {
                    $subtotal = (float) $order->items()->sum(DB::raw('price * quantity'));
                    $shopId = Product::whereIn('id', collect($items)->pluck('product_id'))->value('shop_id');
                    [$promo, $discount] = \App\Models\PromoCode::check($validated['promo_code'], $client, $subtotal, $shopId, lock: true, exceptOrder: $order->id);
                    $order->forceFill(['promo_code_id' => $promo->id, 'promo_code' => $promo->code, 'discount' => $discount])->saveQuietly();
                }

                return $order;
            });

            // =========================================================
            // E-MAILS (client, admin, vendeurs concernés)
            // =========================================================
            // Mobile Money : la pharmacie n'est prévenue qu'une fois le paiement reçu (MobileMoney::settle).
            if (!$order->awaitingPayment()) {
                $this->announce($order);
            }
            rescue(fn () => UserHistoryController::orderPlaced($order), report: true);

            // =========================================================
            // RÉPONSE
            // =========================================================
            return response()->json([
                'message' => 'Commande créée avec succès.',

                'order' => $order->load([
                    'user:id,name,email,role,profile_photo',
                    'items.product.user:id,name,email,role,profile_photo',
                    'items.product.shop',
                ]),
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {

            // Erreur métier 422 (déclenchée par abort(422, ...))
            if (
                $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface &&
                $e->getStatusCode() === 422
            ) {
                return response()->json([
                    'message' => $e->getMessage(),
                ], 422);
            }

            // Erreur serveur : détail dans les logs,
            // jamais dans la réponse (requêtes SQL, chemins...).
            report($e);

            return response()->json([
                'message' => 'Une erreur est survenue lors de la création de la commande.',
            ], 500);
        }
    }

    /**
     * Modifier le statut d'une commande.
     *
     * Admin   : peut modifier toutes les commandes.
     * Vendeur : peut modifier les commandes contenant ses produits.
     * Client  : interdit.
     */
    public function updateStatus(Request $request, Order $order)
    {
        $user = $request->user();

        // Le client ne peut pas modifier le statut.
        if ($user->role === 'client') {
            return response()->json([
                'message' => 'Vous n’êtes pas autorisé à modifier le statut d’une commande.',
            ], 403);
        }

        // Vérifier le rôle.
        if (
            $user->role !== 'admin' &&
            $user->role !== 'vendeur' &&
            $user->role !== 'seller'
        ) {
            return response()->json([
                'message' => 'Rôle utilisateur non autorisé.',
            ], 403);
        }

        // Le vendeur ne peut modifier que les commandes
        // contenant ses propres produits.
        if (
            $user->role === 'vendeur' ||
            $user->role === 'seller'
        ) {
            $hasOwnProduct = $order->items()
                ->whereHas('product', function ($productQuery) use ($user) {
                    $productQuery->where('user_id', $user->id);
                })
                ->exists();

            if (!$hasOwnProduct) {
                return response()->json([
                    'message' => 'Vous n’êtes pas autorisé à modifier cette commande.',
                ], 403);
            }
        }

        $validated = $request->validate([
            'status' => [
                'required',
                'string',
                'in:pending,confirmed,preparing,shipped,delivered,cancelled',
            ],
        ]);

        $order->update([
            'status' => $validated['status'],
        ]);

        return response()->json([
            'message' => 'Statut de la commande mis à jour avec succès.',

            'order' => $order->load([
                'user:id,name,email,role,profile_photo',
                'items.product.user:id,name,email,role,profile_photo',
                'items.product.shop',
            ]),
        ]);
    }
}