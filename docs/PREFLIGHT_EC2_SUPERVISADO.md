# Preflight EC2 supervisado con transporte cerrado

> Preflight de la plataforma AWS existente, compartida por FPM y CLI.
> Ver [instalacion vigente](INTEGRACION_AWS_SUPERVISADA.md).
> Reutilizar evidencia recibida salvo cambios que la invaliden. Transporte cerrado.

Preparado para revision; NINGUN comando de este documento se ha ejecutado en AWS.
La inspeccion de solo lectura esta autorizada al responsable. Crear recursos
sinteticos e instalar permisos/unidades necesitan autorizacion aparte; FPM requiere grupo runtime y UMask en el despliegue aprobado.
Codex no accede a AWS. No ejecutar migraciones/pruebas reconstructivas sobre la
BD de aplicacion ni convertir las sondas siguientes en una aprobacion automatica.

## Base recibida y comprobaciones reutilizadas

Ubuntu 24.04.5, systemd 255.4-1ubuntu8.19, PostgreSQL 18.7, PHP CLI/FPM 8.3.6;
extensiones necesarias/PCNTL/POSIX disponibles, cgroup v2/ext4; RAM 1.9 GiB
(~1.4 disponibles), swap 1 GiB sin consumo, disco 25 GiB libres. No reinstalar
ni repetir esas inspecciones salvo cambio efectivo o al comprobar la release final.

deploy UID/GID 1001; www-data 33; worker 999 sin login/grupos adicionales;
group runtime 988 ya creado. www-data aun necesita pertenecer a runtime y UMask=0007 efectiva;
esta instalacion sera compartida por la web y CLI. Codigo/ancestros readonly; configuracion y storage privados.
Release recibida 8d8f31f, once migraciones aplicadas. Backup cifrado anterior
con checksum y restauracion aislada aprobados; faltan copia externa y backup
actualizado previo a despliegue/migraciones. No es necesario repetir restauracion
por este incremento de herramientas; preservar la evidencia de la ya realizada.

## Inspeccion adicional de solo lectura

Ejecutar como administrador Ubuntu desde Instance Connect. No mostrar .env,
Environment de systemd, contrasenas, diarios completos ni contenido documental.
Usar APP para la release candidata protegida e inactiva, cuando exista:

```bash
APP=/var/www/stateoftheart/releases/SHA_APROBADO
readlink -f "$APP"
getent passwd deploy stateoftheart-worker
getent group stateoftheart-runtime
id stateoftheart-worker
namei -l "$APP/artisan" "$APP/vendor/autoload.php" "$APP/bootstrap/cache"
namei -l /var/www/stateoftheart/shared/.env "$APP/storage"
stat -c '%a %U %G %n' "$APP/storage/app/private"
getfacl -p "$APP/storage/app/private"
```

Comprobar UID/GID/Groups/Umask del proceso CLI efectivo en /proc/PID/status,
no solo el catalogo de usuarios; grupo 988 y umask 0007. Revisar ACLs y destinos
reales. documents sigue siendo un directorio real, sin exposicion web.

```bash
sudo -u stateoftheart-worker -g stateoftheart-runtime test -r "$APP/artisan"
sudo -u stateoftheart-worker -g stateoftheart-runtime test ! -w "$APP/artisan"
sudo -u stateoftheart-worker -g stateoftheart-runtime test ! -w "$(readlink -f "$APP")"
sudo -u stateoftheart-worker -g stateoftheart-runtime test ! -w /var/www/stateoftheart
sudo -u stateoftheart-worker -g stateoftheart-runtime test ! -w /var/www/stateoftheart/releases
sudo -u stateoftheart-worker -g stateoftheart-runtime test -r /var/www/stateoftheart/shared/.env
```

Ampliar los dos controles de escritura a app, config, bootstrap/cache, vendor,
ops, tools, unidades instaladas y todos sus ancestros/destinos reales. El codigo
y ejecutables no pueden sustituirse desde un padre escribible por el worker.
Examinar ReadOnlyPaths/ReadWritePaths efectivos, no solo POSIX en host.

