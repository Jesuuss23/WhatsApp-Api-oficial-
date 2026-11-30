<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TranscriptionService
{
    protected string $apiKey;
    protected string $baseUrl;

    public function __construct(?string $apiKey = null)
    {
        $this->apiKey  = (string) ($apiKey ?? \App\Models\AiSetting::current()->resolvedTranscriptionKey());
        $this->baseUrl = 'https://api.openai.com/v1/audio/transcriptions';
    }

    /**
     * Transcribe un archivo de audio usando Whisper.
     *
     * @param string $filePath Ruta absoluta del archivo
     * @param string|null $language Código de idioma ('es', 'en', etc.)
     * @return string|null
     */
    public function transcribe(string $filePath, ?string $language = 'es'): ?string
    {
        if (!file_exists($filePath)) {
            Log::error('Archivo de audio no encontrado para transcripción', ['path' => $filePath]);
            return null;
        }

        try {
            $response = Http::withToken($this->apiKey)
                ->attach(
                    'file',
                    file_get_contents($filePath),
                    basename($filePath)
                )
                ->post($this->baseUrl, [
                    'model'           => 'whisper-1',
                    'language'        => $language,
                    'response_format' => 'json',
                ]);

            if ($response->successful()) {
                return $response->json('text');
            }

            Log::error('Error en Whisper API', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);
            return null;
        } catch (\Exception $e) {
            Log::error('Excepción al transcribir audio', ['error' => $e->getMessage()]);
            return null;
        }
    }
}