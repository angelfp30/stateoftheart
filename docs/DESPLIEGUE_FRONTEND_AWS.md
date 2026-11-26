# Artefacto frontend para preproducci?n AWS

Incremento de infraestructura del 26 de noviembre de 2026. HEAD inspeccionado:
`7ecc74164b8a3a071006f59955997ac2cb4bd8b5`. Entrega local para revisi?n,
sin staging, commit, push ni conexi?n a EC2.

## Alcance y estado recibido

El responsable confirma P5 publicado y CI funcional aprobado. Esto sustituye
la publicaci?n aplazada de la [fotograf?a anterior](ESTADO_HASTA_P5_2026_11_26.md).

EC2 informado, sin inspecci?n remota: t3.small en us-east-2, Ubuntu 24.04.5,
Nginx, PHP 8.3.6, Composer 2.7.1, PostgreSQL 18.7 y swap de 1 GiB. Usuario
deploy y Deploy Key de solo lectura. Release instalada:
`5fb71cf33ae918ac164e229db0414ee14267feb2`; Composer productivo y parche PDF
verificados, once migraciones aplicadas, APP_KEY generada, shared/.env y
shared/storage persistentes. El enlace storage est? comprobado y documents
es un directorio real. Nginx a?n no sirve Laravel. Gemini y workers File Search
permanecen deshabilitados.

Este incremento genera archivos para una instalaci?n manual posterior. No
configura Nginx, HTTPS, SMTP, servicios ni despliegue autom?tico; no incorpora
OIDC, SSM, secretos o credenciales AWS.

## Comparaci?n con la release instalada

`git diff 5fb71cf33ae918ac164e229db0414ee14267feb2 HEAD` muestra ?nicamente
P5: tres servicios en app/Services/Utilization, tres archivos de pruebas y tres
documentos. No cambia composer.json/composer.lock, package.json/package-lock.json,
configuraci?n, .env.example, migraciones, jobs, rutas, frontend ni workflows.

- Dependencias y versiones: ninguna nueva; se conservan PHP 8.3, Composer 2,
  Node 22 y los lockfiles existentes.
- Migraciones: ninguna nueva; no se necesita repetir las once ya aplicadas.
- Entorno: ninguna variable nueva. EVIDENCE_CORPUS_PATH es un insumo temporal
  de pruebas existente, sin requisito para EC2.
- Persistencia, permisos y colas: sin cambios; P5 solo funciona en testing con
  HTTP fake. No introduce resultados productivos ni un worker nuevo.
- Los requisitos pendientes de Nginx, HTTPS y SMTP pertenecen al primer
  despliegue, no son dependencias nuevas de P5.

No se certifican desde Windows las versiones, permisos o estado real de EC2.

## Qu? produce CI

El workflow tests conserva sus disparadores, job ci, permisos contents:read,
PostgreSQL testing, PHP, Node, npm ci, build y composer ci:check. Solo a?ade dos
pasos posteriores con ?xito obligatorio. Se ejecutan exclusivamente en push
a main; un PR no publica artefactos de su commit de merge provisional.

El build se ejecuta una sola vez. El script tools/package_frontend.sh comprueba
que GITHUB_SHA coincide con el checkout y empaqueta esa salida despu?s de
aprobar las comprobaciones funcionales. Un fallo previo impide empaquetar;
un fallo al empaquetar o subir deja el job fallido. No hay continue-on-error.

Nombre: `frontend-<SHA>-<RUN_ID>-<RUN_ATTEMPT>`. Retenci?n: **tres d?as**.
El artefacto contiene:

- frontend.tar.gz: public/build completo, BUILD_INFO.txt y SHA256SUMS.
- frontend.tar.gz.sha256: checksum SHA-256 del archivo comprimido.

public/build contiene manifest.json, fonts-manifest.json, CSS, JavaScript y
fuentes. Son necesarios por @vite y @fonts en resources/views/app.blade.php.
Iconos, public/index.php y public/.user.ini ya vienen del checkout PHP.
No se necesita otro runtime generado fuera de public/build para el build sin SSR.

BUILD_INFO.txt registra SHA, ejecuci?n/intento, Node/npm efectivos y hashes de
ambos lockfiles. SHA256SUMS cubre cada archivo y BUILD_INFO.txt. La subida usa
la misma acci?n fijada por SHA que el workflow operativo, sin permisos nuevos.
El checksum detecta corrupci?n; la procedencia se establece comprobando adem?s
el repositorio privado, workflow, ejecuci?n aprobada y SHA, no por el checksum solo.

La lista de entrada es ?nicamente public/build y metadatos generados. El script
rechaza enlaces/archivos especiales, archivos ocultos y extensiones ajenas al
runtime permitido, incluidos mapas de fuentes. No empaqueta .env, vendor,
node_modules, c?digo de pruebas, PDF, storage, claves, diarios o evidencias.
No abre el .env real ni inicia Laravel.