```bash
sudo -u postgres psql -X -d postgres -c "select name,setting,unit,context from pg_settings where name='client_connection_check_interval'"
sudo systemd-analyze verify /etc/systemd/system/stateoftheart-document@.service /etc/systemd/system/stateoftheart-science@.service
sudo systemctl show --all stateoftheart-document@1.service stateoftheart-science@1.service \
  -p User -p Group -p UMask -p Type -p NotifyAccess -p KillMode -p SendSIGKILL \
  -p KillSignal -p FinalKillSignal -p WatchdogSignal -p WatchdogUSec \
  -p TimeoutStartUSec -p TimeoutStopUSec -p TimeoutAbortUSec -p Restart \
  -p CapabilityBoundingSet -p AmbientCapabilities -p NoNewPrivileges \
  -p ProtectSystem -p ReadOnlyPaths -p ReadWritePaths -p Delegate
```

Instancias 1 son solo consulta de plantilla, NO se arrancan ni autorizan.
Comparar con archivos versionados; capacidades explicitamente vacias requieren
--all. Nunca activar plantillas con enable. Ningun cambio PG global; 250 ms se
aplica solo a sesiones del worker/probe. Registrar versiones/FK migratorias
pendientes con file list y artisan migrate:status desde candidata con transporte
cerrado (solo consulta), sin ejecutar migrate. Mantener APP_KEY estable.

## Prerrequisitos de instalacion pendientes (autorizacion separada)

- Incorporar www-data a stateoftheart-runtime tras autorizacion, instalar el
  drop-in FPM UMask=0007 y reiniciar FPM en la ventana de mantenimiento.
  Verificar grupos y Umask de un hijo FPM efectivo. Worker dedicado sin sudo.
- Release/ancestros/config/cache readonly para worker; .env persistente 0640
  legible por runtime; no cambiar APP_KEY. Autoridad/journal con contrato root-owned.
- Storage privado compartido 0660/2770, ACL sin acceso de otros; precrear
  app/private/document-locks y file-search-locks como directorios setgid. No
  cambiar inode de locks activos ni chmod de archivos ajenos desde un worker.
- Instalar plantillas originales y drop-ins readonly, solo ledger RW; no iniciar
  workers reales. Composer --no-dev del lockfile + parche PDF, artefacto frontend del mismo SHA,
  dependencias ya requeridas y migraciones funcionales pendientes tras backup.
- Para PG sintetico, disponer de stateoftheart_testing aislada y login de prueba
  sin administracion ni privilegios sobre tablas de aplicacion. Las sondas NO
  crean tablas ni migran. No usar credenciales de aplicacion/postgres en el worker.
  PGDATABASE esta fijado y contrastado antes de ejecutar cualquier SQL de prueba.

## Sonda privada entre identidades (sin BD, HTTP ni permisos de ensayo)

Estas sondas reutilizan el adaptador y private_runtime_probe del incremento
Flysystem. Se instalan con la candidata aprobada, sin dependencias de desarrollo.
No requieren Pest, Node ni una copia de la BD de aplicacion. Ejecutar bloques
en bash con set -euo pipefail; conservar stdout en evidencia privada.

