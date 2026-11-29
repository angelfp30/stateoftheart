# Inicialización Linux: propiedades vacías y almacenamiento privado

29 de noviembre de 2026. Corrección local para revisión; no concede conformidad
Linux, despliegue AWS ni transporte real. Sustituye las instrucciones de
selección inicial del [informe anterior](FRONTERA_EXTERNA_LINUX.md).

## Ejecución recibida y atribución

- Registro adjunto conservado íntegro en almacenamiento privado ignorado:
  storage/app/private/linux-initialization-20261129/failed-ci.md.
  SHA-256 f842850dec324bf78ca066d905dc9017cb749e16aef6f00c8590c4d99bfe63be.
- El registro contiene 36 fallos, 16 aprobados, 871 aserciones y 940.93 s.
  No contiene SHA, URL, ID/intento de Actions, imagen Ubuntu ni versión systemd.
- HEAD local y refs/heads/main consultado coinciden en
  15d2b39615b660048e121b6503417f216df9e892. El incremento está publicado.
  Frente a fa2d952800200ff04d92e53b68f56e0073822f6a contiene los 25 archivos
  operativos identificados. Esto **no identifica el checkout del CI fallido**.
- El formato, nombres de pruebas y líneas del adjunto son compatibles con ese
  incremento. No son una prueba criptográfica del checkout ni del workflow.
- El candidato es file-search-linux-operational.yml; el log solo muestra su
  paso de Pest. Sin metadatos no se confirma ejecución, evento o intento exactos.
- No hay gh ni conector de Actions privado accesible. No se encontraron
  environment.json, observations.jsonl o junit.xml del fallo en el repositorio
  ni en el almacenamiento local inspeccionado; no se inventa su contenido.

El responsable debe cotejar URL/run ID/intento, evento, head SHA, checkout del
paso Checkout y artefacto file-search-linux-{run_id}-{attempt}. Comparar
GITHUB_SHA/environment.sha con el SHA realmente descargado, especialmente si
fue un PR con commit merge. El JUnit describe casos; no identifica por sí solo
el código. Se amplía la evidencia futura con checkout_sha obtenido de git,
workflow/ref/SHA, evento, run/attempt, imagen del runner, os-release y systemd.

## Rechazo común: qué acredita el registro

El análisis del adjunto confirma 35 fixture_error iguales:
worker_boundary_unit_properties:CapabilityBoundingSet.

| Clase                | Casos afectados |
| -------------------- | --------------- |
| FileSearchDaemonTest | 28              |
| ScientificDaemonTest | 5               |
| WorkerBoundaryTest   | 2               |

21 esperaban processing y 14 boundary. El rechazo ocurre entre 7.479 y 10.195 ms
tras options. Son rechazos anteriores al job, no 35 timeouts ni defectos
independientes. Ninguno de esos escenarios acredita el comportamiento que no alcanzó.

Las dos plantillas y la fixture fijan CapabilityBoundingSet vacío, un valor
válido y deliberado. El verificador consultaba systemctl show sin --all ni
selección explícita; el parser guardaba las propiedades presentes. Comparar
($properties[key] ?? null) con cadena vacía rechaza una propiedad omitida.
También rechazaría un conjunto no vacío: el mensaje original no distingue ambos.

