# Contrato de pedidos con el otro sistema

Este documento es para el equipo que mantiene el **otro sistema** (inventario, ERP, tienda).
Describe cómo le llegan los pedidos que se cierran por WhatsApp y cómo puede devolver el avance
de cada pedido. Se configura en **Configuración → Sistema de pedidos**.

Son dos piezas:

1. **Pedidos de ida** (obligatoria): el panel hace `POST` a una URL tuya con cada pedido.
2. **Estado de vuelta** (opcional): tu sistema avisa «preparando», «despachado», etc.

Las dos usan **el mismo secreto** para firmar (se copia desde el panel con «Mostrar»).

---

## 1. Pedidos de ida

### Petición

```
POST https://tu-sistema.pe/api/pedidos
Content-Type: application/json
User-Agent: Pedidos-WhatsApp/1.0
X-Crm-Event: order.confirmed
X-Crm-Delivery: 9b2f6c1e-1c7a-4c1e-8d5b-2f0e7f3a9c11
X-Crm-Attempt: 1
X-Crm-Timestamp: 1767225600
X-Crm-Signature: sha256=<firma>
Authorization: Bearer <token>        ← solo si configuras "Token (Bearer)"
X-Api-Key: <valor>                   ← solo si configuras "Cabecera propia"
```

- Responde con cualquier código `2xx` en menos de **15 segundos**. No se siguen redirecciones.
- Cualquier otra respuesta (o ninguna) cuenta como fallo y se reintenta.
- La URL debe ser pública. Las direcciones internas se rechazan salvo que el servidor tenga
  `CATALOG_ALLOW_PRIVATE_HOSTS=true`.

### Firma

```
firma = HMAC-SHA256( secreto, X-Crm-Timestamp + "." + cuerpo_crudo )   → en hexadecimal
X-Crm-Signature = "sha256=" + firma
```

Verifica la firma sobre el **cuerpo crudo** (antes de decodificar el JSON) y rechaza la petición si
el timestamp difiere más de 5 minutos de tu hora.

### Eventos

Se eligen en el panel. Por defecto se envían `order.confirmed` y `order.cancelled`.

| Evento | Cuándo |
|---|---|
| `order.created` | Se registra el pedido (todavía sin pagar o por validar). |
| `order.confirmed` | El pedido pasa a «Aprobado para delivery»: pago validado o contra entrega aprobado. Una sola vez por pedido. |
| `order.status_changed` | Cualquier cambio de estado (pendiente_pago, pago_revision, aprobado_delivery, en_ruta, entregado, cancelado, rechazado). |
| `order.cancelled` | El pedido se cancela o se rechaza, **solo si antes se te envió algún evento de ese pedido**. |

### Cuerpo

```json
{
  "event": "order.confirmed",
  "delivery_id": "9b2f6c1e-1c7a-4c1e-8d5b-2f0e7f3a9c11",
  "occurred_at": "2026-12-01T15:20:00-05:00",
  "order": {
    "id": 1024,
    "external_id": null,
    "status": "aprobado_delivery",
    "status_label": "Aprobado para delivery",
    "created_at": "2026-12-01T15:02:11-05:00",
    "paid_at": "2026-12-01T15:19:40-05:00",
    "seller": "ia",
    "seller_name": null,
    "customer": {
      "name": "Rosa Quispe",
      "phone": "51987654321",
      "address": "Av. Los Olivos 123",
      "district": "Los Olivos",
      "reference": "Frente al parque"
    },
    "items": [
      {
        "product_id": 12,
        "sku": "SKU-001",
        "name": "Cuy entero beneficiado",
        "unit": "unidad",
        "quantity": 2,
        "unit_price": 38.5,
        "total": 77
      }
    ],
    "details": "2 Cuy entero beneficiado (S/ 38.50 c/u) = S/ 77.00",
    "currency": "PEN",
    "subtotal": 77,
    "delivery_cost": 8,
    "total": 85,
    "payment": {
      "method": "Yape",
      "type": "yape",
      "paid": true,
      "operation_number": "123456"
    },
    "notes": "Pedido registrado por la IA",
    "chat_url": "https://panel.ejemplo.pe/chat/88"
  }
}
```

- `items[].sku` es el **ID de tu catálogo** (el `id` que expone tu endpoint de catálogo) cuando el
  producto viene de ahí; `null` si es un producto cargado a mano en el panel.
- Los pedidos que un asesor registra a mano pueden venir con `items` vacío: el detalle está en `details`.
- `seller` es `ia` o `asesor`.
- Montos en soles, como números.

### Reintentos e idempotencia

