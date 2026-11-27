# Estado operativo de Stateoftheart

Actualizado: 26 de noviembre de 2026. [Fotografía anterior](ESTADO_ANTES_P6_2026_11_26.md).

## Punto de partida

- P5 publicado y CI funcional aprobado según confirmación manual del responsable. No se repiten consultas remotas.
- HEAD inicial P6: `8d8f31f78c5dc7665e472319347c494ea76fd878`, árbol limpio; incluye el incremento independiente de empaquetado frontend posterior a P5. Se conserva sin modificaciones.
- AWS funciona con despliegue manual según el responsable; la automatización queda aplazada por practicidad. Esta actualización supera el estado de preproducción de la fotografía anterior, sin nueva verificación remota.
- Autorizado P6 simulado: trazabilidad de afirmaciones desde P1–P5 y los mismos bloques estables P4. Sin orquestación integral, DOCX, interfaces ni fichas de expertos. P6 simulado aprobado; staging y commit local de los nueve archivos autorizados. Sin push ni otro incremento.

## Incremento P6

- Servicios nuevos en `app/Services/Claims/`: prompt `p6-scientific-claims-traceability-v1`, proyección/validador y sesión simulada con el patrón existente.
- Obtiene y retiene P5 íntegro, incluyendo P1–P4. No acepta paquetes externos como autoridad. Revalida propietario, sesión, originales e inventario antes/después de P6 y en consultas retenidas; P1–P5 no se reescriben.
- Usa exactamente los mismos bloques P4 y conserva sus hashes. Si P5 respondió inválidamente pero P4 es técnicamente válido, P6 puede anotar P4: P5 no es un filtro científico de afirmaciones.
- Registra `claim_text`, `source_text`, `block_ref`, candidatos documentales, hallazgos y propuesta de respaldo, incluso sin citas/evidencia. Prompt exige atomicidad e inclusión de afirmaciones nuevas; su cumplimiento semántico sigue pendiente.
- Deriva documentos, fragmentos, originales y páginas desde P1; el modelo no puede inventar esos campos. Página del proveedor ausente o no concordante queda `null`, conservando la observación y las páginas localizadas por P1 por separado.
- Referencias candidatas inexistentes/ajenas conservan la afirmación con defecto referencial y sin enlace fabricado. Un bloque inexistente, cita de origen ilocalizable o esquema inválido impide publicar registros anclados; propuesta/respuesta se conserva privadamente.
- IDs/hash y paquetes completos reutilizables para futuros reportes. Sin persistencia productiva, métricas nuevas, puntuaciones externas o cálculo de TH.
- Contrato y muestra: [P6](F2_5.md#continuidad-científica-p6--26-de-noviembre-de-2026).

## Determinismo y revisión pendiente

- Determinista: estructura, IDs, tipo de bloque, cita de origen localizable con normalización solo de espacio, duplicados y procedencia original de los enlaces.
- Coteja etiquetas explícitas frente a documentos candidatos y señala discrepancias. Detecta tokens numéricos no presentes en fragmentos candidatos, conservando signos; esto no verifica atribución, dirección expresada en palabras, unidades o cálculos.
- Las expresiones de alcance detectadas por un disparador léxico generan revisión, no un juicio automático de generalización injustificada; la ausencia de aviso tampoco acredita corrección.
- Cobertura por párrafo: registros vinculados y segmentos de texto no cubiertos. Incluso `text_spans_covered` conserva `semantic_coverage=not_verified` y revisión obligatoria; no acredita atomicidad ni exhaustividad científica. Encabezados no obligan a fabricar afirmaciones.
- `sufficient`, `partial`, `ambiguous`, `absent`, `contradictory` son propuestas semánticas del modelo. `assessment_note` explica límites; no son calificaciones externas ni decisiones automáticas de verdad/alucinación.
- `scientifically_approved=false`, `semantic_review=required`, `scientific_verification=not_performed`. Pendientes: atomicidad y cobertura científica, fidelidad al texto, respaldo, atribución, cifras/unidades/alcance, contradicciones y limitaciones. Ausencia de candidato no equivale a alucinación confirmada.
- Conformidad operativa y proveedor real pendientes; Linux conserva `failure-db-lock`, `query-db-lock`, `http-timeout-descendants` y requisitos Ubuntu históricos. No se investigan en este incremento.

## Garantías

- Solo testing, PostgreSQL `stateoftheart_testing`, HTTP fake y bloqueo de peticiones inesperadas sin exenciones de URL. Gemini/File Search reales deshabilitados; no se leen credenciales.
- Un POST P6, sin herramientas, claves, reintentos, redirecciones, store o background. Límites técnicos heredados de simulación: 5/15 s, 16384 tokens de salida y 2 MiB de respuesta. Conserva fallos y resultado de transporte incierto.
- Corpus sintético aprobado intacto. Simulador basado solo en la petición; expectativas independientes contrastadas después de las llamadas. Las pruebas simuladas no acreditan calidad del modelo real ni funcionamiento Linux.
- `processing_enabled=false`, AnalysisRun `queued`, `started_at=null`, permisos y barreras sin cambios. Congelación por sesión/artefacto privado, sin habilitar procesamiento productivo.

## Comprobaciones y entrega

- P6 con corpus aprobado: **41/41 pruebas y 658 aserciones**. Suite unitaria final ampliada: **35/35 y 124 aserciones**. Regresión P5 portable: **40/40 y 340 aserciones**. Las ejecuciones se solapan y no se suman.
- PHPStan completo: cero errores. Pint de los seis PHP nuevos aprobado. Markdown, enlaces/anclas locales, conservación histórica y diff comprobados. Se reutilizan validaciones anteriores fuera del impacto; código P1–P5, corpus, dependencias, infraestructura y CI/CD intactos.
- Evidencias privadas ignoradas en `storage/app/private/p6-claims/`, incluido paquete del corpus y logs; no se importan a desarrollo ni se versionan.
- P6 simulado aprobado; cierre mediante staging y commit local autorizados de nueve archivos. Se reutilizan las validaciones aprobadas sin repetirlas. Permanecen documentados los pendientes de validación semántica, científica real y conformidad operativa. Sin push ni otro incremento.

## Impacto en despliegue

- Dependencias: ninguna nueva.
- Migraciones: ninguna.
- Variables de entorno: sin cambios; `EVIDENCE_CORPUS_PATH` existente se usa temporalmente solo en pruebas.
- Workers o colas: sin cambios; sin nuevos jobs.
- Almacenamiento: sin cambios de configuración o requisitos; artefactos privados ignorados en el almacenamiento existente.
- Permisos: sin cambios.
- Otros requisitos operativos: ninguno nuevo. AWS, infraestructura, CI/CD y transporte real sin modificaciones.

## Histórico

- [P1–P6](F2_5.md), [P5](ESTADO_HASTA_P5_2026_11_26.md).
- [Artefacto frontend y despliegue manual](DESPLIEGUE_FRONTEND_AWS.md).
- [Recuperación F2.4](F2_4.md), [invariantes y Linux](F2_3.md).
