# Corpus academico por CLI en la plataforma existente

Implementacion preparada para revision. No se ha ejecutado en EC2 ni habilita
Gemini, permisos o migraciones reales. Prioridad: primer corpus autentico y
evaluable; 25 corpus siguen planificados sin ser condicion de entrega. Capacidad
compartida y presupuestos intactos. La decision vigente integra las herramientas en la plataforma AWS existente,
con interfaz para el video y procesamiento exclusivo del responsable.

## Rutas y barreras

Fuera de testing los comandos requieren CLI, APP_ENV=production y PostgreSQL.
Contrastan BD y rol efectivos con la conexion configurada de la aplicacion;
rechazan nombres vacios y stateoftheart_testing fuera de testing. El codigo real
debe estar en /var/www/stateoftheart/releases/SHA_DE_40_HEX y storage debe resolver
a /var/www/stateoftheart/shared/storage. No se requiere otra BD, rol, APP_KEY o
instalacion. En testing permanece TestingDatabaseGuard sobre stateoftheart_testing.
Entradas/salidas bajo app/private, sin permisos para otros usuarios en Linux;
HTTP bloqueado durante ingesta/exportacion. Ver [integracion vigente](INTEGRACION_AWS_SUPERVISADA.md).

Los ejemplos siguientes son para una instalacion futura autorizada. APP apunta
siempre al SHA aprobado e inmutable, nunca a current. No ejecutar los marcadores
literales SHA_APROBADO/OWNER/RUN; no usar ejemplos ficticios como permisos reales.

```bash
APP=/var/www/stateoftheart/releases/SHA_APROBADO
PRIVATE=/var/www/stateoftheart/shared/storage/app/private
```

## Propietario de CLI e interfaz

Para el video, reutilizar la cuenta verificada del responsable en la BD actual.
El mismo owner_id permite consultar proyectos, documentos y runs desde la web.
Como alternativa solo CLI, crear un propietario UNA vez con
CreateNewUser, la accion normal de Fortify. No copiar cuentas de expertos ni
marcar email_verified_at a mano. Gate::forUser usa al propietario canonico; no
se necesita iniciar sesion web para administrar una ingesta CLI.

Preparar una sesion administrativa con la configuracion privada; ejemplo de
propiedades comunes de una unidad efimera, sin credenciales en argumentos:

```bash
private_props=(-p User=stateoftheart-worker -p Group=stateoftheart-runtime
  -p UMask=0007 -p NoNewPrivileges=yes -p CapabilityBoundingSet= -p AmbientCapabilities=
  -p ProtectSystem=strict -p ProtectControlGroups=yes -p Delegate=no -p PrivateTmp=yes
  -p KillMode=control-group -p KillSignal=SIGKILL -p SendSIGKILL=yes
  -p TimeoutStopSec=1s -p RuntimeMaxSec=300s -p "WorkingDirectory=$APP"
  -p "ReadWritePaths=/var/www/stateoftheart/shared/storage"
  )
corpus_cli() {
  local token
  token=$(cat /proc/sys/kernel/random/uuid)
  sudo systemd-run --quiet --wait --pipe --collect --service-type=exec \
    --unit="sota-corpus-$token" "${private_props[@]}" \
    --setenv=APP_ENV=production \
    --setenv=LARAVEL_STORAGE_PATH=/var/www/stateoftheart/shared/storage \
    /usr/bin/php "$APP/artisan" "$@"
}
```

300 s acota la herramienta local; no cambia deadlines de jobs cientificos.
Los wrappers de prepare/work/science/cleanup siguen usando sus limites propios.

Solo si no existe propietario, ajustar nombre/email del responsable y ejecutar
una vez la accion normal (PHP no corre como root; sudo solo inicia la unidad):

```bash
sudo systemd-run --quiet --wait --pipe --collect --service-type=exec \
  --unit="sota-owner-$(cat /proc/sys/kernel/random/uuid)" "${private_props[@]}" \
  --setenv=APP_ENV=production \
  --setenv=LARAVEL_STORAGE_PATH=/var/www/stateoftheart/shared/storage \
  /usr/bin/php -r '
    require "vendor/autoload.php";
    $app=require "bootstrap/app.php";
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    App\Services\Operations\ExperimentalCorpusFiles::guard();
    $password="Aa1".Illuminate\Support\Str::random(61);
    $owner=app(App\Actions\Fortify\CreateNewUser::class)->create([
      "name"=>"Responsable experimental", "email"=>"responsable@example.test",
      "password"=>$password, "password_confirmation"=>$password]);
    unset($password);
    echo "owner_id=".$owner->id.PHP_EOL;'
```

No imprime ni guarda la contrasena aleatoria en claro. Solo queda su hash;
la cuenta no requiere login para CLI. No emite Registered ni envia correo al
llamar directamente a la accion existente; se conserva MustVerifyEmail para web.
Las reglas actuales de contrasena son locales. Si cambia esa politica, revisar
el procedimiento. Sustituir el email de ejemplo por el aprobado; no crear
cuentas reales con esta documentacion sin la autorizacion operativa posterior.

