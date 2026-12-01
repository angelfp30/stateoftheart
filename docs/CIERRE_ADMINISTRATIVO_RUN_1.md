# Cierre administrativo del run 1 y diagnostico del upload

Base: 2c4d05610b5514e7df0efe72c722c371a67ed0de. Implementacion local para revision;
no autoriza ejecucion de comandos remotos ni transporte. No modifica Poppler,
P1-P6, modelos, productos, contratos RSA, cuotas, ventanas o presupuestos.

## Resultado y limites del cierre

`file-search:close-run-one` no hace HTTP ni usa una API key o el opt-in del ensayo.
Acepta solo run 1 y su archivo administrativo protegido, independiente de la
vigencia del permiso. Verifica la firma original solo como procedencia historica
con `allowExpired`; no instala ni reactiva esa autorizacion.

Requiere: siete entradas canonicas, tres intents originales, ultimos resultados
confirmed/confirmed/uncertain, nueve filas originales intactas, diario de siete
filas y tres consumos, nada de ciencia enviada, sin jobs/leases/busy token,
ambas unidades detenidas y lock fisico disponible. Bloquea si hay otro intent
sin resolver del mismo proveedor. La firma, hashes, identidad y todos los
cuerpos de evidencia se verifican antes de modificar la BD.

El archivo root-owned demuestra una decision administrativa humana: el comando
no afirma haber realizado sus GET/DELETE. Los ocho HTTP deben proceder del
operador autorizado y verificarse antes de instalar el archivo. No aceptar una
declaracion sin las capturas originales. Un 404 debe ser NOT_FOUND autentico,
no un fallo de red, credencial o permisos.

Al cerrar se cancelan run/preparacion y ciencia aun no enviada. Los documentos
conservan sus diagnosticos; remote_operation_name sigue ausente y finish_upload
sigue uncertain. Se conserva el diario original byte a byte. No se declara
cleanup completed, cleaned_at ni corte B. El marcador local es
`administratively_closed_run_1`; la plataforma no presenta un resultado exitoso.

Se importan ocho solicitudes administrativas como eventos retrospectivos
`administrative_evidence_imported`, nunca como confirmacion del upload original.
Se anaden 24 filas (intent/dispatched/confirmed), dejando intactas las primeras
nueve. Sus timestamps son de importacion; los tiempos remotos y la procedencia
estan en el expediente. Las ocho solicitudes cuentan conservadoramente en la
capacidad compartida desde su importacion. Los tres consumos firmados no se
reembolsan; la capacidad 126/15000 y la reserva de limpieza no cambian. Cualquier
GET administrativo previo adicional tambien debe considerarse al aprobar el
consumo del proveedor; no se declara representado si no forma parte del archivo.

Preparacion de otro paquete y limpieza de otro run admiten esta unica excepcion
solo si el run 1 esta cancelado y se verifica de nuevo el archivo protegido y su
historial importado. Un marcador aislado, archivo perdido/alterado o cualquier
otro run incierto siguen bloqueando. Conservar ese archivo permanentemente.

## Procedimiento EC2 posterior a revision y autorizacion

No ejecutar todavia. Usar la release revisada inmutable, permisos existentes y
respaldo actualizado. No ejecutar codigo como root. Un administrador mantiene
el lock existente de instalacion de permisos durante todo el procedimiento.
No arrancar workers ni firmar el siguiente run mientras se resuelve este cierre.

1. Inspeccionar ambas unidades: MainPID=0, cgroups sin procesos; cero backends
   PostgreSQL etiquetados, jobs y leases. No basta exit=0. Confirmar en el
   inventario completo que solo existe el documento correlacionado recibido.
2. Desde la release nueva, obtener el hash del historial, sin HTTP:

```bash
TASK_APP=/var/www/stateoftheart/releases/SHA_REVISADO
sudo -u stateoftheart-worker -g stateoftheart-runtime /usr/bin/php "$TASK_APP/artisan" file-search:close-run-one --inspect
```

Guardar esta salida en la carpeta privada de trabajo del operador como
`inspect.json`. No contiene PDF ni credenciales. Cotejar run 1 y el almac?n con
la evidencia privada original, no con nombres escritos a mano de otro ensayo.

