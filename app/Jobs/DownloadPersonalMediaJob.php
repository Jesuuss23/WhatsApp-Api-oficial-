<?php

namespace App\Jobs;

use App\Events\MessageReceived;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\PersonalAccount;
use App\Services\Evolution\EvolutionClient;
use App\Support\MediaStore;
use App\Support\MessagePresenter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/** Descarga el archivo de un mensaje recibido en un número personal (Evolution). */
class DownloadPersonalMediaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public array $backoff = [15, 60];

    public function __construct(
        public int $messageId,
        public int $accountId,
        public string $evolutionMessageId,
    ) {}

    public function handle(EvolutionClient $client): void
    {
        $message = Message::find($this->messageId);
        $account = PersonalAccount::find($this->accountId);
        if (! $message || ! $account || $message->attachments()->exists()) {
            return;
        }

        $media = $client->mediaBase64($account, $this->evolutionMessageId);
        $raw = (string) $media['base64'];
        if (str_starts_with($raw, 'data:')) {
            $raw = substr($raw, strpos($raw, ',') + 1);
        }
        $contents = $raw !== '' ? base64_decode($raw, true) : false;
        if ($contents === false || $contents === '') {
            Log::warning('Evolution no devolvió el archivo del mensaje', ['message_id' => $this->messageId]);

            return;
        }

        $type = $message->tipo;
        $mime = $media['mimetype'] ? strtolower(trim(strtok($media['mimetype'], ';'))) : null;
        $extension = self::extension($mime, $type, $media['fileName']);
        $path = MediaStore::putContents($contents, MediaStore::EVOLUTION, 'received/'.$type.'s', $extension);

        MessageAttachment::create([
            'message_id' => $message->id,
            'ruta_archivo' => $path,
            'nombre_original' => $media['fileName'] ? mb_substr(basename($media['fileName']), 0, 255) : $type.'_'.$message->id.'.'.$extension,
            'mime_type' => $mime,
            'tamano_bytes' => strlen($contents),
        ]);

        event(new MessageReceived(MessagePresenter::toArray($message->fresh()->load('attachments'))));
    }

    public static function extension(?string $mime, string $type, ?string $fileName = null): string
    {
        $fromName = $fileName ? strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) : '';
        if ($fromName !== '' && preg_match('/^[a-z0-9]{1,8}$/', $fromName)) {
            return $fromName;
        }

        return match ($mime) {
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
            'audio/ogg' => 'ogg', 'audio/mp4' => 'm4a', 'audio/mpeg' => 'mp3',
            'video/mp4' => 'mp4', 'application/pdf' => 'pdf',
            default => ['audio' => 'ogg', 'video' => 'mp4', 'image' => 'jpg', 'document' => 'pdf', 'sticker' => 'webp'][$type] ?? 'bin',
        };
    }
}
