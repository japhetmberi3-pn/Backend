<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Vérifications de santé, partagées par « monitor:check » et la route /api/health. */
class Monitor
{
    /** @return array<string, array{ok: bool, detail: string}> */
    public static function run(): array
    {
        $out = [];
        foreach (config('ops.backup.connections') as $name) {
            try {
                DB::connection($name)->select('select 1');
                $out["base {$name}"] = ['ok' => true, 'detail' => 'joignable'];
            } catch (\Throwable $e) {
                $out["base {$name}"] = ['ok' => false, 'detail' => 'injoignable'];
            }
        }

        $beat = Cache::get('ops:scheduler_beat');
        $out['planificateur'] = $beat && Carbon::parse($beat)->gt(now()->subMinutes(5))
            ? ['ok' => true, 'detail' => 'actif']
            : ['ok' => false, 'detail' => $beat ? 'arrêté depuis ' . Carbon::parse($beat)->diffForHumans() : 'jamais lancé (crontab ?)'];

        $free = @disk_free_space(storage_path()) / 1073741824;
        $out['disque'] = ['ok' => $free >= config('ops.monitor.min_free_gb'), 'detail' => round($free, 1) . ' Go libres'];

        $last = Cache::get('ops:last_backup');
        $out['sauvegarde'] = $last && Carbon::parse($last)->gt(now()->subHours(config('ops.monitor.backup_max_hours')))
            ? ['ok' => true, 'detail' => 'dernière ' . Carbon::parse($last)->diffForHumans()]
            : ['ok' => false, 'detail' => $last ? 'dernière ' . Carbon::parse($last)->diffForHumans() : 'aucune sauvegarde réussie'];

        return $out;
    }
}
