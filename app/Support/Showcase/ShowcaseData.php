<?php

namespace App\Support\Showcase;

use App\Models\AiAlert;
use App\Models\AiSetting;
use App\Models\AiTurn;
use App\Models\Audit;
use App\Models\AuditCommitment;
use App\Models\AuditQuestion;
use App\Models\AuditSetting;
use App\Models\Call;
use App\Models\Campaign;
use App\Models\CashSettlement;
use App\Models\ChatRoutingSetting;
use App\Models\Contact;
use App\Models\ContactNote;
use App\Models\Conversation;
use App\Models\DailyConversationSummary;
use App\Models\DeliveryRun;
use App\Models\DeliverySchedule;
use App\Models\DeliverySetting;
use App\Models\DeliveryZone;
use App\Models\InternalConversation;
use App\Models\InternalMessage;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PeriodSummary;
use App\Models\Product;
use App\Models\QuickReply;
use App\Models\QuickReplyCategory;
use App\Models\Role;
use App\Models\Tag;
use App\Models\TelephonyNumber;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\Audit\AgentMetricsService;
use App\Services\Audit\DailyChatMetrics;
use App\Services\Audit\PeriodSummarizer;
use App\Services\Delivery\DeliverySchedulePlanner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Llena el CRM con la operación de las últimas semanas: equipo con horarios,
 * clientes, chats con tiempos de respuesta reales por operador, pedidos,
 * rutas de reparto, cuadres de caja, llamadas, IA, campañas, chat interno,
 * resúmenes diarios, informes y auditorías. No toca productos ni Evolution.
 */
class ShowcaseData
{
    private const TZ = 'America/Lima';

    /** Perfil de cada operador: horario, rapidez (segundos de 1.ª respuesta), ventas y fallas. */
    private const OPERATORS = [
        ['Carla', 'Mendoza', 'manana', 55, 1.35, 0.03, 0.01],
        ['Luis', 'Quispe', 'manana', 120, 1.1, 0.05, 0.02],
        ['Jorge', 'Salazar', 'manana', 230, 0.95, 0.14, 0.04],
        ['Andrea', 'Rojas', 'tarde', 75, 0.8, 0.04, 0.02],
        ['Valeria', 'Torres', 'tarde', 100, 1.2, 0.05, 0.02],
        ['Diego', 'Huamán', 'tarde', 520, 0.85, 0.09, 0.12],
        ['Milagros', 'Flores', 'finde', 260, 1.0, 0.06, 0.05],
    ];

    private const STAFF = [
        ['Rosa', 'Villanueva', 'Supervisor'],
        ['Martín', 'Paredes', 'Administrador'],
        ['Kevin', 'Ramos', 'Repartidor'],
        ['Juan Carlos', 'Ccori', 'Repartidor'],
        ['Pedro', 'Alvarado', 'Repartidor'],
        ['Sofía', 'Castillo', 'Almacén'],
    ];

    private const SHIFTS = [
        'manana' => [1 => [['08:00', '14:30']], 2 => [['08:00', '14:30']], 3 => [['08:00', '14:30']], 4 => [['08:00', '14:30']], 5 => [['08:00', '14:30']], 6 => [['08:00', '13:00']]],
        'tarde' => [1 => [['14:00', '21:00']], 2 => [['14:00', '21:00']], 3 => [['14:00', '21:00']], 4 => [['14:00', '21:00']], 5 => [['14:00', '21:00']], 6 => [['13:00', '19:00']]],
        'finde' => [5 => [['17:00', '21:00']], 6 => [['09:00', '19:00']], 7 => [['09:00', '15:00']]],
    ];

    /** Peso de cada hora del día para el primer mensaje del cliente. */
    private const HOURS = [7 => 1, 8 => 3, 9 => 6, 10 => 8, 11 => 9, 12 => 8, 13 => 6, 14 => 5, 15 => 6, 16 => 7, 17 => 8, 18 => 9, 19 => 8, 20 => 6, 21 => 3, 22 => 2, 23 => 1];

    public array $log = [];

    private Carbon $now;
    private Carbon $start;
    private int $days;
    private string $domain;
    private string $password;
    private ?int $lineId = null;
    private string $bot = 'Jesy';
    private string $businessName = 'la tienda';

    /** @var array<int, array{user: User, shift: string, median: int, sales: float, complaints: float, misses: float}> */
    private array $operators = [];
    /** @var Collection<int, User> */
    private Collection $drivers;
    private User $supervisor;
    private Collection $products;
    private Collection $zones;
    private Collection $methods;
    private Collection $contacts;
    private array $weights = [];
    private array $conversations = [];
    private array $lastActivity = [];
    private array $messageRows = [];
    private array $scenarios = []; // "conversationId|fecha" => datos para el resumen
    private array $runs = [];
    private array $runOrders = [];
    private int $chatDays = 0;
    private int $messageCount = 0;
    private int $orderCount = 0;

    public function __construct(int $days = 45, ?string $domain = null, string $password = 'Equipo2026!', ?int $seed = null)
    {
        $this->days = max(14, min(120, $days));
        $this->domain = $domain ?: 'empresa.pe';
        $this->password = $password;
        mt_srand($seed ?? random_int(1, PHP_INT_MAX));
        $this->now = now(self::TZ);
        $this->start = $this->now->copy()->subDays($this->days)->startOfDay();
    }

    public function run(callable $progress): array
    {
        $this->products = Product::where('activo', true)->where('estado', '!=', 'inactivo')->where('precio', '>', 0)->get();
        if ($this->products->isEmpty()) {
            throw new \RuntimeException('Primero carga los productos: los pedidos se arman con el catálogo actual.');
        }
        $ai = AiSetting::current();
        $this->bot = $ai->bot_name ?: 'Jesy';
        $this->businessName = $ai->business_name ?: 'la tienda';
        $this->lineId = WhatsAppAccount::where('is_active', true)->orderByDesc('is_default')->value('id');

        $progress('Equipo, horarios y ajustes');
        $this->team();
        $this->settings();
        $progress('Clientes');
        $this->contacts();
        $progress('Chats, pedidos y rutas de reparto (puede tardar un par de minutos)');
        $this->chats();
        $this->deliveries();
        $progress('Llamadas, campañas, IA y chat interno');
        $this->calls();
        $this->campaigns();
        $this->internalChat();
        $this->finishConversations();
        $progress('Resúmenes diarios y métricas por operador');
        $this->metrics();
        $progress('Informes semanales, mensuales y auditorías');
        $this->periodReports();
        $this->audits();

        return [
            'Operadores' => count($this->operators),
            'Clientes' => $this->contacts->count(),
            'Chats (por día)' => $this->chatDays,
            'Mensajes' => $this->messageCount,
            'Pedidos' => $this->orderCount,
            'Rutas de reparto' => count($this->runs),
            'Llamadas' => Call::where('started_at', '>=', $this->start)->count(),
        ];
    }

    // ——————————————————————— Equipo y ajustes ———————————————————————

    private function team(): void
    {
        $role = fn (string $name) => Role::firstOrCreate(['nombre' => $name])->id;
        $make = function (string $first, string $last, string $roleName, ?array $shift = null) use ($role): User {
            $email = Str::slug(Str::before($first, ' ').'.'.Str::before($last, ' '), '.').'@'.$this->domain;
            $user = User::where('email', $email)->first() ?? new User();
            $user->forceFill([
                'name' => "$first $last", 'nombre' => $first, 'apellido' => $last, 'email' => $email,
                'rol_id' => $role($roleName), 'activo' => true, 'chat_shift' => $shift, 'max_open_chats' => $shift ? 8 : null,
            ]);
            if (! $user->exists) {
                $user->forceFill(['password' => Hash::make($this->password), 'email_verified_at' => $this->start->copy()->subMonths(4), 'created_at' => $this->start->copy()->subMonths(mt_rand(2, 10))]);
            }
            $user->save();

            return $user;
        };

        foreach (self::OPERATORS as [$first, $last, $shift, $median, $sales, $complaints, $misses]) {
            $user = $make($first, $last, 'Asesor', self::SHIFTS[$shift]);
            $this->operators[$user->id] = compact('user', 'shift', 'median', 'sales', 'complaints', 'misses');
            $this->log[] = ['Asesor', $user->name, $user->email];
        }
        $this->drivers = collect();
        foreach (self::STAFF as [$first, $last, $roleName]) {
            $user = $make($first, $last, $roleName);
            if ($roleName === 'Repartidor') {
                $this->drivers->push($user);
            }
            if ($roleName === 'Supervisor') {
                $this->supervisor = $user;
            }
            $this->log[] = [$roleName, $user->name, $user->email];
        }
    }

