<?php

namespace App\Jobs;

use App\Models\Message;
use App\Events\MessageReceived;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class DownloadMetaMediaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected int $messageId;
    protected string $mediaId;
    protected string $type;

    public function __construct(int $messageId, string $mediaId, string $type)
    {
        $this->messageId = $messageId;
        $this->mediaId   = $mediaId;
        $this->type      = $type;
    }

    public function handle(): void
    {
        $message = Message::with('attachments')->find($this->messageId);
        if (!$message) {
            return;
        }

        $line    = $message->whatsapp_account_id ? \App\Models\WhatsAppAccount::find($message->whatsapp_account_id) : null;
        $config  = \App\Services\WhatsApp\WhatsAppConfig::forAccount($line);
        $token   = $config->accessToken;
        $baseUrl = $config->baseUrl();

        // Messenger e Instagram mandan la URL del archivo en lugar de un id de WhatsApp.
        $direct = str_starts_with($this->mediaId, 'https://');
        $fileKey = $direct ? substr(sha1($this->mediaId), 0, 24) : $this->mediaId;

        if ($direct && ! self::isMetaCdn($this->mediaId)) {
            Log::warning('URL de archivo fuera de los servidores de Meta, no se descarga', ['message_id' => $this->messageId]);
            return;
        }

        if ($direct) {
            $downloadUrl = $this->mediaId;
            $mimeType = null;
            $fileSize = null;
        } else {
            // 1. Obtener metadata del media
            $response = Http::withToken($token)->get($baseUrl . $this->mediaId);
            if ($response->failed()) {
                Log::error('Error al obtener metadata del media', ['media_id' => $this->mediaId]);
                return;
            }

            $mediaData   = $response->json();
            $downloadUrl = $mediaData['url'] ?? null;
            $mimeType    = $mediaData['mime_type'] ?? null;
            $fileSize    = $mediaData['file_size'] ?? null;
        }

        if (!$downloadUrl) {
            Log::error('URL de descarga no encontrada', ['media_id' => $this->mediaId]);
            return;
        }

        // 2. Descargar el archivo
        $fileResponse = $direct ? Http::timeout(60)->get($downloadUrl) : Http::withToken($token)->get($downloadUrl);
        if ($fileResponse->failed()) {
            Log::error('Error al descargar el archivo', ['media_id' => $fileKey]);
            return;
        }
        if ($direct) {
            $mimeType = strtok((string) $fileResponse->header('Content-Type'), ';') ?: null;
            $fileSize = strlen($fileResponse->body());
        }

        // 3. Determinar extensión y guardar
        $extension = $this->getExtensionFromMime($mimeType, $this->type);
        // Por contenido: el mismo archivo recibido varias veces queda una sola vez en disco.
        $path = \App\Support\MediaStore::putContents($fileResponse->body(), \App\Support\MediaStore::OFFICIAL, 'received/'.$this->type.'s', $extension);
        $nombreOriginal = $this->type . '_' . $fileKey . '.' . $extension;

        // 4. Guardar registro de attachment
        \App\Models\MessageAttachment::create([
            'message_id'      => $this->messageId,
            'meta_media_id'   => $direct ? null : $this->mediaId,
            'ruta_archivo'    => $path,
            'nombre_original' => $nombreOriginal,
            'mime_type'       => $mimeType,
            'tamano_bytes'    => $fileSize,
        ]);

        // 5. Transcribir notas de voz para que la IA y los asesores las lean.
        $aiSettings = \App\Models\AiSetting::current();
        if ($this->type === 'audio' && $aiSettings->read_audio_enabled) {
            $key = $aiSettings->resolvedTranscriptionKey();
            if ($key) {
                $text = \App\Support\MediaStore::withLocalPath($path, fn (string $local) => (new \App\Services\TranscriptionService($key))->transcribe($local));
                if (filled($text)) {
                    $message->update(['texto_cuerpo' => $text, 'transcripcion' => trim($text)]);
                }
            }
        }

        // 6. Emitir el evento de mensaje recibido con los datos actualizados
        $message->refresh(); // Cargar la transcripción y el attachment recién creados
        $attachment = $message->attachments->first();

        $payload = [
            'id'              => $message->id,
            'conversation_id' => $message->conversation_id,
            'body'            => $message->texto_cuerpo,
            'tipo'            => $message->tipo,
            'from'            => $message->direccion === 'incoming' ? 'contact' : 'agent',
            'time'            => $message->created_at->format('H:i'),
            'status'          => $message->estado,
            'attachment'      => $attachment ? [
                'tipo_archivo' => $message->tipo,
                'ruta'         => $attachment->ruta_archivo,
                'mime_type'    => $attachment->mime_type,
                'url'          => \App\Support\MediaStore::url($attachment->ruta_archivo),
            ] : null,
            'location'   => $message->location ? [
                'latitud'         => $message->location->latitud,
                'longitud'        => $message->location->longitud,
                'nombre_lugar'    => $message->location->nombre_lugar,
                'direccion_lugar' => $message->location->direccion_lugar,
            ] : null,
        ];

        event(new MessageReceived($payload)); 
    }

    private function getExtensionFromMime(?string $mimeType, string $type): string
    {
        $map = [
            'image/jpeg'             => 'jpg',
            'image/png'              => 'png',
            'image/webp'             => 'webp',
            'audio/ogg; codecs=opus' => 'ogg',
            'audio/mp4'              => 'm4a',
            'audio/mpeg'             => 'mp3',
            'video/mp4'              => 'mp4',
        ];

        if ($mimeType && isset($map[$mimeType])) {
            return $map[$mimeType];
        }

        $defaults = [
            'audio'    => 'ogg',
            'video'    => 'mp4',
            'image'    => 'jpg',
            'document' => 'pdf',
            'sticker'  => 'webp',
        ];

        return $defaults[$type] ?? 'bin';
    }

    /** Solo se descargan archivos de los servidores de Meta (fbcdn, fbsbx, cdninstagram). */
    public static function isMetaCdn(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return collect(['fbcdn.net', 'fbsbx.com', 'cdninstagram.com', 'facebook.com', 'instagram.com'])
            ->contains(fn ($d) => $host === $d || str_ends_with($host, '.'.$d));
    }
}
