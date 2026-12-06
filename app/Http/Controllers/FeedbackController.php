<?php

namespace App\Http\Controllers;

use App\Models\Feedback;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Retours sur la plateforme : envoi (visiteur ou connecté), historique personnel,
 * traitement et réponse côté admin.
 */
class FeedbackController extends Controller
{
    /**
     * Envoyer un retour. Route publique : l'utilisateur est reconnu s'il envoie son token.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');

        $validated = $request->validate([
            'type' => ['required', Rule::in(Feedback::TYPES)],
            'rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'message' => ['required', 'string', 'min:5', 'max:2000'],
            'page' => ['nullable', 'string', 'max:255'],
            // Obligatoires seulement pour un visiteur.
            'name' => [$user ? 'nullable' : 'required', 'string', 'max:255'],
            'email' => [$user ? 'nullable' : 'required', 'email', 'max:255'],
        ]);

        $feedback = Feedback::create([
            ...$validated,
            'user_id' => $user?->id,
            'name' => $user?->name ?? $validated['name'],
            'email' => $user?->email ?? $validated['email'],
            'status' => 'new',
        ]);

        return response()->json([
            'message' => 'Merci ! Votre retour a bien été envoyé.',
            'feedback' => $feedback,
        ], 201);
    }

    /**
     * Mes retours (avec la réponse de l'équipe).
     */
    public function mine(Request $request): JsonResponse
    {
        return response()->json(
            Feedback::where('user_id', $request->user()->id)->latest('id')->get()
        );
    }

    /**
     * Liste admin : ?status=new|in_progress|resolved, ?type=…, ?q=texte
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(Feedback::STATUSES)],
            'type' => ['nullable', Rule::in(Feedback::TYPES)],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $query = Feedback::query()->with('user:id,name,email,role')->latest('id');

        foreach (['status', 'type'] as $field) {
            if (!empty($validated[$field])) {
                $query->where($field, $validated[$field]);
            }
        }

        if (!empty($validated['q'])) {
            $search = $validated['q'];
            $query->where(fn ($q) => $q
                ->where('message', 'like', "%{$search}%")
                ->orWhere('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%"));
        }

        $rated = Feedback::whereNotNull('rating');

        return response()->json([
            'stats' => [
                'total' => Feedback::count(),
                'new' => Feedback::where('status', 'new')->count(),
                'in_progress' => Feedback::where('status', 'in_progress')->count(),
                'resolved' => Feedback::where('status', 'resolved')->count(),
                'average_rating' => round((float) $rated->avg('rating'), 1),
                'by_type' => Feedback::selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type'),
            ],
            'feedback' => $query->paginate($validated['per_page'] ?? 20),
        ]);
    }

    /**
     * Changer le statut et/ou répondre (admin).
     */
    public function update(Request $request, Feedback $feedback): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(Feedback::STATUSES)],
            'admin_reply' => ['nullable', 'string', 'max:2000'],
        ]);

        if (array_key_exists('status', $validated) && $validated['status']) {
            $feedback->status = $validated['status'];
        }

        if (!empty($validated['admin_reply'])) {
            $feedback->admin_reply = $validated['admin_reply'];
            $feedback->replied_at = now();
            if ($feedback->status === 'new') {
                $feedback->status = 'in_progress';
            }
        }

        $feedback->save();

        return response()->json($feedback->load('user:id,name,email,role'));
    }
}