    private function settings(): void
    {
        $routing = ChatRoutingSetting::query()->first() ?? new ChatRoutingSetting();
        $routing->forceFill(['is_active' => true, 'default_max_chats' => 8, 'alert_after_minutes' => 5])->save();

        $delivery = DeliverySetting::query()->first() ?? new DeliverySetting();
        if (! $delivery->depot_lat) {
            $delivery->forceFill(['depot_address' => 'Av. La Marina 2355, San Miguel', 'depot_lat' => -12.0775, 'depot_lng' => -77.0870,
                'average_speed_kmh' => 22, 'distance_margin_percent' => 30, 'stop_service_minutes' => 6])->save();
        }

        if (! DeliveryZone::where('is_active', true)->exists()) {
            foreach (ShowcaseText::ZONES as [$name, $districts, $cost, $free, $eta]) {
                DeliveryZone::create(['zone_name' => $name, 'districts' => $districts, 'cost' => $cost, 'free_shipping_min_amount' => $free, 'estimated_time' => $eta, 'is_active' => true]);
            }
        }
        $this->zones = DeliveryZone::where('is_active', true)->get();

        if (! DeliverySchedule::where('is_active', true)->exists()) {
            foreach (range(1, 6) as $day) {
                DeliverySchedule::create(['name' => 'Ruta de la mañana', 'weekday' => $day, 'departure_time' => '10:00:00', 'cutoff_time' => '09:30:00', 'cutoff_days_before' => 0, 'max_stops' => 16, 'is_active' => true]);
                DeliverySchedule::create(['name' => 'Ruta de la tarde', 'weekday' => $day, 'departure_time' => '15:00:00', 'cutoff_time' => '13:30:00', 'cutoff_days_before' => 0, 'max_stops' => 16, 'is_active' => true]);
            }
            DeliverySchedule::create(['name' => 'Ruta de domingo', 'weekday' => 7, 'departure_time' => '10:30:00', 'cutoff_time' => '20:00:00', 'cutoff_days_before' => 1, 'max_stops' => 14, 'is_active' => true]);
        }

        if (! PaymentMethod::where('is_active', true)->exists()) {
            $phone = '9'.mt_rand(10000000, 99999999);
            foreach ([
                ['yape', 'Yape', $phone, $this->businessName, 'Yapea al número y envía la captura.'],
                ['plin', 'Plin', $phone, $this->businessName, 'Plinea al número y envía la captura.'],
                ['transferencia', 'Transferencia BCP', '193-'.mt_rand(1000000, 9999999).'-0-'.mt_rand(10, 99), $this->businessName, 'Cuenta corriente en soles.'],
                ['contra_entrega', 'Efectivo contra entrega', null, null, 'Paga al repartidor al recibir. Ten el monto exacto si puedes.'],
            ] as $i => [$type, $title, $account, $holder, $instructions]) {
                PaymentMethod::create(['type' => $type, 'title' => $title, 'account_number' => $account, 'account_holder' => $holder, 'instructions' => $instructions, 'is_active' => true, 'sort_order' => $i]);
            }
        }
        $this->methods = PaymentMethod::where('is_active', true)->get();

        foreach (ShowcaseText::TAGS as [$name, $color]) {
            Tag::firstOrCreate(['nombre' => $name], ['color_hex' => $color]);
        }
        foreach (ShowcaseText::QUICK_REPLIES as [$category, $shortcut, $text]) {
            $cat = QuickReplyCategory::firstOrCreate(['nombre' => $category]);
            if (! QuickReply::where('atajo', $shortcut)->exists()) {
                QuickReply::create(['atajo' => $shortcut, 'tipo' => 'texto', 'titulo' => Str::ucfirst($shortcut), 'mensaje' => $text, 'category_id' => $cat->id, 'activo' => true]);
            }
        }
        foreach ([
            ['promo_fin_de_semana', 'MARKETING', 'Hola {{1}} 👋 Este fin de semana tenemos precios especiales en nuestros productos más pedidos. Escríbenos y separa tu pedido. ¡Delivery gratis desde S/ 150!'],
            ['recordatorio_pago', 'UTILITY', 'Hola {{1}}, tu pedido #{{2}} está listo. Te recordamos completar el pago para incluirlo en la próxima ruta de reparto.'],
            ['encuesta_entrega', 'UTILITY', 'Hola {{1}}, ¿cómo te fue con tu pedido? Responde con una nota del 1 al 5. ¡Tu opinión nos ayuda a mejorar!'],
        ] as [$name, $category, $body]) {
            WhatsAppTemplate::firstOrCreate(['name' => $name, 'language' => 'es'], ['category' => $category, 'status' => 'APPROVED', 'body' => $body, 'supported' => true, 'synced_at' => now()]);
        }

        $audit = AuditSetting::current();
        $audit->forceFill(['summaries_enabled' => true, 'period_summaries_enabled' => true])->save();
    }

    // ——————————————————————— Clientes ———————————————————————

    private function contacts(): void
    {
        $total = (int) round($this->days * 15);
        $tags = Tag::pluck('id', 'nombre');
        $used = Contact::pluck('whatsapp_id')->flip();
        $list = [];

        for ($i = 0; $i < $total; $i++) {
            do {
                $wa = '519'.mt_rand(10000000, 99999999);
            } while (isset($used[$wa]));
            $used[$wa] = true;

            $business = $this->chance(0.06) ? $this->pick(ShowcaseText::BUSINESSES) : null;
            $female = $this->chance(0.55);
            $first = $this->pick($female ? ShowcaseText::FIRST_F : ShowcaseText::FIRST_M);
            $last = $this->pick(ShowcaseText::LAST);
            $full = $business ?: "$first $last".($this->chance(0.4) ? ' '.$this->pick(ShowcaseText::LAST) : '');
            $district = $this->pick(array_keys(ShowcaseText::DISTRICTS));
            [$lat, $lng] = ShowcaseText::DISTRICTS[$district];

            $contact = new Contact();
            $contact->forceFill([
                'whatsapp_id' => $wa,
                'channel' => 'whatsapp',
                'nombre_whatsapp' => $this->chance(0.75) ? ($business ? Str::limit($business, 24, '') : $first.($this->chance(0.4) ? " $last" : '')) : null,
                'nombre_personalizado' => $this->chance(0.65) ? $full : null,
                'contador_sin_leer' => 0,
                'created_at' => $this->start->copy()->subDays(mt_rand(0, 200))->setTime(mt_rand(8, 21), mt_rand(0, 59)),
            ])->save();

            $frequent = $business !== null || $this->chance(0.22);
            $this->weights[$contact->id] = $frequent ? 7 : 1;
            $list[$contact->id] = [
                'contact' => $contact, 'first' => $business ? Str::before($full, ' ') : $first, 'full' => $full, 'business' => (bool) $business,
                'district' => $district, 'lat' => $lat + (mt_rand(-90, 90) / 10000), 'lng' => $lng + (mt_rand(-90, 90) / 10000),
                'address' => $this->pick(ShowcaseText::STREETS).' '.mt_rand(100, 2999).($this->chance(0.35) ? ', dpto. '.mt_rand(101, 1204) : ''),
                'reference' => $this->pick(ShowcaseText::REFERENCES), 'frequent' => $frequent,
            ];

            $attach = [];
            if ($frequent && isset($tags['Cliente frecuente'])) {
                $attach[] = $tags['Cliente frecuente'];
            }
            if ($business) {
                $attach = array_merge($attach, array_filter([$tags['Restaurante'] ?? null, $this->chance(0.6) ? ($tags['Mayorista'] ?? null) : null, $this->chance(0.5) ? ($tags['Pide factura'] ?? null) : null]));
            }
            if ($this->chance(0.05) && isset($tags['VIP'])) {
                $attach[] = $tags['VIP'];
            }
            if ($attach) {
                $contact->tags()->syncWithoutDetaching(array_unique($attach));
            }
            if ($this->chance(0.1)) {
                ContactNote::create(['contact_id' => $contact->id, 'user_id' => array_rand($this->operators), 'body' => $this->pick(ShowcaseText::NOTES), 'created_at' => $this->randomTime($this->start->copy()->addDays(mt_rand(0, $this->days - 1)))]);
            }
        }
        $this->contacts = collect($list);
    }

