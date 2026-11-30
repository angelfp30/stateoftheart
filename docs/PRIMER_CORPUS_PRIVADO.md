# Primer corpus autentico: recuperacion y release privada

> Decision posterior: se conserva este historial; la instalacion CLI separada
> queda sustituida por [integracion AWS con interfaz](INTEGRACION_AWS_SUPERVISADA.md).
> El responsable informa boundary 15/15, blocked 3/3 y scientific 5/5 aprobados.
> La conformidad EC2 y habilitacion real siguen pendientes. Primer corpus prioritario.

29 de noviembre de 2026. Correccion de pruebas y propuesta operativa; ningun
comando de instalacion de este documento se ha ejecutado en AWS. No autoriza
transporte, permisos, migraciones reales ni integracion de ramas.

## Prioridad vigente

Obtener primero un corpus completo y evaluable de siete PDF. Los 25 corpus son
muestra planificada; la entrega puede documentar ejecucion parcial. Se pospone
la ampliacion de capacidad compartida y R0+3150. Se mantienen 126/15000 s,
86/19/40 propuestos para siete documentos, pacing, limites y barreras actuales.
No se garantiza que 86 baste si el proveedor requiere muchos sondeos.

## Artefactos cotejados

| Scope      | Run/intento   | SHA y checkout                           | Resultado                           |
| ---------- | ------------- | ---------------------------------------- | ----------------------------------- |
| blocked    | 46329492066/1 | cc25a92823081598aa9dd45ba0fe9916e6d57d81 | 3 aprobadas, 90 aserciones          |
| scientific | 46330498286/1 | cc25a92823081598aa9dd45ba0fe9916e6d57d81 | 4 aprobadas, 1 fallo, 97 aserciones |

Se inspeccionaron environment.json, observations.jsonl y junit.xml de ambos ZIP.
Ubuntu 24.04.5, systemd 255.4-1ubuntu8.19, PHP 8.3.37, HTTP fake y aprobacion
Linux falsa. Son runners distintos, no una prueba ejecutada en EC2.

Blocked acredita los tres bloqueos historicos: muerte principal/cgroup cerca
de 90 s, backend ausente antes de liberar el bloqueo artificial, sin procesos
supervivientes ni limpieza de emergencia por el observador. El mecanismo
systemd externo sigue siendo parte de la prueba; external_cleanup_required=false
no significa que se haya prescindido de la frontera externa.

Scientific acredita query-db-lock y descendientes a unos 150 s, recuperacion
con recibo durable y deadline persistido. El caso sin recibo termina en la
comparacion 2 > 2, antes de verificar ausencia de reenvio, presupuesto y cierre
del escenario. Su redelivery registra MaxAttemptsExceededException, sin HTTP.
No se presenta ese caso incompleto como aprobado.

## Causa y contrato de generacion

No existe un listener JobFailed que incremente la generacion. Laravel emite
JobProcessing, comprueba attempts=2 contra tries=1 y rechaza antes de handle.
El redelivery no ejecuta ScientificProcessing::advance ni recover. Por tanto
no cerca por si solo la generacion ni convierte sending en uncertain.

La fixture comienza tras wake: generacion 1 de admision pasa a 2 al despertar.
Los valores siguientes son el contrato del codigo, ahora comprobado por la
regresion portable; las nuevas capturas nativas quedan pendientes en Ubuntu:

| Momento                                  | Sin recibo                                                        | Con recibo elegible                                                    |
| ---------------------------------------- | ----------------------------------------------------------------- | ---------------------------------------------------------------------- |
| Antes del primer job                     | g=2, pending, 0 reservas                                          | Igual                                                                  |
| Despues del envio                        | g=2, sending, 1 reserva, lease presente                           | Igual; respuesta tambien en recibo fsync                               |
| Despues de terminar proceso              | Igual; muerte no modifica las filas                               | Igual                                                                  |
| Despues de redelivery / antes de recover | Igual; MaxAttempts antes de handle                                | Igual                                                                  |
| Despues de recover                       | g=2, uncertain, interrupted, lease retirado, sin siguiente accion | g=3, response_recorded, active, lease retirado, publicacion programada |
| Reejecutar job original g=2              | No claim: estado uncertain no admite transporte                   | Generacion obsoleta: retorno sin transporte                            |
| Continuacion permitida                   | Otro recover devuelve 0, no rearma ni reenvia                     | Job g=3 publica respuesta guardada sin HTTP                            |

