# Integración científica — incremento 1

## Autorización y frontera

26 de noviembre de 2026. HEAD inicial `3fd815dd4cb46acdcdbfe6cfcc68ab447c19d6ea`, árbol limpio. El responsable confirma P6 publicado y CI funcional aprobado; AWS funciona con despliegue manual y automatización aplazada. No se consultan servicios remotos.

Se implementa exclusivamente persistencia, admisión y recorrido F2.4–P4 con HTTP simulado. P5/P6 individuales permanecen disponibles y sin integración; no hay DOCX, interfaces, fichas, cambios de infraestructura o CI/CD. Gemini real y `processing_enabled` permanecen deshabilitados. No se investigan los pendientes Linux.

Metodología vigente: cinco áreas, 25 corpus de siete artículos, 175 artículos. Se sustituyen las cifras anteriores solo en CONTEXTO_MAESTRO; los históricos se conservan. El responsable no especificó qué área se retira: no se inventa una nueva lista. Siete es un escenario experimental, no una cuota funcional; siguen vigentes mínimo cinco, máximo 50 por proyecto y cantidades variables. El corpus aprobado de cinco PDF permanece intacto. Las orientaciones ilustrativas de longitud para diez artículos no definen el tamaño experimental ni se usan como umbral.

## Persistencia y contratos

Una migración aditiva crea exactamente dos tablas:

- `run_scientific_processing`: una admisión por AnalysisRun, solicitante, snapshot de modelo/prompts/esquemas/límites, fingerprint, generación, lease, programación, revocación y consumos acumulados.
- `run_stages`: una unidad F2.4/P1 por documento y P2/P3/P4 por ejecución; orden único, FK compuesta al documento de la misma ejecución, dependencias, petición, respuesta, resultados, hashes y estados.

No se reescriben snapshots F2.2/v2 ni se importan artefactos de testing a desarrollo. No se crean tablas de prompts, hechos, hallazgos, bloques o artefactos adicionales. Las versiones completas quedan en el snapshot científico inmutable.

El snapshot completo, las peticiones y los resultados usan texto JSON con bytes estables; JSONB reordena objetos y no preservaría los hashes actuales de paquetes. La respuesta usa base64 para conservar incluso bytes UTF-8 inválidos. Las dependencias son JSONB. Los CHECK validan el snapshot mediante conversión JSONB sin cambiar su representación guardada; así también se conserva el hash original de cada prompt/esquema. El lector privado verifica identidad/hashes y reconstruye paquetes existentes sin copiar recursivamente antecedentes dentro de cada fila. Restaura petición/respuesta a partir del diario de la propia unidad.

`ScientificResults` autoriza por propietario actual; la identidad sigue siendo run → proyecto → usuario. Las FK compuestas e índices únicos impiden mezclar documentos o duplicar unidades. Eloquent protege identidad, resultados confirmados, snapshots, primera fecha límite y reservas no decrecientes; como en F2.2, esto no es inmutabilidad mediante triggers contra SQL administrativo arbitrario.

P1 consume la recuperación confirmada; P2 todos los P1; P3 el P2 retenido; P4 el P3 congelado. Reutilizan prompts, validadores y proyecciones existentes. Los servicios individuales conservan sus entradas y guardas; solo el contexto interno con lease vigente admite `running`. Ningún JSON del solicitante se convierte en autoridad.

## Admisión, cola y recuperación

`RequestScientificProcessing` exige testing, HTTP fake sin excepciones de URL, transportes reales cerrados, propiedad, configuración v2 explícita y originales privados verificados. Puede registrar la continuación antes de ready una vez solicitada la preparación documental. La transición C6 despierta solo una admisión ya existente.

El primer avance requiere ready técnico, C6 completo, inventario exacto, originales íntegros, ausencia de limpieza, pausas, permisos ocupados e intenciones documentales no resueltas. `started_at` se fija una vez al pasar a running. P3 debe estar persistido y listo antes de P4.

