# Cliente científico Gemini — incremento 1

## Autorización y base

Inicio: 28 de noviembre de 2026; cierre de implementación: 29 de noviembre de 2026. Base `4221d8ea921d043cfebe4364a9a339a303cd98e6`, rama main y árbol inicialmente limpio. El responsable confirma el CI exitoso posterior a la corrección de ExampleTest y aprueba el MVP funcional previo. Esta confirmación no acredita este incremento ni conformidad operativa Linux.

Se implementa exclusivamente el cliente científico y su integración con el procesamiento existente. La alternativa A, el permiso firmado versionado para el ensayo integrado, la transición autorizada C6 → ciencia, la entrada operativa y la habilitación efectiva pertenecen al incremento 2. Sin tráfico real, autoridades, permisos emitidos, despliegues ni cambios de infraestructura/workflows. Tras aprobar la dirección funcional y técnica, el responsable autorizó comprobaciones focalizadas y staging/commit local condicionado a su resultado satisfactorio; no autorizó push ni el incremento 2.

## Archivos y símbolos relevantes

| Archivo                                                                                                                                                                                                                                                                                                                                                  | Cambio                                                                                             |
| -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------- |
| [ScientificClient](../app/Services/Gemini/ScientificClient.php)                                                                                                                                                                                                                                                                                          | post y frontera privada authorizationHeaders; HTTP único y denegación live previa a credenciales.  |
| [InteractionResponse](../app/Services/Gemini/InteractionResponse.php)                                                                                                                                                                                                                                                                                    | decode y metadata; pasos, estados, errores y consumo sin reparación científica.                    |
| [ScientificProfile](../app/Services/Analysis/ScientificProfile.php) y [configuración](../config/scientific.php)                                                                                                                                                                                                                                          | providerSnapshot, assertProvider, provenance y guard; versión, candidato, parámetros y tiempos.    |
| [ScientificContext](../app/Services/Analysis/ScientificContext.php)                                                                                                                                                                                                                                                                                      | generation/decode/provenance; send conserva barrera, reservas, recibo y publicación separada.      |
| [ScientificReceipt](../app/Services/Analysis/ScientificReceipt.php)                                                                                                                                                                                                                                                                                      | reservation, record y read; almacenamiento aditivo acotado e idempotente.                          |
| [ScientificProcessing](../app/Services/Analysis/ScientificProcessing.php), [acción](../app/Actions/RequestScientificProcessing.php) y [job](../app/Jobs/AdvanceScientificProcessing.php)                                                                                                                                                                 | Admisión explícita del perfil, recuperación de recibos elegibles y tiempos archivados.             |
| [ScientificResults](../app/Services/Analysis/ScientificResults.php) y [ScientificProductData](../app/Services/Products/ScientificProductData.php)                                                                                                                                                                                                        | Integridad y procedencia; metadatos por unidad sin cuerpo privado en productos.                    |
| [Recuperación](../app/Services/Evidence/SimulatedEvidenceRetrieval.php) y [RetrievedEvidence](../app/Services/Evidence/RetrievedEvidence.php)                                                                                                                                                                                                            | Cliente compartido, envoltura v1 y URI oficial exacta vinculada al inventario.                     |
| [P1](../app/Services/Extraction/SimulatedP1Extraction.php), [P2](../app/Services/Comparison/SimulatedP2Comparison.php), [P3](../app/Services/Selection/SimulatedP3Selection.php), [P4](../app/Services/Writing/SimulatedP4Writing.php), [P5](../app/Services/Utilization/SimulatedP5Utilization.php), [P6](../app/Services/Claims/SimulatedP6Claims.php) | Constructores y validación científica reutilizados; guardas, generación y envoltura centralizadas. |
| [Migración](../database/migrations/2026_11_28_000001_allow_scientific_provider_profile.php)                                                                                                                                                                                                                                                              | CHECK versionado; sin tablas, columnas ni conversiones históricas nuevas.                          |
| [Show.vue](../resources/js/pages/analyses/Show.vue)                                                                                                                                                                                                                                                                                                      | Solo advertencia de procedencia mediante notice ya existente.                                      |
| [Unitarias nuevas](../tests/Unit/ScientificClientTest.php), [integración](../tests/Concurrency/ScientificClientIntegrationTest.php), [atribución](../tests/Unit/RetrievedEvidenceTest.php), [fixtures](../tests/Support/ScientificFixtures.php)                                                                                                          | Cobertura focalizada; fixtures anteriores con envolturas expresamente sintéticas.                  |

