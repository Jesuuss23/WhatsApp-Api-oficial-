# Despliegue en un VPS Ubuntu

Guía para instalar el CRM en un VPS propio con Ubuntu 24.04 (sirve también 22.04): Nginx, PHP 8.3,
MySQL 8, Redis, Supervisor y copias de seguridad automáticas. Las rutas usan `/var/www/whatsapp-crm`
y el dominio `panel.tudominio.pe`; cámbialos por los tuyos.

Al terminar, `php artisan system:check` debe mostrar todo en verde (o la página **Sistema** del panel).

---

## 1. Paquetes del servidor

```bash
sudo apt update && sudo apt upgrade -y
sudo apt install -y software-properties-common curl unzip git ffmpeg nginx supervisor redis-server mysql-server
sudo add-apt-repository -y ppa:ondrej/php
sudo apt install -y php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-xml php8.3-curl \
  php8.3-zip php8.3-gd php8.3-intl php8.3-bcmath php8.3-redis
curl -sS https://getcomposer.org/installer | sudo php -- --install-dir=/usr/local/bin --filename=composer
curl -fsSL https://deb.nodesource.com/setup_22.x | sudo -E bash - && sudo apt install -y nodejs
```

`mysqldump` y `mysql` vienen con `mysql-server` y los usan las copias de seguridad.

### Redis

En `/etc/redis/redis.conf` deja `bind 127.0.0.1 ::1` (solo local) y pon una contraseña:

```
requirepass UNA_CLAVE_LARGA
```

```bash
sudo systemctl restart redis-server
```

### MySQL

```bash
sudo mysql_secure_installation
sudo mysql
```

```sql
CREATE DATABASE whatsapp_crm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'crm'@'localhost' IDENTIFIED BY 'CLAVE_DE_LA_APP';
GRANT ALL PRIVILEGES ON whatsapp_crm.* TO 'crm'@'localhost';

-- Base vacía solo para la prueba mensual de restauración de copias (opcional, recomendado).
CREATE DATABASE whatsapp_crm_verify CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON whatsapp_crm_verify.* TO 'crm'@'localhost';
FLUSH PRIVILEGES;
```

---

## 2. Código y `.env`

```bash
sudo mkdir -p /var/www/whatsapp-crm && sudo chown $USER:www-data /var/www/whatsapp-crm
git clone https://github.com/TU_USUARIO/whatsapp-api-oficial-.git /var/www/whatsapp-crm
cd /var/www/whatsapp-crm
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

Valores de producción en `.env` (además de `WHATSAPP_*`, `ADMIN_EMAIL`, etc.):

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://panel.tudominio.pe
APP_TIMEZONE=America/Lima
LOG_LEVEL=warning

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_DATABASE=whatsapp_crm
DB_USERNAME=crm
DB_PASSWORD=CLAVE_DE_LA_APP

SESSION_SECURE_COOKIE=true

QUEUE_CONNECTION=redis
CACHE_STORE=redis
REDIS_CLIENT=predis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=UNA_CLAVE_LARGA
REDIS_QUEUE_RETRY_AFTER=360

# Tiempo real con Soketi en el mismo VPS (ver paso 6)
BROADCAST_CONNECTION=pusher
PUSHER_APP_ID=crm
PUSHER_APP_KEY=una-clave-publica
PUSHER_APP_SECRET=un-secreto-largo
PUSHER_HOST=panel.tudominio.pe
PUSHER_PORT=443
PUSHER_SCHEME=https

# Copias de seguridad fuera del VPS (cualquier almacenamiento compatible con S3:
# AWS S3, Cloudflare R2, Backblaze B2, DigitalOcean Spaces...)
BACKUP_DISK=s3
BACKUP_KEEP_DAYS=14
BACKUP_VERIFY_DATABASE=whatsapp_crm_verify
AWS_ACCESS_KEY_ID=...
AWS_SECRET_ACCESS_KEY=...
AWS_DEFAULT_REGION=auto
AWS_BUCKET=crm-backups
AWS_ENDPOINT=https://<cuenta>.r2.cloudflarestorage.com
AWS_USE_PATH_STYLE_ENDPOINT=true

# Segundo factor obligatorio para estos roles
TWO_FACTOR_ROLES=Superadministrador,Administrador,Supervisor
# Días que un dispositivo «de confianza» entra sin código (0 = siempre se pide)
TRUSTED_DEVICE_DAYS=30

# Opcional: botón «Entrar con Google» (solo usuarios que ya existen)
GOOGLE_CLIENT_ID=
GOOGLE_CLIENT_SECRET=

# Opcional: Sentry además del registro interno de errores
SENTRY_LARAVEL_DSN=
```

