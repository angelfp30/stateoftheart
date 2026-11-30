# Habilitacion final del ensayo supervisado

Incremento local del 30/11/2026 sobre main 26aceb5324881e3003e48bc833fb2c5a6a8f38ce.
Arquitectura aprobada; revision puntual de cierre autorizada con commit local.
No autoriza trafico, permisos reales ni operaciones AWS.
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
o stateoftheart-trial-24HEX.service; archivo sin permisos para grupo/otros,
legible y no escribible. No acepta una ruta elegida desde .env o argumentos.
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

Antes del primer permiso falta acreditar con clave FICTICIA: LoadCredential
legible bajo worker pero no escribible, inaccesible desde FPM real (UID33),
y fuente root0600 inaccesible a ambos. No probar imprimiendo la clave ni con la
credencial real. Esta comprobacion nueva no se ejecuto en Windows ni EC2 aqui.
La revision automatica rechazo incorporar una fixture privilegiada que creaba
recursos root/unidades: no se modifico WorkerInitializationTest. Requiere
procedimiento/autorizacion operativa separados; no repetir contencion90/150.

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
Proyecto proveedor/cuotas/coste siguen pendientes; estos tamanos no los aprueban.

El responsable confirma bloques35/37 aprobados, plantillas originales inactivas
y autoridad publica REAL ya instalada/verificada en ROOT/authority.pub con el
pin de este incremento. No reinstalarla ni archivar una supuesta autoridad
sintetica sin cotejar estado efectivo. Esto sustituye la instruccion previa de
primera instalacion de authority.pub; el bundle/diario individual sigue pendiente.
Backup externo aprobado; despues se crearon proyecto sintetico Preflight FPM y
su PDF: ACTUALIZAR respaldo cifrado/verificacion/copia externa antes de las cinco
migraciones. No presumir que el respaldo previo contiene ese estado posterior.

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
nativa de credenciales ficticias, activacion cerrada con FPM/PDF nuevo y decision
humana de proyecto/cuotas/coste/volumen/primer permiso/trafico. No se certifican
como aprobados esos pendientes ni la validez cientifica del proveedor.
