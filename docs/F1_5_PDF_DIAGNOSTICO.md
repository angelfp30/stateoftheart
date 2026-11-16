# F1.5: corrección del inspector para arrays bfrange

## Estado y alcance

Parche autorizado e implementado sobre smalot/pdfparser 2.13.1. El artículo
de reproducción ahora se acepta con texto recuperado. El responsable confirmó
las pruebas manuales, aprobó funcionalmente F1.5 y autorizó un único commit.
La publicación y verificación de GitHub Actions quedan pendientes.

Se conserva toda la interfaz de carga múltiple y la lógica de almacenamiento
de F1.4/F1.5. No se incorporan dependencias, tablas, servicios externos ni
funcionalidades de F1.6. CONTEXTO_MAESTRO.md y los requisitos científicos no
se modifican.

## Causa comprobada

El original de 3 040 587 bytes agotaba 128 MiB en Font::uchr, invocado desde
Font::loadTranslateTable durante parseFile, antes de extraer texto. El worker
terminaba con salida 255, sin JSON. No era un timeout ni el límite de
descompresión o profundidad.

La expresión de bfrange exigía whitespace después del destino completo.
Ante un array seguido directamente por endbfrange, no reconocía la entrada
y buscaba coincidencias dentro del array. Una secuencia Unicode que representa
varios caracteres acababa interpretándose como un límite numérico de rango.
En el original aparecía así un rango falso de más de 438 mil millones de
asignaciones.