systemctl documenta supresión de propiedades vacías en la consulta genérica:
[systemctl](https://www.freedesktop.org/software/systemd/man/latest/systemctl.html).
La hipótesis es consistente con las unidades, el código y el rechazo registrado;
el registro **no incluye la salida efectiva** que permita demostrar qué devolvió
aquel runner. No se presenta el sondeo preparado como comprobación ya ejecutada.

Corrección acotada:

- Consulta --all y allowlist explícita de propiedades; mustRun sigue rechazando
  un error de consulta. Parser distingue clave vacía presente de ausencia;
  salida malformada/duplicada y valores inesperados se rechazan.
- CapabilityBoundingSet y AmbientCapabilities deben existir y estar vacíos.
  AmbientCapabilities= se declara también en plantillas y fixture. No se añade
  ninguna capacidad ni se elimina un control de aislamiento.
- Se contrastan /proc/self/status: CapInh, CapBnd, CapEff, CapPrm y CapAmb a cero
  y NoNewPrivs=1. Previamente se comprueban MainPID, cgroup e InvocationID.
- La fixture registra una allowlist de show --all, presencia/valor del conjunto
  en show genérico y máscaras del mismo proceso. processing y salida correcta
  demostrarán que pasó la validación productiva, no solo que emitió options.
- La salida genérica completa no se publica: podría contener Environment.

## Almacenamiento: dos mecanismos diferentes

Versiones del lockfile inspeccionado: Laravel 13.40.0, Flysystem 3.36.0 y
flysystem-local 3.35.3. No se atribuyen estas versiones al runner sin su SHA.

En ese código, Storage::fake conserva del disco original solo throw; no hereda
visibility, directory_visibility ni permissions a menos que se pasen explícitos.
El test aprobaba solo throw al crear los fakes. El primer disco del bucle era
**documents**: su escritura no usaba el adaptador configurado en producción.
El 0644 observado encaja con creación 0666 filtrada por umask 0022, sin chmod
posterior de visibilidad. La umask original no está registrada, por lo que esa
parte es una inferencia, no una medición del proceso fallido.

El test se detuvo en el primer archivo: el log no acredita local ni
scientific_products. Los tres fakes estaban expuestos al mismo problema.
Además, hay un defecto productivo independiente: local no tenía visibility.
Flysystem escribe con file_put_contents y aplica setVisibility solo cuando se
configura; un mapa permissions aislado no fuerza chmod. documents y
scientific_products sí tenían visibility privada en producción.

Cambios mínimos:

- local declara visibility=private; los tres discos privados declaran
  directory_visibility=private y conservan mapas 0660/0770. public no cambia.
- El caso de permisos existente conserva sus aserciones y ahora utiliza
  adaptadores nuevos con toda la configuración productiva, raíces únicas y
  escritura nueva. Informa disco, modo, grupo y setgid; no reutiliza un adaptador
  resuelto ni corrige a posteriori el modo del archivo para obtener un verde.
- linuxConfigureFixture pasa explícitamente la configuración productiva a los
  fakes documentales. Storage::fake sigue imponiendo su raíz de testing; nunca
  se escribe sobre el root productivo. Los helpers científicos funcionales no cambian.
- mkdir está afectado por umask aun con directory_visibility: 0770 requiere
  el perfil runtime 0007. El worker ya lo tenía; la fixture ahora lo replica.
  Se incluye drop-in php8.3-fpm.service.d/stateoftheart-runtime.conf para futura
  instalación autorizada en el host dedicado. No se configura FPM ni AWS aquí. El archivo se instalaría root:root 0644 en /etc/systemd/system/php8.3-fpm.service.d/stateoftheart-runtime.conf, solo con autorización posterior; verificar UMask efectiva del servicio y de sus procesos, grupos y una escritura nueva antes de afirmar compatibilidad FPM.
- Las pruebas restauran la umask incluso si falla la preparación. El chmod
  sobre una raíz sintética nueva establece solo el setgid previsto por el diseño;
  no se hace chmod del archivo probado ni de datos históricos.

El grupo runtime y directorios setgid siguen siendo imprescindibles: umask no
cambia el grupo propietario. Una sonda CI con otro UID y el mismo GID comprueba
lectura/escritura cruzada y herencia de grupo en los tres discos. Es una prueba
POSIX entre identidades; **no ejecuta PHP-FPM real**. El perfil efectivo del FPM
EC2, sus grupos/Umask y archivos existentes deberán verificarse posteriormente.
No cambian APP_KEY, cifrado/recibos, autorización, directorio real documents,
almacenamiento persistente ni los permisos específicos de autoridad/diario.

## Esperas y controles negativos

awaitEvent ahora detecta fixture_error terminal o salida sin evento inmediatamente.
Conserva el evento exigido, plazo y evidencia de marcadores; no convierte fallos
en skips ni prolonga esperas.

El negativo missing-notify anterior podía pasar por un rechazo de capacidades
anterior al escenario. No verificaba la causa; el registro de aprobados no la
muestra. Ahora exige worker_boundary_notify_socket y options. El negativo
incomplete-notify enviaba READY= antes de entrar al daemon; no recorría el
verificador. Ahora exige evidencia del fragmento, ausencia de fixture_error y
options, Result=timeout y muerte dentro de 19..25 s del arranque de la unidad, usando InactiveExitTimestampMonotonic y no el instante posterior de bootstrap PHP. Se conservan
sus aserciones originales de ausencia de reserva/HTTP y desaparición del backend.

## Selección inicial Ubuntu y publicación controlada

No se cambia ningún trigger de push/PR ni la selección automática full.
No se usan skip-ci, desactivación temporal del workflow o un check verde reducido
con identidad de conformidad completa.

Tras revisión y autorización independiente de commit/publicación:

1. Publicar la corrección en una rama temporal, por ejemplo fix/linux-initialization,
   **sin push a main y sin abrir PR todavía**. Sus pushes no disparan estos workflows:
   ambos escuchan push solo a main; abrir PR sí ejecutaría los automatismos completos.
2. GitHub → Actions → file-search-linux-operational → Run workflow → Use workflow
   from: fix/linux-initialization → scope: boundary → Run workflow.
   El workflow ya existe en main y se pueden despachar otras ramas.
   [GitHub](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/manually-run-a-workflow).
3. boundary ahora selecciona parser/capacidades, inicialización documental y
   científica con un solo job/HTTP fake, interoperabilidad por grupo, negativos
   de notificación y permisos. Usa --bail y filtro explícito; excluye inicialmente
   la espera 95 s y el baseline PostgreSQL, que permanecen en full.
4. Cotejar checkout_sha con el commit revisado, event/ref y versión systemd;
   revisar JUnit y observations. Dos escenarios initialization deben mostrar
   processing/completed, mismo PID/InvocationID/cgroup, capacidades nulas y
   comparación de consulta vacía. Si falla, detener la ampliación y diagnosticar.
5. Solo tras éxito: repetir Run workflow en **la misma rama/SHA**, scope=blocked,
   para failure-db-lock, query-db-lock y http-timeout-descendants. Conservar
   muerte de grupo/backend antes de liberar el bloqueo del observador.
6. Tras blocked satisfactorio: scope=scientific en el mismo SHA. Conserva sus
   cinco casos: 150/180/210, conexión/cola, exclusión, generaciones, recibo/no
   recibo y deadline persistida; sin repetir integración P1–P6 completa.
7. Solo entonces integrar mediante el procedimiento aprobado. PR/push a main
   disparan full automáticamente. Reutilizar esa evidencia del SHA efectivamente
   probado; no ejecutar full manual además del automático del mismo SHA.

No se crea ni publica ahora esa rama. No se dispara CI desde esta entrega.
Alternativa con CLI ya autenticado, después de la publicación autorizada:

```sh
gh workflow run file-search-linux-operational.yml --ref fix/linux-initialization -f scope=boundary
# Solo después de boundary aprobado:
gh workflow run file-search-linux-operational.yml --ref fix/linux-initialization -f scope=blocked
# Solo después de blocked aprobado:
gh workflow run file-search-linux-operational.yml --ref fix/linux-initialization -f scope=scientific
```

La lista cerrada del artefacto sigue siendo environment.json, observations.jsonl
y junit.xml (7 días). El recuento histórico 52 no se presenta como un nuevo
resultado: full conserva esos casos y añade la inicialización preparada.

## Resultados y pendientes

- Nuevas pruebas locales: 11/11, 53 aserciones (27465 ms). Parser distingue
  vacío/ausente/inesperado, rechazo de máscaras y escritura/configuración de
  los tres adaptadores. Windows no acredita sus bits POSIX ni systemd.
- Regresión por cambio de configuración: carga PDF y aislamiento HTTP local,
  4/4, 41 aserciones (110917 ms), PostgreSQL stateoftheart_testing y sin proveedor.
- PHPStan productivo: cero errores. Sintaxis de 13 PHP y Pint --test aprobados.
- actionlint de ambos workflows aprobado (ShellCheck/Pyflakes externos deshabilitados); sintaxis PHP de metadatos y Bash/selección inerte de scopes aprobadas, sin ejecutar Pest operativo.
- Formatter Markdown --write/--check, 16 enlaces locales e invariantes de triggers/casos previos aprobados. git diff --check aprobado; índice vacío y evidencias privadas ignoradas.
- Workflow funcional, lockfiles, casos científicos previos, límites documentales y autoridad inalterados. Sin patrones de claves/tokens en los archivos candidatos.
- Se conservan todos los tests anteriores; el helper de preparación científica
  nativa se extrae sin cambiar sus casos, para reutilizar una unidad inocua.
- Evidencia local privada: storage/app/private/linux-initialization-20261129/.
  No se ejecutaron los 52 casos, tres bloqueos, systemd, máscaras Linux ni sonda
  entre UIDs aquí. No se ejecutó ninguna suite científica completa.

Riesgos concretos pendientes: comportamiento real de show del runner, siguientes
controles de inicialización, atributos del cgroup, modo/grupo efectivos bajo
umask, muerte y salida de backend antes de desbloquear, redelivery/recuperación
científicos. El cambio de visibilidad no transforma permisos históricos: revisión
acotada de archivos y FPM real en EC2 sigue pendiente, sin chmod indiscriminado.
El estado 39/42 anterior y las 16 aprobaciones del CI fallido no acreditan por
sí solos la nueva frontera. Conservados plazos, aislamiento, supervisión,
generaciones, presupuestos, incertidumbre remota y limpieza conservadora.

Sin staging, commit, push, AWS, migraciones fuera de testing, permisos reales,
credenciales Gemini o tráfico real. Aprobación Linux false y transporte cerrado.

## Seguimiento boundary: separación de identidades CI

Base local: rama `fix/linux-boundary-conformance`, HEAD
`015e791f40554d0489852df5e9715be4c7640f47`; main conserva
`15d2b39615b660048e121b6503417f216df9e892`.

El responsable comunica boundary: 8 aprobadas, 1 fallida, 5 pendientes,
38 aserciones, 1.09 s. Informa capacidades vacías/cero, NoNewPrivs=1,
KillMode=control-group y default_capability_present=false con valor null:
la omisión de propiedades vacías queda confirmada en ese runner. Se conserva
íntegro el parser aprobado. La detección terminal inmediata también funcionó.
No se recibió aquí un nuevo archivo/artefacto con checkout_sha/run/intento;
el SHA esperado no se presenta como checkout cotejado independientemente.

El siguiente rechazo es worker_boundary_mutable_code. El control productivo
recorre, en orden, artisan, app, bootstrap, config, vendor y ops y rechaza
is_writable(base_path(ruta)). La fixture de 015e791 obtenía User del UID del
observador: runner. La unidad productiva ya usa stateoftheart-worker, distinto
del propietario deploy. El registro comunicado indica UID/GID 1001 y Group
vacío, coherente con el grupo primario implícito de runner. Compartir identidad
con el propietario del checkout explica el rechazo. Artisan es el primer
candidato; sin el artefacto y stat del runner no se certifica cuál fue la ruta
exacta, su destino real, modo ni los grupos suplementarios de esa ejecución.
ProtectSystem=strict no sustituye la separación de propietarios exigida por
el control y no se elimina ni se modifica el control para aprobar la fixture.

Corrección limitada al workflow y fixtures:

- Crear stateoftheart-worker sin home/login ni grupos sudo/admin. Observador
  runner propietario del checkout; GID primario del observador reutilizado
  explícitamente como grupo runtime desechable. Sin sudo para el worker.
- ACL de solo tránsito en ancestros del checkout, nunca permiso de escritura.
  setfacl debe estar disponible en el runner. Preflight sigue enlaces de código,
  dependencias, configuración y fixtures con find -L -writable como worker;
  cualquier error o ruta escribible detiene la preparación. PHP tampoco debe
  ser escribible por esa identidad. No se amplían permisos del código.
- Solo storage de este runner desechable recibe grupo runtime y setgid; umask
  0007 para observador/worker. No es un chmod de históricos en producción.
- Autoridad/descriptor 0640 y directorio 2750, protegido además por un montaje
  ReadOnlyPaths. Diario y marcador preexistentes 0660 con excepciones exactas
  ReadWritePaths dentro de ese montaje. El worker puede escribirlos, no
  sustituir autoridad ni su directorio. No se cambia la firma ni la autoridad
  ficticia y no se habilita transporte real.
- Diagnóstico allowlist de rutas lógicas/reales, enlaces, UID/GID, modos,
  grupos efectivos/suplementarios, ancestros y propiedades del namespace.
  Sondas efectivas: abrir archivo r+ sin escribir contenido y crear/eliminar
  un directorio aleatorio; ninguna debe poder escribir código ni ancestros.
- Inicialización documental/científica conserva procesamiento inocuo HTTP fake,
  identidad PID/invocation/cgroup y checks de capacidades. Añadido un negativo:
  raíz de datos runtime con artisan escribible, sin cargar ejecutables de esa
  raíz; el guard productivo debe rechazar antes de reserva/HTTP por la causa
  exacta worker_boundary_mutable_code, con ruta y acceso efectivo registrados.
- Tres discos privados y sonda entre UIDs del mismo grupo se conservan. No
  cambia configuración de discos, unidades productivas, parser ni timeouts.

Validación local de este seguimiento: sintaxis de tres PHP y Pint aprobados;
actionlint del workflow aprobado sin ShellCheck/Pyflakes externos. No se
repiten los ocho casos unitarios acreditados ni suites funcionales o de BD.
Windows no acredita systemd, ACL/POSIX, namespaces ni la nueva identidad.
La nueva prueba negativa y las aceptaciones quedan pendientes de Ubuntu.

Tras revisión/publicación separadamente autorizadas, ejecutar únicamente:

```sh
gh workflow run file-search-linux-operational.yml --ref fix/linux-boundary-conformance -f scope=boundary
```

Cotejar environment.json (checkout_sha del futuro commit, scope/ref/run/intento)
y revisar observations.jsonl/junit.xml del artefacto. Conservar --bail y no
avanzar a blocked/scientific/full si boundary falla. Triggers main/PR y scopes
no cambian. Los tres bloqueos originales continúan pendientes; esta corrección
no acredita terminación ni cancelación remota. AWS no requiere rediseño ni
nuevos servicios: sigue pendiente instalar/verificar el usuario/grupo runtime,
propietario deploy, ancestros/symlinks y autoridad/diario según diseño aprobado.
Sin staging, commit, push, AWS, migraciones, Gemini real ni permisos reales.

## Boundary: job_exception antes de HTTP

Base local e66cf474145bab22080b212903dd38f4d4004c90, rama
fix/linux-boundary-conformance. main conserva 15d2b396. El nuevo adjunto no
incluye environment.json ni checkout_sha/run/intento; no se atribuye su checkout
al HEAD local sin cotejo. Resultado: 8 aprobadas, 1 fallo, 6 pendientes,
38 aserciones, 2.47 s. Copia privada ignorada:
storage/app/private/linux-initialization-20261129/boundary-job-exception.txt.
SHA-256 del adjunto: cc8bc8980c85faff8ae3736207d7a95f64245c663841c8fa3ff32d3dc40a2573.

Evidencia directa del worker documental observado: UID 1002/GID 1001,
stateoftheart-worker, MAINPID 3712 e InvocationID consistente, capacidades cero,
NoNewPrivs=1, ProtectSystem=strict, KillMode=control-group y umask 0007.
Codigo/ancestros no escribibles mediante is_writable y sondas efectivas;
autoridad/descriptor y directorio protegidos, diario escribible. Alcanza
file_search_trial, file-search-trial-1, processing, reserva attempts=1,
timeout 90, async signals y PostgreSQL check 250ms. No se reproducen los dos
rechazos anteriores. Esto no acredita el caso cientifico ni un job completado.

Secuencia: boot/options/processing/job_exception/exit(0), sin HTTP. Diferencia
processing-exception: 0.067662906 s. Exit cero corresponde al daemon, no al
resultado del job. El harness anterior descartaba el objeto exception recibido
en JobExceptionOccurred. Ni la clase ni el mensaje aparecen en el adjunto.
No puede identificarse una causa de permisos ni un defecto productivo con esa
evidencia. No se realiza ninguna correccion de permisos o produccion.

Recorrido inspeccionado: AdvanceFileSearchPreparation -> assertJob/entry ->
FileSearchStoreCreation -> revalidacion RequestFileSearchPreparation, locks y
admision, barreras, gateway, HTTP fake. El fake no usa archivos auxiliares de
transporte; reconstruye datos desde BD. PDF usa el disco documents, autoridad,
diario y descriptor ya tienen rutas configuradas. No se detecto evidencia de
un nuevo recurso inaccesible. FileSearchStoreCreation sustituye algunos errores
internos por store_preparation_blocked sin encadenar previous; ese original no
puede recuperarse retrospectivamente mediante un listener. Se conserva la
proteccion productiva que evita publicar SQL/bindings/rutas privadas.

Fuentes existentes: Laravel Worker entrega la excepcion al evento y luego al
reporter; por configuracion podria quedar en storage/logs/laravel.log y, con
tries=1 y failed driver database-uuids, en failed_jobs de la BD efimera. No se
han recibido esas fuentes. systemd-run --pipe captura stdout/stderr en Process,
pero el harness no los publica; el journal no garantiza contener esa salida.
El artefacto actual permite environment.json, observations.jsonl y junit.xml:
no incluye logs Laravel, BD ni payloads. El nuevo adjunto solo incluye marcadores.
No se solicitan dumps de BD, logs completos, .env ni credenciales.

Incremento limitado al diagnostico:

- Nuevo LinuxWorkerDiagnostics: clase, archivo de codigo relativo y linea;
  mensaje solo por razones fijas permitidas o categoria de error de filesystem.
  Mensajes desconocidos redactados, cadenas de excepciones limitadas a tres,
  traza hasta ocho frames sin argumentos ni objetos. Nunca SQL, payloads o
  contenido de documentos. Un wrapper sin previous sigue siendo una limitacion.
- job_exception conserva contexto minimo (run/job, conexion, HTTP fake) en el
  marcador y en observations.jsonl, incluso si Laravel termina con exit cero.
- awaitEvent permite fallo inmediato optativo ante job_exception. Solo se activa
  al esperar http/processed en inicializacion; no cambia casos de recuperacion
  que esperan deliberadamente excepciones. No se omiten eventos/aserciones.
- Se conserva sin cambios el workflow, los scopes y las fixtures de recursos,
  el control productivo, identidades, montajes, discos y todos los tiempos.

Validacion local: seis pruebas focalizadas de sanitizacion y espera temprana,
21 aserciones aprobadas. Son pruebas de datos/observador en Windows, no
acreditacion nativa Linux. Sin BD/migraciones, sin repetir parser/capacidades,
sin blocked, scientific o full. Sintaxis de los PHP afectados, Pint, formato
Markdown/enlaces y git diff --check se verifican en esta entrega.

Siguiente paso, despues de revision y publicacion separadamente autorizadas:

```sh
gh workflow run file-search-linux-operational.yml --ref fix/linux-boundary-conformance -f scope=boundary
```

Revisar environment.json y cotejar checkout_sha con el futuro commit publicado;
si falla otra vez, observations.jsonl debe conservar job_exception sanitizado y
junit.xml su fallo. Se pidieron solo esos artefactos de la ejecucion recibida
y, si sigue disponible, el extracto saneado de la excepcion Laravel del job.
No ejecutar otros scopes hasta aprobar boundary. Sin impacto adicional AWS,
sin correcciones especulativas y sin conformidad Linux completa.

## Artefacto recibido: ejecucion 46306054711, intento 1

Actualiza la incertidumbre de identificacion indicada en la seccion anterior.
El responsable facilito environment.json y junit.xml mediante la conversacion.
sha, checkout_sha y workflow_sha coinciden exactamente con
`e66cf474145bab22080b212903dd38f4d4004c90`. Workflow
file-search-linux-operational, workflow_dispatch, scope boundary, ref
refs/heads/fix/linux-boundary-conformance. Ubuntu 26.04.1 LTS, imagen ubuntu26
20261122.9.1, systemd 259 (259.9-0ubuntu0.1), PHP 8.3.37 y kernel
7.0.0-1020-azure. pcntl/posix activos, HTTP fake y linux_approved=false.
No se equipara este runner a EC2 Ubuntu 24.04.

JUnit registra nueve casos ejecutados: ocho unitarios aprobados y un error
RuntimeException en inicializacion documental (dataset false), 38 aserciones,
1.947465 s de tiempo JUnit. Los seis pendientes del log no son seis skips:
JUnit indica skipped=0; --bail impidio ejecutarlos. No acredita inicializacion
cientifica ni finalizacion satisfactoria del job documental.

Ausencia de observations.jsonl explicada cotejando el codigo de ese SHA:
la primera escritura de WorkerInitializationTest ocurre despues de http,
processed, exit y las aserciones. El error en awaitEvent('http') impidio
alcanzarla. Los unitarios previos no escriben observaciones y --bail impide
los siguientes productores. El worker solo escribia job_exception sin datos
en su marcador privado, no en observations.jsonl. El workflow ya incluia
observations.jsonl en la allowlist y ejecutaba upload-artifact con always()
tras este fallo. Por tanto, no hay evidencia de exclusion del uploader: el
archivo no se genero en el recorrido ejecutado. environment.json y junit.xml
si fueron generados y publicados. No basta precrear un archivo vacio.

El contenido de error del JUnit repite el marcador del log: no incluye clase,
mensaje ni traza de la excepcion del job. La unica traza corresponde al
observador que esperaba HTTP. No permite recuperar la excepcion original.
No hacen falta mas copias de estos mismos archivos ni repetir el diagnostico
acreditado de capacidades/identidades.

La correccion local ya preparada cubre esta perdida: el listener serializa
solo el diagnostico permitido del Throwable y escribe observations.jsonl antes
de publicar job_exception al marcador. Asi el observador no puede detectar
ese marcador y finalizar la unidad antes de persistir el diagnostico.
Una escritura fallida no se ignora: genera un fallo explicito del harness.
La ruta ya esta incluida en el artefacto, sin ampliar su allowlist ni subir
logs/payloads privados. La persistencia efectiva bajo systemd sigue pendiente
de la proxima boundary. No se promete recuperar una causa interna que el
codigo productivo haya descartado sin previous; se preserva fielmente la
excepcion que Laravel entrega, con las redacciones de seguridad indicadas.

Se reutilizan los seis tests/21 aserciones locales y controles estaticos ya
aprobados: no cambia PHP ni el workflow en este seguimiento. Solo se actualiza
documentacion y resumen privado de procedencia; no se presenta ese resumen
como una copia original de los archivos. Estado local: siete archivos del
incremento pendientes, indice vacio. main/AWS/produccion intactos.
Siguiente scope exclusivamente boundary despues de revision/publicacion
separadamente autorizadas; blocked/scientific/full permanecen pendientes.

## Seguimiento 38500de1: diagnostico sin ocultar la causa primaria

SHA comunicado y confirmado por el responsable:
38500de1a370fdb3354238a0deb9f19865d465ec. La nueva secuencia comunicada es
boot/options/processing/exit(0), sin job_exception, HTTP ni observations.jsonl:
8 aprobadas, 1 fallo, 6 pendientes, 38 aserciones, 0.89 s. No se dispone aqui
de un nuevo stat/ACL del runner ni del run_id de esta ejecucion. No se afirma
que reproduzca exactamente la excepcion del job anterior.

El diff 38500de1 frente a e66cf474 introdujo un fallo en el propio diagnostico:
el listener de JobExceptionOccurred intentaba escribir observations.jsonl antes
de escribir el marcador. file_put_contents puede lanzar ErrorException por el
handler Laravel, antes incluso de la excepcion explicita de escritura del
harness. Ademas, la sanitizacion podia lanzar otra excepcion. Laravel captura
una excepcion del listener en su bucle de trabajo, la pasa al reporter y puede
salir normalmente por max-jobs=1. No llega al catch exterior de la fixture:
por eso no se garantiza fixture_error ni un codigo distinto de cero. La ausencia
de job_exception no demuestra ausencia de excepcion del job. Se corrige esta
vulnerabilidad del harness; no se atribuye un defecto nuevo a produccion.

Hipotesis de permisos sustentada por el orden exacto del workflow:
la preparacion aplica grupo/setgid a storage existente; despues mkdir -p crea
linux-operational como runner antes de umask 0007. Con umask 0022 y sin ACL
predeterminada de escritura, la nueva carpeta queda 2755 (setgid heredado),
UID runner y GID runtime. El worker comparte GID pero no puede crear un archivo.
ProtectSystem=strict con ReadWritePaths=storage habilita el montaje, no concede
permisos POSIX. No hay ajuste posterior de esa carpeta. Faltan bits/ACL efectivos
de esa ejecucion para confirmar ese error concreto de escritura. No se amplian
permisos: el worker deja de escribir el artefacto; lo hace el observador que
crea y posee esa carpeta. La proxima sonda registra UID/GID/modo/ACL numerica
y un intento inocuo de crear/eliminar un archivo desde el namespace del worker.

Canal simplificado y responsabilidades:

1. El listener sanitiza la excepcion original y la publica en el marcador ya
   probado. No intenta crear observations.jsonl. Si la sanitizacion falla,
   conserva al menos clase/origen sin mensaje crudo. No lanza errores del
   diagnostico de vuelta a Laravel.
2. Si falla escribir el marcador, usa una unica linea stderr prefijada
   SOTA_JOB_EXCEPTION con el mismo JSON sanitizado. systemd-run --pipe la entrega
   a Process; el observador acepta solo ese prefijo, nunca stdout/stderr crudo.
3. El observador exporta la evidencia recibida antes de informar salida/fallo
   temprano y en finally de killAndConfirm, incluso si falla una asercion o la
   limpieza. No se ejecuta limpieza del marcador antes de conservarlo.
4. Si falla la exportacion, devuelve false y publica SOTA_EVIDENCE_PERSIST_FAILED
   con el registro saneado en stderr del observador, disponible en el log de
   Actions. No reemplaza la causa original por una excepcion de escritura.
   Si la ruta de exportacion es inaccesible no puede prometerse un JSONL alli:
   se conserva el respaldo en el log, sin relajar las aserciones.
5. La evidencia distingue exceptions, http_seen, processed_seen, exit_code y
   eventos; exit cero nunca se interpreta como job correcto. Un marcador corrupto
   o ilegible sigue causando fallo explicito, no skip ni exito.

Todo queda en harness/fixtures. Sin cambios a produccion, unidades, capacidades,
identidades, grupo runtime, montajes, autoridad, diario, perfiles ni recuperacion.
No se toca el error opaco store_preparation_blocked ni se inventa su causa.

Acreditacion local integral del canal: nueve pruebas/48 aserciones aprobadas.
Tres escenarios nuevos ejecutan procesos PHP reales de prueba (sin arrancar
Laravel, BD, worker nativo ni HTTP): excepcion conocida con salida cero; marcador
inaccesible con respaldo stderr; exportacion secundaria fallida conservando la
clase/origen y causa en stderr. Los casos previos se repiten solo porque cambiaron
sus helpers. No acreditan POSIX/systemd/terminacion Linux. Prueba y artefactos de
esta sonda usan datos sinteticos y no publican mensajes arbitrarios ni argumentos.

Siguiente ejecucion Ubuntu minima, tras revision y publicacion autorizadas:

```sh
gh workflow run file-search-linux-operational.yml --ref fix/linux-boundary-conformance -f scope=diagnostic
```

El nuevo scope diagnostic ejecuta exclusivamente WorkerDiagnosticTest (dos
casos, con --bail): excepcion inyectada conocida en JobProcessing del daemon
Laravel real y retorno por job eliminado deliberadamente sin ejecutar transporte.
Ambos conservan la frontera productiva e identidades existentes. Se verifica
clase/archivo/linea, recepcion, exportacion ante fallo temprano, respaldo ante
exportacion a una ruta deliberadamente invalida, salida cero y distincion entre
processed sin HTTP y job_exception. La inyeccion es fixture, no un cambio del
coordinador ni una prueba cientifica. Las migraciones de estos tests son solo
stateoftheart_testing; aqui no se ejecutaron.

Revisar environment.json (scope/checkout SHA), observations.jsonl y junit.xml;
los registros incluyen diagnostic_target con permisos/ACL y capacidad efectiva
del worker y boundary con los montajes efectivos. El respaldo de exportacion
aparece solo como JSON sanitizado en el log de Actions. No descargar ni subir
logs Laravel completos ni payloads. Solo tras diagnostic aprobado ejecutar
boundary en el mismo SHA. Si falla, detenerse: no repetir boundary ni ejecutar
blocked/scientific/full. Los automatismos main/PR y selecciones anteriores se
conservan; full incluye naturalmente los dos casos nuevos de su directorio.

Sintaxis/Pint de los PHP afectados, actionlint del workflow (sin ejecutables
externos ShellCheck/Pyflakes), sintaxis Bash, Markdown/enlaces y diff se revisan.
Conservar el historico anterior como evidencia, no como garantia de la version
actual: la promesa de persistir desde el worker antes del marcador queda
sustituida por este canal primario con exportacion independiente del observador.
Sin staging/commit/push, AWS, migraciones fuera de testing ni trafico real.

## Alineacion Ubuntu 24.04 y ejecucion unica diagnostic-boundary

Se conservan integramente las nueve modificaciones de diagnostico aprobadas y
sus nueve pruebas/48 aserciones; no se repiten porque no cambia ningun PHP.
La ampliacion de esta entrega solo modifica workflow y documentacion existentes.

Runner operativo fijado en ubuntu-24.04. La
[imagen oficial de GitHub](https://github.com/actions/runner-images/blob/main/images/ubuntu/Ubuntu2404-Readme.md)
consultada documenta Ubuntu 24.04.5, systemd 255.4 y acl. Las directivas usadas
por las unidades y fixtures existen en systemd 255 (Type=notify, watchdog,
ReadWritePaths/ReadOnlyPaths, controles de capacidades, namespace y terminacion);
se contrastaron con
[systemd.service 255](https://www.freedesktop.org/software/systemd/man/255/systemd.service.html)
y [systemd.exec 255](https://www.freedesktop.org/software/systemd/man/255/systemd.exec.html).
No se identificaron impedimentos demostrables. La comprobacion efectiva de
PID1/cgroup v2, permisos, directivas y funcionamiento sigue en CI; fijar la
etiqueta no certifica equivalencia con el kernel/configuracion de EC2.
No se atribuyen los fallos previos a Ubuntu 26.04.

Se mantienen setup-php 8.3 con PCNTL/POSIX/PDO PostgreSQL, Composer v2,
PostgreSQL 18 en contenedor (no se usa el PostgreSQL 16 preinstalado de la
imagen), Node 22, lockfiles y parche PDF. El parche PHP efectivo y versiones
reales se siguen cotejando en environment.json. No se instala WSL ni se cambia
AWS. Las directivas y plazos productivos no se modifican.

Nueva seleccion adicional diagnostic-boundary, sin eliminar diagnostic,
boundary, blocked, scientific o full. En un unico job/checkout/servicio de BD,
con una sola preparacion de dependencias y frontend, ejecuta dos invocaciones
secuenciales con las selecciones existentes:

1. diagnostic: dos casos nativos sinteticos, --bail.
2. boundary: solo si la anterior devuelve cero, seleccion y aserciones intactas.

set -euo pipefail detiene el paso ante el primer error; cada Pest conserva
fail-on-empty/skipped/incomplete. No se ejecutan blocked/scientific/full en
esta seleccion. Procesos PHP separados evitan compartir estado de test entre
etapas; las migraciones de testing son secuenciales, nunca simultaneas.
El mismo checkout se utiliza en ambas y environment.json registra su SHA.

JUnit separados evitan perder la evidencia de la primera etapa:

- junit-diagnostic.xml: siempre que diagnostic llegue a emitir JUnit.
- junit-boundary.xml: solo si se inicia boundary.
- environment.json: scope diagnostic-boundary y checkout_sha de esa ejecucion.
- observations.jsonl: observaciones acumuladas del observador; respaldo
  sanitizado en el log si falla su exportacion.

La allowlist del artefacto agrega solo esos dos XML. Retencion de siete dias
y upload tras fallo conservados. Los scopes individuales mantienen junit.xml;
main/PR conservan ejecucion full automatica y filtros existentes.

Validacion adicional: actionlint aprobado (sin ShellCheck/Pyflakes externos),
Bash -n y ocho escenarios inertes de la orquestacion. Se simularon exito,
fallo diagnostic (una invocacion, boundary no comienza), fallo boundary y los
cinco scopes individuales. No se ejecuto PHP/Pest ni el frontend en esta prueba.
Formatter/enlaces/documentacion y git diff --cached --check se verifican antes
del commit autorizado. No se repiten las nueve pruebas aprobadas.

Proxima ejecucion unica, despues de publicar separadamente la rama:

```sh
gh workflow run file-search-linux-operational.yml --ref fix/linux-boundary-conformance -f scope=diagnostic-boundary
```

Cotejar el futuro commit publicado con checkout_sha, ambos JUnit y observaciones.
Si falla diagnostic, detenerse con su evidencia. Si falla boundary, recuperar
la excepcion sanitizada que Laravel entregue al listener; no prometer recuperar
causas internas descartadas sin previous. Las dos etapas siguen pendientes de
Ubuntu. Esta evidencia no habilita Gemini ni certifica EC2 o cancelacion remota.

## Store preparation blocked: acceso al lock documental entre UIDs

Artefactos de ejecucion 46311877551/1 cotejados: sha, checkout_sha y workflow_sha
7f8a540c60653b1495faa85cfa62717c5d222892, scope diagnostic-boundary,
Ubuntu 24.04.5, systemd 255.4, PHP 8.3.37. Diagnostic: 2 casos/31 aserciones
aprobados. Boundary: 8 aprobados, 1 error, 6 no ejecutados, 38 aserciones.
Copias originales conservadas solo en storage/app/private/linux-initialization-20261129/run-46311877551-1/.
No se vuelven a validar capacidades/identidades/proteccion de codigo.

La excepcion recuperada es FileSearchCoordinationException,
store_preparation_blocked, FileSearchStoreCreation.php:85, llamado por
AdvanceFileSearchPreparation.php:53. El catch exterior sustituye Throwable y
no conserva previous: el artefacto demuestra el rechazo, no la excepcion interna.
La causa de acceso se reconstruye mediante las condiciones deterministas del
checkout limpio y el recorrido efectivo; no se inventa un stat de locks ausente
en el artefacto.

1. linuxTrial crea el run con CreateAnalysisRun como runner. Esta accion usa
   ProjectFileLock::exclusive antes incluso de emitir la autoridad ficticia.
2. ProjectFileLock crea framework/testing/document-locks con mkdir(...,0700).
   No se versionan locks ni los precreaba el workflow; el setgid heredado no
   anade bits de acceso de grupo: el directorio queda owner-only (2700 si
   hereda setgid). Su propietario es el observador.
3. El job del worker stateoftheart-worker, UID distinto y GID runtime compartido,
   entra en FileSearchStoreCreation. Este revalida RequestFileSearchPreparation,
   que vuelve a ProjectFileLock. La ausencia de x de grupo impide atravesar
   la raiz y abrir project-ID.lock; acquire rechaza coordinacion fisica no
   disponible. El catch exterior lo convierte en store_preparation_blocked.
4. Manifiesto, operador ficticio y perfil ya pasaron entry/attach y preparacion
   del observador. La regresion local del mismo recorrido acredita sus
   condiciones funcionales. No se elimina ninguna comprobacion de autorizacion.
5. FileSearchProviderLock usa el mismo mkdir 0700. En un flujo puede crearlo el
   worker y bloquear recuperacion del observador, o crearlo el observador en
   preparacion cientifica y bloquear al worker. Debe preprovisionarse tambien.

Es una omision de preparacion del entorno compartido al separar las identidades,
no una razon para cambiar los locks ni debilitar el rechazo. Las clases de lock
no cambiaron al incorporar la frontera externa; antes la fixture ejecutaba el
worker con el mismo UID. El mismo requisito se aplica a las carpetas productivas
previstas en el diseno de grupo runtime.

Correccion minima: en el paso existente de preparacion CI, antes de usar la
fixture, install -d -m 2770 -g runtime_gid de solo dos rutas:
framework/testing/document-locks y framework/testing/file-search-locks.
No hay chmod recursivo adicional, cambio de rutas, borrado ni sustitucion de
inodes activos. Flock, issuer/lease y reentrancia permanecen intactos. Las
aperturas posteriores c+b usan umask 0007 y generan nuevos .lock 0660, con
el mismo grupo por setgid. No se modifican clases productivas ni defaults 0700.

La instantanea del worker anade metadatos permitidos de ambas raices y sus
inodes: propietario/grupo/modo, ausencia de symlink y acceso efectivo. El test
boundary documental/cientifico exige raiz 2770 del observador, GID runtime e
inodes 0660 escribibles por el worker; conserva HTTP/processed y demas aserciones.
Escenarios relacionados inspeccionados: preparacion de stores, revalidacion de
PDF, subida/cleanup que comparten ProjectFileLock, preparacion cientifica y
recuperacion que comparten FileSearchProviderLock. ProbeJournal no participa
en este transporte fake y no se cambia. No se repite P1-P6 completo.

El directorio de diagnostico 2755 esta confirmado por mode/ACL y worker_can_create=false.
No es un defecto residual del canal actual: el observador propietario escribe
el JSONL y hay exportaciones correctas del fallo documental. Hay exactamente
un SOTA_EVIDENCE_PERSIST_FAILED en el registro: contiene la RuntimeException
sintetica del primer caso y corresponde al destino-directorio deliberadamente
invalido de WorkerDiagnosticTest, que aprobo. No afecta al error documental.
Marcador, observador y respaldo stderr permanecen sin cambios.

Validacion local: regresion existente del primer store/checkpoint start_upload,
1 caso/9 aserciones aprobado (54074 ms). Nueva regresion de lock fisico no
disponible, 1 caso/12 aserciones aprobado (4629 ms): simula una raiz no-directorio,
comprueba store_preparation_blocked antes de HTTP y cero consumo, restaura solo
esa raiz sintetica y confirma un unico HTTP exitoso con la misma autoridad.
No simula permisos POSIX ni se presenta como evidencia entre UIDs. Su primer
intento detecto un callback fake registrado como objeto en vez de Closure;
se corrigio conforme a Factory::stubUrl y se repitio solo ese caso.
Total focalizado final: 2 casos/21 aserciones. Solo stateoftheart_testing,
sin migraciones fuera de testing. No se repiten diagnostic (2/31) ni sus pruebas
unitarias locales acreditadas, puesto que no cambian sus mecanismos.
Sintaxis/Pint de tres PHP, actionlint/Bash, formato/enlaces Markdown y diff
se comprueban; conformidad nativa de la correccion pendiente.

Proxima ejecucion despues de publicacion separadamente autorizada:

```sh
gh workflow run file-search-linux-operational.yml --ref fix/linux-boundary-conformance -f scope=boundary
```

Conservar Ubuntu 24.04. Recuperar environment.json, observations.jsonl y junit.xml,
cotejar el nuevo SHA, modos/acceso de locks y primer job documental/cientifico.
Solo tras aprobar boundary continuar blocked y scientific; no ejecutar full.
EC2 sigue intacta. Requisito de despliegue precisado en FRONTERA_EXTERNA_LINUX:
precrear app/private/document-locks y app/private/file-search-locks con grupo
runtime y 2770 antes de FPM/worker; revisar inodes existentes de forma acotada,
sin reemplazar locks activos ni aplicar permisos indiscriminados a datos.
No se emiten permisos reales, no se habilita Gemini y no hay trafico real.

## Boundary e0d23a2: primer documental aprobado y salida cientifica preboot

Ejecucion 46313447071/intento 1, workflow_dispatch, ref de la rama temporal,
scope boundary. environment.json coteja sha/checkout_sha/workflow_sha con
e0d23a281d27cea2e59fa786f729869863e78a5a. Ubuntu 24.04.5, systemd 255.4,
PHP 8.3.37. Artefactos originales conservados solo en directorio privado
storage/app/private/linux-initialization-20261129/run-46313447071-1/.

Ambos escenarios se llaman exactamente:
initialization securely processes one innocent native job with fake HTTP.
Dataset false: linuxConfigureFixture + linuxTrial, conexion file_search_trial,
cola file-search-trial-RUN, 90 s, tries=1. Dataset true: integratedConfigure +
scientificNativeFixture (integratedInput/Prepare, perfil cientifico firmado
ficticio, reloj monotono con offset inicial, job de generacion vigente),
conexion scientific_trial, cola scientific-trial-RUN, 150 s, tries=1. Ambos
limitan la fixture a un job y usan HTTP fake; ninguno habilita Gemini real.

El primer escenario aprobo 77 aserciones en 4.330450 s. observations contiene
initialization:document y secuencia boot/options/processing/http/processed/exit0.
Ambas raices de locks figuran 2770 del observador, grupo runtime y acceso del
worker comprobados: la correccion anterior queda acreditada para el documental.
Ocho casos unitarios previos aprobaron; no se repite su diagnostico.

El segundo escenario solo alcanzo tres aserciones y fallo en 15.601106 s con
Worker exited awaiting boot; exit=1; observed: []. Hay dos exportaciones de
worker-diagnostics para este fallo, vacias y con exit1. No contienen excepcion,
MainPID/InvocationID ni resultado de systemd porque options no llego a emitirse.
Total del log: 9 aprobadas, 1 fallo, 5 pendientes, 115 aserciones, 20.03 s.
El codigo 1 pertenece a Process/systemd-run; sin ExecMainStatus no se puede
atribuir al PHP ni inferir timeout/OOM/permisos. Los cinco pendientes no son
escenarios acreditados ni skips satisfechos.

Diferencias previas a boot inspeccionadas: descriptor y policy cientificos,
local/documents roots nuevos, LinuxElapsedClock y reconstruccion del fake desde
RunFileSearch, registro HTTP fake, autoridad testing, consulta backend inicial.
El marcador se precrea igual en ambos escenarios y cleanup del documental
verifica muerte/cgroup antes de reiniciar fixtures; no hay evidencia de un
recurso residual ni de permiso denegado en el segundo. Un probe aislado de
LinuxElapsedClock/CarbonImmutable::now sin DB ni Laravel completo no reprodujo
error, lo que no descarta interacciones del arranque cientifico. No se cambia
el reloj ni se presenta ese probe como prueba nativa.

Causa cientifica no identificable con los artefactos recibidos. Se detienen
las correcciones de configuracion por hipotesis. La laguna diagnostica si esta
comprobada: el try comenzaba despues de bootstrap, descriptor, configuracion,
reloj, fake y SQL anterior a boot; un Throwable ahi iba al handler global y no
al marcador. Los errores PHP fatales tampoco llegaban al catch. El observador
solo exportaba las propiedades recibidas en options, no consultaba la unidad
fallida. No se suben stdout/stderr o logs completos para resolverlo.

Cambio estrictamente diagnostico y reutilizando los canales existentes:

- El try existente cubre desde las guardas de entorno/bootstrap. La guarda
  Linux/testing permanece identica; su rechazo se registra de forma segura.
- Fases fijas permitidas: bootstrap, descriptor, configuration, scientific-clock,
  fake-provider, http-fake, authorization, boot-query. Fallo previo a boot emite
  fixture_error con clase/origen sanitizados y fase, sin argumentos ni secretos.
- LinuxWorkerDiagnostics::publish reutiliza el marcador y, si falla, una linea
  SOTA_BOOT_FAILURE por stderr. El observador acepta solo ese prefijo/JSON
  permitido, exporta startup_failures y falla inmediatamente, sin omitir boot.
- Shutdown previo a boot conserva solo errores PHP fatales mediante el mismo
  serializador, con una reserva de 128 KiB liberada para el diagnostico. La
  reserva se libera al registrar boot y no cambia ningun plazo operativo.
  No detecta SIGKILL por si sola; el estado de systemd cubre esa distincion.
- Al observar salida se consulta la unidad antes de cleanup: Result,
  ExecMainStatus/ExecMainCode, MainPID/InvocationID, nombre de unidad y ActiveState. Un fallo de
  consulta se registra sanitizado como query_failed, nunca sustituye la causa.
  La limpieza posterior agrega evidencia sin borrar la exportacion anterior.
- El catch despues de boot y sus tipos esperados se conservan, incluidos los
  negativos de notificacion y codigo modificable. No cambian systemd, UID/GID,
  permisos, locks, coordinadores, perfiles ni transporte.

Validacion local nueva: 3 casos preboot/29 aserciones aprobados (1623 ms).
Ejecutan el entrypoint real con APP_ENV=invalid-fixture, que debe rechazar
antes de arrancar Laravel/leer dotenv/usar BD. Comprueban salida 1, clase y
origen originales sanitizados, fase bootstrap, recepcion temprana y exportacion,
con fallo de marcador o exportacion secundaria. El proceso observador permanece
en APP_ENV=testing. Sin migraciones ni HTTP. No certifican Linux. Se reutilizan
las nueve pruebas/48 aserciones anteriores y el documental nativo aprobado:
no cambian sus condiciones ni se repiten capacidades/identidades/locks.
Sintaxis/Pint de cinco PHP, formato/enlaces y diff se comprueban antes del commit.

Proxima ejecucion minima despues de publicar separadamente la rama:

```sh
gh workflow run file-search-linux-operational.yml --ref fix/linux-boundary-conformance -f scope=boundary
```

No se repite diagnostic. Si vuelve a fallar antes de boot, recuperar
observations.jsonl con startup_failures y unit_result, environment.json y
junit.xml; en fallo del marcador/exportacion, revisar solo las lineas saneadas
SOTA_BOOT_FAILURE/SOTA_EVIDENCE_PERSIST_FAILED del log de Actions. Podra entonces
identificarse la causa concreta y corregirla; no se promete conformidad actual.
La recuperacion sin recibo/con recibo y otros casos cientificos comparten el
mismo arranque y quedan cubiertos por este diagnostico, sin ejecutarlos ahora.
Main/AWS intactos, sin permisos reales, trafico Gemini o cambios cientificos.

## Descriptor cientifico: evidencia a9bbf49 y correccion de la fixture

Run 46314954321/1, workflow file-search-linux-operational, workflow_dispatch,
scope boundary, rama fix/linux-boundary-conformance. environment.json coteja
sha/checkout_sha/workflow_sha a9bbf49ce550335995ccc1d662ecd79b3c03a315.
Ubuntu 24.04.5, systemd 255.4-1ubuntu8.19, PHP 8.3.37. Resultado recibido:
9 aprobadas, 1 error, 5 pendientes, 115 aserciones, 13.98 s.

El test initialization securely processes one innocent native job with fake HTTP
aprueba su dataset false (documental, 77 aserciones, 1.212785 s); el dataset true
(cientifico, 3 aserciones, 12.709140 s) falla antes de boot. observations.jsonl
conserva ErrorException, mensaje saneado permission denied, fase descriptor,
file_search_linux_worker.php:72, file_get_contents. No se confunde salida 1 con
excepcion posterior al job ni se vuelve a diagnosticar capacidades/locks.

Descriptor identificado por el codigo: Storage::disk('local')->path(
'testing/signed/<UUID>.science-worker.json'), en CI bajo
/home/runner/work/stateoftheart/stateoftheart/storage/framework/testing/disks/local/.
El UUID concreto, stat/getfacl y namespace del worker cientifico fallido no se
incluyen en esos artefactos; no se inventan. Identidad preparada: worker UID 1002,
GID runtime 1001; observador runner UID/GID 1001. Los metadatos documentales no
se presentan como una medicion del archivo cientifico.

Causa sustentada: integratedConfigure usaba Storage::fake con solo throw.
En el Laravel instalado, Storage::buildDiskConfiguration conserva de la
configuracion original solamente throw, salvo opciones explicitas. Se perdian
visibility/directory_visibility/permissions. FilesystemManager y Flysystem
resuelven directorios privados a 0700 (posible bit setgid heredado: 2700).
FileSearchSignedFixture::issue crea testing/signed recursivamente: tambien
recrea local/testing despues de limpiar el disco. El observador protege signed
con 2750 y el descriptor con 0640, pero no cambia testing. Sin x de grupo en ese
antecesor, otro UID no puede leer el descriptor aunque su archivo permita r al
grupo. La umask 0007 no anade permisos ausentes. No hay ACL de concesion runtime
en el workflow: las ACL explicitas son solo de traversal en ancestros del
checkout. El namespace conserva signed read-only y excepciones para diario y
marcador; eso no concede permisos POSIX que falten ni requiere escritura del
worker en el descriptor. La demostracion efectiva corregida queda pendiente.

Correccion exclusivamente de harness: los tres fake de integratedConfigure
conservan las opciones productivas, igual que linuxConfigureFixture. Nuevos
archivos privados quedan 0660 y directorios privados 0770; el grupo/setgid sigue
procediendo de la preparacion CI. No se aplica chmod historico o recursivo,
no se cambia usuario, autoridad, controles systemd ni produccion.

Recursos revisados: originales PDF en documents; ancestros testing/signed,
descriptor documental/cientifico y sobre firmado; diario y marcador exactos;
recibos cifrados private/scientific-receipts en local; cortes y fakes del
proveedor; productos en scientific_products; locks compartidos ya preparados 2770. Recuperacion/redelivery/publicacion usan scientificNativeFixture y el
mismo local_root, con APP_KEY de testing comun; no se alteran sus rutas/inodes.
Los cinco escenarios de ScientificDaemonTest comparten integratedConfigure.
No se ejecutan ahora ni se reenvia transporte por cambiar permisos. Los jobs
nativos focalizados no generan DOCX: scientific_products se prepara en la
fixture para los productos del observador; la generacion real conserva su
ruta productiva. Los recursos protegidos mantienen 0640/2750 y los dos inodes
escribibles 0660, sin escritura en directorio de autoridad.

La instantanea options agrega fixture_inputs: ruta real, symlink, UID/GID,
modo y acceso efectivo de lectura/escritura del worker para descriptor, sobre,
diario, marcador, directorio firmado, su antecesor y raices documents/local.
WorkerInitializationTest exige lectura, grupo correcto y ausencia de escritura
en los recursos protegidos; conserva y amplifica las aserciones anteriores.
Esos metadatos no contienen el manifiesto, claves, PDFs o contenido de recibos.
El escenario debe completar http/processed/exit, no solo declarar permisos.
Si falla antes de options sigue disponible el diagnostico preboot existente.

Validacion Windows focalizada: nueva IntegratedRuntimeDiskTest reproduce antes
de corregir la perdida de visibility (1 fallo/1 asercion), y despues aprueba
1 prueba/18 aserciones sobre configuracion y escrituras nuevas en los tres
discos. No ejecuta migraciones, solo consulta de reloj en stateoftheart_testing.
Las ramas POSIX de esa prueba y el worker nativo no se acreditan en Windows.
Pint y sintaxis de los cuatro PHP afectados, formato Markdown, enlaces y diff
se comprueban antes del commit. No se repiten diagnostic, las unidades aprobadas,
los recorridos cientificos integrales ni los 39 casos historicos.

Proximo scope: boundary, en el nuevo SHA una vez publicado por el responsable.
Recuperar environment.json/observations.jsonl/junit.xml incluso si falla;
comparar checkout_sha y fixture_inputs, ademas de startup_failures/exceptions.
El push a esta rama no activa full. Tras boundary aprobado, blocked y scientific,
en ese orden y mismo SHA sin nuevos commits entre ejecuciones. Full automatico
en main/PR permanece intacto; no hay push, PR, integracion ni cambios AWS aqui.

La [ruta experimental supervisada](RUTA_EXPERIMENTAL_SUPERVISADA.md) es una
propuesta para aprobacion independiente. No habilita la constante Linux, pin,
credenciales, permisos reales o transporte.

## Flysystem: atributos de inodes ajenos y contrato real entre UIDs

Base 412034b54b6e7e3af861fd6f015d8ab221c57623; run 46317628873/1,
scope boundary. Artefactos environment/observations/JUnit cotejados y conservados
en storage/app/private/linux-initialization-20261129/run-46317628873-1/,
ignorado por Git. Resultado recibido: 10 aprobadas, 1 error, 4 pendientes,
308 aserciones. Dataset documental 133 aserciones/4.277290 s y cientifico
137/17.921606 s: ambos alcanzan boot/options/processing/http/processed/exit.
No se reabre su diagnostico ni se presenta boundary completo como aprobado.

Falla la sonda entre UIDs distintos en private_runtime_probe.php:24, primer
disco documents, al ejecutar put('web/probe', 'web-worker') sobre un inode
creado por el observador. Laravel v13.40.0, Flysystem 3.36.0 y adaptador local
3.35.3, segun composer.lock. LocalFilesystemAdapter::writeToFile primero escribe
con file_put_contents y despues ejecuta setVisibility si esta configurada.
La excepcion UnableToSetVisibility acredita que la escritura previa no devolvio
false; no se conserva una lectura posterior de esos bytes en el fallo recibido.
El grupo puede escribir contenido 0660 pero no hacer chmod de un inode ajeno,
aunque solicite el mismo modo. No es falta de escritura general del directorio.
La siguiente sonda debe acreditar expresamente el contenido parcial observado.

### Auditoria focalizada de los tres discos

| Recurso                                            | Contrato y efecto de la separacion de identidades                                                                                                                                                                                                                     |
| -------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| documents: temporal de subida y original publicado | Escritura por FPM, verificacion/hash y rename de su temporal; lectura por worker. No necesita put del worker sobre un PDF FPM. El original no se reescribe para recuperar. DeleteDocument elimina identidades verificadas bajo el lock existente.                     |
| local: recibos cifrados y cortes A/B               | Creacion exclusiva x+b, fflush/fsync; lectura cruzada e idempotencia por contenido/identidad. No sustituir recibos/cortes existentes. Sus carpetas pueden ser de otro UID: repetir makeDirectory intentaba chmod innecesario.                                         |
| scientific_products: JSON/HTML/DOCX por generacion | Escritura en UUID nuevo; lectura cruzada. Descargas web pueden generar productos; CLI products tambien. Nunca sobrescribir los archivos de una generacion anterior.                                                                                                   |
| scientific_products: manifest.enc                  | Publicacion mutable por run/fuente bajo flock. Regenerar desde otra identidad intentaba put/chmod del manifest ajeno: defecto productivo confirmado por la ruta, sin evidencia dinamica EC2. Se sustituye solo este inode mutable mediante temporal privado y rename. |
| scientific_products: locks                         | Inode c/flock compartido, sin truncar, cambiar atributos ni reemplazar. Repetir makeDirectory('locks') podia fallar incluso al leer productos creados por otra identidad.                                                                                             |
| Autoridad/sobre/descriptor y diario independiente  | Lectura sin escritura de autoridad; diario append-only con flock. Fuera de cualquier reemplazo atomico de productos; sin cambios.                                                                                                                                     |
| Logs, caches y probes historicos                   | Probes no participan en el ensayo integrado ni se habilitan. Los tres discos no contienen una ruta productiva adicional de put cruzado necesaria; no se cambia logging ni caches.                                                                                     |

Correccion productiva minima: PrivateRuntimeDirectory reutiliza carpetas locales
privadas existentes sin pedir otro chmod; crea solo las ausentes con el adaptador
configurado. Rechaza disco no local, symlink final y, en Linux, acceso POSIX de
otros usuarios. No repara permisos historicos ni promete acceso de grupo solo por
existencia: la provision y las sondas efectivas siguen siendo necesarias.
Se aplica a locks de productos, carpetas de recibos y carpetas de evidencia.
No se cambia el formato, cifrado, bytes ni publicacion exclusiva de recibos/cortes.

ScientificProducts publica manifest.pending dentro de su nueva generacion privada
y lo mueve a manifest.enc bajo el mismo flock. El rename local es atomico; el
chmod posterior del adaptador afecta el inode nuevo, propiedad del publicador.
El bundle previo sigue legible si falla antes del rename. Las excepciones no se
ocultan ni se devuelve exito parcial; una falla puede dejar una generacion no
publicada para revision. No se promete durabilidad fsync nueva para productos:
los recibos mantienen su garantia previa y los productos se pueden regenerar.
El writer DOCX escribe directamente la ruta nueva de su generacion; se fija
private sobre ese archivo propio antes del manifiesto, sin tocar DOCX historicos.
La sonda nativa usa el renderer real y exige lectura cruzada/0660/grupo runtime.

### Prueba nativa preparada y regresiones

La sonda mantiene ambos UIDs y el grupo runtime. Para cada disco conserva lectura
cruzada, escritura propia y su reescritura, creacion exclusiva y flock sobre el
mismo inode. Exige rechazo de put cruzado directo y chmod de carpeta ajena;
verifica contenido parcial cambiado antes del error y propietario/modo/inode
originales conservados. Solo restaura ese archivo sintetico su propietario.
No se considera compatible ese put ni se utiliza para datos productivos.
En scientific_products acredita publicacion atomica por el segundo UID y vuelta
por el primero con temporales propios privados, sin reescribir un manifest ajeno.
Emite las operaciones admitidas/rechazadas y sus clases, sin contenido privado.
La sonda usa throw=true tambien en local para hacer visible el error del adaptador;
no cambia el throw productivo ni elimina visibility=private.

Validacion local: cuatro pruebas/19 aserciones de carpetas y publicacion con
fallos de atributos/publicacion inyectados; una regresion real de productos/11
aserciones (propietario, manipulacion, regeneracion y manifiestos entre runs);
dos regresiones de recibo tras fsync/20 aserciones (integro y alterado, sin reenvio).
No acreditan POSIX entre UIDs ni systemd en Windows. Un primer intento no devolvio
salida capturada y ya no estaba activo; se repitio la seleccion focalizada para
conservar un resultado verificable. Logs en storage/app/private/flysystem-*.log.
La regresion documental A/B aprueba 1 prueba/26 aserciones. El writer DOCX
real con publicacion/verificacion privada aprueba otra prueba/2 aserciones.
Total: 9 pruebas/78 aserciones. PHPStan productivo focalizado, sintaxis/Pint y
formato/enlaces/diff se registran en el cierre antes del commit.

Siguiente scope boundary; no diagnostic ni full manual. Tras boundary aprobado,
blocked y scientific pueden ejecutarse simultaneamente en dispatch independientes,
mismo SHA inmovil, runners/PostgreSQL/BD testing separados; aprobado por el
responsable. Ninguna seleccion depende del estado o artefactos de la otra.
No solapar suites sobre una misma BD. Automatismos completos de main/PR intactos.

Este commit contiene exclusivamente correccion Flysystem, pruebas y evidencia
operativa documental. El diseno de habilitacion/firma/procedimiento se entrega
separadamente para revision; no se implementa, no modifica barreras y no emite
permisos. AWS/main, transporte, tiempos, P1-P6 y presupuestos permanecen intactos.
