# Estado operativo de Stateoftheart

Fotografía reemplazable al cerrar cada incremento; el histórico conserva las evidencias detalladas.
Actualizado: 25 de noviembre de 2026.

## Último hito y evidencia recibida

- HEAD de partida: `438f7acaa6ab282871cac58de8c2b813b0e3722a`, correcciones B/C y documentación del bloqueo A.
- El responsable informa la segunda ejecución de Actions: **39 aprobadas, 3 fallidas y 1257 aserciones**. B y C completamente resueltos; A conserva sus tres bloqueos conocidos. Linux no está aprobado.
- La primera ejecución obtuvo 30/12 y 1106 aserciones; permanece en el histórico. Para esta segunda ejecución se recibe el resultado resumido, sin nuevo log, SHA del runner ni mediciones individuales.

## Funcionalidades implementadas

- F0/F1: entorno/auth, proyectos por propietario y PDF privados; F1 estabilizada.
- F2.1: viabilidad técnica condicionada; F2.2: AnalysisRun y snapshots.
- F2.3: persistencia operativa, gateway tipado, admisión/exclusión, recuperación conservadora, C3/C4/C6/D con HTTP simulado.
- Permiso firmado acotado, diario acumulado, contexto por run y daemon nativo Laravel; cortes privados A/B vinculados. La evidencia disponible es exclusivamente ficticia.
- Extracción científica y fases posteriores pendientes; ready técnico no inicia análisis.

## Garantías vigentes

- `allow_real=false`; `LINUX_OPERATIONALLY_APPROVED=false`; autoridad real sin aprovisionar.
- Testing exclusivamente en PostgreSQL `stateoftheart_testing`, HTTP fake con bloqueo de peticiones inesperadas; autoridades ficticias incapaces de autorizar transporte real.
- Permiso vinculado a run/propietario/operador/proyectos/fingerprint/perfil/política y cinco PDF; plazos fijos, emisión única y consumos acumulados.
- Preparación → solo limpieza → revoked; barreras duraderas previas a mutaciones; recuperación sin repetir resultados inciertos.
- Perfil conservado: una solicitud simultánea; 20 s desde fin de respuesta; conexión/HTTP 5/15 s; subida 80 s; job 90 s; lease 105 s; retry_after 120 s.
- Presupuestos 86 ordinarias + 40 limpieza, techo 126; preparación 7200 s y vigencia 10800 s; processing_enabled=false, AnalysisRun queued sin started_at.
- Se conservan ceilSecond, comprobaciones posteriores de elegibilidad, sesión de subida en el mismo proceso y aislamiento de cola/contexto por run.
- Inmutabilidad de código/autoridad y protección del diario contra truncado/sustitución/rollback siguen pendientes de permisos efectivos en Ubuntu.

## Incremento actual: separar conformidad Linux del CI funcional