`AdvanceScientificProcessing` usa la conexión database existente, `tries=1`, timeout de 60 s y un payload de IDs/generación. Cada job ejecuta como máximo una unidad. Despacho tras commit y fecha duradera permiten recuperar la ventana entre confirmar resultados y encolar la continuación.

`scientific:recover-dispatches --limit=25` recupera lotes acotados (1–100), sin HTTP. No hay nuevo scheduler o worker. Las fechas de selección conservan microsegundos y desplazamiento horario explícito, compatibles con la zona PostgreSQL existente.

Estados de unidad: pending → prepared → sending → response_recorded → completed; también failed, uncertain y blocked. Antes de HTTP se confirma la intención y se reserva presupuesto. La respuesta se confirma antes de validar/publicar; resultado, estado y siguiente continuación se confirman juntos.

Se mantienen transacciones breves y orden compatible: exclusión física del proveedor; proyecto, ejecución, preparación, control, admisión y unidad. No hay transacciones ni locks de filas durante HTTP. El lock físico del proveedor se conserva durante el trabajo: un lease caducado no demuestra que el proceso haya terminado. Generación, token, vigencia, propiedad y dependencias se revalidan antes de publicar.

- Pending/prepared abandonados pueden continuar sin repetir fases anteriores.
- Response_recorded permite reconstruir la misma respuesta y validar sin HTTP nuevo.
- Sending sin respuesta duradera pasa a uncertain; no se reenvía automáticamente ni se devuelve su reserva.
- Una generación obsoleta, token perdido o revocación impide publicar.
- Los mensajes duplicados son posibles; la ejecución efectiva queda protegida por generación, unicidad, lease y exclusión física.

Cancelación y revocación usan las mismas filas coordinadas, incrementan la generación, bloquean pendientes y conservan incertidumbre de envíos activos. No borran el lease como supuesto de terminación. La limpieza exige detener primero la admisión científica y adquirir el lock físico; conserva las barreras documentales existentes. Los resultados históricos siguen legibles privadamente después de limpiar el store.

P4 correcto deja admisión `awaiting_p5_p6` y AnalysisRun `interrupted/integration_pending`, sin continuación automática. La transición genérica y el modelo impiden completar una ejecución integrada en este incremento. Las insuficiencias documentales no se convierten en ausencias científicas; errores HTTP/esquema y resultados inciertos no pasan por éxito. Una nueva generación científica deliberada requiere otra ejecución.

## Privacidad y versiones

No se guardan cabeceras HTTP ni credenciales de configuración. Solo se construyen peticiones científicas sin autenticación. Se rechazan cuerpos con campos de credenciales, incluso dentro de JSON codificado, patrones de bearer/claves privadas y otros secretos reconocibles; se conserva únicamente hash/estado/código seguro del rechazo. Esto evita persistir credenciales reconocidas sin leer credenciales reales; no promete reconocer cualquier secreto arbitrario incrustado en texto científico.

La recuperación usa instrucción, esquema, campos y modelo archivados. La versión de implementación identifica compatibilidad de validadores; un formato incompatible se rechaza, sin sustituir versiones. Los logs de jobs no reciben respuestas ni excepciones del proveedor; el diagnóstico usa códigos seguros y el diario privado.

## Presupuestos y capacidad

Perfil provisional de simulación, separado de la preparación y sus reservas de limpieza:

- Petición y respuesta: 2 MiB por llamada; entradas acumuladas 16 MiB; persistencia lógica acumulada 64 MiB, incluidos snapshot, peticiones, respuestas base64, resultados y dependencias.
- Plazo científico: 3600 s desde el primer inicio, sin reinicio al recuperar. Lease de 75 s; HTTP 5/15 s; la admisión rechaza `retry_after <= 75`.
- Recuperación: top_k=5 y 2048 tokens; P1/P2 8192; P3/P4 16384. Los límites de llamadas/tokens reservan el flujo completo futuro, aunque este incremento no ejecuta P5/P6.
- Para N documentos: flujo completo `2N+5`; prefijo hasta P4 `2N+3`. Cinco: 15/13; siete: 19/17; máximo 50: 105/103.
- Tokens máximos de salida reservables en el flujo completo: `10240N+73728`, hasta 585728 para 50. Es un techo técnico, no consumo observado ni presupuesto monetario.

