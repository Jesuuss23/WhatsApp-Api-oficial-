<?php

namespace App\Jobs;

use App\Models\Message;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ConvertAudioJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected int $messageId;
    protected string $originalPath;

    public function __construct(int $messageId, string $originalPath)
    {
        $this->messageId = $messageId;
        $this->originalPath = $originalPath;
    }

    public function handle(): void
    {
        $originalFullPath = Storage::disk('public')->path($this->originalPath);
        $newPath = str_replace('.webm', '.ogg', $this->originalPath);
        $newFullPath = Storage::disk('public')->path($newPath);

        $command = "ffmpeg -i {$originalFullPath} -c:a libopus -b:a 64k {$newFullPath} 2>&1";
        exec($command, $output, $returnCode);

        if ($returnCode !== 0) {
            Log::error('Error al convertir audio', ['output' => $output]);
            return;
        }

        $attachment = \App\Models\MessageAttachment::where('message_id', $this->messageId)->first();
        if ($attachment) {
            $attachment->update([
                'ruta_archivo' => $newPath,
                'mime_type'    => 'audio/ogg; codecs=opus',
            ]);

            Storage::disk('public')->delete($this->originalPath);
        }
    }
}