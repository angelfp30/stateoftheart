# Integracion AWS y primer corpus supervisado

> Actualizacion del 30/11: [habilitacion supervisada](HABILITACION_GEMINI_SUPERVISADA.md)
> sustituye los pendientes historicos de pin, aprobacion Linux y opt-in.
> La prueba FPM de la release final y el permiso individual siguen pendientes.

Decision vigente del responsable, 29 de noviembre de 2026. El primer corpus
completo y el video de la interfaz son prioritarios; los expertos reciben
materiales exportados. Los 25 corpus siguen planificados, sin exigir completarlos
antes de entrega. Este incremento solo integra localmente y prepara instrucciones:
no publica, instala, migra, autoriza permisos ni abre transporte.

## Integracion y evidencia conservada

Rama integrate/aws-supervised-trial desde fix/linux-boundary-conformance
3eb859e2420c07a4ef2f749520376364619e00b2, fusionada con
feat/supervised-trial-tools 0689e03502a56ceedc6a187c1fcc12f2f299744a.
Durante aquella integracion local main permanecio en
15d2b39615b660048e121b6503417f216df9e892; las dos ramas fuente
conservan sus referencias. El conflicto en ESTADO_ACTUAL se resuelve conservando
historiales y esta decision posterior.

El responsable confirma boundary 15/15 sobre b01b8f1 (422 aserciones, 39.97 s),
blocked 3/3 sobre cc25a928 (90 aserciones) y scientific 5/5 sobre 3eb859e.
La nueva confirmacion scientific se registra como recibida: no se dispone aqui
de su nuevo run ni artefactos para cotejarlo independientemente. No reinterpretar
como actual el antiguo resultado 4/5. Workers, unidades base, coordinadores,
plazos y controles productivos permanecen sin cambios en esta integracion.

Las herramientas cambian solo la frontera de instalacion: admiten la conexion
PostgreSQL configurada de la plataforma, verificando BD y rol efectivos. CLI
production, raiz real releases/SHA y shared/storage exactos; no testing en modo
production. Ingesta/exportacion siguen bloqueando HTTP. Los ejemplos de drop-in
conservan sus nombres historicos experiment-* pero apuntan a la instalacion
existente; son opcionales y fijan SHA, no crean servicios distintos.

## Diferencias frente a la release activa 8d8f31f

- Cinco migraciones nuevas respecto de las once recibidas: procesamiento,
  continuacion P5/P6, metadatos bibliograficos, perfil proveedor y vinculacion de
  autorizacion cientifica. Cotejar migrate:status contra esa BD antes de actuar;
  no asumir automaticamente que ya estan aplicadas.
- Composer incorpora phpoffice/phpword 1.4.0 y phpoffice/math 0.3.0 del lockfile.
  PHP 8.3 y extensiones inspeccionadas se mantienen; Composer de produccion,
  parche PDF obligatorio y check-platform-reqs verifican la candidata efectiva.
- Interfaz cientifica, lectores/productos, herramientas CLI, colas y frontera
  systemd son nuevos respecto de la release activa. Requieren assets del mismo
  SHA, permisos runtime y preflight. No necesitan otra BD/APP_KEY/storage.
- Grupo runtime y worker ya existen. www-data aun necesita pertenecer al grupo,
  UMask=0007 y pruebas efectivas de FPM/worker. No dar sudo al worker ni compartir UID.
- Nginx, dominio, HTTPS, SMTP y autenticacion actuales se reutilizan. Sin Node en
  EC2, OIDC, SSM, nuevas cuentas de expertos ni servicios adicionales.

## Instalacion minima posterior, con autorizacion separada

1. Revisar/publicar la integracion por el responsable. Conservar CI funcional y
   Linux completo automaticos en main/PR. No repetir manualmente scopes ya
   acreditados si no hay cambios causales; los automatismos no se modifican.
   El artefacto frontend solo se genera tras CI aprobado de push a main, NO de
   esta rama por si sola ni de un SHA sintetico de PR. Necesita publicacion e
   integracion futuras autorizadas. Retencion: tres dias, descarga anticipada.
2. Preparar release independiente bajo /var/www/stateoftheart/releases/SHA.
   Codigo desde Git con Deploy Key readonly, revision exacta de git rev-parse
   HEAD, sin copiar vendor/caches entre releases. Enlazar shared/.env y
   shared/storage existentes; no regenerar APP_KEY, crear BD ni copiar datos.
   Preparar como deploy, no como root ni worker. Ningun daemon activo al cambiar
   release; las unidades de un ensayo pueden fijarse al SHA revisado.
