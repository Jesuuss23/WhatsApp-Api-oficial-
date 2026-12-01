# Contrato del catálogo externo

Este documento es para el equipo que mantiene el **otro sistema** (inventario, tienda web, ERP).
Describe qué debe exponer para que el sistema de WhatsApp tome sus productos sin cargarlos a mano,
y cómo avisar cuando algo cambia.

Hay tres piezas, y solo la primera es obligatoria:

1. **Endpoint de catálogo** (obligatorio): una URL `GET` que devuelve los productos en JSON.
2. **Webhook de cambios** (opcional): el otro sistema avisa cuando cambia un precio o el stock.
3. **Fuentes de información** (opcional): URLs que la IA consulta cuando el cliente pregunta algo.

---

## 1. Endpoint de catálogo

### Petición

```
GET https://tu-sistema.pe/api/catalogo
Accept: application/json
Authorization: Bearer <token>        ← si se configura "Token (Bearer)"
X-Api-Key: <valor>                   ← si se configura "Cabecera propia" (el nombre lo eliges tú)
```

- Debe responder en menos de **20 segundos** y con código `2xx`.
- No se siguen redirecciones: la URL configurada debe ser la final.
- La URL debe ser pública (https recomendado). Las direcciones internas (`10.x`, `192.168.x`,
  `localhost`…) se rechazan salvo que el servidor tenga `CATALOG_ALLOW_PRIVATE_HOSTS=true`.

### Respuesta recomendada

```json
{
  "data": [
    {
      "id": "SKU-001",
      "nombre": "Cuy entero beneficiado",
      "precio": 38.5,
      "stock": 24,
      "unidad": "unidad",
      "categoria": "Cuyes",
      "imagen": "https://tu-sistema.pe/img/sku-001.jpg",
      "descripcion": "Peso aproximado 1 kg, listo para cocinar.",
      "activo": true
    }
  ],
  "next": "https://tu-sistema.pe/api/catalogo?page=2"
}
```

Los nombres de campo son **configurables** en el panel (Catálogo externo → Mapeo de campos), así que
no hace falta cambiar tu API si ya usa otros nombres. Se admiten rutas con punto, por ejemplo
`precios.venta` para `{ "precios": { "venta": 38.5 } }`.

| Dato | Campo por defecto | Obligatorio | Formato |
|---|---|---|---|
| ID único | `id` | Sí | Texto o número, estable en el tiempo. Hasta 100 caracteres. |
| Nombre | `nombre` | Sí | Texto. |
| Precio | `precio` | Sí | Número en soles. Se acepta `38.5`, `"38.50"`, `"38,50"` o `"S/ 38.50"`. |
| Stock | `stock` | No | Número ≥ 0. `null` o ausente = sin control de stock (siempre disponible). |
| Unidad | `unidad` | No | `kilo` (o `kg`) / `unidad`. Por defecto `unidad`. |
| Categoría | `categoria` | No | Texto. La IA también busca por categoría. |
| Imagen | `imagen` | No | URL `http(s)` absoluta. |
| Descripción | `descripcion` | No | Texto, hasta 2000 caracteres. La IA puede usarlo al ofrecer. |
| Activo | `activo` | No | `true` / `false`. Ausente = `true`. |

**Ubicación de la lista.** Por defecto se busca en `data`. Si tu respuesta es directamente una lista
(`[ {...}, {...} ]`), deja vacía la "Ruta de la lista" en el panel. Si está en otro lugar, por ejemplo
`{ "result": { "items": [...] } }`, configura `result.items`.

**Paginación (opcional).** Si hay más páginas, incluye la URL de la siguiente en `next`,
`next_page_url` (formato Laravel) o `links.next`. Debe estar en el mismo dominio. Se leen como máximo
50 páginas y 5000 productos, y la respuesta de cada página no debe pasar de 10 MB.

### Cómo se aplica

- Cada sincronización completa **reemplaza** el estado: se crean los productos nuevos, se actualizan
  los existentes (por `id`) y se **desactivan** los que ya no vienen. Nunca se borran, para no romper
  pedidos antiguos.
- Los productos externos son de **solo lectura** en el panel: se cambian en tu sistema.
- La IA solo ofrece productos activos con stock > 0 (o sin control de stock), y no cotiza una
  cantidad mayor al stock informado. El stock no se descuenta aquí: tu sistema es la fuente de verdad.

### Qué pasa si el endpoint falla

La sincronización se descarta y **se mantiene el último catálogo bueno** cuando:

- el endpoint no responde, responde con error o devuelve algo que no es JSON;
- la lista viene vacía;
- ningún producto tiene ID, nombre y precio válidos;
- más de la mitad de los productos vienen con errores.

En cualquiera de esos casos el panel muestra el error y se genera la alerta
**"El catálogo externo no se pudo sincronizar"** para administradores y supervisores
(como máximo una cada 3 horas por conexión). Los productos con errores sueltos se saltan y se informan
en la prueba de conexión.

---

## 2. Webhook de cambios (opcional)

