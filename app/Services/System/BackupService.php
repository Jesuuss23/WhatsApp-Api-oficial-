<?php

namespace App\Services\System;

use App\Models\SystemBackup;
use App\Services\Alerts\AlertService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Copia de seguridad completa: la base de datos y los archivos subidos
 * (comprobantes, audios, fotos de entrega) en un .tar.gz, subido al disco
 * configurado. Se revisa que el archivo esté completo antes de darla por buena.
 */
class BackupService
{
    public function __construct(private DatabaseDumper $dumper, private AlertService $alerts) {}

    public function run(string $trigger = 'schedule'): SystemBackup
    {
        $started = microtime(true);
        $disk = (string) config('backup.disk');
        $work = storage_path('app/private/tmp/backup-'.Str::lower(Str::random(10)));
        File::ensureDirectoryExists($work, 0700);
        $archive = "{$work}.tar.gz";

        try {
            $dbFile = $this->dumper->dump($work);
            $this->pack($archive, $work, $dbFile);
            $this->assertContains($archive, $dbFile);

            $path = trim((string) config('backup.folder'), '/').'/backup-'.now()->format('Y-m-d-His').'.tar.gz';
            $stream = fopen($archive, 'r');
            try {
                Storage::disk($disk)->writeStream($path, $stream);
            } finally {
                is_resource($stream) && fclose($stream);
            }

            $backup = SystemBackup::create([
                'trigger' => $trigger,
                'status' => 'ok',
                'disk' => $disk,
                'path' => $path,
                'size' => filesize($archive),
                'checksum' => hash_file('sha256', $archive),
                'duration_ms' => $this->ms($started),
            ]);

            $this->prune();

            return $backup;
        } catch (\Throwable $e) {
            $message = Str::limit($e->getMessage(), 500);
            $backup = SystemBackup::create([
                'trigger' => $trigger, 'status' => 'failed', 'disk' => $disk,
                'error' => $message, 'duration_ms' => $this->ms($started),
            ]);
            $this->alerts->send('backup_failed', 'No se pudo hacer la copia de seguridad', $message, [
                'url' => route('system.index', [], false),
                'throttle_key' => 'backup',
                'throttle_minutes' => 60,
            ]);

            return $backup;
        } finally {
            File::deleteDirectory($work);
            @unlink($archive);
        }
    }

    /**
     * Descarga una copia y comprueba su huella y su contenido. Si hay una base
     * de prueba configurada (MySQL), además la restaura allí y compara tablas.
     */
    public function verify(SystemBackup $backup): SystemBackup
    {
        $work = storage_path('app/private/tmp/verify-'.Str::lower(Str::random(10)));
        File::ensureDirectoryExists($work, 0700);
        $archive = "{$work}.tar.gz";

        try {
            if ($backup->status !== 'ok' || ! $backup->path) {
                throw new RuntimeException('Esa copia no se completó.');
            }
            $in = Storage::disk($backup->disk)->readStream($backup->path);
            if (! $in) {
                throw new RuntimeException('El archivo ya no está en el disco de copias.');
            }
            $out = fopen($archive, 'w');
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);

            if (! hash_equals((string) $backup->checksum, hash_file('sha256', $archive))) {
                throw new RuntimeException('La huella no coincide: el archivo se dañó o fue cambiado.');
            }

            $dbFile = $this->dumper->driver() === 'sqlite' ? 'database.sqlite' : 'database.sql';
            $this->assertContains($archive, $dbFile);
            $message = 'Archivo completo y huella correcta.';

            $target = config('backup.verify_database');
            if ($target && $dbFile === 'database.sql') {
                $this->tar(['-xzf', $archive, '-C', $work, $dbFile]);
                $this->dumper->restoreMysql("{$work}/{$dbFile}", $target);
                $restored = $this->dumper->countTables($target);
                $live = $this->dumper->countTables(config('database.connections.'.config('database.default').'.database'));
                if ($restored < $live) {
                    throw new RuntimeException("La restauración dejó {$restored} tablas de {$live}.");
                }
                $message = "Restaurada en «{$target}»: {$restored} tablas.";
            }

            $backup->update(['verified_at' => now(), 'verify_result' => 'ok', 'verify_message' => $message]);
        } catch (\Throwable $e) {
            $backup->update(['verified_at' => now(), 'verify_result' => 'failed', 'verify_message' => Str::limit($e->getMessage(), 500)]);
            $this->alerts->send('backup_failed', 'La prueba de la copia de seguridad falló', $e->getMessage(), [
                'url' => route('system.index', [], false),
                'throttle_key' => 'verify',
                'throttle_minutes' => 60,
            ]);
        } finally {
            File::deleteDirectory($work);
            @unlink($archive);
        }

        return $backup->fresh();
    }

    /** Borra las copias más antiguas que el plazo, sin tocar nunca la última buena. */
    public function prune(): int
    {
        $limit = now()->subDays(max(1, (int) config('backup.keep_days')));
        $keep = SystemBackup::lastGood()?->id;
        $count = 0;

        SystemBackup::where('status', 'ok')->whereNull('pruned_at')->where('created_at', '<', $limit)
            ->when($keep, fn ($q) => $q->where('id', '!=', $keep))
            ->each(function (SystemBackup $old) use (&$count) {
                try {
                    Storage::disk($old->disk)->delete($old->path);
                } catch (\Throwable) {
                    // Si el archivo ya no existe, igual se marca como borrado.
                }
                $old->update(['pruned_at' => now()]);
                $count++;
            });

        return $count;
    }

    private function pack(string $archive, string $work, string $dbFile): void
    {
        $args = ['-czf', $archive];
        foreach ((array) config('backup.exclude') as $exclude) {
            $args[] = '--exclude='.$exclude;
        }
        array_push($args, '-C', $work, $dbFile);

        $paths = array_values(array_filter((array) config('backup.paths'), fn ($p) => is_dir(storage_path("app/{$p}"))));
        if ($paths) {
            array_push($args, '-C', storage_path('app'), ...$paths);
        }

        $this->tar($args);
    }

    private function assertContains(string $archive, string $dbFile): void
    {
        $list = $this->tar(['-tzf', $archive]);
        if (! in_array($dbFile, preg_split('/\R/', trim($list)), true)) {
            throw new RuntimeException('La copia no contiene la base de datos.');
        }
    }

    private function tar(array $args): string
    {
        $result = Process::timeout((int) config('backup.timeout'))->run([config('backup.tar'), ...$args]);
        if ($result->failed()) {
            throw new RuntimeException('tar falló: '.Str::limit(trim($result->errorOutput()), 300));
        }

        return $result->output();
    }

    private function ms(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