La compilaci?n conserva la configuraci?n p?blica del CI. VITE_APP_NAME cae en
Laravel si no est? definido; cambiar APP_NAME en EC2 no recompila el t?tulo del
frontend. Una personalizaci?n futura debe usar configuraci?n p?blica expl?cita,
nunca secretos en variables VITE_.

## Primera generaci?n

Tras revisi?n y autorizaci?n independiente para publicar estos cambios, el
siguiente push a main ejecutar? el CI y podr? producir el artefacto de su SHA.
Esta entrega no hace ese push. Las ejecuciones anteriores no adquieren el paso
nuevo al volver a ejecutarlas. Si caduca un artefacto, puede repetirse la
ejecuci?n que ya incluya este mecanismo y termine correctamente.

El artefacto nuevo no corresponde a la release 5fb71cf instalada: se necesita
una release PHP del mismo SHA indicado por el artefacto. No mezclar c?digo de
un commit con assets de otro, aunque las diferencias actuales sean solo backend.
No se prepara ni activa esa release en este incremento.

## Descargar desde GitHub privado usando Instance Connect

Instance Connect en el navegador da una terminal SSH; no se presupone un bot?n
de subida de archivos ni una clave SSH local. La v?a propuesta es descargar
directamente en EC2 mediante GitHub CLI, actuando como deploy. La Deploy Key
permite leer Git por SSH, pero no descargar artefactos de Actions.

