# WhatsApp CRM

Sistema privado de gestión y atención al cliente por WhatsApp Business (Cloud API de Meta):
bandeja de chats en tiempo real, IA que atiende y registra pedidos, alertas, automatizaciones,
etiquetas, respuestas rápidas, delivery y chat interno del equipo.

**Stack:** Laravel 13 · PHP 8.3 · Inertia + Vue 3 · Tailwind · MySQL 8 · colas en base de datos ·
broadcasting con protocolo Pusher (Pusher, Soketi o Reverb).

## Requisitos

- PHP 8.3 con `mbstring`, `pdo_mysql`, `gd`, `zip`, `intl`, `bcmath`
- Composer 2, Node 22
- MySQL 8 (o sqlite para desarrollo)
- `ffmpeg` en el servidor (conversión de audio y video para WhatsApp)
- HTTPS público para recibir el webhook de Meta

## Instalación

```bash
composer install
npm ci && npm run build
cp .env.example .env
php artisan key:generate
# Configura DB_*, WHATSAPP_*, PUSHER_* y ADMIN_EMAIL / ADMIN_PASSWORD en .env
php artisan migrate --seed
php artisan storage:link
```

El seeder crea los roles y el primer administrador con `ADMIN_EMAIL` / `ADMIN_PASSWORD`.
Si no defines contraseña, genera una aleatoria y la muestra una sola vez en la consola.
No existe registro público: los usuarios se crean desde **Herramientas → Usuarios**.

## Procesos que deben estar corriendo

| Proceso | Comando | Para qué |
|---|---|---|
| Web | Nginx/Apache + PHP-FPM apuntando a `public/` | Panel y webhooks |
| Colas | `php artisan queue:work --tries=3` (con Supervisor o systemd) | IA, descarga de multimedia, envíos |
| Programador | `* * * * * php artisan schedule:run` en cron | Automatizaciones y etiquetas por inactividad |
| Tiempo real | Pusher, Soketi o Reverb | Mensajes y estados en vivo |

En desarrollo: `composer dev` levanta servidor, cola, logs y Vite a la vez.

## Webhook de WhatsApp

- URL: `https://TU_DOMINIO/webhook/whatsapp`
- Verify token: el valor de `WHATSAPP_VERIFY_TOKEN`
- Cada evento se valida con la firma `X-Hub-Signature-256` usando `WHATSAPP_APP_SECRET`.
  Sin App Secret configurado el webhook rechaza todo (503).

## Roles y permisos

Los permisos se definen en `config/permissions.php` (permiso → roles). El rol **Administrador**
tiene acceso total. Las rutas usan `can:<permiso>`, el menú se adapta a los permisos del usuario
y los canales de tiempo real son privados (`routes/channels.php`).

| Rol | Acceso |
|---|---|
| Administrador | Todo, incluidos usuarios y exportación |
| Supervisor | Chats, pedidos, alertas, reportes, IA, automatizaciones, etiquetas, comandos, productos |
| Asesor | Chats, pedidos, alertas, archivos |
| Repartidor | Panel de delivery |
| Almacén | Productos |

Todos los usuarios tienen acceso a su perfil y al chat interno.

## Seguridad

- Webhook firmado (HMAC-SHA256) y con límite de peticiones.
- Sin registro público; un usuario desactivado pierde la sesión al instante.
- Login con límite de intentos; contraseñas robustas en producción.
- Canales de broadcasting privados con autorización por rol o participante.
- Cabeceras de seguridad (HSTS, X-Frame-Options, nosniff, CSP en producción).
- Subidas limitadas a tipos seguros (sin HTML, SVG ni scripts).
- Registro de auditoría (`audit_logs`) de usuarios, configuración de IA, pagos y exportaciones.

En producción usa `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true` y HTTPS.
Recomendado en Nginx: no ejecutar PHP dentro de `public/storage`.

## Motor de IA

La IA vive dentro del sistema (sin n8n):

- **Configuración de IA → Motor de IA**: proveedor (OpenAI o Anthropic), modelo, llave cifrada,
  espera para agrupar mensajes seguidos, límite de mensajes de la IA, precios para estimar el costo
  y mensajes automáticos del sistema.
- **Prompt y simulador**: instrucciones del negocio por secciones, con historial de versiones y
  botón para volver a una versión anterior. El simulador prueba conversaciones sin tocar WhatsApp.
- **Registro de la IA**: cada respuesta con lo que vio, las herramientas que usó, tokens y costo.
- La IA trabaja con herramientas (buscar productos, delivery, métodos de pago, enviar catálogo o QR,
  registrar pedido, registrar comprobante, derivar a asesor, crear alerta). Los totales de los pedidos
  los calcula el sistema con el catálogo y la zona de delivery.

Necesita un worker de colas activo (`php artisan queue:work`).

## Pagos con Culqi

- **Herramientas → Pasarela Culqi** (solo administrador): llaves de prueba y de producción (las
  secretas, cifradas), medios que verá el cliente, vigencia del link y URL del webhook.
- Cada pedido puede tener un **link de pago personal** (`/pagar/{token}`), que envía la IA o copia el
  asesor desde la ficha del pedido. Vence, no se puede pagar dos veces y muestra un mensaje claro si
  ya se pagó o venció.
- El cobro con tarjeta se confirma en el servidor con la llave secreta. Yape, billeteras y
  PagoEfectivo usan órdenes de Culqi que se confirman por webhook o al volver a consultar a Culqi.
- El webhook nunca se da por cierto: se vuelve a consultar el cargo u orden en la API de Culqi.
- **Herramientas → Pagos**: lista de pagos, validación de comprobantes manuales, verificación con
  Culqi y reembolsos.

## Pruebas

```bash
php artisan test
```

El CI (`.github/workflows/ci.yml`) instala dependencias, compila el frontend, corre las pruebas
y audita dependencias en cada PR.

## Hoja de ruta

El plan de renovación está dividido en fases: 1) cimientos y seguridad, 2) conexión WhatsApp
configurable y mensajería fiable, 3) motor de IA propio sin n8n, 4) pagos con Culqi,
5) alertas instantáneas, 6) editor visual de flujos, 7) rediseño visual, 8) catálogo externo.
El prompt que usaba n8n se conserva como referencia en `docs/referencia/`.
