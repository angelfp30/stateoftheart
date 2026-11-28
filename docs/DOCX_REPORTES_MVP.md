# Productos científicos del MVP: DOCX y reportes

> Decisión posterior definitiva, 28 de noviembre de 2026: [bibliografía mínima MVP](BIBLIOGRAFIA_MINIMA_MVP.md). Sustituye las propuestas históricas de APA 7, dossier por campo, bibliometría y tabla adicional de este documento. Se conserva este texto como evidencia del incremento anterior; el MVP usa cinco campos manuales opcionales y marcadores intactos.

## Autorización y alcance

27 de noviembre de 2026. HEAD inicial `838f49943b818b00a1f6c98d2cb0ecf48cd30f90`, árbol limpio. El responsable confirma publicación y CI funcional aprobado manualmente; no se consulta CI remoto. Autoriza DOCX y reportes desde resultados integrados persistidos, evaluación de PHPWord y muestras privadas. Sin staging, commit o push.

Se reutiliza la persistencia de [integración 2](INTEGRACION_CIENTIFICA_2.md). No hay migración, tabla, columna, nueva etapa, HTTP científico o modificación de P1–P6. Sin interfaces, rutas de descarga, fichas, infraestructura o CI/CD. Gemini real permanece cerrado; la orquestación simulada sigue restringida a testing.

## Contrato de productos

- `ScientificProductData` lee internamente mediante `ScientificResults`, con autorización del propietario actual, hashes y dependencias. No admite paquetes de resultados del llamador. Contrasta identidad P1 con los snapshots documentales, orden/identidad/hashes de bloques y hashes P5/P6 respecto de P4.
- El DOCX usa exclusivamente `writing_blocks` P4 técnicamente válidos. Conserva bytes de texto Unicode, orden, encabezados/párrafos, marcadores y reservas científicas. No interpreta contenido como HTML, campos Word, enlaces ni instrucciones. Rechaza texto no representable en XML, sin sustitución/truncamiento silencioso.
- Política de referencias para este MVP: marcadores internos `[D1]`, `[D2]`, etc., exactamente como P4, y catálogo de las fuentes utilizadas por nombre archivado; SHA-256 se conserva en reportes técnicos. No se incorpora un artículo por el solo hecho de pertenecer al corpus. No hay metadatos bibliográficos acreditados en los resultados vigentes: no se inventan autores, año, título editorial, DOI ni páginas. No se presenta este catálogo como bibliografía APA u otro estilo definitivo. Esa definición sigue pendiente según §7.1 del contexto maestro.
- Reportes estructurados JSON y HTML autónomo UTF-8, legibles/copiables: caracterización C01–C09, disponibilidad, hechos propuestos/aceptados y evidencia; hallazgos comparativos; brechas declaradas/inferidas; selección congelada; utilización P5; afirmaciones y cobertura P6; texto P4, fuentes y diario de disponibilidad.
- Se conservan los indicadores ya calculados `supported_count` y `candidate_count`, así como estados, advertencias, decisiones, intervalos/segmentos de cobertura y propuestas originales. No se calculan porcentajes de cobertura, PIB, TH, exactitud científica, ponderaciones, puntuaciones ni juicios de expertos.
- `technically_complete` exige ejecución completa, unidades completadas y P4/P5/P6 técnicamente válidos. Significa conformidad técnica simulada, nunca aprobación científica. Todos los productos declaran `semantic_review=required`, `scientifically_approved=false` y aviso de propuestas semánticas.
- Los resultados parciales llevan `availability=partial` y aviso visible en DOCX/HTML. Un P4 válido puede exportarse como producto parcial aunque falten/fallen P5/P6. Sin P4 válido no se genera DOCX; los reportes mantienen secciones ausentes como `null`, sin confundirlas con listas válidas vacías. Diagnósticos de fallo/incertidumbre P5/P6 y propuestas inválidas quedan identificados; P6 válido no convierte un P5 fallido en éxito global.
- Los reportes excluyen prompts, cuerpos de petición/respuesta y configuración/credenciales de transporte. Las fuentes, fragmentos, localizadores y páginas siguen privados. Una cita o vínculo no certifica verdad científica.

