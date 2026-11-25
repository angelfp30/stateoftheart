---
name: stateoftheart-workflow
description: Ejecutar y cerrar incrementos de Stateoftheart con inspección focalizada, validación por impacto y evidencia para revisión.
---

# Flujo de incrementos de Stateoftheart

Aplica las reglas permanentes de [AGENTS.md](../../../AGENTS.md). Esta skill organiza el trabajo; no concede permisos adicionales.

## Cargar contexto según la tarea

- Confirma objetivo, autorización vigente, HEAD y cambios locales sin sobrescribir trabajo ajeno.
- Si necesitas situar el incremento, consulta [ESTADO_ACTUAL.md](../../../docs/ESTADO_ACTUAL.md). Abre desde allí únicamente la sección histórica necesaria; evita releer información disponible y vigente en la sesión.
- Usa `rg` para ubicar símbolos, contratos y pruebas afectados. Inspecciona implementaciones y dependencias relevantes antes de editar. Consulta CONTEXTO_MAESTRO solo por decisiones funcionales implicadas.
- En tareas grandes, comunica un plan breve y archivos previstos. Señala discrepancias o bloqueos antes de ampliar el diseño; resuelve decisiones reversibles dentro del alcance.

## Implementar y comprobar

- Realiza el cambio mínimo que cumpla el objetivo y preserve contratos. No conviertas hallazgos ajenos en refactorizaciones o auditorías adicionales.
- Selecciona validación por impacto: documentación → formato Markdown con el formateador existente, enlaces, coherencia y diff; PHP → pruebas pertinentes, Pint y PHPStan según alcance; persistencia/colas/transporte → regresiones de invariantes, recuperación y perfiles afectados. Respeta comprobaciones expresamente solicitadas.
- Si modificas Markdown, ejecuta `vp fmt <archivos.md> --write` solo sobre los archivos afectados y después `vp fmt <archivos.md> --check` usando la instalación local del proyecto. Verifica que el formato conserve contenido y evidencias; no uses `npm run check` para esta comprobación aislada, porque también ejecuta pruebas frontend.
- Reutiliza resultados si corresponden al código, configuración y entorno vigentes y cubren el comportamiento afectado. Repite o amplía cuando un cambio, fallo o incertidumbre lo justifique; explica la selección sin imponer cuotas artificiales.
- Investiga íntegramente los fallos relevantes. Distingue defectos, problemas del entorno y ejecuciones invalidadas; declara limitaciones. Ejecuta secuencialmente suites que reconstruyen la misma BD.
- Agrupa lecturas independientes y resume salidas largas conservando diagnósticos útiles y evidencia completa cuando corresponda. Evita herramientas, relecturas y delegaciones sin beneficio concreto.

## Evidencia y cierre

- Guarda resultados completos y artefactos saneados en almacenamiento privado ignorado por Git cuando corresponda; informa ubicación, comando/selección, resultado y limitaciones. No copies datos sensibles al reporte ni presentes simulaciones como evidencia operativa real.
- Actualiza ESTADO_ACTUAL como fotografía breve (objetivo: no superar 150 líneas), reemplazando el estado anterior y enlazando el histórico. Conserva evidencias históricas; añade al documento del incremento solo resultados y decisiones que correspondan al encargo.
- Revisa el diff y ejecuta `git diff --check`. Para instrucciones, comprueba también enlaces y frontmatter de la skill; no ejecutes suites funcionales ajenas al cambio.
- Reporta brevemente cambios/archivos, comprobaciones/resultados, pendientes y `git status`; entrega para revisión cuando corresponda. Si se autoriza staging/commit, verifica lista exacta y exclusión de artefactos privados, ejecuta `git diff --cached --check` y reporta hash/mensaje/estado. Push y siguiente incremento requieren su propia autorización.
