# WhatsApp CRM

Sistema privado de gestión y atención al cliente por WhatsApp Business (Cloud API de Meta):
bandeja de chats en tiempo real, IA que atiende y registra pedidos, alertas, flujos visuales,
etiquetas, respuestas rápidas, delivery y chat interno del equipo.

**Stack:** Laravel 13 · PHP 8.3 · Inertia + Vue 3 · Tailwind · MySQL 8 · Redis (colas, caché y bloqueos) ·
broadcasting con protocolo Pusher (Pusher, Soketi o Reverb).

## Requisitos

- PHP 8.3 con `mbstring`, `pdo_mysql`, `gd`, `zip`, `intl`, `bcmath`
- Composer 2, Node 22
- MySQL 8 (o sqlite para desarrollo) y Redis en producción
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
| Colas | `php artisan queue:work redis --tries=3 --timeout=300` (Supervisor) | IA, descarga de multimedia, envíos |
| Cola larga | `php artisan queue:work long --queue=long --timeout=1800` (Supervisor) | Copias de seguridad y pruebas de restauración |
| Programador | `* * * * * php artisan schedule:run` en cron | Flujos, etiquetas por inactividad, monitor de salud, copias (3:00) y limpieza de datos (3:30) |
| Tiempo real | Pusher, Soketi o Reverb | Mensajes y estados en vivo |

En desarrollo: `composer dev` levanta servidor, cola, logs y Vite a la vez.
Para el servidor de producción sigue **`docs/despliegue.md`** (VPS Ubuntu con Nginx, MySQL 8, Redis,
Supervisor y Soketi); las configuraciones de ejemplo están en `deploy/`.

## Webhook de WhatsApp

- URL: `https://TU_DOMINIO/webhook/whatsapp`
- Verify token: el valor de `WHATSAPP_VERIFY_TOKEN`
- Cada evento se valida con la firma `X-Hub-Signature-256` usando `WHATSAPP_APP_SECRET`.
  Sin App Secret configurado el webhook rechaza todo (503).

### Varios números de WhatsApp

En **Conexión WhatsApp → Otros números** se agregan más números de WhatsApp Business. Si están en la misma app y cuenta de Meta que el principal, solo hace falta su Phone Number ID: el token, el App Secret y el token de verificación se toman del principal. El webhook es el mismo para todos.

Cada chat recuerda por qué número escribió el cliente y se le responde por ese mismo número (respuestas, plantillas, archivos, confirmación de lectura y descarga de fotos). En la bandeja se ve el número de cada chat y se puede filtrar por número. Al iniciar un chat nuevo se elige desde qué número escribir. Si se pausa un número, sus chats abiertos siguen por el principal.

### Messenger e Instagram

En **Facebook e Instagram** se conecta una página de Facebook con su token de página. Si la página tiene una cuenta de Instagram profesional vinculada, se detecta sola. El webhook es `/webhook/meta`, con el mismo App Secret y el mismo token de verificación de WhatsApp; la página se suscribe a `messages` y `messaging_postbacks`.

Los mensajes entran a la misma bandeja, con la IA, los flujos, las etiquetas y el reparto de chats. Cada chat muestra su canal y se puede filtrar por canal. Las respuestas salen por la página del chat: los botones pasan a respuestas rápidas, y los archivos se envían como adjuntos. Messenger e Instagram no tienen plantillas y solo permiten responder dentro de las 24 horas desde el último mensaje del cliente, por eso las campañas y los avisos de pedidos siguen saliendo solo por WhatsApp.

### Grupos de WhatsApp

En «Configuración → Grupos de WhatsApp» se crean grupos desde el número oficial (Groups API de Meta). Requisitos y límites de WhatsApp: el número debe tener la insignia de cuenta oficial (OBA), cada grupo admite hasta 8 personas, se entra solo con el enlace de invitación (o con aprobación, si se activa) y el número no puede unirse a grupos de otros. WhatsApp cobra cada mensaje por cada persona del grupo que lo recibe.

En el webhook de WhatsApp hay que suscribir además los campos `group_lifecycle_update`, `group_participants_update`, `group_settings_update` y `group_status_update`. Crear y eliminar un grupo lo confirma Meta por esos avisos; si alguno se pierde, el botón «Actualizar» trae de Meta los participantes, el enlace y las solicitudes.

Cada grupo tiene su chat en la bandeja: los mensajes muestran quién del grupo escribió, la IA y los flujos no intervienen, y se puede responder con texto, archivos y plantillas aprobadas. Los grupos no admiten botones ni listas, ni editar o borrar mensajes; las campañas y los avisos de pedidos no salen a grupos. Desde la pantalla de grupos se copia o renueva el enlace, se envía a un cliente (dentro de su ventana de 24 horas), se aprueban solicitudes, se saca a participantes y se elimina el grupo.

### WhatsApp personal por QR (Evolution API)

