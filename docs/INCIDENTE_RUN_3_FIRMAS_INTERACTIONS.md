# Run 3: barrera sensible y firmas de Interactions v1

Fecha: 1 de diciembre de 2026. Base desplegada: f344024109ecb32cb556c0b8e2e21f3774159360.
Incremento local autorizado; sin commit, push, AWS ni Gemini real.

## Evidencia y alcance

Segun el operador, run 3 tiene siete PDF STATE_ACTIVE, preparacion ready y corte A.
Etapa 39/F2.4/documento 15: failed/sensitive_payload_rejected, HTTP 200,
una entrega, request965 bytes, response/result null, persisted967 bytes.
Una reserva cientifica de19 y2048 tokens; otras18 unidades pendientes sin entregar.
Sin incertidumbre, lease liberado, proveedor libre; daemon cientifico idle.
Falta confirmar en AWS response_sha256 y ausencia del recibo.

La trayectoria coincide con el rechazo del cuerpo HTTP antes del recibo.
No existe evidencia para atribuir la regla exacta ni demostrar que este incidente
fuera un falso positivo. Las colisiones corregidas se reproducen con bytes sinteticos.
No se reanuda el estado failed ni se reutiliza su permiso para otro ensayo.

## Contrato y correccion

Fuentes oficiales revisadas el 1/12/2026:

- [ThoughtStep](https://github.com/googleapis/python-genai/blob/main/google/genai/_gaos/types/interactions/thoughtstep.py).
- [FileSearchCallStep](https://github.com/googleapis/python-genai/blob/main/google/genai/_gaos/types/interactions/filesearchcallstep.py).
- [FileSearchResultStep](https://github.com/googleapis/python-genai/blob/main/google/genai/_gaos/types/interactions/filesearchresultstep.py).
- [FileCitation](https://github.com/googleapis/python-genai/blob/main/google/genai/_gaos/types/interactions/filecitation.py).
- [Base64EncodedString](https://github.com/googleapis/python-genai/blob/main/google/genai/_gaos/types/base64fileinput.py).
- [TextResponseFormat](https://github.com/googleapis/python-genai/blob/main/google/genai/_gaos/types/interactions/textresponseformat.py).

Las tres firmas de pasos son Optional[Base64EncodedString] en las respuestas;
Base64FileInput pertenece a los tipos de entrada del SDK, no a objetos JSON de respuesta.
Ausencia/null estan admitidos; tipo distinto, vacio o Base64 no canonico no obtiene
un envelope valido en esta implementacion. El parser exigia thought.signature aun siendo opcional: corregido.
El SDK deja pasar str sin verificar su codificacion y usa Base64 estandar para bytes.
Exigir Base64 estandar canonico no vacio es una restriccion local conservadora del
tratamiento; no una comprobacion criptografica ni una validacion que haga el SDK.
Formatos alternativos no canonicos siguen bloqueados hasta evidencia y revision especificas.

ScientificPayloadSafety conserva las reglas de credenciales. Solo reconoce semantica
opaca en steps[i].signature para thought y, exclusivamente en F2.4, file_search_call
/file_search_result. Exige perfil proveedor, limite de cuerpo, envelope validado con
modelo e ID admitidos y vinculos call/result coherentes. No hay excepcion por nombre
signature en otro campo, texto, cita, JSON anidado, request ni resultado cientifico.

El cuerpo debe tener claves JSON no duplicadas para que la proyeccion no oculte valores
anteriores. Se inspeccionan tambien los bytes Base64 decodificados con la misma barrera;
una credencial completa con forma AIza nunca obtiene trato opaco por ser Base64.
La codificacion no certifica autenticidad ni ausencia de secretos. No disponemos de
verificador criptografico local de la firma del proveedor; se mantienen las barreras
de transporte, identidad, esquema y procedencia existentes y el criterio conservador.

Las firmas no sirven a la evaluacion cientifica ni a una continuacion: store=false,
background=false y sin previous_interaction_id. Thought ya se excluia del resultado;
ahora se excluye signature de la proyeccion procesada de los dos pasos File Search.
La proyeccion de inspeccion nunca sustituye el cuerpo retenido: response_body, recibo
cifrado version1, response_sha256 e identificadores basados en la respuesta conservan
los bytes originales exactos. No cambian hashes de solicitudes, admisiones ni diario.
Registro y lectura del recibo aplican el mismo tratamiento que la primera validacion.
Eliminar firmas tambien del cuerpo auditado exigiria distinguir nuevos digests/proyecciones
y cambiar la semantica del recibo; se evita esa ampliacion conservando el original cifrado.

## Diagnostico saneado

Evento privado scientific_payload_rejected, sin cuerpo ni valor coincidente:

- phase: request_admission, request_transport, http_response, receipt_record,
  receipt_read o result_persistence (payload para la API generica existente).
- rule estable: key.apikey/accesstoken/refreshtoken/authorization/password/secret/headers;
  text.bearer/google_api_key/private_key/credential_assignment;
  json.duplicate_key, signature.invalid_encoding o payload.depth_limit.
- location: ruta con propiedades conocidas e indices; nombres desconocidos se reducen a *.
  ~base64 identifica la inspeccion de bytes decodificados. Nunca incluye valores.
- http_status cuando existe, body_bytes y body_sha256 del cuerpo ORIGINAL de esa fase,
  run_id y stage_id cuando existe contexto. Sin headers ni fragmentos.

Un fallo del logger no admite el cuerpo: sigue rechazado. No se persisten cuerpos
rechazados ni se crea su recibo; se mantienen hash, HTTP status y reserva consumida
segun el flujo existente. Un rechazo al leer recibo sigue siendo receipt_integrity,
con el evento saneado que explica la regla. Los argumentos sensibles se redactan
mediante SensitiveParameter tambien en las entradas de request, resultado y recibo,
para proteger trazas aunque zend.exception_ignore_args este desactivado. No se leen credenciales para reconocer patrones.

## Revision preventiva

Se mantiene steps/model_output/content/text, JSON estructurado sin reparacion y sin
promover estados no completed. Response format usado por P1-P6: type=text,
mime_type=application/json y schema; coincide con TextResponseFormat del SDK.
File Search usa pasos enlazados; las citas se interpretan en annotations.file_citation.
FileCitation documenta offsets en bytes, source, file_name, document_uri y pagina
opcionales: permanecen validacion UTF8, identidad exacta y contraste con PDF original.
El SDK advierte que algunos limites JSON Schema se ignoran y un esquema demasiado
complejo puede devolver400; permanecen los validadores locales, sin prometer aceptacion
de todos los esquemas en el proveedor ni modificar prompts sin evidencia.
Una cita sin recurso/fragmento verificable sigue siendo insuficiente o no verificable.
Firmas, summaries, diagnosticos y metadatos no se convierten en texto cientifico.

No se ha demostrado otro bloqueo contractual que justifique ampliar este incremento.
La respuesta real puede carecer de evidencia atribuible, incumplir esquema, agotar
limites o ser rechazada legitimamente; no se rebajan esas barreras. Textos que coincidan
con Authorization: o claves headers siguen rechazados; una eventual excepcion adicional
requiere evidencia saneada y decision aparte. La simulacion no acredita respuestas reales.

## Expiracion durante limpieza: actualizacion posterior

El responsable confirma que el permiso expiro con cleanup running, sin B y una raiz
sin cierre. El cierre normal siguiente ya NO aplica al estado actual. Usar exclusivamente
el [procedimiento administrativo especifico](CIERRE_ADMINISTRATIVO_RUN_3.md), despues de
revision y acreditacion de su incremento. No renovar el permiso ni repetir cleanup.

## Cierre normal del run 3 en la release actual

El nucleo existente admite ciencia failed sin lease vivo. No necesita cierre especial.
Usar la sesion y helpers trial_step/observe_trial de
[HERRAMIENTAS_ENSAYO_SUPERVISADO](HERRAMIENTAS_ENSAYO_SUPERVISADO.md#secuencia-supervisada-por-corpus).
Conservar APP apuntando a f344024 y AUTH/packet/entorno del run 3, sin copiarlos a otra
release ni alterar aprobacion, diario, contadores o firma.

1. Confirmar failed, uncertain=0, sin llamada activa ni trabajos/reservas de cola,
   y lease liberado. Detener daemon cientifico idle; verificar muerte de ambos workers,
   MainPID0, cgroups vacios, backends sota:d:3:/sota:s:3: ausentes y locks disponibles.
   Si es run web, detener tambien su supervisor para impedir reinicios; comprobar sus
   unidades y dependencias individuales mediante el procedimiento web vigente.
2. Ejecutar stop bajo el permiso vigente: conserva fallo y reservas y pasa a cleanup_only.
3. Con consentimiento expreso del propietario/operador para borrar los chunks del run 3,
   avanzar cleanup de un paso por invocacion; esperar next_action_at y pacing antes de resume.

```bash
RUN=3
sudo systemctl stop "stateoftheart-science@$RUN.service"
# Verificar tambien documental y supervisor si aplica, sin matar una llamada activa.
trial_step stop
if trial_step cleanup --allow-document-chunks --confirm-run="$RUN"; then STEP_EXIT=0; else STEP_EXIT=$?; fi
# Solo tras inspeccionar pending/running y esperar next_action_at:
if trial_step cleanup --resume --allow-document-chunks --confirm-run="$RUN"; then STEP_EXIT=0; else STEP_EXIT=$?; fi
# Observar SIN --verify-products; puede devolver exit1 por el fallo cientifico historico.
if observe_trial; then OBS_EXIT=0; else OBS_EXIT=$?; fi
```

No ejecutar products, science-recover, prepare ni reiniciar ciencia. Exit0 puede ser
advanced y exit1 puede ser pending; inspeccionar estado, no automatizar reenvios ciegos.
Ante incertidumbre, needs_review, pausa, agotamiento o expiracion, detenerse e investigar.
No revocar antes de terminar el borrado: bloquearia las solicitudes de limpieza.

Cleanup preserva A existente, verifica cada ausencia, inventario vacio y GET store404;
al confirmar completed, revoca y genera B automaticamente. B admite ciencia fallida
sin productos e incluye sus hashes, errores y una reserva consumida, sin acreditar
resultado cientifico. Exigir cleaned_at, todos deleted y B.previous_sha256=A.sha256.
Si la ausencia ya esta acreditada y falta solo B, la accion local trial_step cut-b puede
emitirlo bajo sus guardas; no borrar/recrear cortes. No llamar cleanup tras revocacion.

Limitacion existente del observador: scientific_review se evalua aun despues de reconocer
closed; mostrara halt por science=failed aunque B sea valido. --verify-products falla
porque no hay productos. El cierre se acredita con los campos y cortes canonicos,
no con ese exit ni con productos inexistentes. No se cambia el observador en este incremento.
El motor del kit D es compatible; un wrapper privado que exija productos, checkpoint=closed
sin scientific_review o exit0 del observador requiere omitir esas expectativas de exito
cientifico para este cierre fallido. No se ha inspeccionado ni acreditado ese kit privado.

## Capacidad y siguiente ensayo

Recalcular despues de cleanup con la consulta de solo lectura de
[capacidad compartida](HERRAMIENTAS_ENSAYO_SUPERVISADO.md#preparacion-anticipada-de-los-25-corpus).
Incluye raices de todos los runs del proyecto proveedor, tambien solicitudes administrativas
importadas de incidentes 1/2. No contar observaciones como solicitudes nuevas. Las raices
sin cierre confirmado/rechazado no caducan aunque exista archivo administrativo verificado;
no ignorarlas ni tratarlas como llamadas aun vivas si el expediente acredita su cierre.
Cualquier incertidumbre nueva o expediente no verificado bloquea el nuevo ensayo.

Con la politica actual, U raices contadas dejan max(0,86-U) de preparacion y
max(0,126-U) compartidas; reserva limpieza40, ventana15000 s. Ciencia tiene bucket19
propio, sin reembolso de la reserva del run 3. Limpieza ideal de siete:25 solicitudes;
reserva40 no garantiza todos los sondeos/paginas. No afirmar capacidad restante numerica
sin inventario real. Ejemplo solo condicional: U=22+31+25=78 deja8 de preparacion y48
compartidas, insuficiente incluso para preparacion ideal24 de otro corpus.

Las cerradas salen a closed_at+15000s; las abiertas historicas siguen contando.
Planificar capacidad antes de firmar, incluyendo asincronia, C6 y reserva40. Aceptar
menos de todo el presupuesto requiere decision explicita informada por el headroom
real; no ampliar politica, borrar historia ni emitir permisos para eludir una espera.
Ventanas propuestas7200/3600/4200, total15000s; el nuevo permiso debe dar ventanas
completas y deadline fijo, sin heredar el del run fallido. Para run3, con expiracion
13:32:45UTC, ciencia ya esta fallida y cleanup debe terminar antes de esa expiracion;
reservar4200s habria situado su margen a12:22:45UTC, sin extender ninguna fecha.
Nuevo run/KEY/paquete firmado/diario, nueva indexacion; pueden reutilizarse los PDF
originales privados mediante la aplicacion, nunca asociaciones remotas del run fallido.

Las fixtures generales usan firmas sinteticas canonicas breves; el recorrido completo
de siete documentos activa explicitamente firmas de64KiB con colision en todas las
etapas. No se impone esa carga artificial a los demas casos operativos nativos.

## Inventario focalizado

- app/Services/Analysis: ScientificPayloadSafety.php (nuevo), ScientificProfile.php,
  ScientificFailure.php, ScientificContext.php y ScientificReceipt.php.
- app/Services/Gemini: InteractionResponse.php y ScientificClient.php.
- tests/Unit: ScientificPayloadSafetyTest.php (nuevo) y ScientificClientTest.php.
- tests/Support/ScientificFixtures.php; tests/Concurrency/ScientificClientIntegrationTest.php
  y tests/Concurrency/IntegratedTrialTest.php.
- Este documento (nuevo) y ESTADO_ACTUAL.md. Total14 archivos; sin migraciones ni dependencias.

## Validacion y publicacion

Resultados locales acreditados:

- 152 pruebas unitarias /359 aserciones: perfil, parser, barrera, ubicaciones, Base64,
  credenciales sinteticas y trazas con argumentos habilitados.
- 116 regresiones cientificas /1101 aserciones: procesamiento, terminacion P1-P6,
  recibos, revocacion, plazos, generaciones, presupuestos y ensayo integrado.
- 9 comprobaciones finales /238 aserciones: corpus siete con firmas largas,
  ensayo firmado completo, fsync/tamper, cola nativa simulada, registro/lectura
  del recibo, rechazo HTTP200 y cierre fallido sin productos. Revalidan las
  fronteras tras las guardas finales; no son nueve casos distintos adicionales.
- Caso final de cierre siete /23 aserciones:7 STATE_ACTIVE y A, F2.4 failed,
  una reserva/2048 tokens, otras18 unidades pending/deliveries0;25 solicitudes
  de limpieza, A intacto, B valido, sin productos ni cambios de generacion.
- Pint, PHPStan nivel7, formato Markdown, enlaces y git diff --check correctos.
- Corpus siete sintetico:19 solicitudes y145408 tokens reservados;57676491 bytes
  logicos incluidos53439172 reservados para recibos, dentro de67108864.
  reports.json, reports.html y state-of-the-art.docx generados y verificados.

Los116 se ejecutaron tambien con firmas largas en las fixtures proveedor generales;
la seleccion final verifica su activacion acotada al corpus siete y las fixtures
breves canonicas restantes. Se conserva esa evidencia de estres sin repetir toda
la regresion por el cambio de datos de prueba. Los atributos finales de privacidad
no cambian el procesamiento y tienen su prueba especifica de traza.

Evidencia privada ignorada: storage/app/private/integration-validation/run-3-sensitive-response/
(unit-final.xml, regressions.xml, final-boundaries.xml, seven-failed-closure.xml,
inventory.json, validation.json,
review.diff). No contiene evidencia cientifica real ni permite atribuir el incidente.
Pruebas limitadas a PostgreSQL stateoftheart_testing y HTTP fake con bloqueo de stray.
No se ejecutan las248 pruebas documentales anteriores ni frontend ajeno al cambio.
Por afectar entrada HTTP, recibos y parser cientifico son obligatorios Pint, PHPStan7,
regresiones afectadas de reservas/recuperacion/firmas y cierre integrado.

Tras revision y autorizacion independiente de commit/push: CI funcional completo y
file-search-linux-operational full del SHA definitivo (incluye ciencia nativa y web),
frontend del mismo SHA y procedimiento de release inmutable existente. Windows no
acredita muerte del daemon ni aislamiento Linux. No hay migraciones, cambios de politica,
permisos, systemd, dependencias ni frontend. La migracion web de la release base permanece.
Cerrar y custodiar run3 con release actual antes de publicar el nuevo permiso; desplegar
solo el SHA acreditado, comprobar entorno/opt-ins cerrados y firmar el siguiente run.
No realizar solicitudes reales hasta autorizacion y precondiciones operativas independientes.