3. Aprobar separadamente un presupuesto administrativo de exactamente ocho
   solicitudes (dos DELETE exactos, seis GET), sin generaciones ni POST.
   Revisar cuotas y capacidad acumulada incluyendo los GET previos. No es una
   ampliacion del permiso del run 1 ni permite repetir uploads. Si una llamada
   falla, queda incierta, da un status inesperado o aparece otro documento,
   detenerse; no repetir automaticamente ni generar un recibo de cierre.
4. Crear una carpeta privada NUEVA para las capturas. El siguiente bloque se
   ejecuta por el administrador en su shell, sin xtrace ni registro de secretos.
   Reutiliza la credencial protegida existente sin imprimirla, copiarla a .env
   ni incluirla en argumentos del proceso. No ejecuta codigo de la aplicacion
   con privilegios. STAGED y los dos nombres se cotejan previamente con run 1.

```bash
set -euo pipefail
set +x
umask 0077
STAGED=/ruta/privada/nueva-del-incidente
STORE='RECURSO_STORE_EXACTO_DEL_RUN_1'
DOCUMENT='RECURSO_DOCUMENT_EXACTO_DEL_INVENTARIO'
mkdir "$STAGED"
IFS= read -r INCIDENT_KEY < <(sudo cat /etc/stateoftheart/gemini-api-key) || test -n "${INCIDENT_KEY:-}"
trap 'unset INCIDENT_KEY' EXIT
incident_request() {
  local index="$1" method="$2" resource="$3" expected="$4"
  local status at
  if [ -n "${INCIDENT_LAST_END:-}" ]; then sleep 20; fi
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
incident_request 2 GET "$DOCUMENT" 200
```

PARAR aqui y cotejar evidence-0/1/2: almac?n exacto; una sola entrada y sin
nextPageToken; nombre, displayName=soa-correlation_key, bytes del primer original,
MIME application/pdf y STATE_ACTIVE. Si no coincide todo, NO ejecutar DELETE.
Tras consentimiento administrativo individual continuar en la MISMA shell:

```bash
incident_request 3 DELETE "$DOCUMENT?force=true" 200
incident_request 4 GET "$DOCUMENT" 404
incident_request 5 GET "$STORE/documents?pageSize=20" 200
```

PARAR y verificar ausencia NOT_FOUND exacta y lista vacia sin nextPageToken.
Solo entonces, sin force sobre el almac?n:

```bash
incident_request 6 DELETE "$STORE?force=false" 200
incident_request 7 GET "$STORE" 404
unset INCIDENT_KEY
```

Verificar evidence-7 NOT_FOUND; conservar tambien los ocho status y timestamps.
DELETE local o termino de una unidad no prueban cancelacion remota: aqui se
acredita ausencia final observada. Un status de error inesperado exige revision.
Estos bloques NO deben concatenarse saltando las dos decisiones humanas.

5. Copiar sin modificar a STAGED los originales del permiso: approved.json,
   packet.json, authority.pub y state.jsonl (ademas de approved.sha256 para
   custodia). Cotejar los hashes con /etc/stateoftheart/file-search-trial y con
   la ficha firmada. No editar ni quitar append-only al diario activo para
   preparar estas copias. Copiar inspect.json. No guardar la API key en STAGED.
6. Generar el recibo offline con este bloque PHP; no arranca Laravel ni HTTP:

```bash
/usr/bin/php -r '
$d=$argv[1]; $load=fn($n)=>json_decode(file_get_contents($d."/".$n),true,32,JSON_THROW_ON_ERROR);
$i=$load("inspect.json"); $doc=$load("evidence-2.json");
$r=["version"=>1,"run"=>1,"provider_project_key"=>$i["provider_project_key"],"store"=>$i["store"],
"document"=>$doc["name"],"display_name"=>$doc["displayName"],"size_bytes"=>(int)$doc["sizeBytes"],
"mime_type"=>$doc["mimeType"],"actor"=>$argv[2],"authorization_sha256"=>hash_file("sha256",$d."/approved.json"),
"journal_sha256"=>hash_file("sha256",$d."/state.jsonl"),"operations_sha256"=>$i["operations_sha256"]];
$steps=[["GET",$r["store"],200],["LIST",$r["store"],200],["GET",$r["document"],200],
["DELETE",$r["document"],200],["GET",$r["document"],404],["LIST",$r["store"],200],
["DELETE",$r["store"],200],["GET",$r["store"],404]];
foreach($steps as $n=>[$method,$resource,$expected]){
$h=$load("http-".$n.".json"); if($h["status"]!==$expected){throw new RuntimeException("status");}
$r["steps"][]=["method"=>$method,"resource"=>$resource,"status"=>$h["status"],"at"=>$h["at"],
"evidence_sha256"=>hash_file("sha256",$d."/evidence-".$n.".json"),
"documents"=>$n===1?[$r["document"]]:[],"next_page_token"=>null,"force"=>false];
}
$b=json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
$f=fopen($d."/closure.json","xb"); if(!$f || fwrite($f,$b)!==strlen($b) || !fflush($f) || !fsync($f)){throw new RuntimeException("write");}
fclose($f); echo hash("sha256",$b),PHP_EOL;
' "$STAGED" "$(id -un)"
```