    // ——————————————————————— Chats y pedidos ———————————————————————

    private function chats(): void
    {
        for ($d = 0; $d <= $this->days; $d++) {
            $day = $this->start->copy()->addDays($d);
            if ($day->gt($this->now)) {
                break;
            }
            $weekday = $day->isoWeekday();
            $base = $weekday === 7 ? 24 : ($weekday === 6 ? 50 : 64);
            $trend = 0.85 + 0.25 * ($d / max(1, $this->days)); // el negocio crece un poco
            $count = (int) round($base * $trend * (0.85 + mt_rand(0, 30) / 100));
            if ($day->isSameDay($this->now)) {
                $count = (int) round($count * $this->dayShare($this->now));
            }

            $picked = $this->pickContacts($count);
            foreach ($picked as $contactId) {
                $first = $this->firstMessageTime($day);
                if ($first->gt($this->now)) {
                    continue;
                }
                $this->chatDay($this->contacts[$contactId], $first);
            }
            $this->flushMessages();
        }
        $this->flushMessages(true);
    }

    private function chatDay(array $c, Carbon $at): void
    {
        $operator = $this->operatorAt($at);
        $hour = (int) $at->format('G');
        $boost = $operator ? $this->operators[$operator->id]['sales'] : 1;
        $scenario = $this->weighted($operator ? [
            'venta' => (int) round(30 * $boost), 'venta_ia' => 6, 'precios' => 18, 'delivery' => 10, 'seguimiento' => 11, 'reclamo' => 0, 'horario' => 6,
            'mayorista' => $c['business'] ? 14 : 2, 'gracias' => 5,
        ] : [
            'venta_ia' => 30, 'horario' => 25, 'delivery' => 15, 'precios' => 15, 'sin_respuesta' => 15,
        ]);
        if ($operator && $this->chance($this->operators[$operator->id]['complaints'])) {
            $scenario = 'reclamo';
        }
        if ($operator && $this->chance($this->operators[$operator->id]['misses'])) {
            $scenario = 'sin_respuesta';
        }

        $conversation = $this->conversation($c, $at, $operator);
        $script = new ChatScript($this, $c, $operator, $at, $this->now);
        $result = $script->play($scenario);
        $this->chatDays++;

        foreach ($result['messages'] as $m) {
            $this->messageRows[] = $this->messageRow($conversation, $m);
        }
        $this->lastActivity[$conversation->id] = [
            'at' => end($result['messages'])['at'], 'incoming_last' => end($result['messages'])['who'] === 'C',
            'user_id' => $result['agent']?->id, 'ai' => $result['ai_only'], 'unread' => $result['unread'],
        ];
        if ($result['agent'] && $conversation->user_id !== $result['agent']->id) {
            $conversation->forceFill(['user_id' => $result['agent']->id, 'assigned_at' => $at])->saveQuietly();
        }

        $order = null;
        if ($result['order']) {
            $order = $this->order($c, $conversation, $result);
        }
        if ($result['ai_turns']) {
            $this->aiTurns($conversation, $result);
        }
        if ($result['alert']) {
            $this->alert($conversation, $order, $result);
        }

        $this->scenarios[$conversation->id.'|'.$at->toDateString()] = $result['summary'] + ['sales_user' => $result['agent']?->id];
    }

    private function conversation(array $c, Carbon $at, ?User $operator): Conversation
    {
        $id = $c['contact']->id;
        if (! isset($this->conversations[$id])) {
            $conv = new Conversation();
            $conv->forceFill([
                'contact_id' => $id, 'whatsapp_account_id' => $this->lineId, 'user_id' => $operator?->id, 'estado' => 'bot',
                'abierta_at' => $at, 'assigned_at' => $operator ? $at : null, 'unread_count' => 0, 'created_at' => $at, 'updated_at' => $at,
            ])->saveQuietly();
            $this->conversations[$id] = $conv;
        }

        return $this->conversations[$id];
    }

    private function messageRow(Conversation $conv, array $m): array
    {
        $at = $m['at'];
        $out = $m['who'] !== 'C';
        $age = $this->now->diffInMinutes($at, true);
        $estado = $out ? ($age < 3 ? 'sent' : ($age < 30 && $this->chance(0.4) ? 'delivered' : 'read')) : 'delivered';
        $this->messageCount++;

        return [
            'conversation_id' => $conv->id,
            'contact_id' => $conv->contact_id,
            'user_id' => $m['who'] === 'A' ? $m['user_id'] : null,
            'whatsapp_account_id' => $this->lineId,
            'meta_message_id' => 'wamid.HBgL'.strtoupper(Str::random(40)),
            'direccion' => $out ? 'outgoing' : 'incoming',
            'origin' => match ($m['who']) { 'A' => 'agent', 'I' => 'ai', 'S' => 'system', default => null },
            'tipo' => 'text',
            'estado' => $estado,
            'texto_cuerpo' => $m['text'],
            'sent_at' => $out ? $this->ts($at) : null,
            'delivered_at' => $out && $estado !== 'sent' ? $this->ts($at->copy()->addSeconds(2)) : null,
            'read_at' => $out && $estado === 'read' ? $this->ts($at->copy()->addSeconds(mt_rand(20, 600))) : null,
            'created_at' => $this->ts($at),
            'updated_at' => $this->ts($at),
        ];
    }

    private function flushMessages(bool $force = false): void
    {
        if (! $this->messageRows || (! $force && count($this->messageRows) < 1500)) {
            return;
        }
        foreach (array_chunk($this->messageRows, 500) as $chunk) {
            DB::table('messages')->insert($chunk);
        }
        $this->messageRows = [];
    }

