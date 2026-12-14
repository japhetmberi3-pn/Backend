<x-mail::message>
# Bonjour {{ \App\Support\MarkdownText::escape($user->name) }},

Vous avez demandé à réinitialiser le mot de passe de votre compte {{ config('app.name') }}.

<x-mail::button :url="$url">
Choisir un nouveau mot de passe
</x-mail::button>

Ce lien est valable **{{ $minutes }} minutes** et ne peut servir qu'une fois.

Si vous n'êtes pas à l'origine de cette demande, ignorez cet e-mail : votre mot de passe actuel reste inchangé.

À bientôt,<br>
L'équipe {{ config('app.name') }}
</x-mail::message>
