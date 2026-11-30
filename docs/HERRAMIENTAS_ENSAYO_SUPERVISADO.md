# Herramientas del ensayo supervisado

> Decision vigente: herramientas CLI en la plataforma AWS existente, misma BD,
> storage y propietario, con interfaz para el video. No exige segunda instalacion.
> Habilitacion vigente: [opt-in protegido](HABILITACION_GEMINI_SUPERVISADA.md).
> Ver [integracion](INTEGRACION_AWS_SUPERVISADA.md) y
> [ingesta/exportacion](CORPUS_CLI_PRIVADO.md). Transporte cerrado.

Herramientas procedentes de feat/supervised-trial-tools; workers acreditados
procedentes de fix/linux-boundary-conformance. La integracion local no publica,
instala ni habilita. Primer corpus prioritario; capacidad acumulada intacta.

## Contrato y herramientas

- file-search:trial-packet llama al trial-input existente, reconstruye su entrada
  canonica con AnalysisConfiguration::validate (incluye el orden perdido en
  JSONB), comprueba fingerprint y exporta manifiesto v2 sin firma. No admite,
  despacha ni envia HTTP. Rechaza preparaciones anteriores sin cerrar y etapas
  inciertas. No es un lock global nuevo: el operador conserva una unica sesion
  administrativa y no prepara dos corpus simultaneamente.
- tools/supervised-trial.php funciona offline con autoload y configuracion
  cientifica estatica: no carga kernel, dotenv, BD ni credenciales. inspect,
  sign y verify comparten validacion de identidad, hash, perfil, presupuesto,
  volumen y tiempo. El sobre conserva exactamente el contrato RSA-SHA256 actual.
- tools/trial-sign.ps1 solicita aprobacion individual y contrasena oculta en
  Windows; pasa la contrasena por stdin, nunca por argumentos, entorno o archivo.
  La clave debe ser PKCS#8 cifrada, RSA >=2048 y estar fuera del repositorio;
  conservarla ademas fuera de EC2 y de carpetas sincronizadas/publicas.
  La contrasena se usa transitoriamente en memoria; PowerShell no garantiza
  borrado fisico de todas sus copias administradas.
- La firma live requiere aprobacion Linux y la autoridad cuyo pin esta en codigo.
  --fixture solo firma el proposito ficticio, inutil para transporte real.
  verify --archive yes permite verificar historicos vencidos; nunca firmarlos
  ni renovar su vigencia. La autoridad real fue generada externamente por el
  responsable; no se ha emitido ningun permiso real en este incremento.
- file-search:trial-observe consulta BD/cortes canonicos; no avanza, recupera,
  autoriza ni interpreta exit=0 de un daemon como exito. checkpoint=halt ante
  identidad/evidencia ausente, vencimiento, incertidumbre o estados de revision.
  --verify-products verifica DOCX/HTML/JSON mediante ScientificProducts existente
  sin imprimir su contenido (abre su lock privado). No certifica verdad cientifica.
- Las acciones prepare/products/cleanup y las unidades existentes son el
  supervisor: una persona confirma cada transicion. No se incorpora otro
  coordinador, servicio permanente, tabla ni maquina de estados.

El paquete contiene metadatos privados y el manifiesto; no PDF ni claves. Su
SHA se calcula sobre JSON compacto canonico del paquete, no sobre un archivo que un editor
haya reformateado. release_sha registra la release revisada por el operador:
no se ha cambiado el contrato de firma para convertirlo en una barrera runtime.
El hash de approved.json corresponde a sus bytes exactos.

## Preparacion anticipada de los 25 corpus

Preparar offline una ficha por corpus: identificador, tema, siete nombres,
orden, bytes individuales/suma y SHA256 de cada PDF. Conservar los originales
privados. Subirlos con el propietario correcto mediante la aplicacion normal,
validar su admision estructural y anotar los siete IDs. No construir filas a mano.
Los limites funcionales de PDF/proyecto siguen vigentes.

Copiar tools/trial-plan.example.json a una ubicacion administrativa privada.
Es deliberadamente invalido: provider_project_key y max_input_bytes son null.
Solo completarlos tras revisar proyecto proveedor y tamanos reales. La politica
protegida y la firmada deben ser identicas. Conviene aprobar un techo comun
basado en la mayor suma real de los 25 corpus, dentro del limite funcional,
para reutilizar configuracion sin cambiar el snapshot del control proveedor.
No aplicar el techo de 1 MiB sintetico ni ampliarlo preventivamente.

