# Estado operativo de Stateoftheart

Actualizado: 29 de noviembre de 2026.
[Historico anterior](CONFORMIDAD_Y_EJECUCION_PRIVADA.md).
[Detalle vigente: primer corpus privado](PRIMER_CORPUS_PRIVADO.md).

## Prioridad y ramas

- Prioridad: primer corpus autentico completo, verificable y evaluable.
  Los 25 corpus de siete PDF siguen planificados; completar los 25 antes de
  entrega ya no es requisito. Ampliacion de capacidad y R0+3150 pospuestos.
- Rama original fix/linux-boundary-conformance, base de esta correccion
  b01b8f12fbc510c1880eb05e27e18aae283d779d. Commit local autorizado; sin push.
  Main intacta en 15d2b39615b660048e121b6503417f216df9e892.
- Experimental feat/supervised-trial-tools intacta en
  8b28b4c759c3492fec3425b14df9c07bff64c661, worktree separado, sin integracion.
- P1-P6, prompts, modelos, schemas, validadores, presupuestos y tiempos intactos.
  Los expertos reciben productos externos; no necesitan acceso web/cuentas.

## Evidencia Ubuntu cotejada

- ZIP blocked: environment/observations/junit, SHA/workflow_sha/checkout
  cc25a92823081598aa9dd45ba0fe9916e6d57d81, run 46329492066/1,
  3 aprobadas/90 aserciones. failure-db-lock, query-db-lock y descendientes:
  cero supervivientes, backend ausente antes de liberar bloqueo artificial,
  sin intervencion de limpieza del observador. No equivale a cancelar Gemini.
- ZIP scientific: mismo SHA, run 46330498286/1, 4 aprobadas/1 fallo,
  97 aserciones. SQL y descendientes cientificos, recibo durable y deadline
  persistido aprobados. Sin recibo, expectativa 2 > 2 incorrecta detuvo el caso.
- Boundary previo 46323723630/1 sobre cc25a928: 11 aprobadas/1 fallo/3 pendientes,
  374 aserciones. Jobs inocuos doc/ciencia y discos privados acreditados;
  correccion de fixture mutable-code en b01b8f1 pendiente de boundary por operador.
- Ubuntu 24.04.5/systemd 255.4, PHP 8.3.37, HTTP fake. Linux false:
  ninguna de estas evidencias aprueba transporte ni conformidad EC2 completa.

## Correccion cientifica focalizada

- Produccion no cambia. Redelivery attempts=2 con tries=1 falla antes de handle;
  no incrementa generacion ni marca uncertain por si solo.
- Generacion inicial 2 permanece durante sending, terminacion y redelivery.
  Recover sin recibo: uncertain/interrupted, lease retirado, sin siguiente
  accion; generacion permanece 2. Un job g=2 tampoco puede reclamar uncertain.
- Recover con recibo elegible: response_recorded, generacion 3 para publicar
  sin HTTP. Se conserva solicitud reservada unica y consumo unico del diario.
- Native test captura cada fase, exige MaxAttempts, backend ausente, estados y
  generaciones exactos, job anterior sin transporte y recuperacion sin reenvio.
- Regresion local focalizada con DatabaseJob/Worker reales y HTTP fake;
  reloj de fixture acelerado. Ambos datasets aprobados en ejecuciones focalizadas;
  ultimo caso con recibo: 1 prueba/26 aserciones. No acredita 210 s Linux.
- Proximo CI sobre nuevo SHA: scientific; conservar boundary del responsable.
  Blocked y boundary no son afectados por estos cambios de pruebas. No repetir
  blocked/diagnostic/full. Scientific existente incluye cinco casos; no se
  modifica workflow ni se crean scopes. Automatismos main/PR intactos.

## Ejecucion privada y propuestas pendientes

- Release CLI privada aprobada conceptualmente: sin cambiar current publico
  8d8f31f. Mismo PostgreSQL, BD stateoftheart_experiment y rol acotado propios,
  storage/configuracion/caches privados y persistentes, unidades existentes.
- Drop-ins deben resetear WorkingDirectory/ExecStart/ReadWritePaths y entorno
  a SHA/rutas privadas; no dejar storage publico escribible. Autoridad conserva
  ROOT fijo /etc/stateoftheart/file-search-trial. Colas por run en BD aislada;
  locks bajo el runtime privado, una unica fuente activa por proyecto proveedor.
- No necesita actualizar frontend, Nginx, FPM, HTTPS, SMTP o cuentas de expertos
  para CLI. No tocar membresias/grupos del FPM publico por esta modalidad.
- Propuestas, NO implementadas: importador pequeno de siete PDF con servicios
  UploadDocument/PdfProbe/Gate/reglas normales y metadatos manuales; exportador
  pequeno con lectores existentes, DOCX/HTML/JSON, analisis, brechas/trazabilidad,
  PDF verificados, identidad corpus y custodia separada de evidencia privada.
- Especificacion de comandos, archivos futuros y preflight en
  [PRIMER_CORPUS_PRIVADO](PRIMER_CORPUS_PRIVADO.md). No nueva UI/API/coordinador.

## Bloqueos reales hasta el primer ensayo

- Recibir boundary y redelivery scientific satisfactorios. Integracion y
  publicacion de herramientas solo con autorizacion posterior.
- Instalacion/preflight privado EC2, rol/BD y migraciones privadas autorizadas;
  confirmar aislamiento real respecto de web, permisos/capacidades, cgroup y PG.
- EC2 ya inspeccionado por responsable: Ubuntu 24.04.5, PG18.7, PHP8.3.6,
  systemd255.4/cgroupv2/ext4, identidades existentes. Append/lectura/fsync y
  rechazo de truncado sinteticos acreditados; no repetir sin cambio de instalacion.
- Respaldo anterior con checksum/restauracion aislada aprobados; respaldo
  actualizado y custodia externa pendientes. Elegir/probar descarga privada.
- Aprobar ingesta/exportacion, preparar siete originales y metadatos; conocer
  tamanos para politica documental (no ampliar 1 MiB preventivamente), cuotas y coste.
- Capacidad 126/15000 y presupuestos actuales intactos; incertidumbre bloquea
  nuevos corpus/reenvios. Mantener un unico run y diario/permiso individuales.
- Pin vacio, LINUX_OPERATIONALLY_APPROVED=false y allow_real=false conservados.
  Habilitacion posterior a evidencia/aprobacion, luego permiso individual.
- Sin CI, AWS, migraciones reales, permisos ni Gemini desde Codex.
