# Guía de despliegue — StageCARGO en un VPS

Para quien instala y opera el servidor. Instalación en un solo VPS con Ubuntu 24.04 LTS: Nginx +
PHP-FPM 8.4, PostgreSQL con PostGIS, Redis (o Valkey), la cola y Reverb con Supervisor, y el cron
de Laravel. En los ejemplos el dominio es `stagecargo.com`; cambialo por el real.

En DigitalOcean, seguí [despliegue-digitalocean.md](despliegue-digitalocean.md): recorre todo en orden y usa
esta guía para el `.env`, Nginx, Supervisor y el cron.

## 1. Qué hace falta

| Recurso | Mínimo | Recomendado | Por qué |
| --- | --- | --- | --- |
| VPS | 2 vCPU, 4 GB RAM, 60 GB SSD | 4 vCPU, 8 GB RAM | Postgres guarda una base por empresa; la cola genera PDFs |
| Dominio | 1 | — | La plataforma en `stagecargo.com`, cada empresa en `{empresa}.stagecargo.com` |
| DNS | registro A de `@` y **comodín** `*` | — | Las empresas nuevas funcionan sin tocar el DNS |
| SSL | certificado comodín `*.stagecargo.com` | — | Let's Encrypt, gratis, validando por DNS |
| Correo saliente | SMTP | — | Invitaciones, reportes programados, avisos de flota |

Todo el software es libre y no tiene licencia que pagar. Lo que se paga aparte del VPS:
WhatsApp de Meta (por conversación), ERPbo (facturación electrónica; cada empresa con su cuenta), la API de Anthropic
(solo si se activa la lectura de manifiestos por foto) y un proveedor de SMS (todavía no contratado).

## 2. DNS

En el proveedor del dominio:

```
A     stagecargo.com      →  IP del VPS
A     *.stagecargo.com    →  IP del VPS
```

`admin.stagecargo.com` (StageBACK) y cada empresa (`empresa-x.stagecargo.com`) quedan cubiertos
por el comodín.

## 3. Paquetes del sistema

```bash
sudo apt update && sudo apt upgrade -y
sudo apt install -y software-properties-common curl git unzip ufw

# PHP 8.4 y extensiones
sudo add-apt-repository -y ppa:ondrej/php
sudo apt install -y php8.4-fpm php8.4-cli php8.4-pgsql php8.4-redis php8.4-gd php8.4-zip \
    php8.4-intl php8.4-mbstring php8.4-bcmath php8.4-xml php8.4-curl

# Composer
curl -sS https://getcomposer.org/installer | sudo php -- --install-dir=/usr/local/bin --filename=composer

# Node 22 (solo para compilar los assets de las páginas web)
curl -fsSL https://deb.nodesource.com/setup_22.x | sudo -E bash -
sudo apt install -y nodejs

# PostgreSQL 16 + PostGIS, Redis, Nginx, Supervisor, certbot
sudo apt install -y postgresql-16 postgresql-16-postgis-3 redis-server nginx supervisor \
    certbot python3-certbot-dns-cloudflare   # o el plugin DNS de tu proveedor
```

**Valkey en lugar de Redis** (licencia BSD): `sudo apt install valkey-server` en lugar de
`redis-server`. La app no cambia: `REDIS_HOST` apunta a Valkey.

Ajustes de PHP en `/etc/php/8.4/fpm/php.ini` (las fotos llegan hasta 8 MB y los Excel hasta 10 MB):

```ini
upload_max_filesize = 20M
post_max_size = 25M
memory_limit = 512M
max_execution_time = 120
```

## 4. PostgreSQL

Cada empresa tiene su propia base, que la app crea sola al dar de alta la empresa. El usuario de la
app necesita **crear bases**, y cada base nueva necesita **PostGIS** y **pgcrypto**. Esas
extensiones requieren un superusuario para instalarse, así que se instalan una vez en `template1`:
toda base nueva las hereda y las migraciones (`CREATE EXTENSION IF NOT EXISTS`) no fallan.

