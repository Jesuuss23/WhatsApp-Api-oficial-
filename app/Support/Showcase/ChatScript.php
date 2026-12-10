<?php

namespace App\Support\Showcase;

use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Guion de un chat de un día: quién escribe, qué dice y cuánto tarda cada uno
 * en responder según el operador de turno.
 */
class ChatScript
{
    private array $messages = [];
    private Carbon $cursor;
    private Carbon $endOfDay;
    private bool $agentSpoke = false;
    private array $aiTurns = [];

    public function __construct(private ShowcaseData $data, private array $c, private ?User $agent, Carbon $at, private Carbon $now)
    {
        $this->cursor = $at->copy();
        $this->endOfDay = $at->copy()->endOfDay();
    }

    public function play(string $scenario): array
    {
        $result = ['order' => null, 'alert' => null, 'alert_at' => null];
        $name = $this->c['first'];
        $p = $this->data->products()->random();
        $price = 'S/ '.number_format((float) $p->precio, 2);
        $per = $p->unidad === 'kilo' ? 'el kilo' : 'la unidad';
        $bot = $this->data->bot();
        $zone = $this->data->zoneFor($this->c['district']);
        $cost = $zone ? 'S/ '.number_format((float) $zone->cost, 2) : 'S/ 10.00';
        $free = $zone && (float) $zone->free_shipping_min_amount > 0 ? 'S/ '.number_format((float) $zone->free_shipping_min_amount, 0) : null;

        switch ($scenario) {
            case 'venta':
            case 'venta_ia':
                $human = $scenario === 'venta' && $this->agent;
                $items = $this->items($p);
                $pay = $this->data->chance(0.42) ? 'cash' : 'online';
                $this->c($this->data->pick(["Hola buenas, ¿tienen {$p->nombre}?", "Buenas, quisiera hacer un pedido", "Hola 👋 precio de {$p->nombre}?", "Buenos días, ¿todavía hay {$p->nombre}?", "Hola, para pedir para hoy"]));
                if ($human && $this->data->chance(0.5)) {
                    $this->ai("¡Hola {$name}! Soy {$bot} 😊 Sí tenemos {$p->nombre} a {$price} {$per}. En un momento te atiende un asesor para tomar tu pedido.");
                }
                $say = $human ? fn ($t) => $this->a($t) : fn ($t) => $this->ai($t);
                $say("Hola {$name}, ¡claro! {$p->nombre} está a {$price} {$per}. ¿Cuánto te separo?");
                $this->c($this->data->pick(['Quiero ', 'Me mandas ', 'Ya, ']).collect($items)->map(fn ($l) => ShowcaseData::qty($l['cantidad'], $l['unidad']).' de '.$l['nombre'])->implode(' y '));
                $subtotal = array_sum(array_column($items, 'total_linea'));
                $delivery = $zone && $free && $subtotal >= (float) $zone->free_shipping_min_amount ? 0 : ($zone ? (float) $zone->cost : 10);
                $lines = collect($items)->map(fn ($l) => '• '.ShowcaseData::qty($l['cantidad'], $l['unidad']).' '.$l['nombre'].' = S/ '.number_format($l['total_linea'], 2))->implode("\n");
                $say("Perfecto 🙌 Tu pedido:\n{$lines}\nDelivery a {$this->c['district']}: ".($delivery ? 'S/ '.number_format($delivery, 2) : 'gratis')."\nTotal: S/ ".number_format($subtotal + $delivery, 2)."\n¿Me confirmas tu dirección con referencia?");
                $this->c("{$this->c['address']}, {$this->c['district']}. {$this->c['reference']}");
                $orderAt = $this->cursor->copy();
                $say('Gracias. ¿Cómo prefieres pagar? Yape, Plin, transferencia o efectivo al recibir.');
                $this->c($pay === 'cash' ? $this->data->pick(['Pago al recibir', 'Efectivo, por favor', 'Contra entrega']) : $this->data->pick(['Yapeo ahora', 'Por Plin', 'Te hago la transferencia']));
                if ($pay !== 'cash') {
                    $this->c($this->data->pick(['Listo, ya pagué 👍', 'Ya está, te mandé la captura', 'Hecho']));
                }
                $say($this->data->pick(["¡Gracias {$name}! Tu pedido quedó registrado ✅ Te avisamos cuando salga el repartidor 🛵", "Listo {$name}, pedido confirmado ✅ Sale en la siguiente ruta de reparto.", 'Recibido, ¡muchas gracias! Te escribimos cuando esté en camino 🛵']));
                if ($this->data->chance(0.6)) {
                    $this->c($this->data->pick(['Gracias!', 'Ok 👍', 'Perfecto, gracias', '🙏']));
                    $this->close($human);
                }
                if ($orderAt->lte($this->now)) {
                    $result['order'] = ['items' => $items, 'pay' => $pay, 'at' => $orderAt];
                }
                if ($pay === 'cash' && ! $human) {
                    $result['alert'] = ['pago_revision', 'pago', 'alta', 'Pago al recibir'];
                    $result['alert_at'] = $orderAt;
                }
                $summary = ['Pedido', 'Pedido', 'positivo', 'venta', ($human ? '' : 'La IA tomó el pedido: ').'Pidió '.collect($items)->map(fn ($l) => ShowcaseData::qty($l['cantidad'], $l['unidad']).' de '.$l['nombre'])->implode(' y ').' con delivery a '.$this->c['district'].'; '.($pay === 'cash' ? 'paga contra entrega.' : 'pagó por adelantado.')];
                break;

            case 'precios':
                $others = $this->data->products()->random(min(3, $this->data->products()->count()));
                $this->c($this->data->pick(['Hola, ¿me pasan su lista de precios?', 'Buenas tardes, ¿qué precios tienen?', "Cuánto está el {$p->nombre}?"]));
                $list = $others->map(fn ($x) => '• '.$x->nombre.': S/ '.number_format((float) $x->precio, 2).($x->unidad === 'kilo' ? ' x kg' : ''))->implode("\n");
                $this->reply("Hola {$name} 😊 Te comparto algunos precios de hoy:\n{$list}\n¿Te ayudo con algún pedido?");
                $this->c($this->data->pick(['Ok gracias, lo consulto y te aviso', 'Gracias, más tarde pido', 'Ya, voy a ver y te escribo']));
                $this->close();
                $summary = ['Precios', 'Consulta de precios', 'neutral', 'consulta', 'Pidió precios de '.$others->pluck('nombre')->take(2)->implode(' y ').'; quedó en confirmar más tarde.'];
                break;

            case 'delivery':
                $this->c("Hola, ¿hacen delivery a {$this->c['district']}?");
                $this->reply("Hola {$name}, sí llegamos a {$this->c['district']} 🛵 El delivery cuesta {$cost}".($free ? " y es gratis desde {$free}" : '').'. Tenemos salidas a las 10:00 a.m. y 3:00 p.m.');
                $this->c($this->data->pick(['Perfecto, gracias', 'Ok, mañana pido entonces', 'Genial 👍']));
                $this->close();
                $summary = ['Delivery', 'Cobertura de delivery', 'positivo', 'resuelto', "Consultó si hay reparto a {$this->c['district']} y el costo; se le explicaron las salidas."];
                break;

            case 'seguimiento':
                $driver = $this->data->drivers()->random()->nombre;
                $this->c($this->data->pick(['Hola, ¿mi pedido ya salió?', 'Buenas, ¿a qué hora llega mi pedido?', 'Hola, consulta por mi pedido de hoy']));
                $this->reply("Hola {$name}, ya está en ruta con {$driver} 🛵 Llega aproximadamente en ".$this->data->pick(['30', '40', '45']).' minutos.');
                $this->c($this->data->pick(['Ok gracias', 'Perfecto 👍', 'Gracias, estaré atenta']));
                $this->close();
                $summary = ['Seguimiento', 'Estado del pedido', 'neutral', 'resuelto', 'Preguntó por la hora de llegada de su pedido; se le confirmó que estaba en ruta.'];
                break;

            case 'reclamo':
                $late = $this->data->chance(0.6);
                $this->c($late ? 'Buenas, mi pedido debía llegar en la mañana y hasta ahora nada 😕' : "Hola, el {$p->nombre} que me llegó no estaba en buen estado");
                $this->c($late ? 'Ya es la segunda vez que pasa' : 'Les mando foto, no estoy conforme');
                $this->a($late ? "Lamentamos mucho la demora, {$name}. Ya hablé con el repartidor y tu pedido va como primera parada de la siguiente salida." : "Disculpa {$name}, lo sentimos mucho. Te reponemos el producto sin costo en la siguiente ruta.");
                $this->c($this->data->pick(['Ok, espero que no vuelva a pasar', 'Está bien, gracias por la respuesta', 'Ya, ojalá llegue rápido']));
                $this->a('Gracias por tu paciencia. Te dejamos un 10% de descuento en tu próxima compra 🙏', 0.7);
                $result['alert'] = ['derivacion_humana', 'molesto', 'alta', $late ? 'Mi pedido no llega' : 'Producto en mal estado'];
                $result['alert_at'] = $this->messages[0]['at'];
                $summary = ['Reclamo', $late ? 'Reclamo por demora' : 'Reclamo por calidad', 'negativo', 'reclamo', $late ? 'Reclamó por segunda demora en la entrega; se priorizó en la siguiente ruta y se ofreció descuento.' : 'Reclamó por producto en mal estado; se acordó reposición sin costo.'];
                break;

            case 'horario':
                $this->c($this->data->pick(['¿Hasta qué hora atienden?', 'Hola, ¿atienden los domingos?', '¿Hasta qué hora puedo pedir para hoy?']));
                $this->ai('Atendemos de lunes a sábado de 8:00 a.m. a 9:00 p.m. y domingos de 9:00 a.m. a 3:00 p.m. 😊 Para la ruta de la tarde puedes pedir hasta la 1:30 p.m.');
                $this->c($this->data->pick(['Gracias', 'Ok 👍', 'Perfecto']));
                $this->close(false);
                $summary = ['Horarios', 'Horarios de atención', 'neutral', 'resuelto', 'Consultó el horario de atención; la IA respondió.'];
                break;

            case 'mayorista':
                $this->c("Buenas, tengo un restaurante y necesito {$p->nombre} todas las semanas, unos 20 ".($p->unidad === 'kilo' ? 'kilos' : 'unidades').'. ¿Tienen precio por mayor?');
                $this->reply("Hola {$name}, ¡claro! Para pedidos semanales manejamos precio especial. Te preparo la cotización y te la envío hoy mismo.");
                $this->c('Perfecto, también necesito factura');
                $this->reply('Sin problema, me compartes tu RUC y razón social por favor.', 0.6);
                $this->c('RUC 20'.mt_rand(100000000, 999999999).', '.$this->c['full']);
                $this->reply('Recibido, gracias. En un rato te envío la cotización por aquí. 📄');
                $summary = ['Mayorista', 'Precio por mayor', 'positivo', 'pendiente', "Restaurante pide precio por mayor de {$p->nombre} (20 por semana) con factura; queda pendiente enviar la cotización."];
                break;

            case 'gracias':
                $this->c($this->data->pick(['Gracias por el pedido, todo llegó bien 👌', 'Muy rico todo, gracias!', '👍', 'Gracias 🙏']));
                $this->reply("¡Gracias a ti {$name}! Que lo disfrutes 😊", 0.85);
                $summary = ['Agradecimiento', 'Agradecimiento', 'positivo', 'resuelto', 'Agradeció por el pedido recibido.'];
                break;

            default: // sin_respuesta
                $this->c($this->data->pick(["¿Mañana tienen {$p->nombre}?", 'Hola, quiero hacer un pedido', 'Buenas, ¿siguen atendiendo?', "Precio de {$p->nombre} por favor"]));
                if ($this->data->chance(0.5)) {
                    $this->c($this->data->pick(['?', 'Hola??', 'Me avisan por favor']));
                }
                $summary = ['Consulta sin atender', 'Consulta de precios', 'neutral', 'sin_respuesta', 'Escribió para consultar y no recibió respuesta ese día.'];
        }

        $messages = array_values(array_filter($this->messages, fn ($m) => $m['at']->lte($this->now) && $m['at']->lte($this->endOfDay)));
        if (! $messages) {
            $messages = [$this->messages[0]];
        }
        $unread = 0;
        foreach (array_reverse($messages) as $m) {
            if ($m['who'] !== 'C') {
                break;
            }
            $unread++;
        }

        return $result + [
            'messages' => $messages,
            'agent' => $this->agentSpoke ? $this->agent : null,
            'ai_only' => ! $this->agentSpoke,
            'unread' => $unread,
            'ai_turns' => array_values(array_filter($this->aiTurns, fn ($t) => $t->lte($this->now))),
            'summary' => array_combine(['topic', 'reason', 'sentiment', 'outcome', 'summary'], $summary),
        ];
    }