Si limitas las redes del Superadministrador (Mi perfil → Redes permitidas) y el servidor está detrás de
Cloudflare o un balanceador, configura `TRUSTED_PROXIES` para que se vea la IP real del usuario. Si el
Superadministrador queda fuera (cambió la IP de la oficina), en el servidor:

```bash
php artisan security:superadmin-ips --clear            # quita la restricción
php artisan security:superadmin-ips --add=190.1.2.3    # o agrega la IP nueva
```

**Llaves de acceso (passkeys):** quedan atadas al dominio de `APP_URL` (debe ser el dominio real con
HTTPS). Si cambias de dominio, cada usuario tiene que crear sus llaves otra vez.

**Entrar con Google:** en Google Cloud Console → APIs y servicios → Credenciales, crea un «ID de cliente
de OAuth» de tipo «Aplicación web» con el URI de redirección `https://TU-DOMINIO/auth/google/callback`
y copia el ID y el secreto en `GOOGLE_CLIENT_ID` y `GOOGLE_CLIENT_SECRET`. Solo entra quien ya tiene
usuario con ese mismo correo; el código del celular se sigue pidiendo.

**Acceso de emergencia:** si el Superadministrador perdió el celular y los códigos de recuperación,
desde la consola del servidor:

```bash
php artisan security:emergency-access jefe@tu-empresa.com
```

Imprime un enlace de un solo uso que vence en 15 minutos. Entra sin código ni restricción de red,
queda en la auditoría y avisa por correo al Superadministrador.

Si dejas `BACKUP_DISK=backups`, las copias quedan en `storage/app/private/backups` del mismo VPS:
sirven contra errores humanos, pero no si se pierde el servidor. Usa un almacenamiento externo.

Luego:

```bash
npm ci && npm run build
php artisan migrate --seed --force
php artisan storage:link
php artisan config:cache && php artisan route:cache && php artisan view:cache
sudo chown -R www-data:www-data storage bootstrap/cache
```

El seeder crea el primer administrador con `ADMIN_EMAIL` / `ADMIN_PASSWORD`. Al entrar por primera vez
el panel le pedirá activar el segundo factor con una app como Google Authenticator, Microsoft
Authenticator o 1Password, y le mostrará 8 códigos de recuperación para guardar.

---

## 3. Nginx y HTTPS

```bash
sudo cp deploy/nginx/whatsapp-crm.conf /etc/nginx/sites-available/whatsapp-crm
sudo ln -s /etc/nginx/sites-available/whatsapp-crm /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx -d panel.tudominio.pe
```

En `/etc/php/8.3/fpm/php.ini` sube `upload_max_filesize = 100M` y `post_max_size = 110M`, y reinicia
`php8.3-fpm`.

---

## 4. Programador (cron)

```bash
sudo crontab -u www-data -e
```

```
* * * * * cd /var/www/whatsapp-crm && php artisan schedule:run >> /dev/null 2>&1
```

Con eso corren: latido del sistema (cada minuto), flujos y etiquetas por inactividad, monitor de
salud, campañas, encuestas, recordatorios de carrito y reintentos de pedidos al otro sistema (cada
minuto), lectura de plantillas de Meta (5:00), copia de seguridad (3:00), limpieza por plazos de
conservación (3:30) y prueba de restauración (día 1 a las 4:00).

---

## 5. Colas con Supervisor