GitHub CLI (`gh`) es una herramienta del operador, no una dependencia de Laravel.
Si falta, instalarla desde las instrucciones oficiales, sin tokens en comandos
de instalaci?n: [instalaci?n de gh](https://github.com/cli/cli/blob/trunk/docs/install_linux.md).
No es necesario abrir nuevos puertos de entrada ni configurar credenciales AWS.

1. En GitHub, abrir Actions ? tests ? ejecuci?n de push a main **completada y
   aprobada**. Copiar su SHA completo, ID de ejecuci?n, intento y nombre exacto
   del artefacto. Verificar el repositorio y que el workflow contiene estos pasos.
2. Entrar por Instance Connect y cambiar a deploy con `sudo -iu deploy` si la
   sesi?n se abri? con otro usuario.
3. Usar un token GitHub temporal de acceso fino, limitado al repositorio privado,
   permiso **Actions: read** y caducidad breve. No reutilizar ni copiar claves AWS
   o la Deploy Key. Introducirlo en un prompt oculto, sin pegarlo en comandos,
   archivos, chat o historial. No activar trazas `set -x`.

Ejecutar como deploy, sustituyendo los cuatro valores entre comillas:

```bash
set -euo pipefail
REPO='ORGANIZACION/REPOSITORIO'
RUN='ID_NUMERICO'
SHA='SHA_COMPLETO_DE_40_CARACTERES'
ARTIFACT="frontend-$SHA-$RUN-INTENTO_NUMERICO"
[[ "$SHA" =~ ^[0-9a-f]{40}$ && "$RUN" =~ ^[0-9]+$ ]]
umask 077
download=$(mktemp -d)
trap 'unset GH_TOKEN' EXIT
read -r -s -p 'Token GitHub temporal: ' GH_TOKEN
printf '\n'
export GH_TOKEN
gh run view "$RUN" --repo "$REPO" \
  --json headSha,status,conclusion,event,headBranch,attempt
```

Antes de continuar, comprobar visualmente SHA exacto, status completed,
conclusion success, event push, headBranch main e intento esperado. Si no
coinciden, detenerse. Mantener la terminal abierta para conservar las variables.

```bash
gh run download "$RUN" --repo "$REPO" --name "$ARTIFACT" --dir "$download"
unset GH_TOKEN
cd "$download"
sha256sum -c frontend.tar.gz.sha256
tar -tvzf frontend.tar.gz
```

La lista debe contener solo public/build y sus descendientes, BUILD_INFO.txt y
SHA256SUMS; sin rutas absolutas, enlaces ni segmentos .. . Ante cualquier
discrepancia, no extraer. El ZIP exterior de GitHub queda extra?do autom?ticamente
por gh. Revocar el token en GitHub al terminar; no se guarda con gh auth login.

## Verificar y copiar a una release del mismo SHA

Este paso manual futuro exige que la release PHP correcta est? preparada,
sin estar sirviendo tr?fico, con Composer y almacenamiento persistente ya
comprobados. No sustituye la preparaci?n del backend ni configura Nginx.

```bash
stage=$(mktemp -d)
tar --extract --gzip --file frontend.tar.gz --directory "$stage" \
  --no-same-owner --no-same-permissions
cd "$stage"
sha256sum -c SHA256SUMS
grep -Fx "sha=$SHA" BUILD_INFO.txt
release="/var/www/stateoftheart/releases/$SHA"
test -d "$release"
test "$(git -C "$release" rev-parse HEAD)" = "$SHA"
# Verificar tambi?n el intento y la ejecuci?n seleccionados.
grep -Fx "run_id=$RUN" BUILD_INFO.txt
cat BUILD_INFO.txt
# Cotejar los hashes de lockfiles con los de la release PHP.
(cd "$release" && sha256sum composer.lock package-lock.json)
```

Detenerse si los hashes o metadatos no coinciden. Si la release no tiene .git,
el responsable debe acreditar el SHA con el procedimiento que la prepar?;
no omitir la comprobaci?n sin una fuente equivalente.

Tras verificar coincidencia y permisos, copiar ?nicamente el directorio build.
Estos comandos rechazan un destino ya existente para evitar mezclar assets:

```bash
test ! -e "$release/public/build"
test ! -L "$release/public/build"
# Assets p?blicos legibles por Nginx; no cambia permisos de datos privados.
find "$stage/public/build" -type d -exec chmod 755 {} +
find "$stage/public/build" -type f -exec chmod 644 {} +
cp -R --preserve=mode "$stage/public/build" "$release/public/build"
(cd "$release" && grep -E '^[0-9a-f]{64} [ *]public/build/' "$stage/SHA256SUMS" | sha256sum -c -)
test ! -e "$release/public/hot"
```

La verificaci?n completa ya se hizo en stage; el segundo cotejo exige todos los
archivos p?blicos, sin ignorar ausencias. BUILD_INFO.txt no se copia al directorio p?blico. Conservar los metadatos
y el paquete en un lugar privado hasta cerrar la revisi?n. No copiar ni cambiar
shared/.env, shared/storage o APP_KEY. No ejecutar composer setup, migraciones
fresh ni limpieza de datos. No activar servicios o cambiar current aqu?.

Alternativa desde el equipo local: descargar el artefacto en GitHub autenticado,
extraer el ZIP y verificar el checksum. Transferir los dos archivos internos por
SCP/SFTP solo si ya existe acceso SSH local autorizado y se comprueba la clave
del servidor. Instance Connect del navegador no concede por s? solo ese acceso;
no abrir SSH a todo Internet para sustituirlo.

## Garant?as y validaci?n

El workflow file-search-linux-operational.yml queda byte por byte intacto.
Conserva sus 42 casos, prerrequisitos, timeout y evidencias. Su resultado no se
convierte en aprobaci?n operativa por publicar assets. Siguen pendientes
failure-db-lock, query-db-lock, http-timeout-descendants, requisitos Ubuntu y
autorizaci?n independiente antes de transporte real.

Las comprobaciones locales y sus l?mites se registran al cierre en este
documento. El primer upload/download en GitHub y la instalaci?n efectiva en EC2
quedan pendientes; no se presentan simulaciones locales como evidencia remota.

## Fuentes operativas

- [Descarga de artefactos privados](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/download-workflow-artifacts).
- [Acci?n upload-artifact](https://github.com/actions/upload-artifact/tree/v4.6.2).
- [Instance Connect](https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/connect-linux-inst-eic.html).
- [Hist?rico Linux](F2_3.md), [hist?rico cient?fico](F2_5.md).

## Evidencia local y cierre para revisi?n

- Bash: sintaxis aprobada. Empaquetado sobre assets locales existentes, en fixture
  temporal sin .env real: 54 entradas tar, manifiestos/fuentes presentes y todos
  los hashes internos y externo cotejados.
- Rechazos comprobados: SHA incorrecto, ejecuci?n ausente, salida preexistente,
  manifiesto de fuentes ausente, .env, PDF, source map y texto ajeno al build.
  Un .env y PDF ficticios fuera de public/build no entran al paquete.
- Alterar un asset o el tar invalida sus checksums. La primera ejecuci?n del
  comprobador local necesit? adaptar su lector al indicador de modo binario
  de sha256sum en Windows; el empaquetador no requiri? correcci?n por ello.
- actionlint 1.7.12 port?til oficial, checksum de distribuci?n cotejado: ambos
  workflows aprobados, sin ShellCheck/Pyflakes externos. Sintaxis Bash verificada
  por separado; no se certifica ejecuci?n Linux de este nuevo paso.
- Comparaci?n estructural: prefijo del CI original conservado ?ntegramente,
  un solo build, empaquetado posterior y solo push/main. Workflow Linux
  conservado byte por byte.
- Evidencia saneada en storage/app/private/deployment-validation/packaging.txt,
  ignorada por Git. No contiene paquete productivo ni datos del responsable.
- Markdown y enlaces locales, diff y estado Git se comprueban al cerrar. No se
  ejecutan suites cient?ficas, PostgreSQL, llamadas reales ni comandos en EC2.
- Primer build con este mecanismo, upload/download remoto y permisos efectivos
  de assets en Ubuntu pendientes de publicaci?n y revisi?n; no son resultados
  acreditados por estas comprobaciones.
