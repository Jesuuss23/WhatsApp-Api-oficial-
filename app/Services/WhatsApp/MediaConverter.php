<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Log;
use App\Support\MediaStore;
use Illuminate\Support\Str;

/**
 * Convierte audio y video grabados en el navegador a formatos que WhatsApp acepta
 * (audio OGG/Opus, video MP4/H.264). Se ejecuta dentro del job de envío, nunca en la petición web.
 */
class MediaConverter
{
    /**
     * @return array{0: string, 1: ?string} [ruta final, mime final]
     */
    public function prepare(string $type, string $path, ?string $mime = null): array
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if ($type === 'audio' && ($extension === 'webm' || str_contains((string) $mime, 'webm'))) {
            return $this->convert($path, 'ogg', ['-c:a', 'libopus', '-b:a', '64k'], 'audio/ogg', $mime);
        }

        if ($type === 'video' && $extension !== 'mp4') {
            return $this->convert($path, 'mp4', ['-c:v', 'libx264', '-preset', 'fast', '-crf', '23', '-c:a', 'aac', '-b:a', '128k'], 'video/mp4', $mime);
        }

        return [$path, $mime];
    }

    protected function convert(string $path, string $toExtension, array $args, string $toMime, ?string $mime): array
    {
        $targetPath = preg_replace('/\.[^.\/]+$/', '', $path).'.'.$toExtension;

        // Ya convertido antes (por ejemplo, el mismo audio reenviado): se reutiliza.
        if ($targetPath !== $path && MediaStore::exists($targetPath)) {
            return [$targetPath, $toMime];
        }

        // ffmpeg trabaja con archivos locales: si el original está en S3 / R2 se
        // descarga a una carpeta temporal, y el resultado también se escribe en
        // una temporal antes de guardarlo. Ambas se borran al terminar.
        return MediaStore::withLocalPath($path, function (string $source) use ($path, $targetPath, $toExtension, $args, $toMime, $mime) {
            $target = sys_get_temp_dir().'/crm-convert-'.Str::random(20).'.'.$toExtension;
            try {
                $command = array_merge(['ffmpeg', '-y', '-i', $source], $args, [$target]);
                exec(implode(' ', array_map('escapeshellarg', $command)).' 2>&1', $output, $code);

                if ($code === 0 && is_file($target) && filesize($target) > 0) {
                    // El original no se borra: otros mensajes (reenvíos, el mismo archivo recibido dos veces) lo usan.
                    MediaStore::storeFileAt($targetPath, $target, $toMime);

                    return [$targetPath, $toMime];
                }

                Log::warning('FFmpeg no pudo convertir el archivo; se envía el original', [
                    'path' => $path,
                    'code' => $code,
                    'output' => array_slice($output, -5),
                ]);

                return [$path, $mime];
            } finally {
                if (is_file($target)) {
                    @unlink($target);
                }
            }
        });
    }
}
