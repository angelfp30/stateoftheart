# Fotografía histórica hasta P3 — 26 de noviembre de 2026

Archivada al iniciar P4. El contenido siguiente conserva el estado recibido; sus referencias a estado vigente son históricas. Véase [ESTADO_ACTUAL.md](ESTADO_ACTUAL.md).

# Estado operativo de Stateoftheart

Actualizado: 26 de noviembre de 2026. [Fotografía anterior P2](ESTADO_HASTA_P2_2026_11_26.md).

## Punto de partida y autorización

- P2 publicado en `78dd3febb6c4e271655666283827d6d75efc9351`, con CI funcional aprobado según confirmación manual del responsable. No se repiten consultas remotas.
- HEAD inicial P3: ese mismo commit; árbol limpio.
- P3 simulado aprobado por el responsable. Autorizados staging y commit local de los nueve archivos del incremento. Sin push, P4–P6, DOCX, interfaces, infraestructura o CI/CD.
- Los tres bloqueos operativos Linux permanecen pendientes y no se investigan.

## Incremento P3

- Nuevos servicios en `app/Services/Selection/`: prompt `p3-evidence-selection-v1`, esquema/hash, validador y sesión de testing.
- Obtiene P1/P2 internamente una vez por sesión y conserva sus resultados completos; no importa observaciones externas ni modifica fuentes, propuestas o evaluaciones previas.
- Una decisión justificada por cada hecho P1 y hallazgo P2: inclusión/exclusión, criterio, soporte y sustituto cuando se alegue redundancia. Solo selecciona hechos `supported/present` y hallazgos `candidate_for_p3=true`.
- Ejes con campos y hallazgos escogidos, propósito de planificación, referencias exactas e incertidumbre. Sin cuotas de hallazgos, ejes o párrafos; cada eje compara al menos dos documentos.
- La selección explícita y la evidencia incorporada mediante hallazgos deben preservar métodos/limitaciones de los resultados y evitar omitir selectivamente otros resultados del grupo con idéntico objetivo, método y población P1. Esa igualdad literal no certifica comparabilidad científica.
- Contradicciones pendientes quedan `unresolved`, sin promoverse a hechos confirmados ni descartarse por irrelevancia. Las propuestas con revisión pendiente, incertidumbres o condiciones no comparables se conservan como contexto protegido.
- Una salida técnicamente válida se congela en memoria, con hash, ejes identificados por la aplicación, entradas originales y contexto protegido para P4. `ready_for_p4` solo indica un plan técnico no vacío, sin ejecutar ni autorizar redacción.
- Un plan insuficiente puede conservar decisiones y `axes=[]`, con `ready_for_p4=false`. Errores de estructura/referencias/contexto no producen selección parcialmente congelada.
- Respuesta/resultado retenidos por sesión, también ante fallos o transporte incierto; repetir `handle` no hace llamadas nuevas. Se revalida autorización y evidencia incluso para devolver resultados congelados.
- Diseño, contrato y evidencia: [P3](F2_5.md#continuidad-científica-p3--26-de-noviembre-de-2026).

## Garantías y límites

- Solo `APP_ENV=testing`, PostgreSQL `stateoftheart_testing`, HTTP fake y bloqueo de peticiones inesperadas, sin excepciones permitidas para la URL.
- Gemini/File Search reales deshabilitados, sin credenciales reales. Sin cambios de permisos, leases, presupuestos, barreras operativas o estados de AnalysisRun.
- `ready` sigue siendo técnico; `processing_enabled=false`, AnalysisRun `queued`, `started_at=null`.
- Corpus sintético aprobado intacto: cinco PDF `feedback-intro-v1-20261125`, 49 934 bytes, referencia con hash comprobado. El simulador deriva el plan de la petición; el oráculo se usa después, solo en aserciones.
- `semantic_review=required`, `scientific_verification=not_performed`. Las razones, relevancia, suficiencia y redundancia semánticas siguen pendientes de revisión; las comprobaciones técnicas no certifican ciencia.
- Congelación por sesión simulada y artefacto privado, sin persistencia funcional productiva. Transporte real, proveedor/modelo real y habilitación operativa requieren incrementos separados.
- Linux: `failure-db-lock`, `query-db-lock`, `http-timeout-descendants` y requisitos Ubuntu históricos siguen pendientes, sin investigación nueva.

## Comprobaciones y entrega

- Corpus aprobado: **48/48 pruebas y 385 aserciones**. Regresiones portables P3/P2: **104/104 y 662 aserciones**. No son cifras acumulables.
- PHPStan completo y Pint aprobados. Se reutiliza evidencia vigente de P1/recuperación, sin repetir suites ajenas al cambio.
- Evidencia privada ignorada: `storage/app/private/p3-selection/`; no se importa a desarrollo ni se versiona.
- Formato Markdown, 12 enlaces/anclas locales, conservación del histórico y diff aprobados.
- P3 simulado aprobado; cierre mediante staging y commit local autorizados. Se reutilizan las validaciones aprobadas. Permanecen pendientes la validación semántica, científica real y conformidad operativa. Sin push ni inicio de P4.

## Impacto en despliegue

- Dependencias: ninguna nueva.
- Migraciones: ninguna.
- Variables de entorno: sin cambios; `EVIDENCE_CORPUS_PATH` ya existía y es temporal en pruebas.
- Workers o colas: sin cambios; sin nuevos jobs.
- Almacenamiento: sin cambios de configuración o requisitos; nuevos artefactos de testing privados ignorados en la ubicación existente.
- Permisos: sin cambios.
- Otros requisitos operativos: ninguno nuevo; infraestructura y CI/CD sin cambios.

## Histórico

- [F2.5 / P1 y continuidades P2/P3](F2_5.md).
- [Recuperación F2.4](F2_4.md), [invariantes F2.3](F2_3.md).
- [Fotografía hasta P1](ESTADO_HASTA_P1_2026_11_25.md).
