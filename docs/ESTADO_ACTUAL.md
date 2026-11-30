# Estado operativo de Stateoftheart

Actualizado: 30 de noviembre de 2026.
[Incremento vigente: sonda de discos](PREFLIGHT_EC2_SUPERVISADO.md).
[Integracion y correccion Unit anteriores](INTEGRACION_AWS_SUPERVISADA.md).
[Historial de conformidad](PRIMER_CORPUS_PRIVADO.md).
[Herramientas](HERRAMIENTAS_ENSAYO_SUPERVISADO.md).

## Prioridad definitiva

- Primer corpus autentico de siete PDF completo, verificable y evaluable, mas
  video de la interfaz. Los expertos solo reciben materiales exportados.
- Actualizar la plataforma AWS existente: misma BD, APP_KEY, storage persistente,
  Nginx/HTTPS/FPM/autenticacion y releases. Instalacion CLI separada sustituida;
  no segunda BD ni instalacion. Procesamiento exclusivo del responsable por CLI.
- Los 25 corpus siguen planificados; completarlos antes de entrega no se exige.
  Capacidad compartida 126/15000 y presupuestos intactos; R0+3150 pospuesto.

## Integracion y evidencia recibida

- Integracion ab081b7 y correccion Unit 8aa3466 publicadas en main; CI funcional
  de 8aa346688638da1da3709aeee2ac81809d056649 aprobado. Linux completo aprobado.
- Boundary 15/15, blocked 3/3, scientific 5/5 conservados. Workers y mecanismos
  de contencion no cambian; no repetirlos por corregir la sonda de discos.
- EC2: preflight PG/descendientes 90 s y 150 s aprobados; autoridad protegida y
  diario append-only bajo systemd aprobados segun responsable. Terminacion local
  no acredita cancelacion remota. Falta sonda de discos y prueba FPM nueva.
- Main parte de 8aa3466 para esta correccion, staging/commit local autorizados;
  sin push/CI/AWS. Ramas fuente y worktree experimental no se modifican.

## Correccion focalizada de almacenamiento

- preflight-storage web rechazaba su propio directorio: createLocalDriver crea
  la raiz inmediatamente (Laravel13.40/FlysystemLocal3.35.3), antes del is_dir.
- Se comprueban TODOS los destinos/descriptor antes de construir adaptadores;
  archivos/symlinks/preexistencias se rechazan. Verify tampoco crea raices faltantes.
- Worker exige descriptor completo con los tres discos y entradas canonicas,
  sin symlinks ni salidas previas. Cierra falso exito de descriptor vacio.
- Sin cambios en codigo productivo/config/contratos/permisos, workers o barreras.
  Se conservan controles negativos chmod, escritura parcial, locks, UID y modos.
- Regresion native preparada: scripts reales web -> worker distinto -> verify,
  raiz nueva/reutilizada, preexistencias parciales, descriptor y verify faltantes.
  Windows no acredita estos casos. Seleccion Ubuntu exacta en preflight.

## Herramientas e interfaz

- documents:import-corpus reutiliza CreateProject, UploadDocument/PdfProbe y
  metadatos normales; siete PDF, hashes/tamanos automaticos, sin run ni HTTP.
- scientific:export-corpus usa lectores verificados, originales/catalogo, DOCX,
  HTML/JSON, analisis y trazabilidad; evaluators separado de custody/cortes/recibos.
- trial-packet, firma offline, instalacion root-owned y trial-observe conservados.
- La web existente permite proyectos/PDF/bibliografia, progreso del mismo run
  CLI y descarga autenticada DOCX/HTML/JSON. Inicio real y limpieza quedan CLI;
  no cuentas de expertos ni nueva UI. Reutilizar propietario verificado actual.

## Validacion local

- Ocho pruebas/40 aserciones aprobadas: adaptadores reales, camino offline de
  tres discos/DOCX y paquetes prod, rechazo Windows antes de outputs, mas
  regresiones de discos/directorios privados. HTTP/BD de aplicacion no usados.
- PHPStan nivel 7 especifico de ambas sondas: cero errores. Pint/sintaxis PHP,
  formato/enlaces Markdown y diff aprobados.
- Unit/firmador anteriores 13/37 y combinada 72/217 vigentes, CI funcional luego
  aprobado. Omision esperada baseline privado bibliografico v1 conservada.
- No nueva conformidad Linux afirmada, ni suite completa repetida. Futuro push
  incluye tests/Support y puede disparar Linux full automatico; no duplicarlo
  manualmente. No se cambia workflow ni se crean scopes.

## AWS y bloqueos indispensables

- Release activa 8d8f31f, once migraciones. Candidata 5679e556 descargada en
  EC2; Composer/parche/requisitos aprobados, cinco migraciones pendientes.
  Necesita CI funcional y frontend del SHA final exacto (solo push/main).
- Ubuntu24.04.5/systemd255.4/PG18.7/PHP8.3.6 y recursos inspeccionados vigentes.
  www-data ya en runtime988; FPM activo con UMask0007; storage/locks2770/0660.
  Worker lee .env sin escritura en codigo/config/vendor/bootstrap/cache.
- Respaldo actualizado AES256 verificado y custodiado externamente en Windows;
  restauracion aislada previa conservada. Login/PDF historico aprobados.
- No usar nuevas cargas de web8d8f31f para el corpus: su mapa privado sigue
  0600/0700 (2700 heredando setgid), inaccesible al worker pese a grupo/UMask.
  Esperar activacion final y prueba nueva FPM/worker; no modificar current aqui.
- Conservar los dos PF_ROOT fallidos; nueva sonda usa TOKEN/raiz nueva. Ningun
  borrado/chmod de historicos ni repeticion PG/90/150 requerida por este fix.
- Politica bytes segun siete PDF reales, proyecto/cuotas/coste y capacidad disponible.
  Pin vacio, LINUX_OPERATIONALLY_APPROVED=false y allow_real=false conservados.
- Tras evidencia EC2, incremento de habilitacion separado con opt-in CLI protegido,
  luego aprobacion de primer permiso individual. Sin transporte general web.
- Publicacion, despliegue, migraciones, permisos y Gemini reales NO ejecutados.
