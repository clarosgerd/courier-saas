# Despliegue en DigitalOcean — paso a paso

Para quien instala el servidor. Esta guía recorre la instalación completa en un Droplet de
DigitalOcean, en orden. Lo común a cualquier VPS (contenido del `.env`, Nginx, Supervisor, cron) está
en [despliegue.md](despliegue.md), y acá se indica en qué paso usarlo. Lo propio de DigitalOcean
(Droplet, DNS, firewall, certificado, respaldos en Spaces, bloqueo de SMTP) está acá.

En los ejemplos el dominio es `stagecargo.com` y el usuario del servidor es `deploy`: cambialos por
los reales. Marcá cada casilla al terminar el paso.

## 0. Antes de empezar

Tené a mano:

- [ ] Acceso a la cuenta de DigitalOcean.
- [ ] El dominio y acceso a donde se compró (para cambiar los DNS).
- [ ] Una clave SSH en tu computadora (`ssh-keygen -t ed25519` si no tenés). La pública
      (`~/.ssh/id_ed25519.pub`) se carga en DigitalOcean.
- [ ] Acceso al repositorio `clarosgerd/courier-saas` en GitHub, para agregar una *deploy key*.
- [ ] Una cuenta de correo transaccional (SendGrid, Mailgun, Postmark, Brevo…). Ver el paso 9.

## 1. El Droplet

Si el Droplet ya existe, revisá que cumpla esto. Si no, crealo así (**Create → Droplets**):

| Opción | Valor |
| --- | --- |
| Imagen | **Ubuntu 24.04 (LTS) x64** |
| Tamaño | Mínimo **4 GB RAM / 2 vCPU** (Basic, Regular o Premium). Recomendado 8 GB / 4 vCPU |
| Región | **New York (NYC1/NYC3)**: la más cercana a Bolivia con buena latencia |
| Autenticación | **SSH Key** (la tuya). No uses contraseña |
| Backups | Activalos (semanales). Son una copia del disco entero, aparte de los respaldos del paso 13 |
| Monitoring | Activalo (gráficos de CPU, RAM y disco gratis) |

Con 2 GB de RAM no alcanza: Postgres, PHP, la cola y la compilación de las apps React no entran juntos.

Para revisar uno existente, entrá por SSH y corré:

```bash
lsb_release -ds        # Ubuntu 24.04.x LTS
free -h                # RAM total
df -h /                # disco libre (60 GB o más)
```

**IP fija:** en **Networking → Reserved IPs**, asignale una IP reservada al Droplet. Si un día lo
reemplazás, la IP pasa al nuevo y no hay que tocar el DNS. Usá esa IP en el paso 3.

## 2. Acceso y usuario de trabajo

Entrá como root la primera vez:

```bash
ssh root@IP-DEL-DROPLET
```

Creá el usuario `deploy` con sudo y copiale tu clave SSH:

```bash
adduser deploy                       # pide una contraseña: guardala, la usa sudo
usermod -aG sudo,www-data deploy
rsync --archive --chown=deploy:deploy ~/.ssh /home/deploy
```

Probá en **otra terminal**, sin cerrar la de root: `ssh deploy@IP-DEL-DROPLET` y `sudo whoami`
(tiene que responder `root`). Si anda, desactivá el ingreso de root y por contraseña:

```bash
sudo sed -i 's/^#\?PermitRootLogin.*/PermitRootLogin no/; s/^#\?PasswordAuthentication.*/PasswordAuthentication no/' /etc/ssh/sshd_config
sudo systemctl restart ssh
```

Desde acá todo se hace como `deploy`.

**Zona horaria del servidor:** dejala en UTC (viene así). La app trabaja en UTC y convierte a hora de
Bolivia ella misma. Las tareas programadas ya corren en hora de La Paz
(`SCHEDULE_TIMEZONE=America/La_Paz`, valor por defecto). Comprobalo con `timedatectl` (`Time zone: Etc/UTC`).

**Swap de 2 GB** (evita que la compilación de las apps React se quede sin memoria):

```bash
sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile
sudo mkswap /swapfile && sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
```

## 3. DNS

