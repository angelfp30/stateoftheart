# F1.1: prueba técnica de PDF y límites de carga

## Alcance

Prueba local sin rutas HTTP, modelos, migraciones, escritura en PostgreSQL ni integración con Gemini. No implementa F1.2. No introduce estados de análisis ni retención de documentos. La ausencia de texto recuperable nunca es un rechazo definitivo para File Search.

## Parser y dependencia

Se selecciona `smalot/pdfparser` 2.13.1, fijado en Composer. Es PHP y solo incorpora ese paquete: sus requisitos de extensiones y polyfill ya estaban disponibles. No se actualiza Laravel ni otra dependencia existente. Se instala sin scripts de aplicación.

El proyecto del parser declara mantenimiento limitado. Es un extractor con capacidad de lectura de objetos, no un certificador de conformidad PDF. No soporta todos los PDF cifrados. La versión 2.13.1 incorpora mitigaciones de recursión y descompresión, pero su documentación reconoce limitaciones residuales. Por ello se ejecuta en un proceso PHP separado con memoria, tiempo, descompresión por flujo y profundidad limitados.

Referencias primarias:

- [README y mantenimiento](https://github.com/smalot/pdfparser)
- [Versión 2.13.1 y límites conocidos](https://github.com/smalot/pdfparser/releases/tag/v2.13.1)
- [Configuración del parser](https://github.com/smalot/pdfparser/blob/v2.13.1/doc/CustomConfig.md)

`pdftotext` 4.00 de Git de Laragon se usa solo como contraste local. No se añade como dependencia ni se usa para declarar validez estructural: se observó que recupera texto de muestras truncadas y con xref incorrecto.

## Semántica del diagnóstico

El resultado JSON separa:

- `structure`: `valid_by_local_parser`, `invalid`, `inconclusive` o `not_checked`.
- `text_diagnostic`: `recovered`, `not_recovered`, `error` o `not_checked`.
- `reason`: código técnico sin texto ni rutas privadas.
- SHA-256, MIME detectado, bytes, páginas observadas localmente y cantidad de caracteres sin espacios.
- Tiempo del trabajo dentro del proceso hijo y máximo de memoria asignada por PHP, no memoria total del sistema ni tiempo completo de la solicitud.
- `gemini_processing=not_tested`, siempre.

`valid_by_local_parser` significa que pasó el preflight y pudo leerse con el parser probado. No certifica conformidad completa, ausencia de malware, calidad de texto ni capacidad de Gemini. Las páginas locales no se convierten en páginas de citas o evidencias del proveedor.

El preflight reconoce cabecera PDF, EOF y destino de startxref para tablas clásicas o un objeto de xref stream. No implementa un segundo parser propio. La ausencia de marcadores reconocidos, daños detectados y offsets fuera de lugar tienen códigos distintos. Los formatos que no se pueden resolver se marcan inconclusos; no se intenta repararlos ni alterar el archivo.

Si la estructura es legible pero no se obtiene texto, se mantiene su evaluación estructural. Si falla la extracción, el diagnóstico es `error`. Si falla el parser durante la lectura, hay cifrado no soportado, se supera el tiempo o se agota el proceso hijo, el resultado es inconcluso. No equivale a una declaración de corrupción ni a un rechazo definitivo para F2.

Un archivo vacío, un falso PDF, una muestra truncada sin EOF o un startxref incorrecto se reportan como inválidos por el defecto observado. Un archivo que supera el tamaño permitido se reporta con `structure=not_checked` y `reason=file_size_limit`: se distingue política de carga de validez del documento.

La herramienta no imprime ni almacena el contenido extraído, no sube archivos a servicios y no registra excepciones del parser que puedan incluir contenido sensible. No reserva hashes en una tabla ni cambia archivos: una interrupción se puede reintentar.

## Límites iniciales configurables

| Configuración                        | Valor inicial       | Aplicación en esta entrega                           |
| ------------------------------------ | ------------------- | ---------------------------------------------------- |
| `PDF_MAX_FILE_SIZE_KB`               | 10240 KiB, 10 MiB   | El inspector no analiza archivos mayores             |
| `PDF_MAX_FILES_PER_PROJECT`          | 50                  | Contrato para la futura carga; aún no hay proyectos  |
| `PDF_MAX_PROJECT_SIZE_KB`            | 256000 KiB, 250 MiB | Contrato para la futura cuota; aún no se aplica      |
| Archivos por solicitud               | 1                   | Contrato de carga secuencial para selección múltiple |
| `PDF_PROBE_TIMEOUT_SECONDS`          | 15 s                | Watchdog del proceso hijo                            |
| `PDF_PROBE_MEMORY_LIMIT_MB`          | 128 MiB             | Límite PHP del proceso hijo                          |
| `PDF_PROBE_MAX_DECODED_STREAM_BYTES` | 16777216, 16 MiB    | Descompresión por flujo                              |
| Profundidad del parser               | 128                 | Límite de anidamiento local                          |

Son límites operativos iniciales y revisables, no exigencias científicas ni límites de Gemini. La memoria acotada evita trasladar el límite de 2 GiB de carga de PHP al parser. Un PDF pequeño y muy comprimido puede superar los recursos de diagnóstico; eso no demuestra invalidez.

El cupo de 50 archivos y 250 MiB acota el uso de disco por proyecto en desarrollo; no se presenta como capacidad probada mediante cargas concurrentes. La aplicación futura deberá contar también reservas y borrados pendientes para evitar carreras. No hay mínimo de documentos en la creación o edición: la regla de cinco se verificará solo al iniciar análisis, fuera de F1.1.

En el PHP CLI de Laragon se observaron `upload_max_filesize=2G`, `post_max_size=2G`, `max_file_uploads=20` y `memory_limit=512M`. No se modificaron php.ini, `.env`, servidores ni puertos. Los límites propios no sustituyen la futura validación HTTP: habrá que aplicarlos al recibir archivos y coordinar límites de petición del servidor, especialmente cuando PHP descarte un cuerpo demasiado grande antes de Laravel.

## Reproducción

```sh
php tools/make_pdf_samples.php
php tools/pdf_probe.php storage/app/private/f1-1-samples/text.pdf storage/app/private/f1-1-samples/scan.pdf
php artisan test --testsuite=Unit
```

El generador crea exclusivamente muestras sintéticas privadas bajo `storage/app/private/f1-1-samples` y no sobrescribe las existentes. Los PDF y resultados locales no entran en Git. Los tests generan y retiran sus propias muestras en un directorio temporal exclusivo y no usan base de datos.

La sonda devuelve una línea JSON por archivo: código 0 cuando todos se abren localmente, incluso sin texto; 1 para invalidez o exceso de tamaño; 2 si existe un resultado inconcluso o un fallo técnico. Conservar ambos ejes del JSON: un código de proceso no es un juicio sobre Gemini. El submodo `--worker` es interno.

Se añaden dos referencias públicas al corpus local, sin incorporarlas al repositorio:

- [PDF de prueba W3C](https://www.w3.org/WAI/ER/tests/xhtml/testfiles/resources/pdf/dummy.pdf).
- [Artículo arXiv 1706.03762](https://arxiv.org/abs/1706.03762), descargado de su PDF público. No se conserva ni reproduce su texto en el informe.

## Resultados y limitaciones

Prueba realizada el 13 de noviembre de 2026 en el entorno local de F0. Corpus de 18 archivos: 16 sintéticos reproducibles y 2 PDF públicos. Los resultados JSON locales están en `storage/app/private/f1-1-samples/results.jsonl`, excluidos de Git.

| Muestra                                              | Resultado de estructura | Diagnóstico de texto / motivo                          |
| ---------------------------------------------------- | ----------------------- | ------------------------------------------------------ |
| Texto simple, comprimido y con acentos               | Leídos por el parser    | Texto recuperado                                       |
| Dos páginas                                          | Leído por el parser     | 2 páginas, texto recuperado                            |
| Imagen sin capa de texto y página vacía              | Leídos por el parser    | Sin texto recuperado; no son rechazados por ello       |
| PDF 1.5 con xref stream comprimido                   | Leído por el parser     | Texto recuperado; contraste Xpdf correcto              |
| PDF con actualización incremental                    | Leído por el parser     | Texto recuperado; contraste Xpdf correcto              |
| Cifrado Standard Security R2 con contraseña          | Inconcluso              | Cifrado no soportado; Xpdf también requiere contraseña |
| Falso PDF y archivo vacío                            | Inválidos               | Cabecera ausente / archivo vacío                       |
| Truncado sin EOF                                     | Inválido                | EOF ausente, aunque Xpdf recupera texto                |
| startxref apuntando al lugar incorrecto              | Inválido                | Offset incorrecto, aunque Xpdf recupera texto          |
| Flujo de 20 MiB comprimido en archivo de unos 21 KiB | Inconcluso              | Advertencia local de descompresión; texto no fiable    |
| Exactamente 10 MiB                                   | Leído por el parser     | Límite incluido, texto recuperado                      |
| 10 MiB más 1 byte                                    | No analizado            | Rechazo por tamaño, no por invalidez                   |
| W3C, 13264 bytes                                     | Leído por el parser     | 1 página, texto recuperado                             |
| Artículo arXiv, 2215244 bytes                        | Leído por el parser     | 15 páginas, texto recuperado                           |

Resultado global esperado del corpus mixto: código 2 por los casos inconclusos. No es un fallo del ensayo.

En la última ejecución, el artículo requirió aproximadamente 812 ms y 28 MiB de memoria PHP máxima asignada dentro del hijo. La muestra de 10 MiB requirió unos 101 ms y 16 MiB; su tamaño incluye un comentario largo y no representa un artículo complejo de ese peso. La muestra comprimida alcanzó 38 MiB y emitió advertencia. Estas medidas respaldan un punto de partida conservador, no una garantía de rendimiento ni capacidad bajo concurrencia. El límite de 15 s comprende también el arranque del proceso hijo, mientras que `duration_ms` mide solo su trabajo interno.

Los tests prueban además una frontera configurable de 2048/2049 bytes, timeout y reintento sobre el mismo archivo sin alterarlo, configuración inválida y archivo ausente. La restricción de descompresión se observa como advertencia del parser y se convierte en resultado inconcluso con diagnóstico de texto `error`; nunca se interpreta como ausencia confirmada de texto.

Composer añadió únicamente `smalot/pdfparser` 2.13.1, sin actualizar ni eliminar otros paquetes. La generación optimizada del autoload resultó excesivamente lenta; se detuvo solo el proceso de Composer de esta operación y se regeneró sin optimización mediante una copia temporal de la misma configuración, eliminada al terminar. No se modificó la opción definitiva del proyecto. La simulación inicial no instaló versiones previas del parser.

`composer validate --no-check-publish` valida el esquema y muestra únicamente la recomendación genérica contra versiones exactas: se conserva la versión exacta para reproducir esta prueba. `composer audit --locked` no notificó avisos de seguridad. Esto no elimina las limitaciones residuales publicadas por el autor del parser.

No se ha ensayado todo el espacio de PDF: firmas, formularios complejos, fuentes y codificaciones especiales, todas las variantes de cifrado y todas las estructuras incrementales requerirán más cobertura. Los resultados de unas muestras no se extrapolan a todos los artículos. Antes de la validación definitiva de carga se debe resolver cualquier resultado estructural inconcluso sin confundirlo con ausencia de texto. La procesabilidad mediante Gemini File Search corresponde a F2.
