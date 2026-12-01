<?php

namespace App\Services\Flows;

use App\Models\Conversation;
use App\Models\FlowRun;
use App\Models\Message;
use App\Models\Order;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Datos disponibles en un flujo: variables {{...}}, condiciones y rutas.
 */
class FlowContext
{
    public const FIELDS = [
        'mensaje' => 'Último mensaje del cliente',
        'respuesta' => 'Respuesta del cliente (tras esperar o botones)',
        'contacto.nombre' => 'Nombre del cliente',
        'contacto.telefono' => 'Teléfono del cliente',
        'pedido.id' => 'Número de pedido',
        'pedido.total' => 'Total del pedido',
        'pedido.estado' => 'Estado del pedido',
        'conversacion.estado' => 'Estado de la conversación',
        'anuncio' => 'Anuncio de origen',
        'hora' => 'Hora actual (0-23)',
        'dia_semana' => 'Día de la semana (1 = lunes)',
        'http.status' => 'Código de la última llamada HTTP',
    ];

    public static function build(FlowRun $run, Conversation $conversation): array
    {
        $contact = $conversation->contact;
        $vars = $run->variables ?? [];
        $now = now(config('flows.timezone'));

        $lastIncoming = Message::where('conversation_id', $conversation->id)
            ->where('direccion', 'incoming')->latest('id')->first();
        $order = Order::where('conversation_id', $conversation->id)->latest('id')->first();
        $referral = $run->trigger_data['referral'] ?? $lastIncoming?->referral_data;

        $name = $contact?->nombre_personalizado ?: $contact?->nombre_whatsapp ?: '';

        return [
            'nombre' => $name,
            'contacto' => ['nombre' => $name, 'telefono' => $contact?->whatsapp_id],
            'mensaje' => $run->trigger_data['message_text'] ?? $lastIncoming?->texto_cuerpo ?? '',
            'respuesta' => $vars['_reply'] ?? '',
            'pedido' => $order ? [
                'id' => $order->id,
                'total' => number_format((float) $order->total, 2, '.', ''),
                'subtotal' => number_format((float) $order->subtotal, 2, '.', ''),
                'delivery' => number_format((float) $order->delivery_cost, 2, '.', ''),
                'estado' => $order->status,
            ] : ['id' => '', 'total' => '', 'estado' => ''],
            'conversacion' => ['id' => $conversation->id, 'estado' => $conversation->estado],
            'anuncio' => $referral ? trim(($referral['headline'] ?? '').' '.($referral['body'] ?? '')) : '',
            'hora' => (int) $now->format('G'),
            'dia_semana' => (int) $now->isoWeekday(),
            'http' => $vars['_http'] ?? ['status' => ''],
            'var' => Arr::where($vars, fn ($v, $k) => ! str_starts_with((string) $k, '_')),
            '_tag_ids' => $contact ? $contact->tags()->pluck('tags.id')->all() : [],
        ];
    }

    /** Reemplaza {{variable}} por su valor. */
    public static function render(?string $text, array $ctx): string
    {
        return preg_replace_callback('/\{\{\s*([\w.]+)\s*\}\}/u', function ($m) use ($ctx) {
            $value = data_get($ctx, $m[1]);

            return is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : (string) ($value ?? '');
        }, (string) $text);
    }

    public static function matches(array $rule, array $ctx): bool
    {
        $operator = $rule['operator'] ?? 'equals';
        $expected = (string) ($rule['value'] ?? '');

        if (($rule['field'] ?? '') === 'etiqueta' || in_array($operator, ['has_tag', 'not_has_tag'], true)) {
            $has = in_array((int) $expected, array_map('intval', $ctx['_tag_ids'] ?? []), true);

            return $operator === 'not_has_tag' ? ! $has : $has;
        }

        $field = (string) ($rule['field'] ?? '');
        if ($field === 'var') {
            $field = 'var.'.($rule['var'] ?? '');
        }
        $actual = data_get($ctx, $field);
        $actual = is_array($actual) ? json_encode($actual) : (string) ($actual ?? '');

        $a = self::fold($actual);
        $b = self::fold(self::render($expected, $ctx));

        return match ($operator) {
            'equals' => $a === $b,
            'not_equals' => $a !== $b,
            'contains' => $b !== '' && collect(explode(',', $b))->map(fn ($x) => trim($x))->filter()->contains(fn ($x) => str_contains($a, $x)),
            'not_contains' => ! collect(explode(',', $b))->map(fn ($x) => trim($x))->filter()->contains(fn ($x) => str_contains($a, $x)),
            'starts_with' => $b !== '' && str_starts_with($a, $b),
            'gt' => is_numeric($actual) && (float) $actual > (float) $b,
            'gte' => is_numeric($actual) && (float) $actual >= (float) $b,
            'lt' => is_numeric($actual) && (float) $actual < (float) $b,
            'lte' => is_numeric($actual) && (float) $actual <= (float) $b,
            'is_empty' => trim($actual) === '',
            'not_empty' => trim($actual) !== '',
            default => false,
        };
    }

    /** Minúsculas y sin tildes, para comparar como lo haría una persona. */
    public static function fold(string $value): string
    {
        return trim(Str::lower(Str::ascii($value)));
    }
}