Cada empresa entra por su subdominio (`empresa-x.stagecargo.com`), así que hace falta un registro
**comodín**. Hay dos formas. La **A** es la recomendada, porque el certificado comodín del paso 8 se
renueva solo.

**A. DNS en DigitalOcean (recomendado)**

1. **Networking → Domains → Add Domain**: `stagecargo.com`.
2. Crear dos registros **A**, los dos apuntando a la IP reservada:
   - Hostname `@`
   - Hostname `*`
3. En el sitio donde se compró el dominio, cambiar los *nameservers* a:
   `ns1.digitalocean.com`, `ns2.digitalocean.com` y `ns3.digitalocean.com`.

**B. DNS donde ya está (Cloudflare u otro)**

Crear allí los mismos dos registros A (`@` y `*`). Si es Cloudflare, en **DNS only** (nube gris): la
nube naranja corta el WebSocket de Reverb si no se configura aparte.

Comprobá desde tu computadora (puede tardar de minutos a horas en propagarse):

```bash
nslookup stagecargo.com
nslookup prueba.stagecargo.com        # cualquier subdominio tiene que dar la misma IP
```

## 4. Firewall

Dos capas: la de DigitalOcean (antes de que el tráfico llegue al Droplet) y la del propio servidor.

**Cloud Firewall** (**Networking → Firewalls → Create Firewall**), aplicado al Droplet:

| Entrada | Puerto | Origen |
| --- | --- | --- |
| SSH | 22 | Solo tu IP o la de la oficina, si es fija. Si no, *All IPv4/IPv6* |
| HTTP | 80 | All IPv4, All IPv6 |
| HTTPS | 443 | All IPv4, All IPv6 |

Las reglas de salida se dejan como vienen (todo permitido).

**En el servidor (ufw):**

```bash
sudo ufw allow OpenSSH
sudo ufw allow 'Nginx Full'    # si Nginx todavía no está instalado, repetí esta línea en el paso 10
sudo ufw enable
```

Postgres (5432), Redis (6379) y Reverb (8080) quedan solo para el propio servidor: no los abras.

## 5. Paquetes del sistema

Seguí **[despliegue.md, sección 3](despliegue.md#3-paquetes-del-sistema)** (PHP 8.4 con sus
extensiones, Composer, Node 22, PostgreSQL 16 con PostGIS, Redis, Nginx y Supervisor), con un cambio:
si el DNS está en DigitalOcean (opción A del paso 3), el plugin de certbot es el de DigitalOcean:

```bash
sudo apt install -y certbot python3-certbot-dns-digitalocean
```

Hacé también los ajustes de `php.ini` de esa misma sección (tamaño de subida y memoria). Después:

```bash
sudo systemctl restart php8.4-fpm
php -v                                  # PHP 8.4.x
psql --version && node -v && composer -V
```

## 6. Base de datos y Redis

