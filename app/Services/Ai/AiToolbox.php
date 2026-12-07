<?php

namespace App\Services\Ai;

use App\Models\AiAlert;
use App\Models\DeliveryZone;
use App\Models\IaSection;
use App\Models\InfoSource;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Services\Catalog\InfoSourceService;
use Illuminate\Support\Facades\Cache;
use App\Services\Orders\InsufficientStock;
use App\Services\Orders\StockService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Herramientas que la IA puede usar. Toda la información sale de la base de
 * datos y cada acción se valida aquí: la IA nunca fija precios ni totales.
 */
class AiToolbox
{
    public const CASH_TYPES = ['efectivo', 'contra_entrega'];

    public static function definitions(): array
    {
        $tools = self::baseDefinitions();

        $sources = InfoSource::where('is_active', true)->orderBy('name')->get(['name', 'description', 'needs_query']);
        if ($sources->isNotEmpty()) {
            $list = $sources->map(fn ($s) => "- {$s->name}: {$s->description}".($s->needs_query ? ' (requiere consulta)' : ''))->implode("\n");
            $tools[] = [
                'name' => 'consultar_fuente',
                'description' => "Consulta información actualizada de otro sistema del negocio. Fuentes disponibles:\n{$list}\nÚsala cuando el cliente pregunte por algo que cubre una fuente; no inventes esa información.",
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'fuente' => ['type' => 'string', 'enum' => $sources->pluck('name')->values()->all()],
                        'consulta' => ['type' => 'string', 'description' => 'Dato a consultar, por ejemplo el número de pedido. Opcional según la fuente.'],
                    ],
                    'required' => ['fuente'],
                ],
            ];
        }

        return $tools;
    }

    private static function baseDefinitions(): array
    {
        return [
            [
                'name' => 'buscar_productos',
                'description' => 'Busca productos del catálogo con su precio, unidad y stock. Sin consulta devuelve las secciones disponibles. Úsala siempre antes de mencionar un producto, precio o disponibilidad.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'consulta' => ['type' => 'string', 'description' => 'Nombre del producto o de la sección, por ejemplo "cuy" o "res".'],
                    ],
                ],
            ],
            [
                'name' => 'consultar_delivery',
                'description' => 'Devuelve el costo y el tiempo de envío para un distrito.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'distrito' => ['type' => 'string'],
                    ],
                    'required' => ['distrito'],
                ],
            ],
            [
                'name' => 'metodos_pago',
                'description' => 'Lista los métodos de pago activos con sus datos (número, titular, si tiene QR).',
                'parameters' => ['type' => 'object', 'properties' => new \stdClass],
            ],
            [
                'name' => 'enviar_catalogo',
                'description' => 'Envía al cliente el catálogo (PDF, imagen o link) de una sección. Se envía justo después de tu mensaje.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'seccion' => ['type' => 'string', 'description' => 'Nombre de la sección, tal como lo devuelve buscar_productos.'],
                        'formato' => ['type' => 'string', 'enum' => ['pdf', 'image', 'link'], 'description' => 'Opcional. Si no se indica se usa el primero configurado.'],
                    ],
                    'required' => ['seccion'],
                ],
            ],
            [
                'name' => 'enviar_qr_pago',
                'description' => 'Envía la imagen del QR de un método de pago (Yape, Plin...). Úsala en cuanto el cliente elija ese método.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'payment_method_id' => ['type' => 'integer'],
                    ],
                    'required' => ['payment_method_id'],
                ],
            ],
            [
                'name' => 'enviar_link_pago',
                'description' => 'Envía al cliente un link de pago seguro (tarjeta, Yape y otros medios de Culqi) por el total del pedido registrado. Úsala cuando el cliente elija pagar en línea o con tarjeta.',
                'parameters' => ['type' => 'object', 'properties' => new \stdClass],
            ],
            [
                'name' => 'registrar_pedido',
                'description' => 'Crea o actualiza el pedido del cliente. El sistema calcula subtotal, delivery y total: usa siempre los montos que devuelve. Llámala cuando tengas productos, cantidades, nombre, dirección, distrito y método de pago.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'nombre' => ['type' => 'string'],
                        'telefono' => ['type' => 'string', 'description' => 'Opcional. Por defecto el número de WhatsApp del cliente.'],
                        'direccion' => ['type' => 'string'],
                        'distrito' => ['type' => 'string'],
                        'referencia' => ['type' => 'string'],
                        'payment_method_id' => ['type' => 'integer'],
                        'items' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'product_id' => ['type' => 'integer'],
                                    'cantidad' => ['type' => 'number'],
                                ],
                                'required' => ['product_id', 'cantidad'],
                            ],
                        ],
                        'resumen' => ['type' => 'string', 'description' => 'Resumen breve de la atención para el asesor.'],
                    ],
                    'required' => ['nombre', 'direccion', 'distrito', 'payment_method_id', 'items'],
                ],
            ],
            [
                'name' => 'registrar_comprobante',
                'description' => 'Adjunta al pedido la FOTO del comprobante que el cliente acaba de enviar y lo pasa a un asesor para validar el pago. No la uses si el cliente solo escribió que pagó.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'notas' => ['type' => 'string', 'description' => 'Lo que se ve en el comprobante (monto, número de operación), si se lee.'],
                    ],
                ],
            ],
            [
                'name' => 'derivar_a_asesor',
                'description' => 'Pasa la conversación a una persona del equipo. Úsala ante reclamos, molestia, pedidos que no puedes resolver o si el cliente pide hablar con alguien.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'motivo' => [
                            'type' => 'string',
                            'enum' => AiAlert::AI_REASONS,
                            'description' => 'precio: le parece caro o pide descuento; sin_cobertura: no llegamos a su zona; sin_stock: no hay lo que busca; molesto: reclamo o enojo; pide_persona: quiere hablar con alguien; pedido_especial: algo fuera del catálogo o que no puedes resolver; otro.',
                        ],
                        'resumen' => ['type' => 'string', 'description' => 'Qué quiere el cliente y qué datos ya dio, para que el asesor no vuelva a preguntar.'],
                        'severidad' => ['type' => 'string', 'enum' => ['baja', 'media', 'alta', 'critica']],
                    ],
                    'required' => ['motivo', 'resumen'],
                ],
            ],
            [
                'name' => 'crear_alerta',
                'description' => 'Avisa al equipo sin dejar de atender (por ejemplo una venta grande o riesgo de reclamo).',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'tipo' => ['type' => 'string', 'enum' => ['oportunidad_venta', 'riesgo_reclamo', 'otro']],
                        'severidad' => ['type' => 'string', 'enum' => ['baja', 'media', 'alta', 'critica']],
                        'motivo' => ['type' => 'string'],
                    ],
                    'required' => ['tipo', 'motivo'],
                ],
            ],
        ];
    }

    public function execute(string $name, array $args, TurnContext $ctx): array
    {
        try {
            return match ($name) {
                'buscar_productos' => $this->searchProducts($args['consulta'] ?? null),
                'consultar_delivery' => $this->delivery((string) ($args['distrito'] ?? '')),
                'metodos_pago' => $this->paymentMethods(),
                'enviar_catalogo' => $this->sendCatalog($ctx, (string) ($args['seccion'] ?? ''), $args['formato'] ?? null),
                'enviar_qr_pago' => $this->sendPaymentQr($ctx, (int) ($args['payment_method_id'] ?? 0)),
                'enviar_link_pago' => $this->sendPaymentLink($ctx),
                'registrar_pedido' => $this->registerOrder($ctx, $args),
                'registrar_comprobante' => $this->registerProof($ctx, $args['notas'] ?? null),
                'derivar_a_asesor' => $this->handoff($ctx, $args),
                'crear_alerta' => $this->alert($ctx, $args),
                'consultar_fuente' => $this->infoSource($ctx, (string) ($args['fuente'] ?? ''), $args['consulta'] ?? null),
                default => ['error' => "Herramienta desconocida: {$name}"],
            };
        } catch (\Throwable $e) {
            report($e);

            return ['error' => 'No se pudo completar la acción. Intenta de otra forma o deriva a un asesor.'];
        }
    }

    // ---------------------------------------------------------------------
    // Consultas
    // ---------------------------------------------------------------------

    private function searchProducts(?string $query): array
    {
        $sections = IaSection::where('is_active', true)
            ->with(['products' => fn ($q) => $q->where('activo', true)])
            ->get();

        if (blank($query)) {
            return ['secciones' => $sections->map(fn ($s) => [
                'seccion' => $s->name,
                'productos' => $s->products->count(),
            ])->values()];
        }

        $needle = self::normalize($query);
        $found = [];

        foreach ($sections as $section) {
            $sectionMatches = str_contains(self::normalize($section->name), $needle);
            foreach ($section->products as $product) {
                if ($sectionMatches || str_contains(self::normalize($product->nombre), $needle)) {
                    $found[$product->id] = $this->presentProduct($product, $section->name);
                }
            }
        }

        // Productos activos que no están en ninguna sección (incluye el catálogo externo).
        Product::where('activo', true)->get()->each(function ($product) use (&$found, $needle) {
            $matches = str_contains(self::normalize($product->nombre), $needle)
                || ($product->categoria && str_contains(self::normalize($product->categoria), $needle));
            if (! isset($found[$product->id]) && $matches) {
                $found[$product->id] = $this->presentProduct($product, null);
            }
        });

        if ($found === []) {
            return [
                'resultado' => 'Sin coincidencias. No ofrezcas productos que no estén en el catálogo.',
                'secciones_disponibles' => $sections->pluck('name')->values(),
            ];
        }

        return ['productos' => array_slice(array_values($found), 0, 30)];
    }

    private function presentProduct(Product $product, ?string $section): array
    {
        $data = array_filter([
            'product_id' => $product->id,
            'nombre' => $product->nombre,
            'precio' => (float) $product->precio,
            'unidad' => $product->unidad,
            'presentacion' => $product->presentacion,
            'seccion' => $section ?? $product->categoria,
            'descripcion' => $product->descripcion,
        ], fn ($v) => $v !== null && $v !== '');

        if ($product->isSoldOut()) {
            return $data + ['disponible' => false, 'nota' => 'Agotado: no lo ofrezcas ni lo incluyas en un pedido.'];
        }

        if ($product->tracksStock()) {
            // Lo apartado por pedidos que esperan pago no se ofrece.
            $available = StockService::available($product);
            $data['stock'] = $available;
            $data['disponible'] = $available > 0;
            if ($available <= 0) {
                $data['nota'] = 'Agotado: no lo ofrezcas ni lo incluyas en un pedido.';
            }
        }

        return $data;
    }

    private function delivery(string $district): array
    {
        $zone = $this->findZone($district);

        if (! $zone) {
            return [
                'cobertura' => false,
                'mensaje' => 'No hay delivery registrado para ese distrito.',
                'distritos_con_cobertura' => DeliveryZone::where('is_active', true)->get()->flatMap(fn ($z) => $z->districts ?? [])->values(),
            ];
        }

        return [
            'cobertura' => true,
            'zona' => $zone->zone_name,
            'costo' => (float) $zone->cost,
            'envio_gratis_desde' => $zone->free_shipping_min_amount !== null ? (float) $zone->free_shipping_min_amount : null,
            'tiempo_estimado' => $zone->estimated_time,
        ];
    }

    private function paymentMethods(): array
    {
        return ['metodos' => PaymentMethod::where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn ($m) => array_filter([
                'payment_method_id' => $m->id,
                'tipo' => $m->type,
                'titulo' => $m->title,
                'numero_o_cuenta' => $m->account_number,
                'titular' => $m->account_holder,
                'instrucciones' => $m->instructions,
                'tiene_qr' => (bool) $m->qr_image,
                'contra_entrega' => in_array($m->type, self::CASH_TYPES, true),
                'pago_en_linea' => $m->type === 'culqi' ? 'Se paga con el link que envía enviar_link_pago' : null,
            ], fn ($v) => $v !== null && $v !== ''))
            ->filter(fn ($m) => $m['tipo'] !== 'culqi' || \App\Models\CulqiSetting::current()->isReady())
            ->values()];
    }

    // ---------------------------------------------------------------------
    // Envíos
    // ---------------------------------------------------------------------

    private function sendCatalog(TurnContext $ctx, string $sectionName, ?string $format): array
    {
        $needle = self::normalize($sectionName);
        $section = IaSection::where('is_active', true)->get()
            ->first(fn ($s) => self::normalize($s->name) === $needle)
            ?? IaSection::where('is_active', true)->get()->first(fn ($s) => str_contains(self::normalize($s->name), $needle));

        if (! $section) {
            return ['error' => 'Esa sección no existe.', 'secciones_disponibles' => IaSection::where('is_active', true)->pluck('name')];
        }

        $resources = $section->resources()
            ->where('ia_resources.is_active', true)
            ->wherePivot('is_active', true)
            ->orderByPivot('order')
            ->get();

        $resource = $format ? $resources->firstWhere('type', $format) : $resources->first();

        if (! $resource) {
            return [
                'error' => 'La sección no tiene ese catálogo cargado. Ofrece la información en texto.',
                'formatos_disponibles' => $resources->pluck('type')->unique()->values(),
            ];
        }

        if ($resource->type === 'link') {
            $ctx->queueText($resource->path, "Link: {$resource->name}");
        } else {
            $ctx->queueFile(
                $resource->type === 'pdf' ? 'document' : 'image',
                $resource->path,
                $resource->type === 'pdf' ? Str::slug($resource->name).'.pdf' : null,
                ($resource->type === 'pdf' ? 'PDF' : 'Imagen').": {$resource->name}"
            );
        }

        return ['enviado' => true, 'seccion' => $section->name, 'recurso' => $resource->name, 'tipo' => $resource->type];
    }

    private function sendPaymentQr(TurnContext $ctx, int $methodId): array
    {
        $method = PaymentMethod::where('is_active', true)->find($methodId);

        if (! $method) {
            return ['error' => 'Método de pago no encontrado o inactivo.'];
        }
        if (! $method->qr_image) {
            return ['error' => 'Ese método no tiene QR cargado. Comparte el número o la cuenta en texto.'];
        }

        $ctx->queueFile('image', $method->qr_image, null, "QR de {$method->title}");

        return ['enviado' => true, 'metodo' => $method->title];
    }

    private function sendPaymentLink(TurnContext $ctx): array
    {
        $settings = \App\Models\CulqiSetting::current();
        if (! $settings->isReady()) {
            return ['error' => 'El pago en línea no está disponible. Ofrece otro método de pago.'];
        }

        $template = \App\Models\AiSetting::current()->systemMessage('payment_link');

        if ($ctx->simulation) {
            $ctx->queueText('(link de pago de prueba)', 'Link de pago (simulado)');
            $ctx->event('Link de pago enviado (simulado)');

            return ['enviado' => true, 'siguiente_paso' => 'Avisa que le enviaste el link y que el pedido se confirma al pagar.'];
        }

        $order = Order::where('conversation_id', $ctx->conversation->id)
            ->where('status', 'pendiente_pago')
            ->latest('id')
            ->first();

        if (! $order) {
            return ['error' => 'No hay un pedido pendiente de pago. Primero registra el pedido con registrar_pedido.'];
        }

        $link = app(\App\Services\Payments\PaymentService::class)->linkFor($order);

        $ctx->orderId = $order->id;
        $ctx->queueText(strtr($template, [
            '{monto}' => number_format($link->amount, 2),
            '{horas}' => (string) max(1, (int) round(now()->diffInMinutes($link->expires_at) / 60)),
            '{link}' => $link->url(),
            '{pedido}' => (string) $order->id,
        ]), 'Link de pago');
        $ctx->event("Link de pago del pedido #{$order->id} por S/ ".number_format($link->amount, 2));

        return [
            'enviado' => true,
            'monto' => $link->amount,
            'vence' => $link->expires_at->timezone('America/Lima')->format('d/m H:i'),
            'siguiente_paso' => 'Avisa que le enviaste el link y que el pedido se confirma automáticamente al pagar. No escribas la URL tú mismo.',
        ];
    }

    // ---------------------------------------------------------------------
    // Pedidos
    // ---------------------------------------------------------------------

    /**
     * Calcula el pedido solo con datos del sistema.
     *
     * @return array{error?: string, items?: array, subtotal?: float, delivery?: float, total?: float, zone?: DeliveryZone}
     */
    public function quote(array $items, string $district, ?int $exceptOrderId = null): array
    {
        if ($items === []) {
            return ['error' => 'El pedido no tiene productos.'];
        }

        $lines = [];
        foreach ($items as $item) {
            $product = Product::where('activo', true)->find((int) ($item['product_id'] ?? 0));
            $qty = (float) ($item['cantidad'] ?? 0);

            if (! $product) {
                return ['error' => 'Producto '.($item['product_id'] ?? '?').' no existe o no está disponible. Búscalo con buscar_productos.'];
            }
            if ($qty <= 0 || $qty > 1000) {
                return ['error' => "Cantidad inválida para {$product->nombre}."];
            }
            if ($product->isSoldOut()) {
                return ['error' => "{$product->nombre} está agotado. Ofrece una alternativa."];
            }
            if ($product->unidad === 'unidad' && floor($qty) != $qty) {
                return ['error' => "{$product->nombre} se vende por unidad: la cantidad debe ser un número entero."];
            }
            $available = StockService::available($product, $exceptOrderId);
            if ($available !== null && $qty > $available) {
                return ['error' => $available > 0
                    ? "Solo hay {$available} ".($product->unidad === 'kilo' ? 'kg' : 'unidades')." disponibles de {$product->nombre}. Ofrece esa cantidad o una alternativa."
                    : "{$product->nombre} está agotado. Ofrece una alternativa."];
            }

            $unit = round((float) $product->precio, 2);
            $lines[] = [
                'product_id' => $product->id,
                'nombre' => $product->nombre,
                'unidad' => $product->unidad,
                'cantidad' => $qty,
                'precio_unitario' => $unit,
                'total_linea' => round($unit * $qty, 2),
            ];
        }

        $zone = $this->findZone($district);
        if (! $zone) {
            return ['error' => "No hay delivery para el distrito \"{$district}\". Consulta los distritos con consultar_delivery."];
        }

        $subtotal = round(array_sum(array_column($lines, 'total_linea')), 2);
        $delivery = round((float) $zone->cost, 2);
        if ($zone->free_shipping_min_amount !== null && $subtotal >= (float) $zone->free_shipping_min_amount) {
            $delivery = 0.0;
        }

        return [
            'items' => $lines,
            'subtotal' => $subtotal,
            'delivery' => $delivery,
            'total' => round($subtotal + $delivery, 2),
            'zone' => $zone,
        ];
    }

    private function registerOrder(TurnContext $ctx, array $args): array
    {
        foreach (['nombre', 'direccion', 'distrito'] as $field) {
            if (blank($args[$field] ?? null)) {
                return ['error' => "Falta el dato \"{$field}\". Pídeselo al cliente."];
            }
        }

        $method = PaymentMethod::where('is_active', true)->find((int) ($args['payment_method_id'] ?? 0));
        if (! $method) {
            return ['error' => 'Método de pago inválido. Consulta metodos_pago y pregunta al cliente cuál prefiere.'];
        }

        $existing = $ctx->simulation ? null : Order::where('conversation_id', $ctx->conversation->id)
            ->where('seller_type', 'ia')
            ->whereIn('status', ['pendiente_pago', 'pago_revision'])
            ->latest('id')
            ->first();

        $quote = $this->quote((array) ($args['items'] ?? []), (string) $args['distrito'], $existing?->id);
        if (isset($quote['error'])) {
            return ['error' => $quote['error']];
        }

        $isCash = in_array($method->type, self::CASH_TYPES, true);
        $isOnline = $method->type === 'culqi';
        if ($isOnline && ! \App\Models\CulqiSetting::current()->isReady()) {
            return ['error' => 'El pago en línea no está disponible ahora. Ofrece otro método de pago.'];
        }
        $nextStep = match (true) {
            $isCash => 'Confirma el pedido y el total al cliente: pagará al recibir. Un asesor lo revisará.',
            $isOnline => 'Envía el link de pago con enviar_link_pago y avisa que el pedido se confirma solo al pagar.',
            default => 'Envía los datos de pago y el QR (enviar_qr_pago) y pide la foto del comprobante.',
        };
        $details = collect($quote['items'])
            ->map(fn ($l) => self::formatQty($l['cantidad'], $l['unidad']).' '.$l['nombre'].' (S/ '.number_format($l['precio_unitario'], 2).' c/u) = S/ '.number_format($l['total_linea'], 2))
            ->implode("\n");

        $summary = [
            'items' => $quote['items'],
            'subtotal' => $quote['subtotal'],
            'delivery' => $quote['delivery'],
            'total' => $quote['total'],
            'metodo_pago' => $method->title,
        ];

        if ($ctx->simulation) {
            $ctx->event('Pedido (simulado): '.str_replace("\n", '; ', $details).' · Total S/ '.number_format($quote['total'], 2));

            return $summary + [
                'pedido_id' => null,
                'estado' => $isCash ? 'pago_revision' : 'pendiente_pago',
                'siguiente_paso' => $nextStep,
            ];
        }

        $conversation = $ctx->conversation;

        if ($existing && $existing->status === 'pago_revision') {
            return ['error' => 'Este cliente ya tiene un pedido en revisión por un asesor. No lo modifiques: deriva a un asesor si quiere cambiarlo.'];
        }

        try {
            $order = DB::transaction(function () use ($existing, $conversation, $args, $ctx, $quote, $details, $method, $isCash) {
                $data = [
                    'conversation_id' => $conversation->id,
                    'contact_id' => $conversation->contact_id,
                    'seller_type' => 'ia',
                    'client_name' => $args['nombre'],
                    'phone' => filled($args['telefono'] ?? null) ? $args['telefono'] : ($ctx->contactPhone ?? ''),
                    'address' => $args['direccion'],
                    'district' => $args['distrito'],
                    'reference' => $args['referencia'] ?? null,
                    'order_details' => $details,
                    'items' => $quote['items'],
                    'subtotal' => $quote['subtotal'],
                    'delivery_cost' => $quote['delivery'],
                    'delivery_zone_id' => $quote['zone']->id,
                    'total' => $quote['total'],
                    'payment_method_id' => $method->id,
                    'context' => $args['resumen'] ?? 'Pedido registrado por la IA',
                    'status' => $isCash ? 'pago_revision' : 'pendiente_pago',
                    'referral_data' => $ctx->referral,
                ];

                $order = $existing ? tap($existing)->update($data) : Order::create($data);

                // Aparta las unidades; si otro cliente tomó la última, se deshace todo.
                app(StockService::class)->reserve($order, $quote['items']);

                if ($isCash) {
                    AiAlert::create([
                        'conversation_id' => $conversation->id,
                        'order_id' => $order->id,
                        'type' => 'pago_revision',
                        'reason' => 'pago',
                        'severity' => 'alta',
                        'key_message' => $ctx->latestCustomerText ?: 'Pedido contra entrega',
                        'ai_context' => 'Pedido contra entrega registrado por la IA. Total S/ '.number_format($quote['total'], 2).'. '.($args['resumen'] ?? ''),
                        'is_resolved' => false,
                    ]);
                }

                return $order;
            });
        } catch (InsufficientStock $e) {
            return ['error' => $e->getMessage()];
        }

        $ctx->orderId = $order->id;
        $ctx->event(($existing ? 'Pedido actualizado' : 'Pedido registrado')." #{$order->id} · Total S/ ".number_format($quote['total'], 2));

        return $summary + [
            'pedido_id' => $order->id,
            'estado' => $order->status,
            'siguiente_paso' => $nextStep,
        ];
    }

    private function registerProof(TurnContext $ctx, ?string $notes): array
    {
        if (! $ctx->latestImagePath) {
            return ['error' => 'El cliente no envió ninguna imagen en este mensaje. Pídele la foto o captura del comprobante.'];
        }

        if ($ctx->simulation) {
            $ctx->handedOff = true;
            $ctx->event('Comprobante recibido (simulado) y derivado a un asesor');

            return ['registrado' => true, 'siguiente_paso' => 'Agradece y avisa que un asesor validará el pago. No confirmes el pago.'];
        }

        $order = Order::where('conversation_id', $ctx->conversation->id)
            ->where('seller_type', 'ia')
            ->where('status', 'pendiente_pago')
            ->latest('id')
            ->first();

        if (! $order) {
            return ['error' => 'No hay un pedido pendiente de pago. Primero registra el pedido con registrar_pedido.'];
        }

        DB::transaction(function () use ($order, $ctx, $notes) {
            $order->update([
                'payment_proof_photo' => $ctx->latestImagePath,
                'status' => 'pago_revision',
            ]);

            AiAlert::create([
                'conversation_id' => $ctx->conversation->id,
                'order_id' => $order->id,
                'type' => 'pago_revision',
                'reason' => 'pago',
                'severity' => 'alta',
                'key_message' => $ctx->latestCustomerText ?: '[Comprobante de pago]',
                'ai_context' => 'El cliente envió su comprobante. Total del pedido S/ '.number_format($order->total, 2).'.'.($notes ? ' Lectura de la IA: '.$notes : ''),
                'is_resolved' => false,
            ]);

            $ctx->conversation->update(['estado' => 'humano']);

            app(\App\Services\Payments\PaymentService::class)->registerProof($order, $ctx->latestImagePath);
        });

        $ctx->orderId = $order->id;
        $ctx->handedOff = true;
        $ctx->event("Comprobante adjuntado al pedido #{$order->id} y derivado a un asesor");

        return ['registrado' => true, 'pedido_id' => $order->id, 'siguiente_paso' => 'Agradece y avisa que un asesor validará el pago. No confirmes el pago.'];
    }

    // ---------------------------------------------------------------------
    // Derivación y alertas
    // ---------------------------------------------------------------------

    private function handoff(TurnContext $ctx, array $args): array
    {
        $ctx->handedOff = true;
        $reason = in_array($args['motivo'] ?? null, AiAlert::AI_REASONS, true) ? $args['motivo'] : 'otro';
        $ctx->event('Derivado a un asesor: '.AiAlert::REASONS[$reason]);

        if (! $ctx->simulation) {
            $ctx->conversation->update(['estado' => 'humano']);
            AiAlert::create([
                'conversation_id' => $ctx->conversation->id,
                'order_id' => $ctx->orderId,
                'type' => 'derivacion_humana',
                'reason' => $reason,
                'severity' => self::severity($args['severidad'] ?? ($reason === 'molesto' ? 'alta' : 'media')),
                'key_message' => $ctx->latestCustomerText ?: '[Mensaje sin texto]',
                'ai_context' => trim(AiAlert::REASONS[$reason]."\n\nResumen: ".($args['resumen'] ?? '')),
                'is_resolved' => false,
            ]);
        }

        return ['derivado' => true, 'siguiente_paso' => 'Despídete brevemente avisando que una persona del equipo continuará la atención.'];
    }

    private function alert(TurnContext $ctx, array $args): array
    {
        $type = in_array($args['tipo'] ?? '', ['oportunidad_venta', 'riesgo_reclamo'], true) ? $args['tipo'] : 'otro';
        $ctx->event("Alerta {$type}: ".($args['motivo'] ?? ''));

        if (! $ctx->simulation) {
            AiAlert::create([
                'conversation_id' => $ctx->conversation->id,
                'order_id' => $ctx->orderId,
                'type' => $type,
                'severity' => self::severity($args['severidad'] ?? 'media'),
                'key_message' => $ctx->latestCustomerText ?: '[Mensaje sin texto]',
                'ai_context' => (string) ($args['motivo'] ?? ''),
                'is_resolved' => false,
            ]);
        }

        return ['alerta_creada' => true];
    }

    // ---------------------------------------------------------------------

    private function infoSource(TurnContext $ctx, string $name, ?string $query): array
    {
        $source = InfoSource::where('is_active', true)->where('name', $name)->first();
        if (! $source) {
            return ['error' => "No existe la fuente «{$name}»."];
        }

        $limits = config('catalog.info');
        if (++$ctx->infoCalls > $limits['max_calls_per_turn']) {
            return ['error' => 'Ya consultaste suficientes fuentes en este turno. Responde con lo que tienes.'];
        }
        if ($ctx->conversation && ! $ctx->simulation) {
            $key = "info-source-calls:{$ctx->conversation->id}";
            Cache::add($key, 0, now()->addHour());
            if (Cache::increment($key) > $limits['max_calls_per_conversation_hour']) {
                return ['error' => 'Se alcanzó el límite de consultas de esta conversación. Deriva a un asesor si hace falta.'];
            }
        }

        try {
            $result = app(InfoSourceService::class)->fetch($source, $query);
        } catch (\RuntimeException $e) {
            return ['error' => "La fuente «{$name}» no respondió ({$e->getMessage()}). Dile al cliente que lo verificarás o deriva a un asesor; no inventes la respuesta."];
        }

        return ['fuente' => $result['name'], 'datos' => $result['content']];
    }

    private function findZone(string $district): ?DeliveryZone
    {
        $needle = self::normalize($district);
        if ($needle === '') {
            return null;
        }

        return DeliveryZone::where('is_active', true)->get()->first(function ($zone) use ($needle) {
            foreach ($zone->districts ?? [] as $d) {
                if (self::normalize($d) === $needle) {
                    return true;
                }
            }

            return false;
        });
    }

    public static function normalize(?string $text): string
    {
        return trim(preg_replace('/\s+/', ' ', Str::lower(Str::ascii((string) $text))));
    }

    private static function severity(string $value): string
    {
        return in_array($value, ['baja', 'media', 'alta', 'critica'], true) ? $value : 'media';
    }

    private static function formatQty(float $qty, string $unit): string
    {
        $n = floor($qty) == $qty ? (string) (int) $qty : rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');

        return $unit === 'kilo' ? "{$n} kg" : "{$n} x";
    }
}