Antes de crear CADA run, comprobar tambien capacidad global. FileSearchAdmission::capacity
suma operaciones de todos los runs del mismo proyecto proveedor; las abiertas
no caducan, las despachadas/cerradas cuentan durante request_window_seconds.
La politica propuesta da 126 operaciones documentales/limpieza por 15000 s y
reserva 40 durante preparacion: headroom de preparacion = 86 - uso global,
NO 86 nuevos por corpus. Las 19 cientificas tienen ademas su diario propio.
Cerrar/archivar un permiso no borra ni reinicia esa ventana compartida.

Consulta administrativa de SOLO LECTURA (DB_APP es la BD confirmada por el
administrador; no usarla para ejecutar pruebas ni migraciones). PROVIDER es
el proyecto numerico validado en la politica, nunca una API key:

```bash
sudo -u postgres psql -X -d "$DB_APP" -v provider="$PROVIDER" <<'SQL'
BEGIN READ ONLY;
WITH roots AS (
  SELECT root.id,
    max(CASE WHEN obs.state='dispatched' THEN 1 ELSE 0 END) AS crossed,
    max(CASE WHEN obs.state IN ('confirmed','rejected') THEN obs.created_at END) AS closed_at
  FROM file_search_operations root
  JOIN run_file_search prep ON prep.run_id=root.run_id
  LEFT JOIN file_search_operations obs ON obs.intent_id=root.id
  WHERE prep.provider_project_key=:'provider' AND root.intent_id IS NULL
  GROUP BY root.id
), usage AS (
  SELECT count(*) FILTER (WHERE closed_at IS NULL OR
    (crossed=1 AND closed_at > clock_timestamp()-interval '15000 seconds')) AS used,
    count(*) FILTER (WHERE closed_at IS NULL) AS unresolved,
    max(closed_at)+interval '15000 seconds' AS all_closed_capacity_available_at
  FROM roots
)
SELECT used, unresolved, greatest(0,86-used) AS preparation_headroom,
  greatest(0,126-used) AS shared_headroom, all_closed_capacity_available_at FROM usage;
COMMIT;
SQL
```

No iniciar con unresolved>0. Para garantizar TODO el presupuesto firmado
86+40 sin competir con historia reciente, esperar used=0 ANTES de trial-input;
all_closed_capacity_available_at orienta la espera si no quedan abiertos.
Permitir menos headroom exige una decision humana explicita basada en el
inventario real y margenes C6/cleanup; no hay garantia de cubrir todos los sondeos.
No iniciar para luego esperar hasta expirar: capacity puede detener preparacion
y la continuacion de cleanup por falta de capacidad puede posponerse 15000 s,
fuera de la ventana firmada restante. Ante bloqueo no se renueva el permiso.
La ruta conservadora no requiere cambios de codigo entre corpus, pero puede
exceder ampliamente el plazo academico. Priorizar acreditar el primer corpus y
replanificar la serie con tiempos/consumos reales, sin cambiar limites ahora.

El resto de parametros puede prepararse antes del CI. Crear el run/issued_at
solo justo antes de firmar: issued_at debe quedar ENTRE created_at y
created_at+5 minutos; no hay que esperar cinco minutos. La herramienta fija
issued_at con clock_timestamp de PostgreSQL inmediatamente despues de trial-input.
La firma posterior no renueva issued_at ni ventanas. Un error conserva la misma
clave de idempotencia; no crear otro run para ocultar incertidumbre o consumo.

Ejemplo futuro en EC2, solo despues de autorizar instalacion y operaciones
locales sobre la BD de aplicacion. APP apunta a una release aprobada inmutable;
PLAN y OUT_PARENT estan preparados con lectura/escritura minima para el worker.
Los valores PROYECTO/PROPIETARIO/D1..D7 y SHA son los revisados por el operador:

```bash
APP=/var/www/stateoftheart/releases/SHA_APROBADO
PLAN=/etc/stateoftheart/trial-plan.json
OUT_PARENT=/var/www/stateoftheart/shared/storage/app/private/trial-packets
KEY=$(cat /proc/sys/kernel/random/uuid)
SHA=$(basename "$(readlink -f "$APP")")
sudo -u stateoftheart-worker -g stateoftheart-runtime /usr/bin/php "$APP/artisan" file-search:trial-packet "$PROYECTO" \
  --owner="$PROPIETARIO" --document="$D1" --document="$D2" --document="$D3" \
  --document="$D4" --document="$D5" --document="$D6" --document="$D7" \
  --key="$KEY" --plan="$PLAN" --out="$OUT_PARENT/$KEY.json" --release-sha="$SHA"
```

Guardar run, KEY, packet_sha256 y expires_at en la ficha privada. No usar
--fixture en EC2. El paquete es un borrador, no habilita transporte. Transferir
solo el paquete al Windows del firmante por el canal privado aprobado; cotejar
packet_sha256 por un segundo medio. Instance Connect permite copiar metadatos
privados directamente al responsable; no publicarlos como gist/issue/artifact.
No transferir ninguna clave privada a EC2. Preparar antes la transferencia para
no desperdiciar las ventanas durante el ensayo; nunca firmar 25 runs por adelantado.

## Firma offline e instalacion administrativa

Una vez aprobadas evidencia Linux/EC2, autoridad real y habilitacion posterior,
con una copia offline del codigo aprobado y Composer de su lockfile:

```powershell
.\tools\trial-sign.ps1 -Packet C:\EnsayosPrivados\corpus01\packet.json `
  -ExpectedSha256 HASH_CANONICO_DEL_PAQUETE `
  -Authority C:\AutoridadPrivada\authority.pub -Pin PIN_PUBLICO_APROBADO `
  -PrivateKey C:\AutoridadPrivada\authority-encrypted.pem `
  -Out C:\EnsayosPrivados\corpus01\signed
```

Revisar corpus, identidad, proyecto, modelo, expiracion, volumen, presupuestos
86/19/40 y consentimiento individual ANTES de copiar la frase APROBAR. La
utilidad valida el fingerprint y los hashes declarados; el responsable coteja
los bytes PDF contra el inventario independiente, pues el firmador no tiene
acceso a la BD ni lee los PDF. Usar reloj Windows sincronizado con UTC. La
salida nueva contiene approved.json, approved.sha256, packet.json e
initial-state.jsonl. Nunca sobrescribe una salida existente. Una salida parcial
tras fallo se conserva para inspeccion; no se instala.

Procedimiento administrativo deliberadamente manual; no hay sudo en el worker.
Se ejecutara con el usuario administrador Ubuntu, NO con deploy ni el worker.
Copiar el bundle privado a una carpeta temporal root-owned 0750/root:runtime,
archivos 0640, fuera de storage. Cotejar pin de authority.pub por canal independiente.
Verificar como worker (sin kernel/HTTP) desde codigo protegido:

```bash
sudo -u stateoftheart-worker -g stateoftheart-runtime /usr/bin/php "$APP/tools/supervised-trial.php" verify \
  "$STAGED/packet.json" --expect-sha256 "$PACKET_SHA" --authority "$STAGED/authority.pub" \
  --pin "$PIN" --envelope "$STAGED/approved.json"
sudo sha256sum "$STAGED/approved.json"
```

Comparar el hash mostrado con approved.sha256 y la ficha del firmante. Comprobar
initial-state.jsonl: exactamente authorization=ese hash, sequence=0,
phase=preparation, used=[], last_end=null y salto de linea final. No usar un
initial-state de otro ensayo ni reinicializar un diario perdido.

Antes de instalar, abrir una sesion administrativa exclusiva mediante sudo flock -n /run/lock/stateoftheart-trial-install.lock bash --noprofile --norc; mantenerla hasta finalizar, con set -euo pipefail. Definir APP/STAGED/PIN/PACKET_SHA desde la ficha verificada dentro de ella. flock conserva el inode existente. Comprobar que su archivo es root-owned y no escribible por runtime. Ademas: exclusividad administrativa con flock sobre un archivo
root-owned en /run/lock; ninguna unidad/CLI del ensayo previo activa; ningun
backend etiquetado ni lease vigente; lock proveedor existente disponible sin
cambiar su inode; cierre previo verificado con trial-observe, productos y cortes
A/B; diario previo revoked, sin intentos ambiguos. Si falta cualquiera, parar.
La lectura de un corte B no prueba por si sola muerte local o cancelacion remota.

