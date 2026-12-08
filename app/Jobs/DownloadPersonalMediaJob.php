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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Archivo de un mensaje de un número personal (Evolution): foto, audio o nota
 * de voz, video, documento o sticker, recibido o enviado desde el celular.
 *
 * Si el webhook ya trajo el archivo (base64) se guarda al momento. Si no, se
 * pide a Evolution con el mensaje completo (key + message), así puede
 * descifrarlo aunque el servidor no guarde mensajes. Los audios se transcriben.
 */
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

    /** Mensaje original de Evolution (sin el base64), para pedir el archivo. */
    public static function rememberRaw(string $evolutionId, array $item): void
    {
        $raw = array_filter(['key' => $item['key'] ?? null, 'message' => $item['message'] ?? null]);
        unset($raw['message']['base64']);
        Cache::put('evo-raw:'.$evolutionId, $raw, now()->addDay());

        // El archivo que ya vino en el aviso (hasta 8 MB) queda a mano unos minutos.
        $base64 = $item['message']['base64'] ?? null;
        if (is_string($base64) && $base64 !== '' && strlen($base64) <= 8 * 1024 * 1024) {
            Cache::put('evo-b64:'.$evolutionId, $base64, now()->addMinutes(15));
        }
    }

    public function handle(EvolutionClient $client): void
    {
        $message = Message::find($this->messageId);
        $account = PersonalAccount::find($this->accountId);
        if (! $message || ! $account || $message->attachments()->exists()) {
            return;
        }

        $raw = Cache::get('evo-raw:'.$this->evolutionMessageId) ?? ['key' => ['id' => $this->evolutionMessageId]];
        if ($inline = Cache::pull('evo-b64:'.$this->evolutionMessageId)) {
            $node = collect((array) ($raw['message'] ?? []))->first(fn ($v) => is_array($v) && isset($v['mimetype']));
            if (self::store($message, $inline, $node['mimetype'] ?? null, $node['fileName'] ?? null)) {
                return;
            }
        }
        $media = $client->mediaBase64($account, $raw);
        if (! self::store($message, (string) $media['base64'], $media['mimetype'], $media['fileName'])) {
            Log::warning('Evolution no devolvió el archivo del mensaje', ['message_id' => $this->messageId]);
        }
    }

    /**
     * Guarda el archivo del mensaje y avisa a la bandeja. Devuelve false si el base64 no sirve.
     */
    public static function store(Message $message, string $base64, ?string $mimetype, ?string $fileName): bool
    {
        if ($message->attachments()->exists()) {
            return true;
        }
        if (str_starts_with($base64, 'data:')) {
            $base64 = substr($base64, strpos($base64, ',') + 1);
        }
        $contents = $base64 !== '' ? base64_decode($base64, true) : false;
        if ($contents === false || $contents === '') {
            return false;
        }

        $type = $message->tipo;
        $mime = $mimetype ? strtolower(trim(strtok($mimetype, ';'))) : null;
        $extension = self::extension($mime, $type, $fileName);
        $folder = $message->direccion === 'incoming' ? 'received' : 'sent';
        $path = MediaStore::putContents($contents, MediaStore::EVOLUTION, $folder.'/'.$type.'s', $extension);

        MessageAttachment::create([
            'message_id' => $message->id,
            'ruta_archivo' => $path,
            'nombre_original' => $fileName ? mb_substr(basename($fileName), 0, 255) : $type.'_'.$message->id.'.'.$extension,
            'mime_type' => $mime ?: self::mimeFor($extension),
            'tamano_bytes' => strlen($contents),
        ]);

        event(new MessageReceived(MessagePresenter::toArray($message->fresh()->load('attachments'))));

        // Las notas de voz se transcriben: la IA y los asesores leen el texto.
        if ($type === 'audio' && $message->direccion === 'incoming') {
            TranscribeMessageAudioJob::dispatch($message->id);
        }

        return true;
    }

    public static function extension(?string $mime, string $type, ?string $fileName = null): string
    {
        $fromName = $fileName ? strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) : '';
        if ($fromName !== '' && preg_match('/^[a-z0-9]{1,8}$/', $fromName)) {
            return $fromName;
        }

        return match ($mime) {
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
            'audio/ogg', 'audio/opus' => 'ogg', 'audio/mp4', 'audio/aac', 'audio/x-m4a' => 'm4a', 'audio/mpeg' => 'mp3', 'audio/webm' => 'webm',
            'video/mp4' => 'mp4', 'application/pdf' => 'pdf',
            default => ['audio' => 'ogg', 'video' => 'mp4', 'image' => 'jpg', 'document' => 'pdf', 'sticker' => 'webp'][$type] ?? 'bin',
        };
    }

    /** Tipo de archivo cuando Evolution no lo manda (el navegador lo necesita para reproducir). */
    private static function mimeFor(string $extension): ?string
    {
        return ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4',
            'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4', 'pdf' => 'application/pdf'][$extension] ?? null;
    }
}