```bash
sudo -u postgres psql <<'SQL'
CREATE ROLE stagecargo WITH LOGIN CREATEDB PASSWORD 'CAMBIAR-por-una-clave-larga';
CREATE DATABASE central_db OWNER stagecargo;
\c template1
CREATE EXTENSION IF NOT EXISTS postgis;
CREATE EXTENSION IF NOT EXISTS pgcrypto;
\c central_db
CREATE EXTENSION IF NOT EXISTS postgis;
CREATE EXTENSION IF NOT EXISTS pgcrypto;
SQL
```

Postgres escucha solo en `localhost` por defecto: dejalo así.

## 5. Redis

En `/etc/redis/redis.conf`: `bind 127.0.0.1 ::1` (ya viene así) y una clave:

```
requirepass CAMBIAR-por-otra-clave-larga
```

`sudo systemctl restart redis-server`. La app lo usa para la cola y la caché.

## 6. La aplicación

```bash
sudo mkdir -p /var/www && sudo chown $USER:www-data /var/www
cd /var/www
git clone https://github.com/clarosgerd/courier-saas.git stagecargo
cd stagecargo

composer install --no-dev --optimize-autoloader
HUSKY=0 npm ci && npm run build      # HUSKY=0: los hooks de git son solo para desarrollo
npm ci --prefix frontend && npm run stageadmin:build && npm run stagecli:build   # apps React → public/stageadmin y public/stagecli

cp .env.example .env
php artisan key:generate
```

### `.env` de producción

Lo que cambia respecto de `.env.example` (el resto queda como está):

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://stagecargo.com          # de acá salen el dominio de la plataforma, admin.{dominio} y los subdominios de las empresas

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=central_db
DB_USERNAME=stagecargo
DB_PASSWORD=...

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true               # sin SESSION_DOMAIN: cada empresa con su propia cookie
QUEUE_CONNECTION=redis
CACHE_STORE=redis
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=...

# Reverb (notificaciones en tiempo real) detrás de Nginx: el navegador entra por 443,
# Nginx lo pasa al proceso de Reverb en el puerto interno 8080.
BROADCAST_CONNECTION=reverb
REVERB_APP_ID=...                       # valores aleatorios propios
REVERB_APP_KEY=...
REVERB_APP_SECRET=...
REVERB_HOST=stagecargo.com
REVERB_PORT=443
REVERB_SCHEME=https
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=8080

MAIL_MAILER=smtp
MAIL_HOST=...
MAIL_PORT=587
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_FROM_ADDRESS=no-responder@stagecargo.com

# Integraciones (cada una funciona en modo simulado o log hasta tener credenciales)
WHATSAPP_DRIVER=meta                    # log = no envía nada, solo registra
WHATSAPP_META_TOKEN=...
WHATSAPP_META_PHONE_NUMBER_ID=...
WHATSAPP_META_APP_SECRET=...
WHATSAPP_META_VERIFY_TOKEN=...
FACTURACION_DRIVER=erpbo                # simulado = facturas SIM-… sin valor fiscal
ERPBO_URL=https://...                   # la URL de producción que dé ERPbo (pruebas: des-compra-venta)
QR_DRIVER=sip                           # simulado = QR de prueba (no cobran)
SIP_AUTH_URL=https://sip.mc4.com.bo:8443/autenticacion/v1/
SIP_API_URL=https://sip.mc4.com.bo:8443/api/v1/
SMS_DRIVER=log
ANTHROPIC_API_KEY=                      # vacío: la importación de manifiestos solo por Excel
STAGEADMIN_EXIGIR_DISPOSITIVO=true
```

Si la plataforma también responde en otro dominio central (por ejemplo `www.stagecargo.com`),
agregalo en `TENANCY_DOMINIOS_CENTRALES=www.stagecargo.com` (separados por coma).

### Base, permisos y cachés

```bash
php artisan migrate --force                 # base central
php artisan tenants:migrate --force         # bases de las empresas (ninguna en una instalación nueva)
php artisan storage:link