El generador NO sustituye el cotejo humano: el comando comprueba los cuerpos,
identidades y firma al aplicar el cierre. No convertir warnings o cuerpos vacios
no JSON en evidencia positiva. Si inspect.json se copio desde una consola,
conservar exclusivamente su objeto JSON sin mensajes adicionales.

7. Revisar y aprobar el hash exacto de closure.json. Instalar un archivo NUEVO:

```bash
ARCHIVE=/etc/stateoftheart/incidents/run-1
sudo test ! -e "$ARCHIVE"
sudo install -d -o root -g stateoftheart-runtime -m 0750 /etc/stateoftheart/incidents
sudo install -d -o root -g stateoftheart-runtime -m 0750 "$ARCHIVE"
for name in approved.json approved.sha256 packet.json authority.pub state.jsonl closure.json; do
  sudo install -o root -g stateoftheart-runtime -m 0640 "$STAGED/$name" "$ARCHIVE/$name"
done
for index in 0 1 2 3 4 5 6 7; do
  sudo install -o root -g stateoftheart-runtime -m 0640 "$STAGED/evidence-$index.json" "$ARCHIVE/evidence-$index.json"
  sudo install -o root -g stateoftheart-runtime -m 0640 "$STAGED/http-$index.json" "$ARCHIVE/http-$index.json"
done
sudo chattr +a "$ARCHIVE/state.jsonl"
sudo sha256sum "$ARCHIVE/closure.json" "$ARCHIVE/state.jsonl"
```

No sobrescribir un archivo previo ni ejecutar php/artisan como root. Mantener
el lock administrativo; comprobar padres root-owned sin escritura de grupo u
otros, lectura worker y rechazo de escritura. La raiz no debe ser symlink.

8. Aplicar el cierre local SIN LoadCredential, configuracion real ni permiso vigente:

```bash
CLOSURE_SHA=HASH_REVISADO_DE_CLOSURE_JSON
sudo systemd-run --wait --pipe --collect --service-type=exec \
  --unit="stateoftheart-admin-close-$(date +%s)" \
  --uid=stateoftheart-worker --gid=stateoftheart-runtime \
  -p NoNewPrivileges=yes -p CapabilityBoundingSet= -p AmbientCapabilities= \
  -p ProtectSystem=strict -p PrivateTmp=yes -p UMask=0007 \
  -p KillMode=control-group -p RuntimeMaxSec=60 \
  -p "ReadWritePaths=/var/www/stateoftheart/shared/storage" \
  --working-directory="$TASK_APP" /usr/bin/php "$TASK_APP/artisan" \
  file-search:close-run-one --receipt-sha256="$CLOSURE_SHA" --confirm="CLOSE-RUN-1:$CLOSURE_SHA"
```

Verificar salida administratively_closed=true, run/preparacion cancelled,
cleanup not_requested, cleaned_at null, science cancelled si existia, pausa
resuelta, 33 filas totales, nueve primeras y diario sin cambios. Conservar los
hashes antes/despues y custodiar externamente el archivo. Esta no es evidencia
cientifica ni un corte B. Un fallo revierte la transaccion y no autoriza reenvio.

