# Frontera externa del worker nativo Linux

Fecha: 29 de noviembre de 2026. Implementación local para revisión; **sin conformidad
Linux acreditada ni habilitación de Gemini real**. Base publicada:
fa2d952800200ff04d92e53b68f56e0073822f6a.

## Alcance y evidencia reutilizada

El responsable confirma CI funcional aprobado para 811b0d4 y fa2d952. HEAD y
refs/heads/main coinciden en fa2d952 al retomar; ningún commit nuevo creado.
Se conservan los cambios aprobados del harness, su selección blocked y el
[diagnóstico anterior](CONFORMIDAD_LINUX_2026_11_29.md). Ese documento describe
la entrega anterior, no el estado de implementación actual.

Última evidencia Linux recibida: 39/42, 1257 aserciones, bloques B/C acreditados.
No apareció evidencia local posterior. Log original privado 30/42:
storage/framework/testing/linux-first-ci.log, SHA-256
3c22d580b345c6e6f740d71a57c0bd3cee80efbc6334e6ad28dee63f6eda6489.
No se dispone del log detallado del segundo resultado; no se inventan mediciones.

Causa común acreditada por código y evidencia previa: Laravel trata el fallo
antes de matar su PID; esa ruta puede bloquear en SQL, y matar solo el PID no
contiene descendientes. El punto exacto de despacho de SIGALRM dentro de
PDO/libpq sigue sin traza dinámica. No se atribuye esa traza a esta entrega.

## Implementación productiva

- SystemdWorkerBoundary adapta eventos del daemon nativo y valida la unidad
  efectiva. WorkerDeadline conserva la identidad del job y el estado del ciclo.
- FileSearchTrialWorker selecciona un nombre nativo exclusivo por run/conexión;
  no cambia reserva, ejecución, transacciones ni implementación de la cola.
- WorkFileSearchTrial exige unidad detenida, cgroup vacío y ningún backend
  identificado antes de recuperar o detener ciencia en el recorrido real.
  Siguen siendo obligatorios lock físico, lease, generación y autoridad previos.
- Dos plantillas en ops/systemd ejecutan PHP como stateoftheart-worker, nunca
  como root. No requieren Node, paquetes Composer nuevos, sudo del worker,
  daemon propio, servicio externo o cambios de esquema.
- Los discos privados local/documents/scientific_products usan archivos 0660
  y directorios 0770: acceso del propietario y grupo runtime, sin acceso de
  otros usuarios. URLs, autenticación y propiedad no cambian. El operador debe
  preparar grupo, directorios setgid y permisos existentes antes de instalarlos.
  Los archivos abiertos directamente requieren además la umask 0007 de la unidad.

La revisión automática rechazó compartir la identidad www-data con el worker.
Se mantuvo la identidad dedicada y se resolvió la interoperabilidad de archivos
mediante un grupo runtime limitado. No se ejecutó ninguna configuración de usuarios.

## Protocolo, identidad y ausencia de ventanas sin protección

1. Desde que systemd inicia el proceso, TimeoutStartSec=20 limita bootstrap,
   autorización y notificación ausente/incompleta. Aún no se reserva ningún job.
2. WorkerStarting comprueba MainPID, cgroup v2, InvocationID, usuario sin root,
   código no escribible y propiedades efectivas de la unidad. Envía READY=1 por
   un datagrama local y comprueba ActiveState=active antes de entrar en la cola.
3. JobPopping arma el watchdog **antes** del pop SQL nativo. Worker::popUsing
   solo observa su resultado: vacío confirmado o ID reservado. Una excepción
   de reserva no se interpreta como cola vacía que permite renovar indefinidamente.
4. JobProcessing verifica conexión, cola, ID, timeout, tries y antigüedad de
   reserva; arma la deadline por job. Una notificación incompleta deja activa
   la deadline anterior. El protocolo roto queda enclavado y no vuelve a renovar.