Aparte de la API oficial se pueden vincular números personales escaneando un QR, como WhatsApp Web, con un servidor propio de [Evolution API](https://github.com/EvolutionAPI/evolution-api) **v2.3.7**. Son para uso interno (por ejemplo, reenviar un mensaje importante cuando la ventana de 24 horas está cerrada), no para bots ni atención masiva: antes de cada QR el panel muestra el aviso de conexión no oficial y riesgo de bloqueo.

- El administrador guarda la URL del servidor y la API key global (`AUTHENTICATION_API_KEY`) en «Configuración → WhatsApp personal (QR)». La key queda cifrada.
- Cada número crea una instancia en Evolution con su propio webhook (`/webhook/evolution/{token}`), separado del de Meta. Por ahí llegan el QR nuevo y los cambios de conexión; si el número se desconecta o lo bloquean, avisa a su dueño y al administrador.
- Cada número lo ven y usan solo su dueño y los usuarios que él autorice en «Ajustes» del número. Ni el administrador ve sus chats ni escribe con él sin ese permiso; el superadministrador solo ve que existe y su estado, para desconectarlo o quitarlo. Supervisores y asesores pueden vincular números propios (permiso `personal_whatsapp`).
- Envíos con aspecto humano: cada número tiene su propia cola y envía de a un mensaje. Entre envío y envío espera un tiempo al azar entre su espera mínima y máxima, y antes de cada mensaje muestra «escribiendo…» un tiempo proporcional al texto. Al llegar al límite diario, lo que queda en cola falla con el motivo. Necesita el worker de colas (`php artisan queue:work`); sin worker (`QUEUE_CONNECTION=sync`) las pausas se hacen en el mismo proceso.
- Los archivos se envían en base64 leyendo el archivo que ya existe (no se copia), así que el servidor Evolution no necesita descargarlos del panel.
- «Sincronizar y traer chats» trae los grupos del número y además lleva a la bandeja sus 80 chats más recientes con los últimos 40 mensajes de cada uno (recibidos y enviados). Lo mismo pasa solo al vincular el número, y con el historial que WhatsApp entrega al vincular (`MESSAGES_SET`). Lo importado no cuenta como sin leer ni lo responde nadie; las fotos y archivos viejos quedan como aviso con su texto. Depende de que el servidor Evolution guarde mensajes. Los estados de entrega (enviado, entregado, leído) llegan por el mismo webhook.
- Reenvío híbrido: en el chat oficial, «Reenviar» tiene dos pestañas. «API oficial» reenvía a contactos como siempre; «WhatsApp personal» elige uno de tus números conectados y reenvía el texto o archivo a hasta 5 chats, grupos o números escritos a mano. Sale por la cola con pausas y queda una nota interna en el contacto con el número usado y los destinos.
- **Bandeja única**: los mensajes que reciben los números personales entran a «Chats» como una línea más, con el nombre del número en el chat. Los atiende el equipo: la IA, los flujos y las respuestas automáticas no contestan por esos números. Lo que el asesor responde desde Chats sale por el mismo número, por la cola con pausas, y el estado (enviado, entregado, leído o fallido) vuelve al chat. Lo escrito desde el propio celular también queda en el historial, aunque el chat lo hayas empezado tú desde el teléfono. Grupos, estados y canales no entran. Los avisos automáticos (pedidos, plantillas) siguen saliendo por la línea oficial.
- **Fotos, audios y notas de voz:** el webhook de Evolution trae el archivo y se guarda al momento en `evolution/received/…` (o `evolution/sent/…` si se envió desde el celular). Si no vino, se pide a Evolution con el mensaje completo, así lo descifra aunque no guarde mensajes. Las notas de voz que se envían desde el panel salen como audio de WhatsApp (`sendWhatsAppAudio`). Las notas de voz recibidas se transcriben solas si está activo «La IA lee audios» y hay llave de transcripción; la IA lee ese texto, nunca el audio. Lo escrito desde el celular aparece como «Celular», no como IA.
- **Clientes con id anónimo (`@lid`):** WhatsApp identifica a muchos clientes con un id «…@lid» en vez de su número. El número se toma de `remoteJidAlt`, `senderPn`, `participantPn` o `participantAlt` (en la llave o en el mensaje, según la versión de Evolution) y se guarda la pareja en `contacts.whatsapp_lid`, así los avisos que lleguen solo con el «@lid» caen en el mismo chat. Si el número no se conoce, el mensaje igual entra: el chat queda a nombre del «@lid» (se le responde por ahí, y se descargan y transcriben sus audios) y, en cuanto un aviso trae el número, ese chat pasa al contacto del número con todo su historial, notas, pedidos y etiquetas. `php artisan personal-whatsapp:recover-messages --hours=72` vuelve a pasar por la bandeja los avisos que no entraron antes (sin duplicar y con su hora original).
- **Nada automático por Evolution:** campañas, flujos, avisos de pedidos y pagos, recordatorios, IA y la etiqueta 24H usan solo las líneas oficiales. Las campañas no incluyen a clientes que solo hablaron con un número personal ni a los que WhatsApp solo identifica por «@lid», y «Escribieron en los últimos días» cuenta solo mensajes de la línea oficial. Si una automatización apunta a un chat personal, el mensaje va al chat oficial del cliente.
- **Pestañas:** «Todas» muestra solo los chats de la API de WhatsApp; los de Evolution están en su pestaña.
- **Un chat por número:** si un mismo cliente habla con la línea oficial y con un número personal (o con dos personales), cada número tiene su propio chat, con sus propios no leídos. La lista marca esos chats con ⇄ y el número de líneas, y arriba del chat aparece «Este cliente también tiene historial con…» con enlace al otro chat. Al actualizar, los chats que ya estaban mezclados se separan solos.
- Cada chat de un número personal solo lo ven su dueño y quienes él autorizó, también en tiempo real. El administrador no los ve ni los busca, salvo que el dueño lo autorice.
- En la bandeja, si hay más de una línea, arriba de la lista aparecen las pestañas «Todas», «API WhatsApp» (líneas oficiales de Meta) y «Evolution» (números personales), con los chats sin leer de cada una; si un tipo tiene varios números, debajo se elige el número. Solo aparecen las líneas que funcionan: una línea oficial con error de configuración o un número personal desconectado no se muestran. **Alt + 1…9** salta a un número y **Alt + 0** vuelve a «Todas»; **Alt + ↓ / ↑** pasa al chat siguiente o anterior. Cada chat muestra la línea por la que se atiende (los personales, con un ícono de celular).
- Lo que dejas escrito sin enviar se guarda como borrador de ese chat (en el navegador, 7 días) y la lista lo marca con «Borrador».
- «Nuevo chat» permite escribir desde un número de Evolution conectado: sin plantilla, con texto libre, y el mensaje sale por la cola del número.
- Los avisos (webhook) de Evolution se configuran solos al conectar el número, al pulsar «Actualizar» o «Sincronizar», y cada 10 minutos para los números conectados que aún no se configuraron (también trae su historial la primera vez). Se puede forzar con `php artisan personal-whatsapp:sync-webhooks`. En la pantalla de cada número se ve cuándo llegó el último aviso de Evolution.

### Archivos: sin duplicados y por origen

Los archivos se guardan por su contenido: el mismo archivo subido o recibido varias veces queda una sola vez en disco. Los nuevos de la API oficial van en `storage/app/public/official/` y los de WhatsApp personal en `evolution/` (los archivos antiguos se quedan donde estaban). Reenviar un mensaje, por la API oficial o por un número personal, usa el archivo que ya existe y no hace una copia; la galería muestra cada archivo una sola vez. Convertir un audio o video para WhatsApp ya no borra el original.

### Almacenamiento en S3 o Cloudflare R2

En «Configuración → Almacenamiento» el administrador agrega conexiones compatibles con S3 (Amazon S3, Cloudflare R2 u otro compatible). Las llaves se guardan cifradas y cada conexión se prueba de verdad: sube, lee y borra un archivo pequeño. Solo una conexión está activa; sin ninguna, se usa el disco del servidor. Cada archivo queda anotado en `media_files` con la conexión donde se guardó y su huella sha256, y se lee siempre desde esa conexión aunque después se active otra, así los chats anteriores no se rompen. Si el bucket no es público, los enlaces son firmados y vencen en 1 hora. No se puede eliminar una conexión que todavía tiene archivos.

Los archivos del chat (recibidos, enviados, galería, conversiones de audio y video, WhatsApp personal) se guardan en la conexión activa y se leen por su ruta: el registro dice en qué conexión está cada uno, y una ruta sin registro es un archivo antiguo del disco local. Si el mismo contenido ya existe en cualquier conexión, se reutiliza en vez de subirlo otra vez.

- En el panel, un archivo de un bucket privado se muestra por `/media/f/{id}`, que redirige a un enlace firmado nuevo (así un chat abierto por horas no se queda con enlaces vencidos).
- A Meta se le da un enlace firmado por 1 hora para que descargue el archivo al enviarlo.
- ffmpeg y la transcripción de audios trabajan con una copia temporal que se borra al terminar, aunque algo falle.
- Borrar un mensaje o un archivo del gestor solo borra el archivo del almacenamiento si ningún otro mensaje lo comparte.
- `php artisan media:register` anota en el registro los archivos antiguos del disco local con su huella (se puede correr varias veces). La migración lo hace sola al empezar.

Al activar otra conexión (o volver al disco del servidor) se elige:

- **Solo archivos nuevos:** la conexión anterior queda en modo lectura y sus archivos se siguen sirviendo desde ahí.
- **Mover también los existentes:** un trabajo en segundo plano (`MigrateStorageFilesJob`, necesita `php artisan queue:work`) copia cada archivo, calcula el SHA-256 de la copia y solo si coincide con el original cambia la conexión del archivo. Una copia que no coincide se descarta y el original sigue en uso. Si se marcó «borrar originales», cada original se borra recién después de verificar su copia. Trabaja por tandas de 45 segundos, muestra el avance y los archivos con error en el panel, y se puede pausar, reanudar o cancelar. Mientras hay una migración abierta no se puede cambiar de conexión otra vez.

Todo el sistema usa este almacenamiento: además del chat, las respuestas rápidas, los QR de métodos de pago, los comprobantes de pago, las fotos de entrega, el chat interno, los recursos de IA y los archivos de los flujos. Los nuevos van en `app/<módulo>/` dentro de la conexión activa, también por contenido. Un archivo se borra solo si ninguna tabla lo usa (incluidos los nodos de los flujos), y la migración y `media:register` incluyen los archivos antiguos de todos estos módulos. Las rutas antiguas guardadas como `/storage/...` se siguen leyendo bien.

## Roles y permisos

Los permisos se definen en `config/permissions.php` (permiso → roles). El rol **Superadministrador**
tiene acceso total. Las rutas usan `can:<permiso>`, el menú se adapta a los permisos del usuario
y los canales de tiempo real son privados (`routes/channels.php`).

| Rol | Acceso |
|---|---|
| Superadministrador | Todo. Solo él: conexiones de WhatsApp y Evolution, almacenamiento, Culqi, catálogo externo y sistema de pedidos, exportar contactos, privacidad, sistema, y crear o editar administradores |
| Administrador | Gestión diaria: chats, pedidos, reportes, IA, flujos, campañas, etiquetas, comandos, reparto, reglas de alertas y el equipo (crear y editar supervisores, asesores, repartidores y almacén) |
| Supervisor | Chats, pedidos, alertas, reportes, IA, flujos, etiquetas, comandos, productos, rutas y caja del reparto, turnos de chats |
| Asesor | Chats, pedidos, alertas, archivos |
| Repartidor | Su ruta y sus entregas (también sin señal) |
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

- Segundo factor (TOTP) obligatorio para los roles de `TWO_FACTOR_ROLES` (por defecto Superadministrador,
  Administrador y Supervisor; el Superadministrador siempre, aunque no figure), con 8 códigos de
  recuperación. Se restablece desde Usuarios; el de un administrador solo lo restablece el Superadministrador.
- Dispositivos: cada navegador queda registrado (Mi perfil → Mis dispositivos) y se puede cerrar a distancia.
  Al entrar desde uno nuevo llega un correo. Marcado «de confianza», no pide el código durante
  `TRUSTED_DEVICE_DAYS` días (30 por defecto); restablecer el segundo factor quita esa confianza.
- Redes permitidas: el Superadministrador puede limitar su rol a la IP de la oficina o la VPN (IP o
  rangos CIDR). Rescate en el servidor: `php artisan security:superadmin-ips --clear`.
- Llaves de acceso (passkeys/WebAuthn): huella, Face ID, Windows Hello o llave física; entran sin
  contraseña ni código del celular, pero respetan las redes permitidas y los usuarios desactivados.
- Entrar con Google (opcional, `GOOGLE_CLIENT_ID`): solo para usuarios que ya existen; sigue pidiendo el código.
- Correo de respaldo confirmado: recibe los avisos de seguridad y sirve para recuperar la contraseña.
- Acceso de emergencia desde el servidor: `php artisan security:emergency-access correo` (un uso, 15 min).
- API pública `/api/v1` con tokens por integración (solo se guarda su hash, con permisos y vencimiento),
  cuerpos validados con esquemas JSON y webhooks salientes firmados con HMAC-SHA256. Ver `docs/api.md`.

En producción usa `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true` y HTTPS.
Recomendado en Nginx: no ejecutar PHP dentro de `public/storage`.

## Motor de IA

La IA vive dentro del sistema (sin n8n):

- **Configuración de IA → Motor de IA**: proveedor (Anthropic, OpenAI o Google Gemini), modelo, llave cifrada,
  espera para agrupar mensajes seguidos, límite de mensajes de la IA, precios para estimar el costo
  y mensajes automáticos del sistema.
- **Prompt y simulador**: instrucciones del negocio por secciones, con historial de versiones y
  botón para volver a una versión anterior. El simulador prueba conversaciones sin tocar WhatsApp.
- **Registro de la IA**: cada respuesta con lo que vio, las herramientas que usó, tokens y costo.
- **Mensajes en ráfaga**: si el cliente manda varios mensajes seguidos, la IA espera a que pasen
  8 segundos (ajustable) sin mensajes nuevos y responde todos juntos en una sola respuesta. Si el
  cliente vuelve a escribir mientras la IA piensa, esa respuesta se descarta y se responde todo junto
  (salvo que ya haya registrado un pedido, derivado o enviado archivos). Necesita el worker de colas.
- La IA trabaja con herramientas (buscar productos, delivery, métodos de pago, enviar catálogo o QR,
  registrar pedido, registrar comprobante, derivar a asesor, crear alerta). Los totales de los pedidos
  los calcula el sistema con el catálogo y la zona de delivery.

Necesita un worker de colas activo (`php artisan queue:work`).

### Gasto y rendimiento de la IA

- **Claude es el proveedor por defecto** (Sonnet 5.5; Opus 5.5 y Haiku 5.5 se eligen en el panel).
  En los modelos de la familia 5 no se envía temperatura: se usa el **esfuerzo de razonamiento**
  (bajo por defecto). Si Claude declina responder, el servidor de Anthropic reintenta con otro
  modelo (`fallbacks: "default"`, Opus y Sonnet); si aun así declina, la IA deriva a un asesor.
- **Prompt caching**: las herramientas y la parte fija del prompt (identidad, secciones, reglas)
  llevan marca de caché; los datos del cliente van después y la hora se agrega al último mensaje,
  así el prompt no cambia entre mensajes. El historial usa la caché automática. Dentro de un turno
  se reenvía el razonamiento firmado de Claude sin cambios y la última vuelta conserva las
  herramientas con `tool_choice: none`. Cada turno guarda los tokens leídos y escritos en caché.
- **Gasto**: el costo de cada turno se calcula con los precios de lista del modelo (o los que fijes
  en el panel, incluida la caché). El inicio muestra el gasto del mes en vivo (se refresca cada
  15 s), el costo por respuesta, por venta y el porcentaje leído de caché. Con un **tope mensual**
  se avisa al llegar al porcentaje elegido y al tope (alerta `ai_budget`); con la acción «pausar»
  los chats nuevos pasan a un asesor hasta subir el tope o empezar el mes (hora de Lima).
- **Reportes → Rendimiento de la IA**: embudo saludo → cotización → pedido → pago → entrega para la
  IA y para asesores, conversión semanal de la IA (8 semanas), motivos de derivación (la IA elige de
  una lista fija: precio, sin cobertura, sin stock, molesto, pide persona, pedido especial, otro) y
  motivos de pérdida, y costo por venta. La ficha del chat muestra la etapa de cada conversación.
- **Conversaciones de prueba** (en Prompt y simulador): mensajes del cliente y lo que se espera
  (herramientas que debe o no usar, textos que debe o no decir, largo máximo). Si hay pruebas
  activas, el prompt se prueba antes de publicarse; si alguna falla o no se corrió, se avisa y solo
  se publica confirmando. Cada versión guarda el resultado de su prueba.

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

## Telefonía (Twilio o Telnyx)

Complemento opcional, apagado por defecto: **Configuración → Telefonía** (solo Superadministrador).

1. Pega el **Account SID** y el **Auth Token** de tu cuenta de Twilio (el token se guarda cifrado y se valida al guardar).
2. Pulsa **Agregar** y elige uno de los números de tu cuenta. El sistema cambia su `VoiceUrl` y su `StatusCallback` para que apunten a `/webhook/voice/{token}`; al desconectarlo vuelve a como estaba.
3. Elige qué pasa al entrar una llamada: desviarla a un celular (con saludo opcional) o dar un mensaje. Si nadie contesta se dice el mensaje de «no disponible» y la llamada queda como perdida.

Cada aviso de Twilio se valida con la firma `X-Twilio-Signature`. Las llamadas quedan en **Atención → Llamadas** (permiso `calls`), ligadas al contacto por su número y con acceso a su chat oficial. El precio real de cada llamada se consulta a Twilio unos minutos después de colgar (necesita la cola corriendo). Los minutos y números se cobran en la cuenta de Twilio del cliente; la pantalla trae una calculadora con tarifas editables.

**Telnyx:** elige «Telnyx» en el selector y pega la **API Key** (`KEY…`) y la **Public Key** (portal de Telnyx → Keys & Credentials); ambas se guardan cifradas. Al conectar un número, el sistema crea (o actualiza) una **TeXML Application** que apunta a `/webhook/voice/{token}` y le liga el número; al desconectarlo vuelve a su conexión anterior. Los avisos se validan con la firma Ed25519 (`telnyx-signature-ed25519` sobre `timestamp|cuerpo`, máximo 5 minutos de antigüedad). TeXML usa la misma sintaxis que TwiML, así que las respuestas son las mismas. El precio de cada llamada se consulta en `/v2/texml/Accounts/{account}/Calls/{sid}`; Telnyx solo lo da si la cuenta tiene activado el costo de llamadas. Para cambiar de proveedor hay que desconectar antes los números.

**Contestar en el navegador (fase 2):** en «Cuando entra una llamada» elige «Contestar en el navegador». Cada usuario con permiso `calls` ve abajo a la derecha su teléfono web. Lo marca como «Disponible» y mantiene el panel abierto (envía un latido cada 45 s; si no hay latido en 90 s, deja de timbrarle).
- Una llamada entrante timbra a la vez en todos los disponibles. Contesta el primero y queda registrado como quien atendió. Se pueden atender varias llamadas a la vez.
- Si nadie contesta, se desvía al celular configurado (si lo hay) y, si tampoco, se dice el mensaje de no disponible.
- Para llamar a un cliente (botón de teléfono en el chat, en «Llamadas» o en el marcador): primero timbra el navegador del agente, que contesta solo, y luego se marca al cliente desde el primer número conectado.
- El sistema crea solo lo que necesita en la cuenta del cliente. En Twilio, una API Key para firmar los tokens del navegador (guardada cifrada). En Telnyx, una conexión de credenciales (solo acepta llamadas SIP de la misma cuenta) y una credencial SIP por agente.
- Los SDK de voz (`@twilio/voice-sdk`, `@telnyx/webrtc`) se cargan solo cuando el teléfono web está activo.
- El navegador necesita https y permiso de micrófono.

**Horario, cola y buzón de voz** (tarjeta «Horario, espera y buzón de voz»):
- **Horario de atención** por día, hora de Lima, con hasta 3 tramos por día. Fuera de horario no timbra a nadie: se dice el mensaje de fuera de horario y, si el buzón está activo, se graba un mensaje.
- **Cola de espera** (solo con «Contestar en el navegador»). Si no hay agentes libres o no contestan, el cliente escucha el mensaje de espera y la música (`<Play>` + `<Redirect>` a `/webhook/voice/{token}/queue`), y se vuelve a timbrar a los disponibles. Pasada la espera máxima se desvía al celular o se pasa al buzón.
- **Buzón de voz**: `<Record>` hasta 2 minutos. El mensaje se descarga del proveedor con las credenciales del cliente y se guarda en nuestro almacenamiento (el mismo de los archivos del chat). Se escucha en «Llamadas», donde la llamada queda como «Buzón de voz». La descarga necesita la cola corriendo.

**Grabación de llamadas** (tarjeta «Grabación de llamadas», apagada por defecto):
- Graba las llamadas entrantes y salientes desde que se contesta, en dos canales (`record="record-from-answer-dual"` en el `<Dial>`), con Twilio y con Telnyx.
- **Aviso al cliente** (activo por defecto, texto editable): se dice después del saludo en las llamadas entrantes. En las salientes no se reproduce aviso; avisa al cliente de palabra si tu país lo exige.
- La grabación se descarga a nuestro almacenamiento y, si está marcado «Borrar del proveedor», se elimina de Twilio o Telnyx al terminar la descarga.
- **Retención**: con «Conservar grabaciones N días», `php artisan telephony:purge-recordings` (programado a diario a las 04:00, hora de Lima) borra el audio y conserva la transcripción y el resumen.
- **Transcripción y resumen**: opcionales; usan la clave de transcripción (Whisper) y el motor de IA configurados en Ajustes de IA. Archivos de hasta 24 MB.
- **Permisos**: escuchar y leer grabaciones requiere `calls.recordings` (Administrador y Supervisor por defecto); el agente que atendió la llamada siempre puede escuchar la suya. Los buzones de voz los siguen viendo todos los que ven «Llamadas».
- Descarga, transcripción y purga necesitan la cola y el scheduler corriendo.

Si la app está detrás de un proxy, `APP_URL` debe ser la URL pública con `https`, porque Twilio firma la URL exacta que tiene configurada.

## Resúmenes diarios y desempeño por operador

**Reportes → Resúmenes diarios** (permiso `audit`: Administrador y Supervisor; los ajustes y «Calcular este día», `audit.manage`, solo Superadministrador).

- Cada noche a las **00:15 (hora de Lima)** `SummarizeDailyChatsJob` revisa el día anterior. Solo entran los chats con mensajes ese día, de las líneas oficiales. Los números personales de Evolution y los grupos quedan fuera.
- **Sin IA y gratis**: mensajes del cliente, del asesor, de la IA y automáticos; si intervino un asesor y quién; primera respuesta (de cualquiera y de un asesor); si quedó sin responder; pedidos y monto del día. También la foto diaria por operador (`agent_daily_metrics`): chats, mensajes, primera respuesta, sin responder, pedidos, ventas, llamadas y sentimiento.
- **Con IA (opcional, apagado por defecto)**: tema, motivo, sentimiento, resultado y un resumen de 1 a 3 frases por chat. Para gastar poco:
  - Solo se mandan los mensajes de ese día, más el resumen del día anterior del mismo chat.
  - El texto va compacto: audios por su transcripción, archivos como `[imagen]` y mensajes recortados a 500 caracteres.
  - Se juntan varios chats por llamada (6 a 10), con respuesta en JSON.
  - Se puede elegir un modelo económico solo para esto.
  - No se mandan los chats triviales (un «gracias», un sticker, envíos sin respuesta).
  - Respeta el tope de gasto de Ajustes de IA.
  - Al volver a calcular un día, solo se resumen otra vez los chats con mensajes nuevos.
- **Informes en escalera**: el lunes, uno de la semana por operador y otro del equipo, armado con los resúmenes diarios; el día 1, el del mes, armado con las semanas. Los números salen de SQL.
- Necesita la cola y el scheduler corriendo.

## Asistente de auditoría

**Reportes → Auditoría** (permiso `audit`). El jefe o supervisor pregunta por escrito o dictando con el micrófono (Whisper), por ejemplo «¿cómo le fue a Carlos esta semana y qué reclamos se repitieron?». La IA responde con herramientas de solo lectura sobre datos ya resumidos:

- `metricas_operadores`: chats, mensajes, primera respuesta, sin responder, pedidos, ventas, llamadas y sentimiento por operador.
- `resumenes_diarios`: los resúmenes por chat y día, filtrados por operador, sentimiento, resultado o motivo. Los problemas salen primero.
- `motivos_frecuentes`: conteo de motivos, resultados y sentimientos.
- `resumenes_llamadas`: llamadas con resultado y duración. El resumen de la grabación solo aparece para quien tiene `calls.recordings`.
- `pendientes`: chats esperando respuesta, pedidos abiertos y llamadas perdidas recientes.
- `informes_periodo`: los informes semanales y mensuales.

Cada herramienta devuelve como mucho 40 filas, así la respuesta es rápida y barata. El asistente recuerda las últimas 4 preguntas del mismo hilo. Se puede elegir su modelo en «Resúmenes diarios → Ajustes». Su gasto cuenta en el tope de la IA. Nada de esto incluye los números personales de Evolution.

## Sesiones de auditoría, acta y compromisos

**Reportes → Sesiones de auditoría** (permiso `audit`). El supervisor crea una auditoría con un periodo y los operadores a revisar. La sesión muestra:

- Las métricas de cada operador en ese periodo.
- Los compromisos anteriores, para marcarlos como cumplidos, pendientes o descartados, con una nota.
- El asistente: sus preguntas y respuestas entran al acta.
- Los apuntes de la reunión, que se guardan solos.

**Grabar reunión** es opcional y pide confirmar que se avisó a todos. El audio se graba liviano (16 kbps, una hora cabe en el límite de 25 MB de Whisper). Se transcribe **una sola vez al cerrar** y después se borra: solo queda el texto.

Al **cerrar**, `GenerateAuditMinutesJob` hace una sola llamada de IA con las métricas, los compromisos anteriores, las preguntas, los apuntes y la transcripción. Arma el acta:
- Un resumen general.
- Fortalezas, cuellos de botella y recomendaciones por operador.
- Hasta 8 compromisos con responsable y fecha límite.

Los compromisos también se agregan a mano. Si la IA falla, «Intentar de nuevo» regenera el acta.

Cada operador ve los suyos en **Atención → Mis compromisos** y los marca como cumplidos. La siguiente auditoría los muestra, y el asistente los consulta con la herramienta `compromisos`.

### Sala de voz (LiveKit)

Mientras la sesión está abierta, la página tiene una **sala de voz**: audio, pantalla compartida y la lista de quién está hablando. Los operadores invitados entran desde **Mis compromisos → Auditorías en curso** (o con el enlace que copia el supervisor) y solo ven sus propios números y las respuestas del asistente.

- **Preguntar**: el supervisor mantiene presionado el botón (o la barra espaciadora), habla, y al soltar la pregunta se transcribe con Whisper y la responde el asistente. La respuesta llega a todos por websockets y cada navegador la lee con su propia voz (gratis). Mientras la lee, ese micrófono se silencia para que no rebote. Cada uno puede apagar la lectura.
- El asistente **no escucha la reunión**: solo procesa lo que el supervisor pregunta.
- **«Oye Jesy»** (opcional): el supervisor activa la palabra clave en la sala y pregunta sin tocar nada, por ejemplo «Oye Jesy, ¿quién tuvo más chats sin responder esta semana?». También puede decir solo «Oye Jesy», esperar el tono y luego preguntar. Usa el reconocimiento de voz del navegador (Chrome o Edge, gratis). Ese reconocimiento procesa el audio en los servidores de Google o Microsoft mientras está activo, por eso se enciende a mano y se avisa antes. A la IA del CRM solo llega la pregunta. El nombre se cambia en **Reportes → Resúmenes diarios → Ajustes** y el asistente se presenta con él.
- **Grabar reunión** dentro de la sala graba la mezcla de todos (no solo el micrófono del supervisor) y sigue el mismo camino del acta.
- Al **cerrar la auditoría**, la sala se cierra para todos.

El CRM no transmite audio: solo firma un pase de 6 horas para la sala de esa auditoría. Para activarla con LiveKit Cloud (plan gratuito):

1. Crea un proyecto en [cloud.livekit.io](https://cloud.livekit.io) y en **Settings → Keys** genera una llave.
2. Agrega al `.env` y corre `php artisan config:cache`:

   ```
   LIVEKIT_URL=wss://tu-proyecto.livekit.cloud
   LIVEKIT_API_KEY=API...
   LIVEKIT_API_SECRET=...
   ```

Para pasar a un servidor propio más adelante, instala LiveKit en el VPS y cambia solo esas tres variables. El VPS del CRM no necesita abrir puertos UDP ni TURN mientras uses LiveKit Cloud. Para preguntar hablando hace falta la llave de transcripción en Ajustes de IA; sin ella se pregunta escribiendo.

## Google Contacts

Opcional, apagado por defecto: **Configuración → Google Contacts** (solo Superadministrador, permiso `google_contacts.manage`).

- Se conecta **una cuenta de Google de la empresa** (OAuth con el permiso de Contactos). Usa el mismo `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` del ingreso con Google. En ese proyecto de Google Cloud hay que habilitar la **People API** y agregar la URI de redireccionamiento `https://TU-DOMINIO/settings/google-contacts/callback` (la pantalla la muestra para copiarla).
- Al activar la sincronización se suben, de 200 en 200, los contactos de la **línea oficial** al grupo «CRM WhatsApp». Los que solo escribieron a números personales de Evolution no se suben, porque esos números son privados.
- **CRM → Google**: el nombre es el personalizado o, si está vacío, el de WhatsApp. Se edita con el lápiz de la ficha del cliente en Chats. Cada cambio de nombre y cada cliente nuevo de la línea oficial se envían solos.
- **Google → CRM**: cada 15 minutos se traen solo los cambios (`syncToken`). Un nombre editado en Google pasa a ser el nombre personalizado, y queda en la auditoría. Si un contacto se borra en Google, se vuelve a crear la próxima vez que cambie en el CRM.
- Un cliente anonimizado se borra también de Google.
- Necesita la cola y el scheduler corriendo.

## Alertas instantáneas

- **Campana** en la barra superior: contador, sonido y aviso flotante en tiempo real (canal privado
  `App.Models.User.{id}`, sin pasar por la cola). Página **Mis alertas** con historial de 30 días y
  preferencias: cada usuario elige qué tipos silenciar y si quiere sonido.
- **Notificaciones push** del navegador (también con la pestaña cerrada o en el celular) con el
  botón "Activar notificaciones". Requiere HTTPS; las llaves VAPID se generan solas. Además de las
  alertas por rol, hay dos avisos personales: «Mensaje nuevo en un chat asignado a ti» (solo push,
  como mucho uno cada 3 minutos por chat) y «Te asignaron un reparto» (al repartidor).
- **App instalable (PWA)**: «Instalar app» en el menú de usuario (Chrome, Edge, Android); en iPhone
  muestra los pasos de «Compartir → Agregar a inicio», que también es requisito para el push allí.
  `public/sw.js` guarda la última copia de **Chats** (`/chat`) y **Mis repartos** (`/delivery`) con
  sus archivos, para abrir la app sin señal; sin copia muestra una página «Sin conexión». Las copias
  se borran al cerrar sesión o al volver al login, y los archivos viejos al cambiar de versión. Sin
  conexión, la barra superior lo avisa.
- **Herramientas → Reglas de alertas** (solo administrador): por cada tipo de evento, qué roles o
  usuarios la reciben, por qué canales (panel, push, WhatsApp a un número interno, correo) y con qué
  severidad. El administrador recibe todas.
- **Monitor de salud** (`php artisan system:health`, cada 5 minutos): token de WhatsApp, eventos del
  webhook, cola de trabajos y llaves de Culqi. Una falla crítica avisa sin depender de la cola.
- Para el canal de correo configura `MAIL_*` en `.env`.

## Productos

Cada producto tiene **Código SKU**, **Categoría**, **Producto**, **Peso / Presentación**, **Unidad de medida** (kg, g, unidad, paquete, caja o litro), **Precio (S/)**, **Descripción** y **Estado**.

- El SKU es obligatorio y único en los productos nuevos (se guarda en mayúsculas). Los productos antiguos sin código se pueden seguir editando hasta que se les ponga uno.
- Por kilogramo se vende con decimales (1,5 kg); las demás unidades, en cantidades enteras.
- Estado: **Activo** se vende; **Agotado** se sigue viendo, pero la IA avisa que no hay y no entra a pedidos; **Inactivo** se oculta.
- Los productos existentes quedan con unidad «kg» o «unidad» según cómo se vendían, y con estado «activo» o «inactivo».

### Importar desde Excel

En «Productos → Importar desde Excel» se sube un .xlsx, .xls, .ods o .csv (hasta 5 MB y 2000 productos). Los títulos no tienen que llamarse igual que los campos.

1. Se busca la fila de títulos y se proponen las columnas de cada campo por su nombre. Si la IA está configurada, revisa los títulos y unas filas de ejemplo, corrige las columnas y traduce unidades y estados que no se reconocen («Atado» → paquete). Las columnas que eligió la IA llevan la marca «IA».
2. Cada fila sale como **Nuevo**, **Actualiza** (mismo SKU), **Ya existe** (si no quieres actualizar) o **Error**, con el motivo: sin SKU, SKU repetido, precio o unidad no válidos, producto del catálogo externo. Se pueden cambiar las columnas, la unidad para todos (si no hay columna) y el estado por defecto, y la revisión se repite sola.
3. Solo se guardan las filas marcadas, en segundo plano. Al actualizar, una celda vacía no borra lo que el producto ya tenía. Al final se ve cuántos se crearon, actualizaron y rechazaron, y las filas rechazadas se pueden descargar.

Hay una plantilla para descargar en la misma pantalla. Las importaciones se borran a los 30 días.

## Catálogo externo y fuentes de información

En **Configuración → Catálogo externo** se conecta el endpoint JSON de otro sistema (inventario,
tienda web) para que sus productos lleguen solos, con precio, stock, categoría e imagen:

- Autenticación sin clave, con token Bearer o con una cabecera propia; los secretos se guardan cifrados.
- Mapeo de campos configurable (admite rutas con punto) y paginación por `next` / `next_page_url` / `links.next`.
- Sincronización programada (`php artisan catalog:sync`, la ejecuta el scheduler cada minuto según la
  frecuencia de cada conexión), manual desde el panel, o por **webhook firmado** con HMAC-SHA256.
- Los productos externos aparecen marcados y son de solo lectura. La IA solo ofrece los que tienen
  stock y no cotiza más de lo disponible.
- Si el endpoint cae, viene vacío o con demasiados errores, se mantiene el último catálogo bueno y se
  genera la alerta `catalog_sync_failed`.

En la misma pantalla, las **fuentes de información** son URLs que la IA consulta cuando el cliente
pregunta (horarios, estado de un pedido en el otro sistema, preguntas frecuentes), con caché por
fuente, recorte de tamaño y límites por turno y por conversación.

El contrato que debe implementar el otro sistema está en [`docs/contrato-catalogo.md`](docs/contrato-catalogo.md). En el panel, **Catálogo externo → Formato de datos (JSON)** lo muestra con ejemplos reales y permite descargarlo.
Si el otro sistema está en la red interna, activa `CATALOG_ALLOW_PRIVATE_HOSTS=true` (por defecto se
bloquean direcciones privadas para evitar SSRF).

## Pedidos con tu otro sistema

En **Configuración → Sistema de pedidos** se conecta la URL de tu otro sistema (inventario, ERP):

- Cada pedido confirmado (y, si quieres, los registrados, cancelados o cualquier cambio de estado)
  sale por un **webhook firmado** con HMAC-SHA256. Si tu sistema no responde, se reintenta a los 1, 2,
  5, 15, 30, 60 y 180 minutos (`php artisan orders:tick`, cada minuto) y se genera la alerta
  `order_sync_failed`. Cada envío queda en un registro con su respuesta y se puede reenviar.
- **Reserva de stock**: las unidades de un pedido que espera pago quedan apartadas el tiempo
  configurado (o hasta que el asesor valida el pago), así la IA no vende la misma última unidad dos
  veces. Al confirmarse, se descuenta el stock; al cancelarse, se libera.
- **Estado de vuelta**: tu sistema avisa `recibido`, `preparando`, `listo`, `despachado` o `cancelado`
  en `/webhook/orders`. Se ve en la ficha del cliente y en la lista de pedidos; «preparando» y
  «despachado» pueden avisar al cliente desde Avisos automáticos, y «cancelado» alerta al equipo.

El contrato está en [`docs/contrato-pedidos.md`](docs/contrato-pedidos.md). En el panel, **Sistema de pedidos → Formato de datos (JSON)** muestra el JSON exacto que enviamos (generado por el mismo código que hace los envíos) y el que aceptamos.

## Flujos visuales

- **Flujos** (menú superior): lienzo para arrastrar y conectar pasos, con zoom, minimapa,
  deshacer/rehacer (Ctrl+Z / Ctrl+Y), copiar y pegar (Ctrl+C / Ctrl+V) y conexiones validadas.
- **Disparadores**: mensaje entrante, palabra clave, nueva conversación, etiqueta agregada, cliente
  inactivo, cambio de estado de pedido, pago recibido, programado y llegada desde un anuncio.
- **Pasos**: texto, plantilla, imagen o documento, botones y listas de WhatsApp, respuesta con IA,
  esperas (tiempo o hasta que responda), etiquetas, asignar asesor, cambiar estado, alerta, link de
  pago y llamada HTTP (bloquea direcciones internas). Lógica: condición si/no, varias rutas,
  variables (`{{nombre}}`, `{{pedido.total}}`, `{{var.x}}`…) y horario de atención. Varias
  conexiones pueden llegar al mismo paso para unir ramas.
- **Motor**: cada ejecución guarda en qué paso va, así las esperas de días sobreviven a reinicios
  (`flows:tick` cada minuto las reanuda). Límites en `config/flows.php`: bucles, mensajes por
  ejecución y por conversación, profundidad entre flujos y tamaño de los envíos programados.
- **Borrador, publicación y versiones**: se edita un borrador; publicar crea una versión nueva y se
  puede restaurar cualquiera. "Probar con un contacto" corre el borrador con una conversación real.
- **Historial**: cada ejecución muestra la ruta exacta, las variables y dónde falló; "Ver ruta en
  el lienzo" la marca sobre el diagrama.
- **Migración**: `php artisan flows:import-automations` (o el botón en Flujos) convierte las
  automatizaciones por pasos en flujos y conserva en qué paso iba cada conversación.

## Diseño de la interfaz

La interfaz usa un sistema de diseño propio (Tailwind + componentes Vue), con modo claro, oscuro
o automático según el equipo (se elige en el menú del usuario o en Perfil).

- **Colores como tokens**: `resources/css/app.css` define variables CSS (`--c-surface`, `--c-fg`,
  `--c-primary`, …) para `:root` y `.dark`; `tailwind.config.js` las expone como clases
  semánticas (`bg-surface`, `text-fg-muted`, `border-line`, `bg-primary`, `text-danger`, …).
  No se usan colores sueltos como `bg-gray-100` o `text-blue-600`: así el modo oscuro funciona
  en todas las pantallas sin estilos duplicados.
- **Componentes** en `resources/js/Components/ui` (se importan desde `@/Components/ui`):
  `UiButton`, `UiCard`, `UiField`, `UiInput`, `UiSelect`, `UiTextarea`, `UiCheckbox`,
  `UiSwitch`, `UiBadge`, `UiTag`, `UiAvatar`, `UiModal`, `UiTabs`, `UiTable`, `UiMenu`,
  `UiPagination`, `UiAlert`, `UiEmpty`, `UiStat` y `PageHeader`. Íconos: `lucide-vue-next`.
- **Formato** de dinero, fechas y estados de pedido en `resources/js/lib/format.js`.
- **Navegación**: menú lateral (se contrae en escritorio y es un cajón en celular), barra
  inferior en celular y buscador rápido con `Ctrl + K`. Las secciones se configuran en
  `resources/js/Layouts/navigation.js` según los permisos de cada rol.
- **Bandeja de chats** (`/chat`): lista, conversación y ficha del cliente (pedidos, etiquetas,
  asesor asignado y notas internas). La lista está virtualizada y los mensajes se cargan por
  páginas de 40, así que un chat con miles de mensajes abre y se desplaza con fluidez.
  Atajos: `Alt + ↑/↓` cambia de chat, `Alt + I` muestra la ficha, `Alt + N` chat nuevo,
  `/` busca, `R` escribe y `?` muestra la ayuda.
- **Repartidores**: `/delivery` está pensado para celular (ver «Reparto»).

## Turnos de chats

- **Reparto automático** (Turnos de chats, permiso `chat.routing`): cuando la IA deriva un chat o se
  pasa a una persona y nadie lo tiene, se asigna al asesor que está de turno, no está en pausa y
  tiene menos chats abiertos; a igual carga, al que hace más tiempo no recibe uno. Le llega el aviso
  «Te asignaron un chat».
- **Horario** por asesor (hora de Lima, hasta tres tramos por día; un tramo que termina antes de
  empezar cruza la medianoche) y **tope** de chats abiertos, propio o general. Sin horario no se
  reciben chats automáticos, así nadie recibe chats fuera de su turno.
- **Pausa**: el asesor se pone en pausa o vuelve desde la bandeja de chats.
- **Cola**: si no hay nadie disponible el chat espera y `php artisan chats:route` (cada minuto) lo
  asigna cuando alguien entra de turno. Si espera más de los minutos configurados llega al supervisor
  la alerta «Chats esperando sin asesor de turno». Al activar el reparto se ponen en cola los chats
  sin asesor con movimiento en las últimas 24 horas.
- El nodo «Asignar asesor» de los flujos en modo rotativo respeta turnos, pausas y topes cuando el
  reparto está activo.

## Reparto

- **Ruta sugerida**: al asignar un pedido se ubica la entrega (ubicación que el cliente mandó por
  WhatsApp en los últimos 7 días → coordenadas o enlace de Google Maps en la dirección → centro
  aproximado del distrito de Lima o Callao) y se reordenan las paradas del repartidor por cercanía
  desde el punto de partida (vecino más cercano + 2-opt). Las que no se pueden ubicar van al final.
  El repartidor puede subir o bajar paradas y abrir la ruta completa en Google Maps (tramos de
  10 paradas, partiendo de donde está el teléfono).
- **No entregado y cierre de salida**: en cada parada el repartidor puede marcar «No entregado» con
  un motivo (cliente no responde, dirección, otro horario, rechazo u otro), también sin señal. La
  salida se cierra sola cuando no le quedan paradas activas (entregadas, no entregadas o canceladas)
  o con «Terminar salida», que deja lo no visitado como «No entregado». En el tablero de despacho
  esos pedidos se **reprograman** (vuelven a pedidos disponibles, sin reenviar la confirmación al
  cliente) o se cancelan con motivo. Al iniciar una salida se confirma qué pedidos se cargaron; los
  no cargados vuelven a pedidos disponibles. Alerta «Pedido no entregado» para supervisores.
- **Sin señal**: al confirmar una entrega, la foto (comprimida a 1600 px) y la hora real se guardan
  en el teléfono y se suben al volver la conexión, al abrir la pantalla o cada 30 segundos. Cada
  entrega lleva un identificador propio, así que un reenvío no la registra dos veces. La hora del
  teléfono se acepta si es de las últimas 72 horas. La pantalla `/delivery` abre sin señal
  (ver «App instalable»).
- **Caja del día** (`/delivery/settlement`, permiso `delivery.settle`): por repartidor y día de
  Lima, efectivo que debía cobrar (pedidos con pago en efectivo o contra entrega), lo que marcó
  como cobrado en cada entrega y lo que entregó. Al cerrar se guarda la diferencia; si no cuadra
  llega la alerta «Caja de un repartidor con diferencia». Se puede volver a cerrar si hubo entregas
  después. Ahí mismo se fija el punto de partida de las rutas (enlace de Google Maps o coordenadas).

### Mapa y pin confirmado

- Los mapas usan OpenStreetMap (gratis, sin clave). Las paradas van numeradas en el orden de la ruta; la «B» es la base de reparto y el punto verde, el repartidor.
- Al registrar un pedido desde el chat, «Marcar en el mapa» propone un punto (la ubicación que mandó el cliente por WhatsApp, un enlace o coordenadas en la dirección, o el centro del distrito) y el asesor lo ajusta. Se guarda como **pin confirmado**.
- Cada pedido guarda de dónde salió su ubicación: pin confirmado, ubicación de WhatsApp, enlace, escrita a mano o centro del distrito.
- En el despacho, «Mapa del despacho» muestra las salidas planificadas (un color por salida) y los pedidos sin programar, y avisa cuántos pedidos solo tienen el centro del distrito. Desde ahí, o con el botón del pin en cada pedido, se fija la ubicación exacta. El seguimiento en vivo usa el mismo mapa con las paradas y el repartidor.
- El repartidor puede abrir el mapa de su ruta con «Ver mapa» (necesita señal).

### Rutas por calles con Google (opcional)

En «Horarios de delivery» el superadministrador puede guardar una clave de Google Cloud (Routes API, con facturación) y un tope de consultas al mes. Con clave y punto de partida, el orden de las paradas se pide a Google (`computeRoutes` con `optimizeWaypointOrder`, por calles y tráfico): la última parada del cálculo por distancia queda como destino y Google ordena las demás. Cada reordenamiento es una consulta y el uso del mes se ve en la misma tarjeta.

Sin clave, sin punto de partida, con más de 26 paradas, al llegar al tope o si Google falla (el último error se muestra ahí), se usa el cálculo por distancia de siempre. La clave se guarda cifrada y nunca se muestra.

### Seguimiento del cliente, hoja de ruta y métricas

- **Seguimiento:** cada pedido tiene un enlace privado `/seguimiento/{código}` (40 caracteres al azar, no indexable). Muestra solo el estado de ese pedido, la franja, el nombre del repartidor y, en ruta, una hora estimada como rango; nunca la dirección, el teléfono ni otros pedidos. Vence 48 h después de entregarse, fallar o cancelarse. Los avisos pueden usar `{seguimiento}` (el aviso «en camino» lo trae por defecto) y `{motivo}`.
- **Aviso «Pedido no entregado»:** opcional en «Avisos al cliente», con el motivo. Al reprogramar, el cliente vuelve a recibir «en camino», «llegó» y, si pasa, «no entregado».
- **Hoja de ruta:** en «Despacho diario», cada salida tiene «Hoja de ruta»: lista imprimible de paradas en orden, con lo que hay que cobrar, lo cobrado y la diferencia de lo ya entregado.
- **Métricas de delivery:** entregas, % a tiempo (antes del fin de la franja), % al primer intento, entregas sin ubicación exacta o sin foto, faltante de efectivo, motivos de no entrega (por reprogramar o devueltos) y una tabla por repartidor. Hasta 92 días por consulta.

## Avisos al cliente y campañas

- **Avisos automáticos** (Automatización → Avisos automáticos): pedido confirmado, en camino y
  entregado, recordatorio de carrito (la IA cotizó y el cliente no cerró en X horas) y encuesta del
  1 al 5 al entregar, con alerta si la nota es 1 o 2. Con la ventana de 24 h abierta sale el texto
  libre; cerrada, la plantilla aprobada elegida, y si no hay plantilla no se envía nada.
- **Plantillas de Meta**: se guardan en `whatsapp_templates` (botón «Actualizar» o
  `php artisan whatsapp:sync-templates`, cada día a las 5:00). Se admiten variables numéricas en el
  cuerpo y la cabecera, y cabeceras con imagen, video o documento por enlace https.
- **Campañas** (Negocio → Campañas): plantilla aprobada + segmento (etiquetas a incluir o excluir,
  compró recientemente, no compra hace N días, nunca compró, escribió hace poco), vista previa de
  cuántos la recibirán, envío ahora o programado, N mensajes por minuto, pausa y cancelación.
  Resultados: enviados, entregados, leídos, respondieron (72 h), compraron (7 días) y ventas.
- **Bajas**: quien escribe BAJA (o STOP) deja de recibir campañas y recordatorios; ALTA lo revierte.
  También se cambia en la ficha del cliente. Los avisos de sus pedidos siguen llegando.
- `php artisan messaging:tick` corre cada minuto desde el programador.

## Producción: copias, errores y datos personales

Todo se ve en **Configuración → Sistema** (solo Administrador) y en consola con
`php artisan system:check`.

- **Copias de seguridad**: base de datos y archivos subidos en un `.tar.gz` cada día a las 3:00,
  en el disco `BACKUP_DISK` (usa uno compatible con S3, fuera del VPS). Se guardan
  `BACKUP_KEEP_DAYS` días y nunca se borra la última copia buena. El día 1 de cada mes se prueba
  restaurar la última en la base `BACKUP_VERIFY_DATABASE`. Si una copia falla llega una alerta crítica.
  Manual: `php artisan system:backup --manual` y `php artisan system:backup --verify`.
- **Errores**: cada excepción se agrupa por tipo y lugar, se ve en la página Sistema y genera la
  alerta «Error nuevo» (y una por hora si se repite). Sentry es opcional con `SENTRY_LARAVEL_DSN`.
- **Latido**: el programador y las colas dejan un latido cada minuto; si se detienen, el monitor
  de salud avisa (funciona con Redis o base de datos).
- **Conservación de datos (Ley 29733)**: plazos configurables para borrar mensajes, archivos y
  anonimizar clientes inactivos (se aplica a las 3:30; los pedidos y montos se conservan). Los avisos
  crudos del webhook se borran a los 30 días. En la ficha del cliente, **Borrar datos personales**
  atiende una solicitud puntual.

## Llenar el sistema para una presentación

`php artisan crm:poblar` llena el CRM con la operación de las últimas semanas, usando los **productos que ya tienes cargados**. No toca los productos ni los números personales (Evolution), y no envía nada a WhatsApp ni a otros sistemas.

- **Equipo con horarios**: 7 asesores con perfiles distintos (rápidos, lentos, con más ventas o más reclamos), supervisora, administrador, 3 repartidores y almacén. Cada uno tiene su turno de chats.
- **Clientes** de Lima con distrito, dirección, referencia, etiquetas y notas.
- **Chats** con tiempos de respuesta reales por operador: pedidos, consultas de precios, delivery, seguimiento, reclamos, mayoristas y lo que atiende la IA de noche.
- **Pedidos y pagos**: entregados, en revisión, pendientes de pago, cancelados y no entregados.
- **Reparto**: zonas, horarios de salida, rutas por día con repartidor, paradas en orden, entregas, calificaciones y cuadres de caja.
- **Además**: llamadas con resúmenes, campañas, alertas y consumo de la IA, chat interno, resúmenes diarios, métricas por operador, informes semanales y mensuales, y auditorías (dos cerradas con acta y una abierta).

```
php artisan crm:poblar                     # 45 días, pregunta antes de empezar
php artisan crm:poblar --dias=60 --force   # sin preguntar
```

Los correos del equipo usan el dominio de `APP_URL` (o `--dominio=mitienda.pe`) y la contraseña es `Equipo2026!` (o `--clave=...`). Los usuarios que ya existían conservan su contraseña.

## Pruebas

```bash
php artisan test
```

El CI (`.github/workflows/ci.yml`) instala dependencias, compila el frontend, corre las pruebas
en SQLite y también en MySQL 8 (con migraciones de ida y vuelta) y audita dependencias en cada PR.

## Hoja de ruta

El plan de renovación está dividido en fases: 1) cimientos y seguridad, 2) conexión WhatsApp
configurable y mensajería fiable, 3) motor de IA propio sin n8n, 4) pagos con Culqi,
5) alertas instantáneas, 6) editor visual de flujos, 7) rediseño visual, 8) catálogo externo y
fuentes de información (ver `docs/contrato-catalogo.md`), 9) listo para producción (copias,
errores, Redis, 2FA, conservación de datos; ver `docs/despliegue.md`), 10) avisos al cliente y
campañas, 11) pedidos y stock con el otro sistema (ver `docs/contrato-pedidos.md`),
12) IA medible: Claude con prompt caching, gasto en vivo con tope mensual, embudo y pruebas del prompt,
13) reparto más eficiente: ruta sugerida, entregas sin señal y caja del día,
14) más canales y equipo: reparto de chats por turno y carga (hecho); varios números de WhatsApp,
Instagram y Messenger (hecho), 15) grupos de WhatsApp con la Groups API (hecho),
16) WhatsApp personal por QR con Evolution API (hecho).
El prompt que usaba n8n se conserva como referencia en `docs/referencia/`.
