<?php

namespace App\Http\Middleware;

use App\Models\ActivityLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Journalise les actions de l'API : toutes les requêtes qui modifient quelque chose
 * (POST, PUT, PATCH, DELETE), plus les erreurs serveur et les accès refusés en lecture.
 *
 * Seuls la route, le statut, l'utilisateur, l'IP et le navigateur sont gardés :
 * jamais le corps de la requête (mots de passe, messages…).
 */
class LogActivity
{
    /**
     * "MÉTHODE uri de la route" => [action, description].
     * L'action commence par la catégorie (avant le point).
     */
    private const ROUTES = [
        'POST register' => ['auth.register', 'Inscription'],
        'POST login' => ['auth.login', 'Connexion'],
        'POST logout' => ['auth.logout', 'Déconnexion'],

        'POST profile/photo' => ['profil.photo', 'Photo de profil modifiée'],
        'DELETE profile/photo' => ['profil.photo', 'Photo de profil supprimée'],
        'PUT profile' => ['profil.update', 'Profil modifié'],
        'PATCH profile' => ['profil.update', 'Profil modifié'],

        'POST products' => ['catalogue.create', 'Médicament ajouté'],
        'PUT products/{product}' => ['catalogue.update', 'Médicament modifié'],
        'PATCH products/{product}' => ['catalogue.update', 'Médicament modifié'],
        'POST products/{product}' => ['catalogue.update', 'Médicament modifié'],
        'DELETE products/{product}' => ['catalogue.delete', 'Médicament supprimé'],
        'POST products/{product}/reviews' => ['catalogue.review', 'Avis publié'],

        'POST orders' => ['commande.create', 'Commande passée'],
        'PATCH orders/{order}/status' => ['commande.status', 'Statut de commande modifié'],
        'PUT orders/{order}/status' => ['commande.status', 'Statut de commande modifié'],
        'PATCH admin/orders/{order}/payment' => ['commande.payment', 'Paiement de commande modifié'],

        'POST cart' => ['panier.add', 'Produit ajouté au panier'],
        'PATCH cart/items/{item}' => ['panier.update', 'Quantité modifiée dans le panier'],
        'PUT cart/items/{item}' => ['panier.update', 'Quantité modifiée dans le panier'],
        'DELETE cart/items/{item}' => ['panier.remove', 'Produit retiré du panier'],

        'POST conversations' => ['messagerie.conversation', 'Conversation ouverte'],
        'DELETE conversations/{conversation}' => ['messagerie.delete', 'Conversation supprimée'],
        'POST conversations/{conversation}/messages' => ['messagerie.send', 'Message envoyé'],
        'DELETE messages/{message}' => ['messagerie.delete', 'Message supprimé'],

        'POST shop' => ['pharmacie.create', 'Pharmacie créée'],
        'PUT shop' => ['pharmacie.update', 'Pharmacie modifiée'],
        'PATCH shop' => ['pharmacie.update', 'Pharmacie modifiée'],

        'PATCH admin/payment-methods/{paymentMethod}' => ['admin.payment', 'Mode de paiement modifié'],
        'PATCH admin/feedback/{feedback}' => ['admin.feedback', 'Retour utilisateur traité'],

        'POST feedback' => ['profil.feedback', 'Retour envoyé'],
        'DELETE reviews/{review}' => ['catalogue.review', 'Avis supprimé'],
    ];

    /** Actions trop fréquentes et sans intérêt pour le journal. */
    private const SKIP = [
        'POST conversations/{conversation}/read',
        'PATCH conversations/{conversation}/read',
        'POST messages/{message}/read',
        'PATCH messages/{message}/read',
        'POST notifications/{id}/read',
        'PATCH notifications/{id}/read',
        'POST notifications/read-all',
        'PATCH notifications/read-all',
        'DELETE notifications/{id}',
        // Plusieurs événements par appel ; le journal des appels les garde déjà.
        'POST backoffice/webhooks/ringover',
        'POST payments/webhook',
        'GET health',
        'GET backoffice/webhooks/pbx',
        'POST backoffice/webhooks/pbx',
        'GET backoffice/webhooks/pbx/lookup',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Le back-office a ses propres journaux (base « backoffice »).
        if (\App\Support\AppContext::isBackoffice()) {
            return $response;
        }

        try {
            $this->log($request, $response);
        } catch (Throwable $e) {
            report($e);
        }

        return $response;
    }

    private function log(Request $request, Response $response): void
    {
        $method = $request->method();
        $status = $response->getStatusCode();
        $uri = preg_replace('#^api/#', '', (string) $request->route()?->uri());
        $key = "{$method} {$uri}";

        $writes = !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);

        // Lectures : seulement les erreurs serveur et les accès refusés.
        if (!$writes && $status < 500 && $status !== 403) {
            return;
        }
        if (in_array($key, self::SKIP, true) || str_starts_with($uri, 'broadcasting')) {
            return;
        }

        [$action, $description] = self::ROUTES[$key] ?? $this->fallback($method, $uri);

        $level = match (true) {
            $status >= 500 => ActivityLog::ERROR,
            $status >= 400 => ActivityLog::WARNING,
            default => ActivityLog::INFO,
        };

        if ($status >= 400) {
            $description = ($action === 'auth.login' ? 'Échec de connexion' : $description . ' — échec')
                . " ({$status})";
        }

        $meta = array_filter([
            'route' => $request->route()?->parameters()
                ? array_map(fn ($v) => is_object($v) && isset($v->id) ? $v->id : (is_scalar($v) ? $v : null), $request->route()->parameters())
                : null,
            // Pour une connexion, l'e-mail saisi (jamais le mot de passe).
            'email' => in_array($action, ['auth.login', 'auth.register'], true) ? $request->input('email') : null,
        ]);

        ActivityLog::record($action, $description, [
            'level' => $level,
            'status' => $status,
            'meta' => $meta ?: null,
            // Après une connexion/inscription réussie, l'utilisateur n'est pas encore sur la requête.
            'user_id' => $request->user()?->id ?? $this->userFromAuthResponse($action, $response),
        ], $request);
    }

    private function fallback(string $method, string $uri): array
    {
        $category = match (true) {
            str_starts_with($uri, 'admin') => 'admin',
            str_starts_with($uri, 'orders') => 'commande',
            str_starts_with($uri, 'products') => 'catalogue',
            str_starts_with($uri, 'cart') => 'panier',
            str_starts_with($uri, 'conversations'), str_starts_with($uri, 'messages') => 'messagerie',
            str_starts_with($uri, 'shop') => 'pharmacie',
            str_starts_with($uri, 'profile'), $uri === 'user' => 'profil',
            str_starts_with($uri, 'auth') => 'auth',
            default => 'systeme',
        };

        $verb = match ($method) {
            'POST' => 'Création',
            'PUT', 'PATCH' => 'Modification',
            'DELETE' => 'Suppression',
            default => 'Lecture',
        };

        return ["{$category}.request", "{$verb} · /{$uri}"];
    }

    private function userFromAuthResponse(string $action, Response $response): ?int
    {
        if (!in_array($action, ['auth.login', 'auth.register'], true) || $response->getStatusCode() >= 400) {
            return null;
        }

        $data = json_decode((string) $response->getContent(), true);

        return isset($data['user']['id']) ? (int) $data['user']['id'] : null;
    }
}
