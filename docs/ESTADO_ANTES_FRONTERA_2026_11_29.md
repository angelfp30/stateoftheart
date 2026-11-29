# Estado operativo de Stateoftheart

Actualizado: 29 de noviembre de 2026.
[Estado anterior](ESTADO_ANTES_LINUX_2026_11_29.md).

## Base y publicación

- HEAD inicial fa2d952800200ff04d92e53b68f56e0073822f6a, main, árbol limpio.
- Consulta directa de refs/heads/main remota coincide con HEAD: incrementos 1
  (811b0d4) y 2 (fa2d952) publicados. CI de incremento 1 aprobado según el
  responsable; no se atribuye automáticamente CI aprobado al incremento 2.
- Recorrido integrado fake y autoridad ficticia ya acreditados; no se repiten.
  No se prevén incrementos funcionales salvo defectos bloqueantes.

## Incremento operativo Linux

- [Diagnóstico, evidencia y propuesta](CONFORMIDAD_LINUX_2026_11_29.md).
- Último resultado recibido: 39/42, 1257 aserciones; B/C acreditados.
  Pendientes failure-db-lock, query-db-lock y http-timeout-descendants.
- Log privado original 30/42 recuperado y hash cotejado. Sin evidencia local
  posterior que sustituya 39/42; historial privado de Actions no consultado.
- Laravel procesa fallo/SQL antes de kill; PDO bloqueado no tiene deadline
  externa y kill solo termina el PID propio. Punto exacto de despacho de
  SIGALRM durante PDO pendiente de medición Linux.
- Laguna del harness: salida PostgreSQL antes se verificaba tras desbloquear
  el observador. Se añade medición/aserción previa dentro de los mismos 95 s.
  No se amplían tiempos ni tolerancias ni se eliminan aserciones.
- CI manual scope=blocked preparado para los tres datasets, con nombre de
  check diferente; automatismos conservan full. No se ejecuta desde Windows.
- Corrección productiva no implementada: requiere revisión de una frontera
  externa de deadline y contención cgroup del mismo daemon Laravel, más
  acreditación de salida PostgreSQL antes de recuperar. Sin runner propio.
- systemd por sí solo no aprueba Linux. Protocolo watchdog por ciclo/job,
  backend y descendientes que cambien de sesión requieren ensayo medido.

## Scientific_trial

- Conexión database/jobs y cola por run; after_commit=true y tries=1.
- HTTP 10/120, job/worker 150, lease 180, retry_after 210 y deadline 3600.
  Global 90 y documental 120 intactos.
- Firma, C6/A, presupuestos, generaciones, recibos e incertidumbre fake se
  reutilizan. push/pop/fire anterior no acredita un daemon CLI ni 210 s reales.
- Pendientes: reserva y opciones efectivas del worker, muerte/contención a
  150 s, backend/locks, redelivery real, fencing y recuperación de un recibo
  tras muerte del proceso sin duplicación. Sin repetir P1–P6 completo.
- Terminar HTTP/PHP no demuestra cancelación remota. No se reenvía una
  operación incierta ni se devuelve su presupuesto.

## EC2 y ensayo real

- Estado recibido: t3.small, Ubuntu 24.04.5, PHP 8.3, PostgreSQL 18, HTTPS/SMTP,
  almacenamiento persistente, APP_KEY estable y respaldo cifrado en EC2.
- Release activa recibida 8d8f31f: cinco migraciones nuevas, PHPWord 1.4.0,
  Math 0.3.0, DOM/XML/GD/ZIP y disco privado scientific_products por verificar
  en el despliegue manual posterior bajo autorización separada.
- No se modifica AWS. Despliegue manual; OIDC/SSM expresamente pospuestos.
- Pendientes: unidad/usuarios/permisos efectivos, código/autoridad inmutables,
  diario protegido, salida de cgroup/backend y márgenes bajo carga real.
- Transferencia externa del respaldo y restauración pospuestas; no acreditadas.
- Gemini real y procesamiento real deshabilitados; workers reales inactivos,
  aprobación Linux false, sin permisos emitidos ni credenciales consultadas.
- Después de CI Linux: conformidad fake específica en EC2 y autorización
  independiente del ensayo, corpus, presupuesto y cuotas/proyecto Google.

## Validación y entrega

- Validación focalizada de harness y workflow/documentación; resultados en
  el informe del incremento. Ninguna prueba operativa nativa desde Windows.
- Se reutiliza evidencia funcional aprobada; no se repiten los 39 casos.
- Entrega para revisión; sin staging, commit, push, despliegue o migraciones.

## Histórico

- [Cliente científico 1](CLIENTE_CIENTIFICO_GEMINI_1.md).
- [Ensayo integrado 2](ENSAYO_CIENTIFICO_GEMINI_2.md).
- [Invariantes y evidencia Linux previa](F2_3.md).