    private function order(array $c, Conversation $conv, array $result): Order
    {
        $items = $result['order']['items'];
        $subtotal = round(array_sum(array_column($items, 'total_linea')), 2);
        $zone = $this->zoneFor($c['district']);
        $delivery = $zone ? ((float) $zone->free_shipping_min_amount > 0 && $subtotal >= (float) $zone->free_shipping_min_amount ? 0 : (float) $zone->cost) : 10;
        $method = $this->methodFor($result['order']['pay']);
        $cash = in_array($method?->type, ['efectivo', 'contra_entrega'], true);
        $at = $result['order']['at'];
        $agent = $result['agent'];

        $order = new Order();
        $order->forceFill([
            'conversation_id' => $conv->id, 'contact_id' => $c['contact']->id,
            'seller_type' => $agent ? 'humano' : 'ia', 'user_id' => $agent?->id,
            'client_name' => $c['full'], 'phone' => $c['contact']->whatsapp_id, 'address' => $c['address'], 'district' => $c['district'],
            'reference' => $c['reference'], 'delivery_zone_id' => $zone?->id,
            'order_details' => collect($items)->map(fn ($l) => self::qty($l['cantidad'], $l['unidad']).' '.$l['nombre'].' (S/ '.number_format($l['precio_unitario'], 2).' c/u) = S/ '.number_format($l['total_linea'], 2))->implode("\n"),
            'items' => $items, 'subtotal' => $subtotal, 'delivery_cost' => $delivery, 'total' => round($subtotal + $delivery, 2),
            'payment_method_id' => $method?->id, 'status' => $cash ? 'pago_revision' : 'pendiente_pago',
            'context' => $agent ? 'Pedido tomado por '.$agent->nombre.' por WhatsApp.' : 'Pedido registrado por la IA',
            'delivery_lat' => $c['lat'], 'delivery_lng' => $c['lng'], 'location_source' => $this->chance(0.7) ? 'pin' : 'whatsapp',
            'tracking_token' => Str::random(40),
            'created_at' => $at, 'updated_at' => $at,
        ])->save();
        $this->orderCount++;

        // Pago y salida.
        $paidAt = $cash ? null : $at->copy()->addMinutes(mt_rand(3, 40));
        // Lo más reciente todavía espera el pago o la revisión, como en un día normal.
        $fresh = $at->gt($this->now->copy()->subHours(3));
        if ($paidAt && ($paidAt->gt($this->now) || ($fresh && $this->chance(0.35)))) {
            $paidAt = null;
        }
        $cancel = $this->chance(0.05) || (! $cash && ! $paidAt && ! $fresh);
        if ($cancel) {
            $order->forceFill(['status' => 'cancelado', 'updated_at' => $at->copy()->addHours(mt_rand(1, 5))->min($this->now)])->save();

            return $order;
        }
        if ($paidAt) {
            Payment::create(['order_id' => $order->id, 'payment_method_id' => $method->id, 'provider' => 'manual', 'method' => $method->type, 'status' => 'paid', 'amount' => $order->total,
                'currency' => 'PEN', 'reviewed_by' => $agent?->id ?? $this->supervisor->id, 'reviewed_at' => $paidAt, 'paid_at' => $paidAt, 'created_at' => $paidAt, 'updated_at' => $paidAt]);
            $order->forceFill(['status' => 'aprobado_delivery', 'paid_at' => $paidAt, 'user_id' => $order->user_id ?? ($agent?->id)])->save();
        } elseif ($cash) {
            $approved = $at->copy()->addMinutes(mt_rand(2, 25));
            if ($approved->lte($this->now) && ! ($fresh && $this->chance(0.3))) {
                $order->forceFill(['status' => 'aprobado_delivery'])->save();
            }
        }

        if ($order->status === 'aprobado_delivery') {
            $run = $this->runFor($at);
            if ($run) {
                $order->forceFill(['delivery_run_id' => $run->id, 'repartidor_id' => $run->repartidor_id])->save();
                $this->runOrders[$run->id][] = $order->id;
            }
        }

        return $order;
    }

    private function aiTurns(Conversation $conv, array $result): void
    {
        $ai = AiSetting::current();
        foreach ($result['ai_turns'] as $at) {
            $in = mt_rand(2600, 7200);
            $out = mt_rand(60, 260);
            $cached = (int) ($in * mt_rand(55, 80) / 100);
            AiTurn::create([
                'conversation_id' => $conv->id, 'is_simulation' => false, 'provider' => $ai->provider ?: 'anthropic', 'model' => $ai->resolvedModel(),
                'status' => 'ok', 'input_tokens' => $in, 'output_tokens' => $out, 'cache_read_tokens' => $cached, 'cache_write_tokens' => 0,
                'cost' => round(($in - $cached) * 1.0 / 1e6 + $cached * 0.1 / 1e6 + $out * 5.0 / 1e6, 6), 'duration_ms' => mt_rand(1400, 5200),
            ])->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
        }
    }

    private function alert(Conversation $conv, ?Order $order, array $result): void
    {
        [$type, $reason, $severity, $key] = $result['alert'];
        $at = $result['alert_at'];
        $resolved = $at->lt($this->now->copy()->subHours(3)) || $this->chance(0.4);
        AiAlert::create([
            'conversation_id' => $conv->id, 'order_id' => $order?->id, 'type' => $type, 'reason' => $reason, 'severity' => $severity,
            'key_message' => $key, 'ai_context' => $result['summary']['summary'], 'is_resolved' => $resolved,
            'resolved_by_user_id' => $resolved ? ($result['agent']?->id ?? $this->supervisor->id) : null,
        ])->forceFill(['created_at' => $at, 'updated_at' => $resolved ? $at->copy()->addMinutes(mt_rand(3, 60))->min($this->now) : $at])->saveQuietly();
    }

    // ——————————————————————— Reparto ———————————————————————

    private function runFor(Carbon $orderAt): ?DeliveryRun
    {
        $planner = app(DeliverySchedulePlanner::class);
        for ($i = 0; $i < 4; $i++) {
            $date = $orderAt->copy()->addDays($i)->toDateString();
            foreach ($planner->forDate($date)['runs'] as $slot) {
                $cutoff = Carbon::parse($date.' '.$slot['cutoff_time'], self::TZ)->subDays($slot['cutoff_days_before']);
                if ($orderAt->lte($cutoff)) {
                    return $this->runRecord($date, $slot);
                }
            }
        }

        return null;
    }

    private function runRecord(string $date, array $slot): DeliveryRun
    {
        $key = $date.'|'.$slot['source_type'].'|'.$slot['source_id'];
        if (! isset($this->runs[$key])) {
            $index = count($this->runs);
            $run = DeliveryRun::whereDate('delivery_date', $date)->where('schedule_id', $slot['schedule_id'])->where('name', $slot['name'])->first() ?? new DeliveryRun();
            $run->forceFill([
                'delivery_date' => $date, 'schedule_id' => $slot['schedule_id'], 'schedule_exception_id' => $slot['schedule_exception_id'],
                'name' => $slot['name'], 'departure_time' => $slot['departure_time'].':00', 'cutoff_time' => $slot['cutoff_time'].':00',
                'cutoff_days_before' => $slot['cutoff_days_before'], 'max_stops' => $slot['max_stops'],
                'repartidor_id' => $run->repartidor_id ?? $this->drivers[$index % $this->drivers->count()]->id, 'status' => DeliveryRun::PLANNED,
            ])->save();
            $this->runs[$key] = $run;
        }

        return $this->runs[$key];
    }