5. No hay heartbeat auxiliar, periódico durante handle, en excepciones o en
   el manejo del fallo. JobProcessed marca fin sin renovar: solo el siguiente
   pop válido puede empezar otro ciclo. SQL de borrado/publicación sigue contenido.
6. Solo MAINPID puede notificar (NotifyAccess=main). El socket es local y la
   escritura no bloqueante; una entrega fallida rompe el protocolo. No se usa
   systemd-notify como proceso hijo ni una respuesta de PHP para ejecutar kill.

Identidad: unidad por tipo/run, MainPID comprobado, InvocationID de 32 hex y
application_name PostgreSQL sota:{d|s}:{run}:{invocation}. El observador distingue
reutilización de PID mediante /proc/PID/stat start_ticks. La fixture transitoria
stateoftheart-ci-* solo está permitida en testing.

## Plazos y terminación

| Perfil     | Deadline por job | Lease | retry_after | Aserción de salida                                    |
| ---------- | ---------------- | ----- | ----------- | ----------------------------------------------------- |
| Documental | 90 s             | 105 s | 120 s       | 89..95 s; backend y cgroup antes de liberar bloqueo   |
| Científico | 150 s            | 180 s | 210 s       | 149..155 s; backend y cgroup antes de liberar bloqueo |

El margen de observación de 5 s incluye planificación del kernel/manager,
terminación de descendientes y detección de desconexión PostgreSQL. No amplía
WatchdogSec ni el timeout del job. No es una promesa de tiempo real: si no cabe,
el caso falla y la conformidad queda pendiente. La reserva debe conservar más
de deadline+5 s hasta redelivery para iniciar ejecución; recuperación además
exige muerte efectiva, backend ausente, lock físico disponible y lease vencido.
El harness conserva la medición adicional reserva→claim y lease→redelivery.
No se supone que la latencia de reserva/claim sea cero.

KillMode=control-group contiene incluso setsid; Delegate=no, capacidades vacías
y ProtectControlGroups=yes impiden escape por manipulación del cgroup.
WatchdogSignal, KillSignal y FinalKillSignal son SIGKILL: se evita depender de
la cooperación de PHP y del escalamiento SIGTERM. SendSIGKILL=yes y los límites
Stop/Abort de 1 s acotan también la limpieza de descendientes. Restart=no:
ninguna muerte autoriza otra ejecución automática ni registra por sí sola failed_jobs.

RuntimeMaxSec es solo el tope del daemon: 10800 documental y 3600 científico.
No sustituye el watchdog por job. Si existe deadline_at científico, WATCHDOG_USEC
se acorta al plazo persistido restante, también al reiniciar; no se conceden
otros 3600 s. Si todavía no existe, el tope de la unidad desde su arranque es
más conservador que la ventana que el coordinador abre al primer claim.
retry_after global permanece 90; documental 120 y científico 210, sin cambios.

Discrepancia preservada: el encargo menciona HTTP documental 60 s; el perfil
firmado existente usa conexión 5/petición 15 y la configuración ordinaria 10/45.
No se amplía ningún transporte para igualar la descripción. El perfil científico
mantiene conexión 10/HTTP 120, job 150 y plazo total 3600.

## PostgreSQL: muerte del cliente y backend

El backend PostgreSQL está fuera del cgroup de PHP. Su desaparición no se deduce
de que el PID haya muerto. Se mantiene el bloqueo del observador durante las
aserciones y se comprueba pg_stat_activity antes de desbloquearlo.

Candidato complementario: SET client_connection_check_interval='250ms' solo en
las conexiones del worker activo, incluidas reconexiones; SET application_name
permite identificarlas. No se cambia PostgreSQL global ni conexiones web, no se
usa pg_terminate_backend ni se conceden permisos administrativos. El valor 0
solo se admite en testing para el diagnóstico comparativo.