3. Desde la candidata, Composer install --no-dev --prefer-dist --no-interaction
   --optimize-autoloader; ejecutar composer pdfparser:patch y composer
   check-platform-reqs --no-dev. No composer update/setup ni npm en EC2. Mantener
   bootstrap/cache y todo codigo/ancestros readonly para worker; package:discover
   se realiza como propietario del codigo antes de proteger la candidata.
4. Descargar por gh autenticado el artefacto privado del SHA y run aprobados:
   [procedimiento y verificaciones](DESPLIEGUE_FRONTEND_AWS.md). La Deploy Key
   no autentica Actions. Token temporal Actions:read, prompt oculto, no persistir;
   verificar procedencia, SHA/run/intento, lockfiles, checksum externo e internos.
   Instalar public/build en la candidata; no BUILD_INFO en public ni public/hot.
5. Antes de modificar datos: respaldo actualizado cifrado de BD, storage y
   configuracion, SHA/APP_KEY custodiados aparte, checksum y copia externa segura.
   Reutilizar ensayo de restauracion anterior, salvo cambios que lo invaliden.
   La contrasena GPG manual no se guarda ni se automatiza en texto plano.
6. En ventana corta de mantenimiento sin jobs activos, el administrador incorpora
   www-data al grupo runtime (usermod -aG), instala el drop-in FPM UMask=0007 y
   reinicia FPM. Revisar permisos/ACL de rutas reales afectadas; archivos privados
   0660 y directorios 2770, sin otros usuarios; documents directorio real.
   Precrear locks compartidos con setgid; conservar inodes de locks/diarios.
   No chmod masivo de historicos ni dar escritura de codigo/cache/config al worker.
   shared/.env debe ser legible por FPM/worker autorizados y no escribible por ellos.
7. Instalar plantillas root-owned originales, EnvironmentFile por instancia
   solo con operador y ledger exacto RW. No enable ni inicio de workers reales.
   [Preflight](PREFLIGHT_EC2_SUPERVISADO.md) sobre recursos sinteticos aislados:
   www-data/worker, fsync/locks/publicacion privada, autoridad readonly/diario +a,
   capacidades/unidades, descendientes y PG antes de liberar lock observador.
   Reutilizar versiones/append-only acreditados si la instalacion no los invalida.
8. Consultar php artisan migrate:status --env=production en candidata; despues
   del respaldo y autorizacion explicita, migrate --force una sola vez sobre
   BD actual. Nunca pruebas reconstructivas ni migrate:fresh/reset. Conservar
   .env/APP_KEY/storage y comprobar relectura de documentos anteriores.
9. Cache de configuracion/rutas/vistas generada por deploy para la candidata
   usando configuracion protegida correcta, sin caches de otra release. No
   guardar secretos en public. Mantener todos los opt-ins reales cerrados.
   Hacer el cambio atomico del enlace current en el mismo filesystem, reiniciar
   FPM para vaciar OPcache y comprobar HTTPS, login, proyectos/PDF y productos.
   Conservar release anterior; no eliminarla mientras dure la revision.

Los pasos 6-9 son un procedimiento propuesto, NO operaciones ya autorizadas en
AWS. El mantenimiento y las migraciones requieren backup reciente y confirmacion
de cero jobs/leases/operaciones abiertas. Para un enlace atomico, preparar un
nombre temporal nuevo junto a current, verificar su destino SHA y usar rename
(mv -T) sobre current; no borrar primero el enlace activo. Registrar origen y destino.

Fallo antes de activar: candidata no sirve trafico, conservar evidencia. Fallo
despues: detener workers y restaurar enlace de codigo solo si el esquema nuevo
es compatible; no ejecutar down a ciegas. Rollback de codigo no restaura BD.
Restauracion de datos exige decision explicita, copia cifrada y reconciliacion
de operaciones remotas/diarios; nunca repetir solicitudes inciertas para recuperar.
Retener candidata, anterior y evidencias necesarias; purgar despues solo releases
inactivas revisadas, nunca shared ni permisos/diarios abiertos.

## Interfaz y video

