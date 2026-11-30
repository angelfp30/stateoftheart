# Boundary, capacidad y ejecución privada supervisada

> Decision posterior: se conserva este historial; la instalacion CLI separada
> queda sustituida por [integracion AWS con interfaz](INTEGRACION_AWS_SUPERVISADA.md).
> El responsable informa boundary 15/15, blocked 3/3 y scientific 5/5 aprobados.
> La conformidad EC2 y habilitacion real siguen pendientes. Primer corpus prioritario.

> Prioridad posterior: primer corpus autentico; ampliacion de capacidad y R0+3150
> pospuestos. Consultar [estado vigente](PRIMER_CORPUS_PRIVADO.md). Los valores
> ampliados de este documento quedan como analisis historico, sin autorizacion.

Actualizado: 29 de noviembre de 2026. Análisis y corrección de fixtures;
no habilita transporte, permisos reales ni despliegues.

## Evidencia recibida y límites

- Worktree original: fix/linux-boundary-conformance, base cc25a92823081598aa9dd45ba0fe9916e6d57d81.
- environment.json cotejado: SHA, workflow_sha y checkout_sha coinciden con esa
  base; workflow file-search-linux-operational, dispatch boundary, run
  46323723630/1, Ubuntu 24.04.5, systemd 255.4-1ubuntu8.19 y PHP 8.3.37.
- JUnit: 11 aprobadas, 1 fallo, 3 pendientes; 374 aserciones. Los jobs inocuos
  documental y científico completan boot/options/processing/http/processed/exit
  (133/137 aserciones). Interoperabilidad privada aprobada con 65 aserciones.
- El último registro conserva boot/fixture_error y exit=1, pero la versión
  anterior del exportador conservaba solo el nombre de fixture_error si no
  contenía exception. No recupera su mensaje original ni la sonda de rutas.
- El responsable comunica blocked aprobado: 3 pruebas, 90 aserciones, 272.46 s,
  sobre cc25a928. Scientific sigue pendiente: no se afirma conformidad conjunta.
- Se conserva, sin integrar ni modificar, la rama feat/supervised-trial-tools
  en 8b28b4c759c3492fec3425b14df9c07bff64c661 y su worktree separado.
- EC2: el responsable acredita append, lectura, fsync y rechazo de truncado
  del diario sintético bajo el worker. Esa evidencia aislada no acredita la
  instalación completa ni autoriza tráfico real.

## Corrección del negativo de código modificable

La fixture mutable-code seleccionaba un base_path ficticio para ejercitar el
**guard productivo**, sin cargar ejecutables desde ese directorio. Laravel
Application::setBasePath vuelve a enlazar path.storage: sin una ruta storage
explícita, storage_path pasa a mutable_code_root/storage.

El listener observador de WorkerStarting se registra antes del listener del
guard y ejecuta snapshot. Este exige los directorios reales
framework/testing/document-locks y file-search-locks. Al buscarlos bajo la
nueva raíz ficticia, lanza RuntimeException (CI shared lock root unavailable)
antes de emitir options y antes de evaluar worker_boundary_mutable_code.
La secuencia boot/fixture_error sin options concuerda con ese recorrido.
El texto original no quedó en los artefactos: la causa se establece mediante
el recorrido del código y la reproducción portable del enlace de rutas,
no por un mensaje recuperado del runner.

Cambios limitados al harness:

- Anclar storage_path con useStoragePath antes de seleccionar el código
  ficticio. Los locks, caché y mantenimiento siguen en el runtime real.
- Crear explícitamente el centinela artisan 0660 y directorios 2770, en el
  grupo heredado de la raíz sintética. No depender del umask del observador
  para demostrar escritura efectiva. Solo se modifica material sintético.
- Añadir clase/origen sanitizados al fixture_error posterior a boot y
  conservar sus campos en fixture_failures dentro de observations.jsonl.
  Se mantienen marcador, observador, stderr y tratamiento terminal existentes.
- La prueba conserva el rechazo exacto worker_boundary_mutable_code, la sonda
  efectiva de apertura, identidad dedicada, ausencia de processing/HTTP y
  cero jobs reservados. Un RuntimeException genérico continúa siendo fallo.

SystemdWorkerBoundary, producción, capacidades, aislamiento, plazos,
configuración de discos y contratos científicos no se modifican.

### Tres escenarios siguientes revisados

