# Cierre administrativo especifico del run 3

Base cientifica: a2e349a677266d228e3002b7d82c4437e84e0eab, ambos CI aprobados segun responsable.
Run 3 pertenece a f344024109ecb32cb556c0b8e2e21f3774159360. Implementacion local para revision;
sin commit/push, AWS ni Gemini. No modifica firmas Interactions, prompts, modelos ni web.

## Incidente y limites

Siete originales indexados y A existente. F2.4 failed/sensitive_payload_rejected/HTTP200,
una reserva/2048 tokens y18 etapas pendientes; preparacion cancelled, cleanup running,
sin cleaned_at ni B. El permiso expiro antes de completar limpieza. La observacion del
operador a14:47:51UTC informa40 raices del run3, una sin cierre; nueve registros de
limpieza NO significan nueve solicitudes confirmadas. Se inspeccionan ID, kind, recurso
y ultima observacion de esa raiz; solo se admite como maximo una pendiente de limpieza.
Una subida incierta, otra ejecucion incierta, lease, proceso vivo o proveedor ocupado bloquean.

El permiso expirado sigue expirado. No se modifica ninguna fila operativa anterior,
diario append-only, fecha firmada, asociacion, reserva, generacion, fallo ni A.
No hay reanudacion cientifica, nuevos permisos de ensayo ni corte B fabricado.
La ausencia remota se acredita por una actuacion administrativa NUEVA e independiente.
El resultado es un archivo administrativo verificable, nunca exito cientifico.

## Herramientas y separacion de releases

- [Contrato](../app/Services/FileSearch/RunThreeClosureEvidence.php): identidad, firmas
  historicas, presupuesto, prefijo de diario, flujo exacto y evidencia.
- [Ejecutor offline](../ops/run-three-incident.php): snapshot sobre Laravel antiguo como
  worker; operacion administrativa root sin bootstrap Laravel, despues de consentimiento.
- [Bloques agrupados](../ops/close-run-three.sh): collect, clean, import, backup y archive.
- [Importador](../app/Services/FileSearch/ClosesRunThreeIncident.php), integrado en el
  verificador existente; nuevo comando file-search:close-run-three.

Instalar copias revisadas root-owned en /usr/local/libexec/stateoftheart-run3:
run-three-incident.php, run-three-evidence.php (copia exacta del contrato) y
close-run-three.sh. El kit privado genera instalacion con hashes SHA256, sin claves.
Nunca ejecutar desde rutas editables por worker/FPM ni copiar credenciales a estos scripts.

collect y clean pueden ejecutarse sobre f344024 ANTES del despliegue nuevo, con revision
y consentimiento operativo independientes. No necesitan habilitar el permiso expirado.
import necesita una candidata del incremento nuevo ya acreditada por ambos CI; puede
invocarse desde esa candidata INACTIVA con .env/storage persistentes, sin cambiar current.
Asi se cierra y archiva el permiso anterior antes de activar la nueva release/FPM.

## Secuencia agrupada del operador

```bash
sudo /usr/local/libexec/stateoftheart-run3/close-run-three.sh collect
# Guardar STAGED exacto mostrado; revisar siete bindings, raiz pendiente y capacidad.
sudo /usr/local/libexec/stateoftheart-run3/close-run-three.sh clean "$STAGED"
# Despues de publicar/acreditar la candidata nueva:
sudo /usr/local/libexec/stateoftheart-run3/close-run-three.sh import "$STAGED" "$SHA_NUEVO"
sudo /usr/local/libexec/stateoftheart-run3/close-run-three.sh backup "$STAGED" "$SHA_NUEVO"
# Transferir cifrado y verificar copia EXTERNA antes del retiro:
sudo /usr/local/libexec/stateoftheart-run3/close-run-three.sh archive "$STAGED" "$SHA_NUEVO"
```

collect mantiene lock administrativo y lock fisico proveedor existentes, comprueba
cero jobs/leases/ocupacion, detiene exclusivamente las unidades idle del run3 y verifica
muerte/cgroups/backends antes de capturar snapshot y copiar evidencia. No cambia sus inodes.
clean reinspecciona la identidad canonica y solicita DELETE-RUN-3:HASH:MAXIMO en terminal.
La autorizacion administrativa nueva dura como maximo1800s y permite hasta26 solicitudes,
limitadas ademas por consumo historico y capacidad real; no amplia ninguna politica.
El peor caso previsto debe caber ANTES de iniciar. collect rechaza otro expediente run3 previo. No reusar ni regenerar un expediente
con authorization.json o attempt-0.json; una interrupcion exige revision, sin replay.

El recorrido finito hace GET store, inventario completo sin paginacion, GET de cada uno
de los siete documentos y DELETE/GET404 solo si existe con nombre/correlacion/tamano/MIME/
STATE_ACTIVE coincidentes. Acepta ausencias404 autenticas ya producidas por limpieza parcial.
Verifica lista vacia antes de DELETE store sin force, y GET404 final. Store ya ausente
requiere tambien los siete GET404. Cualquier recurso ajeno, contradiccion, paginacion,
403,429,5xx, timeout o estructura inesperada detiene todo sin retry ni siguiente DELETE.
La raiz historica pendiente permanece SIN confirmar, incluso tras ausencia verificada.

Cada intento se crea exclusivamente y hace fsync ANTES de HTTP. Minimo20s desde el fin
de la respuesta anterior y next_request_at existente; timeout15s, sin redirecciones ni
reintentos. Estado/hash/longitud quedan registrados incluso ante error de transporte.
Solo se retienen proyecciones permitidas de metadatos; el digest/longitud de respuesta
corresponde a los bytes originales recibidos. No se conservan cuerpos arbitrarios,
headers, mensajes del proveedor, tokens ni credenciales. La key fuente root0600 se lee
solo despues del consentimiento, en memoria, nunca en argumentos o archivos nuevos.

