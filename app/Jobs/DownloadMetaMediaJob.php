<?php

namespace App\Jobs;

use App\Models\Message;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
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
        $message = Message::find($this->messageId);
        if (!$message) {
            return;
        }

        $token  = config('services.whatsapp.token');
        $baseUrl = config('services.whatsapp.api_base_url');

        $response = Http::withToken($token)
            ->get($baseUrl . $this->mediaId);

        if ($response->failed()) {
            \Log::error('Error al obtener metadata del media', ['media_id' => $this->mediaId]);
            return;
        }

        $mediaData = $response->json();
        $downloadUrl = $mediaData['url'] ?? null;
        $mimeType    = $mediaData['mime_type'] ?? null;
        $fileSize    = $mediaData['file_size'] ?? null;

        if (!$downloadUrl) {
            \Log::error('URL de descarga no encontrada', ['media_id' => $this->mediaId]);
            return;
        }

        $fileResponse = Http::withToken($token)->get($downloadUrl);

        if ($fileResponse->failed()) {
            \Log::error('Error al descargar el archivo', ['media_id' => $this->mediaId]);
            return;
        }

        $extension = $this->getExtensionFromMime($mimeType, $this->type);

        $folder = 'whatsapp/' . $this->type . 's';
        $filename = $this->mediaId . '.' . $extension;
        $path = $folder . '/' . $filename;

        Storage::disk('public')->put($path, $fileResponse->body());

        \App\Models\MessageAttachment::create([
            'message_id'    => $this->messageId,
            'meta_media_id' => $this->mediaId,
            'ruta_archivo'  => $path,
            'mime_type'     => $mimeType,
            'tamano_bytes'  => $fileSize,
        ]);
    }

    private function getExtensionFromMime(?string $mimeType, string $type): string
    {
        $map = [
            'image/jpeg'     => 'jpg',
            'image/png'      => 'png',
            'image/webp'     => 'webp',
            'audio/ogg; codecs=opus' => 'ogg',
            'audio/mp4'      => 'm4a',
            'audio/mpeg'     => 'mp3',
            'audio/ogg'      => 'ogg',
            'video/mp4'      => 'mp4',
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