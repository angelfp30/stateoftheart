# Compatibilidad PDF: alternativa Poppler acotada

Incremento local sobre f224c421fb027c529cfac04009fa357fa5ee51a1, 30/11/2026.
Para revision, sin staging/commit/push ni actuaciones AWS. No habilita transporte.
Estado recibido: ambos CI de f224c421,16 migraciones, validador de credenciales
nativas y FPM acreditados. No repetir esa historia como una nueva ejecucion.

## Diagnostico y alcance

Originales privados cotejados antes/despues por SHA256 y bytes. Smalot2.13.1 y
parche bfrange coinciden con lockfile/manifest; quedan intactos.

| Original                 |   Bytes | Paginas fisicas | Causa local                                                                           |
| ------------------------ | ------: | --------------: | ------------------------------------------------------------------------------------- |
| s41598-026-52757-4.pdf   | 8384889 |              21 | ASCII85-z valido rechazado antes de Flate en un stream auxiliar                       |
| electronics-15-00985.pdf | 1668397 |              18 | CambriaMath mapea0BE8 aD835 aislado; UTF8 no valido en pagina6                        |
| s41598-026-69363-z.pdf   | 3456872 |              21 | Pares UTF16 validos en bfchar/ActualText decodificados por unidades; paginas5-8,10-14 |

No son diagnosticos de corrupcion general ni advertencias de metricas de fuentes.
El inspector genera local_text_extraction_failed al fallar su normalizacion UTF8.
Antes, F2.4 normalizaba esas paginas a cadena vacia y perdia fragmentos presentes.

Evidencia independiente recibida (no ejecutada por Codex): Poppler25.06.0,
exit0/stderr vacio, UTF8 valido y paginas21/18/21. Caracteres80254/54115/82597;
UFFFD0/8/0, las8 sustituciones de Electronics solo en pagina6. No acredita la
version Ubuntu. PyMuPDF tambien fue informado por el responsable. El binario
local pdftotext es Xpdf4.00: incluso exit0/stderr vacio produjeron UTF8 no valido.
No se acepta como equivalente a Poppler.

## Implementacion y cierre

- PdfInspector conserva cabecera/EOF/xref/tamanos/hash/MIME y analisis Smalot.
  No hay alternativa para parser ausente, cifrado, excepciones de parseo, xref
  ambiguo/invalido, falta de paginas, recursos o warnings sin clasificacion.
- Dos elegibilidades: fallo PREG_BAD_UTF8_ERROR tras obtener paginas sin warnings;
  o el defecto ASCII85-z comprobado de esta incidencia. Un gzuncompress aislado
  NO basta: PdfCompatibilityFilters valida posiciones/grupos ASCII85, expansion
  limitada y zlib correcto; solo clasifica el warning correlacionado posterior.
  No cambia el resultado Smalot ni sus filtros, ni modifica los originales/vendor.
- PopplerPdfText exige pdfinfo/pdftotext genuinos, ambos con banner Poppler y la
  MISMA version; metadata no ambigua, sin cifrado y mismo numero de paginas que
  Smalot. Toda salida de error durante inspeccion/extraccion bloquea la alternativa.
  Exito de una utilidad por si solo nunca permite admitir un PDF.
- Texto UTF8 estricto, salida hasta min(decode_bytes,16MiB), separadores fisicos
  coherentes con paginas declaradas. Hash/tamano se cotejan otra vez al terminar.
  parser_version identifica s2.13.1+pVERSION; se conserva primary_reason y
  parser_warnings para no ocultar el diagnostico primario.
- UFFFD se conserva y cuenta; razon local_text_replacements. F2.4 compara SOLO
  segmentos separados por UFFFD, sin unir lados ni paginas. Una cita que contiene
  UFFFD no se acredita. Persisten los estados y criterios de atribucion anteriores.
- Texto recuperado no certifica exactitud cientifica ni reconstruye el simbolo
  perdido de Electronics. Una sustitucion no permite inferir una formula.
- _pages solo se utiliza internamente en F2.4; la sonda publica solo metadata,
  nunca texto, stderr nativo ni rutas privadas. Temporales0600 se eliminan.

## Limites nativos y compatibilidad del host

BoundedPdfProcess solo funciona en Linux CLI, UID real/efectivo/salvado/filesystem identicos, no root y capacidades
Inh/Eff/Prm/Amb cero. Verifica binarios y ancestros root-owned, no escribibles
por grupo/otros, sin setuid/setgid ni enlaces. Rutas fijas /usr/bin/.