El antecedente oficial [issue #832](https://github.com/smalot/pdfparser/issues/832)
describe el mismo defecto. La [PR #846](https://github.com/smalot/pdfparser/pull/846)
propone hacer opcional el espacio final; estaba abierta cuando se consultó
el 15 de noviembre de 2026. Se utiliza como referencia, sin actualizar la
biblioteca ni presuponer una corrección oficial instalada.

## Parche acotado

Solo se sustituye el bloque bfrange de Font.php. El resto del archivo,
incluidos bfchar, códigos de espacio y operaciones de fuentes, conserva los
bytes originales.

Un cursor consume cada entrada y su array completo; nunca vuelve a buscar
supuestos rangos dentro del destino. Admite cierres compactos, entradas
adyacentes, whitespace y comentarios PDF. Comprueba ancho y orden de las
fuentes, número de destinos y UTF-16BE antes de aceptar el mapa. Conserva
ligaturas y pares sustitutos; no transforma una cadena Unicode compuesta
en un único entero.

Mantiene el incremento de la última unidad UTF-16 de los destinos escalares
del original, con comprobaciones de desbordamiento y Unicode válido.

Los presupuestos acumulados por fuente son 65 536 asignaciones bfrange
y 4 MiB de texto UTF-8 generado. Cubren un espacio completo de códigos de
16 bits y evitan multiplicaciones excesivas por destinos largos. También se
admiten códigos fuente de tres y cuatro bytes dentro de ese presupuesto.
Se comprueban los rangos antes de recorrerlos, incluidos rangos repetidos.
Los destinos tienen como máximo 512 bytes UTF-16BE.

Son límites técnicos, no una certificación universal de validez PDF. Una
entrada malformada o un presupuesto excedido provoca una excepción
controlada: el inspector devuelve inconcluso y no publica el documento.
No se admite el archivo por su extensión o cabecera.

Permanecen sin cambios: 15 segundos, 128 MiB por worker, 16 MiB por stream
descomprimido, profundidad 128 y las cuotas de 10 MiB, 50 documentos y
250 MiB por proyecto. Los originales y sus hashes se conservan.

## Instalación y mantenimiento

El diff, su manifiesto SHA-256 y las instrucciones se encuentran en
[patches/pdfparser](../patches/pdfparser/README.md). El aplicador
tools/apply_pdfparser_patch.php usa únicamente PHP y comprueba versión,
contenido original, integridad del diff y contenido resultante.

Composer ejecuta pdfparser:patch antes de los otros pasos de
post-autoload-dump. Si se utiliza --no-scripts se debe ejecutar
composer pdfparser:patch explícitamente, como hace ahora el workflow tests.
No se añade ningún plugin. No se modifican composer.lock ni package-lock.json.

Se verificó una reconstrucción aislada desde composer.lock con --no-dev,
sin copiar .env ni .env.testing. Se probaron el paso explícito usado por CI
y el hook automático. Composer reinstaló el paquete original en esa copia;
dump-autoload aplicó automáticamente el parche y produjo el hash esperado.
No fue necesaria una edición manual de vendor. La copia y los instrumentos
temporales se retiraron al finalizar.

Los finales de línea LF existentes permiten reproducir los hashes en Windows
y Linux. .gitattributes reconoce exclusivamente el espacio de contexto vacío
obligatorio del diff unificado; el resto de comprobaciones de espacios sigue
activo. Un contenido o versión desconocidos abortan sin sobrescribirlos.

## Resultado del artículo original

| Ejecución                 | Resultado             | Páginas | Texto     | Tiempo del worker | Pico   |
| ------------------------- | --------------------- | ------- | --------- | ----------------- | ------ |
| CLI                       | valid_by_local_parser | 20      | recovered | 632 ms            | 16 MiB |
| HTTP Laravel, puerto 8000 | valid_by_local_parser | 20      | recovered | 561 ms            | 16 MiB |
| HTTP Apache de Laragon    | valid_by_local_parser | 20      | recovered | 551 ms            | 16 MiB |

Los tres casos informan reason null, sin advertencias del parser y con
91 277 caracteres sin espacios. El SHA-256 antes y después coincide.
Los endpoints temporales de comprobación estaban restringidos a loopback
y nonce; se retiraron al terminar. No queda una ruta de diagnóstico pública
ni una copia pública del artículo.

La comprobación textual devuelve UTF-8 válido, cero caracteres U+FFFD y
1 274 apariciones de palabras comunes seleccionadas. Las regresiones
sintéticas comprueban además los valores Unicode exactos, incluidas ligaturas
y pares sustitutos. Se observaron dos caracteres C0 residuales en la extracción
completa: no se afirma fidelidad tipográfica ni equivalencia exacta con otro
extractor. No se registra el contenido completo, metadatos privados ni hash
del artículo.

Una comprobación adicional del servicio real UploadDocument, exclusivamente
en stateoftheart_testing y disco privado temporal, terminó en stored con
diagnóstico recovered y bytes iguales al original. El segundo envío fue
rechazado como duplicado, con un solo registro. La transacción externa se
revirtió y los archivos temporales se limpiaron.

Gemini/File Search continúa como not_tested. La lectura local no certifica
su futura procesabilidad.

## Pruebas y calidad

- Suite PHP completa: 244 pruebas aprobadas, 1313 aserciones, --fail-on-risky.
- Frontend: 30 pruebas aprobadas.
- PdfBfrangeTest comprueba arrays compactos, escalares, ligaturas, Unicode
  suplementario, comentarios, fuentes de cuatro bytes, presupuestos
  acumulados, desbordamientos, sustitutos inválidos y arrays malformados.
- PdfProbeTest exige aceptación del fixture compacto bajo los límites
  existentes; los casos hostiles permanecen inconclusos sin agotar memoria.
- Pruebas funcionales: almacenamiento íntegro del fixture corregido y rechazo
  sin reservas ni archivos para rangos adversariales.
- PdfParserPatchTest: aplicación desde bytes originales, idempotencia y
  rechazo de versión o contenido desconocidos sin sobrescribir.
- Continúan las regresiones de PDF falsos, truncados, xref incorrecto, cifrado,
  compresión, escaneados sin texto, autorización, cuotas, reservas,
  concurrencia, recuperación y carga múltiple.
- Identidad real de stateoftheart_testing verificada antes de las operaciones
  de prueba. La base estaba sin tablas al comenzar una comprobación aislada;
  se aplicaron únicamente allí las migraciones existentes, después del guard.
- Pint, PHPStan, tipos, formato y lint aprobados. Formato y lint con un worker,
  conservando todas las reglas.
- Compilación aprobada; se conserva el aviso opcional preexistente de fontaine.
- composer validate sin errores; conserva la advertencia por fijar la versión
  exacta del parser, decisión intencional para mantener el parche verificable.

## Interfaz y revisión manual

Se conservan Actualizar lista en la cabecera Documentos, la actualización
automática tras cada carga confirmada y la indicación contextual para revisar
la lista antes de reintentar una solicitud sin confirmación.

El listado distingue estructura aceptada con texto recuperado, sin texto
detectado, extracción local fallida y el rechazo por estructura inconclusa.
No se atribuye incompatibilidad con Gemini a un fallo local.

1. Desde un proyecto propio, cargar el artículo de reproducción. Debe llegar
   a Almacenado y aparecer con texto recuperado localmente.
2. Volver a enviarlo, también renombrado: debe explicar el duplicado.
3. Mezclar ese PDF con uno falso o truncado y otro válido: cada fila conserva
   su resultado y los válidos continúan.
4. Revisar Actualizar lista en Documentos y el aviso contextual tras una
   desconexión. Los archivos completados no deben reenviarse al reintentar.
5. Si se dispone de los otros artículos de la misma plantilla, repetir su
   carga. No se proporcionaron otros originales para esta reproducción.

## Limitaciones y estado del repositorio

El parche se mantiene localmente sobre la versión exacta 2.13.1; una futura
actualización requiere revisar upstream, hashes y regresiones. Los presupuestos
pueden dejar inconclusos otros CMaps legítimos muy grandes. El proceso aislado
mantiene su protección de tiempo y memoria ante limitaciones restantes del
parser; no es una certificación PDF completa ni un antivirus.

El cierre de F1.5 conserva sus cambios e incluye únicamente parche,
aplicador, integración Composer/CI, pruebas sintéticas y documentación. Los
24 archivos del estado final corresponden a este incremento y su estabilización.
.env, .env.testing, logs, documentos privados, temporales y compilaciones
continúan excluidos. No se incorpora ningún PDF al repositorio, ni se cambia
la configuración de Laragon o del servidor.

Se autoriza únicamente el commit de F1.5, incluido el parche y las correcciones
de interfaz. No se hace push ni se comienza F1.6. La ejecución real del workflow
en GitHub queda para cuando el responsable publique el incremento.
