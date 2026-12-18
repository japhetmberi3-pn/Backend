<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Sauvegarde quotidienne : une copie SQL compressée de chaque base + une archive des fichiers privés.
 * Le mot de passe passe par MYSQL_PWD (jamais sur la ligne de commande visible par « ps »).
 */
class BackupRun extends Command
{
    protected $signature = 'backup:run {--keep= : jours conservés (défaut BACKUP_KEEP_DAYS)} {--no-files : bases seulement}';

    protected $description = 'Sauvegarde les bases (ShopX, PharmaConnect, back-office) et les fichiers privés, puis efface les anciennes sauvegardes';

    public function handle(): int
    {
        $root = rtrim(config('ops.backup.path'), '/');
        $dir = $root . '/' . now()->format('Y-m-d_His');
        File::ensureDirectoryExists($dir, 0700);
        @chmod($root, 0700);
        $failed = [];

        foreach (config('ops.backup.connections') as $name) {
            $c = config("database.connections.{$name}");
            if (!$c || ($c['driver'] ?? null) !== 'mysql') {
                continue;
            }
            $file = "{$dir}/{$c['database']}.sql.gz";
            $cmd = sprintf('%s --host=%s --port=%s --user=%s --single-transaction --quick --triggers --no-tablespaces %s | gzip -9 > %s; exit ${PIPESTATUS[0]}',
                escapeshellarg(config('ops.backup.mysqldump')), escapeshellarg($c['host']), escapeshellarg((string) $c['port']), escapeshellarg($c['username']), escapeshellarg($c['database']), escapeshellarg($file));
            $r = Process::timeout(1800)->env(['MYSQL_PWD' => (string) $c['password']])->run(['bash', '-c', $cmd]);
            if (!$r->successful() || filesize($file) < 100) {
                $failed[] = $c['database'];
                $this->error("{$c['database']} : " . trim($r->errorOutput()));
            } else {
                $this->line("{$c['database']} : " . $this->size(filesize($file)));
            }
        }

        if (!$this->option('no-files')) {
            $dirs = array_values(array_filter(config('ops.backup.files'), fn ($d) => is_dir(storage_path("app/{$d}"))));
            if ($dirs) {
                $r = Process::timeout(1800)->path(storage_path('app'))->run(['tar', '-czf', "{$dir}/fichiers.tar.gz", '--exclude=*/livewire-tmp', ...$dirs]);
                $r->successful() ? $this->line('fichiers : ' . $this->size(filesize("{$dir}/fichiers.tar.gz"))) : $failed[] = 'fichiers';
            }
        }
        foreach (File::files($dir) as $f) {
            @chmod($f->getPathname(), 0600);
        }

        // Rotation : on garde les N derniers jours, et toujours la sauvegarde du jour.
        $keep = (int) ($this->option('keep') ?? config('ops.backup.keep_days'));
        foreach (File::directories($root) as $old) {
            if ($old !== $dir && preg_match('/\d{4}-\d{2}-\d{2}_\d{6}$/', $old) && filemtime($old) < now()->subDays($keep)->getTimestamp()) {
                File::deleteDirectory($old);
            }
        }

        if ($failed) {
            report(new \RuntimeException('Sauvegarde incomplète : ' . implode(', ', $failed)));

            return self::FAILURE;
        }
        Cache::forever('ops:last_backup', now()->toIso8601String());
        $this->info("Sauvegarde terminée : {$dir}");

        return self::SUCCESS;
    }

    private function size(int $bytes): string
    {
        return $bytes > 1048576 ? round($bytes / 1048576, 1) . ' Mo' : round($bytes / 1024) . ' Ko';
    }
}
