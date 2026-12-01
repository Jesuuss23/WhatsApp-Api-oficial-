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

        if (!$downloadUrl) {
            Log::error('URL de descarga no encontrada', ['media_id' => $this->mediaId]);
            return;
        }

        // 2. Descargar el archivo
        $fileResponse = Http::withToken($token)->get($downloadUrl);
        if ($fileResponse->failed()) {
            Log::error('Error al descargar el archivo', ['media_id' => $this->mediaId]);
            return;
        }

        // 3. Determinar extensión y guardar
        $extension = $this->getExtensionFromMime($mimeType, $this->type);
        $folder    = 'whatsapp/' . $this->type . 's';
        $filename  = $this->mediaId . '.' . $extension;
        $path      = $folder . '/' . $filename;

        Storage::disk('public')->put($path, $fileResponse->body());
        $nombreOriginal = $this->type . '_' . $this->mediaId . '.' . $extension;

        // 4. Guardar registro de attachment
        \App\Models\MessageAttachment::create([
            'message_id'      => $this->messageId,
            'meta_media_id'   => $this->mediaId,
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
                $text = (new \App\Services\TranscriptionService($key))
                    ->transcribe(Storage::disk('public')->path($path));
                if (filled($text)) {
                    $message->update(['texto_cuerpo' => $text]);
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
                'url'          => asset('storage/' . $attachment->ruta_archivo),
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
}