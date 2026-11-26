# Fotografía histórica hasta P2 — 26 de noviembre de 2026

Archivada al iniciar P3. El contenido siguiente conserva el estado recibido; sus referencias a estado vigente son históricas. Véase [ESTADO_ACTUAL.md](ESTADO_ACTUAL.md).

# Estado operativo de Stateoftheart

Actualizado: 26 de noviembre de 2026. Fotografía breve; [estado anterior archivado](ESTADO_HASTA_P1_2026_11_25.md).

## Punto de partida y autorización

- F2.5 / P1 cerrado por el responsable. Commit `69a17bcbb2f2525d9648a8a462a9d22f008b6008`, publicado en `origin/main`; CI funcional aprobado mediante revisión manual confirmada por el responsable. No se repite la comprobación remota.
- HEAD inicial del incremento P2: el mismo commit, árbol limpio.
- P2 científico simulado aprobado por el responsable. Autorizados staging y commit local de los nueve archivos del incremento; sin push ni inicio de otro incremento.
- P2 corresponde a comparación/brechas de F3 en el plan maestro; la autorización actual permite ese incremento simulado. No habilita P3–P6 ni modifica el alcance histórico cerrado de P1.

## Implementación vigente

- P1 conserva `p1-extractive-v1`, C01–C09 y las tres disponibilidades; no se modifica su código, resultados ni evaluaciones.
- P2: `app/Services/Comparison/`, prompt `p2-comparative-v1`, esquema/hash versionados y sesión simulada que obtiene P1 internamente una vez y reutiliza copias retenidas por propietario/run/modelo.
- La entrada P2 contiene hechos P1 aceptados presentes, disponibilidades separadas, cobertura y evidencia atribuible. No recibe referencia comparativa ni respuestas esperadas; no importa observaciones externas.
- Tipos contractuales: similitud, diferencia, tendencia, contradicción y brecha. Base adicional de comparación con IDs de hechos P1 y citas literales; estados comparable, complementario, no comparable e indeterminado.
- Verifica esquema, referencias, procedencia por artículo, cobertura documental y unión de evidencia con la base; conserva propuestas rechazadas. Cero hallazgos y más de veinte son válidos.
- Brechas declaradas requieren C09 presente; inferidas, evidencia cruzada de al menos dos artículos, limitaciones y nota de incertidumbre. Una declaración individual no exige otra fuente artificial.
- Contradicciones y brechas de evidencia contradictoria requieren comparabilidad y C02–C07 por artículo; incluso con vínculos completos quedan pendientes de revisión de oposición semántica y no son candidatos automáticos para P3.
- `traceable` acredita vínculos documentales, no verdad o validez semántica. `relation_confirmed=false`, `semantic_review=required`, `scientific_verification=not_performed`. No se automatiza una evaluación científica externa.
- Resultado privado versionado reutilizable como fixture P3 con entradas P1 intactas, hashes, prompt, petición/respuesta y evaluaciones. No hay selección, síntesis, DOCX ni interfaces nuevas.
- Detalle y evidencia: [continuidad P2](F2_5.md#continuidad-científica-p2--26-de-noviembre-de-2026).

## Garantías y límites

- Solo testing, PostgreSQL `stateoftheart_testing`, HTTP fake y bloqueo de solicitudes inesperadas. Gemini/File Search reales cerrados; sin credenciales reales.
- Revalida autorización, inventario C6, originales privados y vínculos de todas las entradas antes/después de P2; cambios o limpieza invalidan la sesión.
- Sin reintentos automáticos; HTTP fallido y resultado de transporte incierto conservados. Ningún cambio de permisos, presupuestos, leases o barreras operativas.
- `ready` sigue siendo técnico: AnalysisRun `queued`, `started_at=null`, `processing_enabled=false`; sin orquestación científica de producción.
- Corpus aprobado intacto: cinco PDF sintéticos `feedback-intro-v1-20261125`, 49 934 bytes y referencia con hash comprobado. CI portable usa fixtures generadas, sin nuevos binarios.
- Pruebas no acreditan desempeño de una IA real, compatibilidad efectiva del proveedor ni verdad científica. La semántica libre, generalizaciones, duplicados semánticos, métricas y cobertura no se certifican automáticamente.
- Linux conserva sus tres fallos conocidos y requisitos Ubuntu históricos, sin investigarlos: `failure-db-lock`, `query-db-lock`, `http-timeout-descendants`. AWS y CI/CD se gestionan de forma independiente.

## Comprobaciones y entrega

- P2 con corpus aprobado: **56/56 pruebas, 366 aserciones**. Contexto/prompt final: **1/1 y 74 aserciones**; regresiones portables: **148/148 pruebas y 1174 aserciones**, aprobadas sin corpus privado.
- PHPStan completo y Pint aprobados. Las pruebas incluyen casos positivos, negativos y límites, sin llamadas al proveedor real.
- Evidencia privada ignorada: `storage/app/private/p2-comparison/`, con resultado del corpus y logs saneados. Ningún artefacto se importa a desarrollo.
- Documentación, formato, enlaces y diff: formato local aplicado y comprobado; enlaces, anclas y diff aprobados.
- P2 simulado aprobado; cierre mediante staging y commit local autorizados. Se reutilizan las validaciones aprobadas. Pendientes la revisión semántica, validación científica real y conformidad operativa. Sin push ni inicio de P3.

## Impacto en despliegue

- Nuevas dependencias: ninguna.
- Migraciones: ninguna.
- Variables de entorno: sin cambios. `EVIDENCE_CORPUS_PATH` ya existía y solo se usa temporalmente en pruebas.
- Workers o colas: sin cambios.
- Almacenamiento y permisos: sin cambios de configuración o requisitos; evidencia de testing en el almacenamiento privado ignorado existente.
- Otros requisitos operativos: ninguno nuevo. Sin cambios de infraestructura o CI/CD.

## Histórico pertinente

- [F2.5 / P1 y P2](F2_5.md).
- [F2.4, recuperación y trazabilidad](F2_4.md).
- [F2.3, invariantes y pendientes operativos](F2_3.md).
