<?php

namespace App\Services;

use App\Models\AiSetting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Transcribe audios con respaldo automático entre proveedores:
 * Groq (llave gsk_…), OpenAI Whisper y Gemini. Si uno no tiene llave o
 * falla (cuota agotada, 429, error de red), se intenta el siguiente.
 */
class TranscriptionService
{
    public const OPENAI_URL = 'https://api.openai.com/v1/audio/transcriptions';

    public const GROQ_URL = 'https://api.groq.com/openai/v1/audio/transcriptions';

    public const GEMINI_URL = 'https://generativelanguage.googleapis.com/v1beta/models/';

    public const GEMINI_PROMPT = 'Transcribe literalmente este audio en español, sin agregar explicaciones ni comillas';

    /** @var array<string, string> proveedor => llave, en orden de intento */
    protected array $keys;

    /**
     * @param  array<string, string>|string|null  $keys  Sin argumento usa las llaves de Ajustes de IA.
     *                                                   Una llave suelta se reconoce por su prefijo.
     */
    public function __construct(array|string|null $keys = null)
    {
        if (is_string($keys)) {
            $keys = array_filter([AiSetting::transcriptionProviderFor($keys) => $keys]);
        }
        $this->keys = $keys ?? AiSetting::current()->transcriptionKeys();
    }

    /**
     * @param  string  $filePath  Ruta absoluta del archivo
     * @param  string|null  $language  Código de idioma ('es', 'en', etc.)
     */
    public function transcribe(string $filePath, ?string $language = 'es'): ?string
    {
        if (! file_exists($filePath)) {
            Log::error('Archivo de audio no encontrado para transcripción', ['path' => $filePath]);

            return null;
        }
        if ($this->keys === []) {
            Log::warning('No hay llave de OpenAI, Groq ni Gemini para transcribir audios.');

            return null;
        }

        $failed = [];
        foreach ($this->keys as $provider => $key) {
            try {
                $text = match ($provider) {
                    'groq' => $this->whisper(self::GROQ_URL, $key, 'whisper-large-v3-turbo', $filePath, $language),
                    'openai' => $this->whisper(self::OPENAI_URL, $key, 'whisper-1', $filePath, $language),
                    'gemini' => $this->gemini($key, $filePath),
                    default => null,
                };
            } catch (\Throwable $e) {
                $text = null;
                $failed[] = $provider;
                Log::warning('Transcripción: falló '.$provider, ['error' => $e->getMessage()]);

                continue;
            }

            if (filled($text)) {
                if ($failed) {
                    Log::info('Transcripción con respaldo', ['provider' => $provider, 'failed' => $failed]);
                }

                return trim($text);
            }
            $failed[] = $provider;
        }

        Log::error('No se pudo transcribir el audio con ningún proveedor', ['failed' => $failed]);

        return null;
    }

    private function whisper(string $url, string $key, string $model, string $filePath, ?string $language): ?string
    {
        $response = Http::withToken($key)->timeout(120)
            ->attach('file', file_get_contents($filePath), basename($filePath))
            ->post($url, array_filter([
                'model' => $model,
                'language' => $language,
                'response_format' => 'json',
            ]));

        return $this->ok($response, $model) ? $response->json('text') : null;
    }

    private function gemini(string $key, string $filePath): ?string
    {
        $model = (string) config('services.gemini.transcription_model', 'gemini-2.5-flash');
        $response = Http::withHeaders(['x-goog-api-key' => $key])->timeout(120)
            ->post(self::GEMINI_URL.rawurlencode($model).':generateContent', [
                'contents' => [[
                    'role' => 'user',
                    'parts' => [
                        ['text' => self::GEMINI_PROMPT],
                        ['inline_data' => ['mime_type' => self::mimeType($filePath), 'data' => base64_encode(file_get_contents($filePath))]],
                    ],
                ]],
                'generationConfig' => ['temperature' => 0],
            ]);

        if (! $this->ok($response, $model)) {
            return null;
        }

        return collect($response->json('candidates.0.content.parts') ?? [])->pluck('text')->filter()->implode('');
    }

    private function ok(Response $response, string $model): bool
    {
        if ($response->successful()) {
            return true;
        }
        Log::warning('Transcripción: '.$model.' respondió '.$response->status(), ['body' => mb_substr($response->body(), 0, 500)]);

        return false;
    }

    /** Tipo MIME del audio para Gemini, por extensión (las notas de voz de WhatsApp son ogg/opus). */
    public static function mimeType(string $filePath): string
    {
        return match (strtolower(pathinfo($filePath, PATHINFO_EXTENSION))) {
            'ogg', 'oga', 'opus' => 'audio/ogg',
            'mp3', 'mpeg', 'mpga' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'm4a', 'mp4', 'aac' => 'audio/mp4',
            'flac' => 'audio/flac',
            'webm' => 'audio/webm',
            default => (($mime = @mime_content_type($filePath)) && str_starts_with($mime, 'audio/')) ? $mime : 'audio/ogg',
        };
    }
}
