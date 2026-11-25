# Estado operativo de Stateoftheart

Fotografía reemplazable al cerrar cada incremento; el histórico conserva las evidencias detalladas.
Actualizado: 25 de noviembre de 2026.

## Último hito publicado

- HEAD de partida: `04e7526321a8164f1f9c68e93deadb5d312e5220`. Optimización del contexto publicada y GitHub Actions en verde, confirmados por el responsable.
- Hito funcional previo: `ffa3644b4aef9304c3ed4625cf1af6cec94d5f80`, habilitación acotada independiente del entorno de File Search.
- La publicación anterior no acredita las comprobaciones Linux nuevas.

## Funcionalidades implementadas

- F0/F1: entorno/auth, proyectos por propietario y PDF privados; F1 estabilizada.
- F2.1: viabilidad técnica condicionada; F2.2: AnalysisRun y snapshots.
- F2.3: persistencia operativa, gateway tipado, admisión/exclusión, recuperación conservadora, C3/C4/C6/D con HTTP simulado.
- Permiso firmado acotado, diario acumulado, contexto por run y daemon nativo Laravel; cortes privados A/B vinculados. La evidencia disponible es exclusivamente ficticia.
- Extracción científica y fases posteriores pendientes; ready técnico no inicia análisis.

## Garantías vigentes

- `allow_real=false`; `LINUX_OPERATIONALLY_APPROVED=false`; autoridad real sin aprovisionar.
- Testing exclusivamente en PostgreSQL `stateoftheart_testing`, HTTP fake y autoridades ficticias incapaces de autorizar transporte real.
- Permiso vinculado a run/propietario/operador/proyectos/fingerprint/perfil/política y cinco PDF; plazos fijos, emisión única y consumos acumulados.
- Preparación → solo limpieza → revoked; barreras duraderas previas a mutaciones; recuperación sin repetir resultados inciertos.
- Perfil conservado: una solicitud simultánea; 20 s desde fin de respuesta; conexión/HTTP 5/15 s; subida 80 s; job 90 s; lease 105 s; retry_after 120 s.
- Presupuestos 86 ordinarias + 40 limpieza, techo 126; preparación 7200 s y vigencia 10800 s; processing_enabled=false, AnalysisRun queued sin started_at.
- Se conservan ceilSecond, comprobaciones posteriores de elegibilidad, sesión de subida en el mismo proceso y aislamiento de cola/contexto por run.
- Inmutabilidad de código/autoridad y protección del diario contra truncado/sustitución/rollback siguen pendientes de permisos efectivos en Ubuntu.

## Incremento actual: validación operativa Linux preparada para CI

- Autorizados por el responsable: implementación operativa simulada, modificación del workflow y pruebas pertinentes. Preparación aprobada por el responsable para ejecución en Actions; staging y commit local autorizados para los 15 archivos del incremento. Push no autorizado. Linux sigue pendiente de validación efectiva en CI.
- `tests/OperationalLinux/FileSearchDaemonTest.php`: 42 casos preparados, separados de la suite por defecto.
- Cuatro escenarios con timeout real de 90 s: HTTP fake detenido, bloqueo SQL de ejecución, bloqueo SQL al registrar el fallo y descendientes reales en el grupo.
- Medición real 105/120, latencia SQL controlada, exclusión entre daemons, duplicado temprano y recuperación tras SIGKILL. La limpieza externa nunca cuenta como timeout nativo.
- 37 escenarios de SIGKILL en C3, start/finish upload y DELETE documento/store; conservan barreras, presupuestos, estado científico y corte A. Solo esta matriz acelera el reloj de clasificación posterior.
- Workflow secuencial sobre la misma BD de testing, PCNTL/POSIX explícitos y evidencia saneada permitida por lista cerrada. Sin tolerar fallos ni omisiones Linux.
- Comando bloqueado y fixture comparten únicamente los argumentos nativos existentes. No se introduce runner productivo, supervisor ni infraestructura.

## Comprobaciones y límites

- Regresión firmada afectada: **37 pruebas / 450 aserciones**, aprobada en Windows con HTTP fake. No sumar con selecciones históricas solapadas.
- Fixtures nuevas: **3 pruebas / 54 aserciones**, aprobadas; preparación de subidas y DELETE y cadena de cortes A/B. Pint, PHPStan habitual, sintaxis y YAML aprobados. Evidencia y límites: ver [evidencia del incremento](F2_3.md#validación-operativa-linux-preparada-para-ci--25-de-noviembre-de-2026).
- Los 42 casos operativos **no se ejecutaron en Windows ni en CI durante esta entrega**. No se acredita aprobación Linux.
- La inspección del Worker instalado muestra dos riesgos que la puerta estricta debe hacer visibles: el fallo puede bloquear en SQL antes de matar el PID y la muerte del PID no mata automáticamente sus descendientes. No convertir la limpieza de pruebas en una garantía productiva.
- Permanecen pendientes la ejecución/revisión de CI y la corrección Linux que indiquen sus resultados, sin ensanchar 90/105/120 ni retirar guardas.

## Frontera CI / Ubuntu

- CI puede medir su PHP CLI/PCNTL/POSIX, daemon/database/PostgreSQL efímero, bloqueos controlados, salida de procesos y conservación de invariantes con fake. Un resultado solo vale para ese runner y escenario.
- Ubuntu debe repetir las pruebas con su PHP CLI/FPM, carga y latencias reales, usuarios/grupos, filesystem persistente y futura unidad systemd: contención del grupo/cgroup, reinicios/reboot, permisos e inmutabilidad, diario solo anexable, backups y custodia privada de evidencia.
- CI no certifica systemd, resistencia a procesos que abandonen el grupo, permisos reales ni atributos persistentes del diario. No se configura systemd ni se aprovisiona AWS.
- Ensayo real: autorización independiente posterior, identidad/proyecto/acceso/costes proveedor, run nuevo y cinco sintéticos aprobados, emisión offline única y custodia A/B. No emitir permisos ni activar transporte por anticipado.
- La línea científica puede avanzar por incrementos autorizados mediante simulación, respetando dependencias; no se inicia otro incremento en esta entrega.

## Referencias para consulta focalizada

- [CONTEXTO_MAESTRO](../CONTEXTO_MAESTRO.md): decisiones funcionales solo cuando correspondan.
- [F2.3 vigente](F2_3.md#habilitación-acotada-independiente-del-entorno--25-de-noviembre-de-2026).
- [Frontera Ubuntu](F2_3.md#frontera-de-confianza-y-requisitos-ubuntu-pendientes), [cortes A/B](F2_3.md#cortes-privados-a-y-b).
- [Requisitos Linux históricos](F2_3.md#incremento-operativo-linux-pendiente-sin-cambiar-workflows); la autorización actual sí permite modificar el workflow.
- [Precisión database](F2_3.md#cierre-aprobado-de-nginx-y-precisión-de-la-cola-database).