| Escenario               | Mecanismo y comprobaciones conservadas                                                                             | Relación con el defecto                                   |
| ----------------------- | ------------------------------------------------------------------------------------------------------------------ | --------------------------------------------------------- |
| missing-notify          | Suprime NOTIFY_SOCKET; exige options, rechazo worker_boundary_notify_socket, cero reservas/HTTP y backend ausente. | No cambia base_path ni las rutas runtime.                 |
| incomplete-notify       | Envía READY= incompleto; exige timeout de inicio systemd, sin options/reservas/HTTP y backend ausente.             | snapshot usa el storage original; no carga raíz ficticia. |
| before-processing-stall | Detiene el listener tras processing; exige muerte nativa/cgroup y ausencia de HTTP antes de 95 s.                  | No cambia base_path; plazo y aserciones intactos.         |

Se conserva --bail en boundary. Cada prueba usa DatabaseMigrations y unidades
aleatorias, y finally confirma muerte del cgroup; sin embargo el constructor
del observador queda fuera del try de los casos y una excepción de limpieza
puede impedir confirmar aislamiento. La limpieza común tampoco acredita por
sí sola desaparición de todo backend en cualquier fallo anticipado. Continuar
tras esos fallos antes de reconstruir la misma BD no está garantizado.
No se amplía el harness para justificar retirar esa protección.

### Validación y siguiente CI

- Windows: 2 pruebas nuevas/13 aserciones aprobadas: selección de código sin
  desplazar runtime y conservación del rechazo específico/origen ante fallo
  temprano del observador. Sin HTTP ni reconstrucción de BD.
- Pint y sintaxis de los cinco PHP afectados aprobados. No cambia código
  incluido en los paths productivos de PHPStan; no se repiten suites ajenas.
- No se repiten parser/capacidades, inicialización, interoperabilidad ni
  blocked acreditados. Windows no acredita el rechazo nativo corregido.
- Ubuntu pendiente: **boundary**, mismo workflow y rama temporal. No necesita
  diagnostic, blocked, scientific ni full adicionales en esta intervención.
  Conservar la ejecución scientific ya en curso y cotejar su SHA al recibirla.

Tras publicación exclusivamente por el responsable:

```powershell
git push origin fix/linux-boundary-conformance
gh workflow run file-search-linux-operational.yml --ref fix/linux-boundary-conformance -f scope=boundary
```

Descargar environment.json, observations.jsonl y junit.xml. Verificar checkout
SHA del nuevo commit; exigir rechazo específico y sondas efectivas, luego los
otros tres escenarios. El push de esta rama no inicia la suite operativa
completa automáticamente; main/PR conservan sus automatismos. No declarar los
resultados de cc25a928 como si ejecutaran el nuevo SHA: son evidencia reutilizada
porque la corrección no cambia producción ni los modos blocked/scientific.

## Capacidad: cuatro límites distintos

| Límite               | Fuente y alcance                                                                                                                                                                                              |
| -------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| A. Individual        | Manifiesto firmado por run y diario protegido: preparación 86, ciencia 19 para siete documentos, limpieza 40, total 145 como propuesta. Reserva/consumo duradero antes de HTTP; no se reutiliza entre corpus. |
| B. Acumulado interno | FileSearchAdmission::capacity, por provider_project_key, consultando operaciones de todos los runs de esa BD. Propuesta integrada 126 en ventana móvil de 15000 s. No es una cuota de Google.                 |
| C. Proveedor         | Cuotas reales por proyecto/modelo/servicio y costes efectivos de la cuenta. El repositorio no conoce sus valores ni garantiza su disponibilidad.                                                              |
| D. Pacing            | Un request concurrente, exclusión física y espera de al menos 20 s tras respuesta, con Retry-After cuando corresponde. Una mayor capacidad B no reduce esta espera.                                           |

El 126 procede de FileSearchTrial::policy (86 heredado de la política sintética
más reserva 40). Su ventana histórica es 10800 s; el contrato integrado v2
exige request_window_seconds igual a la suma de ventanas firmadas:
7200 + 3600 + 4200 = 15000 s. No es una ventana fija desde issued_at ni se
reinicia al cambiar de corpus.

El cálculo agrupa **intents raíz**, no sus observaciones. Cuenta:

- Toda reserva abierta, aunque todavía no se haya enviado; las no resueltas
  **nunca caducan de este cómputo** por el mero paso del tiempo.
- Raíces que cruzaron dispatched y se cerraron confirmed/rejected dentro de los
  últimos request_window_seconds, según el último cierre registrado.
- Una operación HTTP rechazada después de dispatched sigue consumiendo.
  Una reserva cerrada sin dispatched no consume la ventana una vez cerrada.
- Crear store, sesiones/subidas/sondeos documentales, inventario/verificaciones
  y limpieza cuando pasan por esta admisión. Los intentos tienen identidad
  propia; releer observaciones de una misma raíz no multiplica el contador.
- F2.4 y P1-P6 tienen sus reservas científicas y presupuesto propios, fuera de
  esta consulta de file_search_operations; comparten exclusión/pacing.

