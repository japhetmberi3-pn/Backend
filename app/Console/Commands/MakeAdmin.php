<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\AppContext;
use Illuminate\Console\Command;

/**
 * Crée un compte administrateur, ou passe un compte existant en admin
 * (par exemple après une première connexion avec Google).
 *
 *   php artisan user:admin moi@example.com                        (ShopX)
 *   php artisan user:admin moi@example.com --app=pharmaconnect    (PharmaConnect)
 */
class MakeAdmin extends Command
{
    protected $signature = 'user:admin {email} {--name= : Nom, si le compte est créé} {--app=shopx : shopx ou pharmaconnect} {--password : Définir un (nouveau) mot de passe, même si le compte existe}';

    protected $description = 'Crée un administrateur ou donne le rôle admin à un compte existant';

    public function handle(): int
    {
        AppContext::use($this->option('app') === AppContext::PHARMA ? AppContext::PHARMA : AppContext::SHOPX);

        $email = strtolower(trim($this->argument('email')));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Adresse e-mail invalide.');

            return self::FAILURE;
        }

        $user = User::where('email', $email)->first();

        if ($user) {
            $user->role = 'admin';

            if ($this->option('password')) {
                $password = $this->askPassword();
                if ($password === null) {
                    return self::FAILURE;
                }
                $user->password = $password;
            }

            $user->save();
            $this->info("{$user->name} ({$email}) est maintenant administrateur"
                . ($this->option('password') ? ', avec le nouveau mot de passe.' : '.'));

            return self::SUCCESS;
        }

        $name = $this->option('name') ?: $this->ask('Nom', 'Administrateur');
        $password = $this->askPassword();

        if ($password === null) {
            return self::FAILURE;
        }

        User::create([
            'name' => $name,
            'email' => $email,
            'password' => $password,
        ])->forceFill(['role' => 'admin', 'email_verified_at' => now()])->save();

        $this->info("Administrateur créé : {$email}. Il peut aussi se connecter avec Google.");

        return self::SUCCESS;
    }

    /** Demande le mot de passe deux fois, sans l'afficher. */
    private function askPassword(): ?string
    {
        $password = (string) $this->secret('Mot de passe (8 caractères minimum)');

        if (strlen($password) < 8) {
            $this->error('Mot de passe trop court (8 caractères minimum).');

            return null;
        }

        if ($password !== (string) $this->secret('Confirmez le mot de passe')) {
            $this->error('Les deux mots de passe ne correspondent pas.');

            return null;
        }

        return $password;
    }
}
