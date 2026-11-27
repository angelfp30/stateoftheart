# Integración científica — incremento 2

## Autorización y alcance

26 de noviembre de 2026. HEAD inicial `c6e11b1c988acecf50ccfb66d0e2a24b845750ec`, árbol limpio. El responsable confirma el incremento 1 publicado y CI funcional aprobado manualmente; no se consultan servicios remotos. Se implementan exclusivamente P5/P6 persistidos y cierre integral simulado. Los tres bloqueos operativos Linux siguen pendientes, sin investigación en este incremento.

Se reutilizan AnalysisRun, las dos tablas, admisión, job database, lector privado, programación duradera, recuperación, exclusión física y presupuestos del [incremento 1](INTEGRACION_CIENTIFICA_1.md). Sin DOCX, reportes externos, interfaces, fichas, infraestructura o CI/CD. `processing_enabled=false`; el contexto integrado y HTTP fake siguen restringidos a testing, con los transportes reales Gemini/File Search deshabilitados.

## Contratos y decisiones

- Nuevas admisiones: snapshot científico con `implementation_version=2`, incluyendo instrucciones, versiones, esquemas y hashes P5/P6. No se reescriben snapshots de AnalysisRun ni el snapshot/fingerprint original de una admisión histórica. Los servicios individuales conservan su contrato.
- Secuencia: F2.4/P1 por documento → P2 → P3 → P4 → P5 → P6. P5/P6 son unidades de `run_stages`; cada avance ejecuta como máximo una. P4 ya no interrumpe una admisión nueva: continúa por despacho duradero hasta las anotaciones.
- P5 obtiene P4 mediante el lector privado; P6 obtiene P5 y el mismo P4. No se regeneran antecedentes por HTTP. Se conservan los bytes de los bloques, IDs, hashes de bloques y de paquetes de entrada. Los resultados compactos se hidratan desde sus antecedentes, sin copias recursivas en cada fila.
- Un P5 fallido o incierto no impide un P6 válido sobre P4 íntegro. P6 recibe `p5_technical_valid=false` y las anotaciones disponibles sin promoverlas; si no existe resultado validado, el lector produce un diagnóstico explícito `observation_only=true` derivado del diario privado, nunca un P5 exitoso. El envío incierto no se reintenta ni se devuelve su reserva.
- Las dependencias retienen hashes de resultado y de observación. La excepción para un P5 fallido/incierto se limita a su uso por P6; las demás dependencias siguen exigiendo resultados confirmados. Las unidades terminales no se reescriben.
- `ScientificResults::get` ofrece internamente P1–P6 y diagnósticos P5/P6, con autorización del propietario actual y verificación de hashes. Conserva propuestas inválidas, registros parciales, códigos seguros, respuestas e incertidumbres; no abre rutas ni exportaciones. La lectura histórica no depende del store remoto ni habilita transporte.

## Continuidad y compatibilidad

`awaiting_p5_p6` / `interrupted/integration_pending` puede continuar por admisión idempotente, job o recuperador únicamente si conserva snapshots P5/P6 compatibles, propiedad, C6 y preparación intactos, sin limpieza, revocación o lease ocupado. Se crean solo las unidades finales ausentes; se conservan primera fecha de inicio, plazo, reservas y versiones. No se reconstruye P1–P4.

**Continuidad histórica explícita:** las admisiones del incremento 1 tienen `implementation_version=1` y no archivaron P5/P6. Un job o recuperador no les incorpora prompts actuales automáticamente: sin primera continuación archivada rechazan/omiten su avance y conservan el histórico. Una nueva solicitud interna explícita del propietario, sobre `awaiting_p5_p6` / `interrupted/integration_pending`, puede archivar por primera vez exclusivamente P5/P6 en `continuation_snapshot`, nullable e inmutable una vez escrito. No se reemplaza ninguna versión anterior: esos dos prompts todavía no existían en la admisión.

El campo adicional contiene instrucciones, esquemas, versiones, modelo original, implementación compatible y fingerprint ligado a la admisión original. Su representación es texto JSON para preservar bytes/orden de esquemas, igual que el snapshot original. Se carga su tamaño al mismo presupuesto lógico. Este único campo en la tabla existente es necesario para continuar ejecuciones v1 sin modificar su snapshot congelado ni rehacer P1–P4; usar únicamente el código actual como fallback durante recuperación sustituiría versiones no archivadas.

