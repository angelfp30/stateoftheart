# Estado operativo de Stateoftheart

Actualizado: 29 de noviembre de 2026.
[Procedimiento de corpus CLI](CORPUS_CLI_PRIVADO.md).
[Herramientas previas](HERRAMIENTAS_ENSAYO_SUPERVISADO.md).

## Incremento y ramas

- Worktree stateoftheart-supervised-trial-tools, rama feat/supervised-trial-tools,
  base 8b28b4c759c3492fec3425b14df9c07bff64c661. Implementacion, validacion,
  staging y commit local autorizados; sin push/integracion/CI/AWS.
- Main permanece en 15d2b39615b660048e121b6503417f216df9e892.
  Conformidad y su directorio quedan intactos en 3eb859e2420c07a4ef2f749520376364619e00b2.
- Prioridad: primer corpus autentico completo y evaluable de siete PDF.
  Los 25 siguen planificados, sin exigirlos para entrega. Capacidad acumulada
  y envolvente R0+3150 pospuestas; ningun presupuesto/limite se amplia.
- Release CLI privada aprobada conceptualmente; current publico 8d8f31f intacto.
  Sin actualizar frontend, Nginx, FPM, HTTPS, SMTP o cuentas de expertos.

## Comandos implementados

- documents:import-corpus: manifiesto sencillo + carpeta privada, propietario
  existente. Calcula SHA256/bytes, usa creacion normal, UploadDocument/PdfProbe
  real y metadatos existentes. Devuelve IDs/orden/hash/tamanos/total/recibo.
  No crea analisis, permisos, admisiones ni HTTP.
- Creacion de proyecto y actualizacion bibliografica se extraen a acciones
  compartidas con los controladores; mismas reglas, Gate, locks y transacciones.
- Claim exclusivo por propietario/corpus_id; progreso fsync privado. Un fallo
  parcial conserva IDs/archivos y bloquea reimportacion ciega; no borra datos.
- scientific:export-corpus: lectores ScientificProducts/ScientificResults y
  originales verificados contra snapshots. DOCX/HTML/JSON, P1/F2.4 por articulo,
  brechas/trazabilidad en reports, catalogo de siete PDF, identidad y SHA256SUMS.
- Paquete evaluators separado de custody (cortes, estado, recibos cifrados e
  ingesta). Diario/permiso completos se custodian administrativamente sin sudo
  para worker. Salida exclusiva, staging y publicacion atomica; no regenera.
- Por defecto solo gemini_live/live y tecnicamente completo. --allow-partial
  explicito conserva parcialidad; --fixture solo testing y etiquetado ficticio.
  No se presenta simulacion ni incompletitud como corpus autentico completo.
- Fuera de testing: guardas de BD/rol efectivos stateoftheart_experiment y rutas
  experimentales exactas; rechazan datos/runtime de web. Codigo y secretos fuera
  de escritura worker. Constantes Linux/pin/allow_real actuales intactas/cerradas.
- Propietario experimental mediante CreateNewUser normal, contrasena aleatoria
  no impresa, confirmacion y email sin verificar; sin correo ni FPM para CLI.

## Adaptacion privada

- Ejemplos de drop-ins document/science con WorkingDirectory/ExecStart al SHA
  privado, EnvironmentFile propio y reset de ReadWritePaths. No runtime publico
  escribible; plantillas originales y workers no se modifican.
- BD/rol aislados sobre PostgreSQL existente, storage/config/cache independientes
  y persistentes. Composer lock/parche, sin Node/build. No instalar nada ahora.
- [Preflight privado](PREFLIGHT_EC2_SUPERVISADO.md): deploy/worker como identidades
  distintas en sondas CLI; no cambios FPM ni www-data. PostgreSQL sintetico SOLO
  stateoftheart_testing y recursos nuevos, sin reconstruir la BD experimental.
- Mantener autoridad ROOT fijo y ledger root-owned/+a; reutilizar evidencia
  append/lectura/fsync/rechazo de truncado recibida salvo cambio que la invalide.
- Tras evidencia EC2 exigible, habilitacion/pin/opt-in requieren incremento y
  aprobacion posteriores; luego permiso individual, ciencia, productos y cierre.

## Validacion y evidencia

- Ingesta: ocho escenarios locales acreditados mediante selecciones focalizadas:
  siete PDF con parser real/metadatos/hashes, cuatro negativos, progreso parcial,
  propietario sin SMTP y rechazo de BD no experimental fuera de testing.
- Ultima seleccion de ingesta/guarda: 2 pruebas/52 aserciones aprobadas.
  Exportacion: 1 prueba/68 aserciones, siete documentos ficticios, parcial/completo,
  rechazo de simulacion por defecto, hashes, propietario, original corrupto y
  salida exclusiva; ningun HTTP nuevo por exportar.
- Regresion HTTP ProjectCrud/BibliographicMetadata: 56 casos acreditados entre
  ejecucion inicial y seis reejecuciones por manifest Vite ausente. Se reutilizo
  solo el manifest local ignorado; no se compilo frontend ni es requisito EC2.
- PHPStan nivel 7 de los siete app afectados: 0 errores; Pint, sintaxis PHP,
  formato Markdown y enlaces aprobados. Preexistente 8b28b4c: 16 pruebas/67 aserciones vigentes, no repetidas.
- HTTP fake, BD stateoftheart_testing y suites secuenciales. Windows no acredita
  permisos POSIX/systemd/cgroups ni proveedor real. No CI desde este worktree.

## Linux y pendientes para primer corpus

- Responsable informa boundary b01b8f1 aprobado: 15 pruebas, 422 aserciones,
  39.97 s. Blocked cc25a928 aprobado: 3 pruebas/90 aserciones.
- Scientific de 3eb859e pendiente del push/ejecucion del responsable. Esta rama
  no incorpora sus cambios ni toca workers, coordinadores o tiempos operativos.
- P1-P6/prompts/modelos/schemas/validadores cientificos intactos. Muerte local
  nunca acredita cancelacion remota; incertidumbre bloquea reenvio/otro corpus.
- Pendientes: CI cientifico, integracion autorizada, despliegue/preflight privado,
  rol/BD/migraciones autorizadas, siete originales/bibliografia, politica bytes
  con tamanos reales, cuotas/coste, autoridad real y permiso individual futuros.
- Respaldo previo restaurado aisladamente; actualizacion y custodia externa
  pendientes. Elegir/probar transferencia cifrada sin publicar materiales web.
- Sin permisos reales, Gemini, trafico real, cambios AWS o migraciones reales.
