# Estado operativo de Stateoftheart

Actualizado: 26 de noviembre de 2026.
[Fotograf?a anterior P5](ESTADO_HASTA_P5_2026_11_26.md).

## Estado vigente

- P5 publicado y CI funcional aprobado seg?n el responsable. Esto supera la
  publicaci?n aplazada documentada en la fotograf?a anterior.
- HEAD de partida: `7ecc74164b8a3a071006f59955997ac2cb4bd8b5`, ?rbol limpio.
- Incremento autorizado: artefacto frontend desde el CI existente y documentaci?n
  de descarga/transferencia manual. Sin despliegue autom?tico ni acceso a AWS.
- Entrega local para revisi?n; sin staging, commit ni push.

## Preproducci?n informada

- EC2 t3.small, Ubuntu 24.04.5, us-east-2; Nginx, PHP 8.3.6, Composer 2.7.1,
  PostgreSQL 18.7 y swap de 1 GiB. Sin verificaci?n remota en este incremento.
- Usuario deploy, Deploy Key de lectura y release
  `5fb71cf33ae918ac164e229db0414ee14267feb2`.
- Composer productivo/parche PDF y once migraciones verificados por el
  responsable; shared/.env, APP_KEY y shared/storage persistentes.
- Enlace storage comprobado; documents es directorio real.
- Nginx a?n no sirve Laravel; Gemini real y workers File Search deshabilitados.

## Artefacto frontend

- tests/ci conserva preparaci?n y comprobaciones; reutiliza el ?nico build.
  Empaqueta/sube solo tras ?xito, en push a main. No publica assets de PR.
- SHA del checkout cotejado con GITHUB_SHA; nombre con SHA, ejecuci?n e intento.
- public/build completo, incluidos manifiestos y fuentes; metadatos con SHA,
  ejecuci?n/intento, versiones Node/npm y hashes de ambos lockfiles.
- SHA256 por archivo y por paquete; retenci?n de tres d?as. Sin .env, secretos,
  PDF, evidencias privadas, vendor, node_modules o dependencias de desarrollo.
- Workflow operativo Linux intacto; sin credenciales AWS, OIDC, SSM o deploy.
- [Dise?o, comparaci?n de releases y procedimiento manual](DESPLIEGUE_FRONTEND_AWS.md).

## Diferencia de release y pendientes

- Entre 5fb71cf y HEAD solo se a?ade P5 simulado: servicios, pruebas y docs.
  Sin nuevas dependencias, migraciones, variables, jobs o requisitos operativos.
- El artefacto futuro exige backend del mismo SHA; no se combina con la release
  anterior. Primer upload/download y copia a EC2 pendientes de publicaci?n y
  revisi?n. No se configura Nginx, HTTPS ni SMTP en esta entrega.
- P1?P5 contin?an exclusivamente en testing con HTTP fake. P6, DOCX e interfaces
  cient?ficas no implementados. Garant?as cient?ficas anteriores conservadas.
- processing_enabled=false, AnalysisRun queued, started_at=null; sin permisos
  reales ni cambios de barreras.
- Linux conserva failure-db-lock, query-db-lock, http-timeout-descendants y
  requisitos Ubuntu. No se investigan ni ejecutan en este incremento.
- Conformidad Linux y autorizaci?n independiente siguen siendo requisitos
  previos al transporte real.

## Comprobaciones

- Empaquetado de assets locales: 54 entradas, hashes y rechazos aprobados;
  actionlint 1.7.12 y sintaxis Bash aprobados. Workflows preservados, Markdown,
  enlaces y diff comprobados; detalle y l?mites en el documento del incremento.
- No se repiten suites cient?ficas ni pruebas que reconstruyen PostgreSQL.
  CI funcional publicado aprobado se recibe del responsable.
- Ninguna credencial real le?da; sin llamadas Gemini ni acceso remoto a EC2.

## Hist?rico

- [P5 anterior](ESTADO_HASTA_P5_2026_11_26.md).
- [P1?P5](F2_5.md), [F2.4](F2_4.md), [invariantes y Linux](F2_3.md).
