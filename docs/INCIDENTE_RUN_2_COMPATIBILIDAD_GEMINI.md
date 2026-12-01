# Incidente run 2: compatibilidad de upload y cierre administrativo

Base original: `main ce3deb72eb1fbf6e1eb1c027044abdc293765bd6`.
Rama web preservada: `ca3dcc669dde3b338a1c883627bc1d5d1353d1a7`.
Implementacion y pruebas locales autorizadas el 1 de diciembre de 2026.
Publicacion, despliegue, operaciones AWS y HTTP autentico requieren autorizacion
posterior. Los bloques de este documento NO se han ejecutado en AWS.

## Causa y correccion acotada

`operation()` convertia done ausente a false y rechazaba cualquier response
cuando done era false. El run 2 acredita done AUSENTE, no null explicito;
response objeto con parent exacto y documentName completo valido. Se admite
esa variante solo para una operacion `/upload/operations/` del mismo almacen,
sin campo error. Null/false explicitos con response siguen rechazados.
`donePresent` conserva la distincion en el DTO; done sigue false.

Se conservan las dos identidades en las columnas existentes. finish_upload queda
awaiting_remote, sin provider_state/active_at. Los GET de operacion prosiguen
hasta done=true; una respuesta pendiente posterior sin documentName no borra la
identidad. Un cambio de operacion o documento requiere revision, incluso si el
nuevo documento pertenece al mismo almacen. Solo despues se consulta el documento
y se exige STATE_ACTIVE. C6 y limpieza mantienen su procedencia existente.
No hay inferencia de exito por HTTP 200, response o done ausente, ni reenvio del POST.
El evento operation_shape por si solo es diagnostico; comprobar awaiting_remote
y ausencia de malformed_response antes de continuar los GET.

