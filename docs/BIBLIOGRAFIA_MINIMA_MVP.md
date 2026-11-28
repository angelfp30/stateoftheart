# Bibliografía mínima definitiva del MVP

28 de noviembre de 2026. Base: `2d7b4838b079d70f5378f81844660a60f724f5a7`, árbol limpio al iniciar. Publicación y CI funcional confirmados manualmente por el responsable, sin consulta remota. Implementación autorizada; sin staging, commit ni push.

## Decisión y alcance

Alternativa A aprobada como alcance bibliográfico definitivo del MVP. Título, autores como lista ordenada de nombres literales, año, revista y DOI: todos opcionales, proporcionados manualmente y sin verificación automática. No bloquean carga ni análisis. No se infieren datos desde nombres de archivo, PDF o Gemini.

Sin importadores CSV/RIS/BibTeX, bibliometría CiteScore/cuartiles, consultas externas, extracción bibliográfica por Gemini, comprobación individual por campo, historial detallado, múltiples tipos de publicación, APA 7, autor–año ni mapas de posiciones. La selección de los 175 artículos/25 corpus de siete se realiza externamente. Prioridad: síntesis científica, brechas y trazabilidad; interfaz de análisis/progreso/resultados e integración real continúan pendientes.

## Persistencia y edición

Una migración aditiva: `documents.bibliographic_metadata` y `run_documents.bibliographic_metadata_snapshot`, JSONB nullable, con comprobación PostgreSQL de raíz objeto o NULL. Sin nuevas tablas ni backfill; la migración solo se ejecutó en testing.

Objeto: `{title: string|null, authors: list<string>, year: int|null, journal: string|null, doi: string|null}`. Campos ausentes se completan con su ausencia explícita; conjunto vacío se guarda como NULL. Se rechazan claves desconocidas, estructuras/listas inválidas, autores no literales, caracteres de control, año no entero (1–9999) y DOI de sintaxis inválida. Máximos: título/DOI 500 caracteres, revista/autores individuales 300, hasta 100 autores. La validación sintáctica del DOI no verifica su existencia.

`BibliographicMetadata` comparte validación/composición, sin HTTP ni servicios bibliográficos. El listado existente incluye desplegable para guardar o eliminar; autores uno por línea, sin descomponer nombres. Muestra procedencia manual, ausencia de verificación y efecto solo en futuras ejecuciones. Errores de validación/red conservan entradas; borrado de metadatos solo vacía el formulario al confirmar éxito. No hay pantalla independiente.

Ruta PATCH autenticada, bindings acotados al proyecto, autorización del propietario y capacidad específica `updateBibliography`; no permite reemplazar el PDF. Solo documentos almacenados en proyectos disponibles. Reautoriza tras bloquear proyecto y documento dentro del lock físico existente. Ediciones concurrentes se serializan, sin historial de versiones ni fusión de cambios.

`CreateAnalysisRun` copia los metadatos dentro de la transacción y los locks existentes, después de resolver la idempotencia. No añade bibliografía al fingerprint científico ni a configuración/prompts/P1–P6. Un reintento idempotente conserva la ejecución original; una nueva ejecución puede congelar datos distintos con el mismo fingerprint científico. Los snapshots conservan la inmutabilidad de `RunDocument`. PDF distinto implica otro documento; sin herencia automática por nombre, DOI o hash entre propietarios.

## Productos y compatibilidad

El cuerpo P4 y marcadores [D1], [D2], etc. permanecen literales. Solo se enriquece el catálogo vigente de fuentes utilizadas. No se incluyen documentos por pertenecer al corpus. Si falta título se mantiene el nombre archivado como identificación documental; si no hay metadatos se conserva íntegra la alternativa actual.

DOCX/HTML/JSON comparten composición básica, sin promesa APA. Procedencia `user`, `bibliography_verified=false`, aviso de datos sin verificación automática. JSON v2 incorpora metadatos y texto de catálogo en referencias; extracción y secciones científicas intactas. Se valida todo snapshot antes de construir productos: una estructura alterada falla, no se sustituye silenciosamente por catálogo vacío.

