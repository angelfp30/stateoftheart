# Estado operativo de Stateoftheart

Actualizado: 29 de noviembre de 2026.
[Estado anterior](ESTADO_ANTES_INICIALIZACION_2026_11_29.md).

## Base publicada y evidencia recibida

- Rama activa fix/linux-boundary-conformance, HEAD e66cf474145bab22080b212903dd38f4d4004c90.
  main permanece en 15d2b39615b660048e121b6503417f216df9e892.
  Diagnostico local de job_exception sin staging/commit/push.
- Incrementos científicos 811b0d4/fa2d952 funcionalmente aprobados. No se repite
  su integración completa ni se modifica P1–P6, prompts o modelo.
- CI operativo recibido: 36 fallos, 16 aprobados, 871 aserciones, 940.93 s.
  El adjunto no contiene SHA/run/intento ni versión systemd: no se atribuye
  automáticamente al checkout de 15d2b39. Artefactos del fallo no disponibles aquí.
- [Diagnóstico, cambios y acreditación inicial](INICIALIZACION_LINUX_2026_11_29.md).

## Dos causas comunes y corrección local para revisión

- 35 rechazos CapabilityBoundingSet anteriores al job: 28 documentales,
  5 científicos, 2 de ciclo de vida. Esperaban processing (21) o boundary (14).
  Rechazo a 7.479..10.195 ms tras options; no son 35 timeouts independientes.
- show genérico omite propiedades vacías; el código rechazaba ausencia frente
  a cadena vacía. Hipótesis sustentada por unidades/código/documentación, sin
  salida efectiva del runner antiguo para confirmar qué valor recibió.
- Consulta nueva --all/allowlist, parser estricto y distinción vacío/ausente;
  error de consulta o valor inesperado sigue fallando. No se añaden capacidades.
- CapabilityBoundingSet/AmbientCapabilities vacíos y contraste de CapInh/Bnd/
  Eff/Prm/Amb=0, NoNewPrivs=1 sobre MAINPID e InvocationID comprobados.
- La fixture registra presencia de la propiedad en consulta genérica y --all,
  capacidades reales, identidad y umask; nunca publica Environment completo.
- Storage::fake perdía mapa y visibilidad: primer disco documents afectado por
  0644; el log no alcanza los otros dos. local productivo además carecía de
  visibility privada. Se corrige local y explicita directory_visibility en los tres.
- El test conserva 0660/0770 y usa adaptadores productivos nuevos/raíces únicas;
  diagnóstico por disco, grupo y setgid. Sin chmod de archivos para aprobar.
- Umask runtime 0007 necesaria para directorios; fixture alineada con worker y
  drop-in FPM preparado para futura instalación autorizada. Grupo/setgid real
  EC2 y permisos históricos siguen pendientes; no se aplican cambios en AWS.
- awaitEvent falla inmediatamente ante fixture_error terminal/salida sin evento.
  Negativos de notificación exigen la causa concreta, no solo muerte del proceso.

## Seguimiento boundary: excepcion previa a HTTP

- Nuevo adjunto: 8 aprobadas, 1 fallo, 6 pendientes, 38 aserciones, 2.47 s.
  Artefacto recibido: checkout_sha e66cf474145bab22080b212903dd38f4d4004c90,
  run 46306054711/intento 1, scope boundary. Ubuntu 26.04.1, systemd 259.
- Worker documental observado alcanza processing con UID 1002/GID 1001,
  codigo y ancestros protegidos, autoridad solo lectura, diario escribible,
  capacidades cero, umask 0007, reserva attempts=1 y PostgreSQL check 250ms.
  No se reproducen CapabilityBoundingSet ni mutable_code. Se conservan controles.
- job_exception aparece 67.7 ms despues, sin HTTP; exit cero no acredita exito.
  Clase/mensaje original ausentes. No se atribuye a permisos ni a produccion.