    /** Ordena las paradas, marca salidas, llegadas, entregas, no entregados y el cuadre de caja de cada día. */
    private function deliveries(): void
    {
        $settlements = [];
        foreach ($this->runs as $run) {
            $orders = Order::whereIn('id', $this->runOrders[$run->id] ?? [])->get();
            if ($orders->isEmpty()) {
                $run->forceFill(['status' => Carbon::parse($run->delivery_date->toDateString().' '.$run->departure_time, self::TZ)->lt($this->now) ? DeliveryRun::COMPLETED : DeliveryRun::PLANNED])->save();

                continue;
            }
            // Ruta simple: de la más cercana al almacén a la más lejana.
            $orders = $orders->sortBy(fn ($o) => hypot($o->delivery_lat + 12.0775, $o->delivery_lng + 77.0870))->values();
            $departure = Carbon::parse($run->delivery_date->toDateString().' '.$run->departure_time, self::TZ);
            $cursor = $departure->copy()->addMinutes(mt_rand(5, 15));
            $started = $departure->lte($this->now);
            $done = true;

            foreach ($orders as $i => $order) {
                $cursor->addMinutes(mt_rand(9, 22));
                $changes = ['route_position' => $i + 1, 'delivery_window_start' => $cursor->copy()->subMinutes(20)->format('H:i'), 'delivery_window_end' => $cursor->copy()->addMinutes(25)->format('H:i')];
                if ($started) {
                    $changes['loaded_at'] = $departure->copy()->subMinutes(mt_rand(10, 25));
                    $changes['loaded_by'] = $run->repartidor_id;
                }
                if ($started && $cursor->lte($this->now)) {
                    $failed = $this->chance(0.035);
                    $paysCash = in_array($order->paymentMethod?->type, ['efectivo', 'contra_entrega'], true);
                    $changes += $failed ? [
                        'status' => 'no_entregado', 'failed_at' => $cursor, 'delivery_attempts' => 1,
                        'failure_reason' => $this->pick(['no_responde', 'direccion', 'otro_horario']), 'failure_note' => 'Se llamó dos veces al cliente sin respuesta.',
                    ] : [
                        'status' => 'entregado', 'arrived_at' => $cursor->copy()->subMinutes(mt_rand(1, 4)), 'delivered_at' => $cursor,
                        'arrival_lat' => $order->delivery_lat, 'arrival_lng' => $order->delivery_lng, 'arrival_accuracy' => mt_rand(5, 25),
                        'cash_collected' => $paysCash ? $order->total : null, 'paid_at' => $order->paid_at ?? ($paysCash ? $cursor : null),
                        'delivery_synced_at' => $cursor,
                    ];
                    if (! $failed && $this->chance(0.45) && $cursor->lt($this->now->copy()->subHours(2))) {
                        $changes += ['rating' => $this->weighted([5 => 62, 4 => 28, 3 => 7, 2 => 2, 1 => 1]), 'survey_sent_at' => $cursor->copy()->addHour(), 'rated_at' => $cursor->copy()->addHours(mt_rand(1, 6))];
                    }
                    if (! $failed && $paysCash) {
                        $settlements[$run->repartidor_id.'|'.$run->delivery_date->toDateString()][] = $order->id;
                    }
                } elseif ($started) {
                    $changes['status'] = 'en_ruta';
                    $done = false;
                } else {
                    $done = false;
                }
                $order->forceFill($changes + ['updated_at' => min($cursor, $this->now)])->save();
            }

            $run->forceFill([
                'status' => ! $started ? DeliveryRun::PLANNED : ($done ? DeliveryRun::COMPLETED : DeliveryRun::IN_ROUTE),
                'started_at' => $started ? $departure->copy()->addMinutes(mt_rand(0, 8)) : null,
                'completed_at' => $started && $done ? $cursor->copy()->addMinutes(mt_rand(15, 30)) : null,
                'last_lat' => $started && ! $done ? -12.09 + mt_rand(-200, 200) / 10000 : null,
                'last_lng' => $started && ! $done ? -77.04 + mt_rand(-200, 200) / 10000 : null,
                'last_location_at' => $started && ! $done ? $this->now->copy()->subMinutes(mt_rand(0, 3)) : null,
            ])->save();
        }

        // Cuadre de caja de cada repartidor, solo de días cerrados.
        foreach ($settlements as $key => $ids) {
            [$driverId, $date] = explode('|', $key);
            if ($date >= $this->now->toDateString()) {
                continue;
            }
            $expected = round((float) Order::whereIn('id', $ids)->sum('total'), 2);
            $diff = $this->chance(0.08) ? -round(mt_rand(1, 6) * 0.5, 2) : 0.0;
            $settlement = CashSettlement::create([
                'repartidor_id' => (int) $driverId, 'date' => $date, 'orders_count' => count($ids), 'expected' => $expected, 'collected' => $expected + $diff,
                'handed_over' => $expected + $diff, 'difference' => $diff, 'order_ids' => array_values($ids),
                'note' => $diff ? 'Faltó vuelto en una entrega; se descuenta en la siguiente liquidación.' : null, 'closed_by' => $this->supervisor->id,
            ]);
            $settlement->forceFill(['created_at' => Carbon::parse($date.' 19:'.mt_rand(10, 50), self::TZ)])->saveQuietly();
            Order::whereIn('id', $ids)->update(['cash_settlement_id' => $settlement->id]);
        }
    }

    // ——————————————————————— Llamadas, campañas, chat interno ———————————————————————

    private function calls(): void
    {
        $number = TelephonyNumber::query()->first() ?? TelephonyNumber::create(['provider' => 'twilio', 'provider_sid' => 'PN'.Str::lower(Str::random(32)), 'phone_number' => '+5117'.mt_rand(100000, 999999), 'friendly_name' => 'Central de pedidos', 'is_active' => true]);
        $contacts = $this->contacts->values();

        for ($d = 0; $d <= $this->days; $d++) {
            $day = $this->start->copy()->addDays($d);
            $count = $day->isoWeekday() === 7 ? mt_rand(2, 5) : mt_rand(8, 16);
            for ($i = 0; $i < $count; $i++) {
                $at = $this->firstMessageTime($day);
                if ($at->gt($this->now)) {
                    continue;
                }
                $c = $this->chance(0.75) ? $contacts[mt_rand(0, $contacts->count() - 1)] : null;
                $operator = $this->operatorAt($at);
                $outcome = $operator ? $this->weighted(['answered' => 78, 'missed' => 12, 'voicemail' => 7, 'busy' => 3]) : $this->weighted(['missed' => 55, 'voicemail' => 45]);
                $outbound = $operator && $outcome === 'answered' && $this->chance(0.15);
                $ring = mt_rand(4, 24);
                $talk = $outcome === 'answered' ? (int) min(900, max(35, round(exp(log(150) + $this->normal() * 0.6)))) : 0;
                $from = $c ? '+'.$c['contact']->whatsapp_id : '+519'.mt_rand(10000000, 99999999);

                $call = new Call();
                $call->forceFill([
                    'provider' => 'twilio', 'provider_sid' => 'CA'.Str::lower(Str::random(32)), 'telephony_number_id' => $number->id,
                    'contact_id' => $c['contact']->id ?? null, 'user_id' => $outcome === 'answered' ? $operator->id : null,
                    'direction' => $outbound ? 'outbound' : 'inbound', 'from' => $outbound ? $number->phone_number : $from, 'to' => $outbound ? $from : $number->phone_number,
                    'status' => match ($outcome) { 'answered', 'voicemail' => 'completed', 'busy' => 'busy', default => 'no-answer' },
                    'outcome' => $outcome, 'answered_by' => $outcome === 'answered' ? 'agent' : null, 'caller_city' => 'Lima', 'caller_country' => 'PE',
                    'started_at' => $at, 'answered_at' => $outcome === 'answered' ? $at->copy()->addSeconds($ring) : null,
                    'ended_at' => $at->copy()->addSeconds($ring + $talk + ($outcome === 'voicemail' ? mt_rand(15, 50) : 0)),
                    'duration' => $ring + $talk, 'talk_seconds' => $talk, 'price' => $talk ? -round($talk / 60 * 0.0085, 4) : null, 'price_unit' => 'USD',
                    'voicemail_duration' => $outcome === 'voicemail' ? mt_rand(12, 45) : null,
                    'transcript' => $outcome === 'voicemail' ? 'Hola, buenas, llamaba para hacer un pedido para mañana, por favor devuélvanme la llamada. Gracias.' : null,
                    'summary' => $outcome === 'answered' && $this->chance(0.6) ? $this->pick(ShowcaseText::CALL_SUMMARIES) : ($outcome === 'voicemail' ? 'Dejó un mensaje para hacer un pedido para mañana; pide que le devuelvan la llamada.' : null),
                    'transcribed_at' => $outcome === 'voicemail' ? $at->copy()->addMinutes(2) : null,
                    'created_at' => $at, 'updated_at' => $at,
                ])->save();
            }
        }
    }

