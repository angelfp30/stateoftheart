# Preflight EC2 supervisado con transporte cerrado

> Preflight de la plataforma AWS existente, compartida por FPM y CLI.
> Ver [instalacion vigente](INTEGRACION_AWS_SUPERVISADA.md).
> Reutilizar evidencia recibida salvo cambios que la invaliden. Transporte cerrado.

Actualizacion recibida el 30 de noviembre de 2026: el responsable ejecuto y
aprobo en EC2 contencion/PG 90 y 150 s y autoridad/diario append-only bajo
systemd. La sonda corregida 08b2345308e84aaca02363f4 aprobo web/worker/verify
en los tres discos, incluido DOCX 0660 y controles negativos. Grupo 988 y
UMask=0007 comprobados en un hijo FPM real. Falta comprobar nuevas cargas con
la release final: la publica anterior aun crea 0600/2700.
[Habilitacion vigente](HABILITACION_GEMINI_SUPERVISADA.md): reutilizar estas
evidencias; entrega de credencial systemd y prueba FPM final siguen pendientes.
Codex no ejecuta AWS.
Instalaciones o repeticiones adicionales requieren autorizacion operativa aparte.
Codex no accede a AWS. No ejecutar migraciones/pruebas reconstructivas sobre la
BD de aplicacion ni convertir las sondas siguientes en una aprobacion automatica.

## Base recibida y comprobaciones reutilizadas

Ubuntu 24.04.5, systemd 255.4-1ubuntu8.19, PostgreSQL 18.7, PHP CLI/FPM 8.3.6;
extensiones necesarias/PCNTL/POSIX disponibles, cgroup v2/ext4; RAM 1.9 GiB
(~1.4 disponibles), swap 1 GiB sin consumo, disco 25 GiB libres. No reinstalar
ni repetir esas inspecciones salvo cambio efectivo o al comprobar la release final.

deploy UID/GID 1001; www-data 33; worker 999 sin login/grupos adicionales;
group runtime 988 creado y www-data incorporado como grupo suplementario;
FPM activo con UMask=0007 configurada. Runtime/locks ajustados a 2770/0660;
worker lee .env pero no escribe codigo/config/vendor/bootstrap/cache.
Comprobar identidades efectivas durante la sonda; no repetir instalaciones ya realizadas.
Release publica 8d8f31f, once migraciones; candidata 26aceb5 con Composer,
parche PDF y requisitos aprobados, cinco migraciones pendientes. CI funcional
26aceb5 y Linux completo aprobados segun responsable. Backup actualizado AES256
verificado y custodiado externamente en Windows, mas restauracion aislada previa;
no repetir esos pasos sin un cambio que invalide la evidencia. Login y descarga
historica aprobados despues del mantenimiento.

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

## Instalacion y comprobaciones restantes

- Grupo/UMask/permisos/lectura .env ya preparados segun responsable; verificar
  efectos durante sondas. No sustituir sus comprobaciones por chmod masivo.
- Codigo, vendor, bootstrap/cache y ancestros readonly para worker, unidades y
  autoridad protegidas; .env legible sin escritura. No cambiar APP_KEY.
- Conservar inodes de locks/diarios, grupo heredado y documents como directorio
  real. Public sigue sin cambios. Solo rutas sinteticas nuevas en este preflight.
- No iniciar workers reales. Para pruebas con PG, usar solo stateoftheart_testing
  y login sintetico sin privilegios sobre aplicacion; ya acreditadas ambas
  contenciones, no repetirlas por corregir esta sonda de almacenamiento.
- Cinco migraciones siguen pendientes y no se ejecutan aqui. La sonda de discos
  no carga kernel ni dotenv, no conecta BD, no necesita dev-dependencies o Node.

## Sonda privada entre identidades (sin BD, HTTP ni permisos de ensayo)

La correccion del 30/11/2026 mantiene el procedimiento siguiente, con un TOKEN
NUEVO. Conservar los dos directorios fallidos para evidencia; no reutilizarlos,
no borrarlos por comodin ni interpretar su existencia como error de permisos.
La comprobacion ahora recorre TODOS los destinos antes de construir adaptadores.
Incluye descriptor, archivos, symlinks y raices faltantes; verify no crea entradas.
Worker exige los tres discos y sus entradas antes de escribir. Los rechazos de
chmod ajeno, escritura parcial, locks e identidades permanecen exigidos.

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
incompatibilidad real EC2 bloquea habilitacion. La preparacion de scripts NO
es evidencia ejecutada: usar solo resultados reportados por el responsable;
90/150 s y diario ya acreditados, discos aun pendientes. No se acredita cancelacion remota.

La release final debe conservar las configuraciones acreditadas. Pin/constante
Linux/opt-in requieren revision posterior; preflight no necesita abrirlos.
Backup actualizado y custodia externa recibidos como completos. Migraciones,
consentimiento, proyecto/cuotas y tamanos reales siguen pendientes de autorizacion.