## Persistencia, identidad y recuperación

`ScientificProducts::generate($owner, $run, regenerate: false)` devuelve un manifiesto interno; `read($owner, $run, $name)` devuelve bytes verificados. Nombres admitidos: `state-of-the-art.docx`, `reports.json`, `reports.html`. Son servicios internos para una interfaz futura, sin endpoint ni URL pública.

Se usa el disco local privado `scientific_products`, raíz `storage/app/private/scientific-products/`, `serve=false`, ignorado por Git. Cada ejecución tiene un directorio por hash de los datos exportables y cada regeneración un UUID. El manifiesto `manifest.enc`, autenticado/cifrado con Laravel Crypt, vincula ejecución, hash fuente, generación, rutas fijas, tamaños y SHA-256. La lectura reautoriza y contrasta fuentes persistidas, manifiesto y todos los archivos, no solo el producto solicitado. No acepta rutas libres ni manifiestos aportados por el usuario.

Un lock local `flock` por ejecución serializa generación/lectura. La generación revalida propietario y fuente antes de publicar el manifiesto, último paso bajo lock. Una generación fallida no publica éxito. Los archivos de generaciones anteriores/inconclusas se conservan privados; no se introduce limpieza automática. Un manifiesto truncado o una modificación de archivo falla cerrado; la regeneración explícita puede repararlo desde resultados íntegros, sin repetir P1–P6.

No se requiere esquema nuevo: el estado científico permanece en PostgreSQL y los metadatos derivados se conservan en el manifiesto privado. La limpieza documental del store no elimina resultados ni productos. Los cambios de estado de una ejecución parcial producen otra identidad fuente, evitando reutilizar un producto parcial como completo.

## Validación y muestras

La pasada de la base técnica, previa al refinamiento, de `tests/Concurrency/ScientificProductsTest.php` aprobó **11/11 casos, 300 aserciones**, en 269316 ms, usando PostgreSQL `stateoftheart_testing`, corpus aprobado de cinco y siete documentos técnicos, HTTP fake y rechazo de peticiones inesperadas. No se solaparon suites de BD. Verifica estructura ZIP/XML del DOCX, contenido y orden exactos frente a P4, citas/referencias internas, encabezados, Unicode, caracteres XML, tabulaciones/saltos/espacios, indicadores/reportes frente a P1/P2/P5/P6, parciales tempranos/P4, fallos e incertidumbres P5/P6, propiedad, dos ejecuciones sobre los mismos documentos, fuentes/archivos/manifiestos alterados, regeneración sin HTTP y lectura/regeneración después de la limpieza simulada efectiva del store.

Los recorridos completos conservan **15/19 llamadas científicas simuladas**, respectivamente, sin llamadas adicionales al reutilizar o regenerar productos. Las filas P1–P6 permanecen idénticas. El oráculo aprobado se contrasta después de las respuestas; no se suministra al simulador.

Pint y PHPStan completo final aprobados; comprobación de plataforma Composer aprobada. `composer validate` confirma esquema/lock válidos y advierte sobre versiones exactas de PHPWord/PDFParser, fijadas deliberadamente para respetar versiones existentes. Formato Markdown, enlaces locales, UTF-8, exclusión Git de muestras y `git diff --check` comprobados al cierre. No se repiten suites generales de frontend, transporte o validadores científicos intactos.

El primer intento se detuvo en bootstrap porque PostgreSQL no estaba disponible; no ejecutó migraciones ni pruebas. Se conserva el log privado. El arranque del clúster local existente de Laragon inició recuperación automática de un cierre previo; no se cambió configuración ni se migró desarrollo.

Reproducción:

```powershell
$env:EVIDENCE_CORPUS_PATH = Join-Path $PWD 'storage/app/private/documents/trial-corpora/feedback-intro-v1-20261125'
php vendor/bin/pest tests/Concurrency/ScientificProductsTest.php --compact
Remove-Item Env:EVIDENCE_CORPUS_PATH
```