La primera continuación requiere P1–P4 confirmados, P4 íntegro/técnicamente válido, propiedad, snapshot original íntegro, C6 válido, preparación intacta, plazo vigente y ausencia de lease, revocación o unidades finales incompatibles. La escritura del snapshot adicional, unidades P5/P6 y despacho es atómica. Conserva modelo, límites, inicio, plazo y reservas originales. Las solicitudes repetidas y la recuperación leen exactamente ese primer snapshot adicional, nunca los defaults actuales. La vista efectiva añade solo los prompts ausentes; los bytes y fingerprint del snapshot original siguen intactos.

Se rechazan plazos vencidos, revocaciones, identidades alteradas y versiones/esquemas no compatibles sin mutar la admisión ni enviar HTTP. Las nuevas admisiones v2 ya incluyen P5/P6 en su snapshot original y dejan el campo adicional en null.

## Cierre, errores y garantías

El cierre se publica en la misma transacción que el resultado P6, bajo los locks coordinados existentes. AnalysisRun solo pasa a `completed` desde el contexto P6 con generación, token y lease vigentes, dentro de transacción, con todas las unidades obligatorias confirmadas, hashes íntegros y P4/P5/P6 técnicamente válidos. El modelo verifica esa condición; la transición genérica continúa prohibiendo el cierre integrado.

Un P5 fallido/incierto más P6 válido conserva ambos y termina el conjunto como `failed/mandatory_results_incomplete`. P6 inválido termina en fallo; un envío P6 sin respuesta duradera permanece `uncertain`, con AnalysisRun interrumpido y sin cierre exitoso ni reenvío automático. Una respuesta duradera P5/P6 se revalida sin nuevo HTTP. Las interrupciones locales recuperables mantienen su diario y despacho.

Cancelación y revocación invalidan generaciones y bloquean unidades pendientes. Ningún resultado puede publicarse con lease perdido o generación obsoleta. La expiración del lease sigue sin demostrar terminación: el lock físico del proveedor precede a los locks de filas y se mantiene durante HTTP; no se mantienen transacciones ni locks de filas durante la petición. La recuperación no reemplaza un trabajador físicamente activo.

La limpieza sigue bloqueada mientras la admisión esté activa/interrumpida/esperando. Tras cierre terminal se permite la limpieza documental bajo las mismas barreras; los resultados privados y el estado histórico de AnalysisRun se conservan. Los diagnósticos terminales mantienen las incertidumbres.

`completed` representa conformidad técnica del procesamiento requerido, no aprobación semántica ni científica. P5 ambiguo es válido; evidencia parcial/ausente o cobertura textual pendiente en P6 no se convierten en certificación ni en cuotas artificiales. Se mantienen `semantic_review=required`, `scientifically_approved=false` y cobertura semántica no verificada. Las expectativas del corpus se contrastan después de las respuestas; el simulador solo recibe la petición.

## Presupuestos y validación

Se conservan sin ampliación: 2 MiB por petición/respuesta, 16 MiB de entradas, 64 MiB de persistencia lógica, 3600 s desde el inicio, lease 75 s y job 60 s. El flujo completo reserva `2N+5` peticiones y `10240N+73728` tokens máximos de salida. Cinco: 15 llamadas; siete: 19. La preparación documental mantiene sus límites independientes. Siete no es una restricción funcional; mínimo cinco y máximo 50 permanecen. La capacidad para 50 sigue no acreditada y no se investiga ahora.

La evidencia y mediciones completas se guardan privadamente, ignoradas por Git, en `storage/app/private/scientific-integration-2/`. Tokens/costo observados siguen desconocidos; bytes lógicos no equivalen a disco total, índices, WAL o backups. Mediciones acumuladas del flujo completo:

| Escenario                      | Llamadas científicas | Bytes de peticiones | Bytes lógicos persistidos | Tokens máximos reservados |
| ------------------------------ | -------------------: | ------------------: | ------------------------: | ------------------------: |
| Cinco del corpus aprobado      |                   15 |              705127 |                   2029360 |                    124928 |
| Siete técnicos representativos |                   19 |              467252 |                   1326242 |                    145408 |

