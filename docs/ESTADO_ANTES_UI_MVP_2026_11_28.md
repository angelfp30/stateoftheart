# Estado operativo de Stateoftheart

Actualizado: 28 de noviembre de 2026. [Fotografía anterior](ESTADO_ANTES_BIBLIOGRAFIA_2026_11_28.md).

## Punto de partida

- Base publicada `2d7b4838b079d70f5378f81844660a60f724f5a7`; publicación y CI funcional confirmados manualmente por el responsable, sin consulta remota.
- Incremento bibliográfico mínimo aprobado como definitivo del MVP; autorizados staging y commit local. Sin push, despliegue ni siguiente incremento.
- Prioridad: estado del arte, brechas y trazabilidad. Interfaz de análisis/progreso/resultados, integración Gemini real y pruebas reales siguen pendientes.
- Tres bloqueos operativos Linux conocidos fuera de este incremento. Sin cambios de infraestructura o CI/CD.
- Estudio externo: 175 artículos, 25 corpus de siete y cinco áreas. Siete no es límite funcional; mínimo cinco solo al analizar, borradores 0–4 permitidos.

## Bibliografía definitiva del MVP

- Alternativa A: cinco campos manuales opcionales (título, autores literales ordenados, año, revista, DOI). Desplegable integrado en documentos; guardar/eliminar con autorización y avisos. No bloquean PDF ni análisis.
- Una migración aditiva, dos columnas JSONB nullable: dossier en `documents`, copia inmutable en `run_documents`. Sin tablas nuevas ni backfill.
- Copia transaccional con locks existentes; identidad/propiedad/idempotencia preservadas. Bibliografía fuera del fingerprint científico y de P1–P6.
- Ediciones afectan futuras ejecuciones; regeneración siempre desde el snapshot. Ejecuciones históricas conservan ausencia bibliográfica.
- Catálogo básico en DOCX/HTML/JSON; marcadores y texto P4 literales. Procedencia usuario, `bibliography_verified=false`; sin inventar campos ni añadir fuentes no utilizadas.
- Excluidos del MVP: importadores, bibliometría interna, Scopus/Crossref, bibliografía por Gemini, historial detallado, verificación por campo, tipos múltiples, APA 7, autor–año y mapas de posiciones.
- Detalle y evidencia: [Bibliografía mínima MVP](BIBLIOGRAFIA_MINIMA_MVP.md). Sustituye el diseño bibliográfico histórico de [DOCX/reportes](DOCX_REPORTES_MVP.md).

## Productos y garantías conservadas

- `ScientificResults` conserva autoridad sobre P1–P6 persistidos. Generar/leer/regenerar no repite ciencia ni realiza HTTP.
- Sin metadatos congelados: paquete v1 exacto. Con metadatos: v2, enriquecimiento limitado al catálogo. `ScientificProducts` permanece sin cambios.
- Bundle privado, manifiesto cifrado/autenticado, hashes, autorización y lock existentes. Limpieza del store independiente de productos.
- DOCX conserva formato y bloques P4; HTML autónomo escapado y sin recursos externos. Parciales/diagnósticos y reservas científicas intactos.
- P5/P6 no se reescriben. Ningún catálogo certifica verdad científica; conformidad técnica no equivale a aprobación científica.
- Sin módulos experimentales. La evaluación por expertos y la selección bibliométrica ocurren fuera de la plataforma.

## Validación y muestras

- Selección PHP: 87 casos, 86 aprobados inicialmente y una expectativa antigua de atributos corregida y aprobada en repetición focalizada (1/1, 22 aserciones); regresión adicional de productos 2/2, 54 aserciones. Frontend 44/44; TypeScript, build, Pint y PHPStan aprobados. Sin fallos seleccionados pendientes. Comandos/resultados e incidencias de herramientas detallados en el documento del incremento.
- Captura v1 antes de modificar productos: 1/1, 6 aserciones; baseline privado conservado. Lectura posterior cubierta por prueba específica.
- Muestra con metadatos claramente ficticios: `storage/app/private/scientific-products/samples/bibliography-fictional/` (DOCX/HTML/JSON).
- Evidencia y logs privados: `storage/app/private/scientific-products/validation/bibliography/`.
- PostgreSQL `stateoftheart_testing`, HTTP fake, bloqueo de solicitudes inesperadas; suites de BD secuenciales. Sin migraciones en desarrollo/AWS.
- Validaciones DOCX/reportes anteriores conservadas en su documento histórico. Windows/simulación no acreditan Gemini real ni operación Linux.
- Revisión independiente comunicada por el responsable: tres bloques P4 y sus tres hashes coincidentes; cinco referencias consistentes en DOCX/HTML/JSON; metadatos manuales diferenciados; alternativa documental y escape HTML conservados. DOCX abierto y renderizado en LibreOffice. Paginación de referencias mejorable, aceptada sin cambios en este incremento.
- Gemini real permanece deshabilitado; sin permisos ni ejecuciones reales.

## Despliegue pendiente

- Aplicar una migración aditiva al desplegar este código; generar frontend y cachés mediante el procedimiento vigente. No hay backfill ni conversión automática de productos.
- Sin dependencias, variables, extensiones, credenciales o servicios nuevos. Requisitos PHPWord/almacenamiento privado de la base siguen vigentes.
- No desplegar el código nuevo sin las columnas. Conservar datos/columnas al revertir código; no eliminar snapshots.
- No se ejecutó despliegue. Aprobación y cierre mediante commit local autorizados; muestras, baseline, logs, secretos y evidencias privadas excluidos. No repetir pruebas funcionales aprobadas.

## Histórico

- [Estado previo a bibliografía](ESTADO_ANTES_BIBLIOGRAFIA_2026_11_28.md), [productos DOCX/reportes](DOCX_REPORTES_MVP.md).
- [Integración 2](INTEGRACION_CIENTIFICA_2.md), [integración 1](INTEGRACION_CIENTIFICA_1.md), [P1–P6](F2_5.md).
- [Despliegue manual frontend](DESPLIEGUE_FRONTEND_AWS.md).