## Manifiesto e ingesta

Colocar siete originales y manifest.json en una carpeta nueva privada,
PRIVATE/imports/corpus-01, legible por worker. No modificar permisos historicos
ni colocar PDF en public/storage. Cada PDF pasa por UploadDocument y su PdfProbe
real: MIME/tamano/estructura, hashes, reserva, escritura y publicacion normales.
El modo test de UploadedFile acepta un archivo CLI en vez de is_uploaded_file;
NO cambia APP_ENV ni simula el inspector o el resultado de la ingesta.

Manifiesto completo de ejemplo (los datos bibliograficos son opcionales):

```json
{
    "corpus_id": "corpus-01",
    "title": "Corpus academico 01",
    "research_topic": "Tema comparativo aprobado por el investigador",
    "documents": [
        {
            "file": "articulo-01.pdf",
            "bibliographic_metadata": {
                "title": "Titulo transcrito manualmente",
                "authors": ["Apellido, Nombre"],
                "year": 2024,
                "journal": "Revista transcrita",
                "doi": "10.1234/ejemplo"
            }
        },
        { "file": "articulo-02.pdf" },
        { "file": "articulo-03.pdf" },
        { "file": "articulo-04.pdf" },
        { "file": "articulo-05.pdf" },
        { "file": "articulo-06.pdf" },
        { "file": "articulo-07.pdf" }
    ]
}
```

El orden del array es el orden cientifico que se pasara a trial-packet. Se
aceptan solo basenames, siete entradas y originales distintos; no subdirectorios,
enlaces ni traversal. No se calculan hashes manualmente. Titulo/tema reutilizan
StoreProjectRequest; los cinco campos bibliograficos reutilizan
BibliographicMetadata::validate. Son datos declarados, no verificados por API.

```bash
corpus_cli documents:import-corpus "$PRIVATE/imports/corpus-01/manifest.json" \
  --owner=OWNER --from="$PRIVATE/imports/corpus-01"
```

Salida: owner_id, project_id, lista ordenada document_id/position/bytes/sha256,
corpus_bytes, ruta ingestion y analysis_started=false. El recibo completo queda
en PRIVATE/corpus-imports/HASH/ingestion.json; progress.jsonl conserva los IDs de
cada paso con fsync. No se crea run, admision cientifica ni jobs.

Una carpeta de claim exclusiva por propietario/corpus_id impide reimportar a
ciegas tras fallo. Si el tercer PDF falla, se conservan proyecto y documentos
anteriores y no se publica ingestion.json completo. Revisar progress y corregir
por los flujos normales antes de decidir una recuperacion administrativa; no
borrar claims ni iniciar analisis automaticamente. No existe reanudacion ciega.
Mantener corpus_id unico; la siguiente ingesta usa otro ID y carpeta.

Usar los IDs del recibo para trial-packet existente, con politica de bytes
aprobada a partir de corpus_bytes. La autoridad y el permiso son posteriores;
issued_at debe quedar dentro de cinco minutos de crear el run. Ingestar primero
permite preparar con calma originales y referencias sin consumir ese plazo.

## Exportacion verificable

Ejecutar products mediante el procedimiento existente antes de exportar. El
exportador no genera ni regenera resultados, no cambia estados ni envia HTTP:

```bash
corpus_cli scientific:export-corpus RUN --owner=OWNER \
  --ingestion="$PRIVATE/corpus-imports/HASH/ingestion.json" \
  --out="$PRIVATE/exports/corpus-01-pre-cierre" --release-sha=SHA_APROBADO
```

Crear previamente PRIVATE/exports privado, sin salida preexistente. Fuera de
testing, release-sha debe coincidir con el nombre real de la release instalada.
El recibo debe coincidir con propietario, proyecto y los siete snapshots, en
orden, tamano, hash y bibliografia. Gate y los lectores verificados siguen activos.

Por defecto exige procedencia gemini_live/live, permiso cientifico vinculado y
availability=technically_complete. Un resultado autentico parcial requiere la
opcion explicita --allow-partial y conserva su etiqueta partial/estados; no
presentarlo como corpus completo evaluable. --fixture solo funciona en testing,
exige http_fake y etiqueta siempre simulation_only=true; nunca autoriza Gemini.