ScientificProcessing::recover convierte sending sin recibo en uncertain e
invoca interruptLocked. Este retira lease y next_action_at, pero no incrementa
la generacion. advance solo admite pending/prepared/response_recorded para un
claim. Un job de la misma generacion tampoco puede reenviar uncertain.
Con recibo, recover restaura response_recorded y aumenta exactamente una vez
la generacion para despachar publicacion local. No se debe exigir otro aumento
artificial para una etapa que queda deliberadamente detenida.

La correccion reemplaza una expectativa comun incorrecta por estados y
transiciones exactos para ambas ramas, sin cambiar produccion. Se conserva
una reserva, un registro cientifico del diario, MaxAttempts, ausencia de HTTP
en redelivery/job obsoleto/publicacion, y rechazo de recuperacion con worker
vivo. Se captura cada fase en observations antes de las aserciones posteriores.
Tambien se comprueba ausencia del backend del redelivery tras terminarlo.

## Validacion minima

La regresion portable usa PostgreSQL stateoftheart_testing, DatabaseMigrations,
HTTP fake, DatabaseJob y Worker::process reales, con tiempo de fixture acelerado.
Provoca una perdida sintetica antes de confirmar el resultado y cubre ambos
casos. No constituye evidencia de muerte Linux ni de esperar 210 s reales.
No se repite el recorrido completo P1-P6.

El primer intento de esta nueva prueba quedo invalidado porque Bus::fake
interceptaba fire sin ejecutar el handler. Se corrigio usando el dispatcher
real ya empleado por las fixtures existentes. No fue un defecto productivo. La inyeccion con recibo tambien se ajusto para
bloquear solo despues de existir el recibo fsync, dejando pasar la transaccion
de pacing previa: bloquearla antes no simula un crash con recibo durable.
La comprobacion del recibo debe usar stage fresco: el modelo previo al envio
aun no contiene request_sha256 y el lector lo rechaza correctamente. Se ajusto
solo la prueba; nunca el validador ni la integridad del recibo.
Ambos datasets locales aprobados en ejecuciones focalizadas: sin recibo y,
despues de corregir la inyeccion, con recibo (ultima: 1 prueba/26 aserciones).
El caso sin recibo ya aprobado no se repitio: los ajustes posteriores de
lectura/inyeccion conservan su rama de recibo ausente.

Siguiente CI: conservar boundary de b01b8f1 que publicara el responsable;
posteriormente scientific sobre el nuevo SHA. No se afectan boundary ni blocked,
porque solo cambian las pruebas de recuperacion y documentacion. No repetir
blocked ni diagnostic. Los tres casos scientific independientes ya aprobados
no cambian; el scope existente scientific incluye los cinco, y es la seleccion
manual disponible sin modificar el workflow. No full manual ni scopes nuevos.

```powershell
gh workflow run file-search-linux-operational.yml --ref fix/linux-boundary-conformance -f scope=scientific
```

En un entorno Ubuntu aislado ya preparado, la seleccion estricta equivalente
para los dos datasets modificados es:

```bash
php vendor/bin/pest tests/OperationalLinux/ScientificDaemonTest.php --filter='redelivery at 210' --fail-on-empty-test-suite --fail-on-skipped --fail-on-incomplete --log-junit=storage/framework/testing/linux-operational/junit.xml
```

No ejecutarla contra la BD experimental ni instalar un runner CI en EC2.
Descargar los tres artefactos y verificar checkout SHA, fases/generaciones,
reserva unica, ambas ramas y ausencia de transporte adicional.

## Instalacion privada propuesta, pendiente de autorizacion

La web permanece con current en 8d8f31f, sin compartir BD ni runtime nuevos.
No se cambian Nginx, FPM, certificados, SMTP, frontend o cuentas de expertos.
El propietario de aplicacion sigue siendo necesario para Gate y trazabilidad.

| Recurso       | Destino propuesto                                              | Control                                                                                                                    |
| ------------- | -------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------- |
| Codigo        | /var/www/stateoftheart-experiment/releases/SHA                 | SHA final aprobado; deploy propietario, worker sin escritura ni sustitucion, incluidos ancestros y vendor/ops/config/cache |
| Storage       | /var/www/stateoftheart-experiment/shared/storage               | Persistente; enlace storage de esa release, documents real; ficheros 0660, directorios privados 2770, runtime 988          |
| Configuracion | /etc/stateoftheart/experiment/app.env                          | root:runtime 0640, enlace .env de la release privada; DB experimental explicita, nunca shared/.env publico                 |
| BD            | stateoftheart_experiment, mismo PostgreSQL                     | Rol dedicado sin superusuario, sin privilegios en BD publica; tablas jobs/failed_jobs propias                              |
| Autoridad     | /etc/stateoftheart/file-search-trial                           | ROOT fijo del verificador; root:runtime 0750, authority/sobre/hash 0640, state.jsonl 0660 root-owned +a                    |
| Unidades      | stateoftheart-document@RUN / stateoftheart-science@RUN         | Plantillas existentes, drop-ins protegidos a SHA privado, operador worker                                                  |
| Colas         | file-search-trial-RUN / scientific-trial-RUN                   | Misma tabla jobs de la BD privada; nunca daemon general ni cola de la web                                                  |
| Locks         | storage privado/app/private/document-locks y file-search-locks | Precreados, grupo runtime, sin enlaces ni cambio de inode activo                                                           |

