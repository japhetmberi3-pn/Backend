<?php

namespace App\Http\Controllers;

use App\Mail\PasswordResetMail;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * « Mot de passe oublié » : lien à usage unique envoyé par e-mail.
 * - même réponse que le compte existe ou non (on ne révèle pas les adresses inscrites) ;
 * - jeton stocké haché, valable 60 minutes, un seul envoi par minute et par adresse ;
 * - après réinitialisation : toutes les sessions sont fermées et l'utilisateur est prévenu.
 */
class PasswordResetController extends Controller
{
    public const EXPIRES_MINUTES = 60;

    private const RESEND_SECONDS = 60;

    private const SENT = 'Si un compte existe avec cette adresse, un e-mail vient de lui être envoyé avec un lien pour choisir un nouveau mot de passe. Pensez à regarder dans les courriers indésirables.';

    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);
        $email = Str::lower(trim($data['email']));

        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        if (! $user) {
            return response()->json(['message' => self::SENT]);
        }

        $table = $user->getConnection()->table('password_reset_tokens');
        $existing = $table->where('email', $user->email)->first();
        if ($existing && now()->diffInSeconds($existing->created_at, true) < self::RESEND_SECONDS) {
            return response()->json(['message' => self::SENT]);
        }

        $token = Str::random(64);
        $table->updateOrInsert(['email' => $user->email], ['token' => Hash::make($token), 'created_at' => now()]);

        $base = rtrim((string) config('services.frontend.url'), '/');
        $url = $base . '/mot-de-passe/nouveau?' . http_build_query(['token' => $token, 'email' => $user->email]);

        try {
            Mail::to($user->email)->send(new PasswordResetMail($user, $url, self::EXPIRES_MINUTES));
        } catch (\Throwable $e) {
            report($e);
            $table->where('email', $user->email)->delete();

            return response()->json(['message' => 'L’e-mail n’a pas pu être envoyé pour le moment. Réessayez dans quelques minutes.'], 503);
        }

        return response()->json(['message' => self::SENT]);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'token' => ['required', 'string', 'size:64'],
            'password' => ['required', 'string', 'confirmed', 'max:255', Password::min(8)->letters()->numbers()],
        ], [
            'password.confirmed' => 'La confirmation ne correspond pas au nouveau mot de passe.',
        ]);

        $invalid = fn () => ValidationException::withMessages([
            'token' => 'Ce lien n’est plus valable. Demandez-en un nouveau depuis « Mot de passe oublié ».',
        ]);

        $user = User::whereRaw('LOWER(email) = ?', [Str::lower(trim($data['email']))])->first();
        if (! $user) {
            throw $invalid();
        }

        $table = $user->getConnection()->table('password_reset_tokens');
        $row = $table->where('email', $user->email)->first();
        if (! $row || ! Hash::check($data['token'], $row->token)) {
            throw $invalid();
        }
        if (now()->diffInMinutes($row->created_at, true) > self::EXPIRES_MINUTES) {
            $table->where('email', $user->email)->delete();
            throw $invalid();
        }

        $user->forceFill(['password' => Hash::make($data['password'])])->save();
        $table->where('email', $user->email)->delete();
        $user->tokens()->delete(); // toutes les sessions ouvertes sont fermées

        $user->notify(new \App\Notifications\PasswordChangedNotification());

        return response()->json(['message' => 'Votre mot de passe a été modifié. Vous pouvez maintenant vous connecter.']);
    }
}
