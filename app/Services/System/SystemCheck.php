<?php

namespace App\Services\System;

use App\Models\ErrorReport;
use App\Models\SystemBackup;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Revisión de la instalación: ¿está todo lo que producción necesita?
 * La usan `php artisan system:check` y la pantalla Sistema.
 * Cada chequeo devuelve ok | warn | fail con un mensaje en español.
 */
class SystemCheck
{
    public const HEARTBEAT_MINUTES = 3;

    /** @return array<string, array{label: string, status: string, message: string}> */
    public function run(): array
    {
        return [
            'app' => $this->guard('Configuración', fn () => $this->app()),
            'database' => $this->guard('Base de datos', fn () => $this->database()),
            'cache' => $this->guard('Caché y bloqueos', fn () => $this->cache()),
            'scheduler' => $this->guard('Programador de tareas', fn () => $this->heartbeat('heartbeat:scheduler', 'El scheduler no corre. Agrega la línea de cron de docs/despliegue.md.')),
            'queue' => $this->guard('Cola de trabajos', fn () => $this->queue()),
            'storage' => $this->guard('Archivos', fn () => $this->storage()),
            'backups' => $this->guard('Copias de seguridad', fn () => $this->backups()),
            'two_factor' => $this->guard('Verificación en dos pasos', fn () => $this->twoFactor()),
            'errors' => $this->guard('Errores', fn () => $this->errors()),
        ];
    }

    private function app(): array
    {
        $problems = [];
        if (blank(config('app.key'))) {
            return ['fail', 'Falta APP_KEY: ejecuta php artisan key:generate.'];
        }
        if (app()->environment('production')) {
            if (config('app.debug')) {
                return ['fail', 'APP_DEBUG está activo en producción: muestra detalles internos a cualquiera.'];
            }
            if (! str_starts_with((string) config('app.url'), 'https://')) {
                $problems[] = 'APP_URL no usa https';
            }
            if (! config('session.secure')) {
                $problems[] = 'SESSION_SECURE_COOKIE=false';
            }
            if (config('logging.channels.'.config('logging.default').'.level') === 'debug' || env('LOG_LEVEL') === 'debug') {
                $problems[] = 'LOG_LEVEL=debug llena el disco';
            }
        } else {
            $problems[] = 'APP_ENV='.app()->environment().' (en el VPS debe ser production)';
        }

        return $problems ? ['warn', ucfirst(implode('; ', $problems)).'.'] : ['ok', 'Producción, sin modo depuración y con https.'];
    }

    private function database(): array
    {
        DB::select('select 1');
        $driver = DB::connection()->getDriverName();
        $ran = DB::table('migrations')->pluck('migration')->all();
        $files = collect(glob(database_path('migrations/*.php')))->map(fn ($f) => basename($f, '.php'));
        $pending = $files->diff($ran)->count();

        if ($pending) {
            return ['fail', "Hay {$pending} migraciones sin aplicar: php artisan migrate --force."];
        }

        return in_array($driver, ['mysql', 'mariadb'], true)
            ? ['ok', 'MySQL conectado y migraciones al día.']
            : ['warn', "La base usa {$driver}; en producción se recomienda MySQL 8."];
    }

    private function cache(): array
    {
        $store = config('cache.default');
        $key = 'system-check:'.uniqid();
        Cache::put($key, 'ok', 10);
        $ok = Cache::get($key) === 'ok';
        Cache::forget($key);
        if (! $ok) {
            return ['fail', "La caché ({$store}) no guarda datos."];
        }

        return $store === 'redis'
            ? ['ok', 'Redis responde.']
            : ['warn', "La caché usa {$store}; con tráfico conviene Redis (CACHE_STORE=redis)."];
    }