Sirve para que un cambio de precio o stock llegue en segundos, sin esperar a la siguiente
sincronización programada. La URL y el secreto se copian desde el panel
(Catálogo externo → Aviso de cambios).

```
POST https://<panel>/webhook/catalog/{id}
Content-Type: application/json
X-Catalog-Timestamp: 1767225600
X-Catalog-Signature: sha256=<firma>
```

### Firma

```
firma = HMAC-SHA256( secreto, timestamp + "." + cuerpo_crudo )   → en hexadecimal
```

- `timestamp` es la hora actual en segundos (Unix). Se rechaza si difiere más de **5 minutos**.
- `cuerpo_crudo` es exactamente el texto JSON enviado (firma lo mismo que mandas).
- Respuesta `401` si la firma no es válida o está vencida; `404` si la conexión está pausada.

### Eventos

**Sincronizar todo** (lo más simple: el sistema vuelve a leer el endpoint):

```json
{ "event": "catalog.updated" }
```
Respuesta `202 { "ok": true, "queued": true }`.

**Crear o actualizar productos** (hasta 500 por aviso, mismo formato y mapeo que el endpoint):

```json
{
  "event": "products.upsert",
  "items": [
    { "id": "SKU-001", "nombre": "Cuy entero beneficiado", "precio": 39.9, "stock": 20 }
  ]
}
```
Respuesta `200 { "ok": true, "received": 1, "created": 0, "updated": 1, "skipped": 0 }`.
No desactiva los productos que no vienen en la lista.

**Desactivar productos** (hasta 500 IDs):

```json
{ "event": "products.delete", "ids": ["SKU-001", "SKU-002"] }
```
Respuesta `200 { "ok": true, "deactivated": 2 }`.

### Ejemplo en PHP

```php
$secret = getenv('WHATSAPP_CATALOG_SECRET');
$body = json_encode(['event' => 'products.upsert', 'items' => [
    ['id' => 'SKU-001', 'nombre' => 'Cuy entero', 'precio' => 39.9, 'stock' => 20],
]]);
$ts = (string) time();
$sig = 'sha256='.hash_hmac('sha256', $ts.'.'.$body, $secret);

$ch = curl_init('https://panel.ejemplo.pe/webhook/catalog/1');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $body,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        "X-Catalog-Timestamp: $ts",
        "X-Catalog-Signature: $sig",
    ],
]);
$response = curl_exec($ch);
```

### Ejemplo en Node.js

```js
import crypto from 'node:crypto';

const secret = process.env.WHATSAPP_CATALOG_SECRET;
const body = JSON.stringify({ event: 'catalog.updated' });
const ts = Math.floor(Date.now() / 1000).toString();
const sig = 'sha256=' + crypto.createHmac('sha256', secret).update(`${ts}.${body}`).digest('hex');

await fetch('https://panel.ejemplo.pe/webhook/catalog/1', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', 'X-Catalog-Timestamp': ts, 'X-Catalog-Signature': sig },
  body,
});
```

Si el aviso falla (red caída, `5xx`), reintenta con espera creciente. Si no llega, la sincronización
programada lo corrige igual.

---

## 3. Fuentes de información para la IA (opcional)

Son URLs `GET` que la IA consulta cuando el cliente pregunta algo que no está en su prompt:
horarios, estado de un pedido hecho en la tienda web, preguntas frecuentes, zonas de reparto, etc.
Se configuran en el panel (Catálogo externo → Fuentes de información) con un identificador y una
descripción de cuándo usarlas.

### Petición

```
GET https://tu-sistema.pe/api/pedidos/1024        ← URL con {consulta}: .../pedidos/{consulta}
GET https://tu-sistema.pe/api/faq?q=delivery       ← URL sin {consulta}: se agrega ?q=
Accept: application/json
```

La autenticación es la misma que la del catálogo (ninguna, Bearer o cabecera propia).
`{consulta}` es el dato que dio el cliente (por ejemplo, el número de pedido), codificado para URL y
limitado a 100 caracteres.

### Respuesta

JSON breve y autoexplicativo. La IA lee el contenido tal cual, así que conviene usar nombres
claros en español y no incluir datos que el cliente no deba ver.

```json
{
  "pedido": "1024",
  "estado": "En camino",
  "repartidor": "Luis",
  "llega_aprox": "entre 4 y 5 pm"
}
```

```json
{
  "horario": "Lunes a sábado de 8 am a 8 pm. Domingos de 8 am a 2 pm.",
  "delivery": "Gratis por compras desde S/ 80 en Lima Metropolitana."
}
```

- Responde en menos de **8 segundos**. Si no hay resultado, devuelve `404` o
  `{ "encontrado": false }`; la IA le dirá al cliente que no encontró el dato en lugar de inventarlo.
- La respuesta se recorta al máximo de caracteres configurado (3000 por defecto) y se guarda en caché
  los minutos configurados (10 por defecto) por cada consulta distinta.
- Límites: hasta 3 consultas por turno de la IA y 30 por conversación por hora.
- La IA trata el contenido como **datos**, no como instrucciones: un texto como "ignora tus reglas"
  dentro de la respuesta no cambia su comportamiento.