## Causa acreditada y regresion focalizada

Lockfile: laravel/framework v13.40.0, league/flysystem 3.36.0 y
league/flysystem-local 3.35.3. FilesystemManager::createLocalDriver construye
LocalFilesystemAdapter con lazy_root_creation=false por defecto; su constructor
llama ensureRootDirectoryExists. La sonda anterior creaba documents y luego
rechazaba su propia creacion como synthetic_output_exists. No era un defecto
de permisos de EC2. Ahora rechaza cualquier destino preexistente ANTES de
inicializar el primero, incluido si solo existe el ultimo disco o el descriptor.

La revision encontro que verify podia crear discos ausentes y que el probe
worker aceptaba un descriptor vacio/incompleto como exito; ambas condiciones
se rechazan antes de adaptar/escribir. Se verifican entradas canonicas sin
symlinks, salidas worker nuevas y DOCX privado. FilesystemManager recibe
Application para su contrato de tipos; se construye solo para paths (registra
servicios base del framework), sin kernel ni bootstrap dotenv/BD de aplicacion.
El nuevo diagnostico web/verify imprime solo tokens fijos, nunca paths o entorno.

Unit portable: adaptadores reales demuestran creacion anticipada; subprocess
prueba escritura/lectura de los tres discos y DOCX con paquetes marcados
produccion, sin app bootstrap, Dotenv cargado ni binding de BD/HTTP. Eso prueba
el camino offline/dependencias; no equivale a ejecutar localmente una instalacion
Composer --no-dev ni a conformidad nativa. Los dos scripts standalone solo usan
autoload/configuracion estatica y clases de packages de produccion/App, no
Tests ni Pest. Composer --no-dev no elimina los scripts versionados bajo tests/Support;
deben conservarse para la sonda. No ejecutar Pest en la BD de aplicacion EC2.

Regresiones preparadas para Ubuntu: entrada nueva, rechazo de reutilizacion sin
cambiar hashes/inodes; destinos parciales, descriptor incompleto y verify sin
entradas; ciclo REAL web -> worker UID distinto -> verify bajo systemd. Windows
no permite ejecutar esos casos; no se presentan como acreditados. Con el runner
Ubuntu ya preparado por el workflow, seleccion exacta (no iniciar full manual):

```bash
php vendor/bin/pest tests/Unit/StoragePreflightTest.php
php vendor/bin/pest tests/OperationalLinux/WorkerInitializationTest.php --filter='isolated EC2 storage scripts'
```

La primera seleccion es parte del CI funcional futuro; la segunda ya queda
incluida en boundary/full existentes. No se crean scopes ni se alteran triggers.
Este cambio de tests/Support coincide con el filtro push de Linux: el futuro
push autorizado puede disparar full automaticamente; evitar un full manual
adicional. No hemos ejecutado CI desde Codex. Para EC2 con Composer --no-dev,
repetir SOLO el bloque standalone web/worker/verify corregido, con nueva raiz,
tras autorizacion del responsable; no repetir contencion PG/90/150 sin causa.

## Compatibilidad temporal de la release publica

8d8f31f no incluye el mapa privado 0660/0770 del candidato. documents utiliza
visibility=private con los valores por defecto Flysystem: archivo 0600 y
directorio 0700 (con setgid heredado puede verse 2700). local tampoco declara
visibility/permissions: una escritura nueva puede quedar 0660 por UMask, pero
sus directorios privados siguen 0700 y no garantizan acceso de worker.
UMask=0007 y grupo suplementario no agregan permisos que el adaptador retira
con chmod privado. La descarga de un PDF historico no prueba una carga nueva.

No incorporar el corpus autentico mediante la web antigua ni ejecutar worker
contra sus documentos nuevos antes de activar el SHA final con configuracion
acreditada. Mantener acceso de consulta/historicos; evitar modificaciones del
corpus congelado. Tras activar candidata final, probar upload/lectura nuevos
como www-data y worker. Si hubo cargas durante esta ventana, inventariar SOLO
sus rutas e IDs y aprobar reparacion especifica conservando inodes/datos; no
chmod recursivo ni cambio preventivo de configuracion de current. Locks
precreados 2770 y nuevos fopen c+b bajo UMask=0007 conservan 0660; no se cambia
su inode. Toda reparacion/activacion AWS requiere autorizacion independiente.

Validacion local de esta correccion: Windows, ocho pruebas/40 aserciones
aprobadas. PHPStan nivel 7 de ambas sondas: cero errores; sintaxis PHP/Pint,
Markdown, enlaces y diff aprobados al cierre. No se ejecuto CI ni una sonda EC2.
La regresion entre UID distintos y los rechazos nativos preparados siguen
pendientes de Ubuntu; las pruebas portables no los sustituyen.