Para el primer ensayo, AUTH ya contiene la autoridad publica real instalada y
verificada por el responsable. Conservarla; el siguiente bloque exige esa raiz
protegida, coteja el pin y RECHAZA cualquier archivo de permiso/diario previo.
No ejecutar sobre un conjunto sintetico/activo/incierto ni sobrescribir authority.pub:

```bash
AUTH=/etc/stateoftheart/file-search-trial
sudo test -d "$AUTH"
sudo test ! -L "$AUTH"
INSTALLED_PIN=$(sudo sha256sum "$AUTH/authority.pub")
test "${INSTALLED_PIN%% *}" = "$PIN"
for name in approved.json approved.sha256 packet.json state.jsonl; do
  sudo test ! -e "$AUTH/$name"
  sudo test ! -L "$AUTH/$name"
done
sudo install -o root -g stateoftheart-runtime -m 0640 "$STAGED/approved.json" "$AUTH/approved.json"
sudo install -o root -g stateoftheart-runtime -m 0640 "$STAGED/approved.sha256" "$AUTH/approved.sha256"
sudo install -o root -g stateoftheart-runtime -m 0640 "$STAGED/packet.json" "$AUTH/packet.json"
sudo install -o root -g stateoftheart-runtime -m 0660 "$STAGED/initial-state.jsonl" "$AUTH/state.jsonl"
sudo chattr +a "$AUTH/state.jsonl"
sudo lsattr "$AUTH/state.jsonl"
```

Ejecutar en una sesion con set -e y el lock administrativo mantenido; comprobar
rechazo de escritura/sustitucion de los cuatro archivos readonly y del padre,
lectura de todos ellos y append permitido/truncate rechazado en una sonda
sintetica equivalente. No probar append agregando basura al diario real.
Instalar tambien los EnvironmentFile document-RUN.env/science-RUN.env con
TRIAL_OPERATOR=stateoftheart-worker y los drop-ins existentes que permiten
ReadWritePaths=solo-el-diario, nunca todo el directorio de autoridad. Propietario
root, sin escritura para worker. Credencial API mediante LoadCredential en el
[procedimiento vigente](HABILITACION_GEMINI_SUPERVISADA.md), nunca Environment,
.env, cache ni FPM; contrasenas de firma/GPG fuera de archivos.

Para corpus siguientes NO repetir install sobre AUTH existente. Primero cerrar,
custodiar y archivar INTEGRO AUTH anterior (incluye todos los bytes del diario,
sobre, paquete y autoridad), cortes, recibos y productos, con inventario SHA256,
BD/APP_KEY respaldados y copia externa cifrada verificada. Mantener archivo
root-only; verificar copias antes de retirar el directorio activo. Quitar +a
al diario cerrado solo durante su movimiento administrativo controlado y
reponerlo en el archivo; nunca truncar/reutilizar el inode para el nuevo run.
El administrador prepara el nuevo AUTH protegido con la misma autoridad publica
pinneada y luego un permiso/diario NUEVOS. No archivar ni
reemplazar nada con estado incierto. La custodia externa es obligatoria antes
de retirar el activo anterior; no basta que exista otra copia en la misma EC2.

## Secuencia supervisada por corpus

Tras instalacion/habilitacion autorizadas, definir RUN, PACKET_SHA y AUTH_SHA
verificados, y una funcion de observacion que no concede autoridad:

```bash
observe_trial() {
  [[ "$RUN" =~ ^[1-9][0-9]*$ ]] || return 2
  sudo systemd-run --quiet --wait --pipe --collect --service-type=exec \
    --unit="stateoftheart-observe-${RUN}-$(date +%s%N)" \
    -p User=stateoftheart-worker -p Group=stateoftheart-runtime -p UMask=0007 \
    -p RuntimeMaxSec=15s -p TimeoutStopSec=1s -p KillMode=control-group -p KillSignal=SIGKILL \
    -p NoNewPrivileges=yes -p CapabilityBoundingSet= -p AmbientCapabilities= \
    -p ProtectSystem=strict -p "ReadWritePaths=/var/www/stateoftheart/shared/storage" \
    -p "EnvironmentFile=/etc/stateoftheart/document-${RUN}.env" \
    --setenv="PGOPTIONS=-c client_connection_check_interval=250ms -c application_name=sota:step:$RUN:observe" \
    /usr/bin/php "$APP/artisan" file-search:trial-observe \
    "$AUTH/packet.json" --sha256="$PACKET_SHA" --authorization-hash="$AUTH_SHA" "$@"
}
```

