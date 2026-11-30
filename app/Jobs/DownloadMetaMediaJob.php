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

        $config  = \App\Services\WhatsApp\WhatsAppConfig::resolve();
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

        // ============================================================
        // 5. NUEVO: TRANSCRIBIR AUTOMÁTICAMENTE SI ES UN AUDIO
        // ============================================================
        if ($this->type === 'audio') {
            try {
                // Reemplaza esto con la llamada real a tu servicio/clase de transcripción
                // Ejemplo: $transcribedText = app(\App\Services\TranscriptionService::class)->transcribe($path);
                
                $fullPath = Storage::disk('public')->path($path);
                
                // Si usas un servicio propio o la API de OpenAI Whisper directa:
                $responseTranscription = Http::withToken(config('services.openai.api_key'))
                    ->attach('file', file_get_contents($fullPath), $filename)
                    ->post('https://api.openai.com/v1/audio/transcriptions', [
                        'model' => 'whisper-1',
                        'language' => 'es',
                    ]);

                if ($responseTranscription->successful()) {
                    $transcribedText = $responseTranscription->json('text');
                    
                    // Actualizamos el cuerpo del mensaje con la transcripción
                    $message->update([
                        'texto_cuerpo' => $transcribedText,
                    ]);
                }
            } catch (\Exception $e) {
                Log::error("Error transcribiendo audio automáticamente: " . $e->getMessage());
            }
        }

        // 6. Emitir el evento de mensaje recibido con los datos actualizados
        $message->refresh(); // Cargar la transcripción y el attachment recién creados
        $attachment = $message->attachments->first();

        $payload = [
            'id'              => $message->id,
            'conversation_id' => $message->conversation_id,
            'body'            => $message->texto_cuerpo, // 👈 ¡Aquí viajará el texto traducido del audio!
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