## Contrato oficial consultado

Fuentes públicas consultadas el 28 y 29 de noviembre de 2026, sin cuenta, credenciales ni API:

- [Modelo Gemini 3.5 Flash-Lite](https://aistudio.google.com/docs/models/gemini-3.5-flash-lite): identificador estable `gemini-3.5-flash-lite`, File Search y salida estructurada; entrada 1048576 y generación 65536 tokens.
- [Interactions v1](https://aistudio.google.com/api-reference/interactions-api?api-version=v1): endpoint, envolturas, pasos, estados, anotaciones y consumo.
- [File Search](https://aistudio.google.com/docs/file-search#supported-models): compatibilidad documentada con Flash-Lite. No obliga a incorporar metadata_filter para este incremento.
- [Razonamiento](https://aistudio.google.com/docs/thinking#thinking-levels): Flash-Lite admite minimal, low, medium y high. Se configura low. [Límite generado](https://aistudio.google.com/docs/thinking#token-limits): incluye razonamiento y salida.
- [Schemas](https://aistudio.google.com/docs/structured-output#json-schema-support): subconjunto JSON Schema; restricciones no garantizadas por el proveedor siguen comprobándose localmente. No se cambian prompts ni schemas P1–P6.
- [Retención](https://aistudio.google.com/docs/interactions-overview#data-storage-retention): store=false, background=false y llamadas independientes. Recuperación local, sin continuación remota.

Compatibilidad documentada y fixtures sintéticas no acreditan respuestas auténticas ni calidad científica.

## Candidato, cuotas y configuración

Gemini 3.5 Flash-Lite es el candidato inicial para integración y primer ensayo, sin decidir todavía el modelo definitivo académico o productivo. Hydrogen queda como alternativa futura, sin fallback ni reparto de fases.

Cuotas gratuitas comunicadas por el responsable tras consultar su proyecto en AI Studio:

| Modelo                | RPM |    TPM | RPD |
| --------------------- | --: | -----: | --: |
| Gemini 3.5 Flash-Lite |  15 | 250000 | 500 |
| Gemini 4 Hydrogen     |   5 | 250000 |  20 |

Son información del proyecto, sin consulta independiente de la cuenta; no constantes universales, reservas de proveedor ni autorización. Veinticinco corpus de siete documentos suponen 475 llamadas científicas, excluyendo preparación, limpieza y ensayos adicionales.

`config/scientific.php` configura modelo, identidad de respuesta aceptable, generación y tiempos. No tiene bandera de habilitación. Se conserva `config/gemini.php` para probe e historia; su modelo previo no selecciona el cliente científico nuevo.

Valores iniciales archivados:

- Modelo e identidad de respuesta: gemini-3.5-flash-lite.
- API/adaptador: v1 / interactions-v1.
- thinking_level=low; thinking_summaries=none.
- max_output_tokens: F2.4=2048, P1/P2=8192, P3/P4/P5/P6=16384.
- Conexión=10 s; HTTP=120 s; job=150 s; lease=180 s; retry_after requerido=210 s; plazo científico=3600 s.
- Se exige conexión < HTTP < job < lease < retry_after < plazo. Los tiempos son propuesta operativa, pendientes de acreditar en Ubuntu.
- Se conservan 2 MiB por petición/respuesta, 16 MiB de entradas y 64 MiB de persistencia lógica. Cinco: 15 llamadas y 124928 tokens generados reservados; siete: 19 y 145408. No garantizan texto útil.

No se cambian conexiones, colas ni retry_after global. Las pruebas del perfil nuevo ajustan únicamente su configuración en memoria a 210; el perfil histórico conserva 5/15/60/75 y su guarda original. El incremento 2 necesita una conexión científica database acotada o una solución equivalente revisada: la conexión documental firmada actual tiene retry_after=120 y no admite sin adaptación jobs científicos de 150 s. No debe modificarse unilateralmente.

## Diseño implementado y reutilización

- ScientificProfile conserva el constructor histórico v1 y añade snapshot proveedor v2 con transporte, procedencia, API/adaptador, identidad, generación, límites, prompts y schemas archivados. La referencia de autorización está pendiente; no se emite ni verifica un permiso científico nuevo.
- RequestScientificProcessing y ScientificProcessing admiten explícitamente ese perfil interno. No hay selector UI. Conservan unidades, etapas, coordenadas, dependencias, modelos persistentes, cancelación, revocación, cierre y recuperadores.
- ScientificClient contiene el envío HTTP que se utilizará con el proveedor: endpoint fijo v1, TLS, límites, conexión/HTTP configurados, sin redirecciones ni reenvíos internos de Guzzle. La frontera de autorización se evalúa antes del acceso a credenciales. En HTTP fake no se lee ni adjunta clave; el acceso live está incondicionalmente denegado.
- Los servicios existentes SimulatedEvidenceRetrieval y SimulatedP1…P6 conservan sus nombres por compatibilidad, constructores y algoritmos. El perfil nuevo pasa por ScientificContext y ScientificClient; no hay segunda ciencia ni cliente desechable.
- InteractionResponse interpreta pasos thought, model_output, entrada textual reflejada y enlaces File Search; conserva c?digos de errores documentados. Los pensamientos no se concatenan con la salida científica. Los estados no completados no se completan mediante otro HTTP. Se conservan validadores locales.
- ScientificResults verifica identidad y hashes; ScientificProductData y ScientificProducts conservan paquetes privados, parciales, DOCX condicionado a P4, bibliografía congelada y manifiestos. La advertencia visible existente utiliza notice para no contradecir la procedencia; no añade una funcionalidad UI.
- Los resultados conservan revisión científica pendiente y scientifically_approved=false.

### Tres procedencias separadas

1. Snapshot histórico v1: comportamiento y productos históricos de simulación.
2. Snapshot v2/http_fake: provider_contract_http_fake, simulation_only=true. Ejecuta el cliente con fixtures sintéticas.
3. Perfil v2/live: representación futura del transporte real; su ejecución permanece rechazada por scientific_authorization_required. Configurarlo, almacenar su forma o disponer de una clave no autoriza solicitudes ni acredita autenticidad.

La migración no convierte snapshots ni productos históricos. No se regeneran automáticamente.

## Respuestas, atribución y consumo

La respuesta original se conserva antes de validar el contenido científico, incluidos errores HTTP seguros y JSON inválido. Las respuestas excesivas o sensibles no se almacenan como recibos. Cuota, Retry-After y consumo quedan como observaciones; no producen reintento.

File Search mantiene un store completo y filtrado posterior por artículo en P1. La identidad requiere un recurso exacto del inventario; también admite la URL completa del mismo recurso bajo el endpoint oficial v1beta, sin aceptar coincidencias por sufijo o dominios arbitrarios. Ausencia, nombres visibles, marcadores o metadatos sin vínculo no acreditan identidad. Una identidad contradictoria se rechaza conservadoramente.

Se mantienen fragmentos, cotejo local y páginas físicas separadas de la página opcional del proveedor. No se fabrica una página ausente. No se modifica F2.3, ni se incorpora metadata_filter; las variantes auténticas de URI/metadatos y la suficiencia de citas siguen pendientes del ensayo.

Se conservan separadamente initial_input_tokens, total_input_tokens, total_output_tokens, total_thought_tokens, total_tokens, total_cached_tokens, total_tool_use_tokens y desgloses por modalidad cuando llegan. Ausencia o invalidez producen null y diagnóstico, nunca cero inventado. No se suman total y componentes. No hay un contador universal de contexto recuperado atribuible por separado: retrieved_context_tokens permanece null, sin reinterpretar tool-use como recuperación. El cuerpo original permite contraste posterior.

La proyección de consumo clasifica ausencia, parcialidad e inconsistencia. Los contadores de las fixtures son sintéticos; no representan gasto ni tokens observados en Gemini. No se hace conteo remoto, gestor de cuotas o control económico definitivo.

## Recibos y recuperación

ScientificReceipt utiliza el disco local privado existente y cifrado autenticado de Laravel. Guarda como máximo un recibo por unidad, ligado a ejecución, admisión, petición, unidad y generación, con hash de cuerpo y estado HTTP. Escritura exclusiva, fflush/fsync y verificación al leer; un contenido diferente nunca reemplaza el anterior.

El tamaño lógico máximo del recibo se reserva antes de HTTP en el mismo contador acumulativo de la admisión. La reserva no se devuelve al reiniciar, registrar de nuevo o recibir menos bytes: base64 de 2 MiB más 16 KiB de envoltura, por unidad enviada. La copia canónica PostgreSQL y los resultados se contabilizan adicionalmente. Para quince llamadas se reservan 42188820 bytes de recibos; esto reduce el margen útil pero cabe en 64 MiB con el recorrido focalizado. No equivale a ocupación física de disco, cifrado, índices, WAL o backups; 50 documentos no están acreditados.

La captura no requiere que siga permitido publicar. Una respuesta posterior a revocación, lease vencido o generación obsoleta conserva evidencia privada con publication_eligible=false, sin reabrir unidades terminales ni avanzar otra fase.

La recuperación de un recibo elegible verifica identidad, generación y presupuesto antes de completar el registro de respuesta. Una respuesta ya registrada se revalida por el camino existente sin HTTP. Un recibo tardío no adquiere elegibilidad mediante recuperación. Un envío sin respuesta duradera continúa incierto y no se reenvía. Un recibo dañado bloquea; no se sustituye ni autoriza otra llamada.

Ubicación: disco local, private/scientific-receipts/{run}/{fingerprint}/{unit}.enc. No hay tabla ni subsistema general de auditoría nuevos. La evidencia y el cuerpo privado nunca se serializan como producto público.

## Migración y despliegue futuro

Nueva migración 2026_11_28_000001_allow_scientific_provider_profile.php: sustituye rsp_valid de forma transaccional, conservando estados, contadores y restricciones previas; distingue explícitamente el perfil histórico y el perfil proveedor con identidad, procedencia, API, generación, presupuesto y orden temporal coherentes. No elimina simplemente el CHECK. Su down rechaza rollback antes de modificar historia.

Aplicación autorizada exclusivamente por pruebas en PostgreSQL stateoftheart_testing y APP_ENV=testing, con guardas existentes. Desarrollo y AWS quedan sin migrar. Un despliegue futuro autorizado necesitará aplicar esta migración y las anteriores pendientes antes de usar admisiones nuevas.

Sin dependencias, extensiones, tablas, servicios, infraestructura, workflows ni permisos nuevos. Se reutilizan cURL/Guzzle, OpenSSL y cifrado Laravel, PostgreSQL, discos privados, filesystem persistente y locks existentes. No se ejecutan comandos de producción.

## Validación y evidencia

Cierre de comprobaciones: 29 de noviembre de 2026.

| Selección                                                                                   | Resultado                                                       | Evidencia privada                                       |
| ------------------------------------------------------------------------------------------- | --------------------------------------------------------------- | ------------------------------------------------------- |
| ScientificClientTest + ScientificProfileTest + RetrievedEvidenceTest                        | **87/87; 293 aserciones**                                       | scientific-client-unit-complete.log                     |
| Integración nueva, pasada principal                                                         | **14/14; 136 aserciones**                                       | scientific-client-integration-final.log                 |
| Cortes de recibo/cola y recorrido repetido                                                  | **4/4; 48 aserciones**                                          | scientific-client-receipt-boundaries.log                |
| Comprobación final con metadatos completos: cinco hasta productos, recibos tardíos y cortes | **6/6; 91 aserciones**; repetición dirigida de casos anteriores | scientific-client-final-boundaries.log                  |
| Regresión histórica seleccionada                                                            | **30/30; 517 aserciones**                                       | scientific-client-historical-regression.log             |
| PHPStan completo configurado                                                                | **0 errores**                                                   | scientific-client-phpstan-close.log                     |
| Pint de PHP afectado                                                                        | Aprobado                                                        | scientific-client-pint-close.log                        |
| ScientificInterface frontend                                                                | **7/7**                                                         | scientific-client-frontend.log                          |
| TypeScript y lint type-aware de Show.vue                                                    | Salida 0, sin diagnósticos                                      | scientific-client-types.log, scientific-client-lint.log |

Job nativo: **1/1 y 4 aserciones**, scientific-client-job-profile.log; preserva 60 s para historia y adopta 150 s solo con perfil proveedor validado.

La integración nueva cubre 19 casos distintos, incluido el cierre de siete documentos, mediante validación incremental; las pasadas repetidas no se suman como casos nuevos. Incluye PostgreSQL, estados y cuerpos inválidos, cuota, artículo distinto, recibos tardíos, idempotencia, corrupción, pérdida de DB tras fsync y recuperación sin HTTP. La comprobación final usa el cliente y flujo definitivos. Las suites con reconstrucción de BD se ejecutan secuencialmente; las unitarias no la reconstruyen.

Regresión histórica: selección por nombres de ScientificProcessingTest, ScientificCompletionTest, ScientificProductsTest, BibliographyProductsTest y ScientificInterfaceTest. Comprueba admisión, HTTP sin locks de filas, recuperación, revocación, presupuestos, plazos, bytes persistidos, continuidad histórica, cinco/siete documentos, productos parciales/íntegros, limpieza y bibliografía congelada. No se repiten los validadores científicos individuales sin cambios.

Fallos intermedios investigados: precedencia de operadores JSONB en el CHECK, fixture HTTP sin restablecer explícitamente preventStrayRequests y una expectativa que exigía uncertain inmediatamente tras cambiar generación. Esta última se ajustó al contrato previo: sending permanece hasta recuperar después del lease, sin publicación ni reenvío. PHPStan detectó constantes ENDPOINT sin uso tras centralizar guardas; se retiraron. No se debilitan controles para aprobar.

El recorrido final de cinco PDF técnicos midió 15 llamadas, 361072 bytes de peticiones y 43233988 bytes lógicos incluyendo 42188820 bytes de reservas de recibos. Máximo generado reservado: 124928. Consumo y costo auténticos permanecen desconocidos. Resumen completo de comandos/resultados: storage/app/private/scientific-client-validation/validation-summary.json. Medición saneada: storage/app/private/scientific-client-validation/five-technical-capacity.json.

Formato de Markdown/Vue, enlaces locales y git diff --check comprobados al cerrar; solo se formatean archivos afectados. Sin build/despliegue ni ejecución de workflows.

La selección se ejecuta sobre código de aplicación real con HTTP fake y prohibición de solicitudes inesperadas. Se reutilizan PDF técnicos, fake documental, constructores científicos y expectativas existentes; no se regenera corpus ni se alimentan expectativas privadas al procesamiento.

Los logs completos, incluidos fallos intermedios, se conservan privadamente bajo storage/app/private/scientific-client-*. No son evidencia del proveedor. No se repite la suite funcional general.

## Revisión focalizada de cierre autorizada

El responsable aprobó la dirección funcional y técnica y pidió explicar el contador de persistencia y comprobar siete artículos antes del commit local. No se modifica código de aplicación, límites, contratos, infraestructura ni configuración operativa durante este cierre. Únicamente se parametriza el helper de admisión de pruebas para reutilizar los siete PDF técnicos existentes y se añade un caso de capacidad integrado.

### Contador acumulativo frente a datos guardados

| Componente lógico                                                     | Cinco técnicos, evidencia previa | Siete técnicos, cierre |
| --------------------------------------------------------------------- | -------------------------------: | ---------------------: |
| Snapshot, peticiones, respuestas canónicas, resultados y dependencias |                          1045168 |                1354564 |
| Reserva preventiva de recibos                                         |                         42188820 |               53439172 |
| Total contabilizado                                                   |                         43233988 |               54793736 |
| Techo conservado                                                      |                         67108864 |               67108864 |
| Margen al completar P6                                                |                         23874876 |               12315128 |

Cada envío carga irrevocablemente ceil(2097152 / 3) × 4 + 16384 = **2812588 bytes** de reserva de recibo: cuerpo original en base64 hasta 2 MiB más 16 KiB de envoltura. No son bytes efectivamente ocupados ni una reserva exclusivamente para respuestas tardías: todos los recibos permiten conservar la respuesta antes de la publicación en BD. Quince envíos reservan 42188820; diecinueve, 53439172. La reserva no se devuelve por recibir menos bytes. El registro efectivo del recibo no vuelve a añadirse al contador; tampoco se reserva otro recibo al recuperar o repetir su registro.

El desglose comprobado de siete es: snapshot 29343; peticiones 467860; respuestas originales canónicas en base64 145740; resultados con metadatos 681973; dependencias 29648. La suma es exactamente 1354564. Los cuerpos originales HTTP suman 109285 bytes y ya están incluidos mediante sus 145740 bytes base64, no se suman otra vez. Los metadatos incluidos en resultados y recibos tampoco se contabilizan como una tercera partida independiente.

Los 19 recibos efectivos suman **163950 bytes de JSON lógico**, ya cubiertos por la reserva, y **295076 bytes de archivos cifrados autenticados**. La diferencia física de 131126 bytes corresponde a las envolturas y codificación del cifrado Laravel, no a un cargo adicional al contador lógico. El caso satisfactorio no produce recibos tardíos: cero. Las pruebas anteriores acreditan su conservación con la misma reserva y el máximo de un recibo inmutable por unidad.

La respuesta original existe intencionalmente en PostgreSQL y dentro del recibo privado. Esta redundancia permite recuperar el corte entre fsync y registro de respuesta, o conservar evidencia cuando la barrera de publicación ya no permite escribir el resultado. No hay doble cargo accidental del mismo recibo: existe una reserva máxima muy conservadora, además del tamaño efectivo de la copia canónica y del resultado. En siete, 53275222 bytes de esa reserva no fueron utilizados por los JSON efectivos; no se cambia su política acumulativa en este cierre.

La evidencia histórica comparable de siete técnicos contabilizaba 1326242 bytes sin esta reserva. El componente canónico nuevo aumenta solo **28322 bytes**, hasta 1354564, por el perfil, envolturas y metadatos nuevos. El salto aparente procede principalmente de la reserva, no de una multiplicación equivalente del contenido científico. Las mediciones históricas de otros corpus de cinco no son directamente comparables por tamaño y contenido.

El contador no mide almacenamiento físico PostgreSQL, cifrado, índices, WAL, backups, PDF originales ni archivos de productos. Los productos de siete miden JSON 614819, HTML 1041594 y DOCX 8520 bytes, fuera de este contador científico como antes. Estos tamaños son evidencia técnica sintética y no una previsión suficiente de disco AWS.

### Capacidad y garantías finales

Se ejecutó **una sola** prueba adicional: `php vendor/bin/pest tests/Concurrency/ScientificClientIntegrationTest.php --filter='seven technical documents' --compact`: **1/1, 35 aserciones**, 49852 ms. Reutiliza los siete PDF técnicos y las fixtures científicas existentes, el cliente definitivo y HTTP fake. Completa las 19 unidades, P6 válido y JSON/HTML/DOCX legibles; comprueba por igualdad exacta el contador contra su desglose. Reserva 145408 tokens generados y conserva 12315128 bytes de margen. Pint del único PHP tocado: aprobado. PHPStan, frontend y suites anteriores se reutilizan porque no cambió el código cubierto.

La viabilidad técnica de siete está comprobada en testing con esas respuestas sintéticas. No garantiza capacidad para cualquier combinación de respuestas de hasta 2 MiB ni para siete artículos reales: siguen vigentes las guardas acumulativas y la aprobación del ensayo auténtico. No se amplía 64 MiB ni se reduce la reserva. Medición privada saneada: storage/app/private/scientific-client-validation/seven-technical-capacity.json; log: storage/app/private/scientific-client-seven-capacity.log.

Se reutiliza la evidencia anterior para confirmar: denegación live antes de credenciales; fake con procedencia simulada; recibos tardíos sin publicación obsoleta, reapertura o sobrescritura; recuperación sin reenvío incierto; y restricciones históricas de PostgreSQL conservadas. Los archivos de prompts P1–P6 y las configuraciones documentales y de colas son idénticos a HEAD. No se repiten esas pruebas sin cambios posteriores pertinentes.

Revisión final del diff y lista de archivos limitada al incremento, sin credenciales, permisos, PDF, respuestas privadas o artefactos temporales. El staging autorizado exige lista exacta y `git diff --cached --check` satisfactorio antes del commit; el hash resultante se comunica en el informe de cierre.

## Pendientes y criterios para el incremento 2

- Extensión A del permiso firmado; autoridad, diario, revocación y referencia científica real.
- Entrada controlada, aislamiento efectivo de job/cola y transición C6 → ciencia real.
- Presupuesto compartido y pacing: 71/15/40 es solo hipótesis; no se implementa ni aprueba una política definitiva. Preservar reserva de limpieza.
- Tokens de entrada, cuotas efectivas, costos, vigencia de autorización y margen de finalización/limpieza; los precios de Hydrogen no restringen Flash-Lite.
- Coordinar tiempos y daemon nativo con la rama AWS. No se habilitan los tiempos propuestos para tráfico real.
- Resolver y acreditar failure-db-lock, query-db-lock y http-timeout-descendants, además de permisos y contención Ubuntu. Mayor timeout no acredita terminación.
- Autorizar específicamente el corpus y la ejecución del primer ensayo integrado.

Solo respuestas auténticas podrán acreditar formas efectivas de citas/URI, disponibilidad del modelo, aceptación real de schemas, latencias, cuotas, consumo, calidad de evidencia y suficiencia científica. completed seguirá siendo conformidad técnica, no aprobación científica.

Incremento 1 aprobado en su dirección funcional y técnica; cierre focalizado satisfactorio y preparado para el commit local autorizado. Sin push. No comenzar el incremento 2 sin autorización.

## Seguimiento autorizado: incremento 2

El responsable confirma el incremento 1 aprobado y cerrado en `811b0d40012e9d53213d36ee254d030c5dc3f917`, y autoriza la implementación/validación fake del [ensayo científico integrado](ENSAYO_CIENTIFICO_GEMINI_2.md). Las propuestas anteriores 71/15/40 y 10800 s no son decisiones vigentes para el contrato integrado nuevo. Se conserva definitivamente el techo lógico de 64 MiB. Continúan prohibidos tráfico real, consulta de credenciales, permisos reales y despliegues hasta su autorización independiente.