En la misma sesion supervisada, definir el envoltorio finito siguiente. Solo
invoca acciones existentes; no consulta ni decide transiciones por su cuenta.
Las acciones locales omiten LoadCredential: conservan opt-in/configuracion y
permiso firmado, pero no necesitan API key. Prepare/cleanup si la necesitan;
los dos daemons conservan su LoadCredential obligatorio:

```bash
trial_step() {
  local action="$1" token
  local -a credential=()
  shift
  [[ "$RUN" =~ ^[1-9][0-9]*$ ]] || return 2
  case "$action" in
    prepare|cleanup) credential=(-p LoadCredential=gemini-api-key:/etc/stateoftheart/gemini-api-key) ;;
    products|recover|science-recover|stop|revoke|cut-a|cut-b) ;;
    *) return 2 ;;
  esac
  token=$(tr -d "-" </proc/sys/kernel/random/uuid) || return
  token=${token:0:24}
  [[ "$token" =~ ^[a-f0-9]{24}$ ]] || return 2
  sudo systemd-run --wait --pipe --collect --service-type=exec \
    --unit="stateoftheart-trial-${token}" \
    -p User=stateoftheart-worker -p Group=stateoftheart-runtime -p UMask=0007 \
    -p RuntimeMaxSec=90s -p TimeoutStopSec=1s -p KillMode=control-group \
    -p KillSignal=SIGKILL -p SendSIGKILL=yes -p Restart=no \
    -p NoNewPrivileges=yes -p CapabilityBoundingSet= -p AmbientCapabilities= \
    -p ProtectControlGroups=yes -p ProtectKernelTunables=yes -p ProtectKernelModules=yes -p Delegate=no \
    -p ProtectSystem=strict -p PrivateTmp=yes -p "WorkingDirectory=$APP" \
    -p "EnvironmentFile=/etc/stateoftheart/document-${RUN}.env" \
    -p "ReadWritePaths=/var/www/stateoftheart/shared/storage $AUTH/state.jsonl" \
    "${credential[@]}" \
    --setenv=APP_ENV=production \
    --setenv="PGOPTIONS=-c client_connection_check_interval=250ms -c application_name=sota:step:$RUN:$action" \
    /usr/bin/php "$APP/artisan" file-search:trial-work --operator=stateoftheart-worker --action="$action" "$@"
}
```

