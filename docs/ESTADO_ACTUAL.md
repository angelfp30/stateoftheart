# Estado operativo de Stateoftheart

Actualizado: 29 de noviembre de 2026.
[Estado anterior](ESTADO_ANTES_FRONTERA_2026_11_29.md).

## Base y publicación

- HEAD y refs/heads/main comprobados: fa2d952800200ff04d92e53b68f56e0073822f6a.
- Incrementos 1 (811b0d4) y 2 (fa2d952) publicados y con CI funcional aprobado,
  confirmado por el responsable. Ningún commit nuevo en esta entrega.
- Integración fake F2.3 → C6/A → F2.4/P1–P6 → productos → limpieza/B ya
  acreditada. No se repite completa ni se cambian funcionalidades científicas.

## Frontera externa Linux implementada para revisión

- [Implementación, evidencia, CI e instalación futura](FRONTERA_EXTERNA_LINUX.md).
- Conservados [diagnóstico y harness aprobados](CONFORMIDAD_LINUX_2026_11_29.md).
- Última evidencia Linux recibida: 39/42, 1257 aserciones; B/C acreditados.
  Sin evidencia posterior que la sustituya. Log original 30/42 conservado.
- Tres bloqueos todavía pendientes de acreditación: failure-db-lock,
  query-db-lock y http-timeout-descendants. No se declaran resueltos por Windows.
- Causa común: la terminación propia de Laravel depende de PHP/SQL y mata solo
  el PID. La frontera nueva usa systemd/cgroup y conserva el daemon nativo.
- Protocolo READY antes de reserva, watchdog previo al pop y por job,
  identidad unidad/run/PID/InvocationID, fallo enclavado y sin heartbeat durante
  ejecución/fallo. Código no escribible, MAINPID sin root y cgroup sin delegación.
- KillMode=control-group, SIGKILL, SendSIGKILL=yes, parada/abort 1 s y Restart=no.
  No hay runner propio ni reinicio que autorice repetir transporte incierto.
- SET client_connection_check_interval=250ms solo en sesiones operativas y
  reconexiones del worker; candidato pendiente de medición. Baseline 0 solo testing.
  Backend debe desaparecer antes de desbloquear al observador. Sin privilegios PG.
- Recuperación real exige unidad detenida, cgroup vacío y backend ausente;
  siguen vigentes exclusión física, lease, generaciones, recibos y presupuestos.
- Discos privados con archivo 0660/directorio 0770 y grupo runtime limitado:
  conserva usuario worker dedicado y permite interoperar con www-data. Instalación
  de grupo, setgid, permisos existentes y diario append-only pendiente en Ubuntu.

## Tiempos y scientific_trial

- Documental: job 90, lease 105, retry_after 120, aserciones 89..95 intactas.
- Discrepancia documentada: HTTP documental descrito como 60, pero el perfil
  firmado existente usa 5/15 y configuración ordinaria 10/45; no se amplían.
- Científico: database/jobs, scientific-trial-{run}, after_commit=true, tries=1;
  conexión HTTP 10, HTTP 120, job 150, lease 180, retry_after 210, total 3600.
- Global retry_after=90 intacto. El watchdog no renueva deadline_at al reiniciar;
  RuntimeMaxSec limita daemon, no sustituye el plazo por job.
- CI preparado: opciones/reserva nativas; SQL y descendientes a 150; redelivery
  con 210 s monotónicos reales, muerte con/sin recibo, generación obsoleta,
  publicación sin segundo transporte y plazo persistido restante al reiniciar.
- Terminar HTTP/PHP no acredita cancelación remota. Operación incierta conserva
  presupuesto consumido y limpieza conservadora; no se reenvía automáticamente.

## Validación por impacto

- Windows: protocolo puro 3 pruebas/17 aserciones; regresiones focalizadas
  PostgreSQL testing + HTTP fake 16 pruebas/207 aserciones, aprobadas.
- Cubren ámbito/firma/entrada bloqueada, dispatch científico en proceso,
  recuperación documental, almacenamiento privado y carga/aislamiento PDF.
  No acreditan daemon Linux, sondeo PG, cgroup ni permisos POSIX entre usuarios.
- PHPStan productivo nivel 7: cero errores. Verificación final de sintaxis,
  Pint, actionlint, formato Markdown, enlaces y diff registrada en el informe.
- CI operativo conserva full automático y workflow funcional intacto.
  Manual: blocked → boundary → scientific; después reutilizar full del mismo SHA.
  Full se justifica porque el nuevo lanzamiento afecta los 39 casos anteriores.
- Cero casos operativos Linux ejecutados localmente; no hay WSL Linux utilizable.
  Pruebas/artefactos privados ignorados, sin secretos o evidencias versionadas.

## EC2 y siguiente paso

- Sin cambios AWS. Release activa recibida 8d8f31f; workers reales inactivos.
- Despliegue manual posterior: cinco migraciones funcionales nuevas, PHPWord/Math,
  DOM/XML/GD/ZIP, scientific_products, frontend del SHA y parche PDF por comprobar.
- Este incremento no añade dependencias ni migraciones. Añade unidades root-owned,
  protocolo, usuario/grupo runtime, permisos y verificación operativa por sesión.
- Conservados shared/.env, APP_KEY y storage. Respaldo cifrado en EC2;
  transferencia externa y restauración pospuestas. OIDC/SSM también pospuestos.
- Orden mínimo: revisión/publicación autorizada → CI Linux focalizado y full →
  instalación/conformidad fake específica EC2 sobre base testing aislada →
  revisión independiente de requisitos y autorización del ensayo real.
- Gemini real deshabilitado, aprobación Linux false y pin vacío. No se emiten
  permisos reales, usan credenciales, hacen peticiones o migraciones fuera de testing.
- Entrega para revisión; sin staging, commit, push ni inicio de otro incremento.

## Histórico

- [Estado funcional previo](ESTADO_ANTES_LINUX_2026_11_29.md).
- [Cliente científico 1](CLIENTE_CIENTIFICO_GEMINI_1.md).
- [Ensayo integrado 2](ENSAYO_CIENTIFICO_GEMINI_2.md).
- [Invariantes y evidencia Linux previa](F2_3.md).
