<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Product;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentMethod;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

class AdminDashboardController extends Controller
{
    /**
     * Statistiques générales du Dashboard Admin.
     */
    public function dashboard(): JsonResponse
    {
        /*
        |--------------------------------------------------------------------------
        | STATISTIQUES GÉNÉRALES
        |--------------------------------------------------------------------------
        */

        $clients = User::where('role', 'client')->count();

        $vendeurs = User::where('role', 'vendeur')->count();

        $admins = User::where('role', 'admin')->count();

        $produits = Product::count();

        $commandes = Order::count();

        /*
        |--------------------------------------------------------------------------
        | CHIFFRE D'AFFAIRES TOTAL
        |--------------------------------------------------------------------------
        */

        $chiffreAffaires = OrderItem::selectRaw(
            'COALESCE(SUM(quantity * price), 0) as total'
        )->value('total');

        /*
        |--------------------------------------------------------------------------
        | STATISTIQUES DES 6 DERNIERS MOIS
        |--------------------------------------------------------------------------
        */

        $ventesMensuelles = [];

        $commandesMensuelles = [];

        for ($i = 5; $i >= 0; $i--) {
            $date = Carbon::now()
                ->subMonths($i)
                ->startOfMonth();

            $finDuMois = $date->copy()->endOfMonth();

            /*
            |--------------------------------------------------------------------------
            | CHIFFRE D'AFFAIRES DU MOIS
            |--------------------------------------------------------------------------
            */

            $ca = OrderItem::whereHas('order', function ($query) use (
                $date,
                $finDuMois
            ) {
                $query
                    ->whereBetween('created_at', [
                        $date,
                        $finDuMois,
                    ]);
            })
                ->selectRaw(
                    'COALESCE(SUM(quantity * price), 0) as total'
                )
                ->value('total');

            /*
            |--------------------------------------------------------------------------
            | NOMBRE DE COMMANDES DU MOIS
            |--------------------------------------------------------------------------
            */

            $nombreCommandes = Order::whereBetween('created_at', [
                $date,
                $finDuMois,
            ])->count();

            /*
            |--------------------------------------------------------------------------
            | DONNÉES POUR LE FRONTEND
            |--------------------------------------------------------------------------
            */

            $ventesMensuelles[] = [
                'mois' => $date->translatedFormat('M'),
                'ca' => (float) $ca,
            ];

            $commandesMensuelles[] = [
                'mois' => $date->translatedFormat('M'),
                'commandes' => $nombreCommandes,
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | PAIEMENTS PAR MODE
        |--------------------------------------------------------------------------
        |
        | Montant = somme des articles. Les commandes remboursées
        | ne comptent ni dans l'encaissé ni dans le reste à encaisser.
        |
        */

        $parMode = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->selectRaw('orders.payment_method, orders.payment_status')
            ->selectRaw('COUNT(DISTINCT orders.id) as commandes')
            ->selectRaw('COALESCE(SUM(order_items.quantity * order_items.price), 0) as montant')
            ->groupBy('orders.payment_method', 'orders.payment_status')
            ->get();

        $modes = PaymentMethod::orderBy('position')->get();

        // Modes encore présents sur d'anciennes commandes mais supprimés depuis.
        $codesInconnus = $parMode->pluck('payment_method')
            ->unique()
            ->diff($modes->pluck('code'));

        $paiements = $modes
            ->map(fn ($m) => ['code' => $m->code, 'nom' => $m->name, 'actif' => $m->enabled])
            ->concat($codesInconnus->map(fn ($code) => ['code' => $code, 'nom' => $code, 'actif' => false]))
            ->map(function (array $mode) use ($parMode) {
                $lignes = $parMode->where('payment_method', $mode['code']);
                $somme = fn (string $statut) => (float) $lignes
                    ->where('payment_status', $statut)
                    ->sum('montant');

                return $mode + [
                    'commandes' => (int) $lignes->sum('commandes'),
                    'encaisse' => $somme('paid'),
                    'a_encaisser' => $somme('pending'),
                    'rembourse' => $somme('refunded'),
                ];
            })
            ->values();

        return response()->json([
            /*
            |--------------------------------------------------------------------------
            | PAIEMENTS
            |--------------------------------------------------------------------------
            */

            'paiements' => [
                'encaisse' => $paiements->sum('encaisse'),
                'a_encaisser' => $paiements->sum('a_encaisser'),
                'par_mode' => $paiements,
            ],

            /*
            |--------------------------------------------------------------------------
            | TOTAUX
            |--------------------------------------------------------------------------
            */

            'clients' => $clients,
            'vendeurs' => $vendeurs,
            'admins' => $admins,
            'produits' => $produits,
            'commandes' => $commandes,
            'chiffre_affaires' => (float) $chiffreAffaires,

            /*
            |--------------------------------------------------------------------------
            | STATISTIQUES
            |--------------------------------------------------------------------------
            */

            'ventes_mensuelles' => $ventesMensuelles,

            'commandes_mensuelles' => $commandesMensuelles,
        ]);
    }
}