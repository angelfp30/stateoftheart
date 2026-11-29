# Estado operativo de Stateoftheart

Actualizado: 29 de noviembre de 2026.
[Estado anterior](ESTADO_ANTES_INICIALIZACION_2026_11_29.md).

## Base y evidencia vigente

- Rama fix/linux-boundary-conformance; base del incremento:
  412034b54b6e7e3af861fd6f015d8ab221c57623.
  main intacta en 15d2b39615b660048e121b6503417f216df9e892.
  Correccion Flysystem y commit local autorizados; sin push/PR/integracion.
- Incrementos 811b0d4/fa2d952 funcionalmente aprobados. Integracion completa
  cientifica HTTP fake vigente: no se repite ni cambia P1-P6/prompts/modelo.
- Diagnostic aprobado: 2 pruebas/31 aserciones. Inicializacion segura,
  capacidades, identidades, codigo protegido y diagnostico preboot conservados.
- Boundary 46317628873/1: SHA 412034b cotejado en artefactos. Resultado recibido
  10 aprobadas, 1 error, 4 pendientes, 308 aserciones. No es conformidad completa.
- Jobs documental y cientifico aprobados: 133 y 137 aserciones; ambos completan
  boot/options/processing/http/processed/exit. No repetir sus diagnosticos.
- Nuevo fallo en sonda cross-UID: put sobre web/probe ajeno modifica contenido
  antes de fallar el chmod privado. Escritura de contenido no concede atributos.
- [Evidencia, auditoria de recursos y correccion](INICIALIZACION_LINUX_2026_11_29.md).

## Correccion Flysystem para revision

- Se conserva visibility=private y 0660/0770, UID dedicado, grupo runtime,
  capacidades vacias, cgroups y autoridad/diario protegidos.
- Defecto productivo localizado: repetir makeDirectory sobre carpetas de otro
  UID y regenerar manifest.enc mediante put/chmod ajeno.
- PrivateRuntimeDirectory reutiliza carpetas privadas locales sin chmod ajeno;
  no repara historicos. Aplicado a locks de productos, recibos y cortes.
- Productos: publicar manifest.pending de la nueva generacion mediante rename
  bajo el mismo lock. No reemplazar locks, diarios, recibos o cortes inmutables.
- Sonda nativa conserva rechazo explicito y contenido parcialmente modificado,
  escritura propia/lectura cruzada, publicacion exclusiva, lock estable y
  publicacion atomica de manifest por ambos UIDs. No acepta put parcial como exito.
- Windows: directorios/publicacion 4/19, productos 1/11, recibos fsync 2/20,
  cortes A/B 1/26 y DOCX nuevo 1/2: 9 pruebas/78 aserciones aprobadas.
  Comprobaciones estaticas documentadas en el cierre.
  Windows y fallos inyectados no acreditan el resultado nativo pendiente.

## Siguiente ejecucion y ruta experimental

- Publicacion separada por el responsable; siguiente scope boundary.
  Recuperar environment.json/observations.jsonl/junit.xml y cotejar checkout SHA.
- Despues de boundary satisfactorio, blocked y scientific en paralelo: dos
  dispatch, mismo SHA, runners y BD testing independientes. Aprobado; no se
  modifica el workflow ni se solapan suites sobre la misma BD.
- Full/CI funcional automaticos en main/PR conservados. No full manual ahora.
- Pendientes los tres bloqueos originales, muerte cgroup/backend, redelivery,
  exclusion/generaciones, recuperacion con/sin recibo y deadline cientifica.
- Documental 90/105/120 y asercion 95; ciencia HTTP 10/120, job 150, lease 180,
  retry_after 210 y total 3600 intactos. Global sin cambios. Muerte local no
  acredita cancelacion remota; incierto no se reenvia ni autoriza otro corpus.
- Modalidad supervisada aprobada conceptualmente. La
  [ruta propuesta](RUTA_EXPERIMENTAL_SUPERVISADA.md) conserva historial;
  la secuencia paralela anterior sustituye su orden secuencial de scopes.
- Diseno de pin/opt-in/configuracion y firma/procedimiento se entrega separado
  del commit Flysystem, sin implementarlo. Linux false, pin vacio y real cerrado.

## EC2 y requisitos acumulados

- Inspeccion EC2 de solo lectura por el responsable aprobada, en paralelo a CI.
  Codex no accede a AWS. Instalaciones/migraciones/permisos requieren autorizacion.
- Release recibida 8d8f31f, workers reales inactivos; shared/.env/APP_KEY/storage
  persistentes. Despliegue manual y OIDC/SSM pospuestos.
- Pendientes cinco migraciones, PHPWord/Math/extensiones, disco de productos,
  identidades/grupo runtime, permisos FPM, unidades y verificacion efectiva EC2.
- Respaldo cifrado disponible; transferencia externa/restauracion pendientes.
- [Frontera e instalacion pendiente](FRONTERA_EXTERNA_LINUX.md).
- [Contrato integrado y barreras reales](ENSAYO_CIENTIFICO_GEMINI_2.md).
- Sin Gemini, permisos reales, trafico real, cambios AWS o migraciones fuera de testing.