Secuencia minima:

1. Recibir boundary/scientific exigibles y revisar resultados. Aprobar despues
   integracion/publicacion del codigo de conformidad y herramientas conservadas.
   La ampliacion de capacidad no forma parte de esta ruta critica.
2. Custodiar externamente el respaldo y preparar el nuevo respaldo requerido.
   Crear BD/rol experimental en PostgreSQL existente con autorizacion posterior.
   No clonar jobs, estados inciertos ni autoridades activas de la web. No perder
   historial computable si el proyecto proveedor tuvo consumo real previo.
3. Instalar una sola candidata privada del SHA final, Composer de produccion
   desde lockfile y parche PDF; preparar storage/configuracion/APP_KEY propios
   persistentes. Si se trasladan datos cifrados, conservar su APP_KEY. No ejecutar
   Node ni descargar frontend. Preparar caches de ESA release, nunca copiar las
   de current ni heredar variables DB de sesiones previas. Ejecutar futuras
   migraciones solo tras verificar la BD privada y autorizacion especifica.
4. Instalar plantillas y drop-ins root-owned. Reiniciar la lista ExecStart y
   ReadWritePaths antes de poner los destinos nuevos: agregar otra ruta sin
   reset dejaria accesible el storage publico. EnvironmentFile protegido debe
   cargar la configuracion privada coherente en todos los pasos CLI.
5. Preflight con transporte cerrado, sondas aisladas y dependencias de EC2 ya
   inspeccionadas. No iniciar los daemons reales ni un run cientifico todavia.
6. Solo tras evidencia exigible y aprobacion, pin/Linux/opt-in y politica
   protegida en incremento separado. El codigo definitivo puede prepararse en
   release inactiva; current publico no se cambia. La autorizacion individual
   de cada corpus sigue siendo posterior y no se sustituye por el opt-in.

Ejemplo de drop-in documental, para redactar con SHA aprobado y rutas exactas
antes de instalar (no ejecutar este texto con marcadores):

```ini
[Service]
WorkingDirectory=/var/www/stateoftheart-experiment/releases/SHA
ExecStart=
ExecStart=/usr/bin/php /var/www/stateoftheart-experiment/releases/SHA/artisan file-search:trial-work --operator=${TRIAL_OPERATOR} --action=work
EnvironmentFile=
EnvironmentFile=/etc/stateoftheart/experiment/app.env
EnvironmentFile=/etc/stateoftheart/document-%i.env
ReadWritePaths=
ReadWritePaths=/var/www/stateoftheart-experiment/shared/storage /etc/stateoftheart/file-search-trial/state.jsonl
```

Aplicar el mismo reemplazo de rutas a ciencia con action=science-work y su
EnvironmentFile science-%i.env. Los archivos por run solo contienen operador y
valores revisados: no deben sobreescribir la BD privada. Conservar todos los
timeouts, Type=notify, NotifyAccess, KillMode, capacidades vacias, usuario/grupo,
250 ms por conexion del worker y controles de namespace. No enable ni sudo al
worker. Los pasos prepare/products/cleanup/observe y firma deben apuntar al mismo
APP privado, entorno y autoridad; nunca a current por comodidad.

### Preflight minimo de esta instalacion

Comandos de inspeccion posteriores, ejecutados por el responsable; sin contenidos
secretos. APP y RUN deben sustituirse por los valores de la candidata/sonda:

```bash
readlink -f "$APP"
readlink -f "$APP/storage"
namei -l "$APP/artisan" "$APP/.env" "$APP/storage/app/private/documents"
stat -c '%a %U %G %n' "$APP" "$APP/artisan" "$APP/storage/app/private"
sudo -u stateoftheart-worker -g stateoftheart-runtime test -r "$APP/artisan"
sudo -u stateoftheart-worker -g stateoftheart-runtime test ! -w "$APP/artisan"
sudo systemd-analyze verify /etc/systemd/system/stateoftheart-document@.service /etc/systemd/system/stateoftheart-science@.service
sudo systemctl show --all "stateoftheart-document@$RUN.service" "stateoftheart-science@$RUN.service" -p WorkingDirectory -p ExecStart -p EnvironmentFiles -p ReadWritePaths -p User -p Group -p UMask -p KillMode -p CapabilityBoundingSet -p AmbientCapabilities -p NoNewPrivileges -p WatchdogUSec
```

