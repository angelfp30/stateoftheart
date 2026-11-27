# Estado operativo de Stateoftheart

Actualizado: 27 de noviembre de 2026. [Fotografía anterior](ESTADO_ANTES_INTEGRACION_2_2026_11_26.md).

## Punto de partida

- Incremento 1 publicado en `c6e11b1c988acecf50ccfb66d0e2a24b845750ec`; CI funcional aprobado según confirmación manual del responsable. Sin consultas remotas.
- Árbol inicial limpio. Incremento 2 aprobado funcionalmente; autorizados staging y commit local de sus archivos y corrección puntual de `down()` tras validación satisfactoria. Sin push ni inicio de otro incremento.
- AWS funciona con despliegue manual; automatización aplazada. Sin cambios de infraestructura o CI/CD. Los tres bloqueos operativos Linux siguen pendientes; no investigados.
- Metodología: cinco áreas, 25 corpus de siete artículos, 175 artículos. Siete no limita funcionalmente la plataforma; mínimo cinco, máximo 50 y cantidades variables. Corpus aprobado de cinco PDF intacto.

## Incremento 2 de integración

- Misma identidad AnalysisRun, dos tablas, admisión, job database, lector privado y recuperador. Se añaden unidades P5/P6, sin nuevas tablas, dependencias o workers.
- Secuencia F2.4/P1 por documento → P2 → P3 → P4 → P5 → P6. Las nuevas admisiones archivan también prompts/esquemas/versiones P5/P6 en snapshot científico de implementación v2.
- P5/P6 consumen exactamente los mismos bloques P4 y sus hashes. No hay reconstrucción HTTP ni modificaciones retrospectivas de P1–P4. Los resultados se hidratan desde antecedentes privados confirmados.
- Fallo o incertidumbre P5 permite continuar P6 sobre P4 íntegro, manteniendo diagnóstico y reservas; no permite éxito global. Envíos inciertos no se reintentan automáticamente. Respuestas duraderas se recuperan sin nuevo HTTP.
- Cierre de AnalysisRun bajo locks y contexto P6 con lease/generación vigentes, todas las unidades obligatorias confirmadas y P4/P5/P6 técnicamente válidos. Transiciones genéricas no pueden cerrar el flujo integrado.
- P5 fallido/incierto más P6 válido termina como `failed/mandatory_results_incomplete`; P6 inválido falla y P6 incierto conserva interrupción. Permanecen resultados parciales, propuestas, diagnósticos y hashes.
- Lector autorizado interno disponible para futuros DOCX/reportes/interfaz, incluidos diagnósticos finales. La limpieza conserva resultados y lectura histórica privada; no abre rutas ni exportaciones.
- Continuidad `awaiting_p5_p6` compatible por admisión/job/recuperador sin reiniciar plazo, reservas o versiones. Las admisiones v1 requieren primera solicitud explícita del propietario para archivar solo los prompts antes ausentes en un único campo adicional `continuation_snapshot`, inmutable y ligado al fingerprint original. No se cambian snapshot original, modelo, límites, plazo ni reservas; sin ese archivo no hay avance automático. Continuidad histórica verificada sin reconstruir P1–P4.
- Preservadas exclusión física durante HTTP, transacciones breves sin locks de filas durante HTTP, aislamiento, cancelación, revocación y barreras de limpieza. Lease vencido no acredita terminación.
- `completed` es conformidad técnica; revisión semántica/científica y cobertura definitiva siguen pendientes. El simulador no recibe el oráculo del corpus.
- Contratos, compatibilidad, evidencia y despliegue: [incremento 2](INTEGRACION_CIENTIFICA_2.md).

## Validación y presupuestos