    private function campaigns(): void
    {
        $template = WhatsAppTemplate::where('name', 'promo_fin_de_semana')->first();
        if (! $template) {
            return;
        }
        $fridays = collect(range(0, $this->days))->map(fn ($d) => $this->start->copy()->addDays($d))
            ->filter(fn ($day) => $day->isoWeekday() === 5 && $day->lt($this->now->copy()->subDay()))->values();
        foreach ($fridays->slice(-3) as $n => $friday) {
            $at = $friday->copy()->setTime(11, 0);
            $campaign = new Campaign();
            $campaign->forceFill([
                'name' => 'Promo fin de semana '.$friday->format('d/m'), 'status' => 'completed', 'template_name' => $template->name, 'template_language' => 'es',
                'params' => ['body' => ['{{nombre}}']], 'filters' => ['tags' => ['Cliente frecuente']], 'per_minute' => 30,
                'scheduled_at' => $at, 'started_at' => $at, 'finished_at' => $at->copy()->addMinutes(25), 'created_by' => $this->supervisor->id, 'created_at' => $at->copy()->subDay(),
            ])->save();

            $targets = $this->contacts->filter(fn ($c) => $c['frequent'])->keys()->shuffle()->take(mt_rand(90, 140));
            $sent = 0;
            foreach ($targets as $i => $contactId) {
                $c = $this->contacts[$contactId];
                $sentAt = $at->copy()->addSeconds($i * 2);
                $conversation = $this->conversation($c, $sentAt, null);
                $skip = $this->chance(0.03);
                $messageId = null;
                if (! $skip) {
                    $row = $this->messageRow($conversation, ['who' => 'S', 'at' => $sentAt, 'text' => str_replace('{{1}}', $c['first'], $template->body), 'user_id' => null]);
                    $row['tipo'] = 'template';
                    $messageId = DB::table('messages')->insertGetId($row);
                    $sent++;
                }
                $replied = ! $skip && $this->chance(0.18);
                DB::table('campaign_recipients')->insert([
                    'campaign_id' => $campaign->id, 'contact_id' => $contactId, 'message_id' => $messageId, 'status' => $skip ? 'skipped' : 'sent',
                    'skip_reason' => $skip ? 'Número sin WhatsApp' : null, 'sent_at' => $skip ? null : $this->ts($sentAt),
                    'replied_at' => $replied ? $this->ts($sentAt->copy()->addMinutes(mt_rand(5, 300))) : null,
                    'created_at' => $this->ts($at), 'updated_at' => $this->ts($at),
                ]);
            }
            $campaign->forceFill(['recipients_count' => $targets->count()])->saveQuietly();
        }

        $next = $this->now->copy()->next(Carbon::FRIDAY)->setTime(11, 0);
        $scheduled = new Campaign();
        $scheduled->forceFill([
            'name' => 'Promo fin de semana '.$next->format('d/m'), 'status' => 'scheduled', 'template_name' => $template->name, 'template_language' => 'es',
            'params' => ['body' => ['{{nombre}}']], 'filters' => ['tags' => ['Cliente frecuente']], 'per_minute' => 30, 'scheduled_at' => $next,
            'recipients_count' => 0, 'created_by' => $this->supervisor->id,
        ])->save();
    }

    private function internalChat(): void
    {
        $team = collect($this->operators)->pluck('user')->push($this->supervisor)->merge($this->drivers);
        $group = InternalConversation::create(['title' => 'Equipo de ventas', 'is_group' => true]);
        $group->users()->syncWithoutDetaching($team->pluck('id')->all());

        for ($d = max(0, $this->days - 10); $d <= $this->days; $d++) {
            $day = $this->start->copy()->addDays($d);
            foreach (array_slice(ShowcaseText::INTERNAL, mt_rand(0, 3), mt_rand(1, 3)) as [$text, $reply]) {
                $at = $day->copy()->setTime(mt_rand(8, 19), mt_rand(0, 59));
                if ($at->gt($this->now)) {
                    continue;
                }
                $sender = $this->chance(0.5) ? $this->supervisor : $team->random();
                $answer = $team->where('id', '!=', $sender->id)->random();
                foreach ([[$sender, $text, $at], [$answer, $reply, $at->copy()->addMinutes(mt_rand(1, 6))]] as [$who, $body, $when]) {
                    InternalMessage::create(['internal_conversation_id' => $group->id, 'sender_id' => $who->id, 'body' => $body])
                        ->forceFill(['created_at' => $when->min($this->now), 'updated_at' => $when->min($this->now)])->saveQuietly();
                }
            }
        }
        $group->forceFill(['updated_at' => $this->now])->saveQuietly();
    }

    /** Estado final de cada chat: los viejos cerrados, los de hoy abiertos con su operador o con la IA. */
    private function finishConversations(): void
    {
        foreach ($this->conversations as $conv) {
            $last = $this->lastActivity[$conv->id] ?? null;
            if (! $last) {
                $conv->forceFill(['estado' => 'cerrada', 'cerrada_at' => $conv->created_at->copy()->addHours(2)])->saveQuietly();

                continue;
            }
            $recent = $last['at']->gt($this->now->copy()->subHours(30));
            $estado = ! $recent ? 'cerrada' : ($last['ai'] ? 'bot' : ($last['incoming_last'] ? 'pendiente' : 'humano'));
            $conv->forceFill([
                'estado' => $estado, 'cerrada_at' => $estado === 'cerrada' ? $last['at']->copy()->addHours(mt_rand(2, 8)) : null,
                'unread_count' => $recent && $last['incoming_last'] ? $last['unread'] : 0, 'updated_at' => $last['at'],
                'queued_at' => $estado === 'pendiente' && ! $last['user_id'] ? $last['at'] : null,
            ])->saveQuietly();
            if ($recent && $last['incoming_last']) {
                Contact::whereKey($conv->contact_id)->update(['contador_sin_leer' => $last['unread']]);
            }
        }

        // Quién está conectado ahora mismo.
        foreach ($this->operators as $op) {
            $on = \App\Services\Chat\ChatRouter::onShift($op['user']->chat_shift, $this->now);
            $op['user']->forceFill(['esta_en_linea' => $on, 'ultima_conexion' => $on ? $this->now : $this->now->copy()->subHours(mt_rand(3, 20)), 'ultima_actividad' => $on ? $this->now->copy()->subMinutes(mt_rand(0, 4)) : null])->saveQuietly();
        }
    }

    // ——————————————————————— Métricas e informes ———————————————————————

    private function metrics(): void
    {
        $daily = app(DailyChatMetrics::class);
        $agents = app(AgentMetricsService::class);
        $model = AuditSetting::current()->aiSettings()->resolvedModel();

        for ($d = 0; $d <= $this->days; $d++) {
            $date = $this->start->copy()->addDays($d)->toDateString();
            if ($date > $this->now->toDateString()) {
                break;
            }
            $daily->build($date);
            // Lo que pondría la IA: tema, motivo, sentimiento, resultado y resumen.
            foreach (DailyConversationSummary::where('date', $date)->where('ai_status', 'pending')->get() as $row) {
                $info = $this->scenarios[$row->conversation_id.'|'.$date] ?? null;
                if (! $info) {
                    $row->forceFill(['ai_status' => 'skipped', 'sentiment' => 'neutral', 'outcome' => 'consulta', 'summary' => 'Consulta breve sin pedido.'])->save();

                    continue;
                }
                $in = mt_rand(500, 1400);
                $out = mt_rand(70, 140);
                $row->forceFill([
                    'topic' => $info['topic'], 'reason' => $info['reason'], 'sentiment' => $info['sentiment'], 'outcome' => $info['outcome'], 'summary' => $info['summary'],
                    'ai_status' => 'ok', 'input_tokens' => $in, 'output_tokens' => $out, 'cost' => round($in * 1.0 / 1e6 + $out * 5.0 / 1e6, 6),
                ])->save();
            }
            $agents->build($date);
        }

        $settings = AuditSetting::current();
        $settings->forceFill(['last_run_at' => $this->now->copy()->setTime(0, 15), 'last_run_date' => $this->now->copy()->subDay()->toDateString(), 'last_error' => null, 'summary_model' => $settings->summary_model ?: null])->save();
        unset($model);
    }

