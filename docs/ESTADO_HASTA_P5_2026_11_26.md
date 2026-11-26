# Estado operativo de Stateoftheart

Actualizado: 26 de noviembre de 2026. [Fotografía anterior P4](ESTADO_HASTA_P4_2026_11_26.md).

## Punto de partida

- P4 publicado en `5fb71cf33ae918ac164e229db0414ee14267feb2`; CI funcional aprobado según confirmación manual del responsable. HEAD inicial P5 en ese commit, árbol limpio. No se repiten consultas remotas.
- Autorizado P5 simulado: utilización de evidencia desde P1/P2, selección congelada P3 y los mismos bloques estables P4. Sin P6, DOCX, interfaces ni fichas de expertos.
- P5 simulado aprobado; staging y commit local de los nueve archivos autorizados. Publicación temporalmente aplazada por el primer despliegue AWS. Sin push ni otro incremento; infraestructura, CI/CD y transporte real sin cambios.

## Incremento P5

- Servicios nuevos en `app/Services/Utilization/`: prompt `p5-evidence-utilization-v1`, proyección/validador y sesión simulada, con el patrón existente y sin dependencias nuevas.
- Obtiene P4 internamente una vez y lo retiene íntegro con P1–P3. Revalida propietario, sesión, originales e inventario antes/después de P5 y al devolver anotaciones retenidas. No admite paquetes externos como autoridad.
- Proyección de todos los datos P1 y hallazgos P2, decisiones P3, evidencia documental, contexto protegido y bloques P4 exactos. La selección se informa por separado del uso; las fuentes excluidas permanecen disponibles para detectar incorporaciones sin selección.
- Correspondencias propuestas `used`, `not_used`, `ambiguous`, con fuente, bloque y fragmento cuando es identificable. `used` exige texto localizable; `ambiguous` admite ausencia de fragmento explicada. Varias correspondencias conservan uso parcial o incertidumbre, sin certificar cobertura íntegra.
- Avisa de fuentes seleccionadas omitidas, contextos protegidos omitidos, uso propuesto no seleccionado y referencias P4 desconocidas/no seleccionadas. No convierte automáticamente omisiones auxiliares en errores ni advertencias en contradicciones confirmadas.
- IDs/hash de correspondencias y paquete P4 exacto reutilizables por P6; sin registros de afirmaciones, métricas científicas, puntuaciones o persistencia productiva.
- Contrato y límites: [P5](F2_5.md#continuidad-científica-p5--26-de-noviembre-de-2026).

## Validaciones y pendientes

- Determinista: esquema, IDs/tipos, cobertura de decisiones del inventario, referencias a bloques, consistencia de estados/localización, duplicados y conflictos. `matched_text` se coteja conservando mayúsculas, acentos, puntuación y signos; solo se normaliza espacio Unicode.
- La localización de un fragmento no demuestra correspondencia semántica, respaldo documental, uso íntegro, ausencia real o calidad científica. Los enlaces de P4 no se aceptan como demostración de uso por sí solos.
- `technical_valid=true` conserva `scientifically_approved=false`, `semantic_review=required`, `scientific_verification=not_performed`. El uso agregado de una fuente permanece `ambiguous` si existe una correspondencia ambigua.
- Revisión pendiente: paráfrasis y atribución, omisiones sustantivas, utilización parcial, soporte no identificable y tratamiento real de contradicciones, limitaciones e incertidumbres. Los juicios e indicadores de evaluación externa siguen fuera de la plataforma.
- Validación de proveedor real y conformidad operativa pendientes. Linux conserva `failure-db-lock`, `query-db-lock`, `http-timeout-descendants` y requisitos Ubuntu históricos; no se investigan en este incremento.

## Garantías

- Solo testing, PostgreSQL `stateoftheart_testing`, HTTP fake y bloqueo de peticiones inesperadas sin exenciones de URL. Gemini/File Search reales deshabilitados; no se leen credenciales.
- Un POST P5 sin herramientas, credenciales, reintentos, redirecciones, almacenamiento remoto o background; 5/15 segundos y límites técnicos de salida del patrón previo. Fallos HTTP, respuestas inválidas y resultado de transporte incierto se conservan sin publicar correspondencias parciales.
- Corpus aprobado intacto: cinco PDF sintéticos `feedback-intro-v1-20261125`; simulador solo desde la petición y oráculo separado consultado después de las llamadas.
- `processing_enabled=false`, AnalysisRun `queued`, `started_at=null`, permisos y barreras sin cambios. Congelación por sesión/artefacto privado de simulación, sin acreditar funcionamiento productivo.

## Comprobaciones y entrega

- P5 con corpus aprobado: **39/39 pruebas y 360 aserciones**. Suite unitaria final ampliada: **33/33 y 135 aserciones**. Regresión directa P4 portable: **43/43 y 325 aserciones**. Las ejecuciones se solapan y no se suman.
- PHPStan completo sin errores; Pint en los seis PHP nuevos aprobado. Markdown, enlaces/anclas locales, conservación del histórico y diff comprobados. Código P1–P4, corpus, configuración, dependencias y CI/CD intactos; se reutilizan validaciones anteriores fuera del impacto P5.
- Evidencia privada ignorada: `storage/app/private/p5-utilization/`; paquete completo y contraste independiente del corpus, logs de pruebas y análisis estático. No se versiona ni se importa a desarrollo.
- P5 simulado aprobado; cierre mediante staging y commit local autorizados de nueve archivos. Se reutilizan las validaciones aprobadas sin repetirlas. Permanecen pendientes la validación semántica, científica real y conformidad operativa. Publicación aplazada por AWS; sin push ni inicio de P6.

## Impacto en despliegue

- Dependencias: ninguna nueva.
- Migraciones: ninguna.
- Variables de entorno: sin cambios; `EVIDENCE_CORPUS_PATH` existente se usa temporalmente solo en pruebas.
- Workers o colas: sin cambios; sin nuevos jobs.
- Almacenamiento: sin cambios de configuración o requisitos; artefactos privados ignorados en el almacenamiento existente.
- Permisos: sin cambios.
- Otros requisitos operativos: ninguno nuevo. Infraestructura, AWS, CI/CD y transporte real sin cambios.

## Histórico

- [F2.5 / P1 y continuidades P2–P5](F2_5.md).
- [Recuperación F2.4](F2_4.md), [invariantes F2.3](F2_3.md).