La admisión de preparación/verificación deja libre cleanup_request_reserve;
la limpieza puede consumir hasta max_requests_per_window. Además se comprueba
el consumo de preparación del run, y se anticipa capacidad para verificaciones.
No basta contar únicamente respuestas exitosas ni descontar reservas inciertas.

### Impedimento contractual concreto

OperationalPolicy::configured permite capacidad global **mayor o igual** a
preparación + reserva. Pero FileSearchTrial::validateIntegrated exige igualdad
estricta, y SupervisedTrialPacket::validate de la rama experimental la reproduce.
Por tanto **no es posible elevar solo B con configuración y firma conservando
86/19/40 por corpus**. Cambiar solo config o solo el sobre provoca rechazo;
aumentar preparación para satisfacer la igualdad también amplía A y no es la
solución propuesta. Reducir la ventana requeriría cambiar ventanas/plazos que
se mantienen aprobados, y tampoco se propone.

No se modifica ningún valor ni validador aquí. El cambio posterior mínimo a
revisar sería desacoplar esa igualdad en ambos validadores, admitiendo B >= A
preparación + reserva, conservando igualdad exacta entre política protegida y
firmada y el presupuesto A. Los coordinadores ya calculan B de forma separada;
no necesitan un rediseño. Exige autorización específica por afectar el contrato
y pruebas focalizadas de rechazo de presupuestos/políticas incongruentes.

### Propuesta condicionada para los 25 corpus

- Mantener por corpus 86/19/40, total 145, un run activo y reserva de limpieza 40. Los 86 no garantizan completar preparación: muchos sondeos pueden agotarlos.
- Mantener 15000 s, pacing 20 s, todos los deadlines, límites de entrada
  científica 375000 bytes/request y 64 MiB lógicos, y hashes/tamaños PDF reales.
- Como envolvente conservadora del lote, B = R0 + 25 × (86 + 40) = R0 + 3150,
  donde R0 es carga previa computable del mismo proyecto en la ventana más
  reservas abiertas. Es capacidad interna, no una previsión de solicitudes ni
  un mínimo matemático para todos los horarios posibles. Con pacing puede
  bastar menos; no se fija sin política/coste aprobados. Un consumo externo al
  lote debe contabilizarse y detener la progresión antes de agotar limpieza.
- Los 1225 ideales (25 × 49) documentales/limpieza y 475 científicos son una
  estimación sin latencia ni sondeos adicionales. No usarlos como autorización
  suficiente para todo escenario. La envolvente individual máxima del lote es
  3625 operaciones incluyendo ciencia; no certifica coste monetario máximo.
- Con B=126, 1225 raíces cerradas casi instantáneamente ya necesitarían al menos
  diez grupos de capacidad: nueve esperas de 15000 s, unas 37.5 h. Es una cota
  idealizada permisiva; reservar limpieza, pacing, cierres reales y gestión
  humana solo empeoran el calendario. No prometer 25 corpus en 48 h así.