- observations.jsonl no se genero: su escritura anterior era posterior al
  exito, inalcanzable tras awaitEvent(http). El uploader ya lo incluia.
  JUnit solo conserva el fallo del observador, no la excepcion original.
- Diagnostico local sanitizado de excepcion/traza sin argumentos, conservado en
  observations.jsonl. Espera temprana optativa solo para inicializacion.
- Seis pruebas nuevas de sanitizacion/observador: 21 aserciones aprobadas en
  Windows; no prueban Linux. Sin repetir unitarias acreditadas ni suites de BD.
- Proxima ejecucion solo boundary tras revision/publicacion autorizadas.
  Pendiente caso cientifico, escrituras entre UIDs y demas casos no ejecutados.
  No iniciar blocked/scientific/full. Sin cambios AWS o transporte real.

## Validación y siguiente paso mínimo

- Windows: 11 pruebas nuevas/53 aserciones aprobadas; parser/capacidades y
  escritura/configuración nueva de tres discos. No certifican Linux/POSIX.
- Regresión justificada de carga/aislamiento PDF: 4/4, 41 aserciones; solo
  PostgreSQL stateoftheart_testing. PHPStan productivo: cero errores.
- Sintaxis/Pint, YAML/actionlint, formato Markdown, enlaces y diff se registran
  en el informe. No se repiten los 52 casos ni la integración científica.
- CI Ubuntu preparado: boundary mínimo con --bail, dos daemons nativos inocuos
  (documental/científico), capacidades efectivas, consulta vacía, negativos,
  modos de tres discos y lectura/escritura entre UIDs distintos del mismo grupo.
  La sonda entre UIDs no equivale a ejecutar PHP-FPM real.
- Tras revisión y autorización separada: publicar en rama temporal sin PR;
  Run workflow de esa rama, scope=boundary. No publicar primero a main.
- Solo tras boundary aprobado: blocked y después scientific, mismo SHA.
  Full conserva sus casos/automatismos de push-main y PR. Al integrar se
  reutiliza su ejecución automática; no se duplica full manualmente.
- CI futuro registra checkout_sha, evento/ref, workflow/run/intento, imagen
  Ubuntu y systemd. Se coteja el checkout con el commit aprobado, no solo HEAD local.
- Sin staging, commit, push ni ejecución CI en esta entrega.

## Garantías y bloqueos pendientes

- Tres bloqueos aún sin acreditar: failure-db-lock, query-db-lock,
  http-timeout-descendants. Conservar salida del backend y grupo antes de
  liberar lock del observador. No se aprueban por pruebas sin processing/boundary.
- Documental 90/105/120 y aserciones 89..95 sin cambios. Científico HTTP 10/120,
  job 150, lease 180, retry_after 210 y total 3600; global retry_after 90 intacto.
- Pendientes Linux: inicio seguro efectivo, muerte nativa/cgroup/backend,
  redelivery real, exclusión/generaciones, recibo/no recibo y plazo persistido.
- Incertidumbre remota, consumos, firmas, recibos cifrados, limpieza conservadora,
  protección del código/autoridad/diario y aislamiento por propietario conservados.
- Gemini real cerrado, aprobación Linux false, sin permisos reales o credenciales.

## EC2 e histórico

- Release activa recibida 8d8f31f, workers reales inactivos. Sin cambios AWS.
- Conservados shared/.env, APP_KEY/storage; despliegue manual y OIDC/SSM pospuestos.
- Siguen pendientes cinco migraciones funcionales, PHPWord/Math/extensiones,
  disco scientific_products, grupo runtime/permisos y verificación FPM en EC2.
- Respaldo cifrado disponible; transferencia externa/restauración pospuestas.
- [Frontera externa previa](FRONTERA_EXTERNA_LINUX.md).
- [Diagnóstico anterior](CONFORMIDAD_LINUX_2026_11_29.md).
- [Ensayo funcional aprobado](ENSAYO_CIENTIFICO_GEMINI_2.md).
- [Evidencia histórica Linux](F2_3.md).