Cadena sin shell: GNU timeout -> setpriv --no-new-privs -> prlimit -> herramienta.
El entorno heredado (incluido dotenv en ENV/SERVER) se elimina; solo LC_ALL=C y
PATH del sistema. Compilaciones PHP --enable-sigchild se rechazan para no usar
el camino shell alternativo de Symfony Process.

- Plazo absoluto compartido entre verificacion de versiones, pdfinfo y texto:
  hasta14s desde el inicio del inspector. PdfProbe conserva15s y transmite un
  presupuesto menor si su timeout configurado es menor. No se amplia ningun plazo.
- timeout tiene su propio temporizador/grupo aunque PHP sea terminado. SIGKILL
  y limpieza explicita del grupo en salida/error; no confiar solo en timeout PHP.
- Espacio virtual nativo128MiB duro, CPU finita y salida acotada sin buffering
  ilimitado; core dumps deshabilitados. memory_limit PHP solo no basta para un
  ejecutable nativo.
- RLIMIT_NPROC=1 duro bajo no-root/sin capacidades/NNP impide fork/clone del
  ejecutable, incluidos hilos. La prueba Ubuntu debe confirmar que el Poppler
  concreto funciona asi y que no quedan miembros vivos; si falla, no ampliar
  limites preventivamente ni declarar conformidad.
- Los workers existentes siguen dentro de sus cgroups y watchdogs90/150, sin
  cambio de protocolo, leases, retry_after, presupuestos ni autorizacion.
- Windows falla cerrado para el backend nativo. Las pruebas con dobles SOLO
  acreditan seleccion, contratos y tratamiento de incertidumbre, no limites Linux.

## Documentos ya almacenados

No hay migraciones ni cambios manuales de BD. F2.4 verifica hash/bytes y vuelve a
leer el original con el inspector compartido; no depende del diagnostico textual
historico guardado en documents. No duplicar ni reimportar esos dos documentos.
La marca de extraccion fallida anterior sigue siendo evidencia historica de la
version que inspecciono la carga, no una nueva certificacion del archivo.

Sin Poppler compatible, la admision mantiene el contrato previo de estructura
aceptada/texto fallido; F2.4 falla local_unverifiable y no inventa evidencia.
El PDF rechazado puede cargarse normalmente despues de desplegar/acreditar la
correccion. Los siete originales y el plan conservan sus hashes y bytes. Ningun
permiso se crea, renueva ni reutiliza automaticamente por este incremento.

## Instalacion minima propuesta: EC2 y CI

NO ejecutada por Codex. Requiere autorizacion administrativa del responsable;
no instalar ni actualizar toda la distribucion, Composer ni el framework.

```bash
sudo apt-get update
sudo apt-get install --no-install-recommends -y poppler-utils
/usr/bin/pdfinfo -v
/usr/bin/pdftotext -v
test -x /usr/bin/timeout
test -x /usr/bin/setpriv
test -x /usr/bin/prlimit
```

Ubuntu24.04 suministra poppler-utils; registrar version realmente instalada, no
presumir25.06.0 ni igualdad de resultados. timeout/coreutils y setpriv/prlimit de
util-linux normalmente ya existen: si falta alguno, revisar antes de continuar.
No instalar Xpdf, PyMuPDF, un servicio ni herramientas de reescritura del PDF.

CI: ambos workflows instalan poppler-utils antes de Setup Application y de sus
comprobaciones. La autorizacion explicita posterior sustituye la restriccion
previa; queda resuelto el rechazo automatico anterior. El paso falla si faltan
las utilidades nativas y registra ambos banners de identidad/version en el log.
Solo se incorpora este paso: triggers, permisos, scopes, limites operativos,
pruebas existentes y publicacion del frontend permanecen intactos.

Los diez casos nativos se recogen en el full operativo existente mediante
`selection=(tests/OperationalLinux)`, con rechazo de suite vacia, skips e
incompletos. El CI funcional conserva su seleccion Unit/Feature/Concurrency;
no duplica estos diez casos. La ejecucion Ubuntu sigue pendiente: la inclusion
estatica no acredita resultados nativos. El fallback clasifica mecanismos de
filtros/Unicode, nunca nombres de articulos ni hashes particulares; el hash de
stream solo correlaciona filtros del mismo stream y el del PDF verifica identidad.

En runner Ubuntu YA preparado y BD exclusivamente stateoftheart_testing:

```bash
APP_ENV=testing DB_DATABASE=stateoftheart_testing php vendor/bin/pest tests/OperationalLinux/PopplerPdfTest.php --fail-on-empty-test-suite --fail-on-skipped --fail-on-incomplete
```

