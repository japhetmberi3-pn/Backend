<?php

namespace App\Console\Commands;

use App\Models\Backoffice\Role;
use App\Models\Backoffice\StaffUser;
use Illuminate\Console\Command;

/**
 * Crée (ou remet en service) un compte du back-office PharmaConnect.
 * Premier super administrateur : ./backoffice admin moi@muzaya.cg --name="Prénom Nom"
 */
class MakeBackofficeAdmin extends Command
{
    protected $signature = 'backoffice:admin {email} {--name= : Nom du compte} {--role=super_admin : rôle (super_admin, admin_general, commercial, finance, support, technique)}';

    protected $description = 'Crée un compte administrateur du back-office PharmaConnect (mot de passe demandé deux fois)';

    public function handle(): int
    {
        $role = Role::where('slug', $this->option('role'))->first();
        if (!$role) {
            $this->error('Rôle inconnu. Rôles : ' . Role::pluck('slug')->join(', '));

            return self::FAILURE;
        }

        $email = strtolower(trim($this->argument('email')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Adresse e-mail invalide.');

            return self::FAILURE;
        }

        $password = (string) $this->secret('Mot de passe (10 caractères minimum, lettres et chiffres)');
        if (strlen($password) < 10 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            $this->error('Mot de passe trop faible : 10 caractères minimum, avec des lettres et des chiffres.');

            return self::FAILURE;
        }
        if ($password !== (string) $this->secret('Confirmez le mot de passe')) {
            $this->error('Les deux mots de passe ne correspondent pas.');

            return self::FAILURE;
        }

        $staff = StaffUser::firstOrNew(['email' => $email]);
        $created = !$staff->exists;
        $staff->fill([
            'name' => $this->option('name') ?: ($staff->name ?: $email),
            'password' => $password,
            'role_id' => $role->id,
            'active' => true,
            'deactivation_reason' => null,
        ])->save();
        $staff->tokens()->delete();

        $this->info(($created ? 'Compte créé' : 'Compte mis à jour') . " : {$staff->email} ({$role->name}).");

        return self::SUCCESS;
    }
}