Completar con ACL, destinos reales y ancestros no sustituibles. Comprobar por
sesion current_database/current_user y hashes de codigo/configuracion sin mostrar
secretos, y migrate:status en candidata cerrada. Acreditar solo acceso a la BD
experimental y confirmar que jobs/colas consultadas pertenecen a ella.

Reutilizar ops/preflight-storage.php y private_runtime_probe.php de la rama de
herramientas tras su integracion aprobada, sustituyendo PF_ROOT y APP por las
rutas privadas, en tres unidades sinteticas limitadas. Un UID observador y el
worker pueden verificar intercambio privado; no hace falta configurar ni
reiniciar FPM. No llamar FPM a una sonda CLI. Preservar la evidencia append-only
ya recibida y verificar que sus permisos corresponden a la instalacion final;
no volver a truncar ni agregar basura al diario real.

Reutilizar ops/preflight-process.php a 90 y 150 s, conforme al procedimiento
PREFLIGHT_EC2_SUPERVISADO.md de la rama conservada: SOLO stateoftheart_testing,
login de prueba aislado, holder/waiter en cgroups temporales, backend ausente
antes de desbloquear holder y cero descendientes.
Esta sonda no reconstruye esquema ni acredita por si sola el protocolo Laravel;
se combina con CI aprobado. Nunca Pest sobre la BD de corpus ni migraciones de
prueba en la BD de aplicacion. Registrar identidad, InvocationID y plazos.

## Propuesta concreta de ingesta (no implementada)

Un comando finito documents:import-corpus {manifest} --owner=ID --out=PATH.
El manifiesto privado contiene corpus_id, titulo, tema y lista ordenada de
exactamente siete entradas con nombre relativo, SHA-256, bytes y metadatos
bibliograficos manuales. La carpeta base es privada, explicita y autorizada.
Sin claves, permisos firmados ni llamadas Gemini en ese archivo/comando.

- Verificar todos los caminos canonicos dentro de la carpeta, sin enlaces,
  traversal, repetidos o cambios de bytes; validar lista/metadatos antes de crear
  recursos. No ampliar limites PDF por archivo/proyecto ni politica documental.
- Crear el proyecto usando las reglas StoreProjectRequest, Gate::forUser y el
  mismo bloque transaccional/relacion user->projects del flujo normal.
  No SQL directo ni factories. El tema debe quedar valido para trial-input.
- Por cada PDF usar UploadedFile local en modo test de Symfony (permite archivo
  CLI, no omite isValid/MIME/tamano ni PdfProbe; no cambia APP_ENV) y UploadDocument::handle:
  inspeccion real, hashes, reserva, almacenamiento, publicacion y compensacion.
  No simular resultados del parser ni declarar manualmente estado stored.
- Metadatos: BibliographicMetadata::validate y updateBibliography bajo
  ProjectFileLock y transaccion, con Gate y documento del proyecto. Usar los
  cinco campos actuales title/authors/year/journal/doi, sin verificacion inventada.
- Detener ante el primer fallo, conservar diagnostico y mapa de IDs ya creados;
  no borrar datos automaticamente ni repetir un corpus parcial a ciegas.
  Una reanudacion explicita debe comprobar proyecto, propietario y hashes.
- Publicar un recibo de ingesta privado y exclusivo con IDs/orden/hash del
  manifiesto y PDF. Todavia NO crear run: trial-packet/trial-input existentes
  se ejecutan despues, para no agotar los cinco minutos de issued_at.
- El propietario debe existir: provisionarlo una sola vez por el mecanismo
  normal CreateNewUser si fuese necesario, con credencial privada fuera de args
  y logs. No requiere cuenta de experto, login web ni SMTP para ejecutar CLI.

Para no duplicar el flujo HTTP, la propuesta de archivos es:

- Nuevo app/Console/Commands/ImportExperimentalCorpus.php.
- Nuevo app/Actions/CreateProject.php: extraer solo el bloque existente de
  creacion y Gate/lock del usuario; ProjectController delega en el mismo bloque.
