Fotografia versionada en f224c421, conservada como historico. Las confirmaciones
posteriores del responsable y ESTADO_ACTUAL la sustituyen.

# Estado operativo de Stateoftheart

Actualizado: 30 de noviembre de 2026.
[Incremento vigente: habilitacion supervisada](HABILITACION_GEMINI_SUPERVISADA.md).
[Integracion anterior](INTEGRACION_AWS_SUPERVISADA.md).
[Preflight y correccion de sonda](PREFLIGHT_EC2_SUPERVISADO.md).
[Herramientas por corpus](HERRAMIENTAS_ENSAYO_SUPERVISADO.md).

## Prioridad y estado Git

- Primer corpus autentico de siete PDF completo/evaluable y video de interfaz.
  Expertos reciben exportaciones; sin cuentas nuevas ni acceso web de expertos.
- Misma instalacion AWS: BD, APP_KEY, storage, FPM, HTTPS, autenticacion y releases.
  Sin segunda instalacion. Procesamiento exclusivo del responsable por CLI.
- Main publicado7e3bc155ca78824fb7dd0ef7b91e9859197f1b09. Linux full:58
  aprobadas/1 fallida/1913 aserciones,1654.08s; caso reserva/lease/duplicado.
  CI de26aceb5 aprobado. Correccion ACL+prueba Linux LOCAL para revision,
  SIN staging/commit/push ni habilitacion real.
- Los 25 corpus siguen planificados; completarlos antes de entrega no es requisito.
  No ampliacion de capacidad126/15000 ni envolventeR0+3150.

## Evidencia reutilizada

- Ubuntu boundary15/15, blocked3/3 y scientific5/5; Linux completo y funcional
  de26aceb5 aprobados. No cambios a frontera, coordinadores, colas o tiempos.
- EC2: contencion nativa90/150s, procesos/grupo y backendPG desaparecidos ANTES
  de liberar observador; autoridad sintetica/diario append-only bajo systemd.
- Sonda corregida08b2345308e84aaca02363f4: web/worker/verify aprobados en
  documents/local/scientific_products, DOCX0660, lectura cruzada, escritura propia,
  rechazo chmod ajeno, inode/exclusividad/publicacion atomica.
- FPM hijo real: grupo suplementario988 y UMask0007. Worker999/runtime988,
  sin capacidades, sin escritura de codigo/vendor/config/bootstrap/cache.
- Backup actualizado AES256 verificado/custodiado externamente; restauracion
  aislada anterior conservada. Login/descarga historica/cargaPDF acreditados.
- Autoridad publica REAL instalada/verificada en ROOT fijo; bloques35/37
  aprobados segun responsable. No instalar otra autoridad ni reemplazarla.
- No se ha probado nuevo PDF de la release FINAL: web8d8f31f sigue0600/2700.
  WatchdogUSec=infinity de instancia nunca iniciada no es evidencia de watchdog;
  al arrancar la frontera exige90/150 y WATCHDOG_USEC antes de reservar jobs.

## Habilitacion local para revision

- Pin publico real incorporado, privadaRSA3072 cifrada solo fuera de repo/EC2.
  No se ha generado autoridad ni permiso real en este incremento.
- LINUX_OPERATIONALLY_APPROVED=true por evidencia Linux/host recibida. No aprueba
  FPM final ni trafico: opt-in root-owned exige fpm_verified_release=SHA exacto
  despues de la comprobacion real. Ejemplo instalado cerrado/incompleto.
- SupervisedTrialRuntime solo dentro de trial-work: Linux CLI production,
  identidad worker/runtime, releases/SHA y shared/storage exactos, configuracion
  protegida y permiso firmado. Configuracion ausente/invalida falla cerrada.
- API key fuente root:root0600, ilegible por worker/FPM; LoadCredential entrega
  copia readonly por unidad. EC2 reporta copia0440root:root, directorio0550,
  UID999/GID988 y acceso correcto worker; fallo de mascara0077 en7e3bc155.
- Correccion ACL: exigir root:root, ACL exacta UID efectivo+root, group/other---
  en archivo/directorio, mediante getfacl acotado. No aceptar0440 general ni
  fallback propietario-worker sin prueba de montaje readonly. Sin chmod/chown.
  Bloque38.2: ACL exactas/aislamiento FPM aprobados, tmpfs readonly seguro,
  UID999/988, rechazo escritura y accesoUID33/grupos33,988; unidad detenida.
  Falta solo ejecutar el validador PHP definitivo en la sonda ficticia.
- Firma, operador, fuente0600, cgroup/ruta/unidad y no symlinks conservados.
  Contenido solo despues de permiso valido. No clave en .env/config/cache/FPM.
