# Propuesta de ruta experimental supervisada

> Decision posterior: se conserva este historial; la instalacion CLI separada
> queda sustituida por [integracion AWS con interfaz](INTEGRACION_AWS_SUPERVISADA.md).
> El responsable informa boundary 15/15, blocked 3/3 y scientific 5/5 aprobados.
> La conformidad EC2 y habilitacion real siguen pendientes. Primer corpus prioritario.

29 de noviembre de 2026. **Propuesta para aprobacion; no implementada.**
Objetivo: un ensayo academico autentico, reproducible y acotado. No equivale a
conformidad productiva completa ni habilita transporte, credenciales o permisos.
Reutiliza la aplicacion, workers Laravel, systemd/cgroups y mecanismos de
[ensayo firmado existentes](ENSAYO_CIENTIFICO_GEMINI_2.md).

## Viabilidad y limites del estado actual

La modalidad supervisada es viable como procedimiento sobre lo existente,
condicionada a los requisitos A siguientes. Todavia no se puede iniciar:
solo el job documental nativo de inicializacion esta aprobado; arranque
cientifico y terminacion adversarial siguen pendientes. No se inventa evidencia
por el resultado historico 39/42 ni por la integracion completa HTTP fake.

Bloqueos concretos adicionales al CI: FileSearchTrialAuthorization mantiene
LINUX_OPERATIONALLY_APPROVED=false y AUTHORITY_SHA256 vacio. Configuracion .env
no puede aprobarlos. Cambiarlos exige un incremento posterior revisado con la
evidencia exigible y el pin de autoridad independiente. No se propone un bypass
experimental ni usar forTesting fuera de testing. El operador del manifiesto
debe coincidir con el UID efectivo stateoftheart-worker; el responsable humano
firma/autoriza fuera de ese usuario, sin entregar al worker la clave privada.

## Clasificacion de garantias

A = imprescindible antes del primer transporte real; B = aplazable solamente
con el control indicado; C = madurez productiva. La clasificacion no declara
ninguna prueba pendiente como aprobada.