La seleccion acredita binarios reales, ASCII85/Unicode, limites de memoria,
prohibicion de fork, plazo, salida y ausencia de miembros vivos. Se incorpora al
full existente por ubicacion del archivo; no es un nuevo scope. La version
nativa realmente comprobada queda en observations.jsonl, scenario
poppler-native-compatibility, dentro del artefacto existente, sin texto PDF. No ejecutar Pest
con --no-dev ni contra la BD de aplicacion EC2. Ambos CI automaticos del futuro
SHA publicado deben aprobar; no repetir manualmente la suite completa.

## Despliegue y acreditacion FPM, aun pendientes

1. Revisar/aprobar/publicar el SHA futuro y obtener sus CI/artefacto frontend.
   Mantener opt-in cerrado. Ambos CI del SHA publicado deben aprobar.
2. Instalar paquete autorizado y preparar la release por procedimiento vigente:
   Composer --no-dev, parche PDF verificado, misma APP_KEY/.env/storage. No hay
   migraciones nuevas; las16 ya aplicadas no se repiten por este incremento.
3. Comprobar el lector en candidata protegida bajo identidad worker y archivos
   privados legibles, con tres originales exactos. No imprimir texto ni copiar
   articulos a Git/artefactos CI. La sonda --worker no carga kernel/dotenv/BD/HTTP:

```bash
APP=/var/www/stateoftheart/releases/SHA_FINAL_APROBADO
PDF=/ruta/privada/ORIGINAL_COTEJADO.pdf
sudo -u stateoftheart-worker /usr/bin/timeout --signal=KILL --kill-after=1s 15s /usr/bin/php -d memory_limit=128M "$APP/tools/pdf_probe.php" --worker "$PDF" 10485760 16777216 128 14
```

4. Exigir hash/bytes identicos, paginas21/18/21, version p real y diagnosticos;
   conservar incertidumbres UFFFD. No exigir conteos de caracteres identicos
   entre versiones. Custodiar version y sondas junto al SHA y los hashes del
   corpus/run; no editar los diagnosticos historicos de documents. Acreditar tambien fragmentos de paginas antes afectadas y
   rechazo de fragmentos que atraviesen sustituciones; bajo mismo grupo/UID.
5. Activar release por procedimiento existente y comprobar carga FPM real con
   Gemini cerrado, privacidad/permisos y acceso worker al PDF nuevo. Cotejar
   metadatos/diagnostico del backend y no solo respuesta HTTP de la interfaz.
6. Registrar fpm_verified_release solo despues de ese control del SHA final.
   Pin, autoridad, permisos y opt-in no cambian por este fix; no habilitar trafico.
   No repetir contencion90/150 manualmente sin cambio causal. La nueva prueba
   nativa del fallback SI debe aprobar; heredar acreditacion vieja no basta.

## Resultados y limitaciones

Resultados Windows: seleccion de inspeccion/warnings/recuperacion F2.4 y backend,
73 pruebas/415 aserciones aprobadas; tres casos nuevos de metadata ambigua,3/3.
Carga HTTP focalizada PostgreSQL stateoftheart_testing:10 pruebas/60 aserciones
aprobadas. Selecciones distintas, no una supuesta ejecucion global unica. Tras
acotar el clasificador ASCII85 se repitieron los componentes afectados, no la
suite completa ni contencion90/150. PHPStan nivel7 y Pint/formato/diff aprobados.

Originales en Windows: las tres incompatibilidades se reconocen y se mantiene
fallback_reason=poppler_platform. No hay Poppler genuino ni limites Unix aqui;
no se presentan como recuperados. Hashes/tamanos siguen identicos. La evidencia
independiente25.06.0 se recibe, no se transforma en resultado del backend nativo.

Pruebas Ubuntu preparadas: filtros/pares/ActualText, limites/fork, deadline y grupo,
memoria/salida, binario ausente/no confiable, y muerte abrupta del PHP llamador con
plazo nativo independiente. No se ejecutaron; requieren paquete y CI/host aprobados.
Resultados e inventario se entregan en evidencia privada
integration-validation/poppler-fallback. No se presentan dobles ni las
comprobaciones independientes25.06.0 como acreditacion de Ubuntu24.04.
No se ha probado la muestra completa175PDF ni autorizado Gemini o un permiso real.
Semantica de referencia: [limites Linux](https://man7.org/linux/man-pages/man2/getrlimit.2.html)
y [GNU timeout9.4](https://github.com/coreutils/coreutils/blob/v9.4/src/timeout.c).
Las fuentes no sustituyen la acreditacion de los binarios concretos en Ubuntu.
