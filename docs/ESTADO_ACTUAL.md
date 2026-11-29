# Estado operativo de Stateoftheart

Actualizado: 29 de noviembre de 2026. [Estado anterior al cliente científico](ESTADO_ANTES_CLIENTE_GEMINI_2026_11_28.md).

## Base aprobada

- HEAD base del incremento: 4221d8ea921d043cfebe4364a9a339a303cd98e6, rama main. Árbol inicialmente limpio.
- MVP funcional, interfaz científica, bibliografía mínima y refinamiento UI/UX aprobados por el responsable.
- El responsable confirma CI exitoso después de corregir ExampleTest. Es evidencia comunicada del incremento anterior, no del cliente nuevo.
- Se mantienen síntesis comparativa por ejes, separación P1–P6, snapshots bibliográficos y productos privados.

## Incremento 1 aprobado, cierre focalizado satisfactorio

- [Cliente científico Gemini](CLIENTE_CIENTIFICO_GEMINI_1.md): perfil proveedor v2, cliente Interactions v1, envolturas, consumo, recibos, procedencia y compatibilidad de lectores/productos.
- Candidato: gemini-3.5-flash-lite; low, thinking_summaries=none, store=false, background=false. Modelo/configuración archivados; sin fallback, selector UI ni reparto entre modelos.
- Cuotas gratuitas comunicadas para el proyecto: Flash-Lite 15 RPM / 250000 TPM / 500 RPD; Hydrogen 5 / 250000 / 20. No son constantes universales ni autorización. Hydrogen queda como alternativa futura.
- Reutiliza coordinadores, servicios, prompts, schemas, validadores y productos existentes; no añade otra ciencia o máquina de estados.
- Perfil histórico intacto. Las pruebas del cliente nuevo son provider_contract_http_fake y simulation_only=true; no representan respuestas auténticas.
- Perfil real representable, pero scientific_authorization_required lo bloquea antes de leer credenciales. Autoridad científica, entrada real y transición C6 → ciencia pertenecen al incremento 2.
- Respuestas y recibos privados conservados antes de publicación; un recibo tardío no reabre unidades ni permite publicación obsoleta o HTTP adicional.
- Cinco: 15 llamadas / 124928 tokens generados reservados; siete: 19 / 145408. Petición/respuesta 2 MiB, entradas 16 MiB, persistencia lógica 64 MiB; reservas de recibos incluidas.
- Configuración temporal propuesta: conexión 10, HTTP 120, job 150, lease 180, retry_after 210 y plazo 3600 segundos. Validación del orden y archivo por ejecución; sin cambio global de colas o tiempos documentales.
- Procedencia y aviso de productos correctos; mínima corrección de la advertencia existente en pantalla, sin funcionalidad UI nueva.

## Validación

- Cliente/perfil/atribución: **87/87, 293 aserciones**.
- Integración principal: **14/14, 136 aserciones**; cortes/cola: **4/4, 48**, con un recorrido repetido. **19 casos nuevos distintos**, incluido el cierre de siete acreditados incrementalmente.
- Job nativo: **1/1, 4 aserciones**; 60 s histórico y 150 s solo con perfil proveedor validado.
- Verificación final del cliente y recibos con metadatos completos: **6/6, 91 aserciones**, repetición dirigida.
- Regresión histórica por impacto: **30/30, 517 aserciones**; incluye productos de cinco/siete, recuperación y bibliografía.
- PHPStan: cero errores. Pint aprobado. Frontend afectado: **7/7**; TypeScript y lint focalizado aprobados.
- Cinco técnicos: 43233988 bytes contabilizados = 1045168 canónicos + 42188820 de reservas preventivas. No equivalen a ocupación física.
- Cierre de siete hasta P6 y productos: **1/1, 35 aserciones**; 19 llamadas, 145408 tokens reservados, 54793736 bytes contabilizados = 1354564 canónicos + 53439172 reservados. Margen: 12315128 bytes; techo intacto de 64 MiB.
- Recibos efectivos de siete: 163950 bytes lógicos / 295076 cifrados, ya cubiertos por reserva; cero tardíos en ese recorrido. Sin doble cargo accidental. Capacidad con artículos reales, consumo y costo auténticos pendientes.
- Logs privados: storage/app/private/scientific-client-*. Medición y resumen: storage/app/private/scientific-client-validation/.
- Markdown/Vue, enlaces y diff comprobados al cierre. Sin suite general ni evidencia real/Linux nueva.

## Operación y pendientes

- **Sin tráfico real, credenciales consultadas, permisos emitidos ni autoridades aprovisionadas.**
- Nueva migración acotada de rsp_valid, aplicada solo en stateoftheart_testing por pruebas. Sin backfill, conversión histórica ni rollback destructivo. Desarrollo/AWS sin migrar.
- Sin dependencias, extensiones, tablas, infraestructura, workflows o despliegues nuevos.
- Las conexiones documentales conservan su perfil. El incremento 2 debe resolver la conexión científica acotada con retry_after compatible; la documental firmada actual usa 120 s.
- Pendientes de aprobación definitiva: cuotas/costo, tokens de entrada, presupuesto compartido, vigencia y margen de limpieza. 71 documentales / 15 científicas / 40 limpieza es solo hipótesis.
- Primer ensayo integrado previsto con el corpus aprobado de cinco PDF; expectativas privadas solo para contraste posterior.
- Linux obligatorio antes de tráfico: failure-db-lock, query-db-lock y http-timeout-descendants siguen pendientes en la rama AWS. No investigados ni resueltos aquí.
- Windows/HTTP fake no acreditan proveedor, calidad científica o terminación Linux.
- Dirección funcional/técnica aprobada; cierre focalizado satisfactorio y commit local autorizado. Sin push. Incremento 2 requiere autorización nueva.

## Referencias vigentes

[Integración P1–P6](INTEGRACION_CIENTIFICA_2.md), [productos](DOCX_REPORTES_MVP.md), [bibliografía](BIBLIOGRAFIA_MINIMA_MVP.md), [UI/UX](UI_UX_INTERFAZ_CIENTIFICA_MVP.md), [contrato documental y Linux](F2_3.md).
