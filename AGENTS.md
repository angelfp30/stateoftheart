# Instrucciones permanentes para agentes

## Contexto y decisiones

- Plataforma de investigación de curso (no tesis): PDF, síntesis científica breve por ejes comparativos, reportes y trazabilidad.
- Usa [docs/ESTADO_ACTUAL.md](docs/ESTADO_ACTUAL.md) para ubicar el incremento cuando sea necesario. La fuente funcional es [CONTEXTO_MAESTRO.md](CONTEXTO_MAESTRO.md); consulta solo secciones pertinentes. Las decisiones explícitas más recientes del responsable y del incremento prevalecen sobre propuestas históricas obsoletas. Explica discrepancias relevantes antes de cambiar comportamiento.
- Procedimiento reutilizable: [stateoftheart-workflow](.agents/skills/stateoftheart-workflow/SKILL.md), cuando corresponda; no cargues todos los documentos por defecto.

## Arquitectura y convenciones

- Una aplicación Laravel + Vue 3 + Inertia.js + PostgreSQL; Gemini API/File Search como RAG administrado.
- Desarrollo: Windows, Laragon, Nginx y HTTP simulado. Producción objetivo: EC2 Ubuntu LTS, Nginx/PHP-FPM, PHP CLI con PCNTL/POSIX, cola database, worker nativo Laravel, futura supervisión systemd y almacenamiento privado local persistente.
- Sin runners propios ni Windows Job Objects. No cambiar stack, introducir microservicios, backend Python, vector DB propio, pagos, roles colaborativos o dashboards adicionales sin aprobación.
- Respeta patrones y versiones existentes; cambios mínimos, sin actualizar framework ni añadir dependencias innecesarias.
- Borradores con 0–4 PDF permitidos; mínimo cinco solo al iniciar análisis.
- Mantén separados P1 extracción, P2 hallazgos, P3 selección, P4 redacción, P5 utilización y P6 afirmaciones. P3 precede a P4; P5/P6 no alteran retrospectivamente P1–P4.
- DOCX con síntesis comparativa por ejes; no exigir dos párrafos por artículo ni resúmenes individuales. No implementar Fichas 1/2, paneles de expertos, V de Aiken, alfa de Krippendorff, discrepancias ni métricas externas: la evaluación experimental ocurre fuera de la plataforma.
- Orden: F0 entorno/auth; F1 proyectos/PDF; F2 Gemini/File Search/extracción; F3 comparación/selección/síntesis/DOCX; F4 trazabilidad (fin funcional); F5 estabilización sin módulos experimentales. Trabaja solo en la fase autorizada.

## Seguridad y validación

- Almacenamiento privado y autorización por propietario en todas las acciones. No leer credenciales reales salvo autorización específica ni exponer claves, tokens o datos privados en frontend, repositorio, logs o evidencias.
- Pruebas de BD exclusivamente en PostgreSQL `stateoftheart_testing`, con `APP_ENV=testing` y guardas existentes. No ejecutar migraciones, resets ni limpieza contra desarrollo/producción; no solapar suites que reconstruyen la misma BD.
- Pruebas con HTTP simulado y bloqueo de peticiones inesperadas. Mantener transporte real deshabilitado; no llamar a Gemini, emitir permisos reales ni crear ejecuciones reales sin autorización independiente y requisitos operativos satisfechos. Autoridades ficticias nunca habilitan transporte real.
- No debilitar autenticidad, aislamiento, revocación, plazos, presupuestos, leases, barreras duraderas ni evidencia de resultados inciertos. Perfiles y valores aprobados se consultan en el incremento pertinente.
- Valida esquema, IDs y procedencia de respuestas. Una cita no certifica verdad científica; modelo/API, páginas y salidas estructuradas requieren verificación técnica. HTTP fake y pruebas Windows no acreditan funcionamiento real del proveedor ni terminación del worker en Linux.
- Conserva permisos, claves privadas, cortes y reportes privados fuera del versionado; publica solo evidencia resumida y saneada.

## Alcance, revisión y entrega

- Las funcionalidades científicas pueden avanzar en incrementos autorizados mediante simulación mientras siga pendiente Linux, siempre que no exista una dependencia técnica imprescindible. Mantén cerrado el transporte real y respeta las dependencias entre etapas.
- Una tarea/incremento a la vez. Para tareas grandes, inspección focalizada y plan breve; sin refactorizaciones, auditorías ni cambios de infraestructura fuera del alcance.
- Solicita aprobación antes de acciones destructivas, cambios amplios no autorizados o cambios de arquitectura; la autorización ya otorgada para la tarea no se pide de nuevo. Pregunta solo por información esencial no inferible; documenta supuestos prudentes y reversibles.
- Valida según impacto, investiga íntegramente fallos relevantes y declara bloqueos. Reutiliza resultados vigentes; no fijes límites de pruebas/herramientas que oculten defectos. No delegues sin necesidad concreta y autorización aplicable.
- Cierra con cambios/archivos, comprobaciones y resultados, limitaciones/pendientes y estado de Git. Actualiza el resumen operativo; conserva el histórico y añade evidencia al documento del incremento cuando corresponda.
- No hacer staging, commit ni push sin autorización explícita para cada acción; autorizar commit local no autoriza push. Entrega para revisión y espera aprobación antes de comenzar otro incremento.
