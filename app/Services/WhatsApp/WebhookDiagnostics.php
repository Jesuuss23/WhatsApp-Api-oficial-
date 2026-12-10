<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Cache;

/**
 * Pistas de por qué no llegan los mensajes de un número: avisos de Meta
 * rechazados por firma (el número está en otra app cuyo App Secret no está
 * guardado) o avisos para un Phone Number ID que no está conectado o activo.
 * Se guardan 7 días y se muestran en Conexión WhatsApp.
 */
class WebhookDiagnostics
{
    private const TTL = 7 * 86400;

    /** Aviso con firma inválida: se anotan los números del negocio que traía (sin guardar el contenido). */
    public static function rejected(array $payload): void
    {
        self::note('whatsapp:webhook:rejected', self::phoneIds($payload));
    }

    /** Avisos para números que no son una línea activa del CRM. */
    public static function unknown(array $phoneIds): void
    {
        if ($phoneIds) {
            self::note('whatsapp:webhook:unknown', $phoneIds);
        }
    }

    /** @return array{rejected: ?array, unknown: ?array} */
    public static function summary(): array
    {
        return ['rejected' => Cache::get('whatsapp:webhook:rejected'), 'unknown' => Cache::get('whatsapp:webhook:unknown')];
    }

    public static function forget(): void
    {
        Cache::forget('whatsapp:webhook:rejected');
        Cache::forget('whatsapp:webhook:unknown');
    }

    private static function note(string $key, array $phoneIds): void
    {
        rescue(function () use ($key, $phoneIds) {
            $prev = Cache::get($key, ['count' => 0, 'phone_ids' => []]);
            $ids = collect($prev['phone_ids'])->merge($phoneIds)->map(fn ($id) => preg_replace('/\D/', '', (string) $id))->filter()->unique()->take(10)->values()->all();
            Cache::put($key, ['count' => $prev['count'] + 1, 'phone_ids' => $ids, 'last_at' => now()->toIso8601String()], self::TTL);
        }, report: false);
    }

    private static function phoneIds(array $payload): array
    {
        return collect($payload['entry'] ?? [])->flatMap(fn ($e) => $e['changes'] ?? [])
            ->pluck('value.metadata.phone_number_id')->filter()->unique()->values()->all();
    }
}