Sin snapshots bibliográficos se reconstruye exactamente el paquete v1, incluidos orden de claves y textos contractuales históricos. Sus menciones antiguas a estilo pendiente son legado de compatibilidad, no autorización para APA. Con algún snapshot no vacío se usa v2. La edición del documento actual no altera esa elección. Las ejecuciones antiguas no adquieren bibliografía retrospectivamente.

`ScientificProducts` no se modifica: su hash fuente ya cubre el paquete exportable. Se mantienen autorización, cifrado/autenticación del manifiesto, hashes de archivos, locks, verificación del bundle y conservación de generaciones. Regenerar usa el snapshot y no repite ciencia ni HTTP.

## Evidencia y validación

Evidencia privada ignorada por Git: `storage/app/private/scientific-products/validation/bibliography/`.

Antes de cambiar servicios de productos se ejecutó la captura v1 con la implementación base: 1 caso aprobado, 6 aserciones. Conserva filas exclusivamente de testing/fixtures, bundle cifrado bajo clave sintética pública de prueba y referencia a la base en `legacy-v1.json`. La captura se eliminó del test final para impedir sobrescribir el baseline con código nuevo. `BibliographyLegacyTest` restaura esas filas únicamente en PostgreSQL testing y lee los tres archivos originales, sus hashes y manifiesto, incluso editando metadatos actuales. Sin baseline privado, la prueba se omite explícitamente; no lo fabrica en CI.

Comprobaciones finales (sin sumar repeticiones como casos nuevos):

| Selección / comando                                                                                                                                                                                                                                                                                                                                                          | Resultado                                                                                                                                        | Evidencia                            |
| ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------ |
| `vendor/bin/pest tests/Feature/Projects/BibliographicMetadataTest.php tests/Feature/Projects/DocumentUploadTest.php tests/Feature/Projects/OwnershipPolicyTest.php tests/Concurrency/BibliographyLegacyTest.php tests/Concurrency/BibliographyProductsTest.php tests/Concurrency/BibliographyConcurrencyTest.php tests/Unit/ScientificProductPresentationTest.php --compact` | 87 casos: 86 aprobados y una expectativa antigua del resumen documental pendiente de actualizar; 660 aserciones en esa pasada                    | `final-tests.log`                    |
| `vendor/bin/pest tests/Feature/Projects/DocumentUploadTest.php --filter='private document summaries' --compact`                                                                                                                                                                                                                                                              | Caso restante corregido y aprobado: 1/1, 22 aserciones. Espera 11 atributos, comprueba los dos nuevos y conserva ausencia de rutas/hashes/tokens | `summary-contract.log`               |
| `vendor/bin/pest tests/Concurrency/ScientificProductsTest.php --filter='products reject other owners                                                                                                                                                                                                                                                                         | DOCX preserves headings' --compact`                                                                                                              | 2/2, 54 aserciones                   | `product-regression.log` |
| `npm run test:frontend`                                                                                                                                                                                                                                                                                                                                                      | 44/44, incluidos los cuatro casos nuevos; harness de proyecto adaptado a la nueva dependencia                                                    | `frontend-regression-final.log`      |
| `npm run types:check` y `npm run build`                                                                                                                                                                                                                                                                                                                                      | Aprobados; build 3607 módulos. Aviso del plugin de fuentes sobre optimización opcional, sin añadir dependencias                                  | `build.log` y salida de herramientas |
| `vendor/bin/pint --dirty --test` y `vendor/bin/phpstan analyse --no-progress --error-format=table`                                                                                                                                                                                                                                                                           | Aprobados; PHPStan cero errores                                                                                                                  | Salida de herramientas               |
| `vp fmt <cinco archivos frontend> --check --threads=1` y `vp lint <mismos archivos> --threads=1`                                                                                                                                                                                                                                                                             | Aprobados                                                                                                                                        | Salida de herramientas               |

La selección cubre copia e idempotencia fuera del fingerprint, edición posterior y nueva ejecución, inmutabilidad, aislamiento, HTTP adicional prohibido, P4 literal en XML, regeneración sin cambios científicos y rechazo de snapshots inválidos. El caso v1 usa los tres archivos anteriores sin regenerarlos con código nuevo. No quedan fallos de los casos seleccionados.

