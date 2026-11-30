# Estado operativo de Stateoftheart

Actualizado: 30 de noviembre de 2026.
[Estado anterior versionado](ESTADO_ANTES_POPPLER_2026_11_30.md).
[Incremento actual: compatibilidad PDF](COMPATIBILIDAD_PDF_POPPLER.md).
[Habilitacion supervisada](HABILITACION_GEMINI_SUPERVISADA.md).

## Estado recibido y prioridad

- Primer corpus autentico completo/evaluable y video de la interfaz; 25 corpus
  planificados, su completitud antes de entrega no es requisito indispensable.
- Main publicado y desplegado: f224c421fb027c529cfac04009fa357fa5ee51a1.
  Responsable confirma ambos CI aprobados y las 16 migraciones aplicadas.
- Validador PHP de credenciales nativas y acreditacion FPM aprobados en EC2.
  Contencion90/150, autoridad, diario append-only, storage privado, APP_KEY y
  mecanismos actuales conservados. Gemini y ejecucion general siguen cerrados.
- Tres originales del corpus cotejados localmente por bytes y SHA256; no se
  modifican ni se incluyen en Git. Evidencia privada bajo integration-validation.

## Incidencia y correccion local para revision

- Smalot2.13.1 y parche bfrange siguen siendo principales; no cambio de lockfiles.
- PDF de8384889bytes: defecto ASCII85-z validado, no basta ignorar gzuncompress.
  Dos PDF almacenados: Unicode no valido por mapeo incompleto o pares UTF16.
- Poppler alternativo SOLO tras preflight y paginas Smalot, ante incompatibilidad
  reconocida. Errores estructurales, cifrado, excepciones y warnings ajenos cerrados.
- Clasificador pasivo comprueba ASCII85 y zlib acotados; no corrige datos ni
  modifica vendor. Poppler exige identidad genuina, versiones coincidentes,
  metadata no ambigua, paginas coherentes, UTF8 y stderr vacio.
- Admision y F2.4 comparten inspector. U+FFFD separa segmentos: no se elimina,
  ni se unen lados ni paginas; otros fragmentos verificables siguen utilizables.
- Linux CLI no root/capacidades, binarios root-owned fijos, sin shell/entorno
  secreto. timeout independiente,128MiB de espacio virtual,nproc1,CPU/salida
  acotadas y limpieza de grupo. Son nuevas garantias pendientes de prueba nativa.
- Sin nuevas tablas, migraciones, servicios, prompts, presupuestos ni permisos.
  Documentos ya almacenados se leen desde originales; diagnostico previo es
  historico. No reimportacion ni edicion manual de PostgreSQL.

## Evidencia y pendientes

- Regresiones Windows focalizadas y PHPStan: resultados finales en documento
  del incremento. No equivalen a ejecucion nativa Poppler/contencion.
- Comprobacion independiente recibida Poppler25.06: tres PDF UTF8 valido,
  paginas21/18/21; Electronics tiene8 U+FFFD solo en pagina6. No sustituye Ubuntu.
- Local solo Xpdf4.00: NO acreditado como Poppler. No instalarlo como sustituto.
- Falta instalar/acreditar poppler-utils en Ubuntu/CI segun procedimiento y
  ejecutar seleccion nativa, originales privados y FPM del SHA definitivo.
- Ambos workflows incorporan, bajo autorizacion explicita, poppler-utils antes
  de preparar la aplicacion, banners de version y comprobacion de utilidades.
  Solo cambia ese paso; triggers, permisos, scopes y frontend se conservan.
- CI funcional y full automaticos se mantienen; no repetir manualmente31min
  sin relacion causal. Operacional full incluira las nuevas pruebas nativas.
- Posterior publicacion/despliegue requiere autorizacion; opt-in por SHA solo
  despues de comprobacion FPM. No reabrir Gemini ni emitir permiso en este fix.
- Corpus mantiene hashes/tamanos originales, propuesta max_input_bytes30065728
  condicionada al cotejo AWS,86/19/40,126/15000 y restantes limites vigentes.
- Incremento local sin staging/commit/push. Codex no accede a AWS, migra ni envia HTTP.
