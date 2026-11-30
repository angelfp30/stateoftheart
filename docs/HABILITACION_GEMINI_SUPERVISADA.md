# Habilitacion final del ensayo supervisado

Incremento local del 30/11/2026 sobre main 26aceb5324881e3003e48bc833fb2c5a6a8f38ce.
Arquitectura aprobada y publicada como7e3bc155. Delta ACL/reserva local para
revision conjunta, SIN staging/commit/push. No autoriza trafico, permisos ni AWS.
Reutiliza la misma BD, APP_KEY, storage, plataforma y dos workers existentes.

## Evidencia y significado de las barreras

El responsable acredita CI funcional y Linux completos de 26aceb5; boundary
15/15, blocked 3/3 y scientific 5/5 anteriores. En EC2: preflights nativos
90/150 s con procesos y backend PG desaparecidos antes de liberar el observador;
autoridad sintetica y diario append-only; sonda 08b2345308e84aaca02363f4 en
web/worker/verify, tres discos y DOCX 0660. FPM real: grupo suplementario 988 y
UMask0007. Backup actualizado AES256 verificado y custodiado externamente.
Estas son evidencias recibidas del responsable, no ejecuciones de Codex.

LINUX_OPERATIONALLY_APPROVED pasa a true por esa conformidad del mecanismo y
host. No certifica el proveedor, un permiso ni la release final bajo FPM. Esa
ultima comprobacion queda pendiente y se exige mediante fpm_verified_release
igual al SHA real de releases/SHA en el opt-in root-owned. No escribir ese SHA
como aprobado hasta probar la nueva carga desde un hijo FPM de la release final.
La release publica 8d8f31f todavia crea PDF 0600/directorios2700; sus nuevas cargas
no son evidencia de interoperabilidad con el worker. No chmod masivo de historicos.