PGOPTIONS se limita al CLI efimero (no a FPM ni al servidor global); comprobar
en preflight su ajuste de sesion (postgres_check=250ms en observe_trial) y etiqueta antes de confiar en su terminacion.
Es un valor de conexion libpq: [documentacion PostgreSQL 18](https://www.postgresql.org/docs/18/libpq-envars.html).
Comprobar tambien ausencia de backends sota:step:RUN: tras cada paso terminado.
No se usa ese timeout como evidencia de reserva/job nativo.

Las unidades efimeras acotan el CLI bloqueado; no sustituyen las dos unidades
notify del daemon. No ejecutar PHP como root ni usar un daemon general.

Acciones exactas supervisadas (usar trial_step para el CLI acotado):

```bash
trial_step prepare
sudo systemctl start "stateoftheart-document@$RUN.service"
observe_trial
sudo systemctl show --all "stateoftheart-document@$RUN.service" -p Result -p ExecMainStatus -p MainPID -p ControlGroup -p InvocationID
```

Esperar documental ready, corte A valido y checkpoint ready_for_science; seguir
observando durante toda la ejecucion y respetar wait_seconds/next_action_at.
Detener unidad documental ANTES de iniciar ciencia, confirmar cgroup vacio,
backend ausente y lock disponible; detener un daemon idle tras job processed
no es cancelacion de una llamada remota. No matar un job activo para transicionar.
Si termina exit=0 sin estado esperado, parar/investigar, no arrancar la siguiente.

```bash
sudo systemctl start "stateoftheart-science@$RUN.service"
observe_trial
```

Solo ready_for_products, sin incertidumbre/consumos inesperados y con finalizacion
canonica permite generar productos. Conservar y verificar DOCX/HTML/JSON antes
de iniciar limpieza; no regenerarlos despues del corte B sin revisar su fuente.

```bash
trial_step products
observe_trial --verify-products
sudo systemctl stop "stateoftheart-science@$RUN.service"
```

Confirmar ambos servicios inactivos, MainPID=0, cgroup vacio, backends sota:d:RUN:
y sota:s:RUN: ausentes y leases/liberacion de locks. Consultar la ultima fila del
diario protegido para contar preparacion/science/cleanup y comparar reservas
canonicas, presupuestos y ficha antes de cada fase. Nunca usar un contador
reiniciado como presupuesto nuevo. Si ciencia falla/queda incierta: no products
como prueba de exito ni reenvio; preservacion, stop/science-recover/recover SOLO
con muerte/lease/recibo comprobados, por el procedimiento existente.

La persona debe confirmar expresamente run y consentimiento de chunks:

```bash
if trial_step cleanup --allow-document-chunks --confirm-run="$RUN"; then STEP_EXIT=0; else STEP_EXIT=$?; fi
observe_trial --verify-products
```

Si cleanup queda pending/running, esperar al next_action_at y repetir UN paso,
con --resume (mantener --allow-document-chunks --confirm-run). Un exit=1 puede
representar pending; consultar estado antes de decidir, nunca ignorar errores
ni crear un bucle de reenvio. Un exit=0 puede ser advanced, tampoco cierre.
Detenerse ante halt, needs_review, expiracion, recibo ausente, resultado remoto
incierto o agotamiento de reserva; no forzar limpieza concurrente con llamadas
ambiguas. No cambiar ventanas ni emitir otro permiso para evadirlo.

Cierre: checkpoint closed, cleaned_at, B encadenado a A, inventario vacio,
store/documentos ausentes segun evidencia, permiso revoked y productos verificados.
El observador declara os_termination_verified=false: comprobar muerte del SO,
backends/locks y custodia por separado. Archivar y completar la ficha; solo
entonces otro corpus con nuevo run/KEY/permiso/diario/presupuesto.

Para el primer corpus cargado por WEB no usar export-corpus: exige recibo de
ingesta CLI. No reimportar ni fabricar ese recibo. Ver
[ruta web y custodia administrativa](HABILITACION_GEMINI_SUPERVISADA.md#carga-web-y-exportacion-del-primer-corpus).
La descarga normal DOCX/HTML/JSON usa autenticacion/propietario por HTTPS.
Cortes, recibos y ledger se extraen administrativamente de storage privado,
cifrados, sin cambiar permisos ni crear rutas publicas. Como Instance Connect
no transfiere binarios al navegador, preparar antes un canal externo autenticado
aprobado para el backup cifrado; si no existe, la custodia externa sigue bloqueada.
No instalar clientes adicionales ni publicar un backup por comodidad.

## Presupuestos y tiempos para siete PDF

| Fase        | Recorrido ideal                                                  | Limite propuesto / condicion                                             |
| ----------- | ---------------------------------------------------------------- | ------------------------------------------------------------------------ |
| Preparacion | 1 store + 14 subidas + 7 lecturas + 2 C6 = 24                    | 86; asincronia comun con una operacion por PDF: 31                       |
| Ciencia     | 7 F2.4 + 7 P1 + P2/P3/P4/P5/P6 = 19                              | 19 exactas, sin margen de reenvio                                        |
| Limpieza    | GET store + 7 GET/DELETE/GET + LIST + DELETE store + GET404 = 25 | 40; diez paginas elevarian minimo a 34, deja 6 para lecturas adicionales |

Preparacion con doce lecturas por PDF y reserva C6 de 1+10+4 llega a 114: 86
no garantiza ese extremo. No reducir aserciones/pacing ni ampliar automaticamente.
El operador debe aceptar que un corpus lento puede quedar en revision y requerir
resolucion controlada, sin avance a otros corpus. Las reservas firmadas son
limites de solicitudes, NO garantia de cuota/gratuidad ni un tope monetario.

Con 24+19+25=68 solicitudes y pacing >=20 s despues de cada fin anterior,
el suelo teorico de separacion global es (68-1)_20=1340 s (~22 min 20 s),
antes de sumar latencias, carga/indexacion, trabajo local y decisiones humanas.
Con 31+19+25=75, ~24 min 40 s de separacion. No son mediciones reales.
Ventanas maximas 7200/3600/4200 s suman 4 h 10 min, NO duracion esperada.
25 corpus secuenciales consumen al menos ~9 h 18 min solo de pacing ideal,
mas operacion/latencias/custodia; no se promete completar 25 en ese tiempo.
Ademas, 25_(24+25)=1225 operaciones documentales/limpieza, con capacidad
compartida 126/15000 s, exigen como cota agregada optimista al menos nueve
ventanas completas: 37 h 30 min, ignorando pacing, reservas de preparacion,
latencias y decisiones. No es un calendario alcanzable garantizado. Esperar
capacidad completa entre todos los corpus es mas lento; no se promete una
serie de 25 en 48 horas con esta politica. Hace falta decidir su calendario
tras el primer ensayo; ninguna ampliacion de presupuesto esta autorizada aqui.
375000 bytes/solicitud, estimador 125000 tokens y 64 MiB logicos permanecen
intactos; un PDF que cumpla volumen no garantiza que su respuesta real cumpla
esquema ni tenga validez cientifica. Registrar/evaluar resultados reales aparte.

## Habilitacion posterior: diseno sin modificar barreras

1. Boundary 15/15, blocked 3/3 y scientific 5/5 recibidos; conservar
   full/funcional automaticos al integrar. No repetir scopes manualmente
   sin cambios que los afecten. Ver SHAs y limites de evidencia en ESTADO_ACTUAL.
2. Preparar release candidata inactiva con Composer lock/parche exactos y artefacto frontend del mismo SHA,
   transporte cerrado. Instalar y acreditar identidades/permisos/unidades mediante
   [preflight aislado](PREFLIGHT_EC2_SUPERVISADO.md), con autorizacion aparte.
3. Obtener evidencia EC2 suficiente ANTES de cambiar la constante. Revisar
   generacion/custodia offline de autoridad, pin SHA256 de PEM exacto, proyecto,
   politica/bytes reales y opt-in root-owned cerrado. Ninguna clave se genera hoy.
4. Un unico incremento posterior cambia pin y aprobacion Linux con la evidencia;
   configura lectura desde ruta fija protegida y opt-in CLI explicito cerrado
   por defecto. No depender de una variable .env para aprobar Linux. El worker
   no puede escribir codigo, configuracion ni los ejecutables que lo supervisan.
   El proyecto/politica/perfil protegidos deben coincidir exactamente con firma,
   incluyendo perfil documental 5/15 y entrada canonica. No habilitar transporte
   web ni workers generales. La API key futura se entrega al CLI por entorno
   protegido, nunca al firmador ni al repositorio.
5. CI del incremento, revision y preparacion de release final; comprobar que
   respecto a candidata solo cambia el incremento revisado; fijar su SHA en los
   drop-ins de la instalacion existente con backup/copia externa previos.
   Promover current solo con autorizacion, controles y artefacto final verificado.
   Reusar pruebas vigentes segun impacto; verificar las barreras finales antes
   del opt-in individual. Preparar candidata no exige desplegarla como activa.

Permanecen false/empty las constantes actuales y allow_real=false. La plantilla
no modifica config, no habilita los gates y no constituye politica aprobada.
La instalacion administrativa, preflight EC2, permisos y unidades privadas,
backup/migraciones pendientes, autoridad/pin/config y cada permiso/consentimiento
real requieren autorizacion posterior; publicar esta rama no los autoriza.

## Validacion del incremento

Solo datos/clave ficticios, HTTP cerrado y stateoftheart_testing; resultados
finales y limitaciones se registran en ESTADO_ACTUAL. No se ejecutan scopes Linux
ni AWS desde este worktree. Las sondas nativas se entregan con sintaxis/formato
verificados; requieren ejecucion Ubuntu/EC2 antes de atribuirles conformidad.
La implementacion reutiliza coordinadores, locks, perfiles, firma y productos;
no cambia P1-P6, tiempos, modelos, presupuestos ni lockfiles/dependencias.
