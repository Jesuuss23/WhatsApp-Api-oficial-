<?php

namespace App\Console\Commands;

use App\Models\Call;
use App\Models\TelephonySetting;
use App\Support\MediaStore;
use Illuminate\Console\Command;

/**
 * Borra las grabaciones y mensajes de voz más antiguos que el tiempo de
 * retención configurado. La transcripción y el resumen (texto) se conservan.
 */
class PurgeCallRecordingsCommand extends Command
{
    protected $signature = 'telephony:purge-recordings';

    protected $description = 'Borra las grabaciones de llamadas que pasaron el tiempo de retención';

    public function handle(): int
    {
        $days = TelephonySetting::current()->recording_retention_days;
        if (! $days) {
            $this->info('Sin tiempo de retención: no se borra nada.');

            return self::SUCCESS;
        }

        $count = 0;
        Call::where('started_at', '<', now()->subDays($days))
            ->where(fn ($q) => $q->whereNotNull('recording_path')->orWhereNotNull('voicemail_path'))
            ->chunkById(200, function ($calls) use (&$count) {
                foreach ($calls as $call) {
                    $paths = array_filter([$call->recording_path, $call->voicemail_path]);
                    // Primero se suelta la referencia; luego el archivo se borra si nadie más lo usa.
                    $call->update(['recording_path' => null, 'voicemail_path' => null, 'recording_url' => null, 'voicemail_url' => null]);
                    foreach ($paths as $path) {
                        MediaStore::release($path);
                    }
                    $count++;
                }
            });

        $this->info("Grabaciones borradas: {$count}.");

        return self::SUCCESS;
    }
}