```bash
TOKEN=$(cat /proc/sys/kernel/random/uuid | tr -d '-' | cut -c1-24)
PF_ROOT=/var/www/stateoftheart/shared/storage/framework/testing/private-runtime-$TOKEN
sudo install -d -o root -g stateoftheart-runtime -m 2770 "$PF_ROOT"
web_props=(-p User=www-data -p Group=stateoftheart-runtime)
worker_props=(-p User=stateoftheart-worker -p Group=stateoftheart-runtime)
common=(-p UMask=0007 -p NoNewPrivileges=yes -p CapabilityBoundingSet= -p AmbientCapabilities=
  -p ProtectSystem=strict -p KillMode=control-group -p KillSignal=SIGKILL -p SendSIGKILL=yes
  -p ProtectControlGroups=yes -p ProtectKernelTunables=yes -p ProtectKernelModules=yes -p Delegate=no -p PrivateTmp=yes
  -p RuntimeMaxSec=15s -p TimeoutStopSec=1s -p "ReadWritePaths=$PF_ROOT" --setenv=APP_ENV=testing)
sudo systemd-run --wait --pipe --collect --service-type=exec --unit="sota-pf-web-$TOKEN" \
  "${web_props[@]}" "${common[@]}" /usr/bin/php "$APP/ops/preflight-storage.php" web "$PF_ROOT"
sudo systemd-run --wait --pipe --collect --service-type=exec --unit="sota-pf-worker-$TOKEN" \
  "${worker_props[@]}" "${common[@]}" -p "ReadOnlyPaths=$PF_ROOT/configuration.json" \
  /usr/bin/php "$APP/tests/Support/private_runtime_probe.php" "$PF_ROOT/configuration.json"
sudo systemd-run --wait --pipe --collect --service-type=exec --unit="sota-pf-verify-$TOKEN" \
  "${web_props[@]}" "${common[@]}" /usr/bin/php "$APP/ops/preflight-storage.php" verify "$PF_ROOT"
```

Exigir cero en los TRES pasos y sus evidencias por disco: lectura cruzada,
escritura propia, rechazo chmod ajeno (incluye contenido parcialmente modificado
solo en sentinel sintetico), directorio reutilizado, lock con inode conservado,
creacion exclusiva, publicacion atomica en ambos sentidos y DOCX 0660. La sonda
no acepta un put parcialmente fallido como exito. El ultimo paso se ejecuta con
el mismo UID creador web para restaurar solo la sonda negativa.

Esto prueba www-data/worker y namespace real mediante CLI; no acredita por si
solo una peticion PHP-FPM. Registrar actual_php_fpm_request=false para estas
sondas. Despues comprobar un hijo FPM efectivo (Uid/Gid/Groups/Umask en /proc),
crear proyecto y subir/leer un PDF sintetico desde la interfaz autenticada del
responsable, con transporte cerrado. Confirmar propietario/grupo/0660 de ese
archivo y lectura por worker. No marcar FPM acreditado antes de esas comprobaciones.

## Autoridad readonly y diario append-only sinteticos

Usar un directorio NUEVO /etc/stateoftheart/preflight-TOKEN root:runtime 0750,
con authority.pub/descriptor.json de texto sintetico root:runtime 0640 y
state.jsonl sintetico root:runtime 0660, chattr +a. Nada bajo el AUTH real.
Su padre /etc/stateoftheart debe ser root:root 0755; nunca colocar una autoridad
en el PF_ROOT compartido, cuyo padre permite sustitucion.

Comprobar namei/stat/getfacl/lsattr; como worker en una unidad Type=exec con
las mismas propiedades de seguridad y ReadWritePaths=solo-state.jsonl:

```bash
SYNTH_AUTH=/etc/stateoftheart/preflight-$TOKEN
sudo test ! -e "$SYNTH_AUTH"
sudo install -d -o root -g stateoftheart-runtime -m 0750 "$SYNTH_AUTH"
printf '%s\n' synthetic | sudo tee "$SYNTH_AUTH/authority.pub" >/dev/null
printf '%s\n' synthetic | sudo tee "$SYNTH_AUTH/descriptor.json" >/dev/null
printf '%s\n' synthetic | sudo tee "$SYNTH_AUTH/state.jsonl" >/dev/null
sudo chown root:stateoftheart-runtime "$SYNTH_AUTH/authority.pub" "$SYNTH_AUTH/descriptor.json" "$SYNTH_AUTH/state.jsonl"
sudo chmod 0640 "$SYNTH_AUTH/authority.pub" "$SYNTH_AUTH/descriptor.json"
sudo chmod 0660 "$SYNTH_AUTH/state.jsonl"
sudo chattr +a "$SYNTH_AUTH/state.jsonl"
sudo systemd-run --wait --pipe --collect --service-type=exec --unit="sota-pf-ledger-$TOKEN" \
  "${worker_props[@]}" -p UMask=0007 -p NoNewPrivileges=yes -p CapabilityBoundingSet= -p AmbientCapabilities= \
  -p ProtectSystem=strict -p "ReadWritePaths=$SYNTH_AUTH/state.jsonl" -p RuntimeMaxSec=15s \
  /usr/bin/php -r '$r=$argv[1]; if (!is_readable("$r/authority.pub") || is_writable("$r/authority.pub") || is_writable("$r/descriptor.json") || is_writable($r)) exit(1); if (@fopen("$r/state.jsonl","wb") !== false) exit(2); $h=fopen("$r/state.jsonl","ab"); if ($h===false || fwrite($h,"synthetic-append\n")!==17 || !fflush($h) || !fsync($h)) exit(3); fclose($h);' "$SYNTH_AUTH"
sudo lsattr "$SYNTH_AUTH/state.jsonl"
```

Ninguna linea constituye un permiso. No escribir marcadores al ledger real.
Comprobar ademas que worker no puede alterar ejecutables, authority/descriptor
ni su padre en host y namespace; capacidades /proc en cero, NoNewPrivs=1.

## Contencion y desaparicion de backend antes de desbloquear

ops/preflight-process.php es una sonda de SO/PG, no un worker Laravel alternativo.
Usa SOLO stateoftheart_testing, sesiones 250 ms, advisory lock sintetico,
descendiente y nieto con sesion separada. No carga Laravel, .env, jobs o HTTP.
Acredita integracion nativa del systemd 255/PG18 instalados; no sustituye el
protocolo por reserva/job ni recuperacion/recibos, que requieren CI aprobado.

Preparar fuera del repositorio un EnvironmentFile root:root 0600 con APP_ENV=testing,
PGHOST=127.0.0.1, PGPORT=5432, PGDATABASE=stateoftheart_testing, PGUSER=login_prueba
y PGPASSWORD de ESE login aislado. No copiar shared/.env ni usar login administrador.
No imprimir el archivo. Para cada plazo 90 y 150, usar TOKEN y PF nuevos:

```bash
SECONDS_LIMIT=90
TOKEN=$(cat /proc/sys/kernel/random/uuid | tr -d '-' | cut -c1-24)
PF=/var/lib/stateoftheart-preflight/$TOKEN
PF_ENV=/etc/stateoftheart/preflight-pg.env
sudo install -d -o root -g root -m 0755 /var/lib/stateoftheart-preflight
sudo install -d -o root -g stateoftheart-runtime -m 2770 "$PF"
HOLDER=sota-pf-holder-$TOKEN.service
WAITER=sota-pf-waiter-$TOKEN.service
pg_props=(-p User=stateoftheart-worker -p Group=stateoftheart-runtime -p UMask=0007
  -p NoNewPrivileges=yes -p CapabilityBoundingSet= -p AmbientCapabilities= -p ProtectSystem=strict
  -p KillMode=control-group -p KillSignal=SIGKILL -p FinalKillSignal=SIGKILL -p SendSIGKILL=yes
  -p ProtectControlGroups=yes -p ProtectKernelTunables=yes -p ProtectKernelModules=yes -p Delegate=no -p PrivateTmp=yes
  -p TimeoutStopSec=1s -p TimeoutAbortSec=1s -p Restart=no -p "ReadWritePaths=$PF" -p "EnvironmentFile=$PF_ENV")
sudo systemd-run --service-type=exec --unit="$HOLDER" "${pg_props[@]}" -p RuntimeMaxSec=300s \
  /usr/bin/php "$APP/ops/preflight-process.php" hold "$PF" "$SECONDS_LIMIT"
```