- Nuevo app/Actions/UpdateDocumentBibliography.php: extraer solo el bloque
  existente de validacion/Gate/lock/transaccion; DocumentController delega.
- Prueba focalizada tests/Concurrency/ExperimentalCorpusImportTest.php.

Esas extracciones son para reutilizar comportamiento existente; no cambian
schemas, reglas cientificas ni sus validadores. Se presentan antes de implementar.

## Propuesta concreta de exportacion (no implementada)

Un comando finito scientific:export-corpus {run} --owner=ID --out=PATH.
Usa una salida nueva, privada 0700/0600 para custodia, sin sobrescribir. Debe
verificar propietario, origen real (no fixture), integridad y estado canonico.
No iniciar ni repetir transporte. Ejecutarlo cuando products ya haya generado
los productos; no regenerarlos silenciosamente como efecto de exportar.

| Material                                 | Servicio/fuente existente                                                                                                                                            |
| ---------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| DOCX, reports.html, reports.json         | ScientificProducts::read: Gate, fuente, manifest.enc y hashes                                                                                                        |
| Analisis descriptivo de cada articulo    | ScientificProductData.extraction con facts/fields/evidence; si se necesita paquete completo, ScientificResults::get(P1) por run_document, que incorpora F2.4         |
| Hallazgos, brechas, seleccion y sintesis | reports.json: findings/gaps/selection/writing; lectores P2-P4 para paquetes completos                                                                                |
| Utilizacion y trazabilidad               | reports.json utilization/traceability y lectores P5/P6                                                                                                               |
| PDF originales                           | Gate download y DocumentFiles::verifiedStream; contrastar documento actual con SHA/bytes snapshot; no copiar una ruta arbitraria                                     |
| Identidad del corpus                     | corpus_id y hash de ingesta, run/project/owner, input_fingerprint, SHA de release, orden/IDs/SHA/bytes originales, fuente y procedencia del producto                 |
| Evidencia privada                        | Cortes A/B vinculados al permiso y verificados, hash de permiso, diario completo, recibos originales cifrados y metadatos de ejecucion para custodia del responsable |

El comando prepara un bundle evaluable con DOCX, HTML/JSON, analisis por articulo,
PDF originales e indice SHA256; un subdirectorio de custodia distinto conserva
permisos/diario/recibos y cortes completos. No dar a los expertos claves privadas,
APP_KEY, credenciales, .env, payloads de jobs ni logs indiscriminados. Los PDF solo
se entregan si existe derecho/consentimiento para compartirlos; si no, custodiar
originales y entregar sus hashes con el acceso autorizado correspondiente.

Escribir en directorio temporal del mismo filesystem, verificar todos los hashes
y publicar mediante rename a destino inexistente. Sin cambiar inodes de locks,
recibos o diario originales. Archivo SHA256 autentica correspondencia local, no
reemplaza una firma o el APP_KEY para verificar recibos cifrados posteriormente.
Guardar la relacion corpus/paquete/run dentro del indice, no solo en el nombre.

Permitir dos instantes explicitos de exportacion: pre-cierre preserva productos
y corte A sin afirmar cierre; final exige corte B/cleanup completo y agrega la
cadena A->B verificada. No bloquear la custodia de resultados hasta cleanup, ni
presentar una exportacion pre-cierre como habilitacion del siguiente corpus.
Reutilizar FileSearchTrialEvidence para formato/hashes y observacion canonica;
no crear otro permiso, corte ficticio o lector que omita checks existentes.

Archivos propuestos: app/Console/Commands/ExportExperimentalCorpus.php,
prueba tests/Concurrency/ExperimentalCorpusExportTest.php y documentacion del
procedimiento. Los permisos/diario root-owned requieren copia administrativa
finita y controlada: no conceder al worker lectura adicional o sudo para armar
custodia. Un manifiesto de exportacion puede enlazar los hashes de esa copia.

La descarga cifrada por un canal disponible en Instance Connect sigue pendiente
de elegir y probar; no basta generar un ZIP en EC2. No publicar archivos en web,
no crear un servicio de transferencia nuevo ni introducir un proveedor de pago.

## Bloqueos para el primer corpus

Boundary y redelivery corregidos pendientes de Ubuntu; instalacion/preflight
privados EC2; integracion aprobada de herramientas; ingesta/exportacion aun
propuestas; tamaÃƒÂ±os reales/politica 1 MiB por resolver antes de firmar; cuotas y
coste autorizados; respaldo y custodia externa; habilitacion cerrada por defecto,
autoridad real offline y permiso individual posteriores. Mantener un unico run
activo; ante incertidumbre no reintentar transporte ni empezar otro corpus.