Antes de aprobar B, el responsable debe confirmar proyecto/modelos exactos,
RPM/TPM/RPD, cuotas de File Search/almacenamiento/indexación, consumo previo y
coste autorizado de embeddings y generación. La
[documentación oficial de cuotas](https://ai.google.dev/gemini-api/docs/rate-limits)
las distingue por proyecto y modelo; File Search contempla costes de
[indexación y tokens del modelo](https://ai.google.dev/gemini-api/docs/file-search).
El contador local no mide facturación ni impone un límite monetario exacto.
No se fracciona el proyecto, se reinicia el historial ni se cambian permisos
para eludir límites. Incertidumbre o cuota insuficiente detienen el lote.

## Release privada: camino mínimo propuesto

**Viable para los workers y productos CLI**, conservando current y Nginx en
8d8f31f. Se usa la misma aplicación, PostgreSQL y systemd; no otra arquitectura.
El trabajo queda propuesto, sin integración, configuración o despliegue actual.

1. Completar evidencia Linux mínima, recibir scientific y aprobar boundary.
   No repetir blocked por una corrección que solo afecta la fixture negativa.
   Full/CI funcional siguen automáticos cuando se autorice main/PR; no se
   ejecutan ahora. Integración/publicación posteriores requieren autorización.
2. Preparar una única release privada inmutable del SHA final aprobado,
   incorporando después las herramientas conservadas. Composer --no-dev desde
   lockfile, parche PDF obligatorio y extensiones; sin Node ni frontend build.
   Instalar barreras futuras cerradas y hacer preflight antes del opt-in real.
3. Usar una BD experimental en **el mismo PostgreSQL**, con rol acotado, para
   evitar migrar la BD de la web antigua. Almacenamiento privado persistente
   propio fuera de Nginx, documentos como directorio real. Configuración propia
   protegida y caches independientes. Nunca usar stateoftheart_testing para
   corpus reales ni pruebas reconstructivas sobre la BD experimental.
4. Reutilizar las plantillas existentes con drop-ins root-owned que fijen
   WorkingDirectory y ExecStart al SHA privado, así como ReadWritePaths al
   runtime privado y diario exacto. Preservar nombre de unidad/run, identidad
   worker/grupo runtime, todas las propiedades de seguridad y tiempos.
   Los wrappers administrativos deben usar la misma ruta/configuración.
   No ejecutar PHP modificable por worker como root ni concederle sudo.
5. Autoridad/pin, diario append-only y permiso por corpus siguen siendo
   independientes. Nunca dos fuentes activas de admisión para el mismo
   proyecto proveedor: conservar el historial computable; no crear una BD
   vacía para borrar consumos previos. La web pública mantiene real cerrado.
6. Hacer preflight sintético efectivo en EC2 sobre recursos aislados, incluidos
   cgroup/backend, locks y permisos de esta instalación. Preservar la evidencia
   append-only ya recibida; instalar unidades/permisos y migrar la BD privada
   solo con autorización posterior. Respaldo actualizado y custodia externa
   siguen pendientes; preservar APP_KEY si se trasladan recibos cifrados.
7. Después de evidencia y aprobación, habilitar pin/Linux y opt-in protegido
   por separado de la autorización individual. Preparar entradas, firmar e
   instalar un permiso nuevo por run; ready/corte A, ciencia, products, custodia,
   cleanup/corte B y cierre antes del siguiente. Sin estado incierto pendiente.

PHP-FPM, Nginx, HTTPS, SMTP y navegador **no participan en ejecutar** prepare,
workers, products y cleanup. El productor usa datos persistidos y Gate::forUser;
el propietario de aplicación sigue siendo necesario aunque no inicie sesión.
Los expertos no necesitan cuentas, correo ni acceso a EC2/plataforma.

### Dos operaciones manuales que no deben ocultarse

**Ingesta:** trial-input crea el run, no el proyecto ni los PDF. Exige proyecto
con tema, propietario, documentos elegibles, hashes y originales verificados.
No hay un importador CLI general de corpus entre los comandos actuales.
Se puede preparar con la interfaz existente del único operador y trasladar
coherentemente BD/archivos antes de congelar los insumos, sin exponer la release
nueva. Otra opción posterior es un script administrativo finito que invoque
UploadDocument::handle y las validaciones existentes con UploadedFile local;
necesita revisión/autorización, no SQL manual que declare PDF aptos. Elegir el
camino de menor preparación real según los corpus ya cargados. No clonar jobs,
workers activos o autoridades de ensayos abiertos.

**Exportación:** --action=products genera DOCX cuando es elegible, HTML y JSON
privados. ScientificProductData incluye extracción por documento, resultados y
trazabilidad; ScientificProducts::read comprueba propietario, fuente, manifiesto
y hashes sin HTTP. Los cortes A/B y recibos son evidencias privadas separadas.
No existe comando CLI dedicado a empaquetar y descargar todos esos archivos;
las herramientas experimentales de observación tampoco lo sustituyen.
Un procedimiento administrativo finito puede invocar ese lector existente y
custodiar los bytes verificados junto con hashes/cortes/diario, sin exponer
APP_KEY ni entregar recibos cifrados o documentos a los expertos innecesariamente.
No basta copiar arbitrariamente una carpeta o un manifest cifrado.
La transferencia externa cifrada mediante Instance Connect necesita un canal
aprobado y comprobado; todavía no está acreditada. No publicar productos en
public/storage para simplificar la descarga.

Esta ruta evita actualizar web, frontend/artifact, FPM, certificados, correo y
cuentas de expertos, así como cambiar current. No elimina Composer, BD/migraciones
privadas, importación de insumos, supervisión, permisos, autoridad, respaldo,
custodia externa ni comprobación EC2. Preparar una BD/almacenamiento aislados
compensa el ahorro parcialmente: si solo se exige no cambiar el symlink pero
se pretende compartir la BD antigua, primero habría que acreditar compatibilidad
con las nuevas migraciones y la web; no se presume.

## Decisiones pendientes

Aprobar el desacoplamiento contractual de B, sus valores tras revisar cuotas y
costes, el máximo documental a partir de tamaños reales, y la instalación privada
con estrategia concreta de ingesta/exportación. Posteriormente autorizar
integración, despliegue privado, unidades/permisos/migraciones y custodia externa;
solo tras evidencia Linux/EC2, habilitación y cada permiso individual real.
Nada de ello se ejecuta ni se concede con este commit de fixtures.
