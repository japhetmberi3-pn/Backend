<x-mail::message>
# Bonjour {{ \App\Support\MarkdownText::escape($user->name) }},

Vous avez demandé à réinitialiser le mot de passe de votre compte du **back-office PharmaConnect**.

<x-mail::button :url="$url">
Choisir un nouveau mot de passe
</x-mail::button>

Ce lien est valable **{{ $minutes }} minutes** et ne peut servir qu'une fois. Si la double authentification est activée sur votre compte, elle vous sera toujours demandée à la connexion.

Si vous n'êtes pas à l'origine de cette demande, ignorez cet e-mail et prévenez votre administrateur : votre mot de passe actuel reste inchangé.

L'équipe PharmaConnect
</x-mail::message>