Las reservas se confirman antes de enviar. Alcanzar un límite produce fallo explícito; no se recortan evidencia, fuentes o texto. El consumo de tokens/costo que no proporciona el fake permanece desconocido.

Para siete documentos se amplía exclusivamente la guarda sintética C4 mediante `file_search.simulate_scientific_preparation=true` en fixtures testing; permite selecciones 5–50 bajo la misma política y límites de preparación existentes. No modifica permisos firmados, transporte real ni valores de presupuestos documentales. El corpus original de cinco conserva su ruta previa.

**Restricciones para 50:** no se acredita ejecución integral de 50 PDF. Una proyección P2/P3 puede exceder 2 MiB aunque cada original sea admisible; 105 respuestas máximas tampoco caben simultáneamente en 64 MiB. El fake vigente necesita al menos `3N+3` peticiones documentales sin polling adicional (153 para 50), por encima de las 86 permitidas por la política sintética conservada: esa política no acredita preparar 50 PDF. El límite acumulado, plazo, política documental vigente y memoria/parser también pueden detener el recorrido. F2.4 verifica originales del conjunto y su cotejo no demuestra aislamiento de memoria/tiempo para PDF reales arbitrarios. Se requieren mediciones adicionales antes de prometer esa capacidad; este incremento no añade batching, truncamiento u otra infraestructura.

## Validación y evidencia

Cobertura final: **31 casos integrados verificados** con el corpus aprobado y el escenario técnico de siete PDF. La última pasada conjunta aprobó 30/31; el único fallo era la codificación de dos expectativas nuevas, sin defecto de la salida científica. Corregidas esas expectativas, el caso restante pasó **1/1 y 19 aserciones** en repetición focalizada; se reutilizan los otros 30 resultados porque su código/configuración no cambió. No se presenta la pasada inicialmente fallida como una suite completamente aprobada.

La pasada portátil anterior aprobó **28/28 y 130 aserciones**. Regresiones individuales/guardas: **52/52 y 837 aserciones**. Coordinación/matriz de estados y continuidad individual P6: **46/46 y 757 aserciones**. Las selecciones se solapan con repeticiones del incremento y no se suman como suites independientes. Pint, PHPStan completo, Markdown, UTF-8, enlaces locales, conservación histórica y diff aprobados.

Reproducción principal (solo testing y PostgreSQL stateoftheart_testing):

```powershell
$env:EVIDENCE_CORPUS_PATH = Join-Path $PWD 'storage/app/private/documents/trial-corpora/feedback-intro-v1-20261125'
php vendor/bin/pest tests/Concurrency/ScientificProcessingTest.php --compact
Remove-Item Env:EVIDENCE_CORPUS_PATH
```

Los comandos exactos de las selecciones de regresión, resultados y límites se conservan en `storage/app/private/scientific-integration/validation-summary.json`; los logs completos permanecen junto a ese resumen. No se repiten suites de BD simultáneamente, auditorías generales, frontend o CI remoto.

Mediciones del prefijo F2.4–P4, en bytes lógicos de payload (no disco total):

| Escenario                      | Llamadas | Peticiones acumuladas | Persistencia lógica | Techo de tokens de salida reservado |
| ------------------------------ | -------: | --------------------: | ------------------: | ----------------------------------: |
| Cinco técnicos portátiles      |       13 |                140270 |              419076 |                               92160 |
| Cinco del corpus aprobado      |       13 |                283248 |              834464 |                               92160 |
| Siete técnicos representativos |       17 |                179560 |              535536 |                              112640 |