    private function periodReports(): void
    {
        $summarizer = app(PeriodSummarizer::class);
        $operatorIds = array_keys($this->operators);
        $settings = AuditSetting::current();
        $was = [$settings->summaries_enabled, $settings->period_summaries_enabled];
        // Se calculan los números sin IA y el texto se redacta aquí con esos mismos números.
        $settings->forceFill(['period_summaries_enabled' => false])->save();

        $weeks = [];
        for ($d = 0; $d <= $this->days; $d++) {
            [$from, $to] = PeriodSummarizer::weekBounds($this->start->copy()->addDays($d)->toDateString());
            if ($from >= $this->start->toDateString() && $to < $this->now->toDateString()) {
                $weeks[$from] = $to;
            }
        }
        foreach ($weeks as $from => $to) {
            foreach (array_merge([null], $operatorIds) as $userId) {
                $row = $summarizer->generateOne('week', $from, $to, $userId);
                $row->forceFill(['summary' => $this->periodText('week', $row, $userId), 'ai_status' => 'ok', 'cost' => round(mt_rand(80, 220) / 100000, 6)])->save();
            }
        }

        [$mFrom, $mTo] = PeriodSummarizer::monthBounds($this->now->copy()->subMonthNoOverflow()->toDateString());
        if ($mFrom >= $this->start->toDateString()) {
            foreach (array_merge([null], $operatorIds) as $userId) {
                $row = $summarizer->generateOne('month', $mFrom, $mTo, $userId);
                $row->forceFill(['summary' => $this->periodText('month', $row, $userId), 'ai_status' => 'ok', 'cost' => round(mt_rand(150, 400) / 100000, 6)])->save();
            }
        }

        $settings->forceFill(['summaries_enabled' => $was[0], 'period_summaries_enabled' => $was[1]])->save();
    }

    private function periodText(string $period, PeriodSummary $row, ?int $userId): string
    {
        $m = $row->metrics ?? [];
        $label = $period === 'week' ? 'la semana' : 'el mes';
        $reasons = collect($row->top_reasons ?? [])->keys()->take(3)->implode(', ', ' y ');
        $mins = fn ($s) => $s ? ($s < 90 ? $s.' segundos' : round($s / 60, 1).' minutos') : 'sin dato';
        $sales = 'S/ '.number_format((float) ($m['sales_amount'] ?? 0), 2);

        if (! $userId) {
            $best = collect($this->operators)->map(fn ($op) => ['name' => $op['user']->nombre, 'sales' => (float) \App\Models\AgentDailyMetric::where('user_id', $op['user']->id)->whereBetween('date', [$row->period_start, $row->period_end])->sum('sales_amount')])->sortByDesc('sales')->first();

            return "En {$label} el equipo atendió ".($m['chats'] ?? 0).' chats, '.($m['with_human'] ?? 0).' con intervención de un operador, y cerró '.($m['orders_closed'] ?? 0)." pedidos por {$sales}. "
                .'La primera respuesta tardó en promedio '.$mins($m['first_response_avg'] ?? null).'. '
                .($reasons ? "Los motivos más frecuentes fueron {$reasons}. " : '')
                .($best ? "{$best['name']} lideró en ventas. " : '')
                .(($m['unanswered'] ?? 0) > 0 ? 'Quedaron '.$m['unanswered'].' chats sin responder al cierre del día, sobre todo en el turno de la tarde: conviene reforzar la cobertura entre 7 y 9 p.m.' : 'No quedaron chats sin responder.');
        }

        $op = $this->operators[$userId] ?? null;
        $name = $op['user']->nombre ?? 'El operador';
        $avg = $m['first_response_avg'] ?? null;
        $tone = $avg === null ? '' : ($avg <= 90 ? 'Responde muy rápido y mantiene un trato cordial.' : ($avg <= 240 ? 'Sus tiempos de respuesta están dentro de lo esperado.' : 'Sus tiempos de respuesta están por encima del objetivo de 3 minutos y es el principal punto a mejorar.'));

        return "{$name} atendió ".($m['chats_attended'] ?? $m['chats'] ?? 0)." chats en {$label} y cerró ".($m['orders_closed'] ?? 0)." pedidos por {$sales}. "
            ."Primera respuesta promedio: {$mins($avg)}. {$tone} "
            .(($m['negative'] ?? 0) > 0 ? 'Tuvo '.$m['negative'].' conversaciones con clientes molestos, principalmente por demoras en la entrega. ' : '')
            .(($m['unanswered_chats'] ?? 0) > 0 ? 'Dejó '.$m['unanswered_chats'].' chats sin responder al cierre.' : 'Cerró todos sus chats del día.');
    }

    private function audits(): void
    {
        $metrics = app(AgentMetricsService::class);
        $weeks = PeriodSummary::where('period', 'week')->whereNull('user_id')->where('period_start', '>=', $this->start->toDateString())
            ->orderByDesc('period_start')->take(2)->get()->sortBy('period_start')->values();
        $ids = array_keys($this->operators);

        foreach ($weeks as $week) {
            $from = $week->period_start;
            $to = $week->period_end;
            $held = Carbon::parse($to, self::TZ)->addDay()->setTime(9, 0);
            $range = $metrics->range($from, $to)->keyBy('user_id');
            $review = [];
            foreach ($this->operators as $id => $op) {
                $r = $range[$id] ?? null;
                if (! $r) {
                    continue;
                }
                $review[] = $this->operatorReview($op, $r);
            }

            $audit = new Audit();
            $audit->forceFill([
                'title' => 'Auditoría semanal '.Carbon::parse($from)->format('d/m').' al '.Carbon::parse($to)->format('d/m'),
                'created_by' => $this->supervisor->id, 'period_from' => $from, 'period_to' => $to, 'status' => 'closed',
                'notes' => "Se revisaron tiempos de respuesta y chats sin responder.\nSe reforzará la cobertura de 7 a 9 p.m.\nSe recordó registrar referencias de dirección.",
                'summary' => $week->summary."\n\nAcuerdos: reforzar el turno de la tarde, responder en menos de 3 minutos y confirmar la dirección con referencia antes de cerrar cada pedido.",
                'operators_review' => $review, 'ai_status' => 'ok', 'cost' => round(mt_rand(300, 900) / 100000, 6), 'recording_seconds' => mt_rand(1500, 2700),
                'transcript' => null, 'started_at' => $held, 'closed_at' => $held->copy()->addMinutes(mt_rand(30, 50)), 'created_at' => $held->copy()->subMinutes(10), 'updated_at' => $held->copy()->addHour(),
            ])->save();
            $audit->participants()->sync($ids);

            foreach ($this->auditQuestions($range) as $i => [$question, $answer, $tools]) {
                AuditQuestion::create([
                    'user_id' => $this->supervisor->id, 'audit_id' => $audit->id, 'thread' => $audit->thread(), 'question' => $question, 'answer' => $answer, 'status' => 'ok',
                    'context' => ['from' => $from, 'to' => $to], 'tool_calls' => collect($tools)->map(fn ($t) => ['name' => $t])->all(),
                    'input_tokens' => mt_rand(4000, 9000), 'output_tokens' => mt_rand(150, 350), 'cost' => round(mt_rand(200, 600) / 100000, 6), 'duration_ms' => mt_rand(3000, 9000),
                ])->forceFill(['created_at' => $held->copy()->addMinutes(5 + $i * 7)])->saveQuietly();
            }

            foreach ($review as $r) {
                if (! $r['bottlenecks']) {
                    continue;
                }
                $due = $held->copy()->addDays(mt_rand(5, 12));
                $done = $due->lt($this->now) ? $this->chance(0.7) : $this->chance(0.2);
                AuditCommitment::create([
                    'audit_id' => $audit->id, 'user_id' => $r['user_id'], 'description' => $r['recommendations'][0] ?? 'Mejorar los tiempos de respuesta.',
                    'due_date' => $due->toDateString(), 'status' => $done ? 'done' : 'pending', 'source' => 'ai', 'done_at' => $done ? $due->copy()->subDays(mt_rand(0, 3))->min($this->now) : null,
                ]);
            }
            AuditCommitment::create(['audit_id' => $audit->id, 'user_id' => null, 'description' => 'Confirmar dirección y referencia antes de cerrar cada pedido.', 'due_date' => $held->copy()->addWeek()->toDateString(), 'status' => 'done', 'source' => 'manual', 'done_at' => $held->copy()->addDays(4)->min($this->now)]);
        }

        // Una sesión abierta para mostrar la sala.
        [$from] = PeriodSummarizer::weekBounds($this->now->toDateString());
        $open = new Audit();
        $open->forceFill([
            'title' => 'Seguimiento semanal '.Carbon::parse($from)->format('d/m').' al '.$this->now->format('d/m'), 'created_by' => $this->supervisor->id,
            'period_from' => $from, 'period_to' => $this->now->toDateString(), 'status' => 'open', 'started_at' => $this->now->copy()->subMinutes(5),
            'notes' => "Revisar compromisos de la semana pasada.\nVer chats sin responder de la tarde.",
        ])->save();
        $open->participants()->sync($ids);
    }