Las pruebas de cinco documentos consultan el oráculo aprobado únicamente después de la simulación, para contrastar evidencia/páginas de las afirmaciones persistidas. Siete documentos constituyen un escenario técnico, no un nuevo corpus aprobado ni un máximo funcional.

Muestras generadas y verificadas, privadas e ignoradas por Git, disponibles para revisión manual:

- `storage/app/private/scientific-products/samples/approved-five/state-of-the-art.docx`
- `storage/app/private/scientific-products/samples/approved-five/reports.html`
- `storage/app/private/scientific-products/samples/approved-five/reports.json`
- `storage/app/private/scientific-products/samples/seven-technical/`: mismos tres nombres.

Tamaños históricos de la primera presentación técnica, antes del refinamiento, sin contar duplicados de regeneración, manifiestos ni copias manuales:

| Escenario                                                                                                                                                                                                                                                                                                                                                                   | DOCX (bytes) | JSON (bytes) | HTML (bytes) |
| --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -----------: | -----------: | -----------: |
| Cinco aprobados                                                                                                                                                                                                                                                                                                                                                             |         8659 |       880214 |       961414 |
| Siete técnicos                                                                                                                                                                                                                                                                                                                                                              |         8590 |       594636 |       674282 |
| Los índices `samples/approved-five.json` y `samples/seven-technical.json` identifican los bundles originales por ejecución, fuente, generación y hashes. Las muestras son copias privadas de revisión producidas por testing; la BD desechable no conserva esas ejecuciones después de las pruebas. No constituyen análisis productivos ni acreditación del proveedor real. |

Evidencia completa, incluidos intentos invalidados y diagnósticos locales: `storage/app/private/scientific-products/validation/`.

## Impacto en despliegue

