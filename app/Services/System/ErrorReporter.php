<?php

namespace App\Services\System;

use App\Models\ErrorReport;
use App\Services\Alerts\AlertService;
use Illuminate\Support\Str;
use Throwable;

/**
 * Guarda cada error agrupado por huella (mismo tipo, archivo y línea) y
 * avisa al administrador: la primera vez que aparece y, si sigue
 * repitiéndose, como máximo una vez por hora.
 */
class ErrorReporter
{
    private static bool $capturing = false;

    public function capture(Throwable $e): void
    {
        // Un error al guardar el error no debe generar otro ni romper la respuesta.
        if (self::$capturing) {
            return;
        }
        self::$capturing = true;

        try {
            $file = Str::after($e->getFile(), base_path().DIRECTORY_SEPARATOR);
            $message = Str::limit(trim($e->getMessage()) ?: class_basename($e), 1000);
            // Los números cambian entre repeticiones (ids, tiempos): no separan errores.
            $fingerprint = hash('sha256', get_class($e).'|'.$file.'|'.$e->getLine().'|'.preg_replace('/\d+/', '#', $message));

            $report = ErrorReport::where('fingerprint', $fingerprint)->first();
            $url = app()->runningInConsole() ? 'consola: '.implode(' ', array_slice($_SERVER['argv'] ?? [], 1, 3)) : request()->fullUrl();

            if ($report) {
                $report->forceFill([
                    'count' => $report->count + 1,
                    'last_seen_at' => now(),
                    'message' => $message,
                    'url' => Str::limit($url, 500, ''),
                    'resolved_at' => null,
                ])->save();
            } else {
                $report = ErrorReport::create([
                    'fingerprint' => $fingerprint,
                    'exception' => Str::limit(get_class($e), 255, ''),
                    'message' => $message,
                    'file' => Str::limit($file, 500, ''),
                    'line' => $e->getLine(),
                    'url' => Str::limit($url, 500, ''),
                    'first_seen_at' => now(),
                    'last_seen_at' => now(),
                ]);
            }

            app(AlertService::class)->send(
                'system_error',
                ($report->count > 1 ? "Error repetido ({$report->count} veces): " : 'Error nuevo: ').class_basename($e),
                "{$message} — {$file}:{$e->getLine()}",
                ['url' => route('system.index', [], false), 'throttle_key' => $fingerprint, 'throttle_minutes' => 60],
            );
        } catch (Throwable) {
            // Sin base de datos o sin caché: queda solo en el log normal.
        } finally {
            self::$capturing = false;
        }
    }
}
