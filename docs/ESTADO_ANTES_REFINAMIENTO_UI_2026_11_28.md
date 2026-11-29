# Estado operativo de Stateoftheart

Actualizado: 28 de noviembre de 2026. [Fotografía anterior](ESTADO_ANTES_UI_MVP_2026_11_28.md).

## Incremento entregado para revisión

- Base Git: `e95d3921c112a93acb7618f2d5df281ec3941b6c`; mejora acotada UI/UX e interfaz científica del MVP autorizadas por el responsable.
- Identidad Stateoftheart y español en autenticación, navegación y configuración. Inicio redirige según sesión; eliminada la landing predeterminada.
- Se conservan íntegros apariencia clara/oscura/sistema, tokens y persistencia existentes. No hay un segundo sistema de temas.
- Panel con proyectos/documentos/análisis privados y actividad reciente. Listado y creación contextualizados. Detalle con acciones arriba, resumen, tema, análisis y composición responsiva carga/documentos.
- Cola visual retira únicamente PDF con confirmación correlacionada válida. Conserva errores, pendientes e inciertos; resumen de confirmados y reintentos sin reenviar éxitos.
- Contraseña uniforme: mínimo 8, mayúscula, minúscula y número; sin símbolo obligatorio. Ayuda y contratos frontend coherentes.
- Documento del incremento, comandos, evidencia y revisión manual: [UI/UX e interfaz científica MVP](UI_UX_INTERFAZ_CIENTIFICA_MVP.md).

## Interfaz científica

- Rutas autenticadas y binding anidado para inicio, progreso, resultados y descargas. Políticas por propietario conservadas; ninguna ruta pública de productos.
- Reutiliza CreateAnalysisRun, RequestFileSearchPreparation, RequestScientificProcessing, ScientificResults, ScientificProductData y ScientificProducts; sin máquina de estados paralela ni cambios P1–P6.
- Selección explícita de al menos cinco PDF elegibles y tema; borradores con 0–4 PDF siguen permitidos. Idempotencia mediante el contrato existente, con clave conservada en reintentos del formulario.
- Seguimiento de estados persistidos y unidades confirmadas, sin tiempos inventados; recuperación manual y polling para admisiones activas.
- P4 por bloques; extracción, hallazgos, brechas, selección, utilización, afirmaciones y referencias desplegables. Parciales y finales diferenciados de aprobación científica.
- Descargas HTML/JSON parciales o finales; DOCX solo con P4 técnicamente válido. Integridad, manifiesto privado y lectura offline existentes.
- **Gemini real permanece deshabilitado.** El inicio operativo en desarrollo/producción no está disponible; se muestra la restricción y se rechaza también en backend. Simulación científica exclusivamente testing con guardas y HTTP fake.

## Validación y evidencia

- PHP: 155 casos aprobados y 1127 aserciones en tres selecciones secuenciales; frontend 49/49. TypeScript, lint type-aware/deny-warnings, build y PHPStan aprobados. Pint, Markdown y diff revisados al cierre; detalle en el documento del incremento.
- Evidencia privada ignorada en `storage/app/private/ui-mvp-validation/`: logs y siete capturas de componentes con props sintéticas (login, proyecto y resultados en ambos temas, más proyecto móvil). No son pruebas reales del proveedor.
- Chrome existente, sin instalar herramientas. Viewport móvil 390 px sin desbordamiento horizontal. Los tres bloqueos Linux conocidos permanecen fuera de alcance.
- Incidencias de generación/formato, manifest antiguo y fixtures investigadas y corregidas; agotamiento de memoria resuelto reduciendo workers. Se recuperó el servicio PostgreSQL local existente tras el cierre; no se relajaron guardas ni se migró desarrollo.

## Despliegue y pendientes

- Sin staging, commit, push ni despliegue. Incremento pendiente de revisión del responsable; no comenzar otro incremento.
- Este incremento no añade dependencias, tablas, migraciones, workers, variables de entorno, permisos reales ni infraestructura. Publicar código y generar frontend mediante el procedimiento vigente cuando se autorice.
- Sigue pendiente aplicar la migración bibliográfica anterior en destinos donde aún falte. Se conservan snapshots y compatibilidad de productos v1/v2; sin backfill ni conversión automática.
- Inicio real y pruebas reales del proveedor requieren autorización e incremento operativo propios. Windows/HTTP fake no acreditan operación Linux ni validez científica.
- Evaluación experimental y científica externa; sin módulos experimentales ni ampliación de bibliografía.

## Garantías e histórico

- Plataforma de investigación de curso. Síntesis comparativa por ejes y trazabilidad; no tesis ni resúmenes obligatorios por artículo.
- Bibliografía manual opcional en cinco campos, snapshot inmutable y catálogo no verificado; [bibliografía mínima definitiva](BIBLIOGRAFIA_MINIMA_MVP.md).
- ScientificResults conserva autoridad sobre P1–P6. P5/P6 no reescriben etapas anteriores; generación/lectura no repiten ciencia ni HTTP.
- [Estado previo a UI](ESTADO_ANTES_UI_MVP_2026_11_28.md), [estado previo a bibliografía](ESTADO_ANTES_BIBLIOGRAFIA_2026_11_28.md), [productos DOCX/reportes](DOCX_REPORTES_MVP.md).
- [Integración 2](INTEGRACION_CIENTIFICA_2.md), [integración 1](INTEGRACION_CIENTIFICA_1.md), [P1–P6](F2_5.md), [despliegue frontend](DESPLIEGUE_FRONTEND_AWS.md).