Esperar holder.json (maximo 5 s, si falta detener/investigar). No se libera este
holder hasta DESPUES de obtener resultado de muerte/backend. Continuar:

```bash
sudo systemd-run --service-type=notify --unit="$WAITER" "${pg_props[@]}" \
  -p NotifyAccess=main -p WatchdogSec="${SECONDS_LIMIT}s" -p WatchdogSignal=SIGKILL \
  -p TimeoutStartSec=20s -p RuntimeMaxSec=180s \
  /usr/bin/php "$APP/ops/preflight-process.php" wait "$PF" "$SECONDS_LIMIT"
sudo systemd-run --wait --pipe --collect --service-type=exec --unit="sota-pf-waiting-$TOKEN" \
  "${pg_props[@]}" -p RuntimeMaxSec=10s \
  /usr/bin/php "$APP/ops/preflight-process.php" waiting "$PF" "$SECONDS_LIMIT"
sudo systemctl show --all "$WAITER" -p MainPID -p InvocationID -p ControlGroup -p CapabilityBoundingSet -p AmbientCapabilities -p NoNewPrivileges
```

Guardar PID/cgroup/InvocationID. Inspeccionar /proc/PID/status con CapInh/Bnd/Eff/
Prm/Amb=0 y NoNewPrivs=1. waiting debe demostrar backend esperando Lock y dos
descendientes. Si no, detener/investigar sin declarar conformidad.

```bash
timeout "$((SECONDS_LIMIT+5))" bash -c 'while systemctl is-active --quiet "$1"; do sleep 0.25; done' _ "$WAITER"
sudo systemctl show --all "$WAITER" -p Result -p ExecMainStatus -p MainPID -p ControlGroup -p InvocationID
sudo systemd-run --wait --pipe --collect --service-type=exec --unit="sota-pf-dead-$TOKEN" \
  "${pg_props[@]}" -p RuntimeMaxSec=10s \
  /usr/bin/php "$APP/ops/preflight-process.php" dead "$PF" "$SECONDS_LIMIT"
```

Exigir Result=watchdog, ExecMainStatus=9, MainPID=0 y cgroup.procs vacio (o cgroup
ya eliminado). dead exige backend ausente SIN liberar holder, ningun PID
principal/descendiente superviviente y tiempo real desde el marcador entre
90..95 s o 150..155 s. RuntimeMax=180 solo es contencion de emergencia: resultado
timeout o runtime-limit NO aprueba. El chequeo dead no admite aumentar margen.
Registrar stdout, propiedades y tiempos; entonces parar HOLDER y verificar
backend de holder ausente. Repetir con SECONDS_LIMIT=150 y nuevo TOKEN/PF.

Si falla cualquier paso, conservar evidencia sintetica y SOLO despues detener
ambas unidades para liberar recursos. No usar la parada del holder como cura
ni repetir hasta verde sin diagnostico. La siguiente ejecucion no comparte PF.
No eliminar recursos por comodin; revisar prefijos/rutas reales y conservar
hashes/evidencia antes de limpiar exclusivamente estos directorios sinteticos.

## Criterio de salida y limites

La evidencia EC2 incluye SHA real de candidata, versiones, identidades FPM/CLI
activas, permisos/ACL/inodes, ledger sintetico append-only, unidades/cgroups,
plazos y backend desaparecido antes del desbloqueo. Reutiliza CI para ciclo
Laravel, locks adversariales, redelivery, generaciones y recibos; cualquier
incompatibilidad real EC2 bloquea habilitacion. Las sondas preparadas hoy NO
son evidencia ejecutada ni aprobacion Linux. No comprueban cancelacion remota.

La release final debe conservar las configuraciones acreditadas. Pin/constante
Linux/opt-in requieren revision posterior; preflight no necesita abrirlos.
Backup actualizado, custodia externa, migraciones pendientes, consentimiento,
proyecto/cuotas y tamanos reales siguen siendo decisiones del responsable.