sudo chown -R $USER:www-data storage bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache

php artisan config:cache && php artisan route:cache && php artisan view:cache

# Primer acceso a StageBACK (admin.stagecargo.com): muestra la contraseña una sola vez
php artisan stageback:crear-admin ops@stagecargo.com --nombre="Operaciones"
```

Las empresas se dan de alta desde StageBACK (o se aprueban desde el registro público): la app
crea la base, el subdominio y el administrador de la empresa.

## 7. Certificado SSL comodín

Con Cloudflare como DNS (para otro proveedor, su plugin `certbot-dns-*`):

```bash
sudo mkdir -p /root/.secrets && sudo chmod 700 /root/.secrets
echo "dns_cloudflare_api_token = TOKEN-con-permiso-de-editar-DNS" | sudo tee /root/.secrets/cloudflare.ini
sudo chmod 600 /root/.secrets/cloudflare.ini

sudo certbot certonly --dns-cloudflare --dns-cloudflare-credentials /root/.secrets/cloudflare.ini \
    -d stagecargo.com -d '*.stagecargo.com'
```

La renovación es automática (timer de certbot). Para que Nginx tome el certificado renovado:
`echo 'deploy-hook = systemctl reload nginx' | sudo tee -a /etc/letsencrypt/cli.ini`.

## 8. Nginx

`/etc/nginx/sites-available/stagecargo`:

```nginx
server {
    listen 80;
    server_name stagecargo.com *.stagecargo.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl http2;
    server_name stagecargo.com *.stagecargo.com;

    ssl_certificate     /etc/letsencrypt/live/stagecargo.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/stagecargo.com/privkey.pem;

    root /var/www/stagecargo/public;
    index index.php;
    charset utf-8;
    client_max_body_size 25M;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    # Reverb: WebSocket de las notificaciones en tiempo real
    location ~ ^/(app|apps)/ {
        proxy_pass http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 60s;
    }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_read_timeout 120s;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/stagecargo /etc/nginx/sites-enabled/
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
```

## 9. Procesos permanentes (Supervisor)

`/etc/supervisor/conf.d/stagecargo.conf`:

```ini
[program:stagecargo-cola]
command=php /var/www/stagecargo/artisan queue:work redis --sleep=1 --tries=3 --max-time=3600
process_name=%(program_name)s_%(process_num)02d
numprocs=2
user=www-data
autostart=true
autorestart=true
stopwaitsecs=3600
stdout_logfile=/var/www/stagecargo/storage/logs/cola.log

[program:stagecargo-reverb]
command=php /var/www/stagecargo/artisan reverb:start --host=127.0.0.1 --port=8080
user=www-data
autostart=true
autorestart=true
stdout_logfile=/var/www/stagecargo/storage/logs/reverb.log
```

```bash
sudo supervisorctl reread && sudo supervisorctl update && sudo supervisorctl status
```

La cola genera etiquetas PDF, envía los WhatsApp, emite las facturas y procesa los webhooks: si
se cae, la app sigue respondiendo pero nada de eso sale. Dos procesos alcanzan para empezar.

## 10. Tareas programadas (cron)

`sudo crontab -u www-data -e`:

```cron
* * * * * cd /var/www/stagecargo && php artisan schedule:run >> /dev/null 2>&1
```

Sin el cron no corren: los avisos del día de entrega (07:00), las excepciones de SLA (cada 15 min),
los recojos programados (05:00), el vencimiento de custodias, los reportes programados, las alertas
de flota, la limpieza de posiciones y logs y el barrido de facturas (`facturas:barrer`, cada 5 min:
reenvía las trabadas y, con el SIN fuera de línea, las retiene hasta que vuelva). Ver la lista: `php artisan schedule:list`.

## 11. Firewall

```bash
sudo ufw allow OpenSSH
sudo ufw allow 'Nginx Full'
sudo ufw enable
```

Postgres (5432), Redis (6379) y Reverb (8080) quedan solo para el propio servidor.

## 12. Respaldos

Hay que respaldar **la base central y todas las bases de las empresas** (`tenant_*`) y los archivos
subidos (`storage/app`: fotos de entrega, firmas, PDFs, fotos de observaciones).

`/usr/local/bin/respaldo-stagecargo.sh`:

```bash
#!/bin/bash
set -euo pipefail
DESTINO=/var/backups/stagecargo/$(date +%F)
mkdir -p "$DESTINO"
for BASE in $(sudo -u postgres psql -Atc "SELECT datname FROM pg_database WHERE datname = 'central_db' OR datname LIKE 'tenant_%'"); do
    sudo -u postgres pg_dump -Fc "$BASE" > "$DESTINO/$BASE.dump"
done
tar -czf "$DESTINO/storage-app.tar.gz" -C /var/www/stagecargo/storage app
find /var/backups/stagecargo -maxdepth 1 -type d -mtime +14 -exec rm -rf {} +
```

```bash
sudo chmod +x /usr/local/bin/respaldo-stagecargo.sh
echo "30 2 * * * root /usr/local/bin/respaldo-stagecargo.sh" | sudo tee /etc/cron.d/respaldo-stagecargo
```

Copiá `/var/backups/stagecargo` fuera del VPS (otro servidor o almacenamiento de objetos):
un respaldo en el mismo disco no sirve si se pierde el VPS. Restaurar una base:
`pg_restore -d tenant_x --clean tenant_x.dump`.

## 13. Actualizar a una versión nueva

Producción sigue la rama `main`: el trabajo se integra en `dev` y pasa a `main` por pull request
cuando está probado (ver `docs/guia-desarrolladores.md`, sección 5). Nunca desplegar desde `dev`.

`/var/www/stagecargo/actualizar.sh` (o el mismo paso en el CI):

```bash
#!/bin/bash
set -euo pipefail
cd /var/www/stagecargo
php artisan down --retry=30
git pull --ff-only
composer install --no-dev --optimize-autoloader
HUSKY=0 npm ci && npm run build
npm ci --prefix frontend && npm run stageadmin:build && npm run stagecli:build
php artisan migrate --force
php artisan tenants:migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart          # los workers toman el código nuevo al terminar el trabajo actual
sudo supervisorctl restart stagecargo-reverb
php artisan up
```

`tenants:migrate` recorre todas las empresas: con muchas puede tardar; correlo en una ventana
de poco uso.

## 14. Integraciones externas (después de instalar)

- **WhatsApp (Meta)**: paso a paso, con todas las plantillas, en [whatsapp.md](whatsapp.md). En resumen: en la app de Meta, el webhook apunta a
  `https://stagecargo.com/api/webhooks/meta/whatsapp` con el `WHATSAPP_META_VERIFY_TOKEN`. Aprobar en Meta
  las plantillas, entre ellas `plantilla_guia_dividida` y la del evento `GUIA_ASISTIDA`.
- **ERPbo (facturación electrónica)**: con `FACTURACION_DRIVER=erpbo` y `ERPBO_URL` apuntando a
  producción, cada empresa factura con su propio NIT. Pasos por empresa:
  1. StageADMIN → Empresa → Integraciones → Facturación: NIT, usuario y contraseña de ERPbo e
     IMEI/MAC del equipo registrado (`PUT /api/admin/empresa/integraciones/facturacion`). Quedan
     cifrados en la empresa. *Probar* pide un token, lista las sucursales del SIN y consulta si
     el SIN está en línea.
  2. StageADMIN → Códigos SIN: actividad económica, producto del SIN y unidad de medida (de los
     catálogos de ERPbo), el código de sucursal y punto de venta del SIN de cada sucursal y el
     correo de la empresa (Empresa → Datos), que va en las facturas sin correo del comprador.
     Mientras falte algo, las facturas quedan en cola con lo que falta y salen solas al guardarlo.
  3. Si el SIN autorizó talonarios de contingencia, cargarlos en Códigos SIN → Contingencia (CAFC).

  Sin credenciales la empresa no emite: las facturas esperan en cola. Antes de habilitar, pedirle a
  ERPbo que active para la cuenta de la empresa las notas de crédito-débito y la regularización
  CAFC (`api_facturar_cafc`): en su entorno de pruebas no estaban habilitadas.
  Con `FACTURACION_DRIVER=simulado` todo funciona igual, con números `SIM-…` sin valor fiscal.
- **Cobro con QR (SIP de MC4)**: con `QR_DRIVER=sip`, cada empresa carga sus credenciales de SIP
  en StageADMIN → Integraciones → Cobro con QR (`PUT /api/admin/empresa/integraciones/qr`: usuario,
  contraseña, API key de autenticación y del servicio; opcional el usuario y contraseña del aviso de
  pago que configuró en MC4). Cobra en su propia cuenta. Los avisos llegan solos a
  `https://{empresa}.stagecargo.com/api/webhooks/qr/sip/{token}` (la URL va en cada QR). Sin
  credenciales la empresa no emite QR (los envíos se crean igual, sin QR). "Probar conexión" pide un
  token a SIP. Para ambiente de pruebas de MC4, cambiar `SIP_AUTH_URL`/`SIP_API_URL`.
- **Lectura de manifiestos por foto**: `ANTHROPIC_API_KEY` para activarla; cada foto consume
  tokens de la API de Anthropic.
- **SMS**: `SMS_DRIVER=log` hasta contratar un proveedor (los SMS quedan en el log y en
  `notificacion`).

## 15. Comprobar que todo funciona

```bash
curl -I https://stagecargo.com/up                       # 200
sudo supervisorctl status                               # cola y reverb RUNNING
php artisan schedule:list                               # tareas programadas
php artisan queue:monitor redis:default                 # cola sin atascos
tail -f storage/logs/laravel.log                        # errores
```

Después: entrar a `https://admin.stagecargo.com` con el super admin, crear una empresa y entrar a
`https://{empresa}.stagecargo.com/admin` (StageADMIN) con su administrador y la contraseña temporal
del correo de alta: la app pide cambiarla en el primer ingreso. Las direcciones del panel anterior
(`/login`, `/password`, `/panel`) redirigen a `/admin`.

## 16. Errores frecuentes

| Síntoma | Causa | Solución |
| --- | --- | --- |
| Al crear una empresa: `permission denied to create extension "postgis"` | PostGIS no está en `template1` | Paso 4 |
| Al crear una empresa: `permission denied to create database` | El usuario no tiene `CREATEDB` | `ALTER ROLE stagecargo CREATEDB;` |
| La empresa nueva responde 404 | Falta el registro DNS comodín o el certificado | Pasos 2 y 7 |
| El dominio de la plataforma se trata como empresa | `APP_URL` no coincide con el dominio | Corregir `APP_URL` y `php artisan config:cache` |
| Las etiquetas o los WhatsApp no salen | La cola está caída | `sudo supervisorctl status`, ver `storage/logs/cola.log` |
| `/admin` responde "StageADMIN no está compilado" (503) | Falta el build del front | `npm ci --prefix frontend && npm run stageadmin:build` |
| `/cliente` responde "StageCLI no está compilado" (503) | Falta el build del portal del cliente | `npm ci --prefix frontend && npm run stagecli:build` |
| Subir una foto da 413 | Límite de Nginx o PHP | `client_max_body_size` y `post_max_size` (pasos 3 y 8) |
| Cambié el `.env` y no se nota | Configuración en caché | `php artisan config:cache` y `php artisan queue:restart` |
| `/docs/...` responde 403 | Normal en producción: la documentación de la API solo se abre en local | Usar `storage/openapi/*.json` y `docs/postman/` |
