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

## Integracion local

- Rama integrate/aws-supervised-trial desde conformidad 3eb859e2420c07a4ef2f749520376364619e00b2,
  fusionada con herramientas 0689e03502a56ceedc6a187c1fcc12f2f299744a.
- Main permanece en 15d2b39615b660048e121b6503417f216df9e892. Referencias de ambas
  ramas fuente conservadas; worktree experimental intacto. Sin push/PR/CI/AWS.
- Unico conflicto: este resumen. Historiales conservados con nota de decision
  posterior; las instrucciones activas apuntan a la instalacion compartida.
- Herramientas de ingesta/exportacion ahora exigen CLI production y BD/rol
  efectivos iguales a la conexion configurada, raiz releases/SHA y shared/storage
  existentes. Fuera de testing rechazan stateoftheart_testing. HTTP cerrado.
- Ejemplos de drop-in fijan SHA dentro de raiz existente; sin alterar unidades
  base, identidades, plazos, coordinadores, P1-P6, modelos, prompts o validadores.

## Evidencia operativa recibida

- Responsable confirma boundary b01b8f1: 15/15, 422 aserciones, 39.97 s.
- Blocked cc25a928: 3/3, 90 aserciones, run 46329492066/1 con artefactos cotejados.
  Backend PG ausente antes de liberar bloqueo, sin procesos supervivientes.
- Scientific 3eb859e: 5/5, confirmacion nueva del responsable; faltan aqui ID/run
  y artefactos finales para cotejo independiente. Sustituye el antiguo 4/5.
- Se conserva arquitectura de workers. No repetir scopes manualmente por esta
  integracion; CI funcional y Linux completo automaticos main/PR intactos.
- Ninguna evidencia significa cancelacion remota ni conformidad efectiva EC2.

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
- PHPStan nivel 7 del helper adaptado: cero errores. Se retiro una comprobacion
  redundante del tipo string ya garantizado por la API; sin supresiones.
- Reutilizadas pruebas previas de exportacion 1/68, acciones HTTP 56 casos y
  herramientas de firma/supervision; no modificadas sus implementaciones.
- Pint y formato Markdown aprobados; enlaces locales de ocho documentos y
  sintaxis Bash de 23 bloques aprobados sin ejecutar comandos. Diff sin errores.
  No nuevas suites Linux ni ejecuciones de comandos AWS.
- Windows/HTTP fake no acreditan permisos POSIX, FPM, cgroups, EC2 o proveedor real.

## AWS y bloqueos indispensables

- Release activa recibida 8d8f31f, once migraciones. Candidata requiere cinco
  nuevas migraciones tras respaldo/autorizacion; Composer PHPWord/Math del lockfile
  y parche PDF. Frontend de CI aprobado del SHA final exacto (solo push/main).
- Reutilizar Ubuntu24.04.5/systemd255.4/PG18.7/PHP8.3.6 y recursos inspeccionados.
  Worker/runtime ya existen; www-data necesita grupo runtime y UMask efectiva.
- Respaldo previo restaurado aisladamente; actualizar/custodiar externamente
  antes de cambios. Preflight sintetico FPM/worker, locks, discos, ledger,
  cgroups/PG y permisos efectivos pendiente en EC2, sin reconstruir BD real.
- Politica bytes segun siete PDF reales, proyecto/cuotas/coste y capacidad disponible.
  Pin vacio, LINUX_OPERATIONALLY_APPROVED=false y allow_real=false conservados.
- Tras evidencia EC2, incremento de habilitacion separado con opt-in CLI protegido,
  luego aprobacion de primer permiso individual. Sin transporte general web.
- Publicacion, despliegue, migraciones, permisos y Gemini reales NO ejecutados.