## Importacion, custodia y siguiente inicio web

En f344024 el disco `local` tiene raiz `storage/app/private`; la ruta logica
`private/file-search-trials/3/cut-A.json` corresponde fisicamente a
`shared/storage/app/private/private/file-search-trials/3/cut-A.json`.
El lock f?sico permanece en `shared/storage/app/private/file-search-locks`.
`collect` comprueba fuentes y rutas antes de recopilar en un directorio temporal;
solo publica `.run-3-*` mediante renombrado al validar snapshot, copias y hashes
de A y de la autorizaci?n. Un fallo previo elimina ?nicamente sus copias temporales
y permite repetir `collect`; un expediente ya publicado se conserva y bloquea
una nueva autorizaci?n.

El archivo root:runtime0750/archivos0640 queda en /etc/stateoftheart/incidents/run-3.
El importador verifica firma original en modo historico, A, diario entero, hashes de
run/preparacion/asociaciones/ciencia/etapas/historia, autorizacion administrativa,
secuencia temporal, presupuesto y pruebas de ausencia. Cambiar cualquiera bloquea.
Cada solicitud agrega prepared/dispatched/confirmed NUEVOS con marca administrative_evidence_imported.
No confirma el intent historico pendiente. No modifica sus timestamps ni devuelve consumos.
Solo se agrega administratively_closed_run_3 a error_code del registro preparacion,
conservando incluso su updated_at. El control proveedor respeta last_response+20s;
cleanup sigue running, cleaned_at null, ciencia failed y B ausente. Idempotencia local:
reimportar el mismo archivo no agrega solicitudes. Archivo adulterado bloquea nuevo ensayo.

La admision CLI y web reutilizan RunOneAdministrativeClosure::verified: reconocen el
cierre especifico solo mientras todo el expediente siga verificable. No se amplia la
excepcion a otros runs ni se modifica el endpoint web. La limpieza normal del run3
administrativamente cerrado queda bloqueada. Conservar expediente, AUTH completo, BD,
APP_KEY, storage, A y recibos existentes en respaldo cifrado EXTERNO verificado antes
de archive; no exigir productos inexistentes ni revoked/B del procedimiento normal.
El movimiento preserva el directorio/diario original, su contenido y atributo append-only;
solo despues recrea AUTH con authority.pub para un permiso nuevo.

Recalcular capacidad despues de importar: todas las solicitudes administrativas se
suman, y las tres raices historicas no resueltas siguen contando sin caducar. Con el
uso11 informado, hasta26 administrativas darian como maximo37 usadas,49 de preparacion
y89 compartidas, SOLO si no hay otros consumos/cambios de ventana. Siete documentos
siguen prioritarios; eso no garantiza los86 completos de preparacion. No descontar
incidentes ni cambiar126/15000, reserva40 o ventanas para compensar historia.

Preparar nuevo run/KEY/manifiesto y firma individual solo tras cierre/custodia/capacidad,
release/FPM acreditados y frontend exacto del SHA nuevo. Reutilizar los siete originales
privados almacenados, nunca asociaciones remotas ni la autorizacion fallida. Instalar ACL
FPM/diario, drop-ins por instancia y supervisor con el kit vigente; iniciar mediante
Iniciar analisis en la interfaz, sin prepare ni arranque manual de workers.

## Acreditacion

Pruebas focalizadas de cierres1/2/3, evidencia adversaria, contabilidad, admision web y
parser del procedimiento; PostgreSQL stateoftheart_testing, APP_ENV=testing, HTTP fake
y peticiones inesperadas bloqueadas. Pint y PHPStan7 para el cambio, sintaxis PHP/Bash
y Markdown/enlaces. No suites cientificas completas locales. Registrar resultados finales
en evidencia privada integration-validation/run-3-administrative-closure.

Antes de desplegar/importar el codigo nuevo: CI funcional completo, Linux full y
artefacto frontend EXACTOS del SHA publicado, segun los controles vigentes. Los CI verdes
de a2e349a acreditan ciencia de base, no este incremento. No se requiere reconfigurar
infraestructura, migrar BD, instalar dependencias ni repetir todas las pruebas locales.
La simulacion no acredita respuesta real de Gemini, cgroups AWS ni custodia externa.

## Resultados locales del incremento

- Cierres1/2/3 y metadatos:30 pruebas,246 aserciones, sin fallos/errores/omisiones.
- Revalidacion final del cursor proveedor no nulo y admision web:2 pruebas,37 aserciones.
- Metadatos finales, ausencia de siete y rechazo de inventario null/duplicado:12 pruebas,
  19 aserciones. Estas selecciones se solapan; no representan44 casos distintos.
- Ajuste de rutas/collect:6 escenarios sinteticos sin transporte, con fallos de
  lectura/snapshot/copia/hash, reintento y bloqueo de expediente publicado. En Windows
  se sustituyeron snapshot de worker y ownership de install; no acreditan permisos Linux.
- PHPStan7 incluye servicios/comando y ejecutor offline; Pint y sintaxis PHP/Bash,
  formato Markdown y enlaces verificados. Sin pruebas cientificas completas nuevas.

El runner exige los descriptores de exclusion heredados del wrapper; no ejecutarlo
directamente. La supervision externa timeout limita tambien una espera bloqueada;
una interrupcion deja intentos consumidos sin permiso para repetir. Antes de importar,
SQL no incluye aun esas solicitudes externas: contar el expediente durable adicional.
Un fallo parcial mantiene bloqueada la admision y exige revision de todos sus intentos.