    /**
     * Cierre amable después del «gracias» del cliente. Los operadores que dejan
     * chats colgados lo hacen menos (así se ven en «sin responder»).
     */
    private function close(?bool $human = null): void
    {
        $human ??= (bool) $this->agent;
        $text = $this->data->pick(['¡A ti! 😊', 'Con gusto, que tengas buen día 🙌', '¡Gracias por escribirnos!', 'Cualquier cosa nos escribes 😊']);
        if ($human && $this->agent) {
            $this->a($text, max(0.5, 0.95 - $this->data->profile($this->agent->id)['misses'] * 3));
        } elseif ($this->data->chance(0.9)) {
            $this->ai($text);
        }
    }

    /** Responde el operador si hay uno de turno; si no, la IA. */
    private function reply(string $text, float $probability = 1.0): void
    {
        if ($probability < 1 && ! $this->data->chance($probability)) {
            return;
        }
        $this->agent ? $this->a($text) : $this->ai($text);
    }

    private function c(string $text): void
    {
        $gap = $this->messages ? (int) round(exp(log(70) + $this->data->normal() * 0.8)) : 0;
        $this->push('C', $text, min(900, max(8, $gap)));
    }

    private function a(string $text, float $probability = 1.0): void
    {
        if (! $this->agent || ($probability < 1 && ! $this->data->chance($probability))) {
            return;
        }
        $profile = $this->data->profile($this->agent->id);
        $median = $this->agentSpoke ? max(25, (int) ($profile['median'] * 0.6)) : $profile['median'];
        $gap = (int) round(exp(log($median) + $this->data->normal() * 0.65));
        $this->push('A', $text, min(3600, max(12, $gap)), $this->agent->id);
        $this->agentSpoke = true;
    }

    private function ai(string $text): void
    {
        $this->push('I', $text, mt_rand(6, 18));
        $this->aiTurns[] = end($this->messages)['at'];
    }

    private function push(string $who, string $text, int $gapSeconds, ?int $userId = null): void
    {
        $this->cursor->addSeconds($gapSeconds);
        $this->messages[] = ['who' => $who, 'at' => $this->cursor->copy(), 'text' => $text, 'user_id' => $userId];
    }

    private function items($first): array
    {
        $products = collect([$first]);
        if ($this->data->chance(0.45)) {
            $products = $products->merge($this->data->products()->where('id', '!=', $first->id)->shuffle()->take(mt_rand(1, 2)));
        }

        return $products->map(function ($p) {
            $qty = $p->unidad === 'kilo' ? mt_rand(1, 8) * 0.5 : (float) mt_rand(1, 4);
            if ($this->c['business']) {
                $qty *= mt_rand(3, 6);
            }
            $unit = round((float) $p->precio, 2);

            return ['product_id' => $p->id, 'nombre' => $p->nombre, 'unidad' => $p->unidad, 'cantidad' => $qty, 'precio_unitario' => $unit, 'total_linea' => round($unit * $qty, 2)];
        })->values()->all();
    }
}
