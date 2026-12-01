# Estado operativo de Stateoftheart

Actualizado: 1 de diciembre de 2026. Correccion local focalizada sobre f344024.
[Historico anterior al incidente](ESTADO_ANTES_INCIDENTE_RUN_2_2026_12_01.md).
[Historico anterior al inicio web](ESTADO_ANTES_INICIO_WEB_2026_12_01.md).
[Compatibilidad Gemini y cierre run 2](INCIDENTE_RUN_2_COMPATIBILIDAD_GEMINI.md).
[Cierre run 1](CIERRE_ADMINISTRATIVO_RUN_1.md).
[Inicio web y supervisor nativo](INICIO_WEB_SUPERVISADO.md).

## Incidente cientifico run 3

- [Firmas Interactions, diagnostico y cierre normal](INCIDENTE_RUN_3_FIRMAS_INTERACTIONS.md).
- Base f344024 acreditada en AWS/CI segun responsable; siete PDF active, A conservado.
  Primera F2.4 fallo sensitive_payload_rejected/HTTP200 antes de guardar cuerpo/recibo;
  una reserva de19 consumida. Regla exacta y causa real no demostradas.
- Tratamiento solo de firmas Base64 en pasos documentados y envelopes validados;
  inspeccion de bytes decodificados, proteccion restante intacta y diagnostico saneado.
  Cuerpos originales, hashes, recibos, presupuesto y diario sin cambios de semantica.
- No reanudar run3. Cierre normal permite failed y B sin productos tras ausencia remota;
  conservar fallo y reserva. Observer mantiene scientific_review incluso tras cierre.
- Incremento local sin commit/push, AWS ni Gemini:152 unitarias/359 aserciones,
  116 regresiones/1101 y9 comprobaciones finales/238, todas aprobadas;
  Cierre final de siete/23 aserciones conserva A, fallo y reserva, genera B
  sin productos. Pint, PHPStan7 y formato correctos. CI funcional/Linux y frontend
  exacto se exigiran tras publicacion autorizada.

## Cierre administrativo run3 en revision

- [Procedimiento especifico](CIERRE_ADMINISTRATIVO_RUN_3.md): permiso expirado,
  limpieza parcial y una raiz documental pendiente. No aplicar D normal sin B.
- Intervencion independiente limitada a siete bindings; intentos durables, pacing,
  presupuesto y ausencia verificada. Importacion conserva ciencia, A, diario e historia;
  no produce B ni confirma la raiz antigua. El verificador comun habilita nuevo run
  CLI/web solo con archivo completo verificable y solicitudes administrativas contadas.
- Base a2e349a aprobo ambos CI segun responsable. Este incremento sigue local:
  sin publicacion, AWS ni Gemini; requiere sus propios CI funcional/Linux full.

## Release consolidada

- Correccion publicada: 71beff9bdba3f433eb745cbadd48895d65a93e31, sobre ce3deb72.
  Integra feat/web-analysis-orchestration en ca3dcc669dde3b338a1c883627bc1d5d1353d1a7.
  Su rama y worktree permanecen intactos; el merge se realiza en main.
- Unico conflicto: este resumen operativo. Ambas implementaciones conservadas.
  El verificador compartido de cierres usado por admision web comprueba ahora
  los archivos de incidentes 1 y 2; no acepta solo un marcador administrativo.
- Este agente no desplego ni emitio permisos reales. El responsable acredita
  f344024 en AWS; transporte y opt-ins individuales siguen cerrados por defecto.

## Compatibilidad e incidentes

- Excepcion solo para done ausente, error ausente y response con identidad de
  upload/documento valida y parent exacto. No acredita exito terminal.
- Conserva identidades provisionales; consulta operacion hasta done=true y luego
  documento STATE_ACTIVE. Conserva limites, pertenencia, C6 y limpieza.
- Run 1 cerrado segun responsable; conservar su expediente acreditado.
- Run 2: siete PDF, filas 34..42, raiz 38, incertidumbre 42, documento 8,
  tres solicitudes consumidas y diario secuencia 6. No reanudar cientificamente.
  Transporte cerrado y workers inactivos segun responsable; no inspeccionados aqui.
- close-run-two reutiliza el nucleo de cierre 1 sin alterar evidencia ni devolver
  presupuesto. Helper offline y procedimiento identifican solo sus recursos,
  acreditan ausencia e importan ocho solicitudes administrativas por separado.
  No fabrican finish confirmado, cleanup completed ni cortes cientificos.
