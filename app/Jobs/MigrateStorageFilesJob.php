<?php

namespace App\Jobs;

use App\Models\MediaFile;
use App\Models\StorageMigration;
use App\Services\Storage\LocalMediaRegistry;
use App\Services\Storage\MediaDisks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Mueve los archivos existentes a la conexión destino, de a uno:
 * copia, comprueba que la copia tenga la misma huella SHA-256 y solo
 * entonces cambia la conexión del archivo. El original se borra únicamente
 * si se pidió y después de verificar. Trabaja por tandas de tiempo y se
 * vuelve a programar, así se puede pausar, reanudar o cancelar.
 */
class MigrateStorageFilesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const BATCH = 50;

    public int $timeout = 300;

    public int $tries = 1;

    /** Segundos de trabajo por tanda antes de volver a la cola. */
    public static int $budgetSeconds = 45;

    public function __construct(public int $migrationId) {}

    public function uniqueId(): string
    {
        return (string) $this->migrationId;
    }

    public function handle(MediaDisks $disks, LocalMediaRegistry $registry): void
    {
        $migration = StorageMigration::find($this->migrationId);
        if (! $migration || ! in_array($migration->status, ['pending', 'running'], true)) {
            return;
        }

        if ($migration->status === 'pending') {
            // Los archivos antiguos del disco local también se mueven: primero se anotan con su huella.
            $registry->register();
            $migration->update(['status' => 'running', 'started_at' => now(), 'total' => $migration->pendingFiles()->count()]);
        }

        $deadline = microtime(true) + static::$budgetSeconds;
        $target = $migration->target;
        if ($migration->target_storage_config_id && ! $target) {
            $migration->update(['status' => 'failed', 'finished_at' => now()]);

            return;
        }
        $targetDisk = $disks->for($target);

        while (microtime(true) < $deadline) {
            $files = $migration->pendingFiles()->with('storageConfig')
                ->where('id', '>', $migration->last_media_file_id)->orderBy('id')->limit(self::BATCH)->get();
            if ($files->isEmpty()) {
                $migration->update(['status' => 'completed', 'finished_at' => now()]);

                return;
            }

            foreach ($files as $file) {
                // Pausa o cancelación desde el panel: se respeta entre archivo y archivo.
                $status = StorageMigration::whereKey($migration->id)->value('status');
                if ($status !== 'running') {
                    return;
                }
                $this->moveOne($migration, $file, $targetDisk);
                $migration->last_media_file_id = $file->id;
                $migration->save();

                if (microtime(true) >= $deadline) {
                    break;
                }
            }
        }

        // Quedan archivos: otra tanda, para no ocupar el worker por horas.
        self::dispatch($migration->id);
    }

    protected function moveOne(StorageMigration $migration, MediaFile $file, $targetDisk): void
    {
        $source = $file->disk();
        $path = $file->file_path;
        $fromConfigId = $file->storage_config_id;

        try {
            if (! $source->exists($path)) {
                throw new \UnexpectedValueException('El archivo no está en su conexión de origen.');
            }

            if (! $targetDisk->exists($path) || $this->hashOf($targetDisk, $path) !== $file->sha256_hash) {
                $stream = $source->readStream($path);
                try {
                    $targetDisk->writeStream($path, $stream);
                } finally {
                    is_resource($stream) && fclose($stream);
                }
            }

            $copied = $this->hashOf($targetDisk, $path);
            if ($copied !== $file->sha256_hash) {
                $targetDisk->delete($path);
                throw new \UnexpectedValueException('La copia no coincide con el original (SHA-256 distinto); se dejó el original.');
            }

            // Cambia la conexión solo si nadie la cambió mientras tanto.
            $switched = MediaFile::whereKey($file->id)
                ->where(fn ($q) => $fromConfigId === null ? $q->whereNull('storage_config_id') : $q->where('storage_config_id', $fromConfigId))
                ->update(['storage_config_id' => $migration->target_storage_config_id]);

            if ($switched && $migration->delete_source) {
                $source->delete($path);
            }
            $migration->moved++;
            $migration->bytes_moved += (int) ($file->size ?? 0);
        } catch (\UnexpectedValueException $e) {
            $migration->failed++;
            $migration->addError($path, $e->getMessage());
        } catch (Throwable $e) {
            $migration->failed++;
            $migration->addError($path, MediaDisks::explain($e));
        }
    }

    protected function hashOf($disk, string $path): ?string
    {
        $stream = $disk->readStream($path);
        if (! is_resource($stream)) {
            return null;
        }
        $context = hash_init('sha256');
        hash_update_stream($context, $stream);
        fclose($stream);

        return hash_final($context);
    }
}