    private function queue(): array
    {
        $driver = config('queue.default');
        if ($driver === 'sync') {
            return ['fail', 'QUEUE_CONNECTION=sync: la IA y los envíos bloquean cada petición.'];
        }
        [$status, $message] = $this->heartbeat('heartbeat:queue', 'El worker no procesa la cola. Revisa Supervisor (docs/despliegue.md).');
        $size = \App\Services\Alerts\HealthMonitor::queueSize();
        $failed = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count() : 0;
        $extra = ($size !== null ? " {$size} en espera." : '').($failed ? " {$failed} fallidos en 24 h." : '');

        if ($status === 'ok' && $driver !== 'redis') {
            return ['warn', "Funciona, pero usa {$driver}; se recomienda Redis.{$extra}"];
        }
        if ($status === 'ok' && $failed) {
            return ['warn', $message.$extra];
        }

        return [$status, $message.$extra];
    }

    private function heartbeat(string $key, string $failMessage): array
    {
        $last = (int) Cache::get($key, 0);
        if (! $last) {
            return ['fail', 'Sin señales todavía. '.$failMessage];
        }
        $ago = now()->getTimestamp() - $last;
        if ($ago > self::HEARTBEAT_MINUTES * 60) {
            return ['fail', 'Última señal hace '.intdiv($ago, 60).' min. '.$failMessage];
        }

        return ['ok', "Última señal hace {$ago} s."];
    }

    private function storage(): array
    {
        $public = storage_path('app/public');
        if (! is_dir($public) || ! is_writable($public)) {
            return ['fail', 'No se puede escribir en storage/app/public (permisos del usuario www-data).'];
        }
        if (! file_exists(public_path('storage'))) {
            return ['fail', 'Falta el enlace public/storage: php artisan storage:link.'];
        }
        $free = @disk_free_space(storage_path());
        if ($free !== false && $free < 2 * 1024 ** 3) {
            return ['warn', sprintf('Quedan %.1f GB libres en el disco.', $free / 1024 ** 3)];
        }

        return ['ok', 'Se puede escribir y el enlace público existe.'];
    }

    private function backups(): array
    {
        $last = SystemBackup::lastGood();
        $failed = SystemBackup::where('status', 'failed')->where('created_at', '>=', now()->subDay())->latest('id')->first();
        if (! $last) {
            return [$failed ? 'fail' : 'warn', $failed ? 'La última copia falló: '.$failed->error : 'Todavía no hay copias. Se hacen cada día a las 3:00.'];
        }
        if ($last->created_at->lt(now()->subHours(26))) {
            return ['fail', 'La última copia buena es del '.$last->created_at->timezone('America/Lima')->format('d/m H:i').'.'];
        }
        if ($last->disk === 'backups' || config("filesystems.disks.{$last->disk}.driver") === 'local') {
            return ['warn', 'Hay copia de hoy, pero está en el mismo servidor. Usa BACKUP_DISK=s3 para sobrevivir a la pérdida del VPS.'];
        }

        return ['ok', 'Última copia: '.$last->created_at->timezone('America/Lima')->format('d/m H:i').' en '.$last->disk.'.'];
    }

    private function twoFactor(): array
    {
        $roles = (array) config('security.two_factor_roles');
        $missing = User::where('activo', true)->whereHas('rol', fn ($q) => $q->whereIn('nombre', $roles))
            ->whereNull('two_factor_confirmed_at')->count();

        return $missing
            ? ['warn', "{$missing} usuario(s) con rol ".implode(' o ', $roles).' aún no lo configuran (se les pedirá al entrar).']
            : ['ok', 'Todos los usuarios que lo requieren lo tienen activo.'];
    }

    private function errors(): array
    {
        $recent = ErrorReport::whereNull('resolved_at')->where('last_seen_at', '>=', now()->subDay())->count();
        $sentry = filled(config('sentry.dsn')) ? ' Sentry conectado.' : '';

        return $recent
            ? ['warn', "{$recent} error(es) distintos en las últimas 24 h.{$sentry}"]
            : ['ok', 'Sin errores en las últimas 24 h.'.$sentry];
    }

    private function guard(string $label, callable $check): array
    {
        try {
            [$status, $message] = $check();
        } catch (\Throwable $e) {
            [$status, $message] = ['fail', 'No se pudo revisar: '.\Illuminate\Support\Str::limit($e->getMessage(), 200)];
        }

        return ['label' => $label, 'status' => $status, 'message' => $message];
    }
}