    private function operatorReview(array $op, array $r): array
    {
        $strengths = [];
        $bottlenecks = [];
        $recs = [];
        $avg = $r['first_response_avg'] ?? null;
        $name = $op['user']->nombre;

        if ($avg !== null && $avg <= 90) {
            $strengths[] = 'Primera respuesta en '.$avg.' segundos en promedio, de las más rápidas del equipo.';
        } elseif ($avg !== null && $avg > 240) {
            $bottlenecks[] = 'Primera respuesta de '.round($avg / 60, 1).' minutos en promedio, por encima del objetivo de 3 minutos.';
            $recs[] = 'Bajar la primera respuesta a menos de 3 minutos usando las respuestas rápidas.';
        }
        if (($r['orders_closed'] ?? 0) >= 15) {
            $strengths[] = 'Cerró '.$r['orders_closed'].' pedidos por S/ '.number_format((float) $r['sales_amount'], 2).'.';
        }
        if (($r['unanswered_chats'] ?? 0) >= 3) {
            $bottlenecks[] = 'Dejó '.$r['unanswered_chats'].' chats sin responder al cierre del turno.';
            $recs[] = 'Revisar la bandeja 15 minutos antes de terminar el turno y derivar lo pendiente.';
        }
        if (($r['negative'] ?? 0) >= 3) {
            $bottlenecks[] = $r['negative'].' clientes molestos, sobre todo por demoras en la entrega.';
            $recs[] = 'Avisar al cliente cuando su pedido pasa a la siguiente ruta y ofrecer una alternativa.';
        }
        if (! $strengths) {
            $strengths[] = 'Trato amable y ordenado con los clientes.';
        }
        if (! $recs && $bottlenecks) {
            $recs[] = 'Mantener el seguimiento de los pedidos hasta la entrega.';
        }

        return ['user_id' => $op['user']->id, 'name' => $name, 'strengths' => $strengths, 'bottlenecks' => $bottlenecks, 'recommendations' => $recs];
    }

    private function auditQuestions(Collection $range): array
    {
        $rows = collect($this->operators)->map(fn ($op, $id) => ['name' => $op['user']->nombre] + ($range[$id] ?? []))->filter(fn ($r) => isset($r['chats_attended']));
        $fast = $rows->filter(fn ($r) => $r['first_response_avg'] !== null)->sortBy('first_response_avg');
        $sales = $rows->sortByDesc('sales_amount');
        $fmt = fn ($s) => $s < 90 ? $s.' s' : round($s / 60, 1).' min';

        return [
            ['¿Quién respondió más rápido esta semana y quién fue el más lento?',
                '**'.$fast->first()['name'].'** fue la más rápida con '.$fmt($fast->first()['first_response_avg']).' de primera respuesta en promedio. **'.$fast->last()['name'].'** fue el más lento con '.$fmt($fast->last()['first_response_avg']).".\n"
                .$fast->map(fn ($r) => '- '.$r['name'].': '.$fmt($r['first_response_avg']).' · '.$r['chats_attended'].' chats')->implode("\n"),
                ['metricas_operadores']],
            ['¿Cómo fueron las ventas por operador?',
                'Lidera **'.$sales->first()['name'].'** con S/ '.number_format((float) $sales->first()['sales_amount'], 2).".\n"
                .$sales->map(fn ($r) => '- '.$r['name'].': '.$r['orders_closed'].' pedidos · S/ '.number_format((float) $r['sales_amount'], 2))->implode("\n"),
                ['metricas_operadores']],
            ['¿Cuáles fueron los reclamos más frecuentes?',
                "Los reclamos se concentraron en **demoras en la entrega** y en **calidad del producto**.\n- La mayoría ocurrió en pedidos de la ruta de la tarde.\n- Casi todos se resolvieron con reposición o descuento en la siguiente compra.",
                ['motivos_frecuentes', 'resumenes_diarios']],
        ];
    }

    // ——————————————————————— Ayudas ———————————————————————

    public function chance(float $p): bool
    {
        return mt_rand() / mt_getrandmax() < $p;
    }

    public function pick(array $items)
    {
        return $items[array_rand($items)];
    }

    public function weighted(array $weights)
    {
        $total = array_sum($weights);
        $r = mt_rand(1, max(1, $total));
        foreach ($weights as $key => $w) {
            if (($r -= $w) <= 0) {
                return $key;
            }
        }

        return array_key_first($weights);
    }

    public function normal(): float
    {
        $u = max(1e-9, mt_rand() / mt_getrandmax());
        $v = mt_rand() / mt_getrandmax();

        return sqrt(-2 * log($u)) * cos(2 * M_PI * $v);
    }

    public function profile(int $userId): array
    {
        return $this->operators[$userId];
    }

    public function products(): Collection
    {
        return $this->products;
    }

    public function bot(): string
    {
        return $this->bot;
    }

    public function zoneFor(string $district): ?DeliveryZone
    {
        $norm = fn ($s) => Str::lower(Str::ascii($s));

        return $this->zones->first(fn ($z) => collect($z->districts ?? [])->contains(fn ($d) => $norm($d) === $norm($district))) ?? $this->zones->first();
    }

    public function drivers(): Collection
    {
        return $this->drivers;
    }

    public function methodFor(string $kind): ?PaymentMethod
    {
        $types = $kind === 'cash' ? ['contra_entrega', 'efectivo'] : ['yape', 'plin', 'transferencia'];

        return $this->methods->first(fn ($m) => in_array($m->type, $types, true) && ($kind === 'cash' || $this->chance(0.6))) ?? $this->methods->first();
    }

    public static function qty(float $qty, ?string $unit): string
    {
        $n = fmod($qty, 1.0) == 0.0 ? (string) (int) $qty : rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');

        return $unit === 'kilo' ? $n.' kg' : $n.' und.';
    }

    /** Operador de turno a esa hora (el que tenga menos carga del día). */
    public function operatorAt(Carbon $at): ?User
    {
        $on = collect($this->operators)->filter(fn ($op) => \App\Services\Chat\ChatRouter::onShift($op['user']->chat_shift, $at));
        if ($on->isEmpty()) {
            return null;
        }

        return $on->random()['user'];
    }

    private function pickContacts(int $count): array
    {
        $chosen = [];
        $ids = array_keys($this->weights);
        $guard = 0;
        while (count($chosen) < $count && $guard++ < $count * 20) {
            $id = $ids[mt_rand(0, count($ids) - 1)];
            if (isset($chosen[$id]) || mt_rand(1, 7) > $this->weights[$id]) {
                continue;
            }
            $chosen[$id] = true;
        }

        return array_keys($chosen);
    }

    private function firstMessageTime(Carbon $day): Carbon
    {
        $hours = self::HOURS;
        if ($day->isoWeekday() === 7) {
            $hours = array_map(fn ($w, $h) => $h >= 9 && $h <= 15 ? $w : (int) ceil($w / 3), $hours, array_keys($hours));
            $hours = array_combine(array_keys(self::HOURS), $hours);
        }

        return $day->copy()->setTime($this->weighted($hours), mt_rand(0, 59), mt_rand(0, 59));
    }

    private function dayShare(Carbon $now): float
    {
        $total = array_sum(self::HOURS);
        $done = 0;
        foreach (self::HOURS as $h => $w) {
            if ($h < (int) $now->format('G')) {
                $done += $w;
            }
        }

        return max(0.05, $done / $total);
    }

    private function randomTime(Carbon $day): Carbon
    {
        return $day->copy()->setTime(mt_rand(8, 20), mt_rand(0, 59))->min($this->now);
    }

    private function ts(Carbon $at): string
    {
        return $at->copy()->timezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }
}