`vp check` global concurrente con el build agotó memoria en workers de formato antes del análisis. Su opción `--no-fmt` también fue rechazada por el wrapper local. Se completaron las comprobaciones equivalentes con formato/lint focalizados secuenciales (un hilo), TypeScript y build; sin cambiar configuración. El primer lint directo no llegó a ejecutarse porque expiró la revisión automática de permisos; el único reintento aprobó.

Archivos/componentes: migración `2026_11_28_000001_add_bibliographic_metadata.php`; modelos `Document`/`RunDocument`; `CreateAnalysisRun`; `DocumentPolicy`; controladores `DocumentController`/`ProjectController`; request `UpdateBibliographicMetadataRequest`; helper `BibliographicMetadata`; ruta PATCH; `DocumentBibliographyForm.vue`, `Show.vue`, tipos documentales; `ScientificProductData`, renderers DOCX/HTML y pruebas focalizadas. `ScientificProducts`, contratos científicos, transporte, dependencias e infraestructura sin modificaciones.

La primera pasada de edición rechazó correctamente datos inválidos, pero varias aserciones comparaban el orden de claves JSONB; se corrigió la comparación de objetos. El primer fixture de concurrencia pidió simulación sin sus permisos de testing; se corrigió a configuración cerrada predeterminada y aprobó 1/1, 7 aserciones. El harness Vue se amplió con los métodos DOM mínimos requeridos por v-model; los cuatro casos del formulario aprobaron.

Muestra privada ficticia: `storage/app/private/scientific-products/samples/bibliography-fictional/`, archivos `state-of-the-art.docx`, `reports.html`, `reports.json`. Títulos/autores/revista identificados como ficticios; DOI omitido. Corpus y ciencia simulados. No constituye evidencia científica real ni verificación del proveedor.

## Despliegue y límites

En un despliegue futuro autorizado: aplicar la única migración aditiva con procedimientos existentes, desplegar código/frontend y regenerar caché de rutas si corresponde al procedimiento habitual. Sin nuevas dependencias, variables, extensiones, credenciales, workers, servicios, infraestructura o CI/CD. No ejecutar rollback destructivo para revertir código: conservar columnas y snapshots.

Antes de desplegar, respaldar PostgreSQL y almacenamiento privado según operación vigente. Desarrollo/AWS siguen sin migrar en este incremento; no abrir la aplicación nueva contra esquema anterior. No convertir ni regenerar bundles históricos automáticamente.

Gemini real permanece cerrado; pruebas con HTTP fake y rechazo de solicitudes inesperadas. Windows/fixtures no acreditan proveedor real ni terminación Linux. La apertura visual en LibreOffice fue confirmada posteriormente por el responsable en la revisión independiente de cierre. Tres bloqueos Linux conocidos fuera del encargo. Interfaz científica completa e integración/pruebas reales siguen pendientes. Incremento aprobado; siguiente incremento requiere autorización independiente.

## Aprobación y cierre local

El responsable revisó este documento y las tres muestras privadas de `bibliography-fictional` y aprobó el incremento y su alcance como definitivos del MVP. Revisión independiente comunicada por el responsable, sin repetir pruebas funcionales:

- Tres bloques P4 coinciden literalmente entre JSON y DOCX, junto con sus tres hashes de contenido.
- Cinco referencias consistentes entre DOCX, HTML y JSON.
- Metadatos manuales diferenciados de resultados científicos y alternativa documental conservada.
- Escape correcto de caracteres de prueba en HTML.
- DOCX abierto y renderizado en LibreOffice.

La paginación de las referencias es mejorable, pero se acepta sin modificaciones en este incremento. No se introducen cambios de implementación en el cierre.

Autorizados staging y commit local del código, pruebas públicas y documentación del incremento. Excluir muestras, fixtures privadas, baseline v1 privado, logs, secretos y demás evidencias. Verificar lista exacta y `git diff --cached --check` antes del commit. Sin push, despliegue ni siguiente incremento. Gemini real continúa deshabilitado.