- Sin nombre completo de operacion run 2 en fuentes locales revisadas. Inspector
  posterior comprueba campos persistidos; nunca reconstruir identificadores.
- Capacidad compartida conserva incertidumbres y reserva40. Ejemplo con ambos
  expedientes recientes y sin extras: 22 contadas, 64 ordinarias restantes.
  Recalcular con inspect real despues del cierre y antes de firmar otro corpus.

## Inicio web supervisado

- Run individual firmado RSA; FPM registra solicitud durable e idempotente,
  sin diario, credencial, transporte ni procesos. Propietario y corpus exactos.
- Una migracion aditiva: 2026_12_01_000001_add_web_request_to_analysis_runs;
  agrega web_requested_at y web_authorization_sha256 anulables. Ninguna tabla nueva.
- Supervisor finito root ejecuta solo systemd fijo; PHP como worker sin capacidades.
  Reutiliza daemons, C6/corte A, ciencia y productos. No recupera ni limpia solo.
- BindsTo individual detiene ambos workers ante perdida del supervisor. Parada
  documental esperada requiere misma InvocationID, PID0 y cgroup vacio.
  Watchdogs, leases, presupuestos, colas y barreras nativas permanecen iguales.
- Nuevo diario con ACL exacta antes de +a: worker puede leer/escribir y FPM no.
  Modo0660 con grupo runtime compartido no acredita aislamiento. Verificar hijo
  FPM real; no modificar diarios historicos ni credenciales para habilitar web.
- Via administrativa --one-job independiente; BindsTo solo en runs web nuevos.
  Preparar nuevo permiso de la release corregida tras cerrar/archivar run 3.

## Validacion y salida operativa

- Incidente: 248 casos locales distintos acreditados, PostgreSQL testing/HTTP fake;
  corpus siete C6/A/B con 45 solicitudes de preparacion y25 de limpieza, ciencia
  waiting cancelada sin enviar. PHPStan7, Pint y formato correctos.
- Web: 27 pruebas PHP/207 aserciones y11 frontend acreditadas previamente.
  Prueba nativa focalizada del SHA ca3dcc66 aprobada en GitHub Actions; no
  sustituye full del SHA consolidado ni preflight FPM/ACL en AWS.
- No repetir las 248 localmente. Suite web focalizada sobre la combinacion;
  workflows tests y file-search-linux-operational full sobre el SHA final.
  Exigir ambos verdes y frontend con ese mismo SHA antes del despliegue.
- Base f344024 desplegada y acreditada segun responsable. Pendientes actuales:
  cierre normal/custodia run3, capacidad disponible y nueva release acreditada;
  despues nuevo permiso offline y supervisor/ACL/drop-ins por corpus nuevo.
- Firma, transferencia, opt-in individual, armado y consentimiento de limpieza
  siguen administrativos. Sin resultados cientificos autenticos nuevos aqui.

## Correccion de fixture detectada por CI completo

El primer SHA consolidado 886a66c aprobo CI funcional y genero su frontend.
El full Linux aprobo 69/72 casos; los tres del supervisor fallaron antes de
iniciarlo: systemd-analyze rechazo por permisos el ejecutable temporal de /run.
La fixture usa ahora el ejecutable root-owned 0755 de la ruta de produccion,
ya instalado por CI, y comprueba identidad binaria antes de usar la plantilla
sin sustituir ExecStart. Conserva directorio temporal0700, todas las aserciones,
verificacion de unidades, ACL, BindsTo, SIGKILL y ausencia de procesos/cgroups.
No se modifican codigo productivo, watchdogs ni controles. Nueva publicacion
requiere full de ambos workflows y frontend del nuevo SHA; el artefacto de
886a66c no acredita esa revision posterior.

## Acreditacion de la release base

f344024109ecb32cb556c0b8e2e21f3774159360 aprobo finalmente ambos CI completos:
[funcional](https://github.com/angelfp30/stateoftheart/actions/runs/46600346731),
2002 PHP y55 frontend, una omision historica documentada;
[Linux full](https://github.com/angelfp30/stateoftheart/actions/runs/46600346748),
72 casos sin omisiones, incluidos supervisor web y ciencia.
Esta evidencia acredita la base, no el incremento local de firmas.