| Operacion                                             | Interfaz actual                             | CLI supervisada                              |
| ----------------------------------------------------- | ------------------------------------------- | -------------------------------------------- |
| Login del responsable, proyectos, tema y PDF privados | Si; cuenta verificada existente             | Ingesta opcional con mismo owner_id          |
| Bibliografia manual y descarga de originales          | Si, autorizacion por propietario            | Importacion valida metadatos normales        |
| Crear run real, permiso, prepare y colas reales       | No; inicio web permanece cerrado            | trial-packet, firma individual y trial-work  |
| Progreso de run creado en CLI                         | Si, listado en proyecto y analyses/ID       | trial-observe, checkpoint canonico           |
| Extraccion, brechas, P3-P6 y trazabilidad persistidos | Si, lectores existentes                     | Products y export-corpus                     |
| DOCX/HTML/JSON verificados                            | Si, descargas autenticadas existentes       | Exportacion completa y hashes                |
| Diario/permiso, cortes y paquete evaluators/custody   | No se publican como carpeta web             | Custodia/transferencia privada               |
| Limpieza y corte B                                    | No autorizacion de limpieza general por web | Consentimiento y continuaciones supervisadas |

Las rutas de vista/descarga no requieren abrir transporte ni adjuntar autoridad
para leer; ScientificResults valida identidad/fingerprint/recibos y productos
con APP_KEY estable. La disponibilidad de DOCX depende del resultado persistido;
parcial o simulacion se rotulan como tales. No se ha acreditado aun el proveedor
real ni un run autentico en EC2. El video puede mostrar la carga, ejecucion CLI
supervisada y consulta/descarga por web del MISMO proyecto/propietario. No existe
un boton web nuevo para iniciar Gemini. No filmar permisos, claves, diarios,
contrasenas o consola con contenido sensible. En la demostracion no cambiar ni
borrar PDF del corpus congelado mientras el run este activo.

## Habilitacion posterior: orden y barreras

1. Conformidad Ubuntu recibida; cotejar artefactos del scientific final cuando
   esten disponibles. Preparar candidata cerrada en EC2 y acreditar alli las
   propiedades exigibles, incluido FPM compartido. La evidencia CI no reemplaza
   al preflight del host. No poner true a la constante antes de esa evidencia.
2. Obtener tamanos reales automaticamente con import-corpus; aprobar politica
   documental segun suma/limites funcionales y presupuesto por corpus. El 1 MiB
   sintetico no se amplifica preventivamente. Plan protegido y manifiesto firmado
   deben coincidir. Conservar 375000 bytes por solicitud cientifica, 64 MiB,
   capacidad compartida 126/15000 y presupuestos propuestos 86/19/40 sin ampliarlos.
   Consultar cuotas/coste y capacidad efectiva antes del primer permiso.
3. Autoridad RSA-SHA256 real solo tras aprobacion independiente: clave privada
   cifrada fuera de EC2/repositorio; publica root-owned en ROOT fijo. Aprobar
   pin de SHA256 de bytes exactos de authority.pub y revision de quien firma.
4. Un incremento de habilitacion posterior debe cambiar AUTHORITY_SHA256 y
   LINUX_OPERATIONALLY_APPROVED solo tras aprobar evidencia. Debe definir un
   opt-in CLI protegido cerrado por defecto para file_search.allow_real, proyecto
   proveedor y politica, con validacion fail-closed; no basta agregar variables
   a .env: config/file_search.php sigue fijando false/null/capacidad cero.
   No abrir gemini.allow_real global ni el inicio web. Esta integracion no cambia
   esas barreras ni implementa aun el lector de configuracion protegida.
5. Publicar/aprobar ese SHA final y su artefacto exacto, promover una sola release
   activa una vez. Se puede preacreditar la candidata cerrada sin cambiar current;
   los cambios posteriores de pin/constante requieren verificar delta, configuracion
   y CI del SHA final. No reutilizar artefactos de otro SHA para evitar un build:
   las barreras estan en codigo, por lo que hoy requieren otro commit. Evitar
   dos cambios de current, no saltarse la revision ni el CI automatico.
6. Solo despues: consentimiento, un unico run, trial-packet con propietario/7 IDs,
   issued_at entre created_at y created_at+5 min (sin esperar cinco minutos),
   firma individual offline, verificacion e instalacion administrativa; sin
   reemplazar permiso activo/diario incierto. Operador OS firmado debe coincidir
   con la identidad efectiva stateoftheart-worker, distinto del owner_id de BD.
7. Prepare -> documental/corte A -> ciencia -> productos/verificacion y consulta
   web -> exportacion -> cleanup/continuaciones/corte B -> exportacion final.
   Consultar checkpoints canonicos y detener ante incertidumbre, expiracion,
   gasto inesperado o cierre ausente. exit=0 no es finalizacion cientifica.
   No repetir transporte incierto. Muerte local no certifica cancelacion remota.

