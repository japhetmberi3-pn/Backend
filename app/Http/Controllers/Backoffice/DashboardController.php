<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\Feedback;
use App\Models\Order;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Tableau de bord (§4) : indicateurs, graphiques sur 12 mois, activité récente.
 * Les modules pas encore en place (commissions, abonnements, livreurs) renvoient null.
 */
class DashboardController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $months = collect(range(11, 0))->map(fn ($i) => now()->startOfMonth()->subMonths($i)->format('Y-m'));
        $since = now()->startOfMonth()->subMonths(11);
        $lineTotal = DB::raw('SUM(order_items.price * order_items.quantity) as total');

        $perMonth = fn ($query) => $query->where('created_at', '>=', $since)
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as month, COUNT(*) as n")
            ->groupBy('month')->pluck('n', 'month');

        $clients = $perMonth(User::where('role', 'client'));
        $pharmacies = $perMonth(Shop::query());
        $orders = $perMonth(Order::query());
        $revenue = Order::join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->where('orders.status', 'delivered')->where('orders.created_at', '>=', $since)
            ->selectRaw("DATE_FORMAT(orders.created_at, '%Y-%m') as month")->addSelect($lineTotal)
            ->groupBy('month')->pluck('total', 'month');

        $revenueTotal = (float) Order::join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->where('orders.status', 'delivered')->sum(DB::raw('order_items.price * order_items.quantity'));

        $activity = Shop::query()
            ->join('products', 'products.shop_id', '=', 'shops.id')
            ->join('order_items', 'order_items.product_id', '=', 'products.id')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.created_at', '>=', now()->subDays(30))
            ->selectRaw('shops.id, shops.name, COUNT(DISTINCT orders.id) as orders')
            ->groupBy('shops.id', 'shops.name')->orderByDesc('orders')->limit(8)->get();

        return response()->json([
            'kpis' => [
                'clients' => User::where('role', 'client')->count(),
                'pharmacies' => Shop::count(),
                'pharmacies_verified' => Shop::where('verification_status', 'verified')->count(),
                'pharmacies_pending' => Shop::whereIn('verification_status', ['pending', 'documents_requested'])->count(),
                'pharmacies_suspended' => Shop::where('account_status', 'suspended')->count(),
                'pharmacies_active' => Shop::publiclyVisible()->count(),
                'pharmacies_placed' => Shop::whereNotNull('latitude')->count(),
                'pharmacies_certified' => Shop::whereNotNull('certified_at')->count(),
                'certification_threshold' => \App\Services\PharmacyCertification::threshold(),
                'reservations_expired' => Order::where('order_type', 'purchase')->where('status', 'pending')->where('created_at', '<', now()->subHours(OrderController::reservationHours()))->count(),
                'orders' => Order::count(),
                'reservations' => Order::where('order_type', 'purchase')->count(),
                'revenue' => $revenueTotal,
                'commissions' => null,
                'subscriptions_active' => \App\Models\Subscription::where('status', 'active')->count(),
                'subscriptions_expiring' => \App\Models\Subscription::where('status', 'active')->whereBetween('ends_at', [now()->toDateString(), now()->addDays(\App\Models\Subscription::alertDays())->toDateString()])->count(),
                'subscriptions_revenue_month' => (int) \App\Models\SubscriptionPayment::where('paid_at', '>=', now()->startOfMonth())->sum('amount'),
                'couriers_active' => null,
                'complaints_pending' => Feedback::where('status', 'new')->count(),
            ],
            'charts' => [
                'months' => $months->map(fn ($m) => [
                    'month' => $m,
                    'label' => Carbon::createFromFormat('Y-m', $m)->locale('fr')->isoFormat('MMM YY'),
                    'clients' => (int) ($clients[$m] ?? 0),
                    'pharmacies' => (int) ($pharmacies[$m] ?? 0),
                    'orders' => (int) ($orders[$m] ?? 0),
                    'revenue' => (float) ($revenue[$m] ?? 0),
                ])->values(),
                'orders_by_status' => Order::selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
                'payment_methods' => Order::selectRaw("COALESCE(payment_method, 'non renseigné') as method, COUNT(*) as n")->groupBy('method')->pluck('n', 'method'),
                'pharmacy_activity' => $activity,
            ],
            'recent' => $this->recent(),
        ]);
    }

    /** Dernières opérations : plateforme (journal d'audit PharmaConnect) et back-office. */
    private function recent(): array
    {
        $platform = AuditLog::latest('created_at')->limit(15)->get()->map(fn ($a) => [
            'source' => 'plateforme',
            'at' => $a->created_at,
            'actor' => $a->actor_name,
            'event' => $a->event,
            'type' => $a->auditable_type,
            'label' => $a->auditable_label,
        ]);

        $backoffice = StaffAuditLog::latest('created_at')->limit(15)->get()->map(fn ($a) => [
            'source' => 'back-office',
            'at' => $a->created_at,
            'actor' => $a->actor_name,
            'event' => $a->action,
            'type' => $a->target_type,
            'label' => $a->target_label,
        ]);

        return $platform->concat($backoffice)->sortByDesc('at')->take(15)->values()->all();
    }
}
