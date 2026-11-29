# Vida Sana Monitor

La página `/panel/monitor.php` y el endpoint `/panel/monitor-metricas.php` requieren una sesión administrativa vigente. El único origen de las métricas de PHP es `/var/lib/vida-sana-monitor/metricas.json`. La sesión se valida con el mecanismo habitual de la aplicación, que depende de MariaDB.

## Instalación propuesta en Fedora

Después de publicar el código web por el procedimiento habitual, ejecutar desde `/var/www/clinica`. Los comandos son para una primera instalación. En una reinstalación, comprobar primero las cuentas, grupos y reglas ya existentes.

```bash
command -v bash jq dig timeout systemctl ping semanage
sudo groupadd --system vida-sana-metricas
sudo groupadd --system vida-sana-respaldo
sudo useradd --system --no-create-home --shell /sbin/nologin \
    --gid vida-sana-metricas vida-sana-monitor
sudo usermod -aG vida-sana-metricas apache
sudo install -d -o vida-sana-monitor -g vida-sana-metricas -m 2710 /var/lib/vida-sana-monitor
sudo install -d -o root -g vida-sana-respaldo -m 2710 /var/lib/vida-sana-respaldo
sudo install -d -o root -g root -m 0755 /usr/local/libexec/vida-sana-monitor
sudo install -o root -g root -m 0755 infra/monitor/recolectar.sh \
    /usr/local/libexec/vida-sana-monitor/recolectar.sh
sudo install -o root -g root -m 0644 \
    infra/monitor/vida-sana-monitor.service infra/monitor/vida-sana-monitor.timer /etc/systemd/system/
sudo semanage fcontext -a -t httpd_sys_content_t '/var/lib/vida-sana-monitor(/.*)?'
sudo restorecon -Rv /var/lib/vida-sana-monitor /var/lib/vida-sana-respaldo \
    /usr/local/libexec/vida-sana-monitor \
    /etc/systemd/system/vida-sana-monitor.service /etc/systemd/system/vida-sana-monitor.timer
sudo systemd-analyze verify /etc/systemd/system/vida-sana-monitor.{service,timer}
sudo systemctl daemon-reload
sudo systemctl start vida-sana-monitor.service
sudo systemctl enable --now vida-sana-monitor.timer
sudo systemctl restart php-fpm
```

En `config/config.php`, con depuración desactivada, añade `'monitor_archivo' => '/var/lib/vida-sana-monitor/metricas.json',`. La ruta es fija y la opción activa la lectura solo en Linux. En XAMPP deja la opción vacía o ausente. El informe se mantiene fuera de cualquier DocumentRoot, Alias o enlace público.

La cuenta recolectora posee el directorio de métricas. Los temporales se crean con modo privado y heredan el grupo y, según la política SELinux efectiva, el tipo del directorio. El recolector comprueba que jq haya creado un documento completo antes de aplicar modo `0640` y renombrarlo en el mismo directorio. El grupo de PHP-FPM puede atravesar el directorio y leer el archivo por su nombre. Verifica la pertenencia en los **procesos del pool**, además de revisar el contexto y los permisos de la muestra **tras dos reemplazos**. Aplica la regla persistente antes de encender el timer. Si SELinux bloquea la lectura o la generación, revisa el AVC y resuelve el permiso específico antes de habilitar el módulo.

