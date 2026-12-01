# API pública y webhooks

Para conectar otro sistema (facturación, ERP, otra web) con el panel. Todo es JSON en UTF-8.

- **API** (`/api/v1`): tu sistema consulta contactos, conversaciones y pedidos, y envía mensajes de WhatsApp.
- **Webhooks**: el panel avisa a tu sistema con un POST firmado cuando pasa algo (llega un mensaje, se crea un pedido…).

Ambos se configuran en **Configuración → API e integraciones** (solo el Superadministrador).

## Autenticación

Crea una integración, elige sus permisos y copia el token (se muestra una sola vez; en la base de datos
solo queda su hash). Envíalo en cada petición:

```
Authorization: Bearer 3|q8Yf...tu-token
Accept: application/json
```

| Permiso | Qué permite |
| --- | --- |
| `contacts:read` | `GET /contacts`, `GET /contacts/{id}` |
| `contacts:write` | `POST /contacts` |
| `conversations:read` | `GET /conversations`, `GET /conversations/{id}/messages` |
| `messages:send` | `POST /messages` |
| `orders:read` | `GET /orders`, `GET /orders/{id}` |

Respuestas de error: `401` token inválido, vencido o de una integración desactivada · `403` el token no
tiene el permiso (`required_ability` dice cuál) · `422` datos inválidos · `429` demasiadas peticiones
(120 por minuto por token, configurable con `API_RATE_LIMIT`).

«Token nuevo» invalida el anterior al instante. Desactivar la integración corta el acceso sin borrarla.

## Endpoints

Base: `https://<panel>/api/v1`

### `GET /me`
Comprueba el token: `{"data": {"client": "Facturación", "abilities": [...], "token_expires_at": null}}`

### `GET /contacts?search=rosa&per_page=25&page=1`
Busca por nombre o número. Respuesta paginada: `{"data": [...], "meta": {"current_page", "last_page", "total"}}`

```json
{ "id": 88, "phone": "51987654321", "channel": "whatsapp", "name": "Rosa", "whatsapp_name": "Rosa P.",
  "tags": ["Cliente frecuente"], "marketing_opt_out": false, "created_at": "2026-11-02T10:15:00-05:00" }
```

### `POST /contacts`
Crea el contacto por su número o actualiza el que ya existe (`201` si es nuevo, `200` si ya existía).
Esquema: `GET /api/v1/schemas/contact.upsert`

```json
{ "phone": "51987654321", "name": "Rosa Pérez", "tags": ["Cliente frecuente"] }
```

Las etiquetas deben existir en el panel; las que no, se ignoran y se avisa en `warnings`.

### `GET /conversations?status=humano&contact_id=88&updated_since=2026-12-01T00:00:00-05:00`
`status`: `bot`, `humano`, `cerrada`… Paginado como contactos.

### `GET /conversations/{id}/messages?limit=50&before_id=5521`
Mensajes del más nuevo al más antiguo. `direction`: `in` (del cliente) u `out`.

### `POST /messages`
Envía por el mismo camino que el panel (cola, reintentos y estados) y responde `202` con el mensaje en cola.
Esquema: `GET /api/v1/schemas/message.send`

```json
{ "to": "51987654321", "type": "text", "text": "Tu pedido ya salió 🚚" }
```

```json
{ "to": "51987654321", "type": "template",
  "template": { "name": "pedido_listo", "language": "es", "params": ["Rosa", "#1024"] } }
```

- `type: text` solo si el cliente escribió en las últimas 24 horas (regla de WhatsApp). Fuera de ese plazo
  responde `422`: usa una plantilla aprobada.
- Cabecera opcional `Idempotency-Key: <id único>`: si repites la misma petición (por ejemplo tras un corte
  de red) no se envía dos veces; responde el mismo mensaje con `"idempotent_replay": true`.

### `GET /orders?status=aprobado_delivery&updated_since=...` y `GET /orders/{id}`
El pedido tiene el mismo formato que la integración de pedidos (ver `docs/contrato-pedidos.md`).

### `GET /schemas/{nombre}`
Los esquemas JSON (draft 2020-12) con los que se validan los cuerpos: `contact.upsert`, `message.send`.
Sirven para validar en tu lado antes de enviar. Un cuerpo que no cumple responde:

```json
{ "message": "Los datos no cumplen el esquema «message.send».",
  "schema": "https://<panel>/api/v1/schemas/message.send",
  "errors": { "to": ["The string should match pattern: ^\\+?[0-9]{8,15}$"] } }
```

## Webhooks

Crea un webhook con la URL de tu sistema y los eventos que quieres recibir. Al crearlo se muestra el
**secreto** para verificar las firmas (una sola vez; «Secreto nuevo» lo cambia).

| Evento | Cuándo | `data` |
| --- | --- | --- |
| `message.received` | Llega un mensaje de un cliente | `message`, `contact` |
| `contact.created` | Se crea un contacto | `contact` |
| `conversation.closed` | Se cierra una conversación | `conversation` |
| `order.created` | Se registra un pedido | `order` |
| `order.status_changed` | Cambia el estado de un pedido | `order`, `previous_status` |

```
POST https://tu-sistema.pe/webhooks/crm
Content-Type: application/json
X-Crm-Event: message.received
X-Crm-Delivery: 9b2f6c1e-1c7a-4c1e-8d5b-2f0e7f3a9c11
X-Crm-Attempt: 1
X-Crm-Timestamp: 1764600000
X-Crm-Signature: sha256=<firma>

{ "event": "message.received", "delivery_id": "9b2f6c1e-...", "occurred_at": "2026-12-01T09:40:00-05:00",
  "data": { "message": { ... }, "contact": { ... } } }
```

### Verificar la firma

```
firma = HMAC-SHA256( secreto, X-Crm-Timestamp + "." + cuerpo_crudo )   → en hexadecimal
X-Crm-Signature = "sha256=" + firma
```

Verifica sobre el **cuerpo crudo** (antes de decodificar el JSON), compara en tiempo constante y rechaza
si el timestamp tiene más de 5 minutos. Ejemplo en Node.js:

```js
const crypto = require('crypto');
function valid(req, rawBody, secret) {
  const ts = req.headers['x-crm-timestamp'];
  if (Math.abs(Date.now() / 1000 - Number(ts)) > 300) return false;
  const expected = 'sha256=' + crypto.createHmac('sha256', secret).update(ts + '.' + rawBody).digest('hex');
  const given = req.headers['x-crm-signature'] || '';
  return given.length === expected.length && crypto.timingSafeEqual(Buffer.from(given), Buffer.from(expected));
}
```

En PHP: `hash_equals('sha256='.hash_hmac('sha256', $ts.'.'.$raw, $secret), $signature)`.

### Respuesta y reintentos

Responde `2xx` en menos de 10 segundos (procesa en segundo plano si tarda más). Si no, se reintenta a los
1, 2, 5, 15, 30, 60 y 180 minutos (unas 5 horas en total). Un mismo `delivery_id` puede llegar más de una
vez: úsalo para no procesar dos veces. Cada envío se ve en el panel y se puede reenviar a mano. «Probar»
envía un evento `ping` que no se guarda.