La ruta actual del gateway es exactamente `GET /v1beta/{operation.name}`;
con el nombre observado resulta
`/v1beta/fileSearchStores/{store}/upload/operations/{operation}`. No se cambia.
Fuente: [indice oficial](https://aistudio.google.com/api-reference/file-search/file-search-stores).
La [referencia de upload](https://aistudio.google.com/api-reference/file-search/file-search-stores/upload-to-file-search-store)
define done=true como terminado. Los conversores oficiales
[JavaScript](https://github.com/googleapis/js-genai/blob/main/src/converters/_operations_converters.ts)
y [Python](https://github.com/googleapis/python-genai/blob/main/google/genai/_operations_converters.py)
conservan response independientemente de done y no infieren true.
Si el GET autentico omite done indefinidamente, se agotan los limites y se para;
esta correccion no inventa una alternativa terminal.

## Evidencia y limites conocidos

Recibido del responsable: create_store/start_upload confirmed; finish_upload
HTTP 200 uncertain; nueve filas 34..42; raiz finish 38, incertidumbre 42,
run_document_id 8; tres consumos; diario secuencia 6; proveedor store_uncertain;
workers inactivos, sin jobs ni reservas. El run 1 esta cerrado administrativamente.
No se ha inspeccionado AWS durante este incremento.

La revision local de storage/logs/laravel.log no encontro eventos run=2 ni nombres
completos asociados. El directorio privado de validacion contenia el expediente
del run 1, no un expediente autentico del run 2. Los logs saneados del gateway
solo guardan forma/tipos/longitudes. Como el parser fallo antes del DTO, este
flujo no persiste el nombre recibido. No se puede reconstruir desde 116/40.
El inspector remoto posterior revisa documento y observaciones persistidas:
`recorded_operation_names` es la lista de candidatos validos bajo el almacen.
Si esta vacia, documentar operacion original no recuperable y continuar el cierre.
Si aparece un candidato, conservar su fuente y revisarlo privadamente; este
procedimiento de ocho solicitudes NO incluye un GET de operacion adicional.
No ejecutar consultas extra sin aprobar y contabilizar su evidencia por separado.

Se descarta reanudar cientificamente el run 2. RSA firma purpose+manifest;
release_sha pertenece al packet aprobado por hash. No editar ninguno de estos
artefactos ni ejecutar codigo corregido atribuyendolo a ce3deb7. El siguiente
ensayo requiere nueva release/opt-in y paquete individual nuevo. Puede reutilizar
los siete originales locales verificados; no se necesita volver a importarlos.

## Cierre reutilizado y capacidad

El mismo nucleo admite solo descriptores 1 y 2; los comandos siguen separados:
`file-search:close-run-one` conserva su interfaz y archivo original;
`file-search:close-run-two` usa `/etc/stateoftheart/incidents/run-2`.
La compatibilidad de run 1 y su recibo no cambian. El descriptor 2 exige ademas
la topologia 34..42, raiz 38, observacion 42 y primer documento 8.
Antes de cerrar verifica firma historica (sin renovar), cuerpos, hashes,
propietario/corpus, diario, colas y leases, unidades detenidas y lock fisico.
Un cierre anterior solo se exceptua si su archivo completo vuelve a verificarse.

Se anaden 24 filas retrospectivas por ocho solicitudes administrativas y se
conservan byte a byte las nueve originales y el diario. Run/preparacion/ciencia
no enviada se cancelan; no se marca cleanup completed, cleaned_at ni corte B.
No se fabrican confirmaciones del finish original. Los documentos mantienen su
incertidumbre. El comando de importacion no hace HTTP ni usa una API key.

`--inspect` informa capacidad con las mismas reglas que admision: cuenta raices,
no observaciones; reservas sin resolver nunca caducan; solicitudes cerradas se
cuentan en su ventana. La importacion cuenta los ocho consumos desde su fecha
local, conservadoramente. Las politicas no se alteran. Si ambos incidentes y
sus ocho solicitudes respectivas estan en la ventana y no hay mas consumo:
22 raices contadas, dos sin resolver; con 126/15000 y reserva 40 quedan **64**
solicitudes ordinarias y **104** compartidas. Despues de envejecer las cerradas,
las dos inciertas siguen contando: no hay reembolso. Los valores reales deben
salir del inspector, incluyendo cualquier solicitud administrativa previa extra.
El presupuesto firmado de un ensayo no garantiza disponibilidad compartida.

## Secuencia EC2 minima posterior a autorizacion

Mantener el lock administrativo existente de instalacion de permisos durante
todo el cierre. Usar respaldo vigente y release revisada inmutable. Mantener
inactivas unidades document@2 y science@2, MainPID=0/cgroups vacios, cero jobs,
leases y backends etiquetados; comprobar tambien ausencia de otros workers del
proveedor. No ejecutar PHP de aplicacion como root. No iniciar el siguiente run.
Aprobar separadamente exactamente ocho solicitudes: seis GET/LIST y dos DELETE,
20 segundos despues de cada respuesta, sin retries ni POST. Una llamada fallida,
status inesperado o resultado incierto obliga a parar y conservar lo recibido.
No repetir bloques para sobrescribir evidencia ni ocultar solicitudes adicionales.

### 1. Inspeccion local y tres lecturas remotas

En la shell del administrador, fijar solamente las tres rutas siguientes.
PACKET es el original aprobado del run 2, no uno regenerado. STAGED debe ser
una carpeta NUEVA privada del operador; el inspector escribe datos privados.

```bash
set -euo pipefail
set +x
umask 0077
TASK_APP=/var/www/stateoftheart/releases/SHA_REVISADO
STAGED=/ruta/privada/nueva-run-2
PACKET=/ruta/privada/packet-original-run-2.json
mkdir "$STAGED"
sudo -u stateoftheart-worker -g stateoftheart-runtime /usr/bin/php "$TASK_APP/artisan" \
  file-search:close-run-two --inspect > "$STAGED/inspect.json"
STORE=$(/usr/bin/php "$TASK_APP/ops/run-two-incident.php" store "$STAGED")
```

Cotejar run=2, nueve filas, almacen con la evidencia original, primera entrada 8,
preparacion needs_review y capacidad compartida posterior a ocho solicitudes.
Revisar recorded_operation_names; no adivinar ninguno. El resultado de capacidad
es una fotografia, no una reserva nueva. Aprobar el gasto administrativo antes
del bloque siguiente. La credencial se lee solo en la shell administrativa,
nunca se pasa por argumentos, se copia al expediente ni se muestra.

```bash
IFS= read -r INCIDENT_KEY < <(sudo cat /etc/stateoftheart/gemini-api-key) || test -n "${INCIDENT_KEY:-}"
trap 'unset INCIDENT_KEY' EXIT
incident_request() {
  local index="$1" method="$2" resource="$3" expected="$4" status at
  if [ -n "${INCIDENT_LAST_END:-}" ]; then sleep 20; fi
  test ! -e "$STAGED/evidence-$index.json"
  test ! -e "$STAGED/http-$index.json"
  at=$(date -u +'%Y-%m-%dT%H:%M:%SZ')
  status=$(curl --silent --show-error --request "$method" \
    --proto '=https' --http1.1 --retry 0 --connect-timeout 5 --max-time 15 \
    --max-filesize 1048576 --header @/dev/fd/3 \
    --output "$STAGED/evidence-$index.json" --write-out '%{http_code}' \
    "https://generativelanguage.googleapis.com/v1beta/$resource" \
    3< <(printf 'x-goog-api-key: %s\n' "$INCIDENT_KEY"))
  printf '{"at":"%s","status":%s}\n' "$at" "$status" > "$STAGED/http-$index.json"
  INCIDENT_LAST_END=1
  test "$status" = "$expected"
}
incident_request 0 GET "$STORE" 200
incident_request 1 GET "$STORE/documents?pageSize=20" 200
DOCUMENT=$(/usr/bin/php "$TASK_APP/ops/run-two-incident.php" identify "$STAGED")
incident_request 2 GET "$DOCUMENT" 200
/usr/bin/php "$TASK_APP/ops/run-two-incident.php" verify-document "$STAGED"
```

PARAR y revisar el estado autentico de evidence-2, nombre, correlacion, bytes y
MIME. identify exige inventario completo de una entrada sin nextPageToken y
pertenencia exacta al almacen; no borra nada. verify-document conserva la exigencia STATE_ACTIVE del cierre anterior; no
acredita ciencia. Si el estado es otro, conservar el GET como diagnostico y parar
este procedimiento; no forzar un recibo de cierre ni repetir solicitudes.
Si hay mas documentos, paginacion o discrepancias, parar sin DELETE.

### 2. Eliminar exclusivamente el documento y comprobar inventario vacio

Solo despues del consentimiento administrativo individual para este documento:

```bash
incident_request 3 DELETE "$DOCUMENT?force=true" 200
incident_request 4 GET "$DOCUMENT" 404
incident_request 5 GET "$STORE/documents?pageSize=20" 200
/usr/bin/php "$TASK_APP/ops/run-two-incident.php" verify-absence "$STAGED"
```

PARAR: confirmar NOT_FOUND autentico y lista vacia sin paginacion. No considerar
403, fallo de red o ausencia de cuerpo como ausencia del recurso.

### 3. Eliminar el almacen vacio sin force y preparar el recibo offline

Solo despues del consentimiento administrativo individual para este almacen:

```bash
incident_request 6 DELETE "$STORE?force=false" 200
incident_request 7 GET "$STORE" 404
unset INCIDENT_KEY
AUTH=/etc/stateoftheart/file-search-trial
for name in approved.json approved.sha256 authority.pub state.jsonl; do
  sudo install -o "$(id -u)" -g "$(id -g)" -m 0600 "$AUTH/$name" "$STAGED/$name"
done
cp --no-clobber -- "$PACKET" "$STAGED/packet.json"
test "$(sha256sum "$STAGED/approved.json" | cut -d ' ' -f1)" = "$(tr -d '\r\n' < "$STAGED/approved.sha256")"
CLOSURE_SHA=$(/usr/bin/php "$TASK_APP/ops/run-two-incident.php" receipt "$STAGED" "$(id -un)")
```

Revisar los ocho status/cuerpos, el hash exacto del recibo, hashes del permiso,
packet y diario contra los originales. El helper no arranca Laravel ni hace HTTP;
rehusa sobrescribir closure.json. El importador verifica firma y expediente.
No truncar ni quitar append-only al diario activo. No publicar estos archivos.

### 4. Custodia root-owned e importacion local

Tras aprobar el hash exacto, instalar un archivo NUEVO sin sobrescribir run 1:

```bash
ARCHIVE=/etc/stateoftheart/incidents/run-2
sudo test ! -e "$ARCHIVE"
sudo install -d -o root -g stateoftheart-runtime -m 0750 "$ARCHIVE"
for name in approved.json approved.sha256 packet.json authority.pub state.jsonl closure.json inspect.json; do
  sudo install -o root -g stateoftheart-runtime -m 0640 "$STAGED/$name" "$ARCHIVE/$name"
done
for index in 0 1 2 3 4 5 6 7; do
  for prefix in evidence http; do
    sudo install -o root -g stateoftheart-runtime -m 0640 "$STAGED/$prefix-$index.json" "$ARCHIVE/$prefix-$index.json"
  done
done
sudo chattr +a "$ARCHIVE/state.jsonl"
sudo systemd-run --wait --pipe --collect --service-type=exec \
  --unit="stateoftheart-admin-close-$(date +%s)" \
  --uid=stateoftheart-worker --gid=stateoftheart-runtime \
  -p NoNewPrivileges=yes -p CapabilityBoundingSet= -p AmbientCapabilities= \
  -p ProtectSystem=strict -p PrivateTmp=yes -p UMask=0007 \
  -p KillMode=control-group -p RuntimeMaxSec=60 \
  -p "ReadWritePaths=/var/www/stateoftheart/shared/storage" \
  --working-directory="$TASK_APP" /usr/bin/php "$TASK_APP/artisan" \
  file-search:close-run-two --receipt-sha256="$CLOSURE_SHA" --confirm="CLOSE-RUN-2:$CLOSURE_SHA"
```

Exigir archive_verified=true, administratively_closed=true, run_status y
preparation cancelled, cleanup_status not_requested, cleaned_at null,
provider_pause_code null, lease_active=false, provider_busy=false, queued_jobs=0
y 33 filas del run 2. science_requests_reserved debe ser cero o null si no habia
procesamiento cientifico. Verificar hashes de las filas 34..42 y diario antes/despues. Run 1 conserva
sus 33 filas y archivo original. Revisar capacidad real tras la importacion.
El cierre local es idempotente; un fallo no autoriza repetir HTTP.

### 5. Retirar el permiso activo antiguo e iniciar otro ensayo

Mantener lock y workers parados. Tras cotejar el archivo protegido y consentimiento
administrativo separado, custodiar los inodes originales del directorio completo:

```bash
sudo test ! -e "$ARCHIVE/originals"
sudo install -d -o root -g root -m 0700 "$ARCHIVE/originals"
sudo mv -T -- "$AUTH" "$ARCHIVE/originals/authority-directory"
sudo install -d -o root -g stateoftheart-runtime -m 0750 "$AUTH"
sudo install -o root -g stateoftheart-runtime -m 0640 "$ARCHIVE/authority.pub" "$AUTH/authority.pub"
sudo lsattr "$ARCHIVE/originals/authority-directory/state.jsonl"
sudo sha256sum "$ARCHIVE/originals/authority-directory/state.jsonl" "$ARCHIVE/state.jsonl"
```

Exigir hashes iguales, diario append-only intacto y archivo del run 1 conservado.
No reusar diarios ni presupuestos. Preparar el siguiente run/paquete sobre la
release corregida y su habilitacion FPM especifica; firma individual nueva.
Usar los jobs individuales existentes para acreditar upload, GET de operacion
y STATE_ACTIVE del primer PDF; luego continuar el mismo corpus/permiso.
No renovar relojes durante la revision humana ni abrir ciencia antes de C6/A.

## Validacion local e integracion web

Resultados de la suite completa directamente afectada: **238 pruebas, 5229
aserciones, todas correctas**, 734.504 segundos. Incluye gateway, diagnostico,
preparacion documental, inventario, limpieza y cierres 1/2. La seleccion final firmada/integrada:
**12 pruebas, 155 aserciones, todas correctas**, 571.141 segundos. Repite los dos
casos del cierre 2 con sus ultimos negativos; no sumar como casos independientes.
Incluye diario manipulado, revocacion, transporte real cerrado, upload incierto,
flujo existente de cinco documentos con P1-P6/productos/A/B y el corpus de siete
con tres GET de operacion por PDF: 45 solicitudes de preparacion, C6/A y 25 de
limpieza hasta B, sin repetir finish_upload. En este ultimo se cancela ciencia
waiting sin enviarla; no se presenta como siete resultados cientificos.
En conjunto se cubren 248 casos distintos. El ultimo ajuste del inspector
expone estados, pausa, leases, jobs y reservas sin SQL manual adicional:
**6 pruebas de cierre, 123 aserciones**, todas correctas, 18.011 segundos;
son casos repetidos, no se suman a los 248. PHPStan y Pint se recomprobaron.

La fixture reproduce exactamente la forma recibida y longitudes 116/108/40;
los valores son ficticios. Se cubren pendientes sucesivos, ausencia posterior
de identidad, true posterior, conflictos de identidad, rutas exactas, 12 polls,
plazo documental y no repeticion de finish_upload. Los negativos administrativos
incluyen firma/diario/cuerpos/historia alterados, cruces entre incidentes, archivo
previo manipulado, inventario nulo y estado pendiente antes del borrado.

Pint sobre los 13 archivos PHP afectados, formato Markdown/enlaces y seis
bloques Bash comprobados sin ejecutarlos. PHPStan nivel 7 sobre siete archivos
productivos, incluido el helper offline: sin errores en la ultima comprobacion.
Los fallos iniciales investigados fueron una relacion Eloquent antigua retenida
por la fixture y una lectura string|false del helper; se corrigieron sin ampliar
permisos, suprimir errores ni debilitar validadores.
Artefactos saneados privados en
`storage/app/private/integration-validation/run-2-compatibility/`.
No son evidencia autentica de Gemini ni validacion de terminacion Linux.

El nucleo candidato no diverge en la rama web acreditada. Tras revision y
publicacion autorizadas, integrar el cambio de main una sola vez en esa rama,
conciliar ESTADO_ACTUAL y ejecutar sus regresiones. No actualizar su worktree,
rama o CI durante este incidente. Publicacion/despliegue/cierre real y posterior
integracion web son acciones pendientes de autorizacion independiente.

## Publicacion e integracion consolidadas autorizadas

El responsable autorizo commit/push y merge web en main el 1 de diciembre.
Correccion publicada: 71beff9bdba3f433eb745cbadd48895d65a93e31.
La integracion toma ca3dcc669dde3b338a1c883627bc1d5d1353d1a7 sin modificar
su rama/worktree. Solo ESTADO_ACTUAL presenta conflicto de contenido.
Se conserva el historico anterior; las restricciones de publicacion del apartado
previo quedan sustituidas por esta autorizacion. AWS, borrados y Gemini real
siguen pendientes de autorizacion independiente. Exigir ambos CI completos y
artefacto frontend del SHA consolidado, aplicar la migracion web aditiva y seguir
este mismo procedimiento de cierre. Despues crear un run y firma nuevos del SHA
final, con los controles del [inicio web supervisado](INICIO_WEB_SUPERVISADO.md).
