# Estado operativo de Stateoftheart

Actualizado: 28 de noviembre de 2026. [Fotografía anterior al refinamiento](ESTADO_ANTES_REFINAMIENTO_UI_2026_11_28.md).

## Incremento aprobado y confirmado localmente

- Base Git: e95d3921c112a93acb7618f2d5df281ec3941b6c. UI/UX e interfaz científica MVP implementadas; refinamiento focalizado solicitado tras revisión, sin otro rediseño.
- Nombre visible **State of the Art**; identificadores técnicos y SVG existentes conservados. Navegación Inicio, Proyectos. Autenticación y configuración en español; inicio redirige según sesión, sin landing predeterminada.
- Claro, oscuro y sistema con persistencia y mecanismo originales. Azul discreto mediante primary/ring; barra de progreso con tokens de ambos temas. Sin segundo sistema de temas.
- Inicio conserva resumen privado de proyectos, documentos y ejecuciones, con accesos y actividad. Listado y creación contextualizados. Microajuste final: resumen en una columna por debajo de 360 px, dos desde 360 px y tres desde 640 px; diez comprobaciones visuales claro/oscuro sin overflow.
- Detalle compacto con acciones arriba y pestañas **Resumen, Documentos y Análisis**. Paneles siempre montados mediante v-show: conservan archivos, carga activa, errores/pendientes/inciertos, metadatos sin guardar, corpus y clave de idempotencia al cambiar pestaña.
- Navegación accesible con roles/relaciones aria, foco y teclas izquierda/derecha/Home/End. Eliminar proyecto/documento menos prominente; confirmaciones, restricciones y permisos íntegros.
- Cola retira solo confirmaciones correlacionadas válidas y conserva los demás archivos. Recargar o abandonar la página sigue descartando File y entradas locales sin guardar; cambiar pestaña no lo hace.
- Contraseña: mínimo 8, mayúscula, minúscula y número; sin símbolo obligatorio. No modificada en el refinamiento.
- **PDF: 10 MiB efectivos por archivo**, 50 archivos, 250 MiB por proyecto. Los 25 MiB de capturas anteriores eran una prop sintética; no se cambió ningún límite real. Nuevas capturas usan configuración efectiva.
- [Documento del incremento y refinamiento](UI_UX_INTERFAZ_CIENTIFICA_MVP.md): archivos, comandos, garantías, evidencia y revisión manual.

## Interfaz científica

- Inicio, progreso, resultados y descargas autenticados, binding anidado y permisos por propietario. Sin rutas nuevas para pestañas.
- Reutiliza CreateAnalysisRun, RequestFileSearchPreparation, RequestScientificProcessing, AnalysisPresentation, ScientificResults, ScientificProductData y ScientificProducts; sin máquina de estados paralela ni cambios P1–P6.
- Admisión exige tema y cinco PDF elegibles; borradores con 0–4 PDF permitidos. Idempotencia y recuperación mediante los contratos existentes.
- Progreso de estados persistidos/unidades confirmadas, sin tiempos inventados. Polling, recarga y consulta manual solo leen: no generan productos, no despachan ciencia ni HTTP.
- Descarga autorizada genera el paquete con los servicios existentes solo si falta una generación para la fuente verificada. Misma fuente reutiliza manifiesto y verifica integridad; una fuente modificada puede generar otro paquete en la siguiente descarga. HTML/JSON parciales; DOCX solo con P4 técnicamente válido.
- Resultados con títulos orientados al investigador; P1–P6 secundarios, tablas compactas, fragmentos y referencias desplegables. Conserva avisos, diagnósticos, incertidumbres y revisión pendiente; conformidad técnica no acredita validez científica.
- **Gemini real permanece deshabilitado**. Inicio operativo no disponible en desarrollo/producción. Simulación exclusivamente testing con guardas y HTTP fake; sin permisos ni ejecuciones reales.

## Validación y evidencia

- CI comunicado por el responsable tras el commit 94981a4: 1667 aprobadas, una fallida y una omitida, 19128 aserciones. Fallo aislado: ExampleTest aún esperaba 200 en home. Se elimina por redundancia con DashboardTest, que verifica ambas redirecciones vigentes; comprobación local focalizada: 3/3 y 22 aserciones. Sin cambios productivos. WARN de BibliographyLegacyTest por baseline privado v1 ausente: limitación aceptada, sin modificaciones.

- Base anterior reutilizada: 155 casos PHP / 1127 aserciones; no se repitieron. Refinamiento: una nueva regresión PHP, **1/1 y 37 aserciones**, sobre GET de estado y reutilización de generaciones.
- Frontend afectado: **53/53**, incluidos cambio de pestaña durante carga, pendientes/inciertos, metadatos sin guardar, corpus/UUID, accesibilidad, parciales y referencias. TypeScript, lint type-aware/deny-warnings y build aprobados.
- PHPStan del proveedor afectado: cero errores; Pint de proveedor y prueba focalizada aprobado. Formato frontend/Markdown, enlaces y git diff --check aprobados; comandos y alcance documentados en el informe.
- Evidencia base: storage/app/private/ui-mvp-validation/. Evidencia refinada: storage/app/private/ui-refinement-validation/. 18 capturas refinadas (ambos temas y dos móviles), con frontend real/props sintéticas y Chrome existente; conserva File, metadatos y corpus al alternar pestañas. Sin desbordamiento móvil ni excepciones JS. No acredita operación real del proveedor ni Linux.
- Los tres bloqueos Linux conocidos siguen fuera de alcance. Evaluación científica y experimental externa.

## Despliegue y pendientes

- Responsable aprobó definitivamente el incremento completo y autorizó staging y commit local. Cierre local documentado en el informe; sin push ni despliegue. No comenzar otro incremento sin autorización.
- Sin dependencias, tablas, migraciones, workers, variables, infraestructura ni cambios a bibliografía/productos. Publicar código y generar frontend por el procedimiento vigente cuando se autorice.
- Sigue pendiente aplicar la migración bibliográfica anterior donde aún falte; sin backfill ni conversión automática. Inicio y proveedor reales requieren autorización operativa independiente.
- [Estado previo a UI](ESTADO_ANTES_UI_MVP_2026_11_28.md), [bibliografía mínima](BIBLIOGRAFIA_MINIMA_MVP.md), [productos](DOCX_REPORTES_MVP.md), [integración científica](INTEGRACION_CIENTIFICA_2.md) y [despliegue frontend](DESPLIEGUE_FRONTEND_AWS.md).