- Alcance autorizado: workflows y documentación; staging y commit local autorizados tras comprobaciones satisfactorias, sin push. No se repiten pruebas ni se investiga A otra vez.
- `.github/workflows/tests.yml` conserva el workflow tests, job ci, preparación, build y todas las comprobaciones funcionales de `composer ci:check`.
- `.github/workflows/file-search-linux-operational.yml` ejecuta únicamente la conformidad operativa, con entorno/preparación propios y check `File Search Linux operational conformance`. Disparadores: workflow_dispatch y PR/push a main filtrados por rutas operativas y dependencias compartidas; sin dependencia del resultado funcional.
- Conserva los 42 casos, aserciones, prerrequisitos PCNTL/POSIX, daemon nativo, PostgreSQL testing, HTTP fake, timeout de paso 40 min, rechazo de skips/incompletas y evidencias saneadas con retención de siete días. Cada workflow dispone de su propio runner y BD efímera.
- No hay continue-on-error, nuevos skips ni exclusiones. Los tres fallos de A siguen fallando el workflow operativo.
- **A pendiente Ubuntu:** `failure-db-lock`, `query-db-lock` y `http-timeout-descendants`. Se conservan sus requisitos estrictos 90/105/120 y la investigación previa; B/C no requieren nuevas correcciones.
- La conformidad operativa completa sigue siendo requisito obligatorio, además de la frontera Ubuntu y autorización independiente, para habilitar transporte real. CI funcional verde no acredita esa conformidad.
- Implicaciones para checks requeridos: ci conserva identidad, pero ya no incluye Linux. El nuevo check es distinto; si solo ci era obligatorio, no protege por sí solo la puerta operativa. Revisar la selección efectiva en GitHub corresponde al responsable; no se consultan ni modifican políticas.
- Los mismos paths en PR/push cubren File Search, configuración de AnalysisRun, admisión, modelos/políticas y almacenamiento compartidos, bootstrap/config/BD, fixtures/guardas y dependencias/build. Documentación, UI y servicios científicos ajenos a esas dependencias no activan Linux; la lista vive en el workflow y debe actualizarse si cambian las dependencias.
- Si el check Linux filtrado fuera requerido para todo PR, GitHub puede dejarlo Pending en cambios sin coincidencia; una ejecución manual no sustituye el contexto de PR. Implicación documentada, sin comprobar ni cambiar políticas remotas y sin añadir checks de éxito artificial.
- El disparo manual requiere el workflow en la rama predeterminada y no sustituye necesariamente los checks requeridos de PR. Se mantienen disparadores automáticos de PR/push; detalle y fuentes en el histórico.
- Evidencia y separación: [segundo CI y workflows independientes](F2_3.md#segundo-ci-linux-y-separación-del-workflow-operativo--25-de-noviembre-de-2026).

## Comprobaciones y límites

- Resultado operativo vigente comunicado: **39/42 aprobadas, 3 fallidas, 1257 aserciones**; B/C resueltos, incluida la prueba de márgenes que antes abortaba. No se dispone de mediciones detalladas de esta ejecución.
- Se reutilizan las validaciones previas de código, fixtures y regresiones; ninguna suite PHP/frontend ni los 42 casos se ejecuta localmente en este incremento.
- La validación se limita a YAML y comparación estructural de workflows, conservación de comandos/evidencias, formato Markdown, enlaces y diff. La ejecución del workflow separado queda pendiente de publicación y revisión en Actions.
- Transporte real y aprobación Linux siguen bloqueados hasta resolver y validar A, completar conformidad operativa y satisfacer la frontera Ubuntu.

## Frontera CI / Ubuntu

- CI puede medir PHP CLI/PCNTL/POSIX, daemon/database/PostgreSQL efímero, bloqueos controlados, salida de procesos y conservación de invariantes con fake. Esta entrega no ejecuta Linux desde Windows.
- Ubuntu debe validar PHP CLI/FPM, carga/latencias, usuarios/grupos, filesystem persistente, permisos/inmutabilidad del código y diario, backups y custodia privada.
- systemd puede contener descendientes del servicio mediante cgroup al detener la unidad. `TimeoutStopSec` limita esa parada una vez iniciada; `Restart` requiere salida/fallo. `RuntimeMaxSec` mide la vida del servicio, no cada job del daemon. No se ha demostrado una solución al timeout SQL de 90 s. Véanse las fuentes oficiales y pendientes en el histórico.
- Pendientes: parada efectiva del árbol y liberación del backend PostgreSQL antes de recuperar/reiniciar, incluidos procesos que cambien de sesión, y márgenes positivos 90/105/120 en la instancia Ubuntu. No basta añadir opciones systemd para declarar aprobación.
- CI no certifica systemd ni permisos persistentes. No se configura systemd, aprovisiona AWS, emite permiso real ni llama a Gemini.
- La línea científica puede avanzar por incrementos autorizados mediante simulación, respetando dependencias; no se inicia otro incremento en esta entrega.

## Referencias para consulta focalizada

- [CONTEXTO_MAESTRO](../CONTEXTO_MAESTRO.md): decisiones funcionales solo cuando correspondan.
- [F2.3 vigente](F2_3.md#habilitación-acotada-independiente-del-entorno--25-de-noviembre-de-2026).
- [Preparación Linux y evidencia previa](F2_3.md#validación-operativa-linux-preparada-para-ci--25-de-noviembre-de-2026).
- [Frontera Ubuntu](F2_3.md#frontera-de-confianza-y-requisitos-ubuntu-pendientes), [cortes A/B](F2_3.md#cortes-privados-a-y-b).
- [Precisión database](F2_3.md#cierre-aprobado-de-nginx-y-precisión-de-la-cola-database).