- gemini.allow_real global y rutas web cerrados; boot descarta flags/claves de
  caches antiguas. Opt-in CLI se revierte al salir; firma live exige pin aprobado.
- Presupuestos86/19/40, capacidad126/15000, perfil,375000bytes y64MiB intactos.
  Propuesta de plan/JSON max_input_bytes=30065728, sujeta a cotejo bytes/hashes
  definitivos en AWS de7PDF. No se fija en codigo ni en ejemplos genericos.
- Revision puntual: credencial requerida anticipadamente solo en acciones de
  transporte; recover/science-recover/stop/revoke/products/cortes sin key pero
  con el MISMO opt-in protegido/firma/guardas existentes. Cerrado bloquea trial-work.
- Primer corpus cargado por WEB: export-corpus exige recibo CLI y no se utilizara.
  Descargas DOCX/HTML/JSON/originales mas custodia administrativa/cortes/recibos;
  no reingesta, recibo fabricado ni nuevo exportador. Packet/observe siguen offline.

## Validaciones focalizadas

- Unit runtime/firma offline/ScientificClient:64 casos aprobados inicialmente;
  unico fallo nuevo de ruta cache Windows corregido y aprobado aparte1/7.
  Cobertura65 casos, sin atribuir una ejecucion limpia completa inexistente.
- Herramientas/entradas/journal:7 aprobadas; octavo caso aprobado aparte1/7
  despues de corregir la expectativa de cierre AL SALIR del comando.
- FileSearchGateway93/509 y ScientificInterface focal3/43 aprobados.
- Revision puntual:11 casos cerrados/55 aserciones y3 casos/96 aserciones de
  packet/observe cerrado, revocacion vencida sin key y descargas web finales.
- CI Linux reserva: job_exception esperado y luego pop sin JobProcessed deja
  executing; guard rechaza antes de notify. Test antiguo corria contra ese cierre.
  Se exige error EXACTO y salida natural del duplicado, sin tocar protocolo ni
  prioridad del observador. Lease105/retry120 y todos los checks se conservan.
  Identico mecanismo en26aceb5; no regresion causal de habilitacion acreditada.
- Correccion ACL:54 casos/108 aserciones sinteticas y3/26 de cierre/firma/cache
  aprobados y reutilizados. Nuevas regresiones aprobadas: observacion2/15,
  lock1/12 y protocolo3/17; reserva nativa corregida pendiente de CI final.
- PHPStan nivel7 especifico del runtime corregido: cero errores; Pint aprobado.
  Formato Markdown, enlaces locales, sintaxis bash (sin ejecutar) y diff aprobados.
  No suite31minLinux repetida manualmente.
- Pruebas ficticias en Windows/stateoftheart_testing/HTTPfake. No acreditan
  nuevo validador PHP nativo de credenciales, reserva corregida ni FPM final.
  Aislamiento nativo de credenciales38.2 SI acreditado por responsable.

## Pendientes indispensables

- Publicacion futura y ambos CI automaticos del SHA final;
  artefacto frontend del SHA/run aprobados. No cambiar automatismos.
- Candidata26aceb5 preparada, publica8d8f31f; instalar SHA final directamente,
  cinco migraciones con autorizacion/respaldo, promocion atomica UNA vez cerrada.
  Actualizar backup antes: hubo proyecto Preflight FPM/PDF tras copia externa.
- Nueva prueba FPM de release final y lectura/hash de PDF nuevo como worker;
  registrar SHA solo despues. No chmod masivo de historicos ni nueva APP_KEY.
- Ejecutar SOLO verificador PHP definitivo en sonda ficticia: ACL/nativo y
  aislamiento FPM38.2 ya aprobados. No repetir contencion90/150 por este fix.
- Conservar autoridad publica pinneada ya instalada; preparar JSON/plan y
  drop-ins de credencial/diario, unidades inactivas y enabled=false.
- Proyecto projects/391514188143, free sin billing; modelo vigente15RPM,
  250000TPM,500RPD confirmados por responsable. API key aun NO instalada;
  inventario File Search pendiente. Sin hardcode de proyecto/politica.
- Cotejar siete PDF/bytes/hashes y capacidad efectiva; politica, primer paquete/
  firma individual e instalacion append-only pendientes. Ningun permiso emitido.
- Autorizacion de trafico aparte; solo entonces opt-in y secuencia supervisada
  prepare/documental/corteA/ciencia/productos/exportacion/cleanup/corteB/custodia.
  Exit0 no prueba exito. Incertidumbre detiene avance; muerte local no acredita
  cancelacion remota. No reenviar ni renovar un permiso para ocultarla.
- Sin AWS, migraciones reales, workers reales ni Gemini ejecutados por Codex.
