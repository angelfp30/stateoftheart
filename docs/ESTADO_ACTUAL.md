# Estado operativo de Stateoftheart

Actualizado: 29 de noviembre de 2026. [Histórico del cliente científico](CLIENTE_CIENTIFICO_GEMINI_1.md), [estado previo](ESTADO_ANTES_CLIENTE_GEMINI_2026_11_28.md).

## Base aprobada

- HEAD base del incremento 2: `811b0d40012e9d53213d36ee254d030c5dc3f917`, rama main; árbol inicialmente limpio.
- Incremento 1 del cliente científico aprobado y cerrado por el responsable; CI del commit base exitoso, confirmado por el responsable el 29 de noviembre de 2026. Techo lógico de persistencia de **64 MiB conservado definitivamente**.
- MVP, UI científica y bibliografía mínima aprobados. Se mantienen síntesis comparativa por ejes, separación P1–P6, propiedad y productos privados.

## Incremento 2 aprobado funcionalmente y cierre local autorizado

- [Ensayo científico integrado Gemini](ENSAYO_CIENTIFICO_GEMINI_2.md): implementación y pruebas fake aprobadas funcionalmente por el responsable; staging y commit local autorizados, sin permiso para ejecutar ensayo auténtico.
- Alternativa A: manifiesto firmado version=2 con perfil científico completo, operaciones, presupuestos, plazos y límites locales. RSA-SHA256, autoridad independiente, diario protegido acumulativo y contexto efectivo reutilizados.
- Permisos documentales históricos sin version mantienen exclusivamente su significado y perfil 86/40/126, 10800 s. No se promueven mediante flags.
- Preparación → ciencia → solo limpieza → revocado. C6 y corte A verificables preceden a wake; admisión/coordinador/unidades vigentes, sin máquina paralela.
- Consumo científico previo al HTTP ligado a unidad persistida, petición, generación, lease y operador. Recibos duraderos se recuperan sin envío; incertidumbre y revocación no se convierten en reintento/publicación.
- Referencia integrada: **86 documentales + 15 científicas + 40 limpieza = 141**. Reserva separada e irreversible; fórmula científica 2N+5, sin ampliar el ensayo previsto de cinco.
- Referencia temporal: preparación 7200 s, ciencia 3600 s, limpieza **4200 s**, vigencia **15000 s**. Ajuste justificado: 40 × (80+20) + 120 = 4120 s; 3600 s no cubre esa provisión conservadora.
- Nuevo comando local trial-input reutiliza CreateAnalysisRun normal/idempotente; trial-work amplía prepare, science-work, science-recover, products, stop y conserva cleanup/revoke/cortes. Entrada real bloqueada; UI existente permite consultar y descargar productos.
- Conexión nativa scientific_trial, tabla jobs existente, cola por run, retry_after=210. Ciencia HTTP 10/120, job/worker 150, lease 180, deadline 3600 s. Sin cambios globales ni de tiempos documentales.
- Pacing compartido de 20 s desde fin de respuesta, elegibilidad duradera y jobs diferidos. Retry-After restringe tiempo y no autoriza reenvío; máximo una operación bajo lock físico.
- ScientificClient definitivo y candidato gemini-3.5-flash-lite intactos: Interactions v1, low, thinking_summaries=none, store=false, background=false. Sin prompts/schemas nuevos ni fallback.
- Estimación local explícita ceil(bytes JSON/3), límite firmado separado; contexto File Search y total previo desconocidos. No garantiza TPM ni añade conteo remoto. Consumo informado y procedencia se conservan separadamente.
- Comprobación final de volumen: máximos históricos desglosados cinco 217451 bytes/P6 y siete 162462 bytes/P6, márgenes 157549 y 212538 bytes. El cliente definitivo anterior conserva solo totales: máximo individual posterior no acreditado; detalle y procedencia en el informe. Sin nuevos recorridos ni cambios de límites.
- Terminar el proceso local o cerrar HTTP no acredita cancelación remota; incertidumbre se conserva y no permite inferir limpieza segura.
- stop exige exclusión y retiro seguro de ocupación antes de habilitar solo limpieza; revoke global y expiración bloquean nuevas limpiezas. Recursos pendientes se conservan para autorización independiente, sin excepciones ni recuperador general.