- Presupuestos provisionales intactos: 2 MiB por petición/respuesta, 16 MiB de entradas, 64 MiB de persistencia lógica, 3600 s desde inicio, lease 75 s y job 60 s. Preparación documental con límites independientes; sin truncamiento silencioso.
- Flujo integral medido: corpus aprobado de cinco, 15 llamadas, 705127 bytes de peticiones y 2029360 bytes lógicos persistidos; siete técnicos, 19 llamadas, 467252 y 1326242 bytes. Tokens máximos reservados: 124928/145408; tokens/costo observados desconocidos. No equivalen a disco total.
- Capacidad para 50 no acreditada, limitación aceptada; no se investiga ni se amplían presupuestos en este incremento.
- Testing exclusivo en PostgreSQL `stateoftheart_testing`, HTTP fake y bloqueo de peticiones inesperadas. Suites de BD secuenciales. Evidencia privada ignorada en `storage/app/private/scientific-integration-2/`.
- 37 casos integrados verificados incrementalmente; principal 27/30, focalizada 7/8 y primera repetición 1/1, con fallos de expectativas/fixtures corregidos. Tras resolver continuidad v1: 7/7 (108 aserciones), con los dos recorridos completos repetidos y cinco casos históricos/guardas. No se suman repeticiones; detalle y logs conservados en el documento.
- Regresión del prefijo/coordinación: 31/31 (153). Perfil/transporte/versiones: 22/22 (52), PHPStan completo sin errores. Contratos individuales P5/P6 y matriz de estados: 55/55 (589). Pint, PHPStan final, Markdown, UTF-8, enlaces, histórico y diff aprobados. Sin repetir suites generales o validadores científicos intactos.
- Corrección puntual de rollback: 2/2 pruebas, 20 aserciones, solo testing; Migrator real conserva registro/esquema/historia y `migrate` posterior no reaplica. Teardown de `DatabaseMigrations` adaptado a limpieza de BD desechable con guardas, sin ocultar errores de rollback. Pint y PHPStan focalizados aprobados; no se repiten validaciones funcionales.
- `processing_enabled=false`, contexto integrado exclusivamente testing y transportes Gemini/File Search reales cerrados. No se leen credenciales reales.
- Conformidad del proveedor, validez semántica/científica y tres bloqueos Linux pendientes; la simulación no los acredita.

## Impacto en despliegue

- Dependencias/tablas/workers: ninguno nuevo.
- Migración aditiva `2026_11_26_000002_allow_scientific_processing_tail.php`: amplía CHECK para P5/P6 y `completed`, y añade solo el campo nullable de primera continuación en la admisión existente. No cambia datos, snapshots originales o índices. Su `down()` rechaza explícitamente la reversión mediante excepción, conservando esquema, historia y registro de migraciones; un `migrate` posterior no la reaplica.
- Migraciones ejecutadas únicamente por suites en testing. Desarrollo/AWS sin migraciones ejecutadas. Aplicar la nueva migración antes del código en un futuro despliegue manual autorizado.
- Cola: mismo job database, payload de IDs/generación, timeout y recuperador. Sin cola, conexión, scheduler o servicio adicional.
- Variables productivas: ninguna nueva. `EVIDENCE_CORPUS_PATH` temporal de pruebas.
- Almacenamiento: resultados privados adicionales P5/P6 en PostgreSQL dentro del presupuesto lógico conservado; sin copias de PDF, discos, buckets o permisos públicos nuevos.
- Sin DOCX, reportes externos, interfaces, fichas, infraestructura o CI/CD. Cierre mediante staging y commit local autorizados del incremento y corrección de rollback, con exclusión de material privado y comprobación del diff preparado. Sin push ni otro incremento.

## Histórico

- [Integración 1 y su aprobación](INTEGRACION_CIENTIFICA_1.md), [estado anterior a integración 2](ESTADO_ANTES_INTEGRACION_2_2026_11_26.md).
- [P1–P6 individuales](F2_5.md), [F2.4](F2_4.md), [F2.3](F2_3.md), [F2.2](F2_2.md).
- [Despliegue manual frontend](DESPLIEGUE_FRONTEND_AWS.md).
