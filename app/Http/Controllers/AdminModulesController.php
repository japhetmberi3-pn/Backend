<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Modules du back-office admin :
 * Commandes, Catalogue, Boutiques, Clients.
 */
class AdminModulesController extends Controller
{
    private const PER_PAGE = 15;

    /*
    |--------------------------------------------------------------------------
    | COMMANDES
    |--------------------------------------------------------------------------
    */

    public function orders(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', 'in:pending,confirmed,preparing,shipped,delivered,cancelled'],
            'payment_status' => ['nullable', 'in:pending,paid,refunded'],
            'payment_method' => ['nullable', 'string', 'max:50'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $query = Order::query()
            ->with([
                'user:id,name,email',
                'items:id,order_id,product_id,quantity,price',
                'items.product:id,name',
            ])
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))
            ->when($request->payment_status, fn ($q, $v) => $q->where('payment_status', $v))
            ->when($request->payment_method, fn ($q, $v) => $q->where('payment_method', $v))
            ->when($request->q, function (Builder $q, string $search) {
                $q->where(function (Builder $sub) use ($search) {
                    $id = ltrim($search, '#');

                    if (ctype_digit($id)) {
                        $sub->orWhere('id', (int) $id);
                    }

                    $sub->orWhere('recipient_name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhereHas('user', fn ($u) => $u
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%"));
                });
            })
            ->latest();

        $orders = $query->paginate(self::PER_PAGE);

        $orders->getCollection()->transform(function (Order $order) {
            $order->setAttribute(
                'total',
                (float) $order->items->sum(fn ($item) => $item->quantity * $item->price)
            );

            return $order;
        });

        return response()->json([
            // code => nom affiché ("cash_on_delivery" => "Paiement à la livraison")
            'methods' => PaymentMethod::pluck('name', 'code'),

            'counts' => [
                'all' => Order::count(),
                'pending' => Order::where('payment_status', 'pending')->count(),
                'paid' => Order::where('payment_status', 'paid')->count(),
                'refunded' => Order::where('payment_status', 'refunded')->count(),
            ],
            'orders' => $orders,
        ]);
    }

    /**
     * Marquer une commande comme payée / à encaisser / remboursée.
     */
    public function updateOrderPayment(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'payment_status' => ['required', 'in:pending,paid,refunded'],
        ]);

        $order->update([
            'payment_status' => $validated['payment_status'],
            'paid_at' => $validated['payment_status'] === 'paid'
                ? ($order->paid_at ?? now())
                : null,
        ]);

        return response()->json([
            'message' => 'Paiement de la commande mis à jour.',
            'order' => $order->only(['id', 'payment_status', 'paid_at']),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | CATALOGUE
    |--------------------------------------------------------------------------
    */

    public function products(Request $request): JsonResponse
    {
        $request->validate([
            'stock' => ['nullable', 'in:out,low'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $products = Product::query()
            ->with(['shop:id,name', 'user:id,name'])
            ->withSum('orderItems as sold', 'quantity')
            ->when($request->stock === 'out', fn ($q) => $q->where('stock', '<=', 0))
            ->when($request->stock === 'low', fn ($q) => $q->whereBetween('stock', [1, 5]))
            ->when($request->q, fn ($q, $search) => $q->where('name', 'like', "%{$search}%"))
            ->latest()
            ->paginate(self::PER_PAGE);

        return response()->json([
            'counts' => [
                'all' => Product::count(),
                'out' => Product::where('stock', '<=', 0)->count(),
                'low' => Product::whereBetween('stock', [1, 5])->count(),
            ],
            'products' => $products,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | BOUTIQUES
    |--------------------------------------------------------------------------
    */

    public function shops(Request $request): JsonResponse
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $shops = Shop::query()
            ->with('user:id,name,email')
            ->withCount('products')
            ->withSum('products as stock_total', 'stock')
            ->when($request->q, fn ($q, $search) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")))
            ->latest()
            ->paginate(self::PER_PAGE);

        return response()->json([
            'counts' => ['all' => Shop::count()],
            'shops' => $shops,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | CLIENTS / UTILISATEURS
    |--------------------------------------------------------------------------
    */

    public function users(Request $request): JsonResponse
    {
        $request->validate([
            'role' => ['nullable', 'in:client,vendeur,admin'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $users = User::query()
            ->select(['id', 'name', 'email', 'role', 'profile_photo', 'last_seen_at', 'created_at'])
            ->withCount('orders')
            ->when($request->role, fn ($q, $role) => $q->where('role', $role))
            ->when($request->q, fn ($q, $search) => $q->where(fn ($sub) => $sub
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")))
            ->latest()
            ->paginate(self::PER_PAGE);

        $users->getCollection()->transform(function (User $user) {
            $user->setAttribute('is_online', $user->isOnline());

            return $user;
        });

        return response()->json([
            'counts' => [
                'all' => User::count(),
                'client' => User::where('role', 'client')->count(),
                'vendeur' => User::where('role', 'vendeur')->count(),
                'admin' => User::where('role', 'admin')->count(),
            ],
            'users' => $users,
        ]);
    }
}