| Destino                                 | Contenido                                                                                              |
| --------------------------------------- | ------------------------------------------------------------------------------------------------------ |
| evaluators/state-of-the-art.docx        | Sintesis existente cuando esta disponible                                                              |
| evaluators/reports.html y reports.json  | Productos existentes: extraccion, hallazgos, brechas, seleccion, escritura, utilizacion y trazabilidad |
| evaluators/articles/D1.json ... D7.json | Paquetes P1 verificados con F2.4; solo articulos completados en una exportacion parcial                |
| evaluators/originals/D1.pdf ... D7.pdf  | Originales leidos por verifiedStream y contrastados otra vez con hash/bytes congelados                 |
| evaluators/catalogue.json               | Orden, IDs, nombre archivado, SHA, tamano y bibliografia manual de los siete documentos                |
| evaluators/corpus.json y SHA256SUMS     | Identidad corpus/run/fingerprint/release, procedencia, disponibilidad, cierre y hashes                 |
| custody/                                | Recibo de ingesta, estados, cortes A/B disponibles y recibos cientificos cifrados verificados          |
| index.json                              | Inventario SHA256/tamanos de todos los archivos de exportacion                                         |

ScientificProducts::read verifica fuente y manifiesto; ScientificResults::get
verifica los paquetes por articulo y sus dependencias. No se crea un formato
cientifico alternativo ni se implementan fichas de evaluacion dentro del sistema.
Los materiales permiten evaluar externamente; no se certifica validez semantica
ni APA/bibliografia verificada. scientifically_approved permanece false.

Cada exportacion escribe archivos exclusivos en una carpeta pending privada y
publica mediante rename solo tras comprobar integridad/fuente estable. Un lock
exclusivo evita sobreescritura/concurrencia. Fallos conservan pending/lock para
revision, sin publicar la salida final ni cambiar inodes de originales, locks,
recibos o diarios. No repetir usando el mismo destino ni borrar evidencias sin
revision. Un destino NUEVO permite volver a exportar despues del corte B.

Pre-cierre: productos completos pueden custodiarse aunque closure_verified=false.
Despues de cleanup/corte B, exportar a corpus-01-final y exigir cierre verificado,
cadena A->B y ausencia remota registrada antes de otro corpus. Un corpus completo
cientificamente no equivale por si solo a limpieza remota completada.

Entregar a evaluadores SOLO evaluators, con derecho de compartir los PDF y
custodia segura. No exponer .env, APP_KEY, contrasenas, claves de firma o logs.
El responsable debe copiar administrativamente la autoridad publica, permiso,
hash y diario completos y cerrados al archivo privado; el comando no adquiere
sudo ni necesita leer fuera del runtime para ampliar esa custodia. Mantener la
clave privada fuera de EC2. No modificar/truncar el ledger para empaquetarlo.

La transferencia externa cifrada sigue siendo un paso imprescindible pendiente
de elegir/probar con el responsable usando los accesos disponibles. Generar una
carpeta en EC2 no acredita descarga. Las descargas autenticadas de DOCX/HTML/JSON existentes son validas para el
video; el paquete completo evaluators/custody sigue requiriendo transferencia
privada del responsable. No convertirlo en un directorio publico. Custodiar APP_KEY por separado para futuros recibos cifrados.

## Instalacion minima vigente

La instalacion CLI independiente queda sustituida por la
[ruta AWS integrada](INTEGRACION_AWS_SUPERVISADA.md). Reutilizar BD, APP_KEY,
storage persistente y cuenta del responsable. La candidata permanece inactiva
hasta respaldo, permisos, migraciones autorizadas, assets verificados y revision.
Los ejemplos [documental](../ops/systemd/experiment-document.conf.example) y
[cientifico](../ops/systemd/experiment-science.conf.example) ahora fijan el SHA
bajo la raiz existente y el mismo storage. Son drop-ins opcionales revisables;
no alteran las plantillas ni conceden acceso a directorios de autoridad.

Boundary 15/15, blocked 3/3 y scientific 5/5 recibidos del responsable.
[Preflight EC2](PREFLIGHT_EC2_SUPERVISADO.md) sigue pendiente para esta instalacion;
no ejecutar Pest ni reconstrucciones sobre la BD de corpus. La habilitacion real
requiere despues evidencia efectiva y autorizacion separada. Los comandos,
firmas individuales, checkpoints y cierre A/B siguen siendo los mismos.

## Validacion y limites

Datos ficticios, HTTP fake cerrado, PostgreSQL stateoftheart_testing. Ingesta
incluye siete inspecciones PDF reales, hashes/metadata, negativos, progreso
parcial, ausencia de analisis/HTTP y propietario normal sin SMTP. Exportacion
usa productos ficticios de siete documentos solo como fixture para verificar
lectores/exportacion: no reacredita el recorrido cientifico integrado.

Regresiones de los dos bloques extraidos: ProjectCrud y BibliographicMetadata.
El worktree no tenia manifest Vite; se reutilizo SOLO su manifest local ignorado,
sin recompilar, para los seis casos de vistas que lo necesitaban. No es una
dependencia de la release CLI. No se cambia el contrato cientifico ni sus limites.
Resultados efectivos en ESTADO_ACTUAL/entrega; Windows no acredita POSIX, cgroups
ni EC2. Ningun comando de este documento se ha ejecutado en AWS.
