<?php

namespace App\Http\Controllers\Integrations;

use App\Http\Controllers\Controller;
use App\Models\CatalogSource;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Services\Orders\OrderSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * Formato de datos de las integraciones (pedidos y catálogo) dentro del panel:
 * el contrato completo de docs/ y ejemplos que arma el mismo código que envía
 * los datos, para que quien programa el otro sistema vea exactamente qué llega.
 */
class IntegrationDocsController extends Controller
{
    public const DOCS = [
        'pedidos' => ['file' => 'contrato-pedidos.md', 'title' => 'Formato de datos: pedidos', 'back' => 'order-sync.edit'],
        'catalogo' => ['file' => 'contrato-catalogo.md', 'title' => 'Formato de datos: catálogo', 'back' => 'catalog.index'],
        'api' => ['file' => 'api.md', 'title' => 'API pública y webhooks', 'back' => 'settings.api.index'],
    ];

    public function show(string $doc)
    {
        $meta = self::DOCS[$doc] ?? abort(404);

        return Inertia::render('Settings/IntegrationDocs', [
            'doc' => $doc,
            'title' => $meta['title'],
            'backRoute' => $meta['back'],
            'html' => Str::markdown(self::markdown($doc), ['html_input' => 'escape', 'allow_unsafe_links' => false]),
            'endpoints' => match ($doc) {
                'pedidos' => self::orderEndpoints(),
                'api' => self::apiEndpoints(),
                default => self::catalogEndpoints(),
            },
        ]);
    }