La prueba baseline mata deliberadamente la unidad con intervalo 0 y registra
si el backend sigue vivo manteniendo el lock. Ese resultado no concede conformidad.
Los tres bloqueos y los casos científicos exigen la salida real con 250 ms.
Hasta obtenerlos no se declara necesario ni suficiente el sondeo candidato.
Si no funciona dentro de 95/155, detener la habilitación y revisar la evidencia;
no liberar el lock artificial para producir un verde ni añadir privilegios generales.

PostgreSQL documenta detección opcional de desconexión durante consultas:
[PostgreSQL 18](https://www.postgresql.org/docs/18/runtime-config-connection.html#GUC-CLIENT-CONNECTION-CHECK-INTERVAL).
La semántica del watchdog y las señales debe cotejarse con Ubuntu 24.04/systemd 255:
[systemd.service 255](https://www.freedesktop.org/software/systemd/man/255/systemd.service.html).

## Fallos y recuperación conservadora

Notificación ausente/incompleta al arrancar: sin reserva; termina por fallo
cerrado o límite de startup. Bloqueo entre reserva y procesamiento: watchdog
ya armado desde pop. Muerte inesperada: systemd limpia la unidad y no reinicia.
Tras muerte se conservan exclusión física, generaciones, recibos fsync,
presupuestos y barreras duraderas; no se altera el coordinador científico.

Redelivery a 210 s incrementa attempts; tries=1 impide otro handle/transporte.
La recuperación explícita distingue ausencia de recibo (uncertain, sin reenvío)
de recibo íntegro elegible (response_recorded/publicación sin otro HTTP).
Terminar HTTP/PHP **no acredita cancelación remota de Gemini**; no se devuelve
presupuesto ni se inventa resultado remoto a partir de una terminación local.

PID 1 es el supervisor independiente, sin proceso supervisor propio que pueda
morir por el bloqueo PHP. Si el manager no responde al verificar o recuperar,
se bloquea el avance. El CI comprueba pérdida de notificación, bloqueo del ciclo,
muerte abrupta y teardown de la unidad. No mata PID 1 ni demuestra supervivencia
a un fallo global de PID 1/kernel/host. Ante ese fallo: no recuperar por reloj;
restablecer el host y comprobar unidad/cgroup/backend antes de avanzar.

## Acreditación pendiente en CI Ubuntu

El workflow operativo conserva triggers automáticos completos, versiones,
lockfiles, parche PDF, HTTP fake, base testing aislada, límites y lista cerrada
de evidencias. tests.yml no cambia. Los casos nuevos usan systemd-run real con
usuario sin root y mounts de código read-only; sudo solo pertenece al observador
de la VM desechable de GitHub. No se instala un runner en EC2.
No se transfieren contraseñas/tokens del entorno: solo valores ficticios fijos
para stateoftheart_testing y la fixture .env.testing del runner efímero.

Después de revisión/publicación autorizadas: Actions → file-search-linux-operational
→ Run workflow, seleccionar el mismo SHA/ref publicado y los scopes:

1. blocked: exactamente failure-db-lock, query-db-lock, http-timeout-descendants.
2. boundary: startup ausente/incompleto, bloqueo preprocesamiento, baseline
   PostgreSQL sin sondeo y modos POSIX de los tres discos privados.
3. scientific: cinco casos nativos; timeout SQL/descendientes a 150 y muerte
   con/sin recibo. Espera monotónica real de 210 s, reserva/cola/opciones reales,
   intentos, exclusión, generaciones, publicación recuperada sin otro transporte y plazo persistido restante al reiniciar.
4. full: regresión de todo el harness, incluidos los 39 históricos afectados
   por el nuevo lanzamiento/cgroup. Reutilizar el full automático del mismo SHA
   si existe; no duplicar esa ejecución manualmente.

Los checks focalizados tienen identidad diferente de la conformidad completa.
No aceptar skips, suite vacía o incompleta. Una falla de systemd/cgroup es un
bloqueo de entorno, nunca permiso para sustituirlo por un mock.
Prerrequisitos comprobados por CI: PID 1 systemd, cgroup v2, PCNTL/POSIX,
systemctl accesible y verificación de las dos plantillas. Límite del paso 40 min
conservado. Artefacto saneado 7 días: environment.json, observations.jsonl,
junit.xml. Descriptores, PDFs, autoridades ficticias y diarios quedan privados.

## Instalación futura mínima en Ubuntu/EC2

**Procedimiento pendiente de autorización separada. No ejecutado en AWS.**
Primero acreditar CI Linux. Mantener el pin de autoridad vacío, la aprobación
operativa false y el transporte real cerrado durante instalación y ensayo fake.

El administrador Ubuntu, no deploy/worker, deberá:

1. Confirmar systemd --version, /proc/1/comm, cgroup v2, PHP CLI PCNTL/POSIX y
   PostgreSQL 18. Comprobar pg_settings para client_connection_check_interval
   (context user). No modificar el servidor global.
2. Crear grupo de sistema stateoftheart-runtime y usuario sin login/sudo
   stateoftheart-worker con ese grupo; agregar solo www-data al grupo runtime.
   Revisar pertenencias y reiniciar PHP-FPM de forma controlada para incorporarlas.
3. Conservar código/releases/current, ejecutables y ops fuera de escritura del
   worker. Precompilar bootstrap/cache como deploy antes de ejecutar la unidad.
   Permitir lectura de shared/.env al grupo runtime (0640), sin cambiar APP_KEY.
4. Preparar shared/storage con grupo runtime y directorios setgid (2770), sin
   acceso a otros usuarios; revisar archivos privados existentes y dar solo el
   acceso de grupo necesario (0660). Revisar enlaces antes de cualquier cambio;
   no aplicar chmod/chown recursivo al repositorio ni tocar PDFs/datos por contenido.
   Precrear tambien app/private/document-locks y app/private/file-search-locks
   dentro de shared/storage, con propietario operativo aprobado, grupo runtime
   y modo 2770, antes de que PHP-FPM o el worker los utilicen. Sus constructores
   usan 0700 solo cuando la carpeta no existe; entre UIDs distintos eso impide
   compartir los locks. Con umask 0007, los nuevos inodes .lock quedan 0660.
   No borrar/recrear locks activos ni cambiar sus rutas: se conserva flock y el
   mismo inode para exclusion. Auditar de forma acotada los inodes existentes.
   Probar lectura de documentos y lectura/escritura cruzada de un archivo sintético
   entre www-data y stateoftheart-worker; Windows no acredita este permiso.
5. Instalar plantillas root:root 0644 en /etc/systemd/system. Crear directorio
   /etc/stateoftheart root:root 0755 y, cuando corresponda al ensayo aprobado,
   EnvironmentFile root:root 0600 con TRIAL_OPERATOR=stateoftheart-worker.
   No guardar credenciales Gemini en esa variable ni emitir autorización aquí.
6. La autoridad pública, aprobación, hash y configuración quedan root-owned,
   legibles por el worker sin escritura. El diario existente state.jsonl requiere
   padre root-owned no escribible, inode root:stateoftheart-runtime 0660 y atributo
   append-only efectivo. Añadir ReadWritePaths únicamente para ese archivo
   /etc/stateoftheart/file-search-trial/state.jsonl mediante drop-in root-owned.
   Nunca dar escritura al directorio de autoridad ni fabricar/recrear estado perdido.
7. Ejecutar systemd-analyze verify sobre las unidades instaladas y daemon-reload.
   No enable/start: no hay instalación al arranque ni worker real autorizado.
   Más adelante, una unidad por run firmada; su instancia debe coincidir con el
   run autorizado y --operator con la identidad efectiva stateoftheart-worker.

Verificación posterior, sin imprimir .env o diarios: systemctl show de la unidad
para MainPID, InvocationID, ActiveState, ControlGroup, User, Group, NotifyAccess,
WatchdogUSec, señales, KillMode, límites, Delegate, ProtectSystem y capacidades;
comprobar cgroup.procs vacío y pg_stat_activity sin el prefijo del run antes de
recuperar. Verificar stat/namei/getfacl/lsattr de rutas protegidas y journal,
negación efectiva de escritura de código/config/autoridad y permisos POSIX reales.
No basta con que el texto de la unidad contenga las opciones correctas.

No ejecutar el harness reconstructivo contra la base EC2: solo contra una
stateoftheart_testing aislada. La conformidad fake de esa máquina requiere
procedimiento y base testing separados; no se confunde con una prueba sobre datos reales.

Impacto acumulado de despliegue: la release activa recibida sigue en 8d8f31f.
Además del frontend del SHA aprobado y Composer con parche PDF, están pendientes
cinco migraciones funcionales, PHPWord/Math y extensiones DOM/XML/GD/ZIP, disco
privado scientific_products, respaldo previo y comprobaciones de instalación.
Este incremento no añade migraciones ni dependencias; añade las unidades, protocolo,
grupo/permisos runtime y sondeo por sesión. No afecta a APP_KEY/datos persistentes.
OIDC/SSM, automatización, transferencia externa del respaldo y restauración siguen
pospuestos. No se configura ni despliega nada en EC2 en esta entrega.

## Resultados locales y límite de la entrega

Entorno Windows; sin distribución WSL utilizable ni Docker/gh. Cero casos
operativos Linux ejecutados aquí. No se presentan pruebas Windows ni HTTP fake
como prueba de terminación, cancelación remota o conformidad EC2.

- Protocolo puro: 3 pruebas, 17 aserciones aprobadas.
- Ámbito/firma/entrada bloqueada documental: 5 pruebas, 27 aserciones.
- Carga/autoridad y dispatch científico nativo en proceso: 3 pruebas, 33 aserciones;
  conserva su alcance previo, no acredita daemon ni 210 s Linux.
- Recuperación documental abandonada: 3 pruebas, 102 aserciones.
- Disco privado: 1 prueba/4 aserciones; carga/aislamiento PDF: 4 pruebas/41 aserciones. Aprobadas.
- Sintaxis de 17 archivos PHP y Pint --test: aprobados. PHPStan productivo nivel 7: cero errores.
- actionlint 1.7.12: ambos workflows aprobados, sin ShellCheck/Pyflakes externos. Bash -n y selección inerte de los cuatro scopes aprobados; scope inválido falla.
- Formato Markdown --write/--check aprobado; 25 enlaces locales verificados, extracción de helpers equivalente salvo campos públicos/hash necesarios para el descriptor.
- Índice vacío; patrones de claves/tokens y archivos candidatos revisados sin coincidencias. Evidencias generadas y archivos privados excluidos. Workflow funcional y lockfiles intactos.
- git diff --check aprobado; resultados completos y límites de entorno se conservan en static-review.json y logs privados.

Evidencia privada ignorada: storage/app/private/linux-boundary-20261129/.
No se repitió la integración científica completa ni inicialmente los 39 casos.
La extracción de helpers de IntegratedTrialTest solo permite reutilizar preparación
fake C6/A; no modifica las aserciones ni las funcionalidades científicas.

Siguiente paso mínimo: revisar/publicar este incremento bajo autorización;
ejecutar blocked en CI real y luego las selecciones por impacto indicadas.
Solo tras evidencia efectiva y conformidad fake específica EC2 podrá revisarse
la habilitación independiente del ensayo real. Los tres bloqueos permanecen
**pendientes de acreditación**, aunque su corrección candidata está implementada.
Sin staging, commit, push, permisos reales, credenciales, tráfico proveedor,
migraciones fuera de testing ni cambios AWS.

## Corrección posterior de inicialización

El CI operativo posterior falló antes de alcanzar 35 escenarios por el rechazo
de CapabilityBoundingSet y detectó un fallo independiente de permisos. Véanse
[diagnóstico y selección inicial actualizados](INICIALIZACION_LINUX_2026_11_29.md).
Los resultados locales anteriores se conservan como históricos, no como
conformidad de los escenarios que ese CI no llegó a ejecutar.