```bash
sudo cp deploy/supervisor/whatsapp-crm.conf /etc/supervisor/conf.d/
sudo supervisorctl reread && sudo supervisorctl update
sudo supervisorctl status
```

| Programa | Qué hace |
|---|---|
| `crm-worker` (3 procesos) | IA, envíos a WhatsApp, multimedia, flujos y alertas |
| `crm-worker-long` | Copias de seguridad y pruebas de restauración |
| `crm-soketi` | Tiempo real (omítelo si usas Pusher en la nube) |

El `--timeout=300` del worker debe quedar por debajo de `REDIS_QUEUE_RETRY_AFTER=360`. Si lo
subes, sube los dos: si no, un trabajo lento se ejecuta dos veces (por ejemplo, un mensaje
enviado dos veces al cliente).

---

## 6. Tiempo real (Soketi)

```bash
sudo npm install -g @soketi/soketi
cp deploy/soketi.example.json deploy/soketi.json
# Pon en deploy/soketi.json los mismos PUSHER_APP_ID, PUSHER_APP_KEY y PUSHER_APP_SECRET del .env
sudo supervisorctl restart crm-soketi
```

Nginx ya reenvía `/app/` y `/apps/` a Soketi, así que usa el mismo dominio y certificado.
Si cambias las claves, vuelve a correr `npm run build` (las `VITE_PUSHER_*` se compilan en el frontend).

---

## 7. Comprobar

```bash
php artisan system:check
```

Revisa la app, la base de datos, la caché, el programador, las colas, el almacenamiento, las copias,
el segundo factor y los errores pendientes. Lo mismo aparece en **Configuración → Sistema**.

Para probar la alerta de errores, entra con `php artisan tinker` y ejecuta
`report(new RuntimeException('prueba de alerta'));`. Debe llegar la alerta «Error nuevo: RuntimeException» en
segundos y verse en **Sistema → Errores**.

Haz una primera copia y su prueba de restauración:

```bash
php artisan system:backup --manual
php artisan system:backup --verify
```

---

## 8. Actualizar a una versión nueva

```bash
cd /var/www/whatsapp-crm
php artisan down
git pull
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart
php artisan up
```

`queue:restart` hace que los workers terminen su trabajo actual y carguen el código nuevo.

**Al pasar a la versión con Claude (plan 12):** si el `.env` tiene `ANTHROPIC_API_KEY` y en el panel
no se guardó una llave propia, la migración cambia el proveedor a Claude (Sonnet 5.5) sola. Si usas
una llave guardada en el panel, cámbialo a mano en **Configuración de IA → Motor de IA** y pega la
llave de Anthropic. Después fija el tope mensual de gasto en la misma pantalla.

---

## 9. Restaurar una copia a mano

Cada copia es un `.tar.gz` con `database.sql` y los archivos subidos (`public/` y `private/`).

```bash
# 1. Descargar la copia (desde el almacenamiento S3 o storage/app/private/backups)
mkdir -p /tmp/restore && cd /tmp/restore
tar -xzf /ruta/a/backup-2026-12-01-030000.tar.gz

# 2. Base de datos (detén las colas antes: sudo supervisorctl stop all)
mysql -u crm -p whatsapp_crm < database.sql

# 3. Archivos
sudo rsync -a public/  /var/www/whatsapp-crm/storage/app/public/
sudo rsync -a private/ /var/www/whatsapp-crm/storage/app/private/
sudo chown -R www-data:www-data /var/www/whatsapp-crm/storage

# 4. Volver a levantar
sudo supervisorctl start all
php artisan system:check
```

Antes de restaurar puedes comprobar que el archivo no está dañado con
`php artisan system:backup --verify`, que prueba la copia más reciente.

---

## 10. Datos personales (Ley 29733)

En **Sistema → Conservación de datos** se eligen los plazos para borrar mensajes, archivos y
anonimizar clientes inactivos. La limpieza corre cada noche a las 3:30. Los pedidos y sus montos
se conservan siempre. Para una solicitud puntual de un cliente, usa **Borrar datos personales** en
su ficha dentro del chat (solo Administrador).