WatchdogUSec=infinity en instancia nunca arrancada no acredita ejecucion. En
[systemd 255](https://github.com/systemd/systemd/blob/v255/src/core/service.h#L225)
la propiedad usa el valor original de ejecucion o su override; el original se
inicializa en infinito en [service.c](https://github.com/systemd/systemd/blob/v255/src/core/service.c).
No se cambia WatchdogSec=90/150 ni se declara comprobada una instancia real.
SystemdWorkerBoundary sigue exigiendo WatchdogUSec y WATCHDOG_USEC exactos,
PID/cgroup/InvocationID y controles antes de reservar jobs. Una instancia real
mal configurada se rechaza antes de transportar; no ignorar ese rechazo.

AUTHORITY_SHA256 incorpora solo el pin publico aprobado:

```text
fbe3e0798bfcd2a637d0306be83561f3ef8268ea8e051dcecbc8af021001c069
```

La privada RSA3072 PKCS#8 cifrada permanece exclusivamente en Windows, fuera de
repo/EC2. No generar otra autoridad. La firma live requiere ese pin; --fixture
con autoridad ficticia sigue sin poder autorizar transporte real.

## Configuracion protegida, cache y credencial

SupervisedTrialRuntime se abre exclusivamente dentro de file-search:trial-work.
Exige Linux CLI production, UID no root llamado stateoftheart-worker y GID
stateoftheart-runtime, release real /var/www/stateoftheart/releases/SHA y
storage real /var/www/stateoftheart/shared/storage. Ningun flag .env basta.

Archivo fijo /etc/stateoftheart/supervised-trial.json: root:stateoftheart-runtime
0640, padres root-owned no escribibles por runtime y sin symlinks. Copiar el
[ejemplo cerrado](../ops/supervised-trial.example.json). Claves EXACTAS, en ese
orden: version=1, enabled=false, fpm_verified_release=null,
provider_project_key=null, policy=null. Asi se instala y despliega cerrado.

Tras aprobar proyecto/cuotas/coste y medir los SIETE PDF, completar proyecto
projects/NUMERO y policy copiando exactamente el objeto policy del plan protegido
[de referencia](../tools/trial-plan.example.json). max_input_bytes es la suma/techo
real revisado de esos PDF, dentro de limites funcionales, nunca el 1 MiB sintetico.
No se prescribe un valor sin tamanos. Configuracion, paquete y politica firmada
deben coincidir; el snapshot proveedor existente no se sustituye si difiere.
Mantener enabled=false hasta la autorizacion independiente de trafico.

Se exigen pacing20, capacidad126/15000, preparacion86, limpieza40, sondeos12,
paginas10, ventana documental600/preparacion7200 y concurrencia1. El paquete
conserva ciencia19, 375000 bytes por solicitud, 64 MiB logicos y perfil vigente.
No aumentar limites ni reiniciar contadores. La configuracion se relee y compara
antes de transporte; cambiarla durante un run lo bloquea, no renueva presupuesto.

Credencial API: fuente /etc/stateoftheart/gemini-api-key, root:root0600, archivo
regular sin enlaces, con solo la API key (salto de linea final opcional). Prepararla
por canal administrativo privado/entrada oculta, nunca comando con clave literal,
.env, EnvironmentFile, historial, captura de video o salida de terminal. No dar
lectura directa al worker ni al grupo runtime: FPM pertenece a ese grupo.

[LoadCredential de systemd 255](https://www.freedesktop.org/software/systemd/man/255/systemd.exec.html#Credentials)
entrega una copia de solo lectura por unidad a su usuario y root. Es nativo,
sin servicio nuevo ni dependencia. El runtime exige CREDENTIALS_DIRECTORY exacto
/run/credentials/UNIDAD y cgroup v2 correspondiente a document@RUN, science@RUN
o stateoftheart-trial-24HEX.service; archivo legible y no escribible con
propietario root y ACL exclusiva para el UID del worker (detalle de correccion
255 mas abajo). Los bits de grupo representan la mascara ACL, no un permiso
para el grupo propietario. No acepta una ruta elegida desde .env o argumentos.
Solo las acciones con transporte exigen la key al inicio. Las acciones locales
no requieren fuente/copia de credencial; todo gateway la sigue exigiendo antes
de HTTP. Solo lee el contenido DESPUES de validar el permiso firmado y operador; nunca
lo asigna a config(), diario, payload de job o cache.

Instalacion futura por administrador, con autorizacion aparte y sin workers activos:

```bash
APP=/var/www/stateoftheart/releases/SHA_FINAL_APROBADO
if ! sudo test -e /etc/stateoftheart; then
  sudo install -d -o root -g stateoftheart-runtime -m 0750 /etc/stateoftheart
fi
sudo test ! -e /etc/stateoftheart/supervised-trial.json
sudo install -o root -g stateoftheart-runtime -m 0640 "$APP/ops/supervised-trial.example.json" /etc/stateoftheart/supervised-trial.json
sudo install -d -o root -g root -m 0755 /etc/systemd/system/stateoftheart-document@.service.d /etc/systemd/system/stateoftheart-science@.service.d
sudo install -o root -g root -m 0644 "$APP/ops/systemd/supervised-gemini.conf.example" /etc/systemd/system/stateoftheart-document@.service.d/30-supervised-gemini.conf
sudo install -o root -g root -m 0644 "$APP/ops/systemd/supervised-gemini.conf.example" /etc/systemd/system/stateoftheart-science@.service.d/30-supervised-gemini.conf
sudo systemctl daemon-reload
```

Entrada administrativa futura de la API key, solo tras autorizacion de instalar
credenciales; no ejecutar ahora. No incluir este terminal en el video. Rechaza
fuente preexistente y no imprime la clave; revisar permisos al terminar:

```bash
sudo /bin/bash --noprofile --norc <<'BASH'
set -euo pipefail
set +x
umask 077
TARGET=/etc/stateoftheart/gemini-api-key
test ! -e "$TARGET"
test ! -L "$TARGET"
IFS= read -r -s -p 'API key (entrada oculta): ' TRIAL_API_KEY </dev/tty
printf '\n' >/dev/tty
[[ "$TRIAL_API_KEY" =~ ^[!-~]{8,256}$ ]]
(set -C; printf '%s' "$TRIAL_API_KEY" >"$TARGET")
unset TRIAL_API_KEY
chown root:root "$TARGET"
chmod 0600 "$TARGET"
stat -c '%U %G %a' "$TARGET"
BASH
```

Editar metadatos con sudoedit /etc/stateoftheart/supervised-trial.json;
conservar root:runtime0640, claves/orden del ejemplo y enabled=false durante
instalacion, pruebas y firma. Fuente existente: parar y revisar, no sobrescribir.
No ejecutar el primer install sobre configuracion existente. El drop-in agrega
solo LoadCredential y RW del diario EXACTO; el diario debe existir antes de
arrancar. Conservar unidades originales root:root0644 y todo su aislamiento.
Opcionalmente fijar WorkingDirectory/ExecStart al SHA con los ejemplos
experiment-document/experiment-science existentes, sin otra instalacion; revisar
el orden de drop-ins y no cambiar current durante un run. EnvironmentFile por
RUN: root:runtime0640, TRIAL_OPERATOR=stateoftheart-worker, sin API key.

config:cache se genera como deploy, nunca worker, en la candidata con .env
persistente y APP_KEY estable. config/file_search.php y config/gemini.php no
leen GEMINI_API_KEY y guardan claves vacias/flags falsos. AppServiceProvider
repite el cierre al arrancar fuera de testing, incluso con cache antigua.
El opt-in root-owned y la API key NO entran en la cache. Retirar variables Gemini
reales antiguas de .env/FPM con administracion autorizada; borrar/reconstruir
caches antiguas que alguna vez contuvieran claves y reiniciar FPM. No mostrar
su contenido. La API key no habilita gemini.allow_real global ni rutas web.

Antes del primer permiso se exige acreditacion con clave FICTICIA: LoadCredential
legible bajo worker pero no escribible, inaccesible desde FPM real (UID33),
y fuente root0600 inaccesible a ambos. El responsable la acredita en38.2 mas
abajo; falta comprobar el validador PHP definitivo. No imprimir la clave ni usar
la credencial real. Codex no ejecuto esa comprobacion en Windows ni EC2.
La revision automatica rechazo incorporar una fixture privilegiada que creaba
recursos root/unidades: no se modifico WorkerInitializationTest. Requiere
procedimiento/autorizacion operativa separados; no repetir contencion90/150.

## Correccion puntual de ACL nativa de systemd 255

Base publicada7e3bc155ca78824fb7dd0ef7b91e9859197f1b09. Su CI Linux full
comunica58 aprobadas y1 fallo de reserva (detalle mas abajo). Ese SHA conserva
(fileperms($path) & 0077) !== 0.
El preflight EC2 Ubuntu24.04/systemd255 acredita UID999/GID988, directorio exacto
de la unidad, fuente root:root0600 inaccesible al worker/www-data y copia regular,
no symlink, legible/no escribible. Copia stat0440/0/0 y directorio root:root0550.
El rechazo observado es esa mascara0077, no una llamada remota ni fallo de firma.
Actualizacion bloque38.2 acreditada por el responsable: unidad
stateoftheart-trial-3683b2108b424f308edd79ec.service, InvocationID
af0c0238d2c24a00ac2dc55755ef23ce; ambas ACL coinciden EXACTAMENTE con la tabla
siguiente. Montaje tmpfs ro,nosuid,nodev,noexec,relatime,nosymfollow. Worker999/988:
lectura/integridad aprobadas, escritura rechazada. www-data33/33/grupos33,988:
acceso rechazado tanto dentro del montaje worker como desde FPM. Fuente0600
inaccesible a ambos; acl/getfacl instalado. Unidad ya detenida. Esto acredita
el aislamiento NATIVO; falta ejecutar el validador PHP definitivo de este delta.
No confundir esos dos niveles de evidencia ni deducir aislamiento solo de0440.

El [codigo oficial v255, write_credential](https://github.com/systemd/systemd/blob/v255/src/core/exec-credential.c#L150)
fija0400 y agrega ACL_READ para el UID del servicio. El mismo archivo concede
READ/EXECUTE en el directorio; [acl-util](https://github.com/systemd/systemd/blob/v255/src/shared/acl-util.c#L417)
calcula la mascara. Por eso0440/0550 son compatibles con group::--- y acceso
nominal exclusivo. Aceptar simplemente cualquier0440 permitiria otras ACL.

El runtime valida AMBOS objetos con lstat y /usr/bin/getfacl (paquete acl de
Ubuntu, disponibilidad confirmada en EC2 por el responsable).
Symfony Process existente, argumentos estructurados sin shell, LC_ALL=C,
--numeric --omit-header --absolute-names --no-effective; plazo maximo1s por
consulta. No se modifica ningun deadline/lease/watchdog ni se lee la clave al
consultar ACL. Herramienta ausente, error, timeout, stderr u output invalido
bloquean con trial_credentials_acl, sin fallback permisivo ni salida de secretos.
Ruta de ejecutable absoluta, separador -- y UID numerico evitan shell, opciones
inyectadas o resolucion de nombres. Se ejecuta SIN sudo bajo la misma identidad,
capacidades y namespace del worker; el noexec del montaje de credenciales no
afecta /usr/bin/getfacl. Solo consulta metadata. No requiere escritura ni nueva
capacidad; salida mayor4096 bytes, entradas ambiguas o errores se rechazan.

Solo se admite el layout nativo root:root, tipo regular/directorio sin bits
especiales, archivo0440 y directorio0550, con EXACTAMENTE estas ACL (UID es el
efectivo obtenido por posix_geteuid, no una constante999):

| Entrada   | Archivo | Directorio |
| --------- | ------- | ---------- |
| user::    | r--     | r-x        |
| user:UID: | r--     | r-x        |
| group::   | ---     | ---        |
| mask::    | r--     | r-x        |
| other::   | ---     | ---        |

No otras entradas, grupos nombrados, UID33, ACL default, duplicados ni permisos
adicionales, incluso enmascarados. group::--- excluye a TODOS los grupos,
incluido runtime compartido; other::--- y ausencia de otras entradas excluyen
FPM/otros UID sin privilegios. Root sigue siendo autoridad administrativa.
Se conservan lectura efectiva/no escritura, fuente root0600 ilegible, identidad,
ruta/cgroup/unidad y ausencia de symlinks; firma/operador se verifican antes de
credentialPath y antes del contenido. No chmod/chown de objetos de systemd.

Fallback evaluado: systemd puede transferir propiedad al UID/GID del servicio
cuando no soporta ACL, SOLO si puede remontar readonly. is_writable=false por
0400 no acredita imposibilidad de chmod por el propietario. Ese caso no se
habilita: requiere probar montaje readonly y aislamiento propios y NO es el
caso observado en EC2. Ausencia de ACL, propietario worker o metadata distinta
se rechazan; no introducir un soporte general para otros filesystems.

Regresion local:54 casos/108 aserciones de layout nativo (UID999 y1002,
archivo/directorio), reproduccion del rechazo0077 y ACL inseguras/ausentes,
mas tres casos de cierre/autorizacion/cache (3/26), todos aprobados. PHPStan
nivel7 especifico del runtime: cero errores. Son pruebas
de metadata/ACL sinteticas en Windows, NO nueva conformidad nativa.

Cotejo PHP Ubuntu pendiente, SOLO con sonda sintetica autorizada, credencial
FICTICIA y codigo corregido protegido: getfacl numerico con las mismas opciones
en archivo/directorio y assertCredentialAcl; comparar toda la tabla, no solo
stat. Reutilizar aislamiento FPM aprobado38.2 salvo cambio causal. No usar sudo
desde el worker ni imprimir contenido de la credencial. Ese aislamiento ya aprobo en38.2; repetir SOLO el validador PHP definitivo,
no la contencion90/150 ni toda la suite Linux manualmente por este fix.

Para comprobar el MISMO verificador de ACL, incorporar este fragmento de SOLO
LECTURA a la sonda sintetica ya autorizada, dentro de su unidad bajo el worker.
argv[1] es la candidata releases/SHA_CORREGIDO; no iniciar trial-work, kernel,
.env, BD ni HTTP. No ejecutarlo aqui ni usar credencial real:

```php
require $argv[1].'/vendor/autoload.php';
try {
    $directory = getenv('CREDENTIALS_DIRECTORY');
    if (! is_string($directory) || $directory === '' || posix_geteuid() === 0) {
        throw new RuntimeException('synthetic_unit_required');
    }
    foreach ([$directory => true, $directory.'/gemini-api-key' => false] as $path => $isDirectory) {
        $query = new Symfony\Component\Process\Process([
            '/usr/bin/getfacl', '--numeric', '--omit-header', '--absolute-names', '--no-effective', '--', $path,
        ], env: ['LC_ALL' => 'C']);
        $query->setTimeout(1)->mustRun();
        if ($query->getErrorOutput() !== '') {
            throw new RuntimeException('acl_query_failed');
        }
        App\Services\Operations\SupervisedTrialRuntime::assertCredentialAcl(
            lstat($path), $query->getOutput(), posix_geteuid(), $isDirectory,
        );
    }
    echo "native_credential_acl_ok\n";
} catch (Throwable) {
    fwrite(STDERR, "native_credential_acl_blocked\n");
    exit(1);
}
```

Este fragmento solo valida metadata/ACL, no sustituye la identidad/cgroup,
acceso efectivo, fuente protegida ni el aislamiento FPM del preflight completo.
No cambiar unidades, permisos ni archivos nativos para que apruebe.

## Un solo despliegue activo, cerrado

Publicacion/despliegue/migraciones requieren autorizacion posterior. No activar
26aceb5 para luego activar este incremento: preparar directamente el SHA FINAL
revisado, con su CI y artefacto frontend exactos. Copiar estos pasos al runbook
administrativo; no ejecutarlos ahora.

1. Registrar SHA final, run/intento CI y checksums; preparar releases/SHA como
   deploy con Deploy Key readonly. Enlazar shared/.env/shared/storage, conservar
   APP_KEY. Composer install --no-dev --prefer-dist --no-interaction
   --optimize-autoloader; composer pdfparser:patch; composer check-platform-reqs
   --no-dev. Sin composer update, Node ni dependencias nuevas.
2. Descargar/verificar artefacto privado public/build del MISMO SHA/run aprobado
   por [procedimiento existente](DESPLIEGUE_FRONTEND_AWS.md). No copiar assets de
   otra release. No exponer BUILD_INFO, .env, caches, permisos o credenciales.
3. Conservar respaldo externo aprobado; si cambian BD/storage desde ese respaldo,
   actualizarlo antes de migrar. Verificar cero workers/jobs/leases activos,
   mantenimiento y BD efectiva de aplicacion. Reutilizar preflights acreditados.
4. Consultar migrate:status --env=production. Las cinco pendientes previstas son:
   create_scientific_processing_tables, allow_scientific_processing_tail,
   add_bibliographic_metadata, allow_scientific_provider_profile y
   bind_scientific_trial_authorization (26/28/29 de noviembre). Con autorizacion
   especifica ejecutar UNA vez php artisan migrate --force --env=production
   desde candidata. Nunca fresh/reset, pruebas ni migraciones de testing aqui.
5. Como deploy: php artisan config:cache --env=production y php artisan view:cache
   --env=production; bootstrap/cache sigue no escribible por worker. Configuracion
   supervisada instalada con enabled=false; unidades inactivas, sin enable.
6. Cambio atomico del enlace en el mismo filesystem, comprobando antes destinos:

```bash
ROOT=/var/www/stateoftheart
SHA=SHA_FINAL_APROBADO
[[ "$SHA" =~ ^[a-f0-9]{40}$ ]]
test "$(readlink -f "$APP")" = "$ROOT/releases/$SHA"
test ! -e "$ROOT/current.next"
ln -s "$APP" "$ROOT/current.next"
mv -Tf "$ROOT/current.next" "$ROOT/current"
sudo systemctl restart php8.3-fpm
```

Ejecutar con set -euo pipefail en sesion autorizada; APP/SHA deben ser reales,
no placeholders. Mantener release anterior. Rollback de codigo no restaura BD;
no down automatico ni restauracion que pierda recibos/estado remoto.

7. HTTPS/login/proyecto/download historico; cargar un PDF NUEVO por web bajo el
   propietario del corpus, inspeccionar inode real: UID33/GID988, archivo0660,
   directorio2770; comprobar lectura y hash como worker sin cambiar permisos.
   Confirmar desde un hijo FPM real release final/grupos/UMask, no desde sudo PHP
   CLI. Mantener inicio real web cerrado. No crear endpoint publico de diagnostico.
   La carga debe crear un documento nuevo en proyecto nuevo de prueba, no reutilizar
   un inode historico. Despues de la carga web final, DOC y DB_APP son los valores
   confirmados por el operador. Consulta solo lectura de su ruta/hash, sin kernel ni
   contenido PDF; ejecutar en sesion administrativa set -euo pipefail:

```bash
[[ "$DOC" =~ ^[1-9][0-9]*$ ]]
ROW=$(sudo -u postgres psql -X -qAt -v ON_ERROR_STOP=1 -d "$DB_APP" -v doc="$DOC" <<'SQL'
BEGIN READ ONLY;
SELECT private_path || '|' || sha256 FROM documents
WHERE id=:'doc'::bigint AND status='stored' AND storage_disk='documents';
COMMIT;
SQL
)
IFS='|' read -r REL EXPECTED_SHA <<<"$ROW"
[[ "$REL" =~ ^projects/[1-9][0-9]*/[a-f0-9-]{36}\.pdf$ ]]
[[ "$EXPECTED_SHA" =~ ^[a-f0-9]{64}$ ]]
PDF="/var/www/stateoftheart/shared/storage/app/private/documents/$REL"
test "$(readlink -e "$PDF")" = "$PDF"
test "$(stat -c '%u:%g:%a' "$PDF")" = '33:988:660'
test "$(stat -c '%g:%a' "$(dirname "$PDF")")" = '988:2770'
WORKER_SHA=$(sudo -u stateoftheart-worker -g stateoftheart-runtime sha256sum "$PDF")
test "${WORKER_SHA%% *}" = "$EXPECTED_SHA"
printf '%s\n' final_web_upload_worker_read_ok
```

La evidencia FPM incluye ademas la release realmente servida despues del reinicio
y el hijo que atendio la carga (procedimiento FPM ya utilizado por el responsable).
Este comando sudo NO reemplaza esa evidencia; verifica solo lectura cruzada.

8. Solo tras ese resultado se registra fpm_verified_release=SHA exacto en JSON
   root-owned. Sigue enabled=false. Comprobar nuevos productos de la misma release
   con las sondas acreditadas si hay un cambio causal; no repetir todas por rutina.

## Primer paquete y ejecucion, tras autorizacion posterior

La autoridad publica real ya esta instalada/verificada en
/etc/stateoftheart/file-search-trial/authority.pub (actualizacion del responsable).
Conservar sus bytes y proteccion root-owned; cotejar pin contra codigo/Windows,
sin reinstalarla ni copiar privada. El bloque de herramientas instala SOLO
permiso/hash/packet/diario nuevos y rechaza archivos preexistentes. Si aparece
un conjunto sintetico/activo/incierto, parar y revisar, no sobrescribirlo.

1. Confirmar proyecto proveedor y cuotas/coste reales, API key de ESE proyecto,
   volumen real7PDF y capacidad disponible. El codigo valida formato de proyecto,
   no prueba a que proyecto pertenece una key; verificacion humana indispensable.
   Reutilizar propietario verificado, misma BD/proyecto y carga web o import-corpus.
2. Completar plan root-owned y JSON identicos con 86/19/40, sin nuevos limites.
   Consultar capacidad compartida: priorizar used=0/unresolved=0 antes del run.
   No confundir presupuesto145 con cuota proveedor o promesa de coste cero.
3. Crear paquete mediante file-search:trial-packet, IDs de propietario/proyecto y
   siete documentos. Ejemplo y variables en
   [herramientas](HERRAMIENTAS_ENSAYO_SUPERVISADO.md#preparacion-anticipada-de-los-25-corpus).
   No HTTP. issued_at ENTRE created_at y created_at+5 minutos, NO esperar cinco
   minutos. Preparar transferencia privada y firmante antes de crear el run.
4. Windows offline del mismo SHA: tools/trial-sign.ps1 con -Packet,
   -ExpectedSha256, -Authority, -Pin (pin publico anterior), -PrivateKey fuera de
   repo/EC2 y -Out nuevo. Aprobacion humana individual APROBAR y contrasena oculta.
   Sin --fixture para un permiso autentico. No se firma nada en este incremento.
5. Verificar bundle/hash y politica, instalar aprobado/hash/packet root:runtime0640
   y diario0660 append-only bajo lock administrativo por procedimiento de
   herramientas. No sustituir activos ni reinicializar consumo. Configurar
   document-RUN.env/science-RUN.env sin claves; daemon-reload sin enable/start.
6. SOLO con autorizacion explicita independiente de trafico: enabled=true en
   JSON protegido, fpm_verified_release comprobado y permiso individual vigente.
   La constante/pin por si solos no abren transporte. Clave/permiso/configuracion
   ausentes o invalidos bloquean HTTP; acciones locales no exigen key. FPM y
   gemini.allow_real permanecen cerrados.
7. Usar trial_step actualizado con LoadCredential y nombre trial-24HEX; prepare,
   documental -> corteA/ready -> detener idle y comprobar grupo/PG/locks ->
   ciencia -> productos verificados/descargas web -> custodia administrativa ->
   cleanup con consentimiento, esperas/continuaciones -> corteB/cierre -> custodia
   final. Export-corpus solo si el corpus tiene recibo CLI autentico, no en este
   primer corpus web.
   [Secuencia exacta](HERRAMIENTAS_ENSAYO_SUPERVISADO.md#secuencia-supervisada-por-corpus).
8. Una sola sesion/run activo. Consultar estados canonicos, no inferir exito de
   exit0. Ante incertidumbre, expiracion o consumo inesperado: detener avance,
   custodiar evidencia y recuperar solo segun recibos/leases/muerte comprobada.
   Terminar HTTP/procesos NO acredita cancelacion remota. Nunca reenvio incierto.
9. Cierre verificado, productos/cortes/diario y backup externo custodiados; ambos
   servicios inactivos, grupo/PG ausentes, opt-in enabled=false. Otro corpus solo
   tras archivo integro y permiso/diario/presupuesto nuevos. No ampliar126/15000.

## Revision de recuperacion y cierre

El opt-in enabled=false bloquea TODAS las acciones de trial-work antes de
adjuntar permiso. Es el nuevo cierre administrativo intencional; no se agrega
una excepcion para revocacion, vencimiento o recuperacion. La firma e identidad
siguen siendo obligatorias para cualquier mutacion de ese comando.

Se corrige un bloqueo innecesario: within ya no exige metadata de credencial y
apiKey anticipado solo se ejecuta para prepare/work/science-work/cleanup (y
acciones desconocidas fallan cerradas). Estas cuatro acciones conservan la
validacion de key ANTES de admision/daemon/transporte. Los gateways siempre
vuelven a exigir credencial, permiso, vigencia y presupuesto antes de HTTP.
No se cambian FileSearchTrial, sus coordinadores, generaciones ni recibos.

Con opt-in/configuracion/SHA validos y permiso autentico, aunque no haya API key:

| Accion local    | Contrato existente que se conserva                                                                                                                                                                                                |
| --------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| recover         | Requiere muerte documental comprobada; entry/inspect exige permiso no vencido y fase de preparacion. Recupera/barrera/reprograma en database; no envia HTTP en este proceso.                                                      |
| science-recover | Exige muerte cientifica y lease; assertScience(publication=true) exige fase/ventana cientifica vigente. Recibo durable o uncertain se resuelven segun contrato; puede reprogramar, no reenviar aqui.                              |
| stop            | Exige muerte cientifica y lease vencido; inspect rechaza permiso vencido. Detiene localmente y cambia fase segun reglas existentes, sin cancelacion remota.                                                                       |
| revoke          | Sigue permitido tras expires_at. Apenda revocacion sin borrar consumos/estados inciertos ni certificar limpieza. Despues no usarlo como permiso para cleanup.                                                                     |
| products        | Solo lectores/productos locales con propietario, procedencia e integridad. Puede conservar/generar parciales explicitamente rotulados; no transforma incertidumbre en exito. No requiere vigencia para leer resultados recibidos. |
| cut-a           | Creacion nueva exige inspect vigente y C6 ready completo; si ya existe se verifica, no se recrea ni renueva.                                                                                                                      |
| cut-b           | No exige HTTP ni renueva vigencia. Solo genera evidencia si limpieza completa/revocada, ausencia remota acreditada y encadenamiento A/B correcto. Nunca forzar B sobre cierre incierto.                                           |

Una operacion incierta NO se reenvia por retirar la dependencia de la key.
Science-recover conserva recibos/generaciones y barreras; recover conserva
exclusion y needs_review. Sus trabajos reprogramados solo pueden ejecutarse
luego en las unidades nativas correspondientes con credencial y autorizacion
vigentes. No arrancar otro consumidor general de la cola.

Si se deshabilito el opt-in, no reabrirlo automaticamente para recuperar:
servicios detenidos por administrador, grupo/PG/locks comprobados, observe y
custodia local. No usar exit0 como cierre ni editar BD/diario para revocar.
Restablecer configuracion habilitada para una accion trial-work requiere
revision/decision administrativa explicita, con ambas unidades detenidas y
una sola sesion. Acciones locales usan trial_step SIN LoadCredential; no
inventar una key para revocar. Si permanece cerrado, conservacion/consulta y
web siguen disponibles; la mutacion del permiso queda pendiente de revision.
Vencimiento no autoriza limpieza remota: mantener recursos/evidencias para
resolver su incertidumbre por el procedimiento existente, sin permiso renovado.

## Carga web y exportacion del primer corpus

scientific:export-corpus requiere --ingestion con corpus-ingestion-v1 completo,
propietario/proyecto y siete filas identicas (IDs, orden, bytes, hashes y
bibliografia). No admite un corpus cargado por web sin ese recibo. No se modifica
el comando ni se genera un recibo ficticio, no se reimportan PDF ni duplican filas.

Ruta minima existente con la cuenta propietaria y el MISMO proyecto/run:

1. Completar tema/bibliografia en web ANTES de trial-packet; conservar IDs,
   orden, tamanos y hashes definitivos del snapshot canonico/paquete firmado.
2. Descargar productos por las rutas autenticadas existentes:
   /projects/PROJECT/analyses/RUN/download/docx, /html y /json (cada formato
   sustituye docx en esa misma ruta). download llama a ScientificProducts::generate
   y read con lectores verificados, sin key/opt-in/HTTP. El JSON/HTML contienen
   extraction por articulo, findings, gaps, selection, writing, utilization,
   traceability y references con sus estados/procedencia e identidad del corpus.
   No requieren un archivo JSON por articulo para que el contenido exista.
3. Descargar cada original por /projects/PROJECT/documents/DOCUMENT/download
   con autorizacion del propietario; cotejar siete hashes/bytes y etiquetas Dn
   con reports.json y el paquete. Conservar el orden declarado, no el orden de
   una carpeta. Mantener originales y metadatos privados durante transferencia.
4. Carpeta de evaluadores: DOCX/HTML/JSON verificados y siete PDF originales,
   ficha de correspondencia corpus/proyecto/run/IDs/orden/hash/bytes y SHA256SUMS
   calculado sobre archivos descargados. Usar los nombres reales generados, sin
   atribuir aprobacion cientifica ni completitud si availability es partial.
5. Custodia administrativa separada, CIFRADA: packet.json, permiso/hash/autoridad
   publica, diario completo append-only, cortes A/B bajo local/private/file-search-trials/RUN,
   recibos cifrados bajo local/private/scientific-receipts/RUN y snapshots/estados
   de BD mediante respaldo. Las rutas local son relativas a storage/app/private,
   por lo que private/ agrega otro nivel existente: no adivinar ni moverlos.
   Incluir APP_KEY solo en custodia administrativa segura para descifrado, nunca
   paquete de expertos. No copiar privada de firma/API key al paquete.
6. Cotejar run/input_fingerprint/authorization_ref entre paquete, reportes y
   cortes; observar estados con trial-observe --verify-products tras cierre B.
   Descargar productos antes de limpieza y verificar tras ella; no certificar
   cierre por haber descargado DOCX. Transferencia externa autenticada existente.

closeDefaults no bloquea trial-packet (plan explicito/trial-input), trial-observe
(paquete y snapshots) ni show/download (lectores persistidos). Esos consumidores
no dependen del provider_project_key/operational_policy actuales para leer;
la admision y el transporte SI los exigen dentro del scope firmado. Los lectores
comprueban fingerprint, procedencia, autorizacion por propietario, hashes y
APP_KEY, sin llamar al guard de transporte. Esto vale tambien para snapshots
live: su procedencia se valida como datos, sin abrir un permiso de ejecucion.

## Primer corpus y actualizacion AWS recibida

Seleccion provisional: IA/aprendizaje automatico; sistemas de recomendacion
personalizada mediante aprendizaje automatico. Siete PDF declarados por el
responsable: suma30065728 bytes, mayor8384889 (<10MiB). Propuesta
max_input_bytes=30065728 EXCLUSIVAMENTE en plan y JSON protegidos del ensayo,
condicionada a cotejar bytes y SHA256 de los siete documentos admitidos en AWS.
No se incorpora ese valor al codigo ni a los ejemplos genericos. No margen
preventivo ni limite sintetico1MiB. Se mantienen86/19/40 y126/15000.
Proyecto y cuotas ya informados por el responsable (actualizacion mas abajo);
inventario, decision de coste y autorizacion individual siguen pendientes. Los
tamanos no aprueban esos requisitos.

El responsable confirma bloques35/37 aprobados, plantillas originales inactivas
y autoridad publica REAL ya instalada/verificada en ROOT/authority.pub con el
pin de este incremento. No reinstalarla ni archivar una supuesta autoridad
sintetica sin cotejar estado efectivo. Esto sustituye la instruccion previa de
primera instalacion de authority.pub; el bundle/diario individual sigue pendiente.
Backup externo aprobado; despues se crearon proyecto sintetico Preflight FPM y
su PDF: ACTUALIZAR respaldo cifrado/verificacion/copia externa antes de las cinco
migraciones. No presumir que el respaldo previo contiene ese estado posterior.

## CI Linux7e3bc155: reserva, lease y duplicado temprano

Resultado comunicado: full1 fallida/58 aprobadas/1913 aserciones,1654.08s.
Aprobaron las cuatro contenciones documentales90s, ScientificDaemonTest,
WorkerBoundaryTest, WorkerDiagnosticTest y WorkerInitializationTest. La unica
fallida es reservation lease and retry margins remain effective with SQL latency
early duplicates and abrupt death. Las aserciones posteriores al await fallido
(lease105/redelivery120/recuperacion) NO quedan acreditadas sobre7e3bc155.
SHA confirmado por responsable; no se dispone de run/intento/artefactos nuevos
para cotejo independiente del checkout. La secuencia proporcionada y el codigo
son suficientes para esta correccion; no se han consultado Actions privados.

Contrato de la prueba: primer daemon hace SQL real pg_sleep(2), reserva el job,
obtiene lock fisico/lease105 y se pausa con creacion dispatched en HTTPfake.
El observador publica un duplicado temprano. Este debe fallar SIN HTTP ni
cambiar lease/operacion/diario del propietario; despues se comprueban muerte
abrupta intencional del primero, espera REAL105, needs_review/uncertain sin
reenvio y redelivery120/attempts2. No es una prueba de servicio continuo despues
de excepciones, ni un timeout del duplicado.

Causa: el duplicado registra processing447-448s, job_exception/store_preparation_blocked
448.155921629 y fixture_error/worker_boundary_protocol448.161314064. El error
funcional es el rechazo esperado de creacion mientras otro proceso conserva
el lock proveedor. FileSearchStoreCreation encapsula errores anteriores a HTTP;
no preserva la clase interna del rechazo, por lo que no se inventa una excepcion
original recuperada. Una regresion local adicional valida prerequisites correctos,
provider_busy y ese wrapper, con claim dispatched, lease y diario intactos.

Laravel del lockfile emite JobExceptionOccurred ante ese fallo, NO JobProcessed,
y continua el daemon hacia otro pop. WorkerDeadline sigue executing para ese job;
SystemdWorkerBoundary::popping exige idle y llama al protocolo ANTES de notify.
Por ello el nuevo pop falla, no reserva otro job ni renueva watchdog. La fixture
exterior informa el error y termina exit1. Es un cierre productivo fail-closed,
no un motivo para marcar artificialmente finished ni permitir otra reserva.

El observador muestrea cada10ms. Ambos registros estan separados5.392435ms:
si ve job_exception primero, la prueba antigua podia avanzar y matar el duplicado;
si ve ambos en una lectura, awaitEvent prioriza correctamente fixture_error y
falla. El resultado depende de esa ventana; la causa es una expectativa incompleta
de la prueba, no se etiqueta simplemente como flakiness. El pase anterior de
26aceb5 no prueba que no hubiese ocurrido el segundo evento tras el primer await.

Comparacion git26aceb5..7e3bc155: WorkerDeadline, SystemdWorkerBoundary,
LinuxFileSearchProcess, worker fixture y cuerpo de la prueba de margenes identicos.
En FileSearchDaemonTest solo cambio una expectativa de aprobacion Linux en el
otro caso de90s. El worker operativo usa .env.testing y autoridad ficticia,
queue:work directamente, no WorkFileSearchTrial/SupervisedTrialRuntime real;
el gateway testing conserva su clave ficticia configurada. No hay cambio causal
de la habilitacion en esa secuencia ni del lector ACL que aun no se publico.

Correccion SOLO de prueba: esperar fixture_error y exigir tipo EXACTO
worker_boundary_protocol, RuntimeException en WorkerDeadline, mas la excepcion
previa FileSearchCoordinationException/store_preparation_blocked y su orden/ID
distinto. Acreditar salida natural1, MainPID raiz/grupo sin supervivientes y backend
PG ausente ANTES de cleanup del duplicado; conservar lease, unica operacion,
diario y ausencia de HTTP/processed. Cualquier otro fixture_error sigue fallando.
Se conservan TODOS los checks105/120 y plazos existentes, sin cambiar prioridades
del observador, --max-jobs, fixtures de worker ni codigo productivo del protocolo.
Se revisaron los otros await job_exception: diagnostic usa max-jobs1; ciencia
usa tambien max-jobs1. No se les aplica esta correccion por analogia superficial.
SOTA_EVIDENCE_PERSIST_FAILED de worker-diagnostics es independiente (prueba
negativa aprobada de diagnostico), no la causa del fallo de reserva.

Windows: dos ordenes deterministas de backlog/observacion conservan ambos eventos
sin ocultar terminales:2 pruebas/15 aserciones. Regresion de lock proveedor con
PostgreSQL testing y HTTP cerrado:1/12. Pruebas puras WorkerDeadline existentes
pertinentes al protocolo:3/17. Todas aprobadas; no acreditan nueva terminacion
nativa. Las54/108 ACL y3/26 cierre/cache previas se reutilizan sin repetirlas.
PHPStan del runtime:0 errores; Pint y formato/documentacion/diff comprobados.

Comando exacto focalizado SOLO en runner Ubuntu desechable YA preparado con
systemd/identidades/PG testing del workflow, nunca en BD de aplicacion EC2:

```bash
APP_ENV=testing DB_DATABASE=stateoftheart_testing php vendor/bin/pest tests/OperationalLinux/FileSearchDaemonTest.php --filter='reservation lease and retry margins remain effective with SQL latency early duplicates and abrupt death' --fail-on-empty-test-suite --fail-on-skipped --fail-on-incomplete --log-junit=storage/framework/testing/linux-operational/junit-reservation.xml
```

No hay un scope existente menor que full que incluya ese caso: blocked filtra
solo los tres bloqueos historicos; boundary/scientific/diagnostic no lo incluyen.
workflow_dispatch NO expone filtro arbitrario. Sin cambiar workflows, la via
minima es el siguiente push autorizado con CI funcional y full AUTOMATICOS,
sin otra ejecucion full manual redundante. El comando anterior sirve si el
responsable dispone de aquel runner preparado; no es un dispatch nuevo disponible.
El nuevo SHA debera aprobar ambos automatismos. No se ejecuto CI aqui.

## Proyecto proveedor informado (sin habilitacion)

Google AI Studio, datos confirmados por responsable: proyecto State of the art,
ID gen-lang-client-0540803393, numero391514188143 y clave de proyecto
projects/391514188143. Nivel gratuito, facturacion no habilitada; modelo vigente
gemini-3.5-flash-lite con15RPM,250000TPM,500RPD informados. API key existente,
NO instalada en EC2. Inventario File Search aun pendiente de comprobacion.
Son datos operativos para el plan/configuracion protegidos, no constantes de
produccion ni permisos. No confundir cuota proveedor, presupuesto86/19/40 y
capacidad interna126/15000; no se cambian valores, pacing ni limites. El input
local no certifica TPM total del contexto recuperado ni garantiza coste/cuota.
Mantener max_input_bytes propuesto30065728 sujeto a bytes/hashes admitidos AWS;
no firmar/iniciar antes de cerrar inventario, politica y autorizacion individual.

## Validacion de este incremento y limites

Datos ficticios/HTTP cerrado, Windows y PostgreSQL stateoftheart_testing:

- Unit runtime, paquete/firma offline y ScientificClient: 64 casos aprobados en
  primera seleccion; fallo de ruta temporal Windows en el nuevo test config:cache
  corregido y ese caso aprobado aparte (1/7 aserciones). Total65 casos cubiertos.
- Herramientas/entradas reales cerradas/journal: siete casos aprobados; la nueva
  expectativa de cierre se movio al retorno del comando (antes la fixture fijaba
  true) y ese octavo caso aprobo aparte (1/7). No cambio de contrato productivo.
- FileSearchGateway completo93/509 y ScientificInterface focal3/43 aprobados.
- Revision puntual posterior: once casos de comando cerrado55 aserciones y
  tres casos de packet/observe, revocacion expirada sin key y descarga web cerrada
  96 aserciones, todos aprobados. La descarga final cubre DOCX/HTML/JSON en modo
  production con provider_project_key=null y capacidad0. No prueba Gemini real.
- PHPStan completo nivel7 y Pint --dirty --test aprobados; formato Markdown/JSON,
  enlaces locales, sintaxis de instrucciones bash sin ejecutarlas y diff aprobados.
- No suite cientifica integrada completa ni31minLinux repetidos manualmente;
  los CI automaticos se conservan. Exportacion previa se reutiliza: solo cambia
  expectativa de aprobacion host, conservando la asercion de transporte cerrado.

No se ha probado transporte real, emitido permiso real, instalado credencial,
aplicado migraciones ni accedido a AWS. Faltan CI del SHA final, comprobacion
del validador PHP de credenciales ficticias (aislamiento nativo38.2 ya aprobado),
activacion cerrada con FPM/PDF nuevo y decision
humana de proyecto/cuotas/coste/volumen/primer permiso/trafico. No se certifican
como aprobados esos pendientes ni la validez cientifica del proveedor.