9. Retirar administrativamente el permiso viejo de la ubicacion ACTIVA solo
   despues de este cierre y cotejo de sus copias protegidas. Preservar los
   originales y atributos en custodia; no truncar diarios ni reutilizarlos.
   Con el lock mantenido, ambas unidades inactivas y consentimiento separado,
   la excepcion a exigir corte B/revoked es exclusivamente este incidente
   administrativamente cerrado, no cualquier ensayo incierto. La instalacion
   del siguiente permiso sigue el procedimiento existente, que rechaza archivos
   activos previos. No alterar RSA ni reutilizar presupuestos.

Para preservar tambien los inodes y append-only originales, retirar el DIRECTORIO
completo (con unidades paradas), sin quitar +a ni truncar el diario. Su nuevo
padre 0700 impide al worker acceder al permiso retirado. El verificador utiliza
las copias readonly cotejadas del nivel superior del archivo:

```bash
AUTH=/etc/stateoftheart/file-search-trial
sudo test ! -e "$ARCHIVE/originals"
sudo install -d -o root -g root -m 0700 "$ARCHIVE/originals"
sudo mv -T -- "$AUTH" "$ARCHIVE/originals/authority-directory"
sudo install -d -o root -g stateoftheart-runtime -m 0750 "$AUTH"
sudo install -o root -g stateoftheart-runtime -m 0640 "$ARCHIVE/authority.pub" "$AUTH/authority.pub"
sudo lsattr "$ARCHIVE/originals/authority-directory/state.jsonl"
sudo sha256sum "$ARCHIVE/originals/authority-directory/state.jsonl" "$ARCHIVE/state.jsonl"
```

Mantener el lock administrativo, no sobrescribir destinos y comprobar igualdad
de hashes antes de instalar el siguiente permiso. El pin/autoridad no cambian.
El conjunto activo queda sin permiso ni diario hasta la nueva instalacion individual.

## Comprobacion minima del proximo upload autentico

La sonda F2.1 usa GeminiClient y permisos/configuracion distintos. No verifica
por si sola FileSearchGateway ni justifica abrir gemini.allow_real. Un permiso
integrado exige al menos cinco documentos: aceptar un PDF en ese contrato o
crear un bypass independiente seria una ampliacion de autorizacion, no incluida.

Alternativa implementada: el PROXIMO corpus autentico, con su nuevo permiso,
se ejecuta primero por jobs individuales. No crear un ensayo descartable ni
usar el permiso del run 1. El flag `--one-job` anade solo `--max-jobs=1` al daemon
Laravel, con `--stop-when-empty`: si aun no hay job vencido sale sin procesar.
Consultar la fecha canonica y volver a iniciar cuando corresponda; no espera
tres horas ni interpreta una cola momentaneamente vacia como exito. NO usa `--once`, que evita el evento WorkerStarting requerido.

Antes de iniciar, bajo aprobacion posterior del operador, instalar un drop-in
TEMPORAL en la unidad documental del NUEVO run. Conservar absolutamente todo
el resto de la plantilla, LoadCredential, rutas, UMask y watchdog:

```ini
[Service]
ExecStart=
ExecStart=/usr/bin/php /var/www/stateoftheart/current/artisan file-search:trial-work --operator=${TRIAL_OPERATOR} --action=work --one-job
```

Tras `prepare`, iniciar esa unidad una vez: debe procesar solo create_store.
Verificar en el diario su confirmacion y la cola/due date. Iniciar de nuevo
cuando corresponda: el siguiente job realiza start_upload y finish_upload
exclusivamente del primer PDF. Maximo inicial: tres solicitudes mutantes,
consumidas en los diarios normales dentro de 86; no un presupuesto renovado.
Los plazos siguen corriendo durante la revision humana: no superar los 600
segundos del primer documento ni las ventanas originales. Preparar todo antes
de arrancar; este modo no pausa ni renueva relojes.
No interpretar exit=0 como exito: verificar observaciones, estado, operacion
remota y diagnosticos. Si hay incertidumbre, PARAR, conservar evidencia y no
repetir el job mutante. No se ha ejecutado esta comprobacion nativa aqui.

Si el resultado tiene operacion valida, usar jobs individuales para los GET
hasta acreditar el primer documento; no continuar ciegamente por numero de
arranques. Tras revision humana, retirar solo ese drop-in temporal, daemon-reload
y proseguir el MISMO corpus/permiso con la unidad normal. No habilitar ciencia
antes de C6/corte A. Mantener el procedimiento de products/cleanup/corte B.

