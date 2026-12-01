# Inicio web de un ensayo previamente autorizado

Implementacion local en `feat/web-analysis-orchestration`, base
`ce3deb72eb1fbf6e1eb1c027044abdc293765bd6`. No desplegada ni habilitada.

## Integracion consolidada autorizada

La publicacion e integracion en main fueron autorizadas el 1 de diciembre.
Correccion Gemini/cierre run2: 71beff9bdba3f433eb745cbadd48895d65a93e31;
implementacion web integrada desde ca3dcc669dde3b338a1c883627bc1d5d1353d1a7.
Los apartados de validacion local conservan el historico del incremento.
La prueba nativa focalizada de ca3dcc66 aprobo en
[GitHub Actions](https://github.com/angelfp30/stateoftheart/actions/runs/46585446002).
La acreditacion definitiva requiere ambos workflows completos y frontend del
SHA consolidado; no se ha desplegado AWS ni habilitado transporte desde aqui.
Cerrar y archivar primero el run2 con el
[procedimiento del incidente](INCIDENTE_RUN_2_COMPATIBILIDAD_GEMINI.md).
El verificador compartido permite los cierres acreditados de incidentes1/2,
sin eximir incertidumbres o archivos no verificados. Crear despues un NUEVO run
firmado para la release consolidada; no reutilizar la firma ce3deb72 del run2.

## Decision y alcance

Alternativa 1: el administrador sigue preparando y firmando un permiso individual.
El propietario selecciona el mismo corpus y pulsa Iniciar analisis. FPM registra
un intento durable sobre el run firmado; no crea otro run, no admite ciencia,
no inicia procesos, no lee Gemini y no abre transporte. Una unica migracion
aditiva anade dos columnas anulables a analysis_runs; no hay tablas nuevas.

La alternativa 2 sustituiria el vinculo RSA individual por una autoridad general
de admision. No se implementa ni se traslada la clave privada al servidor.

Se reutilizan CreateAnalysisRun, sus validaciones y locks, RequestFileSearchPreparation,
RequestScientificProcessing, las colas y los dos daemons existentes. El job
AdvanceFileSearchPreparation ya captura A y despierta ciencia; el supervisor
solo verifica ese resultado. No vuelve a despertar ciencia (eso incrementaria
generaciones y alteraria su programacion). P1-P6 y los productos no cambian.
La limpieza conserva consentimiento administrativo independiente y corte B.

## Barreras y solicitud durable

`WebAnalysisApproval` lee un paquete y permiso RSA instalados en la ruta fija
`/etc/stateoftheart/file-search-trial`. No usa loadReal ni attachAuthorization
bajo FPM. Verifica con SupervisedTrialPacket la firma, PIN, perfil, vigencia,
SHA, identidad canonica, configuracion normalizada (JSONB cambia el orden de
claves), documentos y created_at. Falla cerrado ante ausencia, sustitucion,
symlinks, rutas escribibles o archivos no protegidos. No abre el diario.
En FPM rechaza ademas el inicio si is_readable/is_writable detectan acceso al
diario; el CLI worker conserva su acceso legitimo. Esto no habilita transporte.

No basta instalar un permiso: falta ademas `web-start.json`, root-owned,
no escribible por FPM/worker. Su contenido exacto es:

```json
{
    "version": 1,
    "enabled": true,
    "release_sha": "SHA_FINAL_DE_40_HEXADECIMALES",
    "run_id": 42,
    "authorization_sha256": "HASH_DEL_PERMISO_DE_64_HEXADECIMALES"
}
```

No copiar estos valores de ejemplo literalmente. El SHA y hash corresponden al
paquete y permiso individuales ya revisados. El paquete `packet.json` tambien
debe instalarse en esa carpeta. La firma, approved.json, approved.sha256,
authority.pub y state.jsonl mantienen su instalacion y proteccion anteriores.
El permiso no se vuelve a emitir al pulsar el boton ni se amplia su vigencia.

RequestAuthorizedWebAnalysis comprueba propietario, proyecto, seleccion exacta,
validadores normales e identidad fisica de los originales. Un advisory lock
transaccional PostgreSQL precede a los locks proyecto/run y serializa solicitudes
web. web_requested_at y web_authorization_sha256 son inmutables tras la primera
solicitud. Dobles clics, sesiones repetidas y claves HTTP distintas reutilizan
el mismo run firmado y no despachan jobs. Otros ensayos pendientes, incertidumbres,
limpieza sin cerrar o un cambio de permiso bloquean. Se conservan exclusivamente
las excepciones verificadas de los cierres administrativos de los runs 1 y 2.

El endpoint /start tambien admite el run autorizado. La seleccion visual puede
hacerse en cualquier orden: el procesamiento conserva el orden del manifiesto.
El contrato anterior HTTP fake de la interfaz sigue separado y limitado a testing.
No existe una via de transporte real desde el controlador web.

## Ejecutor finito separado de FPM

`ops/supervise-web-analysis.sh` se instala root-owned fuera del arbol modificable
por worker. El shell root solo ejecuta comandos systemd fijos y lee propiedades;
nunca ejecuta PHP, codigo Laravel ni entradas de usuario como root. El run procede
de la instancia administrativa de la unidad, y SHA/hash de EnvironmentFile
protegido. Valida formato, release, unidades inactivas y BindsTo antes de empezar.
Un flock de host impide dos supervisores. No existe sudo para FPM o worker,
polkit adicional, socket de comandos web, servicio permanente ni firma en EC2.

La unidad `stateoftheart-web-analysis@RUN.service` tiene Restart=no y vida maxima
15000 segundos. No se habilita al arranque. Cada diez segundos ejecuta un paso
PHP efimero como stateoftheart-worker: RuntimeMaxSec=90, sin capacidades,
NoNewPrivileges, ProtectSystem=strict, KillMode=control-group y escritura solo
en storage y el diario exacto. Conserva los 90 segundos del trial_step administrativo existente; no cambia
los watchdogs documentales/cientificos. No tiene LoadCredential ni hace HTTP. Su nombre
stateoftheart-trial-<24hex>.service reutiliza el entorno operativo permitido.

`file-search:web-step` mantiene SupervisedTrialRuntime y FileSearchTrialWorker,
SHA/configuracion protegida y permiso RSA. Previene HTTP no esperado. Devuelve
solo wait, busy, document, science, done o halt. Durante los jobs observa sin
abrir ni bloquear el diario; solo adjunta la autoridad para admision y transiciones
locales cuando la entrega previa ya termino. Evita competir con los commits del
worker en su diario append-only. La fase procede del supervisor, no de HTTP. No interpreta exit=0 como producto.

1. Sin solicitud durable espera, sin admitir trabajo.
2. Con solicitud y firma coincidentes admite documental y ciencia mediante los
   servicios existentes. El shell inicia la unidad documental exacta una vez.
3. Con C6 ready, sin lease ni entrega documental pendiente, exige corte A valido
   y fase science ya acreditados por el job nativo; detiene la unidad documental
   e inicia la cientifica exacta una vez. La parada explicita puede conservar
   failed/Result=signal/ExecMainStatus=9 por KillSignal=SIGKILL: solo se admite
   despues de verificar estado active e InvocationID original antes de stop,
   resultado success:0 o signal:9, MainPID=0 y cgroup vacio (o ya retirado).
   Cada iteracion posterior exige la misma InvocationID y resultado/status;
   una sustitucion, proceso vivo, watchdog, timeout o fallo previo detiene todo.
   No se hace reset-failed para ocultar el resultado ni se cambian watchdogs.
4. Con ciencia completed, run completed, sin lease ni entrega cientifica pendiente,
   genera ScientificProducts y relee/verifica DOCX, HTML y JSON. Solo entonces
   devuelve done. Las descargas existentes siguen verificando productos/propietario.
5. Error, pausa, estado incierto, firma/configuracion invalida, expiracion o muerte
   de una unidad interrumpen la secuencia. No hay recover, replay, reenvio ni reinicio
   automaticos. El trap intenta detener ambas unidades incluso si otra parada falla.

BindsTo vincula AMBOS workers y pasos efimeros al supervisor. La muerte del shell
no debe dejar procesos autonomos. Esto requiere instalar y verificar los drop-ins
siguientes; el script rechaza unidades sin el vinculo. No cambian WatchdogSec,
KillMode, timeout, retry_after, colas ni protocolo nativo. Terminacion local nunca
acredita cancelacion remota. La recuperacion y limpieza ante incertidumbre siguen
siendo decisiones administrativas con los mecanismos existentes.

## Instalacion posterior en AWS: requiere aprobacion independiente

No ejecutar durante la revision local. No se ha accedido a AWS ni creado servicios.
Tras revisar y publicar el SHA final: CI funcional/operativo, respaldo, release
inmutable y frontend del mismo SHA mediante el procedimiento existente. Aplicar
solo la migracion aditiva aprobada durante despliegue; verificar FPM y ajustar el
opt-in CLI protegido por SHA como exige HABILITACION_GEMINI_SUPERVISADA.md.
No sustituir permisos de un ensayo activo ni mezclar su configuracion con otro SHA.

Instalacion unica por administrador, con fuentes revisadas:

```bash
APP=/var/www/stateoftheart/releases/SHA_FINAL
sudo install -d -o root -g root -m 0755 /usr/local/libexec
sudo install -o root -g root -m 0755 "$APP/ops/supervise-web-analysis.sh" /usr/local/libexec/stateoftheart-web-analysis
sudo install -o root -g root -m 0644 "$APP/ops/systemd/stateoftheart-web-analysis@.service" /etc/systemd/system/stateoftheart-web-analysis@.service
sudo systemd-analyze verify /etc/systemd/system/stateoftheart-web-analysis@.service
```

Mantener el script y todos sus ancestros root-owned y no escribibles por worker,
FPM o deploy. El shell privilegiado no ejecuta scripts desde shared ni desde
entradas HTTP. Bash, flock, systemctl y systemd-run ya pertenecen al entorno Ubuntu.
No se anaden dependencias, credenciales, servicios externos ni runners propios.

Preparacion por corpus ANTES del clic:

1. Cargar PDF y metadatos normales. trial-packet crea el run e input canonicamente;
   firmar offline e instalar el permiso/diario individuales con el procedimiento
   existente. Conservar la ventana de cinco minutos de creacion a issued_at.
2. Instalar packet.json y web-start.json root:stateoftheart-runtime 0640, sin
   sustituir un permiso activo. www-data debe tener lectura, nunca escritura.
   No ampliar ACL ni permisos del diario para hacer legible el paquete.
   Aplicar antes el aislamiento exacto de diario descrito abajo; 0660 y append-only
   por si solos NO excluyen www-data cuando pertenece al grupo runtime.
3. Preparar document-RUN.env y science-RUN.env y drop-ins LoadCredential/diario
   como antes, con operador efectivo stateoftheart-worker. Confirmar rutas del
   mismo SHA; ninguna credencial va al EnvironmentFile web ni a FPM.
4. Anadir a AMBAS unidades de ese run un drop-in root:root 0644:

```ini
[Unit]
BindsTo=stateoftheart-web-analysis@42.service
After=stateoftheart-web-analysis@42.service
```

Usar el numero canonico real, no 42. Para estas unidades, WorkingDirectory debe
resolver al SHA final; ExecStart debe ejecutar artisan del mismo SHA. Conservar
los restantes drop-ins originales, incluidas proteccion de autoridad, diario,
credencial y UMask. No instalar BindsTo global en las plantillas manuales.

5. Instalar /etc/stateoftheart/web-analysis-RUN.env root:root 0600 con SOLO:

```text
TRIAL_RELEASE_SHA=SHA_FINAL_DE_40_HEXADECIMALES
TRIAL_AUTHORIZATION_SHA256=HASH_REAL_DEL_PERMISO_DE_64_HEXADECIMALES
```

6. Validar unidades y propiedades, daemon-reload y armar una vez:

```bash
RUN=42
sudo systemctl daemon-reload
sudo systemd-analyze verify "stateoftheart-web-analysis@$RUN.service" "stateoftheart-document@$RUN.service" "stateoftheart-science@$RUN.service"
sudo systemctl start "stateoftheart-web-analysis@$RUN.service"
sudo systemctl show "stateoftheart-web-analysis@$RUN.service" -p ActiveState -p Result
```

No enable ni Restart=always. Armar no hace HTTP ni crea preparacion: espera el
clic del propietario y una firma/configuracion vigentes. Durante documental,
ciencia y productos no se requieren comandos del responsable en el caso exitoso.
No arrancar manualmente los workers mientras estos drop-ins esten instalados.

## Diario compartido: aislamiento FPM obligatorio

La instalacion AWS recibida usa diario root:stateoftheart-runtime 0660 y +a;
www-data tiene ese grupo suplementario. Asi puede leer y agregar filas: append-only
impide truncar, pero no concede exclusividad al worker. No se acredita aislamiento
por modo POSIX declarado ni por la ausencia de API key en FPM.

Para un NUEVO diario de un run web, incorporar este paso al procedimiento existente
DESPUES de install 0660 y ANTES de chattr +a, bajo el lock administrativo y sin
reemplazar un permiso o diario previo. El usuario worker y www-data ya existen:

```bash
AUTH=/etc/stateoftheart/file-search-trial
sudo setfacl --set='u::rw-,u:stateoftheart-worker:rw-,u:www-data:---,g::---,m::rw-,o::---' "$AUTH/state.jsonl"
sudo getfacl --absolute-names --numeric "$AUTH/state.jsonl"
sudo stat -c '%u:%g %a' "$AUTH/state.jsonl"
sudo chattr +a "$AUTH/state.jsonl"
sudo lsattr "$AUTH/state.jsonl"
sudo -u stateoftheart-worker -- test -r "$AUTH/state.jsonl"
sudo -u stateoftheart-worker -- test -w "$AUTH/state.jsonl"
sudo -u www-data -- test ! -r "$AUTH/state.jsonl"
sudo -u www-data -- test ! -w "$AUTH/state.jsonl"
```

Con UID999/GID988 recibidos, el resultado esperado es root:988, modo0660,
user::rw-, user:33:---, user:999:rw-, group::---, mask::rw-, other::---.
La mascara conserva 0660 sin dar acceso al grupo propietario: solo root y el
UID worker pueden leer/escribir. Los directorios y approved/packet/public/hash
siguen root-owned, readonly para FPM/worker y legibles segun el contrato; no se
aplica esta ACL al directorio ni se extiende recursivamente a storage.

No ejecutar setfacl/chattr -a sobre el diario actual del run1 incierto ni
modificar su inode o contenido. El cierre/archivo de ese ensayo sigue su
procedimiento separado. La ACL se prepara en la instalacion del permiso nuevo,
antes de protegerlo append-only. Si no puede hacerse asi, NO armar inicio web;
la ruta administrativa existente sigue disponible. No se altero AWS aqui.

Verificar tambien desde un hijo FPM REAL con sus grupos suplementarios: paquete
legible/no escribible; diario y credencial no legibles/no escribibles. El mismo
ensayo sintetico de append/fsync/rechazo de truncado bajo systemd debe aprobar
con esta ACL antes del primer run web. No probar append escribiendo filas de
sonda en un diario real. Conservar los ReadWritePaths exactos del worker y el
montaje readonly de autoridad. Una restriccion InaccessiblePaths solo de FPM
puede reforzar el aislamiento, pero no sustituye la ACL por identidad ni es
necesaria si la ACL y la prueba FPM efectiva aprueban. No modificar globalmente
el grupo runtime: se necesita para documentos/productos y locks.

## Acreditacion Ubuntu focalizada preparada

El workflow operativo mantiene ubuntu-24.04, permisos, scopes previos y full
automatico de main/PR. Anade `web-supervisor` y el path del script a los filtros
de push/PR. Full incluye la nueva prueba al recorrer tests/OperationalLinux;
no se sustituye ninguna acreditacion previa. No se lanzo CI desde Codex.

Tras publicar el SHA revisado en una rama, unicamente para esta nueva interaccion:

```bash
gh workflow run file-search-linux-operational.yml --ref feat/web-analysis-orchestration -f scope=web-supervisor
gh run list --workflow file-search-linux-operational.yml --branch feat/web-analysis-orchestration --event workflow_dispatch --limit 5
```

Cotejar headSha con el SHA publicado antes de interpretar resultados. Descargar
el artefacto file-search-linux-RUN_ID-INTENTO: environment.json (checkout/ref,
systemd/Ubuntu), junit.xml y observations.jsonl. Este ultimo conserva salida
saneada de propiedades y journal incluso ante fallo de la prueba.

Tres datasets nativos: transicion normal, SIGKILL del supervisor en documental,
SIGKILL del supervisor en ciencia. Ejecutan el script supervisor exacto y su
plantilla con el ejecutable instalado en la ruta de produccion y cotejado
byte a byte contra la fuente revisada, systemd-run real,
BindsTo real, workers sinteticos con un descendiente, KillMode=control-group,
SIGKILL y cgroups reales. Verifican que failed documental esperado no detenga
ciencia durante la siguiente iteracion; los procesos y grupos desaparecen y
no se producen pasos posteriores al perder el supervisor. La ACL sintetica
niega lectura/escritura a UID www-data incluso con el GID runtime suplementario,
y conserva acceso worker. No sustituye la comprobacion de un hijo FPM real.

La fixture NO ejecuta Laravel/P1-P6 ni transporte: sustituye solamente el resultado
canonico de cada paso por estados sinteticos. El recorrido real de servicios a
productos ya tiene evidencia HTTP fake separada. No se presenta esta prueba como
un ensayo cientifico autentico ni como nueva prueba de contencion PostgreSQL.
Rechaza ejecutar fuera de GitHub Actions, exige rutas /var/www/stateoftheart y
/etc/stateoftheart inexistentes, instala copias root-owned y conserva observaciones.
No ejecutar esta fixture en EC2, ni usarla sobre una instalacion existente.

## Compatibilidad con ensayo administrativo y --one-job

WorkFileSearchTrial, FileSearchTrialWorker, SupervisedTrialRuntime, las plantillas
document/science originales y sus argumentos no fueron modificados. La via
administrativa no consulta web-start.json ni web_requested_at; --one-job conserva
max-jobs=1/stop-when-empty y todos los guardas nativos/RSA/credencial.
No exige armar un supervisor. Un nuevo run firmado puede usar prepare y su daemon --one-job para
la primera subida; el run2 incierto solo admite cierre administrativo. Exit=0 no confirma subida:
cotejar recibos/estados/diarios y parar ante uncertain antes de continuar.

Instalar los BindsTo solo en instancias de runs elegidos para inicio web;
no hacerlo en el run2 administrativo ni en plantillas globales. No usar dos
modalidades sobre el mismo run ya admitido: observe(phase=wait) rechaza tomar
control de preparacion/ciencia existente. No se automatiza el punto de control
de primera subida, la firma ni la limpieza.

## Demostracion y acreditacion pendiente

Con transporte cerrado verificar primero permisos de lectura del paquete bajo
FPM, rechazo de escritura, inaccesibilidad de credencial y diario, ausencia de
rutas/comandos configurables desde HTTP y rechazados por defecto. Verificar
BindsTo y parada por muerte del supervisor con recursos sinteticos aislados;
Windows y los stubs de shell NO acreditan cgroups/systemd. No ejecutar tests
reconstructivos sobre la BD de aplicacion. La acreditacion nativa nueva se limita
a la vida del supervisor y sus dependencias; no se redisenan los workers.

En el ensayo autorizado: entrar como propietario, abrir proyecto/Analisis,
cotejar corpus preseleccionado, Iniciar analisis y consultar progreso. La misma
pantalla de ejecucion actualiza cada diez segundos desde la solicitud durable,
incluso antes de existir admision cientifica. Las descargas DOCX/HTML/JSON y los
reportes existentes conservan verificadores y atribucion. HTTP fake se etiqueta
como tal; no se presenta una prueba local como resultado autentico.

Si hay un fallo operativo, el proceso root termina y conserva los estados,
recibos, diarios e incertidumbres existentes. La pantalla muestra el ultimo
estado canonico, no una promesa de que el proceso siga vivo. Se consulta el
journal del supervisor y trial-observe; no pulsar/rearmar para recuperar una
operacion incierta. Una muerte abrupta sin transicion local puede requerir que el
administrador confirme la detencion; no se inventa un estado remoto ni se
implementa recuperacion automatica. Retirar los drop-ins BindsTo de ese run
antes de una recuperacion manual autorizada mediante las herramientas anteriores.

## Carga administrativa y limites

Permanecen por corpus: cotejo de PDF/metadatos, tamanos/hashes, revision de cuotas,
plan, firma humana offline, transferencia/instalacion del permiso y diario,
opt-in web individual y armado de unidades. Una vez preparado: un clic realiza
el recorrido completo hasta productos, sin prepare/science-work/products manuales.
No se automatizan firma, consentimiento, gestion de incertidumbre, limpieza o
corte B. Retirar/archivar autorizaciones cerradas antes de otro corpus segun
procedimiento. No se amplian 86/19/40 (siete PDF),126/15000 ni limites cientificos.

La prioridad operativa es uno a cinco corpus autenticos; diez es optimista.
No se modifican documentos academicos ni configuracion funcional por esa prioridad.

## Validacion local

Resultados e inventario finales: storage/app/private/integration-validation/web-analysis,
ignorados por Git. Pruebas focalizadas con PostgreSQL stateoftheart_testing,
autoridad ficticia y HTTP fake. No se han ejecutado CI, AWS ni Gemini real.
La prueba de shell sustituye systemctl/systemd-run por stubs: solo verifica
encaminamiento y que se intentan las paradas ante fallos, no terminacion nativa.

Resultados finales: 13 pruebas nuevas de admision/orquestacion (122 aserciones),
11 pruebas de protocolo shell/aislamiento de diario (50 aserciones), 3 regresiones
previas de interfaz/autorizacion (35 aserciones) y 11 pruebas frontend aprobadas.
Total PHP focalizado vigente: 27 pruebas,207 aserciones; las 11/50 de la revision
final sustituyen las 3/20 previas del shell, sin duplicar resultados. Se reutilizan
las 13/122 y 3/35 anteriores no afectadas; no se repitio el pipeline completo.
PHPStan nivel7, Pint, tipos Vue, compilacion frontend y formato aprobados.
La compilacion aviso de fontaine opcional ya ausente; no se instala ni cambia
la configuracion de fuentes por este incremento. No hay evidencia de systemd
nativo del nuevo supervisor ni ensayo real desde la web.

## Revision focalizada final

Correccion de parada documental esperada e aislamiento FPM del diario;
acreditacion Ubuntu del supervisor preparada, aun NO ejecutada. Las pruebas
anteriores de servicios/frontend se reutilizan porque esta revision no modifica
sus transiciones ni productos. Validaciones nuevas y hashes finales constan en
validation.json e inventory.json privados; review.diff incluye todos los archivos.
Publicable para revision/CI tras las comprobaciones locales; habilitacion AWS
pendiente de la prueba Ubuntu, instalacion protegida, ACL y preflight FPM real.

## Correccion de instalacion de fixture tras full consolidado

El full de 886a66c detecto tres rechazos de systemd-analyze sobre el ejecutable
sintetico en /run, antes del inicio del supervisor. Las otras69 pruebas nativas
aprobaron; el CI funcional completo tambien. Se conserva esta evidencia fallida.
La fixture utiliza ahora /usr/local/libexec/stateoftheart-web-analysis, instalado
root:root0755 por el workflow y comparado byte a byte con la copia revisada.
La plantilla conserva ExecStart exacto de produccion; /run solo aloja datos
privados0700 y unidades temporales. No se relajan permisos ni aserciones y no
se cambia el supervisor productivo. Se requiere repetir full sobre el nuevo SHA;
una ejecucion focalizada web-supervisor sirve solo como diagnostico temprano.
