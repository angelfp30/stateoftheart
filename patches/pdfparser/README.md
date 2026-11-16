# Parche local de smalot/pdfparser 2.13.1

Corrección limitada al bloque bfrange de Font::loadTranslateTable(). Referencias:
[issue #832](https://github.com/smalot/pdfparser/issues/832) y
[PR #846](https://github.com/smalot/pdfparser/pull/846), consultados el 15 de noviembre de 2026.
La propuesta upstream permite el cierre compacto; este parche añade lectura
secuencial y comprobaciones de recursos y Unicode. No se presenta como una
versión oficial de la biblioteca.

## Instalación

No requiere plugins de Composer, GNU patch, Git en producción ni nuevas
dependencias. PHP aplica el diff unificado con contexto exacto y comprueba:

- Paquete instalado exactamente en 2.13.1, según composer/installed.json.
- SHA-256 de Font.php original o del resultado ya parcheado.
- SHA-256 del diff y del resultado antes de escribir.
- Escritura temporal junto al destino y publicación por rename.

composer install y composer dump-autoload ejecutan pdfparser:patch primero
en post-autoload-dump. Es idempotente. Una versión o contenido diferente
produce un código de salida 1 y no se modifica el destino.

Si se utiliza --no-scripts, es obligatorio ejecutar después:

    composer pdfparser:patch

El workflow tests contiene ese paso explícito antes de compilar o probar.
También funciona con --no-dev. El aplicador no carga Laravel, .env ni una
conexión a base de datos. --vendor-dir=PATH se utiliza para verificaciones
aisladas; la instalación normal usa vendor del proyecto.

## Cambios respecto del original

Se modifica únicamente el bloque bfrange; bfchar, códigos de espacio, filtros,
objetos, páginas y el resto de Font.php permanecen idénticos.

Un cursor consume fuentes y destino en orden. Acepta arrays completos,
destinos escalares, entradas adyacentes, cierres sin espacios, whitespace PDF
y comentarios. No reanuda búsquedas dentro de arrays defectuosos.

Antes de expandir exige fuentes de igual ancho, entre uno y cuatro bytes,
orden ascendente y un presupuesto disponible. Los arrays deben contener
exactamente un destino por código. Cada destino se valida como UTF-16BE:
conserva ligaturas y pares sustitutos completos; rechaza unidades incompletas
y sustitutos aislados. Para destinos escalares mantiene el incremento de la
última unidad UTF-16 del original, comprobando desbordamientos y cada resultado.

Los presupuestos acumulados por fuente son 65 536 asignaciones bfrange y
4 MiB de texto UTF-8 generado, incluso si se repiten rangos. La primera cifra
cubre un espacio de códigos completo de 16 bits; la segunda evita que
destinos largos multipliquen excesivamente el coste de la tabla. Las fuentes
de tres o cuatro bytes también se permiten dentro de ese presupuesto.
Son límites técnicos conservadores, no reglas de validez universal del PDF.
Se admite hasta 512 bytes UTF-16BE por destino. La validación del destino
escalar inicial también consume presupuesto textual, conservadoramente.

No se construye range() ni se convierte una ligatura hexadecimal completa
en un punto Unicode. Una infracción genera una excepción controlada sin
incluir texto ni rutas del documento. El inspector mantiene ese resultado
como inconcluso y no publica el archivo; no certifica corrupción.

Permanecen los límites externos: 128 MiB, 15 segundos, 16 MiB por stream
descomprimido y profundidad 128. No se reescriben PDF ni hashes; tampoco
se determina compatibilidad con Gemini/File Search.

## Mantenimiento

Font.php original y parcheado se identifican en manifest.json. No editar
vendor manualmente: el diff versionado y el aplicador son la fuente del
cambio. Para actualizar la biblioteca se debe revisar el defecto upstream,
recrear el parche y sus hashes si sigue siendo necesario y ejecutar las
regresiones. Nunca actualizar el manifiesto para aceptar contenido desconocido.

Las pruebas PdfBfrangeTest y PdfProbeTest utilizan exclusivamente PDF
sintéticos. PdfParserPatchTest prueba aplicación desde bytes originales,
idempotencia y rechazo de versión o contenido inesperados. El artículo de
reproducción permanece fuera del repositorio.

La biblioteca original conserva su licencia LGPL-3.0; consultar LICENSE.txt
de smalot/pdfparser. Este diff no reemplaza ni elimina sus avisos de licencia.
