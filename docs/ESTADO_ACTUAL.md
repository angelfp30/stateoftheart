# Estado operativo de Stateoftheart

Actualizado: 27 de noviembre de 2026. [Fotografía anterior](ESTADO_ANTES_PRODUCTOS_2026_11_27.md).

## Punto de partida

- Integración científica completa publicada en `838f49943b818b00a1f6c98d2cb0ecf48cd30f90`; CI funcional aprobado según confirmación manual del responsable, sin consulta remota.
- Incremento DOCX/reportes y refinamiento aprobados manualmente. Autorizados staging y commit local con las dos correcciones documentales; sin push ni siguiente incremento.
- AWS mantiene despliegue manual; automatización y tres bloqueos operativos Linux siguen pendientes. Sin cambios de infraestructura ni CI/CD.
- Metodología: cinco áreas, 25 corpus de siete artículos, 175 artículos. Siete no limita funcionalmente la plataforma; mínimo cinco y máximo 50. Corpus aprobado de cinco PDF intacto.

## Productos científicos del MVP

- `ScientificResults` permanece como autoridad de los resultados persistidos P1–P6. No se repite análisis ni se envía HTTP para generar, leer o regenerar productos.
- DOCX desde P4 válido: Times New Roman 12, A4, márgenes 2,54 cm, interlineado 1,5 y espacio de cuerpo de 6 pt. Título/tema/cuerpo/referencias diferenciados, advertencias separadas y estados en español. Texto y citas P4 íntegros. SHA-256 y datos técnicos solo en reportes.
- JSON técnico y su contrato intactos. HTML científico autónomo en español con CSS propio, tablas y detalles: extracción C01–C09/evidencia, hallazgos, brechas, selección, usos P5, afirmaciones/fragmento/documento/página y cobertura P6. Datos técnicos inicialmente cerrados; referencias sin duplicar extracción. Escape de todo texto no confiable y sin scripts/recursos externos.
- APA 7 propuesto, pendiente de metadatos acreditados; marcadores internos intactos y alternativa documental/sintética por nombre archivado. C01 cubre país/contexto, pero en cinco y siete el país no está declarado. Revista y cuartil no están verificados ni forman parte de C01–C09. Diseño mínimo separado/versionado documentado, sin implementar persistencia, prompts ni consultas externas.
- Distribución experimental vigente: 25 estados del arte, cuatro expertos; uno aleatorio común para los cuatro y 24 repartidos entre seis parejas, cuatro por pareja. Son 52 evaluaciones individuales y 13 estados del arte por experto, sin evaluaciones adicionales por discrepancias. Evaluación externa; sin implementación en la plataforma.
- Solo indicadores persistidos; sin nuevas fórmulas, porcentajes, puntuaciones, PIB/TH o evaluación de expertos.
- `technically_complete` exige ejecución completa y resultados obligatorios válidos; no equivale a aprobación científica. Productos parciales identificados explícitamente; sin P4 válido no hay DOCX.
- Disco local privado `scientific_products`, sin URLs ni rutas públicas. Bundles aislados por ejecución/hash fuente/generación; manifiesto autenticado, SHA-256 y lock local. Reautoriza al leer y verifica fuente/archivos. Regeneración explícita conserva generaciones anteriores.
- No hay migración ni cambio de esquema: se reutilizan resultados PostgreSQL y se conservan metadatos derivados en manifiestos privados. Limpieza del store independiente de productos/historia.
- Sin interfaz, fichas, nuevos jobs, workers, colas o cambios retrospectivos P1–P6. Detalle: [DOCX y reportes MVP](DOCX_REPORTES_MVP.md).

## Validación y pendientes

- Refinamiento: **9/9 casos y 334 aserciones** de presentación/regeneración con cinco aprobados y siete técnicos; HTML unitario **2/2 y 41 aserciones**. Encabezado P4 precisado y repetido: 1/1 (43), sin sumar repeticiones. PostgreSQL testing, HTTP fake; sin suites de BD simultáneas. P1–P6 y JSON fieles, sin HTTP adicional. Evidencia base 11/11 conservada para invariantes intactas de propiedad, aislamiento y limpieza.
- Primer intento rechazado en bootstrap por PostgreSQL detenido, antes de operaciones destructivas. Se arrancó el clúster Laragon existente sin cambiar configuración; terminó su recuperación automática previa.
- PHPWord `1.4.0` y `phpoffice/math 0.3.0`, sin actualizar versiones previas. Plataforma local PHP `8.3.36` y extensiones aprobadas; Pint y PHPStan final sin errores.
- Muestras de cinco/siete regeneradas en `storage/app/private/scientific-products/samples/`; anteriores y logs del refinamiento en `validation/refinement/`, privados e ignorados por Git. Rutas/comandos/resultados en el documento del incremento.
- Autoload local regenerado sin scripts tras atascarse la optimización; la configuración Composer original permanece intacta. No se modificó el parche PDF existente.
- Gemini/File Search reales siguen cerrados; `processing_enabled=false`, contexto científico integrado exclusivamente testing.
- Revisión independiente comunicada por el responsable: cinco hashes PDF coincidentes, 15/15 fragmentos localizados en sus páginas, 45 registros de extracción consistentes, tres bloques P4 literales en DOCX y HTML legible/estructurado. Evidencia exclusivamente sintética; no acredita Gemini real. APA 7/metadatos acreditados se atenderán en un incremento separado antes de cerrar el MVP, aún no iniciado; proveedor real y operación Linux siguen pendientes.

## Impacto en despliegue

- Instalar lock actualizado con PHPWord; comprobar DOM, GD, JSON, XML, ZIP, XMLWriter y mbstring en CLI/PHP-FPM. No requiere Word, LibreOffice ni conversores.
- Nuevo disco privado en configuración: regenerar caché en un despliegue futuro autorizado; almacenamiento local persistente y temporal escribible por PHP. Respaldar resultados, archivos y clave de aplicación según operación existente.
- Sin migraciones, variables nuevas, servicios, infraestructura o CI/CD. No se ejecutó despliegue ni migración de desarrollo/AWS.
- Refinamiento sin requisitos adicionales a la base: desplegar PHP y regenerar explícitamente productos para aplicar la presentación; no se reescriben bundles anteriores automáticamente. Fuentes declaradas, sin incrustar. HTML más extenso por fragmentos/tablas; almacenamiento privado adicional, sin cuotas ni limpieza automática nuevas.
- Aprobación recibida; cierre mediante staging y commit local autorizados. Correcciones documentales validadas sin repetir pruebas funcionales aprobadas. Corpus, muestras, evidencias, logs y secretos excluidos. Sin push ni inicio del siguiente incremento.

## Histórico

- [Integración 2 y evidencia](INTEGRACION_CIENTIFICA_2.md), [integración 1](INTEGRACION_CIENTIFICA_1.md).
- [P1–P6 individuales](F2_5.md), [F2.4](F2_4.md), [F2.3](F2_3.md), [F2.2](F2_2.md).
- [Despliegue manual frontend](DESPLIEGUE_FRONTEND_AWS.md).