| Elemento                                                           | Clase y condicion                                         | Justificacion / control verificable                                                                                                                                                                                                                                                                      |
| ------------------------------------------------------------------ | --------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| boundary                                                           | A                                                         | Deben aprobar ambos jobs nativos inocuos, lectura de descriptores/autoridad, runtime privado compartido, aislamiento y negativos de notificacion. Que solo apruebe el documental no cubre ciencia.                                                                                                       |
| blocked                                                            | A: los tres casos originales                              | failure-db-lock, query-db-lock y http-timeout-descendants acreditan independencia de PHP bloqueado, muerte del grupo y backend antes de desbloquear al observador. Un operador atento no proporciona esa deadline.                                                                                       |
| scientific                                                         | A: los cinco casos focalizados existentes                 | Validan conexion/cola, 150 s, lease 180, redelivery 210 sin otro transporte, fencing, recibo/no recibo y deadline persistida. Separarlos o crear una suite nueva ahorraria poco y perderia evidencia critica.                                                                                            |
| full                                                               | B respecto a repetirlo manualmente; conservado automatico | La etiqueta completa no es un requisito adicional distinto de sus garantias. Se reutiliza la ejecucion automatica de main/PR, sin duplicarla. Todo fallo relevante de seguridad/recuperacion bloquea; no se omiten checks requeridos para integrar. No hay evidencia vigente de full tras esta frontera. |
| Conformidad EC2                                                    | A para la configuracion efectiva usada                    | CI Ubuntu no prueba usuarios, mounts, APP_KEY, permisos FPM, filesystem, backends ni unidades instaladas en EC2. Preflight y sonda inocua aislada deben acreditarlos sin Gemini ni reconstruir la BD de aplicacion. Alta disponibilidad y escalado son C.                                                |
| Terminacion principal/descendientes y locks PostgreSQL             | A                                                         | Unidad/InvocationID/MainPID correctos, muerte efectiva, cgroup sin supervivientes, conexion identificada desaparecida y lock disponible dentro de los limites actuales. Nunca liberar el bloqueo del observador para aprobar.                                                                            |
| Recuperacion tras muerte                                           | A para seguridad/resultados; B para automatizarla         | Recibos integrados recuperables sin HTTP adicional; ausencia de recibo permanece uncertain. Restart=no, detener avance y recuperar manualmente solo tras muerte, backend ausente, lock disponible y lease vencido. No borrar jobs, recibos o generaciones para continuar.                                |
| Duplicados, exclusion y generaciones                               | A                                                         | Un operador no evita redelivery ni resuelve una respuesta perdida. Mantener tries=1, reservas/presupuestos duraderos, lock fisico y fencing. No reenviar una solicitud incierta ni reiniciar su presupuesto.                                                                                             |
| Limpieza remota y cortes A/B                                       | A para cierre; B para ejecucion supervisada               | Inventario remoto verificado, permiso vigente para cleanup, integridad de resultados y cortes custodiados. Puede operarla una persona con las acciones existentes. Matar HTTP/PHP no acredita cancelacion remota; si hay incertidumbre se bloquea limpieza incompatible y otro corpus.                   |
| Acceso, identidad, autoridad, gastos y persistencia                | A                                                         | Un responsable, acceso restringido, un run activo, corpus/hash/modelo/perfil exactos y presupuestos por fase/total firmados. Autoridad offline, pin y diario append-only real; APP_KEY estable y respaldo recuperable. Validar cuota/coste reales y aprobar tope economico, no inferir gratuidad.        |
| Recuperacion autonoma, alertas permanentes y operacion 24/7        | B/C                                                       | Observacion humana durante todo el ensayo, Restart=no, ninguna recuperacion programada, registro de inicio/fin/paradas y checklist firmado antes de continuar. No prometer servicio sin operador.                                                                                                        |
| Multiusuario simultaneo, escalado, OIDC/SSM, despliegue automatico | C                                                         | Se conserva lo construido y se usa despliegue manual reproducible. No se necesitan runners en EC2, Node alli, nuevos servicios ni arquitectura alternativa.                                                                                                                                              |

No se aplazan integridad cientifica, autorizacion, privacidad, consumos,
recibos, aislamiento, limpieza conservadora o incertidumbre remota. Si full
revela una falta critica no cubierta por los scopes, pasa a A; clasificarlo
como B no autoriza ignorarla. Mantener todos los automatismos existentes.

## Secuencia minima hasta el primer ensayo

1. Publicar por separado la correccion de fixture cuando el responsable lo
   autorice. Ejecutar boundary; si aprueba, blocked; si aprueba, scientific.
   Mismo SHA, detener ampliacion ante fallo, cotejar environment/observations/JUnit.
   No repetir diagnostic. Acreditacion inicial CI Linux con HTTP fake, no Gemini.
2. Revisar e integrar el codigo autorizado mediante el procedimiento del repo,
   conservando CI funcional y full automatico; reutilizar esos resultados.
   Obtener SHA final aprobado y su frontend exacto, sin rebuild en EC2.
   No integrar mediante un bypass de checks ni declarar conformidad completa
   basandose solo en los scopes focalizados.
3. Despliegue manual autorizado con Gemini cerrado y workers parados. Conservar
   APP_KEY, shared/.env/storage, instalar Composer lockfile y parche PDF,
   dependencias/extensiones pendientes y artefacto frontend verificado. Antes
   de las migraciones pendientes, respaldo de BD y archivos, copia externa
   cifrada y comprobacion de restauracion aislada con clave conservada fuera
   del repositorio; la contrasena GPG se introduce manualmente, sin texto plano.
