# Estado operativo de Stateoftheart

Actualizado: 29 de noviembre de 2026.
[Historico anterior](ESTADO_ANTES_INICIALIZACION_2026_11_29.md).

## Incremento autorizado y ramas

- Worktree separado stateoftheart-supervised-trial-tools, rama
  feat/supervised-trial-tools, base cc25a92823081598aa9dd45ba0fe9916e6d57d81.
  Implementacion, validacion y commit local autorizados; sin push/PR/integracion.
- fix/linux-boundary-conformance y su directorio quedan intactos en cc25a928.
  main permanece en 15d2b39615b660048e121b6503417f216df9e892.
- Correccion Flysystem cc25a928 aprobada; publicacion/CI por el responsable.
  No hay nueva evidencia Linux recibida en este incremento.

## Herramientas supervisadas

- [Procedimiento completo y firma offline](HERRAMIENTAS_ENSAYO_SUPERVISADO.md).
  trial-packet reutiliza trial-input, valida datos/fingerprint canonicos y
  exporta manifiesto v2 sin firma; sin admision, jobs ni HTTP.
- Firma Windows RSA-SHA256 con clave PKCS#8 cifrada fuera de repositorios/EC2,
  contrasena por stdin y aprobacion humana individual. Solo claves ficticias
  probadas. La firma live sigue bloqueada por la aprobacion Linux actual false.
- trial-observe consulta estados/cortes canonicos y verifica productos mediante
  servicios existentes. halt ante incertidumbre/vencimiento/inconsistencia;
  no interpreta exit=0 como exito ni acredita muerte SO/cancelacion remota.
- Instalacion administrativa y supervision por procedimiento acotado que
  reutiliza prepare, unidades, products, cleanup/--resume y cortes A/B.
  Un run activo; consentimiento individual; archivo integro antes del siguiente.
  No se crea otro coordinador, tabla, servicio ni dependencia.
- Plantilla de politica invalida por defecto: proyecto y max_input_bytes null.
  Revisar tamanos reales antes de aprobar techo comun para los 25 corpus de 7 PDF.
  No fijar ni ampliar el limite a partir del 1 MiB sintetico.
- 86/19/40: preparacion ideal 24 (31 con una operacion asincrona por PDF),
  ciencia 19, limpieza ideal 25. Preparacion extrema con doce lecturas por PDF
  y reserva C6 puede requerir 114; no se promete que 86 cubra ese extremo.
  Pacing, 375000 bytes/solicitud y 64 MiB logicos intactos.
- Capacidad GLOBAL por proyecto: 126 operaciones documentales/limpieza en
  15000 s, con reserva 40. Archivar permisos no la reinicia. Consultar capacidad
  antes de crear cada run; 25 recorridos ideales suman 1225 operaciones y una
  cota optimista de al menos 37 h 30 min solo por esa capacidad; no garantizar
  completar los 25 corpus en 48 h. No se modifica esta proteccion.
- issued_at se fija dentro de los cinco minutos posteriores a created_at,
  no se espera cinco minutos ni se renuevan ventanas al firmar.

## Evidencia y limites de validacion

- Windows, PostgreSQL stateoftheart_testing, sin suites concurrentes:
  SupervisedTrialPacketTest + SupervisedTrialToolsTest: 16 pruebas / 67 aserciones.
  Incluyen firma cifrada ficticia offline/CLI, compatibilidad del sobre con
  autorizacion existente, siete PDF, hashes/limites/negativos, propietario,
  salida exclusiva, ensayo previo abierto y cierre sin cortes rechazado.
- PHPStan nivel 7 de los tres archivos app nuevos: 0 errores; Pint y controles
  finales de sintaxis/formato documentados en el cierre del incremento.
- [Preflight EC2 exacto](PREFLIGHT_EC2_SUPERVISADO.md): nuevas sondas aisladas de
  almacenamiento entre UIDs y SO/PG, sin kernel, dotenv, jobs o HTTP real.
  Su sintaxis se verifica localmente; ejecucion nativa Ubuntu/EC2 PENDIENTE.
  No sustituyen el ciclo Laravel/recuperacion/recibos del CI Linux.
- No se repiten diagnosticos previos, los 52 casos Linux ni integracion completa
  cientifica fake. No se ejecuta CI desde este worktree.

## Conformidad Linux conservada y pendiente

- Incrementos 811b0d4/fa2d952 funcionalmente aprobados. Diagnostic 2/31 vigente.
  Boundary 46317628873/1, SHA 412034b: 10 aprobadas, 1 error, 4 pendientes,
  308 aserciones. Jobs documental/cientifico con 133/137 aserciones acreditados;
  fallo Flysystem corregido en cc25a928, aun pendiente su boundary.
- [Evidencia y correccion Flysystem](INICIALIZACION_LINUX_2026_11_29.md).
  Conservar capacidades vacias, identidades, codigo protegido, permisos privados,
  watchdog/cgroup, incertidumbre remota y protecciones de autoridad/diario.
- Tras boundary aprobado: blocked y scientific paralelos, mismo SHA, dos
  dispatch/runners/BD testing independientes. No full manual ahora. Full y CI
  funcional automaticos en main/PR intactos; no omitir fallos relevantes.
- Documental 90/105/120 y asercion 95; ciencia HTTP 10/120, job 150, lease 180,
  retry_after 210 y total 3600. Global y coordinadores P1-P6 sin cambios.
- [Ruta experimental](RUTA_EXPERIMENTAL_SUPERVISADA.md) aprobada; el procedimiento
  nuevo concreta su ejecucion para siete PDF y actualiza la preparacion EC2.
- LINUX_OPERATIONALLY_APPROVED=false, AUTHORITY_SHA256 vacio y allow_real=false.
  Diseno de opt-in/pin/configuracion preparado, NO implementado. Evidencia EC2
  antes de aprobar constante; candidata inactiva permite evitar activar dos veces.

## Estado EC2 recibido y acciones posteriores

- Ubuntu 24.04.5, systemd 255.4-1ubuntu8.19, PG18.7, PHP CLI/FPM8.3.6;
  extensiones/PCNTL/POSIX, cgroup v2 y ext4 confirmados por el responsable.
  RAM1.9 GiB (~1.4 disponibles), swap1 GiB sin uso, 25 GiB de disco libres.
- deploy1001, www-data33, worker999 y runtime988 creados. Worker sin login ni
  grupos adicionales; www-data aun no pertenece a runtime. No se han cambiado
  permisos compartidos/FPM/unidades/release activa 8d8f31f; once migraciones.
- Respaldo cifrado previo con checksum y restauracion DB aislada acreditados.
  Pendientes custodia externa y respaldo actualizado antes del despliegue.
- Instalacion de grupos/permisos/FPM/unidades, dependencias de la release,
  migraciones funcionales pendientes y preflight exigen autorizacion separada.
  No reconstruir la BD de aplicacion para pruebas. APP_KEY/storage persistentes.
- Pendientes: resultados CI, revision/integracion, preflight EC2, autoridad real
  offline, proyecto/cuotas/presupuesto/tamanos, pin/opt-in protegido, permiso
  individual y consentimiento de limpieza. No hay habilitacion real implicita.
- [Frontera existente](FRONTERA_EXTERNA_LINUX.md), [contrato integrado](ENSAYO_CIENTIFICO_GEMINI_2.md).
  OIDC/SSM/despliegue automatico pospuestos. Sin modificaciones AWS, migraciones
  fuera de testing, permisos reales, credenciales Gemini ni trafico real.
