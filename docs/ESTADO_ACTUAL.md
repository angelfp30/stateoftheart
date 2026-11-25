# Estado operativo de Stateoftheart

Fotografía reemplazable al cerrar cada incremento; el histórico conserva las evidencias detalladas.
Actualizado: 25 de noviembre de 2026.

## Último hito y evidencia recibida

- HEAD de partida de esta investigación: `e71d1184efcacc563cceb213a0076bf79ef896d7` (formato Markdown y comprobación en la skill).
- Preparación de la suite operativa Linux: `c19734e`. El responsable aporta su primera ejecución en Actions: **30 aprobadas, 12 fallidas y 1106 aserciones**, 646,10 s. Linux no está aprobado.
- El registro adjunto no incluye SHA ni los artefactos JSON/JUnit del runner; no se atribuyen mediciones individuales que no aparecen en él.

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

## Incremento actual: investigación focalizada del primer CI Linux

- Alcance autorizado: causas y correcciones mínimas de A/B/C, regresiones locales pertinentes y documentación. Sin staging, commit, push ni otro incremento.
- **A, tres bloqueos operativos pendientes:** `failure-db-lock`, `query-db-lock` y `http-timeout-descendants`. Los dos primeros no terminaron el PID dentro de 95 s; el tercero dejó descendientes ejecutables. `http-timeout` aprobó. PCNTL/POSIX disponibles no garantizan interrupción efectiva de SQL ni terminación del árbol.
- El Worker nativo registra el fallo mediante BD antes de `kill()` y este mata solo su propio PID. No se modifican producción, tiempos ni las aserciones estrictas de A; no se añade runner o supervisor.
- **B, seis errores de prueba:** márgenes reales y cinco cortes C3 consultaban la raíz más antigua por `ORDER BY id ASC, id DESC`. Ahora seleccionan la raíz única de create_store y su última observación `uncertain`; la raíz permanece `prepared`.
- El intento posterior de envío debe lanzar `trial_cleanup_only`. La prueba exige el diario intacto tras recuperar y, tras el rechazo, exactamente un anexo de cambio de fase, sin alterar autoridad, consumos ni fin de respuesta.
- **C, tres errores del hook:** `finish_upload` × `before-journal`, `after-journal`, `response-received`. La intención prepared de finish activaba el hook durante start_upload. El hook compartido de pruebas sigue ahora el despacho efectivo; se conservan las cuentas y los presupuestos originales.
- Los 42 casos operativos y el workflow permanecen activos, sin skips nuevos ni tolerancia de fallos. Pendiente volver a ejecutarlos en CI; no se anticipa un resultado verde.
- Datasets, demostración y evidencia: [investigación del primer CI](F2_3.md#investigación-focalizada-del-primer-ci-linux--25-de-noviembre-de-2026).

## Comprobaciones y límites

- C: **6 regresiones / 87 aserciones** aprobadas; mismos hooks de la fixture Linux, PostgreSQL testing y HTTP fake. Antes del arreglo reproducían tres fallos de objetivo incorrecto.
- B: **3 regresiones / 99 aserciones** aprobadas, con consumo 0/1/1 antes de recuperación, raíz/observación correctas, rechazo del replay y anexo exacto del diario.
- Son selecciones complementarias; el detalle de ejecuciones y comprobaciones está en el histórico. No acreditan señales, terminación ni márgenes reales Linux.
- Se reutilizan las 37 pruebas firmadas / 450 aserciones y las tres fixtures / 54 aserciones previamente aprobadas; no se repiten suites funcionales ajenas al cambio.
- El caso de márgenes reales abortó en B: el tramo posterior de redelivery a 120 s todavía no tiene evidencia efectiva de ese CI.
- Transporte real y aprobación Linux siguen bloqueados hasta resolver y validar A, completar CI y satisfacer la frontera Ubuntu.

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