Referencias para la instalación. [Etiquetas persistentes de SELinux](https://docs.redhat.com/en/documentation/red_hat_enterprise_linux/6/html/security-enhanced_linux/sect-security-enhanced_linux-selinux_contexts_labeling_files-persistent_changes_semanage_fcontext) · [Temporizadores de systemd](https://www.freedesktop.org/software/systemd/man/latest/systemd.timer.html)

El recolector tiene un presupuesto de 13 segundos por ejecución, sin permisos para elevar privilegios. Consulta las 12 unidades en una sola llamada a systemd con límite de 2 segundos. El sello de tiempo corresponde al inicio de la recolección. ICMP requiere `ping` y permiso para usar sockets ICMP sin capacidades, según el rango efectivo `net.ipv4.ping_group_range`. Un fallo de permisos aparece como error de comprobación. DNS y TCP conservan sus resultados por separado. El monitor usa conexiones salientes a la dirección confirmada y no necesita puertos entrantes adicionales.

## Evidencia del respaldo

El monitor lee, como fuente de evidencia, solo `/var/lib/vida-sana-respaldo/ultimo-exito.json`. Debe ser un archivo regular `root:vida-sana-respaldo` con modo `0640` y hasta 1024 bytes. Su esquema es versión entera `1`, estado `exitoso` y `completado_en` con los segundos Unix de la finalización. La cuenta recolectora tiene acceso de solo lectura a este directorio mediante un grupo suplementario. Un marcador ausente, inválido o con fecha futura aparece como **No disponible**.

### Preparar los permisos en Fedora

Confirmar con `systemctl cat respaldo-clinica.service respaldo-clinica.timer` que el servicio ejecuta `/usr/local/bin/respaldo-clinica.sh` como root y que puede escribir en `/var/lib/vida-sana-respaldo`. Si la unidad usa `ProtectSystem=strict`, incluir esa ruta en `ReadWritePaths=` de un *drop-in* específico del servicio y ejecutar `systemctl daemon-reload` tras guardarlo. Conservar la programación del timer y las demás restricciones de la unidad.

Usar el grupo dedicado creado durante la instalación del monitor. Mantener los permisos originales de `/root/backups`. El recolector obtiene únicamente el timestamp del directorio de evidencia.

```bash
getent group vida-sana-respaldo
sudo install -d -o root -g vida-sana-respaldo -m 2710 /var/lib/vida-sana-respaldo
sudo restorecon -Rv /var/lib/vida-sana-respaldo
sudo matchpathcon -V /var/lib/vida-sana-respaldo
```

El directorio de evidencia usa el contexto persistente que asigna la política local a esa ruta. Reservar la regla `httpd_sys_content_t` para el directorio de métricas. Después de publicar el primer marcador, verificar su contexto con `matchpathcon -V` y comprobar la lectura con la unidad real del recolector. Si hay una denegación con SELinux en Enforcing, revisar el AVC de las dos unidades y aplicar únicamente el permiso específico que requiera la política local.

### Editar el script existente

Durante una ventana sin ejecuciones de respaldo, guardar una copia privada del script original, conservando sus permisos y propietario. Mantener `set -eo pipefail`, `umask 077`, el destino, el volcado, ambos `tar`, la retención y el mensaje del journal. Evitar dos ejecuciones reales en el mismo minuto, porque los nombres existentes coincidirían.

Insertar este bloque **inmediatamente después del segundo `tar` y antes de `find`**. La tubería del SQL propaga errores de descompresión mediante `pipefail` y comprueba que el volcado descomprimido tenga contenido. Para configuración y áreas se comprueban el flujo gzip y la estructura tar, con al menos una entrada por archivo. Solo se cuenta la salida de `tar`, sin imprimir nombres de archivos.

```bash
bytes_sql=$(gzip -cd -- "$DEST/bd_clinica_$F.sql.gz" | wc -c)
if (( bytes_sql == 0 )); then
    printf '%s\n' 'El volcado SQL está vacío' >&2
    exit 1
fi
for archivo in "$DEST/config_$F.tar.gz" "$DEST/areas_$F.tar.gz"; do
    gzip -t -- "$archivo"
    bytes_lista=$(tar -tzf "$archivo" | wc -c)
    if (( bytes_lista == 0 )); then
        printf '%s\n' 'Un archivo tar de respaldo no contiene entradas' >&2
        exit 1
    fi
done
```

Insertar el bloque siguiente **después de la línea final `logger -t respaldo-clinica "Respaldo $F completado"`**, fuera de cualquier condición. Las verificaciones, la retención y el registro habitual deben completar con éxito antes de generar la evidencia.

```bash
(
    evidencia=/var/lib/vida-sana-respaldo
    temporal=$(mktemp -- "$evidencia/.ultimo-exito.XXXXXXXX") || exit 1
    trap 'rm -f -- "$temporal"' EXIT
    fecha=$(date +%s) || exit 1
    jq -nce --argjson fecha "$fecha" \
        '{version: 1, estado: "exitoso", completado_en: $fecha}' > "$temporal" || exit 1
    chown root:vida-sana-respaldo "$temporal" || exit 1
    chmod 0640 "$temporal" || exit 1
    mv -fT -- "$temporal" "$evidencia/ultimo-exito.json"
) || {
    echo 'No se pudo publicar la evidencia del respaldo' >&2
    exit 1
}
```

El reemplazo ocurre dentro del mismo directorio. Un fallo del respaldo, de sus verificaciones o de publicación deja vigente el marcador anterior. Si la publicación falla después del respaldo, el servicio registra el error y sale con estado distinto de cero, aunque los artefactos ya se hayan generado. El monitor muestra el último éxito instrumentado. El journal de `respaldo-clinica.service` permite revisar el resultado de intentos posteriores.

### Validar la integración y revertirla

1. Antes de la primera ejecución, comprobar la sintaxis con `sudo bash -n /usr/local/bin/respaldo-clinica.sh`. Probar los casos de fallo con una copia aislada, un destino temporal, archivos sintéticos y un marcador previo. Una ejecución exitosa debe publicar los tres campos esperados. Un volcado vacío, un gzip truncado, un tar inválido o un fallo de publicación deben causar salida distinta de cero y conservar el marcador previo byte por byte.
2. Tras la primera ejecución programada con la integración, confirmar en el journal que la unidad terminó correctamente. Verificar el marcador y su contexto sin imprimir el contenido de los archivos de respaldo.

   ```bash
   sudo journalctl -u respaldo-clinica.service -n 30 --no-pager
   sudo stat -c '%A %U:%G %C %s %n' /var/lib/vida-sana-respaldo/ultimo-exito.json
   sudo matchpathcon -V /var/lib/vida-sana-respaldo/ultimo-exito.json
   sudo jq -e --argjson ahora "$(date +%s)" '
       .version == 1 and .estado == "exitoso" and
       (.completado_en | type == "number" and floor == . and . > 0 and . <= $ahora)
   ' /var/lib/vida-sana-respaldo/ultimo-exito.json
   sudo -u apache test ! -r /var/lib/vida-sana-respaldo/ultimo-exito.json
   ```

3. Confirmar en la siguiente muestra que `respaldo` coincide con `completado_en` y que el panel muestra esa fecha en hora de Perú. Las verificaciones comprueban la integridad del transporte y de los contenedores. La restauración funcional de MariaDB y de los archivos requiere una prueba aparte en un entorno autorizado.
4. Para revertir, esperar a que termine cualquier respaldo en curso, restaurar la copia del script original y validar su sintaxis. Si se creó un *drop-in* para la evidencia, retirar solo ese archivo y ejecutar `systemctl daemon-reload`. Archivar el marcador fuera de la ruta consumida para que la siguiente muestra muestre **No disponible**. Conservar el timer, la retención y los artefactos de `/root/backups`.

## Verificación

```bash
systemctl list-timers vida-sana-monitor.timer respaldo-clinica.timer
sudo journalctl -u vida-sana-monitor.service -n 30 --no-pager
sudo stat -c '%A %U:%G %C %n' /var/lib/vida-sana-monitor/metricas.json
sudo -u apache test -r /var/lib/vida-sana-monitor/metricas.json
sudo -u apache test ! -w /var/lib/vida-sana-monitor/metricas.json
sudo -u apache test ! -w /var/lib/vida-sana-monitor
sudo jq -e '.version == 1 and (.servicios | length == 12)' /var/lib/vida-sana-monitor/metricas.json
```

- Abrir el panel por HTTPS como administrador y confirmar que la muestra avance cada 15 segundos aproximadamente. Comparar CPU con los deltas de `/proc/stat` del mismo intervalo, RAM con `MemAvailable`, almacenamiento con `df -B1 /` y duración con `/proc/uptime`. CPU excluye del uso el tiempo ocioso y el de espera de E/S. El almacenamiento representa el sistema de archivos raíz.
- Comparar servicios y temporizadores con `systemctl show`. Verificar ICMP, el registro SRV y los puertos TCP 53, 88 y 389 hacia Windows Server. Comprobar que la autenticación de AD figure como **No comprobada**.
- Probar los accesos con cada rol y sin sesión. Confirmar los códigos 401/403 del endpoint, la redirección o el 403 de la vista, y el rechazo de acceso directo al archivo en todos los VirtualHost. Revisar que el navegador no registre violaciones de la CSP.
- En una ventana de pruebas autorizada, detener solo el timer del monitor y confirmar el aviso de antigüedad al superar 45 segundos. Reactivarlo y comprobar la recuperación. Validar claro, oscuro, teclado y pantalla estrecha.
- Validar SELinux en Enforcing y revisar AVC con `sudo ausearch -m AVC -ts recent` si hay errores. Una prueba Unix como `sudo -u apache test -r` complementa la lectura real por PHP-FPM.

## Reversión

Quitar la opción local `monitor_archivo` para desactivar la lectura. Detener y deshabilitar `vida-sana-monitor.timer` y detener `vida-sana-monitor.service`. Si la retirada es definitiva, archivar las unidades, el ejecutable y la última muestra según el procedimiento del servidor. Quitar el etiquetado local específico con `semanage fcontext -d '/var/lib/vida-sana-monitor(/.*)?'` cuando se retire ese directorio. Retirar de `apache` únicamente el grupo dedicado al monitor y reiniciar PHP-FPM. Aplicar `systemctl daemon-reload` tras retirar las unidades. Conservar la configuración, los trabajos y los artefactos del respaldo.
