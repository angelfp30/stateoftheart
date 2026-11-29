# Estado operativo de Stateoftheart

Actualizado: 29 de noviembre de 2026.
[Estado anterior](ESTADO_ANTES_INICIALIZACION_2026_11_29.md).

## Base y evidencia vigente

- Rama fix/linux-boundary-conformance; base del incremento actual:
  a9bbf49ce550335995ccc1d662ecd79b3c03a315.
  main intacta en 15d2b39615b660048e121b6503417f216df9e892.
  Correccion focalizada y commit local autorizados; push/PR/integracion no.
- Incrementos 811b0d4/fa2d952 funcionalmente aprobados. Recorrido integrado
  cientifico completo con HTTP fake ya acreditado: no se repite ni cambia.
- Diagnostic aprobado en 7f8a540: 2 pruebas/31 aserciones, captura sintetica y
  distincion retorno sin HTTP. Capacidades vacias, identidades separadas,
  codigo protegido y diagnostico preboot conservados.
- Boundary 46314954321/1, checkout/workflow SHA a9bbf49 cotejados; Ubuntu
  24.04.5, systemd 255, PHP 8.3.37. 9 aprobadas, 1 error, 5 pendientes,
  115 aserciones, 13.98 s. No es conformidad completa.
- Dataset documental aprobado otra vez: 77 aserciones, 1.212785 s; alcanza
  boot/options/processing/http/processed/exit. Locks compartidos ya acreditados.
- Dataset cientifico: error antes de boot, file_get_contents del descriptor,
  ErrorException permission denied, worker.php:72. Diagnostico preservado.
- [Evidencia y correccion detalladas](INICIALIZACION_LINUX_2026_11_29.md).

## Correccion focalizada para revision

- integratedConfigure perdia visibility/directory_visibility/permissions al
  usar Storage::fake solo con throw. Flysystem recrea antecesores privados
  0700; proteger signed 2750 y descriptor 0640 no permite atravesar testing.
- Se conservan las opciones productivas en documents/local/scientific_products.
  Solo harness; sin cambios productivos, permisos ampliados, tiempos o flags.
- Se revisan originales, descriptores, autoridad, diarios, marcadores, recibos,
  cortes, productos y recuperacion/redelivery que comparten esa fixture.
- Snapshot nativo y aserciones existentes amplian evidencia de rutas reales,
  UID/GID, modo y accesibilidad efectiva. El UUID/stat/ACL cientifico fallido
  no estaba en el artefacto: la confirmacion POSIX corregida sigue pendiente.
- Regresion nueva Windows: fallo reproducido antes, 1 prueba/18 aserciones
  aprobadas despues. No certifica POSIX, systemd ni procesamiento cientifico.
- Sintaxis/Pint focalizados y formato/enlaces/diff antes del commit.
  No se repiten pruebas aprobadas sin relacion con el cambio.

## Siguiente paso minimo y bloqueos

- Publicacion separada por el responsable; siguiente scope boundary.
  No repetir diagnostic: no se modifica. Revisar los tres artefactos saneados.
- Tras boundary aprobado, ejecutar blocked y scientific en ese orden y mismo
  SHA. No solicitar full manual ahora; se conservan main/PR completos automaticos.
- Siguen sin acreditar failure-db-lock, query-db-lock y http-timeout-descendants:
  cgroup vacio y backend PostgreSQL ausente antes de liberar el bloqueo externo.
- Pendientes ciencia nativa: 150 s, lease 180, retry_after 210, intentos/cola,
  exclusiones/generaciones, recibo/no recibo y deadline persistida 3600.
- Documental 90/105/120 y asercion 95 sin cambios. HTTP y presupuestos intactos;
  no se modifica retry_after global. Terminacion local no cancela Gemini remoto.
- [Ruta experimental supervisada propuesta](RUTA_EXPERIMENTAL_SUPERVISADA.md):
  prioriza un operador/run y controles esenciales; no esta implementada/aprobada.
- LINUX_OPERATIONALLY_APPROVED=false, pin no aprovisionado, Gemini cerrado.
  Ningun permiso real emitido, trafico real o migracion fuera de testing.

## EC2 y requisitos acumulados

- Release recibida 8d8f31f, workers reales inactivos. AWS/main intactos.
- Shared .env/APP_KEY/storage persistentes; despliegue manual. OIDC/SSM pospuestos.
- Pendientes cinco migraciones funcionales, PHPWord/Math/extensiones, disco
  scientific_products, identidades/grupo runtime, permisos y verificacion FPM.
- Instalar y acreditar la frontera externa y autoridad independiente requiere
  autorizacion posterior; este arreglo de fake no exige cambios AWS nuevos.
- Respaldo cifrado disponible; transferencia externa/restauracion pendientes.
- [Instalacion de frontera externa](FRONTERA_EXTERNA_LINUX.md).
- [Ensayo funcional y barreras reales](ENSAYO_CIENTIFICO_GEMINI_2.md).
- [Diagnostico previo](CONFORMIDAD_LINUX_2026_11_29.md) y
  [evidencia historica Linux](F2_3.md): 39/42, 1257 aserciones, no sustituyen
  regresiones afectadas por el nuevo lanzamiento systemd.