**Postgres en el mismo Droplet.** Seguí **[despliegue.md, sección 4](despliegue.md#4-postgresql)**: rol `stagecargo` con
`CREATEDB`, base `central_db` y PostGIS y pgcrypto instalados en `template1`. Guardá la contraseña:
va en el `.env`.

> **¿Y la base administrada de DigitalOcean (Managed PostgreSQL)?** Para empezar, no. La app crea
> una base por empresa e instala PostGIS en cada una. En la base administrada no hay superusuario,
> así que no se pueden preparar las extensiones en `template1` como pide el paso 4. Conviene
> evaluarla recién cuando haya muchas empresas, probando antes el alta de una.

**Redis.** Seguí **[despliegue.md, sección 5](despliegue.md#5-redis)** (contraseña con `requirepass`).

## 7. La aplicación

### 7.1 Deploy key de GitHub

El servidor necesita leer el repositorio. Generá una clave solo para eso:

```bash
ssh-keygen -t ed25519 -C "deploy stagecargo" -f ~/.ssh/github_deploy -N ""
cat ~/.ssh/github_deploy.pub
```

En GitHub: **courier-saas → Settings → Deploy keys → Add deploy key**, pegá la clave pública y
**no** marques *Allow write access* (el servidor solo lee). Después:

```bash
cat >> ~/.ssh/config <<'EOF'
Host github.com
    IdentityFile ~/.ssh/github_deploy
    IdentitiesOnly yes
EOF
ssh -T git@github.com          # "Hi clarosgerd/courier-saas! You've successfully authenticated…"
```

### 7.2 Código, dependencias y compilación

Producción usa siempre la rama **`main`**.

```bash
sudo mkdir -p /var/www && sudo chown deploy:www-data /var/www
cd /var/www
git clone --branch main git@github.com:clarosgerd/courier-saas.git stagecargo
cd stagecargo

composer install --no-dev --optimize-autoloader
HUSKY=0 npm ci && npm run build
npm ci --prefix frontend && npm run stageadmin:build && npm run stagecli:build

cp .env.example .env
php artisan key:generate
```

### 7.3 El `.env`

Completá el `.env` con lo de **[despliegue.md, sección 6 → `.env` de producción](despliegue.md#env-de-producción)**.
Para el primer arranque conviene dejar las integraciones en modo de prueba y activarlas de a una
(paso 12):

```dotenv
FACTURACION_DRIVER=simulado
QR_DRIVER=simulado
WHATSAPP_DRIVER=log
SMS_DRIVER=log
```

El correo se configura en el paso 9. Protegé el archivo: `chmod 640 .env`.

### 7.4 Base, permisos y primer administrador

```bash
php artisan migrate --force
php artisan tenants:migrate --force
php artisan storage:link

sudo chown -R deploy:www-data storage bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache

php artisan config:cache && php artisan route:cache && php artisan view:cache

php artisan stageback:crear-admin ops@stagecargo.com --nombre="Operaciones"
```

La contraseña del super admin **se muestra una sola vez**: guardala en el gestor de contraseñas.

## 8. Certificado SSL comodín

Hace falta un certificado para `stagecargo.com` y `*.stagecargo.com`. Let's Encrypt solo da
comodines validando por DNS.

**Con el DNS en DigitalOcean (opción A):**

1. En DigitalOcean: **API → Tokens → Generate New Token**, con permiso de escritura solo sobre
   *domain* (si el panel lo permite) y un vencimiento largo.
2. En el servidor:

```bash
sudo mkdir -p /root/.secrets && sudo chmod 700 /root/.secrets
echo "dns_digitalocean_token = EL-TOKEN" | sudo tee /root/.secrets/digitalocean.ini > /dev/null
sudo chmod 600 /root/.secrets/digitalocean.ini

sudo certbot certonly --dns-digitalocean \
    --dns-digitalocean-credentials /root/.secrets/digitalocean.ini \
    --dns-digitalocean-propagation-seconds 60 \
    -d stagecargo.com -d '*.stagecargo.com'

echo 'deploy-hook = systemctl reload nginx' | sudo tee -a /etc/letsencrypt/cli.ini
sudo certbot renew --dry-run          # prueba la renovación automática
```

**Con Cloudflare (opción B):** seguí [despliegue.md, sección 7](despliegue.md#7-certificado-ssl-comodín).

Si el token vence o se borra, el certificado deja de renovarse (avisa por correo a los 20 días). Si
lo regenerás, actualizá `/root/.secrets/digitalocean.ini`.

## 9. Correo saliente (ojo con DigitalOcean)

**DigitalOcean bloquea los puertos SMTP 25, 465 y 587 en las cuentas nuevas.** Si el correo no
sale (invitaciones, contraseñas temporales, reportes), suele ser eso. Tenés dos salidas:

- **Usar el puerto 2525** del proveedor de correo, que no está bloqueado. SendGrid, Mailgun,
  Postmark y Brevo lo ofrecen.
- **Pedir el desbloqueo** a soporte de DigitalOcean (lo conceden a cuentas con historial; no es
  inmediato).

En el `.env`:

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=smtp.sendgrid.net        # el del proveedor
MAIL_PORT=2525
MAIL_USERNAME=...
MAIL_PASSWORD=...
MAIL_FROM_ADDRESS=no-responder@stagecargo.com
MAIL_FROM_NAME="StageCARGO"
```

En el proveedor, verificá el dominio de envío: agregá los registros SPF y DKIM que te indique en el
DNS (en DigitalOcean, en **Networking → Domains**). Sin eso, los correos caen en spam.

Probá el envío (después de `php artisan config:cache`):

```bash
php artisan tinker --execute="Mail::raw('Prueba', fn (\$m) => \$m->to('tu-correo@ejemplo.com')->subject('Prueba StageCARGO'));"
```

Para ver si el puerto está bloqueado: `nc -zv smtp.sendgrid.net 587` se queda colgado, mientras
`nc -zv smtp.sendgrid.net 2525` responde `succeeded`.

## 10. Nginx, procesos y tareas programadas

Seguí, en este orden:

1. **[despliegue.md, sección 8](despliegue.md#8-nginx)**: sitio de Nginx con el certificado del paso 8 y
   Reverb detrás del puerto 443.
2. **[despliegue.md, sección 9](despliegue.md#9-procesos-permanentes-supervisor)**: Supervisor con la cola (2 procesos) y Reverb.
3. **[despliegue.md, sección 10](despliegue.md#10-tareas-programadas-cron)**: el cron de Laravel para `www-data`.

Comprobá:

```bash
sudo nginx -t
sudo supervisorctl status            # stagecargo-cola_00, _01 y stagecargo-reverb en RUNNING
php artisan schedule:list
curl -I https://stagecargo.com/up    # HTTP/2 200
```

## 11. Primera prueba de punta a punta

1. Entrá a `https://admin.stagecargo.com` con el super admin del paso 7.4.
2. Creá una empresa de prueba (por ejemplo `prueba`).
3. Entrá a `https://prueba.stagecargo.com/admin` con el administrador de la empresa y la contraseña
   temporal del correo de alta. Si el correo no llegó, revisá el paso 9.
4. Creá una sucursal y una guía desde el mostrador e imprimí la etiqueta (la genera la cola).
5. Abrí `https://prueba.stagecargo.com/cliente`: tiene que cargar el portal del cliente.

Si todo anda, la empresa de prueba se puede dar de baja desde StageBACK.

## 12. Activar las integraciones (de a una)

Cada una se activa cambiando su línea del `.env` y corriendo después
`php artisan config:cache && php artisan queue:restart`. Lo que hay que configurar en cada servicio
está en **[despliegue.md, sección 14](despliegue.md#14-integraciones-externas-después-de-instalar)**.

- [ ] **Correo:** paso 9.
- [ ] **WhatsApp (Meta):** `WHATSAPP_DRIVER=meta`, el webhook y las plantillas aprobadas.
- [ ] **Facturación (ERPbo):** `FACTURACION_DRIVER=erpbo` y `ERPBO_URL` de producción. Después, por
      empresa: credenciales, códigos SIN y CAFC desde StageADMIN. Pendiente de ERPbo: que habilite
      las notas de crédito y débito y la regularización CAFC.
- [ ] **Cobro QR (SIP):** `QR_DRIVER=sip`. Después, las credenciales de cada empresa en StageADMIN.
- [ ] **Lectura de manifiestos por foto:** `ANTHROPIC_API_KEY`.
- [ ] **SMS:** sigue en `log` hasta contratar un proveedor.

## 13. Respaldos

Los *Backups* de DigitalOcean (paso 1) copian el disco entero una vez por semana. Sirven para
recuperar el servidor completo, pero no para restaurar una empresa al día de ayer. Para eso,
respaldo diario de las bases y archivos, guardado **fuera del Droplet**, en **Spaces** (el
almacenamiento de objetos de DigitalOcean).

1. **Spaces Object Storage → Create**: misma región (NYC3), nombre `stagecargo-respaldos`,
   **sin** acceso público (*Restrict File Listing*).
2. **API → Spaces Keys → Generate New Key**: guardá la *Access Key* y el *Secret*.
3. En el servidor:

```bash
sudo apt install -y rclone
sudo rclone config create spaces s3 provider DigitalOcean \
    access_key_id ACCESS-KEY secret_access_key SECRET \
    endpoint nyc3.digitaloceanspaces.com acl private
sudo rclone lsd spaces:stagecargo-respaldos      # sin error = conectado
```

4. Creá el script de respaldo de **[despliegue.md, sección 12](despliegue.md#12-respaldos)** y agregale al final
   la subida a Spaces:

```bash
rclone copy "$DESTINO" "spaces:stagecargo-respaldos/$(date +%F)"
```

5. Programalo como dice esa sección (todos los días a las 02:30 UTC, que en La Paz son las 22:30).
6. En Spaces, **Settings → Lifecycle rules**: borrar los archivos de más de 30 días.

**Probá una restauración** al menos una vez, en una base aparte:
`sudo -u postgres createdb prueba_restaurar && sudo -u postgres pg_restore -d prueba_restaurar central_db.dump`.
Un respaldo que nunca se probó restaurar no se sabe si sirve.

## 14. Actualizar a una versión nueva

Cada vez que se mergea a `main`:

```bash
ssh deploy@IP-DEL-DROPLET
cd /var/www/stagecargo
./actualizar.sh
```

El script está en **[despliegue.md, sección 13](despliegue.md#13-actualizar-a-una-versión-nueva)**: crealo una vez y hacelo
ejecutable con `chmod +x actualizar.sh`. Pone la app en mantenimiento, baja el código, compila,
migra todas las empresas y reinicia la cola y Reverb.

Antes de una actualización con migraciones grandes, sacá un *Snapshot* del Droplet
(**Droplet → Snapshots → Take Snapshot**). Si algo sale mal, se vuelve a él en minutos.

## 15. Monitoreo

- **Alertas de DigitalOcean** (**Monitoring → Create Alert Policy**): CPU por encima del 80 % durante
  10 min, memoria por encima del 85 % y disco por encima del 80 %, con aviso por correo.
- **Uptime** (**Monitoring → Uptime → Create check**) sobre `https://stagecargo.com/up`: avisa si la
  app deja de responder.
- **Logs de la app:** `tail -f /var/www/stagecargo/storage/logs/laravel.log`. Cola:
  `storage/logs/cola.log`.

## 16. Problemas propios de DigitalOcean

| Síntoma | Causa | Solución |
| --- | --- | --- |
| No llegan los correos y el log muestra timeout de conexión | DigitalOcean bloquea SMTP 25/465/587 | Puerto 2525 o pedir desbloqueo (paso 9) |
| `certbot` falla con *Error determining zone* | El dominio no está en DigitalOcean o el token no tiene permiso | Paso 3 opción A, nameservers y token (paso 8) |
| Una empresa nueva no abre y la plataforma sí | Falta el registro `*` | Paso 3 |
| No se puede entrar por SSH | El Cloud Firewall solo deja tu IP y cambió | Editar la regla de SSH en **Networking → Firewalls**, o entrar por la *Droplet Console* del panel |
| `npm run stageadmin:build` muere con `Killed` | Sin memoria | Swap (paso 2) o un Droplet más grande |
| Las notificaciones en tiempo real no llegan (Cloudflare) | El proxy de Cloudflare corta el WebSocket | Registros en *DNS only* (paso 3 B) |

Para el resto de los errores (PostGIS, permisos, builds, `.env` en caché), ver
[despliegue.md, sección 16](despliegue.md#16-errores-frecuentes).

## Resumen

- [ ] 1. Droplet Ubuntu 24.04, 4 GB o más, Backups y Monitoring, IP reservada
- [ ] 2. Usuario `deploy`, root deshabilitado, swap
- [ ] 3. DNS: `@` y `*` a la IP
- [ ] 4. Cloud Firewall y ufw
- [ ] 5. Paquetes y `php.ini`
- [ ] 6. Postgres (con PostGIS en `template1`) y Redis
- [ ] 7. Deploy key, código de `main`, builds, `.env`, migraciones, super admin
- [ ] 8. Certificado comodín con renovación probada
- [ ] 9. Correo saliente (puerto 2525) con SPF y DKIM
- [ ] 10. Nginx, Supervisor y cron
- [ ] 11. Prueba de punta a punta con una empresa
- [ ] 12. Integraciones, de a una
- [ ] 13. Respaldos diarios a Spaces y restauración probada
- [ ] 14. `actualizar.sh` listo
- [ ] 15. Alertas y chequeo de uptime
