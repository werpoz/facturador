# Despliegue en un VPS con Docker

El stack de `compose.prod.yaml`:

| Servicio | Qué hace |
|---|---|
| `app` | FrankenPHP (Caddy + PHP 8.4). Sirve la aplicación y saca el certificado HTTPS solo. |
| `db` | MySQL 8.4. No publica puertos. |
| `migrate` | Aplica las migraciones y termina. Los demás esperan a que acabe bien. |
| `queue` | Envía comprobantes a SUNAT. |
| `scheduler` | Reintenta envíos atascados y avisa cobros. |

No uses `compose.yaml` en el servidor: es el de desarrollo.

## Antes de empezar

- VPS con Docker y el plugin Compose, 2 GB de RAM como mínimo recomendado.
- Un dominio con un registro A apuntando al VPS.
- Puertos 80 y 443 abiertos (el 80 es necesario para emitir el certificado).

## Primer despliegue

```bash
git clone <tu repositorio> facturador && cd facturador
cp docker/prod/env.example docker/prod/app.env
chmod 600 docker/prod/app.env
echo "base64:$(openssl rand -base64 32)"   # valor para APP_KEY
nano docker/prod/app.env                    # dominio, claves de la base y correo

docker compose --env-file docker/prod/app.env -f compose.prod.yaml up -d --build
docker compose --env-file docker/prod/app.env -f compose.prod.yaml exec app \
    php artisan facturador:crear-admin tu@correo.com --nombre="Tu Nombre"
```

**Guarda `APP_KEY` fuera del servidor** (por ejemplo en tu gestor de contraseñas). Sin ella, los tokens del PSE guardados no se pueden leer, y el respaldo no la incluye a propósito.

`DB_PASSWORD` y `MYSQL_ROOT_PASSWORD` solo se aplican al crear la base por primera vez. Usa claves largas sin `$`.

## Si el VPS ya tiene un proxy en los puertos 80 y 443

Descomenta en `app.env` el bloque `SERVER_NAME=:80`, `HTTP_PORT`, `HTTPS_PORT` y `TRUSTED_PROXIES`, y apunta tu proxy a `127.0.0.1:8080`. El proxy tiene que reenviar el `Host` original; si no, los enlaces y los estilos salen apuntando a `127.0.0.1`. Con nginx:

```nginx
location / {
    proxy_pass http://127.0.0.1:8080;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    client_max_body_size 13m;
}
```

Sin `X-Forwarded-For`, todos los accesos quedan registrados con la IP de Docker. Si tu proxy corre en otro contenedor no llega a `127.0.0.1`: hay que conectarlo a la red del stack y apuntarlo a `app:80`.

## Actualizar

```bash
docker/prod/backup.sh
git pull
docker compose --env-file docker/prod/app.env -f compose.prod.yaml up -d --build
```

Hay unos segundos de corte mientras se recrean los contenedores.

## Respaldos

`docker/prod/backup.sh` guarda la base y los archivos (XML, CDR, logos) en `backups/<fecha>` y borra los de más de 14 días (`KEEP_DAYS`).

Programarlo todas las noches con `crontab -e`:

```
0 3 * * * cd /ruta/facturador && docker/prod/backup.sh >> backups.log 2>&1
```

**Un respaldo que vive en el mismo VPS no te salva si pierdes el VPS.** Copia la carpeta `backups/` a otro lugar (rsync, rclone o el almacenamiento de tu proveedor). Los respaldos contienen datos de tus clientes: cífralos si salen a un tercero.

## Restaurar

En un servidor nuevo, clona el repositorio, repón `app.env` con la **misma** `APP_KEY` y ejecuta:

```bash
docker compose --env-file docker/prod/app.env -f compose.prod.yaml build
docker/prod/restore.sh backups/<fecha> --yes
```

**Cuidado al volver a un respaldo viejo:** la numeración retrocede. Si después del respaldo se enviaron comprobantes a SUNAT, los próximos repetirían número. Revisa el último número emitido en cada serie antes de volver a facturar. Los envíos que estaban en cola al hacer el respaldo se vuelven a ejecutar.

Reemplaza la base actual por la del respaldo. Los archivos del respaldo se copian encima; los posteriores no se borran.

Haz una restauración de prueba cada cierto tiempo, en otra máquina.

## Revisar que todo ande

```bash
docker compose --env-file docker/prod/app.env -f compose.prod.yaml ps
docker compose --env-file docker/prod/app.env -f compose.prod.yaml logs -f app queue scheduler
curl -I https://tu-dominio/up
```

Conviene un monitor externo sobre `/up`. Esa dirección no dice si la cola está procesando: eso todavía no tiene alerta.

**Nunca ejecutes `down -v`** en producción: borra la base y los comprobantes.
