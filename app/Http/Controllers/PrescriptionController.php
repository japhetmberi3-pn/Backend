<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderPrescription;
use App\Support\AppContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Ordonnance d'une commande : envoyée par le client, lue et vérifiée par la pharmacie.
 * Le fichier reste sur un disque privé ; chaque lecture passe par ici (droits vérifiés).
 */
class PrescriptionController extends Controller
{
    private const DISK = 'local';

    /** Le client joint (ou remplace) la photo de son ordonnance. */
    public function store(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->user_id === $request->user()->id, 404);
        abort_if(in_array($order->status, ['delivered', 'cancelled'], true), 422, 'Cette commande est terminée.');
        $request->validate(['file' => ['required', 'file', 'max:8192', 'mimes:jpg,jpeg,png,webp,pdf']], [
            'file.mimes' => 'Envoyez une photo (JPG, PNG, WEBP) ou un PDF.', 'file.max' => 'Fichier trop lourd : 8 Mo au maximum.',
        ]);
        $current = $order->prescription;
        abort_if($current?->status === 'accepted', 422, 'L’ordonnance a déjà été acceptée par la pharmacie.');

        $file = $request->file('file');
        $path = $file->store(AppContext::storageDir('prescriptions/' . now()->format('Y-m')), self::DISK);
        abort_unless($path, 500, 'Impossible d’enregistrer le fichier.');
        if ($current?->path) {
            Storage::disk(self::DISK)->delete($current->path);
        }
        $p = OrderPrescription::updateOrCreate(['order_id' => $order->id], [
            'user_id' => $request->user()->id, 'path' => $path, 'mime' => $file->getMimeType() ?? 'application/octet-stream', 'size' => $file->getSize(),
            'status' => 'pending', 'rejection_reason' => null, 'reviewed_by' => null, 'reviewed_at' => null, 'purged_at' => null,
        ]);
        $this->notifyPharmacy($order);

        return response()->json(['message' => 'Ordonnance envoyée à la pharmacie.', 'prescription' => $p->summary()], 201);
    }

    /** Lecture du fichier : le client, la pharmacie de la commande ou l'administration. */
    public function show(Request $request, Order $order): StreamedResponse
    {
        abort_unless(app(OrderController::class)->canView($request->user(), $order), 404);
        $p = $order->prescription;
        abort_unless($p?->path && Storage::disk(self::DISK)->exists($p->path), 404, 'Ordonnance indisponible (effacée après le délai de conservation).');

        return Storage::disk(self::DISK)->response($p->path, "ordonnance-{$order->tracking_number}." . pathinfo($p->path, PATHINFO_EXTENSION), [
            'Content-Type' => $p->mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** La pharmacie accepte ou refuse l'ordonnance (avec un motif, transmis au client). */
    public function review(Request $request, Order $order): JsonResponse
    {
        $user = $request->user();
        abort_if($user->role === 'client' || !app(OrderController::class)->canView($user, $order), 403, 'Seule la pharmacie peut vérifier l’ordonnance.');
        $p = $order->prescription;
        abort_unless($p, 404, 'Aucune ordonnance jointe.');
        $data = $request->validate([
            'status' => ['required', Rule::in(['accepted', 'rejected'])],
            'reason' => ['required_if:status,rejected', 'nullable', 'string', 'min:3', 'max:500'],
        ], ['reason.required_if' => 'Indiquez au client pourquoi l’ordonnance est refusée.']);
        $p->update(['status' => $data['status'], 'rejection_reason' => $data['status'] === 'rejected' ? $data['reason'] : null, 'reviewed_by' => $user->id, 'reviewed_at' => now()]);
        rescue(fn () => $order->user?->notify(new \App\Notifications\PrescriptionReviewedNotification($order, $p)), report: true);
        if ($p->status === 'rejected') {
            rescue(fn () => \App\Services\Sms\Sms::prescriptionRejected($order), report: true);
        }

        return response()->json(['message' => $data['status'] === 'accepted' ? 'Ordonnance acceptée.' : 'Ordonnance refusée : le client est prévenu.', 'prescription' => $p->summary()]);
    }

    private function notifyPharmacy(Order $order): void
    {
        $sellers = \App\Models\User::whereIn('id', $order->items()->with('product:id,user_id')->get()->pluck('product.user_id')->filter()->unique())->get();
        foreach ($sellers as $seller) {
            rescue(fn () => $seller->notify(new \App\Notifications\PrescriptionReceivedNotification($order)), report: true);
        }
    }
}