- Dependencia directa fija: PHPWord `1.4.0`; transitiva nueva: `phpoffice/math 0.3.0`. Composer lock conserva versiones previas. Licencia PHPWord LGPL-3.0-only. Requisitos oficiales: [instalación PHPWord](https://phpoffice.github.io/PHPWord/install.html); versiones/extensiones efectivas en el lock y `vendor/phpoffice/phpword/composer.json`.
- PHP del proyecto sigue `^8.3`; CLI local `8.3.36`. PHPWord exige DOM, GD, JSON, XML y ZIP; este generador requiere además XMLWriter y mbstring ya usados por la aplicación. Comprobación local de plataforma aprobada; verificar igualmente CLI/PHP-FPM en destino. No requiere Word, LibreOffice, Java, conversor PDF, binario ni servicio adicional.
- Despliegue futuro manual: `composer install` desde el lock; validar extensiones y regenerar caché de configuración por el nuevo disco. No se modifica CI/CD ni se ejecuta despliegue.
- Sin migraciones, variables de entorno, colas, jobs, scheduler o workers nuevos. Sin cambios de timeouts, transporte real o presupuestos científicos.
- Almacenamiento privado local persistente y directorios temporales PHPWord escribibles por el usuario de PHP; no crear symlinks públicos ni publicar `storage/app/private`. DOCX/reportes y generaciones conservadas consumen disco adicional; el presupuesto lógico de P1–P6 no representa tamaño total de estos archivos. No se fijan cuotas o políticas de retención nuevas.
- Conservar `APP_KEY` y respaldos privados de resultados/archivos según la operación existente. Una rotación de clave debe contemplar lectura de manifiestos históricos; un manifiesto no descifrable puede regenerarse desde resultados íntegros. No se exporta la clave.
- Las pruebas Windows/HTTP fake no acreditan apertura visual en Word/LibreOffice, proveedor Gemini real ni terminación del worker Linux. Persisten los tres bloqueos Linux previos y la revisión científica/bibliográfica externa.

## Refinamiento focalizado de presentación

27 de noviembre de 2026. El responsable revisó DOCX, HTML, JSON y este documento, aprobó la base técnica y solicitó refinar los productos antes del commit. Se conservan HEAD, JSON técnico, persistencia, orquestación y resultados P1–P6. No se añaden dependencias, prompts, consultas externas, migraciones, interfaz Vue ni rutas públicas.

### DOCX académico

Times New Roman 12, A4, márgenes de 1440 twips (2,54 cm), interlineado automático de 360 unidades (1,5 líneas) y espaciado del cuerpo de 120 twips (6 puntos) después del párrafo, sin espacio previo. Estilos separados para título centrado/negrita, tema en cursiva, encabezados, cuerpo justificado, advertencias con sombreado/sangría y referencias. No se encontró un contrato vigente que impusiera otro formato.

Los estados se presentan en español. Las advertencias científicas se separan de la síntesis. SHA-256, identidad interna de ejecución y datos técnicos permanecen en JSON/HTML desplegable; no se incorporan a la presentación académica. La identificación documental visible mantiene el marcador y el nombre archivado. El contenido científico P4, incluidos sus propios títulos, citas, Unicode, signos y reservas, sigue literal y en el mismo orden.

### HTML científico autónomo

`ScientificReportHtml` presenta resumen y advertencias, C01–C09 con nombres de campos, hechos aceptados/propuestas no aceptadas y evidencia, hallazgos comparativos, brechas y origen, selección/justificación P3, uso P5 por correspondencia y por fuente, afirmaciones con fragmento/documento/página P6, cobertura pendiente, síntesis, indicadores persistidos y diagnósticos. Las tablas y detalles desplegables no requieren JavaScript.

Los estados se traducen sin promover propuestas a verdad científica. Se conservan ambigüedad, uso no seleccionado, fuentes protegidas, resultados incompletos y cobertura semántica no verificada. Se distingue sección ausente de lista válida sin propuestas. Los datos técnicos y códigos originales quedan en detalles cerrados inicialmente; el JSON completo permanece separado y sin cambios contractuales. Las referencias HTML excluyen la extracción completa, aunque el JSON original conserve ese campo por compatibilidad.

Todo texto documental, nombres de archivo, tema, propuestas, notas y registros técnicos se escapa antes de insertarlo. No se interpretan etiquetas del contenido ni se interpolan URLs aportadas por el usuario. Solo hay navegación local entre secciones, CSS propio y fuentes del sistema: sin scripts, recursos remotos, dependencias frontend, fuentes descargadas o URLs públicas.

### Bibliografía y cobertura académica

APA 7 es una propuesta de estilo compatible con §7.1 del contexto maestro, cuya elección seguía pendiente. Su aplicación definitiva y la transformación visual autor–fecha requieren metadatos suficientemente respaldados. Este refinamiento conserva todos los marcadores internos sin transformarlos, porque `ScientificProductData` informa `bibliography_verified=false` y no existe un registro bibliográfico verificado en los modelos/migraciones vigentes.

Las fuentes actuales solo proporcionan identidad/nombre/SHA-256 y extracción/evidencia científica. P1 excluye explícitamente la bibliografía. Los PDF sintéticos incluyen autoría/año ficticios y ausencia de revista/DOI en sus fragmentos; esas frases no constituyen un dossier bibliográfico verificado y no se convierten automáticamente en referencias de publicaciones reales. La alternativa visible es «[D1] nombre archivado», con aviso de metadatos insuficientes o documento sintético. No se inventan ni completan autores, fecha, título, revista o DOI.

| Requisito        | Cobertura actual                                                                                      | Reserva o pendiente                                                                                                                                                    |
| ---------------- | ----------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| País del estudio | C01 conserva país/contexto literal y procedencia; el prompt distingue país del estudio de afiliación. | C01 es un campo combinado, no un atributo país garantizado. En los cinco aprobados y los siete técnicos el país no está declarado; no se deduce a partir del contexto. |
| Revista          | Fuera de C01–C09; corresponde a metadatos bibliográficos documentales separados.                      | Sin campo/registro bibliográfico verificado disponible para los productos. El corpus sintético no acredita una revista.                                                |
| Cuartil          | Clasificación externa por CiteScore Percentile de Scopus según el contexto maestro.                   | Sin percentil/año/categoría/fuente/fecha de consulta verificados. No se sustituye por SJR/SCImago ni se asigna Q1/Q2 por inferencia.                                   |
| Referencia APA 7 | Estilo propuesto compatible, condicionado a metadatos acreditados.                                    | No disponible como referencia bibliográfica definitiva. Se conserva la alternativa documental y trazabilidad internas.                                                 |

La elegibilidad de revistas Q1/Q2 corresponde a la muestra de investigación externa; no es una restricción general para cargar PDF o usar el MVP. No se añaden puntuaciones o fórmulas bibliométricas.

### Diseño mínimo histórico, sustituido por la decisión del 28 de noviembre

Para habilitar referencias APA 7 y registrar revista/cuartil de manera reproducible se propone un contrato de metadatos separado de P1–P6:

1. Dossier bibliográfico por documento identificado por SHA-256: tipo de fuente, autores en orden, fecha/año, título y, cuando proceda, revista/volumen/número/páginas y DOI. Cada valor debe conservar procedencia/localizador, estado de respaldo y responsable/fecha de comprobación. Los campos desconocidos siguen nulos; DOI y revista no se exigen a documentos que no son artículos.
2. Clasificación bibliométrica opcional e independiente: CiteScore Percentile, año, categoría, cuartil acreditado, fuente y fecha de consulta. Un año/categoría distinto no sustituye silenciosamente el dato histórico.
3. Snapshot inmutable por documento de ejecución. La opción mínima a evaluar es una tabla aditiva de metadatos por `run_document_id`, con dossier, clasificación y procedencia versionados; su implementación exigiría justificar y aprobar una migración. No se alteran snapshots ni resultados científicos existentes, ni se usa un nombre de archivo como título acreditado.
4. Primera vía: metadatos proporcionados y contrastados explícitamente por el responsable, sin consultas automáticas ni nuevos prompts. Una extracción asistida o consulta a Scopus sería otro cambio autorizado por separado, con contrato y credenciales/guardas propios.
5. Solo después de acreditar esos metadatos: renderer APA 7 según tipo de fuente y transformación exclusivamente visual de marcadores. Mantener un mapa marcador–documento–referencia, hashes y texto P4 original intacto; fuentes insuficientes/sintéticas conservan la alternativa documental.

Este diseño no concede autorización para crear la tabla, modificar prompts, registrar datos, añadir pantallas ni consultar APIs. La falta de metadatos se resuelve por ahora con disponibilidad explícita, sin bloquear estos productos del MVP.

### Validación del refinamiento

Selección afectada aprobada: **9/9 casos, 334 aserciones**, en 292006 ms, con corpus aprobado y siete técnicos, PostgreSQL `stateoftheart_testing` y HTTP fake. Comprueba XML/ZIP, fuente/tamaño, márgenes, interlineado y espacio de cuerpo, fidelidad literal y orden P4 en DOCX/HTML, referencias sin hashes ni bibliografía inventada, nueve secciones HTML con tablas/detalles, ausencia de etiquetas ejecutables o recursos remotos, parciales/fallos/incertidumbres y regeneración sin HTTP adicional. Los recorridos completos mantienen 15/19 llamadas científicas simuladas; el JSON corresponde a P1–P6 persistidos y las filas científicas permanecen idénticas al generar/regenerar.

Las dos pruebas nuevas de presentación HTML aprobaron **2/2 casos y 41 aserciones**, con contenido hostil, datos técnicos cerrados, referencias sin duplicación de extracción y reservas/estados incompletos. La expectativa del encabezado científico P4 se precisó al cierre y se repitió solo ese caso: **1/1 y 43 aserciones**. Es una repetición, no un caso adicional. Pint y PHPStan completo final sin errores; Markdown, UTF-8, enlaces locales, exclusión Git y diff comprobados al cierre.

No se repiten las pruebas de autorización/aislamiento/limpieza del repositorio de productos intacto: mantienen la evidencia previa de 11/11. No se ejecutan suites generales, frontend, transporte, coordinación ni validadores P1–P6 intactos.

Reproducción focalizada:

```powershell
$env:EVIDENCE_CORPUS_PATH = Join-Path $PWD 'storage/app/private/documents/trial-corpora/feedback-intro-v1-20261125'
php vendor/bin/pest tests/Concurrency/ScientificProductsTest.php --filter='persisted corpus products|early and P4-only|failed annotation|DOCX preserves' --compact
Remove-Item Env:EVIDENCE_CORPUS_PATH
php vendor/bin/pest tests/Unit/ScientificProductPresentationTest.php --compact
```

Muestras refinadas verificadas en las mismas rutas privadas indicadas arriba:

| Escenario       | DOCX (bytes) | JSON (bytes) | HTML (bytes) |
| --------------- | -----------: | -----------: | -----------: |
| Cinco aprobados |         8679 |       880214 |      1700061 |
| Siete técnicos  |         8529 |       594636 |      1020257 |

El HTML crece por las tablas, fragmentos y detalles consultables; no se trunca evidencia ni se cambian presupuestos científicos. Las generaciones y copias de revisión siguen consumiendo disco privado adicional.

Muestras anteriores conservadas en `storage/app/private/scientific-products/validation/refinement/before/`. Las rutas estables de `samples/approved-five/` y `samples/seven-technical/` se regeneran desde ejecuciones integradas de testing; no se importan los JSON anteriores como autoridad. Los logs nuevos quedan en `validation/refinement/`; `preview.*` es solo una previsualización no autoritativa, excluida de la evidencia de generación persistida.

### Impacto adicional en despliegue

Sin dependencias, extensiones, variables, esquema, servicios, infraestructura o CI/CD adicionales respecto de la base técnica. No se cambia el disco ni el formato JSON. La regeneración explícita actualiza DOCX/HTML y sus hashes sin repetir análisis ni HTTP; los bundles anteriores se conservan y no se actualizan por el mero cambio del renderer. No hay migración automática de artefactos.

Las fuentes se declaran por nombre y no se incrustan ni descargan. El servidor no necesita Word/LibreOffice o fuentes para rasterizar; el lector requiere Times New Roman o aplicará su sustitución local. Permanecen los requisitos PHPWord de la base y la verificación visual pendiente en Word/LibreOffice/navegador, además de la revisión científica, metadatos y operación Linux/proveedor real.

## Aprobación y cierre local autorizado

27 de noviembre de 2026. El responsable aprueba el incremento DOCX/reportes y su refinamiento tras revisar muestras, documentación técnica, los cinco PDF originales y las versiones actualizadas del Capstone y artículo JOTSE. Informa una revisión independiente del corpus sintético: SHA-256 coincidente de los cinco PDF, 15/15 fragmentos en sus páginas físicas, 45 registros de extracción consistentes, coincidencia literal de los tres bloques P4 con el cuerpo DOCX y HTML legible/estructurado. Esta evidencia es confirmación manual del responsable, no una nueva ejecución del agente ni acreditación de Gemini real.

Se autoriza staging y commit local exclusivamente del incremento, refinamiento y correcciones documentales: distribución externa de 25 estados del arte entre cuatro expertos (uno aleatorio común y 24 entre seis parejas, cuatro por pareja; 52 evaluaciones individuales, 13 por experto, sin discrepancias adicionales) en sección 10 de CONTEXTO_MAESTRO, y reparación de caracteres de la línea de AGENTS sobre avance científico simulado, sin cambiar sus reglas. Se preservan documentos históricos y no se modifica software en este cierre.

Se reutilizan las pruebas funcionales aprobadas; no se repiten. Validación de cierre exclusivamente documental: formato Markdown local, enlaces, UTF-8, coherencia aritmética de la distribución, diff y revisión de la lista exacta del índice, incluida su comprobación con `git diff --cached --check`. Se excluyen corpus, muestras, evidencias privadas, logs y secretos. Sin push ni despliegue.

APA 7 y los metadatos acreditados quedan para un incremento separado antes del cierre del MVP, todavía no iniciado. La aprobación de estas salidas sintéticas no acredita verdad científica ni operación del proveedor real. El impacto definitivo de despliegue permanece como se describe arriba: PHPWord 1.4.0/math 0.3.0, extensiones existentes verificadas localmente, disco privado persistente y configuración; sin migraciones, nuevos workers, infraestructura o CI/CD.