Los escenarios medidos están por debajo de 16 MiB de entradas y 64 MiB de persistencia lógica. Los tamaños cambian con IDs y contenido; no se extrapolan como garantía para 50. El corpus aprobado más rico consume más que siete documentos técnicos, confirmando que N por sí solo no dimensiona las entradas. Tokens y costo observados siguen desconocidos.

Se investigaron y corrigieron: fechas Query Builder sin zona frente a timestamptz, guarda histórica de cinco PDF en el fake C4, reloj de pacing en la prueba de limpieza, operador JSONB `?` interpretado como placeholder PDO y dos expectativas nuevas con codificación incorrecta. No se relajaron guardas para aprobar pruebas. El snapshot usa texto para conservar además el orden original de los esquemas y sus hashes. Los logs fallidos se conservan privadamente junto con las validaciones posteriores.

Todas las suites que reconstruyen BD se ejecutan secuencialmente con APP_ENV=testing, PostgreSQL stateoftheart_testing y guardas existentes.

Evidencia privada ignorada: `storage/app/private/scientific-integration/`. Incluye logs y mediciones por unidad (bytes de petición/respuesta/resultado), bytes lógicos acumulados y muestra `pg_column_size` de filas, que no representa tamaño total de disco, índices, WAL o backups.

La suite construye ready mediante C3/C4/C6 existentes; cubre persistencia, rollback de admisión, cola database, duplicados, recuperación, interrupciones antes/después de envío/respuesta, lease caducado con proceso activo, generaciones obsoletas, cancelación/revocación durante HTTP, aislamiento por dueño/ejecución, presupuestos, snapshots archivados y limpieza con lectura histórica.

Se conserva el corpus aprobado sin modificaciones y se usan fixtures técnicas independientes de siete PDF. El fake responde solo desde la petición; las expectativas del corpus se contrastan después, sin alimentar un oráculo al modelo simulado.

## Impacto en despliegue

- Dependencias: ninguna nueva; sin cambios de framework o frontend.
- Migraciones: `2026_11_26_000001_create_scientific_processing_tables.php`, aditiva con dos tablas, índices y CHECK. Aplicada exclusivamente por suites sobre testing; no se ejecuta contra desarrollo/AWS. Debe aplicarse antes de utilizar el código que consulta estas tablas, con el procedimiento manual autorizado de despliegue.
- Cola: un job nuevo sobre database y un recuperador interno restringido a testing; no nueva conexión, cola, worker, scheduler o servicio. El worker existente no habilita por sí mismo la integración en producción.
- Variables: ninguna nueva de producción. `EVIDENCE_CORPUS_PATH` se usa temporalmente en la prueba aprobada; el opt-in variable es config de fixture, sin variable de entorno.
- Almacenamiento: crecimiento acotado en PostgreSQL privado; no copias de PDF, nuevos discos, buckets o permisos públicos. Los artefactos de evidencia siguen en almacenamiento privado ignorado. El límite lógico no equivale al tamaño físico de PostgreSQL.
- Operación: sin permisos reales nuevos, sin llamadas a Gemini, sin investigación Linux, infraestructura o CI/CD. HTTP fake no acredita proveedor, calidad científica o terminación de workers Linux.

## Aprobación y cierre local — 26 de noviembre de 2026

El responsable aprueba el incremento 1 y acepta las limitaciones documentadas, incluida la capacidad no acreditada para 50 documentos. Los presupuestos siguen siendo provisionales; no se amplían ni se investiga esa capacidad en este cierre.

Autoriza staging y commit local exclusivamente de los 30 archivos del incremento, excluyendo corpus, evidencias privadas, logs, secretos y artefactos de testing. Se reutilizan las validaciones aprobadas y se comprueba el diff preparado antes del commit.

P5/P6 integrados permanecen pendientes. La migración se aplicó únicamente en testing; el transporte real sigue deshabilitado y la conformidad operativa Linux continúa pendiente. Sin push ni inicio de otro incremento.
