# Estado operativo de Stateoftheart

Actualizado: 26 de noviembre de 2026. [Fotografía anterior](ESTADO_ANTES_INTEGRACION_1_2026_11_26.md).

## Punto de partida

- P6 publicado y CI funcional aprobado según confirmación manual del responsable; no se repiten consultas remotas.
- HEAD inicial: `3fd815dd4cb46acdcdbfe6cfcc68ab447c19d6ea`, árbol limpio.
- AWS funciona con despliegue manual; automatización aplazada. Sin cambios de infraestructura o CI/CD.
- Incremento 1 aprobado por el responsable: persistencia/admisión/F2.4–P4 simulado. Autorizados staging y commit local exclusivamente de sus 30 archivos; sin push ni inicio de otro incremento.
- Metodología vigente: cinco áreas, 25 corpus de siete artículos, 175 artículos. Siete no es una restricción funcional: mínimo cinco y máximo 50 por proyecto, con selecciones variables. Corpus sintético aprobado de cinco intacto.

## Incremento 1 de integración

- Dos tablas nuevas y una migración aditiva: `run_scientific_processing` y `run_stages`. AnalysisRun conserva la identidad y snapshots v2 históricos.
- Admisión interna `RequestScientificProcessing`, job `AdvanceScientificProcessing` sobre database, lector privado y `scientific:recover-dispatches`. Sin rutas, interfaz ni worker adicional.
- Cada unidad consume antecedentes persistidos; no reconstruye por HTTP las fases confirmadas. Prompts/esquemas/modelo archivados, bloques P4 estables y resultados privados recuperables.
- Ready sigue siendo técnico. Solo una continuación admitida puede pasar a running tras verificar C6, selección, originales, propietario y ausencia de conflictos.
- P4 correcto deja `awaiting_p5_p6` y AnalysisRun `interrupted/integration_pending`; no se permite completed. P5/P6 integrados quedan para el segundo incremento.
- Transacciones breves, sin locks de filas durante HTTP. Exclusión física del proveedor, lease y generación impiden publicaciones obsoletas. Lease caducado no acredita terminación; envíos sin respuesta duradera quedan inciertos y sin reenvío automático.
- Cancelación, revocación, recuperación y limpieza coordinadas; originales y resultados conservados. Lectura histórica autorizada independiente de la disponibilidad posterior del store.
- Presupuestos científicos separados de preparación: 2 MiB por petición/respuesta, 16 MiB de entradas, 64 MiB de persistencia lógica y 3600 s desde inicio, sin reiniciarlos al recuperar. Sin truncamiento silencioso.
- Recorrido hasta P4: 13 llamadas para cinco y 17 para siete; flujo completo futuro: 15/19. Máximo 50: 105 llamadas futuras, capacidad integral aún no acreditada.
- Contratos, decisiones, restricciones y despliegue: [incremento 1](INTEGRACION_CIENTIFICA_1.md).

## Validación

- 31 casos integrados verificados: última pasada conjunta 30/31, único fallo de expectativas Unicode corregido y aprobado en repetición focalizada 1/1 (19 aserciones); se reutilizan los otros 30 resultados vigentes. Pasada portátil anterior 28/28 (130). No se suman repeticiones.
- Regresiones individuales/guardas 52/52 (837 aserciones); coordinación/estados y continuidad P6 46/46 (757). Pint, PHPStan completo, Markdown, UTF-8, enlaces, histórico y diff aprobados.
- Medición hasta P4: cinco del corpus aprobado, 13 llamadas, 283248 bytes de peticiones y 834464 de persistencia lógica; siete técnicos, 17 llamadas, 179560 y 535536 bytes. No son consumo real de tokens, costo o disco total.
- Para 50, el fake documental requiere al menos 153 peticiones frente al techo conservado de 86; además rigen límites de proyección, almacenamiento y plazo. Capacidad integral no acreditada, limitación aceptada por el responsable; presupuestos provisionales, sin ampliarlos ni investigar ahora esa capacidad y sin truncar evidencia.
- Testing/PostgreSQL stateoftheart_testing, HTTP fake y bloqueo de solicitudes inesperadas. Suites de reconstrucción de BD secuenciales.
- Evidencia privada ignorada en `storage/app/private/scientific-integration/`.
- `processing_enabled=false`, transportes Gemini/File Search reales cerrados y contexto integrado exclusivamente testing. Sin lectura de credenciales reales.
- Permanecen revisión semántica/científica, conformidad del proveedor y pendientes operativos Linux; no investigados ni acreditados por esta simulación.

## Impacto en despliegue

- Dependencias: ninguna nueva.
- Migraciones: una aditiva con dos tablas; aplicada solo por las suites en testing. Desarrollo/AWS sin migraciones ejecutadas.
- Cola: job nuevo sobre database; ningún worker, conexión, scheduler o servicio adicional. Recuperador testing sin HTTP.
- Variables: ninguna nueva de producción; corpus mediante EVIDENCE_CORPUS_PATH temporal y config de fixtures.
- Almacenamiento: PostgreSQL privado acotado por presupuesto lógico y evidencia privada ignorada; sin copias de PDF ni almacenamiento público nuevo.
- Sin DOCX, interfaces, fichas, infraestructura o CI/CD. Incremento 2 pendiente. Cierre aprobado mediante staging y commit local de los 30 archivos del incremento, excluyendo corpus, evidencias privadas, logs, secretos y artefactos de testing. Se reutilizan las validaciones aprobadas; sin push.

## Histórico

- [P6 y estado anterior](ESTADO_ANTES_INTEGRACION_1_2026_11_26.md), [P1–P6 individuales](F2_5.md).
- [F2.4](F2_4.md), [F2.3](F2_3.md), [F2.2](F2_2.md).
- [Despliegue manual frontend](DESPLIEGUE_FRONTEND_AWS.md).