## Evidencia y validación

- **Un único recorrido integral satisfactorio de cinco: 1/1, 25 aserciones**, 387754 ms. Preparación, A, quince unidades hasta P6, JSON/HTML/DOCX verificados, limpieza y B.
- Diario final del recorrido: **18 documentales + 15 científicas + 19 limpieza = 52**. Persistencia lógica científica 43236995 bytes, dentro de 64 MiB.
- Procedencia explícita provider_contract_http_fake, simulation_only=true, scientifically_approved=false. No acredita respuesta auténtica, cuotas, costes o calidad científica.
- Guardas/perfiles por impacto: **21/21, 95 aserciones**. PHPStan sin paralelismo: **0 errores**. Pint aplicado a PHP afectado.
- **23 casos nuevos distintos acreditados incrementalmente**, incluido el recorrido integral; los 22 de límites cubren firma, C6, presupuestos, expiración, pacing, incertidumbre, revocación, limpieza, cola/recibos, entrada y esquema. Repeticiones dirigidas resuelven fallos de fixture; detalle exacto en el informe.
- Regresión histórica: **30/30 documentales, 446 aserciones**, y **10/10 científicas, 62 aserciones**. No se repite el recorrido satisfactorio, validadores intactos ni suite general.
- Frontera final sin unidad bajo permiso firmado: **1/1, 11 aserciones**, sin HTTP. Recuperación nativa anterior vigente; sin repetir el recorrido completo.
- PHPStan final: **0 errores**; Pint, formato Markdown, enlaces y diff verificados al cierre. Sin defectos funcionales bloqueantes conocidos en el alcance fake.
- Evidencia privada ignorada: storage/app/private/integrated-trial-*.log y integrated-trial-validation/five-summary.json. Fallos intermedios y correcciones se explican en el documento del incremento.

## Operación y pendientes externos

- **Sin tráfico real, credenciales consultadas, permisos reales emitidos ni autoridades aprovisionadas.** Linux aprobado sigue false, pin vacío y flags reales cerrados.
- Nueva migración acotada para authorization_ref null histórico o SHA-256 firmado; aplicada solo por pruebas en stateoftheart_testing. Desarrollo y AWS sin migrar. Sin nuevas tablas, dependencias o extensiones.
- Nueva conexión científica requiere validación operativa posterior del daemon nativo. Sin cambios de infraestructura, AWS, systemd, workflows, permisos del sistema o despliegues.
- failure-db-lock, query-db-lock y http-timeout-descendants siguen pendientes en la rama AWS; deberá acreditarse también scientific_trial y sus tiempos efectivos. No se investigan ni resuelven aquí.
- La vigencia de 15000 s corresponde exclusivamente al ensayo controlado; no es tiempo esperado de procesamiento ni política definitiva de uso habitual.
- Antes del ensayo auténtico: conformidad Linux, situación del proyecto/cuotas/costes Google, presupuesto económico, corpus exacto y autorización específica independiente; luego aprovisionamiento offline protegido y custodia A/B.
- Corpus privado aprobado de cinco PDF intacto; expectativas científicas privadas fuera de las peticiones. No se ejecuta ensayo de siete/cincuenta.
- Cierre aprobado con revisión de diff, exclusión de artefactos privados y commit local autorizado; sin push ni nuevo incremento funcional.

## Referencias

[Contrato documental y Linux](F2_3.md), [integración P1–P6](INTEGRACION_CIENTIFICA_2.md), [productos](DOCX_REPORTES_MVP.md), [bibliografía](BIBLIOGRAFIA_MINIMA_MVP.md), [UI existente](UI_UX_INTERFAZ_CIENTIFICA_MVP.md).
