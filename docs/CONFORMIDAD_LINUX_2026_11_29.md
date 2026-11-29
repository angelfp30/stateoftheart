# Conformidad Linux: diagnóstico y propuesta acotada

Fecha: 29 de noviembre de 2026. Entrega para revisión; no aprueba Linux ni
autoriza ensayo real. Base: fa2d952800200ff04d92e53b68f56e0073822f6a.

## Publicación, evidencia y límites

- HEAD y refs/heads/main consultado con git ls-remote origin coinciden en
  fa2d952800200ff04d92e53b68f56e0073822f6a. Incremento 1
  811b0d40012e9d53213d36ee254d030c5dc3f917 es antecesor.
- Árbol inicialmente limpio. La publicación de ambos commits está comprobada;
  el CI de incremento 1 se recibe aprobado del responsable. No se atribuye un
  resultado de CI al incremento 2 por estar publicado.
- Evidencia reutilizada: [investigación A/B/C](F2_3.md#investigación-focalizada-del-primer-ci-linux--25-de-noviembre-de-2026)
  y [segundo CI](F2_3.md#segundo-ci-linux-y-separación-del-workflow-operativo--25-de-noviembre-de-2026).
- Log privado original: storage/framework/testing/linux-first-ci.log, SHA-256
  3c22d580b345c6e6f740d71a57c0bd3cee80efbc6334e6ad28dee63f6eda6489.
  Registra 30/42 y 1106 aserciones, antes de corregir B/C.
- Resultado vigente recibido: 39/42, 1257 aserciones, B/C acreditados y tres A
  pendientes. No se dispone de nuevo log, SHA de runner o mediciones individuales
  de ese segundo resultado. No se inventan.
- Se localizaron el log, XML locales de B/C y la evidencia resumida de revisión.
  No se encontró evidencia local posterior que sustituya 39/42. GitHub CLI no
  está disponible aquí; consultar Git no concede acceso a las ejecuciones y
  artefactos privados de Actions. No se consultó su historial autenticado.
- Este entorno es Windows; wsl no ofrece una distribución Linux utilizable y
  no hay Docker/gh disponibles. No se instala infraestructura para simularlo.
  No se ejecutan aquí los tres casos ni los 39 acreditados.

## Causa raíz: hechos acreditados y límite pendiente

| Caso                     | Evidencia y mecanismo                                                                                                                                                                                                                                                                                                                |
| ------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| failure-db-lock          | El primer CI deja viva la raíz al límite de 95 s. Worker::registerTimeoutHandler procesa el fallo antes de kill; tries=1 conduce al fallo del job database. La fixture conserva bloqueada la propia fila jobs. El camino de terminación depende de SQL bloqueable.                                                                   |
| query-db-lock            | La fixture bloquea pg_advisory_lock en el mismo proceso. El primer CI deja viva la raíz. Una alarma manejada dentro de PHP no constituye una deadline externa al PDO/libpq bloqueado. No hay traza posterior que demuestre el punto exacto de despacho de SIGALRM en esa llamada; eso permanece como diagnóstico dinámico pendiente. |
| http-timeout-descendants | El primer CI acredita raíz muerta y descendientes ejecutables. Worker::kill llama posix_kill(getmypid(), SIGKILL), no una terminación del grupo o cgroup. La fixture contiene hijo y nieto reales.                                                                                                                                   |

Fuentes locales: vendor/laravel/framework/src/Illuminate/Queue/Worker.php,
tests/Support/file_search_linux_worker.php,
tests/Support/file_search_linux_descendant.php y
tests/OperationalLinux/FileSearchDaemonTest.php. La reserva sucede antes de
registrar la alarma; también debe protegerse el bloqueo del propio pop de cola.

El mecanismo común es una frontera de terminación insuficiente: deadline
dependiente del proceso observado y terminación limitada a su PID. No es un
defecto científico, ni se corrige ampliando timeout, lease o retry_after.
El callback killUsing llega después de los accesos de fallo a BD, por lo que
cambiarlo solo no resuelve el bloqueo anterior.

PHP documenta restart_syscalls=true por defecto en pcntl_signal; no demuestra
que cambiar ese argumento haga preemptible cualquier operación PDO.
[PHP](https://www.php.net/manual/en/function.pcntl-signal.php).

## Laguna del harness corregida

El test original llama killAndConfirm en finally, libera después el lock
retenido por el observador y solo entonces exige linuxBackendGone. Por ello esa
última comprobación prueba limpieza final, no salida del backend antes de
liberar el bloqueo ni antes de recuperar. El observador solo enumera procesos
del grupo inicial; no acredita contención de un descendiente que cambie de sesión.

Se añade una medición y aserción de salida del backend durante la misma ventana
de 95 s, antes de cleanup/desbloqueo. Se conserva la comprobación final para no
dejar residuos. Se mantienen raíz >=89 y <=95, grupo <=95, 90/105/120,
datasets y todas las aserciones previas. Ningún helper mata procesos durante
la ventana. El informe añade backend_exit_before_blocker_release_seconds;
external_cleanup_required incluye también supervivencia del backend.

Esta mejora no resuelve producción ni transforma fallos en verdes. La evidencia
antigua no se promociona a esta garantía nueva. PostgreSQL ejecuta su backend
fuera del cgroup del PHP; matar PHP no basta para certificar su desaparición.
PostgreSQL documenta que client_connection_check_interval=0 detecta desconexión
solo en la siguiente interacción de socket; su sondeo opcional puede acelerar
la detección durante consultas.
[PostgreSQL 18](https://www.postgresql.org/docs/18/runtime-config-connection.html#GUC-CLIENT-CONNECTION-CHECK-INTERVAL).

## Intervención mínima propuesta, pendiente de revisión

La corrección productiva necesita una deadline independiente de PHP/SQL y una
unidad de contención del árbol. Es un cambio de contrato operativo respecto al
daemon aislado actual; se presenta para revisión antes de implementarlo.
No se introduce un runner, otro backend o máquina científica paralela.

Propuesta candidata: una unidad systemd por worker dedicado y run, ejecutando
el mismo comando Laravel trial-work con sus argumentos nativos.

1. Contención cgroup, sin delegar al worker la capacidad de escapar del grupo.
   KillMode=control-group, SIGKILL final y parada acotada dentro del margen
   observacional existente. El primer ensayo no reinicia automáticamente.
2. Watchdog externo de systemd con perfil 90 s documental o 150 s científico.
   Notificaciones acotadas desde el ciclo nativo Laravel mientras está libre y
   al entrar al job; ninguna tarea auxiliar continúa alimentándolo durante un
   job bloqueado. Falta concretar y probar el protocolo de notificación, su
   atribución de PID y el margen exacto desde JobProcessing.
3. Fallo cerrado si el protocolo, las propiedades efectivas o la contención no
   están disponibles. No autorizar un worker firmado sin la frontera acreditada.
4. La deadline absoluta científica conserva el deadline_at persistido. No se
   conceden otros 3600 s al reiniciar; el presupuesto restante debe limitar
   también la vida de la unidad. RuntimeMaxSec solo podría servir para ese
   límite absoluto, nunca como sustituto de un timeout reiniciado por job.
5. Verificar salida del backend con el bloqueo externo aún retenido. Evaluar
   client_connection_check_interval únicamente para las sesiones de estos
   workers en Linux, incluso tras reconexión, antes de cualquier SQL bloqueable.
   Un candidato de sondeo debe medirse, no darse por aprobado. Si no acredita
   salida del backend a tiempo, revisar esa frontera antes de implementar otro
   mecanismo. No introducir un statement_timeout global, permisos generales
   pg_signal_backend ni señales a sesiones ajenas.
6. Antes de recuperar: cgroup sin procesos ejecutables, backend ausente, lock
   físico nuevamente adquirible y lease vencido; luego aplicar la recuperación
   existente con generaciones/recibos. No fabricar un resultado failed ni
   borrar jobs/diarios para facilitar el reinicio.

WatchdogSec necesita notificaciones reales; TimeoutStopSec solo limita una parada
iniciada; Restart no detecta por sí mismo un proceso vivo bloqueado. Estos puntos
ya estaban advertidos en el histórico. Esta propuesta todavía no acredita que
las propiedades anteriores cumplan 95 s o el perfil científico: debe medirse.
[systemd.service](https://www.freedesktop.org/software/systemd/man/latest/systemd.service.html),
[systemd.kill](https://www.freedesktop.org/software/systemd/man/latest/systemd.kill.html).
Ubuntu 24.04 debe comprobarse contra su versión instalada, no asumir funciones
de la última documentación.

La propuesta afecta al alcance de muerte del proceso y puede omitir los hooks
de failed_jobs al matar externamente. Precisamente por ello se mantienen las
barreras, redelivery, recibos y recuperación conservadora; no se declara que
systemd haya registrado el fallo del job. No se modifica vendor ni se reemplaza
el daemon Laravel. No se configuran unidades o heartbeat en este incremento.

## Scientific_trial: qué se conserva y qué falta

La configuración inspeccionada coincide con el encargo: database, jobs,
cola efectiva scientific-trial-{run}, after_commit=true, tries=1,
HTTP 10/120, job/worker 150, lease 180, retry_after 210 y plazo 3600.
daemonArguments fija la conexión/cola y los argumentos; assertScientificJob
verifica perfil, objeto de job y job reservado real. retry_after global sigue
90 y documental 120; no cambian.

Evidencia reutilizable de [incremento 2](ENSAYO_CIENTIFICO_GEMINI_2.md):
firma, C6/A, aislamiento, presupuestos, pacing, generaciones, incertidumbre,
recibos duraderos y recuperación sin otro envío. El caso llamado native
scientific database dispatch hace push/pop/fire en el proceso de la prueba y
adelanta el reloj tras fsync; no ejecuta el daemon CLI con PCNTL ni mide
redelivery real de 210 s. El recorrido integrado aprobado no se repite.

| Prueba nueva mínima                                 | Evidencia que debe obtenerse                                                                                                                                                                                                                  |
| --------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Reserva y ejecución científica nativa de una unidad | Subproceso Linux usando daemonArguments verdadero y autoridad ficticia; conexión/cola, timeout reservado, worker options, tries/attempts, after_commit, contexto por run y HTTP fake cerrado. No completar P1–P6.                             |
| Deadline y contención científica                    | Fallo SQL y descendientes a 150 s con margen separado justificado por 180/210; observar backend/cgroup antes de cleanup. Reutilizar mecánica del harness, sin acortar relojes ni traducir la tolerancia documental en permiso para relajarla. |
| Redelivery y exclusión efectivos                    | Reloj real reservado+210; duplicado temprano impedido por ocupación física, lease 180 y fencing; generación obsoleta no reserva ni envía. attempts>1 no autoriza otro HTTP con tries=1.                                                       |
| Muerte tras envío y tras fsync                      | Una unidad científica; sin recibo durable queda incierta y sin reenvío; con recibo íntegro elegible recupera una sola respuesta/publicación. Verificar consumos y ausencia de doble reserva. Recibo obsoleto/tamperado no publica.            |
| Plazo absoluto                                      | Usar deadline_at existente y comprobar rechazo tras expiración/reinicio sin renovar la ventana. No hace falta esperar artificialmente una hora para verificar el contrato; la terminación nativa se mide aparte.                              |

Después de una corrección productiva hay que repetir por impacto los casos que
comprueban SIGKILL/redelivery y fronteras duraderas B/C con el nuevo lanzamiento
efectivo. Su validez histórica permanece, pero no certifican automáticamente
una nueva política de muerte. No se empiezan repitiendo los 39 casos.

## CI focalizado preparado

El workflow operativo añade scope manual blocked/full. blocked es el valor
manual inicial y selecciona exactamente los tres datasets conocidos en
FileSearchDaemonTest.php. El job se llama File Search Linux focused blockers;
el resultado no equivale al check de conformidad completa. environment.json
incluye scope. Los triggers automáticos conservan full y su identidad previa,
los 42 datasets, PostgreSQL testing, versiones, HTTP fake, timeout 40 min,
rechazo de skips/incompletas y lista cerrada de evidencias. Se añade rechazo
de selección vacía. tests.yml queda intacto.

Tras revisión y publicación independiente: Actions → file-search-linux-operational
→ Run workflow → scope=blocked. No se dispara desde esta entrega. Sin corrección
productiva todavía se esperan los bloqueos; no se afirma que ejecutar de nuevo
los mismos tres los resolverá. El primer uso útil será completar la medición
de backend y, tras aprobar la propuesta, contrastar la intervención.

La instrumentación posterior debe distinguir señal/alarma en PHP, estado
pg_stat_activity, salida del backend, cgroup y cierre del proceso. La limpieza
del observador debe quedar explícitamente fuera de las mediciones.
La prueba de descendiente con setsid requiere observación de cgroup y limpieza
segura equivalente; el harness de grupo actual no puede certificarla.

## EC2 pendiente, sin modificar AWS

- Release recibida 8d8f31f: no contiene los incrementos científicos actuales.
  Futura publicación manual del SHA aprobado y su frontend; Composer/patch,
  extensiones y migraciones pendientes solo bajo autorización separada.
- No basta conservar las once migraciones históricas: identificar el delta
  desde 8d8f31f, incluida la migración authorization_ref del incremento 2.
  No se aplica ninguna aquí. Delta exacto de cinco migraciones:
  2026_11_26_000001_create_scientific_processing_tables,
  2026_11_26_000002_allow_scientific_processing_tail,
  2026_11_28_000001_add_bibliographic_metadata,
  2026_11_28_000001_allow_scientific_provider_profile y
  2026_11_29_000001_bind_scientific_trial_authorization.
- Composer añade phpoffice/phpword 1.4.0 y phpoffice/math 0.3.0. Verificar
  DOM/XML, GD y ZIP en CLI y FPM al preparar la release. Se conserva el lockfile
  aprobado y parche PDF; package.json/package-lock.json y .env.example no
  tienen delta respecto a 8d8f31f.
- Nuevo disco privado scientific_products en shared/storage/app/private/
  scientific-products; confirmar permisos y persistencia de productos/recibos.
  No copiarlo a public ni regenerar APP_KEY.
- Verificar PHP CLI/FPM, PCNTL/POSIX, systemd/cgroup efectivo, propiedades de
  la unidad, usuarios/grupos y límites bajo carga de t3.small/PostgreSQL 18.
- Medir los perfiles 90/105/120 y 150/180/210 con reservas y backend reales,
  HTTP fake y autoridad ficticia antes de permitir al proveedor.
- Acreditar inmutabilidad de código/autoridad y protección del diario contra
  truncado/sustitución/rollback; persistencia privada, custodia de cortes A/B
  y acceso del worker al storage sin autorizar www-data sobre secretos.
- Respaldo cifrado informado en EC2; transferencia externa y restauración aún
  pendientes según el responsable. No asumir recuperación probada.
- OIDC/SSM y despliegue automático siguen pospuestos; no son prerequisito de
  este ensayo y no se configuran.

## Terminación local y resultado remoto

La muerte local cancela la capacidad de ejecutar/publicar en ese proceso.
No demuestra que Gemini haya cancelado o no ejecutado una operación recibida.
La barrera dispatched sin resultado/recibo recuperable permanece incierta, sin
reenvío ni devolución del presupuesto. Se conserva limpieza conservadora,
stop/revoke, plazos y recursos pendientes para autorización independiente.
No se emplean fallos de timeout como prueba de cancelación remota.

## Comprobaciones y siguiente paso

Solo se valida lo modificado: harness PHP, selección YAML/Bash, conservación
del resto del workflow, formato Markdown, enlaces y diff. No se ejecutan las
suites funcionales, los 39 casos, procesos Linux o una ejecución Gemini.
Los resultados exactos se registran al cierre.

Siguiente paso mínimo: revisar la frontera propuesta de deadline/cgroup y
salida PostgreSQL; después implementar esa intervención acotada, acreditar los
tres casos y el perfil científico nativo en CI Linux, y contrastarla en EC2
con fake antes de solicitar autorización independiente del ensayo auténtico.

No se cambia LINUX_OPERATIONALLY_APPROVED=false, allow_real=false ni el pin
vacío de autoridad. No se emiten permisos reales ni se leen credenciales.

## Resultados efectivos de esta entrega

- PHP syntax check y Pint --test del único PHP afectado: aprobados.
- actionlint 1.7.12: ambos workflows aprobados; ShellCheck/Pyflakes externos
  deshabilitados. Rama Bash validada separadamente con php sustituido por una
  función inerte: blocked genera el filtro de los tres datasets, full conserva
  el directorio completo y scope inválido falla. No ejecuta Pest ni PHP.
- Conservación estructural: triggers automáticos íntegros, B/C idénticos,
  cuatro datasets A conservados y límites 89..95 sin cambios salvo exigencia
  adicional del backend. Workflow funcional tests.yml idéntico.
- Formatter Markdown --write/--check local, archivos/anclas de enlaces locales,
  histórico conservado y git diff --check: aprobados. Resumen inferior a 150 líneas.
- La revisión estática inicial encontró una discrepancia de lectura cp1252
  del subprocess Python en Windows; UTF-8 explícito confirmó que el histórico
  estaba intacto. No era un fallo de la aplicación ni de Linux.
- Evidencia saneada ignorada:
  storage/app/private/linux-operational-20261129/static-review.json.
- PHPStan productivo se reutiliza del incremento aprobado: ningún archivo
  de sus paths app/bootstrap/config/database/routes cambia. No se atribuye
  análisis de este test a esa aprobación; el test se verifica por sintaxis,
  Pint y revisión estática, con ejecución nativa pendiente.
- Casos Linux ejecutados: cero. Suites científicas/recorrido completo: cero.
  Sin PostgreSQL local, tráfico proveedor, claves reales, migraciones o AWS.
- Quedan cinco archivos de este incremento para revisión; ningún staging,
  commit o push. La aprobación Linux y la corrección productiva siguen pendientes.

## Continuación aprobada

El responsable confirmó después el CI funcional de fa2d952 y aprobó este
diagnóstico/harness y la implementación de la frontera propuesta. El estado
posterior y sus resultados se registran en [Frontera externa](FRONTERA_EXTERNA_LINUX.md).
Este informe se conserva como evidencia histórica de la entrega de diagnóstico.