4. Instalar/verificar identidades y frontera segun
   [procedimiento Ubuntu](FRONTERA_EXTERNA_LINUX.md). Codigo/config/cache no
   escribibles por el worker, runtime privado group/setgid, FPM en el grupo,
   descriptores/autoridad legibles sin escritura, diario root-owned append-only.
   Verificar unidades efectivas y application_name/sondeo PostgreSQL solo worker;
   sonda nativa inocua de terminacion y acceso cruzado sin datos reales ni HTTP
   real. No ejecutar la suite que reconstruye testing sobre la BD de aplicacion.
5. Con evidencia A suficiente y aprobacion independiente, revisar el incremento
   minimo de pin/aprobacion Linux y su publicacion/despliegue. Sigue cerrado el
   transporte hasta disponer del permiso concreto. Confirmar proyecto proveedor,
   modelo/cuotas y presupuesto; restringir acceso y operaciones al responsable.
   Preparar los cinco PDF exactos, hashes/orden/tema y run mediante trial-input;
   firmar fuera de EC2 el manifiesto limitado, instalar una vez sobre/hash/diario
   protegidos. Sin clave privada de autoridad en EC2 ni stdout/repositorio.
6. El operador supervisa un unico run, sin workers generales/otros corpus.
   Preparar con las acciones prepare/work existentes y unidad documental;
   comprobar ready y corte A, custodiar hash. Ejecutar science-work en su unidad
   dedicada, conservar perfiles, cola y presupuestos existentes. Vigilar estados,
   consumos, logs saneados y plazos durante toda la ventana; conservar Restart=no.
7. Verificar productos por las acciones existentes y descargas autorizadas:
   DOCX/HTML/JSON, hashes, procedencia y trazabilidad P1-P6. Validez de esquema
   o CI fake no certifica verdad cientifica: registrar respuestas reales,
   latencias, cuotas, errores y evaluar cientificamente fuera de la plataforma.
8. Detener unidades y confirmar ausencia de procesos/backends. Ante muerte o
   error, cercar/recuperar con stop/recover/science-recover solo cuando proceda;
   no repetir transporte incierto. Antes de cleanup comprobar que ninguna
   operacion remota pueda seguir usando los recursos; si no se puede, cuarentena
   y resolucion supervisada. Con consentimiento y permiso vigente, cleanup,
   inventario verificado y corte B; respaldo externo de resultados/evidencia y
   revocacion del permiso. Marcar cerrado solo con cierre efectivo verificable.
9. Otro corpus requiere cierre anterior sin actividad/residuos ambiguos, evidencia
   y resultados preservados, presupuesto disponible verificado y nuevo run/
   manifiesto/permiso independiente. No reutilizar sobres, diarios o presupuestos.
   Un ensayo satisfactorio no acredita operacion repetida: revisar incidentes y
   completar regresiones afectadas antes de repetir. Sin operador, no iniciar.

Si un plazo o permiso vence, se detiene el avance; no se modifica la ventana ni
se emite una renovacion para ocultar consumos/operaciones inciertas. Resolver el
estado y aprobar especificamente la limpieza pendiente antes de otro corpus.

## Preparacion paralela y decisiones pendientes

Mientras CI se ejecuta, preparar corpus aprobado y hashes, protocolo externo de
evaluacion academica, checklist de despliegue, inventario de migraciones/
dependencias y plan de custodia/backup. Tambien borrador sin firma del permiso,
topes y responsables. Ninguno requiere AWS, credenciales, permisos emitidos o
HTTP real en este incremento. Los scopes sobre la misma BD testing se ejecutan
secuencialmente; desplegar, autorizar y usar Gemini depende de pasos anteriores.

Requieren aprobacion posterior: esta modalidad y aplazamientos B/C; integracion/
publicacion; instalacion/migraciones/preflight en EC2; pin y aprobacion Linux
con evidencia; presupuesto y permiso especificos; habilitacion real y limpieza.
No se solicita arquitectura nueva. Permanecen los riesgos de respuesta remota
incierta, cuota/modelo no disponibles, insuficiencia cientifica o fallo del
host. Se registran y detienen el ensayo cuando comprometan seguridad o validez;
no se convierten en exito por ser una entrega academica.
