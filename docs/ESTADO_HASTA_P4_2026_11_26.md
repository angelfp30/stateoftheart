# Estado operativo de Stateoftheart

Actualizado: 26 de noviembre de 2026. [Fotografía anterior P3](ESTADO_HASTA_P3_2026_11_26.md).

## Punto de partida

- P3 publicado en `c47f1f9f72411df18ed7adb5abd9b98fb1a9af8d`; CI funcional aprobado según confirmación manual del responsable. No se repiten consultas remotas.
- HEAD inicial P4: ese mismo commit; árbol limpio.
- Autorizado P4 simulado: redacción científica integrada desde P3 congelado. Sin P5/P6, DOCX, interfaces, fichas de evaluación, infraestructura o CI/CD.
- P4 simulado aprobado; staging y commit local de los nueve archivos autorizados. Sin push ni otro incremento. Los tres bloqueos operativos Linux siguen pendientes, sin investigación nueva.

## Incremento P4

- Servicios nuevos en `app/Services/Writing/`: prompt `p4-integrated-synthesis-v1`, proyección de fuentes/validador y sesión simulada.
- Obtiene y conserva P3 congelado internamente una vez; reutiliza decisiones, ejes, P1/P2 y advertencias sin modificarlos. No importa observaciones externas.
- Entrada científica proyectada: hechos escogidos y bases de hallazgos seleccionados, citas planificadas y contexto protegido con pasajes permitidos. No envía valores excluidos ni PDF completos como evidencia positiva.
- Citas con etiquetas locales `[D1]`, `[D2]`, etc., vinculadas a documentos y evidencia existente; sin autores/años/DOI inventados ni bibliografía definitiva.
- Bloques ordenados con contenido, documentos, hallazgos, citas, ejes, datos usados como soporte y origen declarado/inferido de brechas referidas. Las advertencias no promueven contradicciones a hallazgos seleccionados.
- Bloques estables con ID/hash y paquete original P1–P3 intacto, reutilizables por P5/P6 futuros. Sin registros de afirmaciones, correspondencias ni calificación de verdad.
- No hay número obligatorio de párrafos, palabras o citas por artículo/eje. La integración real y calidad científica requieren revisión; listas de resúmenes individuales sin bloque multidocumento no cumplen ni el control técnico mínimo.
- Contrato, límites y muestra sintética: [P4](F2_5.md#continuidad-científica-p4--26-de-noviembre-de-2026).

## Qué se valida y qué queda pendiente

- Determinista: esquema/tipos, orden, IDs permitidos, alcance por eje, fuentes excluidas, unión de documentos/citas, etiquetas locales, origen declarado/inferido de brechas enlazadas y metadatos de oposición requerida.
- Magnitudes numéricas no presentes en los pasajes enlazados se rechazan. Esto no certifica dirección, unidades, significación, atribución por estudio, cálculos o verdad de la prosa.
- `technical_valid=true` conserva un borrador `draft_needs_semantic_review`, con `scientifically_approved=false`, `semantic_review=required` y `scientific_verification=not_performed`.
- Pendientes semánticos: integración sustantiva, respaldo de citas, fidelidad de resultados, cobertura real de contradicciones/limitaciones, origen narrativo de brechas y generalizaciones. Los metadatos no prueban que el texto lo haga correctamente.
- No se obliga a mencionar todos los hallazgos/campos de P3. No se registran estados `used/not_used` ni se identifican afirmaciones atómicas; eso corresponde a P5/P6 posteriores.

## Garantías

- Solo testing, PostgreSQL `stateoftheart_testing`, HTTP fake y bloqueo de peticiones inesperadas, sin excepciones de URL. Gemini/File Search reales cerrados; sin credenciales reales.
- Revalida autorización, inventario C6 y originales antes/después de P4 y al devolver borradores retenidos. Conserva HTTP fallido y resultado incierto, sin reintentos.
- `ready` sigue siendo técnico; `processing_enabled=false`, AnalysisRun `queued`, `started_at=null`. Sin cambios de permisos, barreras, leases o presupuestos operativos.
- Corpus aprobado intacto: cinco PDF sintéticos `feedback-intro-v1-20261125`, 49 934 bytes y hashes comprobados. Simulador desde la petición; oráculo separado consultado después de las llamadas.
- Congelación y conservación por sesión simulada/artefacto privado, sin persistencia funcional productiva ni acreditación de proveedor real.
- Linux conserva `failure-db-lock`, `query-db-lock`, `http-timeout-descendants` y requisitos Ubuntu históricos.

## Comprobaciones y entrega

- Corpus aprobado: **43/43 pruebas y 342 aserciones**. Regresiones portables P4/P3: **91/91 y 652 aserciones**. No son cifras acumulables.
- PHPStan completo y Pint aprobados. Se reutiliza la evidencia vigente de etapas previas sin repetir suites ajenas al incremento.
- Evidencia privada ignorada: `storage/app/private/p4-writing/`, incluido texto simulado y paquete de resultados; no se importa a desarrollo ni se versiona.
- Formato Markdown, 12 enlaces/anclas locales, conservación del histórico y diff aprobados. Muestra breve incluida en F2_5.
- P4 simulado aprobado y cierre local autorizado de nueve archivos. Se conservan pendientes la validación semántica, científica real y conformidad operativa. Se reutilizan las validaciones aprobadas, sin repetirlas. Sin push ni inicio de P5/P6.

## Impacto en despliegue

- Dependencias: ninguna nueva.
- Migraciones: ninguna.
- Variables de entorno: sin cambios; `EVIDENCE_CORPUS_PATH` ya existía y es temporal en pruebas.
- Workers o colas: sin cambios; sin nuevos jobs.
- Almacenamiento: sin cambios de configuración o requisitos; nuevos artefactos privados ignorados de testing en el almacenamiento existente.
- Permisos: sin cambios.
- Otros requisitos operativos: ninguno nuevo; infraestructura y CI/CD sin cambios.

## Histórico

- [F2.5 / P1 y continuidades P2–P4](F2_5.md).
- [Recuperación F2.4](F2_4.md), [invariantes F2.3](F2_3.md).
