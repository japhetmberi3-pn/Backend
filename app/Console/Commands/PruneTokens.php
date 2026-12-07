<?php

namespace App\Console\Commands;

use App\Support\AppContext;
use Illuminate\Console\Command;

/**
 * Supprime les tokens Sanctum expirés dans la base de l'application choisie
 * (sanctum:prune-expired ne voit que la base par défaut, celle de ShopX).
 */
class PruneTokens extends Command
{
    protected $signature = 'tokens:prune {--app=shopx : shopx ou pharmaconnect} {--hours=24 : expirés depuis plus de N heures}';

    protected $description = 'Supprime les tokens Sanctum expirés (ShopX ou PharmaConnect)';

    public function handle(): int
    {
        AppContext::use($this->option('app') === AppContext::PHARMA ? AppContext::PHARMA : AppContext::SHOPX);

        return $this->call('sanctum:prune-expired', ['--hours' => (int) $this->option('hours')]);
    }
}