Los dos escenarios completan P6 dentro de los mismos límites. Los tamaños dependen de IDs y contenido; no se extrapolan a 50 documentos ni se presentan como medidas de calidad científica.

## Evidencia de validación

Cierre de validación: 27 de noviembre de 2026; autorización e inicio el 26.

**37 casos integrados verificados mediante validación incremental:** la pasada principal aprobó 27/30; la focalizada posterior, 7/8, y la repetición inicial del caso histórico, 1/1. Después se resolvió la primera continuación v1 mediante el campo adicional: la selección final aprobó **7/7 y 108 aserciones**, incluyendo los dos recorridos completos repetidos y cinco casos de continuación histórica/guardas. El antiguo caso de solo rechazo v1 se sustituyó por la continuidad explícita y cuatro rechazos específicos. No se suman repeticiones ni se presenta una pasada fallida como completamente aprobada.

La selección focalizada incorpora registros P6 parcialmente inválidos, prompts archivados y recuperación de P5 abandonado. Se reutilizan los casos v2 vigentes: añadir el campo nullable no altera sus snapshots ni su recorrido, y se repitieron ambos recorridos completos con la migración final. La continuidad v1, que sí cambia, queda validada con snapshot original byte a byte intacto, snapshot adicional inmutable, presupuesto acumulado y recuperación sin llamadas confirmadas repetidas.

Los fallos intermedios fueron expectativas/fixtures: el fake no registra como respuesta enviada una conexión que lanza una excepción, y las dos fixtures históricas debían incluir `interrupted_at` para respetar el CHECK de fechas. Una extensión auxiliar intentaba preparar un segundo store con el nombre fijo del fake documental, colisionando con el primero. Se retiró esa extensión; no se cambió el fake documental ni sus guardas. El rechazo previo a la primera continuación explícita se conserva y la continuidad final se verifica por separado. El intento de habilitar temporalmente un flag para ajustar esa fixture fue rechazado por la revisión automática y no se aplicó; no se relajaron las guardas.

Guardas del perfil, transporte y versiones: **22/22 y 52 aserciones**. PHPStan completo configurado: cero errores. Regresión del prefijo/coordinación del incremento 1: **31/31 y 153 aserciones**. Contratos individuales P5/P6 y matriz de estados, sin corpus externo ni regeneración de sus evidencias históricas: **55/55 y 589 aserciones**. Pint y PHPStan final completo aprobados; formato Markdown, UTF-8, enlaces locales, histórico y diff comprobados. No se repiten validadores unitarios científicos cuyo código y contratos no cambiaron.

Las pruebas cubren C3/C4/C6 reales mediante fakes existentes hasta P6; 15/19 llamadas científicas; prefijo P1–P4 sin cambios; bloques, bytes de contenido y hashes compartidos; fallo P5 con continuidad P6; P6 inválido/incierto sin cierre indebido; respuestas duraderas sin HTTP repetido; cortes antes de envío y después de registrar respuesta; generaciones/leases obsoletos, cancelación y revocación; propietarios; presupuestos acumulados; versiones archivadas; y lectura idéntica tras limpieza. La excepción diagnóstica de P5 se rechaza fuera de P6.

Los logs completos, incluidos fallos y repeticiones, quedan en el directorio privado indicado. Las regresiones del prefijo escriben allí nombres `*-prefix-capacity.json`, preservando los artefactos históricos del incremento 1. Comandos exactos y resultados se recopilan en `validation-summary.json`. Las suites que reconstruyen BD se ejecutan secuencialmente sobre `stateoftheart_testing`; no se ejecutan suites generales de frontend ni CI remoto.

Reproducción del recorrido integral, siempre con las guardas de testing:

```powershell
$env:EVIDENCE_CORPUS_PATH = Join-Path $PWD 'storage/app/private/documents/trial-corpora/feedback-intro-v1-20261125'
php vendor/bin/pest tests/Concurrency/ScientificCompletionTest.php --compact
Remove-Item Env:EVIDENCE_CORPUS_PATH
```

## Impacto en despliegue

