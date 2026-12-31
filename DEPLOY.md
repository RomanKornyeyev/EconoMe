# Despliegue en producción

Guía para Ubuntu/Debian con Apache. Los ejemplos asumen el proyecto en `/var/www/EconoMe` y PHP corriendo como `www-data`, que debe tener escritura en `var/`.

- [En cada despliegue](#en-cada-despliegue)
- [Una sola vez por servidor](#una-sola-vez-por-servidor)
  - [Preparar el servidor](#preparar-el-servidor)
  - [Caché del navegador](#caché-del-navegador)
  - [Duración de la sesión](#duración-de-la-sesión)
  - [Movimientos recurrentes (cron)](#movimientos-recurrentes-cron)

## En cada despliegue

```bash
cd /var/www/EconoMe/
git pull
composer install --no-dev --optimize-autoloader
php bin/console cache:clear --env=prod
php bin/console doctrine:migrations:migrate --no-interaction --env=prod
php bin/console asset-map:compile
sudo systemctl reload apache2
```

`asset-map:compile` genera `public/assets/`, con el CSS y el JS de la app: sin compilar, la web sale sin estilos. Los nombres llevan un hash del contenido, así que la caché del navegador no da problemas.

## Una sola vez por servidor

### Preparar el servidor

1. Instala las extensiones de PHP del [README](README.md#instalación-local) y reinicia Apache o PHP-FPM.
2. Clona el proyecto y crea el `.env.local` con `APP_ENV=prod` y tus credenciales.
3. Apunta Apache a la carpeta `public/` ([guía de Symfony](https://symfony.com/doc/current/setup/web_server_configuration.html)).
4. Crea la base de datos con `php bin/console doctrine:database:create --if-not-exists` después del `composer install`, y sigue con el resto de comandos de arriba.

### Caché del navegador

Como los ficheros de `/assets/` cambian de nombre al cambiar de contenido, se pueden cachear un año. Sin esta cabecera, el navegador vuelve a preguntar por los recién desplegados en cada página, y todo tarda más en pintarse.

```bash
sudo a2enmod headers

sudo tee /etc/apache2/conf-available/econome-assets.conf > /dev/null <<'EOF'
# AssetMapper pone el hash del contenido en cada nombre: si cambia, cambia la URL
<Directory /var/www/EconoMe/public/assets>
    Header set Cache-Control "public, max-age=31536000, immutable"
</Directory>
EOF

sudo a2enconf econome-assets
sudo apache2ctl configtest && sudo systemctl reload apache2

# Comprobación: debe salir la cabecera de arriba
curl -sI "https://econome.es$(curl -s https://econome.es/auth/login | grep -oE '/assets/css/general-[^"]+' | head -1)" | grep -i cache-control
```

- Va en `conf-available` y no en el VirtualHost: así vale para HTTP y HTTPS, y certbot no lo toca al renovar.
- Solo afecta a `/assets/`. El HTML y `public/media/` (fotos de perfil, sin hash) se quedan como están.
- Para quitarla: `sudo a2disconf econome-assets && sudo systemctl reload apache2`.

### Duración de la sesión

La sesión dura 1 h sin actividad (`gc_maxlifetime: 3600` en Symfony), pero en Ubuntu eso no basta. Las sesiones las borra una tarea del sistema, `phpsessionclean.timer`, que lee el `php.ini` y no la configuración de Symfony. Con el valor por defecto (1440 s), se pierden a partir de los 24 minutos.

Se arregla creando un fichero nuevo, `99-econome.ini`, con una sola línea: `session.gc_maxlifetime = 3600`. PHP carga automáticamente todos los `.ini` de su carpeta `conf.d`, así que no hay que tocar el `php.ini`. Estos comandos lo crean:

```bash
V=8.4        # versión de PHP: ls /etc/php/
SAPI=apache2 # «apache2» con mod_php; «fpm» con PHP-FPM (apache2ctl -M | grep -E 'php_module|proxy_fcgi')

# Crea el fichero con esa línea (si ya existe, lo sobrescribe)
echo 'session.gc_maxlifetime = 3600' | sudo tee /etc/php/$V/$SAPI/conf.d/99-econome.ini

# Comprobación: lo mismo que lee phpsessionclean. Debe imprimir 3600
PHP_INI_SCAN_DIR=/etc/php/$V/$SAPI/conf.d php$V -c /etc/php/$V/$SAPI/php.ini -r 'echo ini_get("session.gc_maxlifetime"), PHP_EOL;'

# Reinicia para aplicar el cambio
sudo systemctl restart apache2   # con PHP-FPM: sudo systemctl restart php$V-fpm
```

- Al ser un fichero aparte, sobrevive a las actualizaciones del paquete. Si cambias de versión de PHP (de 8.4 a 8.5, por ejemplo), hay que crearlo otra vez: cada versión tiene su carpeta. El `99` hace que se lea el último y mande sobre los demás.
- Reiniciar no cierra las sesiones abiertas: son ficheros en disco.
- Afecta a todas las webs del servidor que usen las sesiones por defecto de PHP.

### Movimientos recurrentes (cron)

`app:generate-recurring-transactions` crea los movimientos pendientes de las recurrentes activas (nómina, alquiler, suscripciones…). Debe ejecutarse una vez al día. No duplica nada si se lanza dos veces, y recupera los días perdidos si el servidor estuvo caído.

**1. Pruébalo a mano.** Debe devolver `[OK] Se generaron N transacciones.`:

```bash
sudo -u www-data /usr/bin/php /var/www/EconoMe/bin/console app:generate-recurring-transactions --env=prod --no-interaction
```

**2. Prográmalo** a las 02:00:

```bash
sudo mkdir -p /var/log/econome && sudo chown www-data:www-data /var/log/econome

sudo crontab -u www-data -l 2>/dev/null > /tmp/cron-econome
cat >> /tmp/cron-econome <<'EOF'
MAILTO=""
0 2 * * * /usr/bin/flock -n /run/lock/econome-recurring.lock /usr/bin/php /var/www/EconoMe/bin/console app:generate-recurring-transactions --env=prod --no-interaction >> /var/log/econome/recurring.log 2>&1
EOF
sudo crontab -u www-data /tmp/cron-econome && rm /tmp/cron-econome
```

- Las rutas son absolutas porque cron no hereda el `PATH`.
- `flock` evita que se solapen dos ejecuciones.
- `MAILTO=""` silencia los correos de cron. Quítalo si quieres que te avise: el comando devuelve `1` cuando falla alguna recurrente.

**3. Comprueba que cron lo ejecuta** sin esperar a las 02:00. Ponlo cada 2 minutos, espera a que pase uno par y mira el log:

```bash
sudo crontab -u www-data -l | sed 's|^0 2 \* \* \*|*/2 * * * *|' | sudo crontab -u www-data -
tail -20 /var/log/econome/recurring.log
```

Ver `0 transacciones` es correcto: lo que se comprueba es que cron encuentra PHP y llega a la base de datos. Si el log no aparece, mira `journalctl -u cron --since "10 min ago"`.

**4. Restaura el horario** y confirma que la línea vuelve a empezar por `0 2 * * *`:

```bash
sudo crontab -u www-data -l | sed 's|^\*/2 \* \* \* \*|0 2 * * *|' | sudo crontab -u www-data -
sudo crontab -u www-data -l
```

**5. Rota el log** para que no crezca sin límite (semanal, 8 semanas):

```bash
sudo tee /etc/logrotate.d/econome > /dev/null <<'EOF'
/var/log/econome/*.log {
    weekly
    rotate 8
    compress
    missingok
    notifempty
    create 0640 www-data www-data
}
EOF
```

**Zona horaria:** cron usa la del sistema y el comando, la de PHP CLI. Comprueba que coinciden con `timedatectl` y `php -i | grep date.timezone`.
