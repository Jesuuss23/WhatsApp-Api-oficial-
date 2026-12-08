<?php

namespace App\Jobs;

use App\Models\AiSetting;
use App\Models\Call;
use App\Models\TelephonySetting;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiEngine;
use App\Services\TranscriptionService;
use App\Support\MediaStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Transcribe la grabación (o el mensaje de voz) con Whisper usando la llave de
 * audios de la IA y, si está activado, la resume con el motor de IA.
 */
class TranscribeCallJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 300;

    /** Whisper acepta archivos de hasta 25 MB. */
    public const MAX_BYTES = 24 * 1024 * 1024;

    public const SUMMARY_PROMPT = 'Resumes llamadas de atención al cliente de una tienda. Escribe en español, en 2 a 5 viñetas cortas: '
        .'qué quería el cliente, qué se le respondió o acordó y el siguiente paso. No inventes nada que no esté en la transcripción.';

    public function __construct(public int $callId) {}

    public function handle(): void
    {
        $call = Call::find($this->callId);
        $path = $call?->recording_path ?: $call?->voicemail_path;
        $ai = AiSetting::current();

        if (! $call || blank($path) || filled($call->transcript) || blank($ai->resolvedTranscriptionKey())) {
            return;
        }

        $text = MediaStore::withLocalPath($path, function (string $local) {
            if (! is_file($local) || filesize($local) > self::MAX_BYTES) {
                return null;
            }

            return app(TranscriptionService::class)->transcribe($local, 'es');
        });

        if (blank($text)) {
            return;
        }

        $call->update(['transcript' => trim($text), 'transcribed_at' => now()]);

        if (TelephonySetting::current()->recording_summarize && filled($ai->resolvedApiKey()) && ! AiBudget::isPaused($ai)) {
            try {
                $summary = app(AiEngine::class)->complete($ai, self::SUMMARY_PROMPT, "Transcripción de la llamada:\n\n".mb_substr($call->transcript, 0, 20000));
                $call->update(['summary' => mb_substr(trim($summary), 0, 4000) ?: null]);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
