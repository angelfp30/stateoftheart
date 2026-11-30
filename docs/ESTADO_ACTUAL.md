# Estado operativo de Stateoftheart

Actualizado: 29 de noviembre de 2026.
[Estado anterior](ESTADO_ANTES_INICIALIZACION_2026_11_29.md).
[Histórico de inicialización y Flysystem](INICIALIZACION_LINUX_2026_11_29.md).

## Base y evidencia vigente

- Worktree original: fix/linux-boundary-conformance; base cc25a92823081598aa9dd45ba0fe9916e6d57d81.
  Main intacta en 15d2b39615b660048e121b6503417f216df9e892.
  Corrección focalizada y commit local autorizados; sin push/PR/integración.
- Rama experimental conservada, sin modificar, integrar ni publicar:
  feat/supervised-trial-tools en 8b28b4c759c3492fec3425b14df9c07bff64c661,
  en worktree separado. Herramientas con transporte cerrado.
- Incrementos 811b0d4/fa2d952 funcionalmente aprobados. Integración científica
  HTTP fake vigente; no se repite ni cambia P1-P6/prompts/modelo/contratos.
- Diagnostic acreditado: 2 pruebas/31 aserciones. Inicialización segura,
  capacidades, identidades y código protegido conservados.
- Boundary 46323723630/1: SHA/checkout cc25a928 cotejados en artefactos,
  Ubuntu 24.04.5/systemd 255.4. Resultado 11 aprobadas, 1 fallo, 3 pendientes,
  374 aserciones. Jobs documental/científico aprobados: 133/137 aserciones;
  interoperabilidad privada aprobada: 65 aserciones.
- Fallo del negativo mutable-code: la selección de código ficticio desplazaba
  storage_path; snapshot rechazaba locks inexistentes antes del guard.
  No es evidencia suficiente del rechazo productivo específico.
- Blocked recibido del responsable: 3 aprobadas/90 aserciones/272.46 s sobre
  cc25a928. Scientific sigue en ejecución; resultado todavía pendiente.
  No se declara conformidad Linux ni EC2.

## Corrección y siguiente acreditación

- Fixture ancla storage real antes de cambiar base_path y fija explícitamente
  permisos de centinelas sintéticos. Guard productivo intacto; sigue exigiéndose
  worker_boundary_mutable_code, escritura efectiva y cero reservas/HTTP.
- fixture_error posterior a boot incluye excepción sanitizada; exportación
  preserva fixture_failures con su tipo y sondas, incluso ante fallo temprano.
- Windows: 2 pruebas nuevas/13 aserciones; Pint y sintaxis PHP aprobados.
  No acreditan systemd/cgroups ni permisos POSIX nativos.
- Próximo scope: boundary en Ubuntu 24.04. No repetir diagnostic ni blocked;
  conservar y revisar el scientific de cc25a928 ya en curso.
- Se conserva --bail: una excepción de construcción/limpieza aún no garantiza
  aislamiento suficiente para seguir reconstruyendo la BD de la misma ejecución.
- Full/CI funcional automáticos para main/PR intactos. No full manual ahora.
- [Diagnóstico, pruebas, capacidad y propuesta privada](CONFORMIDAD_Y_EJECUCION_PRIVADA.md).

## Prioridad académica y capacidad

- Los expertos evaluarán productos externos; no necesitan acceso web ni cuentas.
  Se propone una release CLI privada manteniendo current/Nginx en 8d8f31f.
  La propuesta no autoriza instalación, habilitación ni permisos reales.
- Capacidad integrada compartida 126/15000 s: política interna por proyecto,
  no cuota de Google. Reservas inciertas no caducan por esperar; no reiniciar
  historial ni fragmentar proyectos para evitar límites.
- Mantener 86/19/40 individual y elevar solo capacidad compartida requiere
  desacoplar la igualdad estricta en contrato firmado y validador experimental.
  No basta config: modificación posterior sujeta a revisión, sin cambios aquí.
- Propuesta condicionada: capacidad R0 + 3150 como envolvente de los 25 corpus,
  previa revisión de cuotas/costes; no es medición ni mínimo obligatorio.
  Pacing 20 s, una solicitud/un run, presupuestos individuales y limpieza intactos.
- Ingesta CLI general y exportador dedicado no existen: elegir preparación con
  interfaz del operador/traslado coherente o procedimientos finitos que reutilicen
  servicios. Sin nuevo coordinador ni implementación en este incremento.
- Documental 90/105/120 y aserción 95; ciencia HTTP 10/120, job 150, lease 180,
  retry_after 210 y total 3600 intactos. No cambiar retry_after global.
- Muerte local no acredita cancelación remota. Incertidumbre impide reenvíos
  indebidos y avanzar a otro corpus; limpieza y cortes A/B siguen exigibles.

## EC2 y habilitación pendientes

- Ubuntu 24.04.5, systemd 255.4, PostgreSQL 18.7, PHP 8.3.6, PCNTL/POSIX,
  cgroup v2/ext4 y recursos inspeccionados por el responsable; Codex no accede a AWS.
- deploy 1001, worker 999 y runtime 988 existentes; www-data sin grupo runtime.
  No se han instalado unidades ni aplicado permisos/FPM a la release activa.
- Append/lectura/fsync y rechazo de truncado del diario sintético bajo worker
  acreditados por el responsable. Falta preflight completo de instalación.
- Release pública 8d8f31f y once migraciones; workers reales inactivos.
  Respaldo cifrado con checksum y restauración de BD aislada aprobados;
  actualización previa al despliegue y custodia externa pendientes.
- Propuesta privada: mismo PostgreSQL con BD/rol y runtime separados, código
  inmutable fuera de Nginx, drop-ins protegidos a SHA privado, servicios existentes.
  No necesita FPM/frontend/HTTPS nuevos para el recorrido CLI; insumos, productos,
  autoridad, APP_KEY, permisos y respaldo siguen requiriendo preparación.
- Linux false, pin vacío y allow_real=false. Habilitación solo tras evidencia
  exigible y aprobación. OIDC/SSM y despliegue automático siguen pospuestos.
- [Frontera e instalación](FRONTERA_EXTERNA_LINUX.md).
  [Contrato integrado](ENSAYO_CIENTIFICO_GEMINI_2.md).
- Sin Gemini, permisos reales, tráfico, cambios AWS ni migraciones fuera de testing.