- Dependencias, tablas y workers: ninguno nuevo. Sin cambios de framework, frontend, infraestructura o CI/CD.
- Migración: `2026_11_26_000002_allow_scientific_processing_tail.php` amplía los CHECK de las dos tablas existentes para P5/P6 y estado científico `completed`, y añade únicamente `run_scientific_processing.continuation_snapshot` nullable, con CHECK de objeto JSON. Es imprescindible: la migración publicada rechaza esas fases/estado, y la admisión v1 necesita conservar su primera configuración P5/P6 sin reemplazar el snapshot original. No modifica ni elimina resultados, snapshots originales, índices o columnas existentes. PostgreSQL aplica la migración de forma transaccional; el ALTER requiere el bloqueo breve habitual de tabla.
- Reversión: `down()` lanza explícitamente `RuntimeException` antes de cualquier modificación. Laravel no elimina el registro de migración ni declara reversión exitosa: esquema, snapshots y resultados permanecen intactos, y una futura ejecución de `migrate` no intenta añadir de nuevo la columna. No se ejecuta rollback contra desarrollo/AWS. Revertir código exige valorar compatibilidad con la historia conservada; la migración base mantiene su comportamiento previo.
- Ejecución de migraciones: exclusivamente en PostgreSQL `stateoftheart_testing` por las suites. Desarrollo y AWS no se migran en este encargo. El despliegue manual futuro debe aplicar la migración antes de usar el nuevo código.
- Cola: mismo `AdvanceScientificProcessing`, conexión database, payload de IDs/generación, timeout y recuperador. Sin nueva cola, conexión, scheduler o servicio; no habilita integración productiva por sí mismo.
- Configuración: ninguna variable productiva nueva; `EVIDENCE_CORPUS_PATH` es temporal de pruebas. Los presupuestos provisionales y el transporte real cerrado se conservan.
- Almacenamiento: P5/P6 y la primera continuación v1 añaden snapshots, entradas, respuestas y resultados privados en PostgreSQL dentro del límite lógico existente; sin copias de PDF, discos, buckets, permisos públicos o artefactos privados versionados.
- Operación: HTTP fake/Windows no acreditan proveedor real, calidad científica o terminación de worker Linux. Los tres bloqueos Linux permanecen pendientes.

## Aprobación funcional y cierre local — 27 de noviembre de 2026

El responsable aprueba funcionalmente el incremento 2, acepta presupuestos provisionales y limitaciones, y autoriza staging y commit local de sus archivos, incluida la corrección puntual de `down()`, si sus comprobaciones son satisfactorias. Sin push ni inicio de otro incremento.

La revisión focalizada confirmó un defecto: el `down()` anterior era un no-op, pero Laravel elimina el registro de la migración cuando el método termina normalmente. Eso dejaba el esquema ampliado fuera del registro y provocaba una futura reaplicación incompatible. Se sustituye por una excepción explícita e incondicional, sin DDL ni eliminación de historia.

Consecuencia directa para testing: `DatabaseMigrations` intentaba rollback en el teardown. El soporte común `tests/TestCase.php` conserva `migrate:fresh` al iniciar cada caso y los demás hooks; limpia al terminar con `db:wipe`, exclusivamente tras verificar `APP_ENV=testing`, PostgreSQL y la identidad `stateoftheart_testing`. No se captura ni se oculta la excepción del rollback probado. No se modifican las suites individuales ni las guardas de aplicación.

Validación exclusiva de la corrección: **2/2 pruebas y 20 aserciones**, `tests/Concurrency/ScientificMigrationRollbackTest.php`. Se invoca el Migrator real, con esquema vacío y con snapshots/resultados P5/P6 de prueba; el rechazo preserva byte a byte filas, registro, columnas y CHECK. Un `migrate` posterior no tiene pendientes ni reaplica DDL. Ambos casos comprueban aislamiento limpio, sin HTTP. Pint y PHPStan de la migración corregida aprobados. No se repiten las validaciones funcionales anteriores.

Evidencia privada ignorada: `rollback-correction.log`, `pint-rollback-check.log` y `phpstan-rollback.log` en `storage/app/private/scientific-integration-2/`. Se prepara exclusivamente el incremento y su corrección; corpus, evidencias privadas, logs, secretos y artefactos de testing quedan fuera. `git diff --cached --check` es obligatorio antes del commit local.
