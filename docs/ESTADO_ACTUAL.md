# Estado operativo de Stateoftheart

Actualizado: 29 de noviembre de 2026.
[Incremento vigente](INTEGRACION_AWS_SUPERVISADA.md).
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

## Integracion publicada y correccion actual

- Integracion ab081b7 y formato JSON 5679e556 publicados en main. Este incremento
  parte de 5679e55633d65bf6a8e517aa08bcd99aae833329 en main, solo pruebas/docs;
  commit local autorizado, sin push. Ramas fuente y worktree experimental intactos.
- Unico conflicto: este resumen. Historiales conservados con nota de decision
  posterior; las instrucciones activas apuntan a la instalacion compartida.
- Herramientas de ingesta/exportacion ahora exigen CLI production y BD/rol
  efectivos iguales a la conexion configurada, raiz releases/SHA y shared/storage
  existentes. Fuera de testing rechazan stateoftheart_testing. HTTP cerrado.
- Ejemplos de drop-in fijan SHA dentro de raiz existente; sin alterar unidades
  base, identidades, plazos, coordinadores, P1-P6, modelos, prompts o validadores.

## Evidencia operativa recibida

- Responsable confirma boundary 15/15, blocked 3/3 y scientific 5/5; ademas
  Linux Operational completo aprobado (~31 minutos). No repetir por este cambio.
- Preflight nativo EC2 90 s aprobado por responsable: Result=watchdog,
  ExecMainStatus=9, MainPID=0 y backend PG ausente antes de liberar holder.
  Preflight 150 s aun en curso; falta su resultado. No afirmar conformidad completa.
- Ninguna evidencia de terminacion local significa cancelacion remota.

## Fallo funcional y correccion Unit

- CI 5679e556: 1798 aprobadas, 13 fallidas, una omitida; 20147 aserciones.
  Los 13 fallos comparten config ausente en fixture de SupervisedTrialPacketTest.
- Archivo Unit heredaba PHPUnit puro; solo Feature recibe Tests/TestCase por Pest.
  Aislado aprovechaba app parcial del bootstrap (13/37), pero el teardown de una
  prueba Laravel anterior vacia el contenedor. Pareja causal reproducida: 22
  aprobadas + los mismos 13 errores. No defecto productivo del firmador.
- Correccion: Tests/TestCase explicito en ese archivo. CLI permanece sin cambios,
  con Container/Repository minimo propio; nueva guarda de subprocesos rechaza
  Application/Dotenv, bindings db/http/env y configuracion distinta de scientific.
- Corregido: 13 pruebas/37 aserciones en proceso nuevo; junto a ScientificProfile
  y ScientificClient, 72/217. Inspect/sign/verify ejecutados en procesos hijos.
- PHPStan completo de los paths configurados: cero errores; Pint, Markdown,
  enlaces y diff aprobados. Ningun cambio productivo ni repeticion de Linux.
- Omision esperada: BibliographyLegacyTest por baseline privado v1 ausente del
  checkout/CI. No se fabrica/versiona; falta JUnit final para cotejar su etiqueta.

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

- Ingesta positiva y rechazo de BD testing fuera de testing: 2 pruebas/52
  aserciones; desajuste de identidad efectiva de BD: 1 prueba/6 aserciones.
- Interfaz: tres regresiones existentes aprobadas (propietario/scope, inicio
  cerrado y productos parciales/completos con descargas); nueva lectura en
  production con inicio cerrado: 1 prueba/23 aserciones. Sin HTTP al consultar.
- La primera ejecucion de la nueva prueba fallo por omitir CSRF al dejar testing;
  corregida enviando token normal, sin desactivar middleware. Solo se repitio ese caso.
- PHPStan nivel 7 previo del helper adaptado: cero errores. Se retiro una comprobacion
  redundante del tipo string ya garantizado por la API; sin supresiones.
- Reutilizadas pruebas previas de exportacion 1/68, acciones HTTP 56 casos y
  herramientas de firma/supervision; no modificadas sus implementaciones.
- Pint y formato Markdown aprobados; enlaces locales de ocho documentos y
  sintaxis Bash de 23 bloques aprobados sin ejecutar comandos. Diff sin errores.
  No nuevas suites Linux ni ejecuciones de comandos AWS.
- Windows/HTTP fake no acreditan permisos POSIX, FPM, cgroups, EC2 o proveedor real.

## AWS y bloqueos indispensables

- Release activa 8d8f31f, once migraciones. Candidata 5679e556 descargada en
  EC2; Composer/parche/requisitos aprobados, cinco migraciones pendientes.
  Necesita CI funcional y frontend del SHA final exacto (solo push/main).
- Reutilizar Ubuntu24.04.5/systemd255.4/PG18.7/PHP8.3.6 y recursos inspeccionados.
  Worker/runtime ya existen; www-data necesita grupo runtime y UMask efectiva.
- Respaldo previo restaurado aisladamente; actualizar/custodiar externamente
  antes de cambios. Preflight sintetico FPM/worker, locks, discos, ledger,
  cgroups/PG y permisos efectivos: usar evidencia recibida sin reconstruir BD real;
  no confundir preflight 90 s aprobado con todos los controles acreditados.
- Politica bytes segun siete PDF reales, proyecto/cuotas/coste y capacidad disponible.
  Pin vacio, LINUX_OPERATIONALLY_APPROVED=false y allow_real=false conservados.
- Tras evidencia EC2, incremento de habilitacion separado con opt-in CLI protegido,
  luego aprobacion de primer permiso individual. Sin transporte general web.
- Publicacion, despliegue, migraciones, permisos y Gemini reales NO ejecutados.