Limite explicito: esto no es una sonda independiente de un PDF publico. Evita
una segunda autorizacion destinada solo a un experimento descartable usando
la primera subida necesaria del siguiente ensayo. Si se exige una sonda
independiente con el gateway, hace falta aprobar un contrato de autorizacion
adicional; no se introdujo para evitar debilitar el aislamiento.

## Diagnostico saneado y custodia

`file_search_gateway_diagnostic` registra run, etapa/categoria, HTTP status,
clasificacion segura de cabeceras, tipos de campos, forma/longitud/validez de
identificadores, clase de excepcion y errno cURL cuando la version bloqueada lo
expone en su prefijo conocido. Nunca mensajes originales, cuerpos, URL de
sesion, valores de IDs, contenido PDF ni credenciales. Errores responseEnded se
registran separadamente; si coinciden con un error de transporte, no lo sustituyen.
Resolucion/persistencia posterior queda diferenciada cuando ya existe DTO.
Hay respaldo saneado por stderr si falla el logger. Un logger roto no convierte
el job en exito ni debe reemplazar su causa operativa.

Consultar privadamente `storage/logs/laravel.log` y journal de la unidad/InvocationID.
Extraer solo estos eventos del intervalo/run concreto; no compartir logs completos.
Las cabeceras final y ResourceNames permanecen estrictas. No se corrige la causa
original por conjetura: sin su respuesta original no es recuperable retrospectivamente.

## Automatizacion posterior, no implementada

Un wrapper puede consolidar trial-packet, cotejo de hashes y tiempos, transferencia
del paquete, validacion offline, solicitud individual APROBAR RUN HASH, firma en
Windows, transferencia y comprobacion/instalacion root-owned, sin guardar la
contrasena de la clave. Conservar RSA cifrado fuera de EC2; issued_at debe cumplir
la relacion existente con created_at (maximo cinco minutos), no una espera minima.
No automatizar consentimiento de limpieza, aceptacion de incertidumbres o
aprobacion del presupuesto. No reutilizar permisos/diarios entre corpus.

## Validacion

Resultados efectivos en Windows, exclusivamente testing y HTTP fake:

- Gateway existente y diagnostico: 101 pruebas, 605 aserciones; nuevas pruebas
  finales de diagnostico con UTF8: 9/56 (subconjunto actualizado, no sumar como
  ejecuciones independientes de funcionalidad).
- Cierre administrativo final: 4/50; ultimo ajuste de cola vacia en modo de un
  job: 1/12. Incluye cancelacion de ciencia waiting con snapshot/reservas intactos,
  firma vencida solo como auditoria, cierre idempotente, conservacion del historial,
  ocho consumos administrativos, tampering, pausa, siguiente paquete y limpieza.
- responseEnded y preservacion del error primario: 2/16.
- Regresiones existentes de limpieza normal, upload incierto y DELETE perdido:
  7/642, 112.989 segundos. No suite integral.
- PHPStan nivel7 sobre nueve archivos productivos: sin errores; ultimo ajuste
  del worker/comando tambien comprobado. Pint, Markdown, diff, enlaces locales,
  ocho bloques Bash y el generador PHP offline comprobados sin ejecutarlos.

Los fallos iniciales se investigaron y corrigieron: API de excepciones del
Guzzle instalado, expectativa anterior de ausencia de logs, directorio privado
obligatorio y restricciones SQL de la fixture, perfil congelado del transporte
ficticio y contrato de cancelacion. No se modificaron sus validadores para pasar.
No se prueba una respuesta autentica nueva ni la causa perdida del upload.
La ejecucion nativa del modo de un job y el cierre efectivo EC2 siguen pendientes.
No AWS, Gemini, migraciones reales ni CI manual full.

## Extension posterior autorizada: incidente run 2

El 1 de diciembre de 2026 el responsable acredita el cierre efectivo del run 1.
Su interfaz, recibo y archivo protegido se conservan. La reutilizacion acotada
para run 2, con descriptor e historial propios y sin reabrir run 1, se documenta
en [el incidente del run 2](INCIDENTE_RUN_2_COMPATIBILIDAD_GEMINI.md).
