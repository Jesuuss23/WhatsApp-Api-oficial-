<?php

namespace App\Support;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Registro de auditoría: quién hizo qué cambio sensible y desde dónde.
 */
class Audit
{
    /** Campos que nunca se guardan en el registro. */
    protected const HIDDEN = ['password', 'remember_token', 'token', 'secret', 'app_secret', 'api_key'];

    public static function log(string $action, ?Model $subject = null, array $changes = []): void
    {
        try {
            $request = request();

            AuditLog::create([
                'user_id'        => auth()->id(),
                'action'         => $action,
                'auditable_type' => $subject?->getMorphClass(),
                'auditable_id'   => $subject?->getKey(),
                'changes'        => self::sanitize($changes) ?: null,
                'ip_address'     => $request?->ip(),
                'user_agent'     => $request ? substr((string) $request->userAgent(), 0, 255) : null,
            ]);
        } catch (\Throwable $e) {
            // La auditoría nunca debe romper la acción principal.
            Log::error('No se pudo registrar auditoría: '.$e->getMessage());
        }
    }

    /**
     * Cambios de un modelo recién guardado (antes => después), sin campos sensibles.
     */
    public static function diff(Model $model): array
    {
        $changes = [];

        foreach ($model->getChanges() as $key => $value) {
            if ($key === 'updated_at') {
                continue;
            }
            $changes[$key] = ['antes' => $model->getPrevious()[$key] ?? null, 'despues' => $value];
        }

        return $changes;
    }

    protected static function sanitize(array $changes): array
    {
        foreach ($changes as $key => $value) {
            if (in_array($key, self::HIDDEN, true)) {
                $changes[$key] = '[oculto]';
            } elseif (is_array($value)) {
                $changes[$key] = self::sanitize($value);
            }
        }

        return $changes;
    }
}