    public function download(string $doc)
    {
        $meta = self::DOCS[$doc] ?? abort(404);

        return response(self::markdown($doc), 200, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$meta['file'].'"',
        ]);
    }

    /** El contrato con la dirección real del panel en lugar de la de ejemplo. */
    public static function markdown(string $doc): string
    {
        $text = (string) file_get_contents(base_path('docs/'.self::DOCS[$doc]['file']));
        $panel = rtrim((string) config('app.url'), '/');

        return str_replace(['https://<panel>', 'https://panel.ejemplo.pe'], [$panel, $panel], $text);
    }

    /** Ejemplos de la API pública y de un webhook, armados por el mismo código que responde. */
    private static function apiEndpoints(): array
    {
        $base = rtrim((string) config('app.url'), '/').'/api/v1';

        return [
            [
                'direction' => 'in',
                'title' => 'Enviar un mensaje de WhatsApp',
                'method' => 'POST',
                'url' => "{$base}/messages",
                'headers' => "Authorization: Bearer <token>\nContent-Type: application/json\nAccept: application/json\nIdempotency-Key: <id único tuyo, opcional>",
                'body' => ['to' => '51987654321', 'type' => 'template', 'template' => ['name' => 'pedido_listo', 'language' => 'es', 'params' => ['Rosa', '#1024']]],
                'note' => 'Permiso messages:send. Responde 202 con el mensaje en cola. type=text solo si el cliente escribió en las últimas 24 h. Esquema: GET /api/v1/schemas/message.send',
            ],
            [
                'direction' => 'out',
                'title' => 'Te avisamos cuando escribe un cliente',
                'method' => 'POST',
                'url' => 'La URL que configures en API e integraciones → Webhooks',
                'headers' => "Content-Type: application/json\nX-Crm-Event: message.received\nX-Crm-Delivery: <uuid del envío>\nX-Crm-Attempt: 1\nX-Crm-Timestamp: <segundos unix>\nX-Crm-Signature: sha256=<HMAC-SHA256(secreto, timestamp + \".\" + cuerpo)>",
                'body' => ['event' => 'message.received', 'delivery_id' => '9b2f6c1e-1c7a-4c1e-8d5b-2f0e7f3a9c11', 'occurred_at' => now()->toIso8601String(), 'data' => [
                    'message' => ['id' => 5521, 'conversation_id' => 310, 'contact_id' => 88, 'direction' => 'in', 'origin' => null, 'type' => 'text', 'text' => 'Hola, ¿tienen delivery a SJL?', 'status' => 'delivered', 'whatsapp_id' => 'wamid.HBg...', 'created_at' => now()->toIso8601String()],
                    'contact' => ['id' => 88, 'phone' => '51987654321', 'channel' => 'whatsapp', 'name' => 'Rosa', 'whatsapp_name' => 'Rosa', 'tags' => null, 'marketing_opt_out' => false, 'created_at' => now()->subMonth()->toIso8601String()],
                ]],
                'note' => 'Responde 2xx en menos de 10 segundos. Si no, se reintenta a los 1, 2, 5, 15, 30, 60 y 180 minutos.',
            ],
        ];
    }

    /** Lo que sale y lo que entra para pedidos, con un ejemplo armado por OrderSync. */
    private static function orderEndpoints(): array
    {
        return [
            [
                'direction' => 'out',
                'title' => 'Enviamos cada pedido a tu sistema',
                'method' => 'POST',
                'url' => 'La URL que configures en Sistema de pedidos',
                'headers' => "Content-Type: application/json\nX-Crm-Event: order.confirmed\nX-Crm-Delivery: <uuid del envío>\nX-Crm-Attempt: 1\nX-Crm-Timestamp: <segundos unix>\nX-Crm-Signature: sha256=<HMAC-SHA256(secreto, timestamp + \".\" + cuerpo)>",
                'body' => OrderSync::payload(self::sampleOrder(), 'order.confirmed', '9b2f6c1e-1c7a-4c1e-8d5b-2f0e7f3a9c11'),
                'note' => 'Generado ahora por el mismo código que hace los envíos, con un pedido de ejemplo. Responde 2xx en menos de 15 segundos; opcionalmente con {"external_id": "TU-NUMERO"}.',
            ],
            [
                'direction' => 'in',
                'title' => 'Recibimos el avance del pedido',
                'method' => 'POST',
                'url' => route('webhooks.orders'),
                'headers' => "Content-Type: application/json\nX-Crm-Timestamp: <segundos unix>\nX-Crm-Signature: sha256=<misma fórmula y mismo secreto>",
                'body' => ['event' => 'order.status', 'order_id' => 1024, 'external_id' => 'V-000889', 'status' => 'preparando', 'note' => 'Sale en el reparto de las 5 pm'],
                'note' => 'status: recibido, preparando, listo, despachado o cancelado. Respondemos 200 {"ok": true, "changed": true}; 401 firma inválida, 404 pedido no encontrado, 409 external_id distinto, 422 datos inválidos.',
            ],
        ];
    }

    private static function catalogEndpoints(): array
    {
        $sources = CatalogSource::orderBy('id')->get(['id', 'name']);

        return [
            [
                'direction' => 'in',
                'title' => 'Leemos tu catálogo',
                'method' => 'GET',
                'url' => 'La URL que configures en cada fuente (cada pocos minutos)',
                'headers' => "Accept: application/json\nAuthorization: Bearer <token>   (si lo configuras)",
                'body' => ['data' => [[
                    'id' => 'SKU-001', 'nombre' => 'Cuy entero beneficiado', 'precio' => 38.5, 'stock' => 24, 'unidad' => 'unidad',
                    'categoria' => 'Cuyes', 'imagen' => 'https://tu-sistema.pe/img/sku-001.jpg', 'descripcion' => 'Peso aproximado 1 kg.', 'activo' => true,
                ]], 'next' => 'https://tu-sistema.pe/api/catalogo?page=2'],
                'note' => 'Es la respuesta que esperamos de tu sistema. Los nombres de campo se pueden cambiar en el mapeo de cada fuente.',
            ],
            [
                'direction' => 'in',
                'title' => 'Recibimos avisos de cambios',
                'method' => 'POST',
                'url' => $sources->isEmpty()
                    ? url('/webhook/catalog/<id de la fuente>')
                    : $sources->map(fn ($s) => route('webhooks.catalog', $s->id).'   ('.$s->name.')')->implode("\n"),
                'headers' => "Content-Type: application/json\nX-Catalog-Timestamp: <segundos unix>\nX-Catalog-Signature: sha256=<HMAC-SHA256(secreto de la fuente, timestamp + \".\" + cuerpo)>",
                'body' => ['event' => 'products.upsert', 'items' => [['id' => 'SKU-001', 'nombre' => 'Cuy entero beneficiado', 'precio' => 39.9, 'stock' => 20]]],
                'note' => 'Eventos: catalog.updated (vuelve a leer todo), products.upsert (hasta 500 en items) y products.delete (hasta 500 en ids). Respondemos 200 o 202; 401 firma inválida, 422 evento desconocido.',
            ],
        ];
    }

    /** Pedido de ejemplo (no se guarda) para mostrar el JSON exacto que sale. */
    private static function sampleOrder(): Order
    {
        $order = new Order([
            'client_name' => 'Rosa Quispe', 'phone' => '51987654321', 'address' => 'Av. Los Olivos 123', 'district' => 'Los Olivos',
            'reference' => 'Frente al parque', 'seller_type' => 'ia', 'status' => 'aprobado_delivery',
            'items' => [['product_id' => null, 'nombre' => 'Cuy entero beneficiado', 'unidad' => 'unidad', 'cantidad' => 2, 'precio_unitario' => 38.5, 'total_linea' => 77]],
            'order_details' => '2 Cuy entero beneficiado (S/ 38.50 c/u) = S/ 77.00', 'subtotal' => 77, 'delivery_cost' => 8, 'total' => 85,
            'operation_number' => '123456', 'context' => 'Pedido registrado por la IA',
        ]);
        $order->id = 1024;
        $order->conversation_id = 88;
        $order->created_at = Carbon::now()->subMinutes(18);
        $order->paid_at = Carbon::now()->subMinute();
        $order->setRelation('paymentMethod', new PaymentMethod(['title' => 'Yape', 'type' => 'yape']));
        $order->setRelation('seller', null);

        return $order;
    }
}