Herramientas y ejemplos de entrada/exportacion en
[CORPUS_CLI_PRIVADO](CORPUS_CLI_PRIVADO.md); firma/checkpoints en
[HERRAMIENTAS_ENSAYO_SUPERVISADO](HERRAMIENTAS_ENSAYO_SUPERVISADO.md).
Publicacion, instalacion/migraciones/permisos EC2, politica/costes y habilitacion
siguen requiriendo autorizaciones posteriores. No hace falta otra instalacion
ni cuentas de expertos para obtener resultados evaluables.

## Validacion local de esta integracion

Resultados en [ESTADO_ACTUAL](ESTADO_ACTUAL.md): ingesta 2/52, identidad BD
1/6, tres regresiones GUI aprobadas y nueva prueba production 1/23; PHPStan
cero errores. El caso nuevo requirio enviar CSRF de sesion al salir de testing;
se corrigio solo la prueba y se repitio unicamente ese caso. Pruebas con datos ficticios,
APP_ENV=testing y stateoftheart_testing; la comprobacion de interfaz production
cambia solo el entorno del contenedor durante lecturas y lo restaura antes de
teardown. No hay migraciones sobre BD real. Reutilizar pruebas aprobadas de
herramientas y workers; este incremento no reacredita Linux ni Gemini.

## Correccion Unit tras publicacion de main

La integracion y el ajuste de formato JSON se publicaron. CI funcional sobre
5679e55633d65bf6a8e517aa08bcd99aae833329: 1798 aprobadas, 13 errores de
SupervisedTrialPacketTest, una omitida, 20147 aserciones, 1618.89 s (datos del
responsable). No son trece defectos del firmador: todos nacen del mismo config
sin contenedor inicializado para ese archivo Unit.

tests/bootstrap.php construye una aplicacion parcial con config para la guarda
de BD. Ejecutar solo SupervisedTrialPacketTest aprovechaba accidentalmente ese
estado: 13/37 aprobadas antes de corregir. ScientificProfileTest usa Tests/TestCase
y su teardown vacia el contenedor. La prueba de paquetes heredaba PHPUnit puro
(solo Feature recibe Tests/TestCase globalmente en Pest), de modo que no recreaba
config antes de usar AnalysisConfiguration::defaults(2) en su fixture.
Reproduccion causal en proceso nuevo: ScientificProfileTest seguido del archivo
afectado, 22 aprobadas y los mismos 13 errores Target class [config] does not exist.

Correccion minima: declarar Tests/TestCase en SupervisedTrialPacketTest. No se
modifican fixture, produccion, configuracion, contratos, modelos ni presupuestos.
El firmador sigue creando su propio Container con Repository exclusivamente
scientific, sin kernel/dotenv/BD/HTTP. Sus subprocesos inspect/sign/verify y
rechazos existentes ahora llevan una comprobacion de cierre: falla si se carga
Application/Dotenv, aparecen bindings db/http/env o el repositorio deja de ser
exclusivamente scientific. Solo claves sinteticas cifradas; limpieza del temporal.

Validacion corregida en procesos PHP nuevos: archivo afectado 13 pruebas/37
aserciones; junto a ScientificProfileTest y ScientificClientTest, 72/217 aprobadas.
El caso CLI ejecuta programas hijos independientes, sin heredar el contenedor PHP.
PHPStan nivel 7 sobre todos los paths configurados: cero errores. Pint del
archivo afectado, formato Markdown/enlaces y diff aprobados; no repetir suite funcional completa
ni los aproximadamente 31 minutos Linux por este cambio exclusivamente de pruebas.

La omision esperada del CI es BibliographyLegacyTest: reads the bibliography
baseline produced by the previous implementation. Requiere el baseline privado
validation/bibliography/legacy-v1.json en scientific_products, no versionado ni
creado/restaurado por el workflow. Sin ese archivo se omite explicitamente,
como documenta BIBLIOGRAFIA_MINIMA_MVP; no fabricar una copia con codigo nuevo
ni publicar evidencia privada para volverlo verde. No se aporto el JUnit final
de esa ejecucion para cotejar independientemente su etiqueta skipped.

El responsable informa Linux Operational completo aprobado y preflight EC2
90 s aprobado: watchdog, status 9, MainPID cero y backend desaparecido antes de
liberar holder. Preflight 150 s sigue pendiente de resultado. Candidata
5679e556 descargada, Composer/parche/requisitos aprobados y cinco migraciones
pendientes; current sigue 8d8f31f. Esta correccion no invalida contencion/workers
ni exige modificar la candidata PHP; el artefacto frontend desplegable debe
seguir correspondiendo al SHA final cuyo CI funcional apruebe. No se accede a
AWS ni se aplican migraciones/habilitaciones desde este incremento.