- Si tu sistema no responde `2xx`, se reintenta a los **1, 2, 5, 15, 30, 60 y 180 minutos**
  (8 intentos en total, unas 5 horas). Cada reintento manda **el mismo cuerpo** y el mismo
  `X-Crm-Delivery`; cambia `X-Crm-Attempt`.
- Usa `delivery_id` (o `order.id` + `event`) para no registrar dos veces el mismo pedido.
- Al tercer fallo seguido se alerta al equipo; si se agotan los intentos, también. Desde el panel
  se puede reenviar cualquier envío o todos los que fallaron.

### Respuesta (opcional)

Si respondes con tu propio número de pedido, el panel lo guarda y lo muestra junto al pedido:

```json
{ "external_id": "V-000889" }
```

También se acepta `{ "id": "V-000889" }`. Ese número sirve después para el estado de vuelta.

---

## 2. Estado de vuelta (opcional)

Tu sistema avisa cómo va un pedido. Se muestra en la ficha del cliente en el chat y, para
`preparando` y `despachado`, puede enviar un aviso al cliente (Avisos automáticos).
Si llega `cancelado`, el equipo recibe una alerta; **el pedido no se cancela solo** aquí.

```
POST https://<panel>/webhook/orders
Content-Type: application/json
X-Crm-Timestamp: 1767225600
X-Crm-Signature: sha256=<firma>      ← misma fórmula y mismo secreto que la ida
```

```json
{
  "event": "order.status",
  "order_id": 1024,
  "status": "preparando",
  "note": "Sale en el reparto de las 5 pm",
  "external_id": "V-000889"
}
```

| Campo | Obligatorio | Formato |
|---|---|---|
| `event` | Sí | Siempre `order.status`. |
| `order_id` | Uno de los dos | El `order.id` que recibiste. |
| `external_id` | Uno de los dos | Tu número de pedido, si lo devolviste al recibirlo (o lo mandas aquí por primera vez junto a `order_id`). |
| `status` | Sí | `recibido`, `preparando`, `listo`, `despachado` o `cancelado`. |
| `note` | No | Texto corto (hasta 255 caracteres) que ve el equipo. |

Respuestas:

- `200 { "ok": true, "order_id": 1024, "status": "preparando", "changed": true }`
  (`changed: false` si el pedido ya tenía ese estado: es seguro repetir el aviso).
- `401` firma inválida o vencida · `404` conexión apagada o pedido no encontrado ·
  `409` el `external_id` no coincide con el que ya tiene el pedido · `422` evento o estado inválido.

---

## Stock

Mientras un pedido espera pago, sus unidades quedan **apartadas** en el panel para que la IA no
venda la misma última unidad a dos clientes. El tiempo se configura en el panel (por defecto 2 horas;
con «Pago por validar» se apartan hasta que el asesor decide).

Cuando el pedido se confirma, el panel **descuenta** el stock localmente para no volver a ofrecerlo.
Tu sistema sigue siendo la fuente de verdad: la siguiente sincronización del catálogo trae el stock
real. Lo ideal es que, al recibir `order.confirmed`, descuentes el stock en tu sistema y avises con
`products.upsert` (ver `docs/contrato-catalogo.md`).

---

## Ejemplo de receptor en PHP

```php
$secret = getenv('WHATSAPP_ORDERS_SECRET');
$body = file_get_contents('php://input');
$ts = $_SERVER['HTTP_X_CRM_TIMESTAMP'] ?? '';
$sig = $_SERVER['HTTP_X_CRM_SIGNATURE'] ?? '';
$expected = 'sha256='.hash_hmac('sha256', $ts.'.'.$body, $secret);

if (! ctype_digit($ts) || abs(time() - (int) $ts) > 300 || ! hash_equals($expected, $sig)) {
    http_response_code(401);
    exit;
}

$data = json_decode($body, true);
// Idempotencia: ignora un delivery_id que ya procesaste.
$miPedido = registrarPedido($data['order']);   // tu lógica

header('Content-Type: application/json');
echo json_encode(['external_id' => $miPedido->numero]);
```

## Ejemplo de estado de vuelta en Node.js

```js
import crypto from 'node:crypto';

const body = JSON.stringify({ event: 'order.status', order_id: 1024, status: 'despachado' });
const ts = Math.floor(Date.now() / 1000).toString();
const sig = 'sha256=' + crypto.createHmac('sha256', process.env.WHATSAPP_ORDERS_SECRET).update(`${ts}.${body}`).digest('hex');

await fetch('https://panel.ejemplo.pe/webhook/orders', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Crm-Timestamp': ts, 'X-Crm-Signature': sig },
    body,
});
```
