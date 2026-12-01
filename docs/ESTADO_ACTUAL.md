# Estado operativo de Stateoftheart

Actualizado: 1 de diciembre de 2026.
[Estado anterior](ESTADO_ANTES_INICIO_WEB_2026_12_01.md).
[Incremento actual: inicio web supervisado](INICIO_WEB_SUPERVISADO.md).

## Estado recibido

- Main publicado ce3deb72eb1fbf6e1eb1c027044abdc293765bd6; ambos CI aprobados
  segun la ultima actualizacion del responsable.
- El responsable continua despliegue y ensayos AWS desde otra computadora.
  Este incremento no toca main, AWS, run 1 ni su cierre administrativo.
- Prioridad: uno a cinco corpus autenticos y demostracion de la interfaz.
  Diez es un escenario optimista; no se cambian documentos academicos.

## Incremento local independiente

- Rama feat/web-analysis-orchestration, base ce3deb72, worktree independiente.
- Alternativa 1: run individual previamente autorizado, firma RSA conservada.
- FPM registra solicitud durable e idempotente, sin credenciales ni transporte.
  Dos columnas anulables en analysis_runs; ninguna tabla o coordinador nuevo.
- Reutiliza seleccion, propietario, validadores y consulta/descarga actuales.
- Supervisor finito root solo ejecuta acciones systemd fijas. Todo PHP se ejecuta
  como worker sin capacidades; pasos de control sin LoadCredential ni HTTP.
- Reutiliza daemons, C6/corte A, ciencia y productos. La observacion no despierta
  ciencia ni altera generaciones. No hay recuperacion ni limpieza automaticas.
- BindsTo por run debe detener workers si desaparece el supervisor; nueva
  interaccion nativa pendiente de acreditacion. No cambia watchdog/protocolo.
- Parada documental explicita admite failed/signal9 solo con la misma invocation,
  PID0 y cgroup vacio. Fallos inesperados siguen cerrando la secuencia.
- FPM debe carecer de lectura/escritura sobre el diario; 0660 root:runtime +a
  no basta si www-data comparte grupo. ACL especifica del NUEVO diario antes de +a;
  no tocar run1. WebAnalysisApproval rechaza acceso desde FPM.
- Ruta administrativa --one-job independiente; BindsTo solo por run web.
- Transporte, opt-ins y permiso individual permanecen cerrados por defecto.
  Poppler, P1-P6, presupuestos y estructura de productos no se modifican.

## Validaciones y pendientes

- PHP focalizado vigente: 27 pruebas/207 aserciones (11/50 nuevas, resto reutilizado); frontend: 11 pruebas aprobadas.
  PHPStan nivel7, Pint, tipos Vue, build y formato aprobados. Evidencia privada
  del incremento; stubs shell no acreditan systemd nativo.
- Pendientes: revision, eventual publicacion/CI, instalacion administrativa del
  supervisor y drop-ins por run, migracion aditiva y preflight nativo acotado.
  Nuevo scope web-supervisor preparado (tres datasets systemd/cgroups, no ejecutados),
  tambien incluido en full automatico. ACL sintetica no sustituye hijo FPM real.
- Firma/transferencia/instalacion y consentimiento de limpieza siguen siendo
  administrativos. Tras armar un run, el clic inicia documental/ciencia/productos
  sin transiciones manuales mientras el recorrido sea satisfactorio.
- Sin staging, commit, push, merge, acciones AWS, permisos reales o HTTP real.
