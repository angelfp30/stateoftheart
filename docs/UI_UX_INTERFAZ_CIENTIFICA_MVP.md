# UI/UX e interfaz científica del MVP

Incremento autorizado el 28 de noviembre de 2026. Base Git: `e95d3921c112a93acb7618f2d5df281ec3941b6c`. Entrega para revisión, sin staging, commit, push ni despliegue.

## Alcance y decisiones

- Mejora sobre Laravel + Vue + Inertia existentes, sin dependencias, tablas, variables de entorno ni infraestructura nuevas. No modifica algoritmos P1–P6, productos científicos ni bibliografía.
- Prevalece la precisión sobre temas: se mantienen claro, oscuro y sistema, persistencia en localStorage/cookie y mecanismo existente. Componentes nuevos usan tokens de la aplicación; paleta neutra y estados semánticos.
- El coordinador científico actual es exclusivo de testing con HTTP fake. La interfaz no convierte esa capacidad en disponibilidad operativa en desarrollo o producción. Gemini real sigue cerrado; no hay simulador accesible desde la interfaz ni permisos remotos nuevos.
- No se investigan los tres bloqueos Linux. Las pruebas Windows y las capturas sintéticas no acreditan al proveedor real, Linux ni validez científica.

## Pantallas y componentes

- Inicio: `GET /` redirige a login o al panel según sesión. Se elimina `Welcome.vue`.
- Autenticación: identidad Stateoftheart / Plataforma IAG Estado del Arte, formularios centrados y textos españoles. Traducciones locales de validación, acceso, recuperación y notificaciones. Se conservan verificación, claves de acceso y segundo factor existentes.
- Navegación: Proyectos e Inicio; sin Repository/Documentation. Menú de usuario con Configuración y Cerrar sesión. Marca SVG y favicon propios, sin recursos gráficos nuevos externos.
- Panel: contadores privados de proyectos, PDF y ejecuciones; cinco proyectos actualizados y cinco análisis recientes, aislados por propietario. Sin gráficas decorativas.
- Configuración: Perfil, Seguridad y Apariencia; conserva capacidades y preferencias. Política uniforme en registro, recuperación y cambio de contraseña: mínimo 8, mayúscula, minúscula y número; no exige símbolo.
- Proyectos: lista compacta con título, estado, documentos y fecha. Crear contextualiza proyecto → PDF → análisis/revisión y permite borradores sin tema o documentos.
- Detalle: acciones arriba, resumen en cuatro columnas responsivas, tema agrupado, análisis/historial, carga y documentos en dos columnas cuando hay espacio. En móvil se apilan. Metadatos opcionales integrados en cada PDF, con campos temáticos y acciones de descargar/eliminar conservadas.
- `ProjectAnalysis.vue`: selección explícita de corpus elegible, mínimo cinco y tema requerido. Estado y disponibilidad proceden del backend. La clave UUID pertenece al formulario y se conserva en reintentos tras respuesta incierta. Cambiar de proyecto reinicia el componente; retirar PDF actualiza la selección.
- `analyses/Show.vue`: preparación, procesamiento y unidades confirmadas; detalle de etapas, consulta manual y polling cada 10 segundos para admisiones activas. No estima tiempos. Conserva el último estado si falla la conexión y permite recuperarlo.
- Resultados: P4 visible por bloques literales; P1, P2/hallazgos y brechas, P3, P5, P6 y referencias en secciones desplegables. `ScientificValue.vue` presenta estructura verificada con escape Vue. El paquete puede ser parcial. Conformidad técnica y aprobación científica se distinguen expresamente.

## Contratos reutilizados y rutas

- `AnalysisController` expone `CreateAnalysisRun`, `RequestFileSearchPreparation` y `RequestScientificProcessing`; mantiene snapshots, locks, guardas y coordinador originales.
- `AnalysisPresentation` solo proyecta estados persistidos de AnalysisRun, RunFileSearch, RunScientificProcessing y RunStage. No contiene transiciones ni porcentajes inventados.
- Resultados desde `ScientificProductData` y su lector `ScientificResults`; descargas desde `ScientificProducts::generate/read`, con manifiesto e integridad existentes, sin repetir ciencia ni HTTP.
- Rutas autenticadas: `POST projects/{project}/analyses`, `GET projects/{project}/analyses/{analysis}`, `POST .../{analysis}/start` y `GET .../{analysis}/download/{docx|html|json}`. Binding anidado y policies verifican proyecto y propietario. La relación `analyses` es un alias de `analysisRuns`, sin persistencia nueva.
- El inicio normal se rechaza antes de crear ejecuciones cuando el perfil no está disponible. En pruebas requiere las guardas de ScientificProfile, política configurada y temporización de cola válida; el servidor fija la configuración, sin aceptar permisos/modelos suministrados por el navegador.
- Solicitud duplicada con misma clave e insumos reutiliza la ejecución y admisión; otros insumos con esa clave fallan. Un corte entre snapshot y admisión no se presenta como ciencia completada: el estado persiste y el reintento conserva la clave.
- HTML/JSON pueden ser diagnósticos parciales. DOCX solo con P4 válido según contrato existente. Productos no verificables se rechazan, sin rutas públicas ni transporte registrado expuesto al frontend. Respuestas de descarga privadas, attachment y nosniff.

## Cola visual de subida

Se conserva el envío secuencial y el contrato de recibos correlacionados por intento, proyecto, documento y estado almacenado. Solo un recibo válido retira ese archivo de la cola y aumenta el contador de confirmados. El PDF aparece en la lista persistida. Errores, pendientes y resultados inciertos permanecen visibles; nunca se convierte transferencia al 100 % o un toast en éxito. Los callbacks tardíos no avanzan otra secuencia. La selección nueva reemplaza datos locales y reinicia el contador; salir o recargar no conserva los File del navegador.

## Validación y evidencia

Resultados aprobados, con PostgreSQL exclusivo de testing y HTTP fake/bloqueo de peticiones inesperadas. Suites de BD ejecutadas secuencialmente. Evidencia privada ignorada: `storage/app/private/ui-mvp-validation/`.

| Comprobación      | Comando / selección                                                                                                                           | Resultado                                                                    |
| ----------------- | --------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------- |
| PHP científico    | `php vendor/bin/pest tests/Concurrency/ScientificInterfaceTest.php --compact`                                                                 | 6/6, 119 aserciones                                                          |
| PHP afectado      | RegistrationTest, PasswordResetTest, SecurityTest, DashboardTest, ProjectCrudTest y DocumentUploadTest, mediante Pest                         | 125/125, 930 aserciones                                                      |
| PHP acceso/perfil | ProfileUpdateTest, AuthenticationTest, PasswordConfirmationTest, EmailVerificationTest, VerificationNotificationTest y TwoFactorChallengeTest | 24/24, 78 aserciones                                                         |
| Frontend          | `node --test tests/Frontend/*.test.mjs`                                                                                                       | 49/49, 0 fallos                                                              |
| TypeScript        | `npm run types:check`                                                                                                                         | Salida 0                                                                     |
| Lint              | `vp lint --type-aware --deny-warnings --threads 1`                                                                                            | Salida 0, sin errores ni avisos                                              |
| Build             | `npm run build`                                                                                                                               | Salida 0; aviso preexistente de fontaine opcional, sin instalar dependencias |
| PHPStan           | `php vendor/bin/phpstan analyse --no-progress --memory-limit=512M`                                                                            | 0 errores                                                                    |
| Pint              | Solo archivos PHP afectados, ver lista en diff                                                                                                | Salida 0 en comprobación final                                               |
| Markdown          | `vp fmt` sobre los tres documentos afectados, write y check                                                                                   | Comprobación final                                                           |
| Diff              | `git diff --check`                                                                                                                            | Comprobación final                                                           |

Total PHP: **155 casos, 1127 aserciones**, sin sumar repeticiones. Los comandos se detallan aquí y los logs conservan los resultados completos; las ejecuciones iniciales invalidadas no se contabilizan como aprobadas.

Las siete capturas `login-{light,dark}.png`, `project-{light,dark}.png`, `results-{light,dark}.png` y `project-mobile.png` se renderizaron con componentes reales Vue/Inertia, props sintéticas y Chrome ya instalado, sin HTTP al proveedor ni acceso a BD. Son evidencia visual estática, no una prueba de interacción en navegador ni de disponibilidad real. Se revisaron capturas de ambos temas. Viewport móvil 390 px: `innerWidth=390`, `scrollWidth=390`, sin elementos desbordados. HTML y scripts auxiliares también permanecen privados.

Incidencias investigadas: el cierre interrumpió herramientas; hubo errores iniciales de generación de identificadores/namespaces y codificación, corregidos antes de la entrega. Además se corrigieron expectativas antiguas de la cola (los confirmados ahora desaparecen), un fixture que intentaba una transición documental prohibida y una comprobación de producción que activaba CSRF al cambiar el entorno durante una petición. La primera lectura Inertia se invalidó por el manifest antiguo antes del build de la ruta nueva. Formateador y lint agotaron memoria con workers; se ejecutan con `--threads 1` y límites de concurrencia del proceso, sin modificar el proyecto. PostgreSQL local estaba detenido; se inició la instancia existente y se esperó su recuperación nativa. Las guardas nunca se relajaron.

## Revisión manual

1. Abrir `/` sin sesión: debe ir a login. Revisar registro y recuperación; probar una clave sin símbolo como `Clave123` y rechazos por requisitos faltantes.
2. Iniciar sesión y revisar Inicio, Proyectos y Configuración. Cambiar Apariencia entre claro, oscuro y sistema; recargar y comprobar persistencia.
3. Crear borrador sin PDF; revisar el contexto del flujo. Editar tema y añadir PDF. En una selección mixta, comprobar que desaparecen solo los confirmados y queda el resumen de cargas.
4. Revisar detalle en escritorio y móvil: acciones arriba, resumen, tema, análisis, carga y lista; abrir/cerrar metadatos opcionales. Conservar descargar y eliminar.
5. En desarrollo/producción, verificar que el inicio está deshabilitado con explicación. No intentar habilitar Gemini desde configuración o parámetros.
6. Con ejecuciones de pruebas previamente persistidas, abrir «Ver progreso y resultados», recuperar estado, consultar parciales y finales y descargar los formatos disponibles. No copiar muestras privadas a producción ni presentarlas como resultados reales.

## Despliegue y límites

Este incremento requiere publicar código y regenerar frontend mediante el procedimiento vigente. No añade migraciones, servicios o credenciales. Continúa pendiente la migración bibliográfica del incremento anterior si aún no se aplicó; no se ejecutó contra desarrollo ni producción. No hubo despliegue. El inicio real requiere un incremento operativo autorizado posterior; las guardas científicas actuales no lo permiten. La evaluación científica y experimental permanece externa.

## Refinamiento focalizado posterior a la revisión

Solicitado y realizado el 28 de noviembre de 2026 sobre la implementación anterior sin staging ni commit. Esta sección prevalece sobre la disposición y los textos descritos en la primera entrega; su evidencia histórica se conserva.

### Identidad, navegación y temas

Nombre visible **State of the Art** en marca, autenticación y títulos; identificadores técnicos conservados. Navegación en orden Inicio, Proyectos. Se conserva el SVG existente de la primera entrega. Acento azul discreto mediante los tokens primary/ring, con valores específicos para claro y oscuro; seguimiento con progress nativo y esos mismos tokens. Apariencia clara, oscura y sistema y su persistencia no se modifican.

Archivos: AppLogo.vue, AppSidebar.vue, AuthSimpleLayout.vue, app.ts, app.blade.php, AppServiceProvider.php y app.css. El único ajuste PHP de producción de este refinamiento es el nombre visible de aplicación; la política de contraseña anterior sigue vigente sin cambios.

### Proyecto y conservación del trabajo local

projects/Show.vue organiza el detalle en Resumen, Documentos y Análisis con encabezado compacto, estado y acciones arriba. Resumen agrupa tema, datos generales secundarios y accesos a las otras pestañas. Documentos contiene los componentes existentes de carga, cola, lista, metadatos y acciones. Análisis conserva admisión, selección, inicio e historial mediante ProjectAnalysis.vue.

Los tres paneles permanecen montados y se ocultan con v-show. Cambiar pestaña no crea formularios ni peticiones, no cancela cargas y no reinicia archivos, pendientes, inciertos, entradas bibliográficas, selección del corpus ni UUID de idempotencia. Las restricciones de ocupación entre acciones siguen vigentes aunque el panel esté oculto. Se mantienen los reinicios anteriores al cambiar de proyecto. Recargar o abandonar la página sigue descartando File y entradas locales sin guardar, como antes; no se promete persistencia del navegador en esos casos.

Navegación con tablist/tab/tabpanel, relaciones aria, un único tabulador activo y teclas izquierda/derecha/Home/End. Los accesos desde Resumen enfocan la pestaña destino. Paneles responsivos y foco visible. Las fechas pasan a información secundaria compacta. Eliminar proyecto/documento utiliza un disparador ghost; los diálogos, confirmación destructiva, autorizaciones y restricciones permanecen íntegros.

Archivos principales: projects/Show.vue y DocumentActions.vue. No hay nuevas rutas ni lógica de negocio para pestañas; DocumentUploadForm.vue, DocumentBibliographyForm.vue y ProjectAnalysis.vue se reutilizan sin modificar sus contratos en este refinamiento. La cola sigue retirando exclusivamente confirmaciones correlacionadas válidas y conserva errores, pendientes e inciertos.

### Resultados orientados al investigador

analyses/Show.vue y ScientificValue.vue presentan Estado del arte, Caracterización de artículos, Hallazgos comparativos, Brechas de investigación, Selección de hallazgos, Utilización de hallazgos, Trazabilidad de afirmaciones y Referencias documentales. P1–P6 pasan a información secundaria. Se muestran campos C01–C09 legibles, contenido aceptado y respaldo técnico por separado, tablas compactas, referencias documentales y fragmentos desplegables. No se convierte una propuesta sin respaldo en contenido aceptado. Los diagnósticos de extracción, incertidumbres, advertencias, cobertura y revisiones pendientes permanecen consultables.

Se conservan bloques literales de P4, estados parciales, política de referencias y distinción entre conformidad técnica y revisión científica. El render recursivo queda para diagnósticos secundarios; no domina la presentación principal. No hay esquemas nuevos ni cambios a P1–P6, bibliografía, lectores o productos. Descargas: «Estado del arte · DOCX», «Reporte de resultados · HTML» y «Datos y trazabilidad · JSON»; las condiciones de disponibilidad y autorización son las existentes.

### Discrepancia de tamaño de PDF

El script privado anterior ui-mvp-validation/render-visual.mjs suministraba max_file_bytes=26214400 (25 MiB) como prop sintética. No procedía de ProjectController. El límite efectivo consultado en la aplicación es **10485760 bytes (10 MiB) por PDF**, 50 PDF y 262144000 bytes (250 MiB) por proyecto. config/documents.php y las validaciones del servidor no se modificaron. La interfaz recibe documentLimits del controlador y no fija un límite alternativo. Las nuevas capturas obtienen esos tres valores efectivos mediante bootstrap local y guardan effective-limits.json, sin leer ni publicar credenciales.

### Consultas, descargas y reutilización

GET del análisis, recarga Inertia, consulta manual y polling solo leen estados persistidos mediante AnalysisPresentation y ScientificProductData/ScientificResults. No llaman a ScientificProducts::generate ni admiten trabajo científico. El polling conserva el intervalo y las condiciones anteriores.

La **descarga** autorizada llama al generador existente: calcula la huella de la fuente verificada y toma el bloqueo de la ejecución; reutiliza y verifica el manifiesto del mismo run/source si ya existe. La primera descarga genera el paquete JSON/HTML y, cuando corresponde, DOCX. Cuando cambia la fuente persistida (por ejemplo, parcial a completa), la siguiente descarga puede producir otro paquete. Descargas de distintos formatos con la misma fuente reutilizan la misma generación. Ni generar ni leer productos ejecuta ciencia o HTTP. No se introdujo regeneración desde la interfaz ni se amplió la orquestación.

### Validación focalizada del refinamiento

Los 155 casos PHP / 1127 aserciones anteriores siguen como evidencia del incremento base y **no se repitieron**. Se añadió una regresión de lectura y caché y se ejecutó solo esa prueba PHP, con las guardas PostgreSQL testing y HTTP fake existentes.

| Comprobación      | Selección / comando                                                                                                                                                            | Resultado                                                  |
| ----------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ---------------------------------------------------------- |
| Frontend afectado | node --test sobre DocumentUploadForm, DocumentBibliographyForm, ScientificInterface y ProjectTabs                                                                              | 53/53, cero fallos, omitidos o cancelados                  |
| PHP focalizado    | php vendor/bin/pest tests/Concurrency/ScientificInterfaceTest.php --filter='status polling is read only and downloads reuse the verified generation for each source' --compact | 1/1; 37 aserciones                                         |
| TypeScript        | npm run types:check                                                                                                                                                            | salida 0                                                   |
| Lint              | vp lint --type-aware --deny-warnings --threads 1                                                                                                                               | salida 0, cero diagnósticos                                |
| Build             | npm run build                                                                                                                                                                  | salida 0; avisos de herramientas sin instalar dependencias |
| PHPStan           | analyse app/Providers/AppServiceProvider.php --no-progress --memory-limit=512M                                                                                                 | 0 errores                                                  |
| Pint              | --test AppServiceProvider.php y ScientificInterfaceTest.php                                                                                                                    | aprobado                                                   |

ProjectTabs monta los componentes reales: cambia de pestaña durante una carga, recibe una confirmación mientras el panel está oculto, conserva un incierto y un pendiente, retiene metadatos sin guardar y corpus/UUID, y comprueba navegación de teclado y relaciones accesibles. ScientificInterface cubre parciales, advertencias, contenido aceptado, referencias y fragmentos. La regresión PHP comprueba GET normal y parcial Inertia sin archivos generados, etapas/jobs estables, descargas repetidas con hashes idénticos y nueva generación únicamente tras cambiar la fuente verificada.

Evidencia privada del refinamiento: storage/app/private/ui-refinement-validation/. Los registros conservan comandos/resultados. Capturas finales: **18 PNG**. Login, dashboard, projects, project-summary, project-documents, project-analysis, results-overview y results-expanded en claro y oscuro, más project-summary-mobile y project-documents-mobile. Se revisaron representaciones de ambos temas; las dos vistas móviles tienen viewport y scrollWidth de 390 px.

Chrome ejecuta el frontend compilado real sobre props sintéticas y un servidor efímero limitado a esos archivos/activos. browser-checks.json confirma, en ambos temas, archivo File pendiente, título bibliográfico sin guardar y cinco seleccionados tras cambios de pestaña; cero excepciones JavaScript y ninguna petición de mutación. HTTPS externo bloqueado. Las cargas activas, inciertos y UUID se ejercitan mediante las pruebas de componentes con transporte sustituido, no mediante subidas reales en las capturas. No es una prueba integral de sesión/backend ni una ejecución de Gemini.

Los primeros intentos de captura con HTML SSR no eran representativos del montaje cliente de esta aplicación y se descartaron; el arnés final usa el contenedor y script JSON de Inertia 3 instalado. El clic sintético simultáneo de cinco casillas se sustituyó por eventos separados. El renderer de pruebas representa el valor nativo inicial de style.display. No se alteraron contratos de aplicación para acomodar estos auxiliares.

Formato frontend de los 12 archivos del refinamiento comprobado con vp fmt --check --threads 1; el último ajuste de etiquetas se formateó de nuevo. Markdown de los tres documentos de esta entrega se formateó con vp fmt --write y --check. Enlaces locales y git diff --check aprobados. Los avisos opcionales de fontaine y de tiempos de callbacks del build no requieren dependencias adicionales ni cambios de configuración.

### Revisión manual del refinamiento

1. Abrir Inicio y Proyectos; comprobar marca y orden. Alternar Apariencia claro/oscuro/sistema y recargar para comprobar la preferencia existente.
2. Abrir un proyecto: comprobar Resumen y sus accesos; recorrer las pestañas con Tab, flechas, Home y End. Revisar en 390 px.
3. En Documentos seleccionar varios PDF e iniciar carga; cambiar a Resumen y volver. Deben desaparecer solo los confirmados; pendientes, errores e inciertos permanecen con las restricciones anteriores. Una respuesta incierta requiere comprobar estado antes de reintentar.
4. Escribir un título bibliográfico sin guardar, seleccionar el corpus en Análisis y alternar pestañas. Comprobar que ambas entradas se conservan. El inicio sigue deshabilitado en el entorno operativo actual; no habilitar transporte real.
5. Consultar una ejecución persistida de pruebas, abrir caracterización, hallazgos, utilización, afirmaciones y referencias. Comprobar parciales, advertencias, fragmentos y etiquetas de descarga. No crear una ejecución real para esta revisión.
6. Descargar únicamente productos autorizados disponibles. Actualizar estado y repetir una descarga no debe crear ciencia ni otra generación con la misma fuente verificada.

### Cierre, despliegue y limitaciones

Refinamiento listo para revisión. Sin staging, commit, push ni despliegue; HEAD e95d3921c112a93acb7618f2d5df281ec3941b6c conservado e índice vacío. Los cambios de la implementación anterior siguen locales junto con el refinamiento. Artefactos privados excluidos por las reglas Git existentes.

Sin dependencias, migraciones, tablas, workers, variables o infraestructura nuevas. Para publicar, aplicar código y reconstruir frontend mediante el procedimiento vigente cuando se autorice. La migración bibliográfica previa conserva su pendiente donde corresponda. Sin cambios científicos/productos ni investigación de bloqueos Linux. Gemini real deshabilitado y verificación científica externa pendientes, como antes.

## Microajuste responsive final de Inicio

Único cambio de interfaz: la cuadrícula dl de resumen en resources/js/pages/Dashboard.vue pasa de una columna hasta sm a una columna por debajo de 360 px, dos columnas entre 360 y 639 px y tres desde 640 px. Conserva tarjetas, textos, datos, colores, jerarquía semántica y mecanismos de apariencia. No cambia navegación, contratos, backend, análisis, P1–P6, productos o descargas.

Validación focalizada: comparación exacta con copia previa confirma únicamente clases responsive y salto de línea del formateador. vp fmt Dashboard.vue --write/--check aprobado; npm run build aprobado (7,46 s). Los dos intentos iniciales se invalidaron por falta de memoria del equipo; el build final pasó con NODE_OPTIONS=--max-old-space-size=192, RAYON_NUM_THREADS=1 y GOMAXPROCS=1 solo en el proceso de comprobación, sin modificar configuración del proyecto.

Chrome existente sobre frontend compilado real y props sintéticas: **10/10 comprobaciones**, claro y oscuro a 320, 360, 390, 640 y 1024 px. Columnas verificadas 1/2/2/3/3 respectivamente; sin overflow de página, tarjetas o etiquetas, títulos y valores íntegros, cero excepciones JavaScript. Revisión visual de capturas móviles confirma legibilidad. Modo sistema conserva íntegro el mecanismo existente; no se modificaron tokens ni preferencias. No se repitieron suites PHP o científicas por este cambio de clases CSS.

Evidencia privada ignorada: storage/app/private/ui-dashboard-responsive-validation/, con diez capturas dashboard-{light,dark}-{ancho}.png, browser-checks.json, logs y copia previa del componente. No es una prueba de proveedor o backend real. Para revisar manualmente: abrir Inicio a 320/360/390/640 px y alternar Apariencia; observar el agrupamiento de las tres tarjetas, sin cambios en el resto de la página.

Documentación actualizada: este informe y ESTADO_ACTUAL.md. Sin dependencias, infraestructura, staging, commit, push o despliegue. Se conservan todos los cambios locales anteriores para revisión; Gemini real continúa deshabilitado.

## Aprobación definitiva y cierre local

El responsable aprobó la implementación completa, los refinamientos y el microajuste responsive de Inicio, y autorizó expresamente staging y commit local. Esta autorización sustituye las restricciones históricas de entrega para revisión descritas arriba. No se introdujeron cambios de implementación durante el cierre ni se repitieron pruebas funcionales o visuales aprobadas.

Inventario revisado: **72 archivos**, incluyendo la eliminación de Welcome.vue. Se excluyen .env, capturas, logs, evidencia y fixtures privados, temporales y credenciales; el almacenamiento privado conserva sus reglas de exclusión. Revisión de alcance y búsqueda de patrones de credenciales sin hallazgos en los archivos candidatos. El índice debe coincidir exactamente con este inventario y superar git diff --cached --check antes del commit.

Mensaje de commit: `feat: incorporar UI/UX e interfaz científica del MVP`. El hash resultante se comunica en la entrega y se conserva en Git y en evidencia privada de cierre, evitando una autorreferencia en este documento. Sin push, despliegue ni siguiente incremento.

Impacto definitivo en despliegue: publicar el código y reconstruir frontend por el procedimiento vigente cuando se autorice; sin dependencias, migraciones, tablas, workers, variables o infraestructura nuevas en este incremento. La migración bibliográfica anterior conserva su pendiente en destinos donde falte. Gemini real permanece deshabilitado; los tres bloqueos operativos Linux siguen fuera de alcance.

### Relación completa de archivos

M: modificado; A: añadido; D: eliminado. Rutas relativas a la raíz del repositorio.

- A `app/Http/Controllers/AnalysisController.php`
- A `app/Http/Controllers/DashboardController.php`
- M `app/Http/Controllers/ProjectController.php`
- M `app/Http/Controllers/Settings/ProfileController.php`
- M `app/Http/Controllers/Settings/SecurityController.php`
- M `app/Models/Project.php`
- M `app/Providers/AppServiceProvider.php`
- A `app/Services/Analysis/AnalysisPresentation.php`
- M `docs/ESTADO_ACTUAL.md`
- A `docs/ESTADO_ANTES_REFINAMIENTO_UI_2026_11_28.md`
- A `docs/ESTADO_ANTES_UI_MVP_2026_11_28.md`
- A `docs/UI_UX_INTERFAZ_CIENTIFICA_MVP.md`
- A `lang/es.json`
- A `lang/es/auth.php`
- A `lang/es/passwords.php`
- A `lang/es/validation.php`
- M `public/favicon.svg`
- M `resources/css/app.css`
- M `resources/js/app.ts`
- M `resources/js/components/AlertError.vue`
- M `resources/js/components/AppLogo.vue`
- M `resources/js/components/AppLogoIcon.vue`
- M `resources/js/components/AppSidebar.vue`
- M `resources/js/components/AppearanceTabs.vue`
- M `resources/js/components/DeleteUser.vue`
- M `resources/js/components/Heading.vue`
- M `resources/js/components/ManagePasskeys.vue`
- M `resources/js/components/ManageTwoFactor.vue`
- M `resources/js/components/NavMain.vue`
- M `resources/js/components/PasskeyItem.vue`
- M `resources/js/components/PasskeyRegister.vue`
- M `resources/js/components/PasskeyVerify.vue`
- M `resources/js/components/PasswordInput.vue`
- A `resources/js/components/ScientificValue.vue`
- M `resources/js/components/TwoFactorRecoveryCodes.vue`
- M `resources/js/components/TwoFactorSetupModal.vue`
- M `resources/js/components/UserMenuContent.vue`
- M `resources/js/components/projects/DocumentActions.vue`
- M `resources/js/components/projects/DocumentBibliographyForm.vue`
- M `resources/js/components/projects/DocumentUploadForm.vue`
- A `resources/js/components/projects/ProjectAnalysis.vue`
- M `resources/js/composables/useTwoFactorAuth.ts`
- M `resources/js/layouts/auth/AuthSimpleLayout.vue`
- M `resources/js/layouts/settings/Layout.vue`
- M `resources/js/pages/Dashboard.vue`
- D `resources/js/pages/Welcome.vue`
- A `resources/js/pages/analyses/Show.vue`
- M `resources/js/pages/auth/ConfirmPassword.vue`
- M `resources/js/pages/auth/ForgotPassword.vue`
- M `resources/js/pages/auth/Login.vue`
- M `resources/js/pages/auth/Register.vue`
- M `resources/js/pages/auth/ResetPassword.vue`
- M `resources/js/pages/auth/TwoFactorChallenge.vue`
- M `resources/js/pages/auth/VerifyEmail.vue`
- M `resources/js/pages/projects/Create.vue`
- M `resources/js/pages/projects/Index.vue`
- M `resources/js/pages/projects/Show.vue`
- M `resources/js/pages/settings/Appearance.vue`
- M `resources/js/pages/settings/Profile.vue`
- M `resources/js/pages/settings/Security.vue`
- A `resources/js/types/analysis.ts`
- M `resources/views/app.blade.php`
- M `routes/web.php`
- A `tests/Concurrency/ScientificInterfaceTest.php`
- M `tests/Feature/Auth/PasswordResetTest.php`
- M `tests/Feature/Auth/RegistrationTest.php`
- M `tests/Feature/DashboardTest.php`
- M `tests/Feature/Settings/SecurityTest.php`
- M `tests/Frontend/DocumentUploadForm.test.mjs`
- A `tests/Frontend/ProjectTabs.test.mjs`
- A `tests/Frontend/ScientificInterface.test.mjs`
- A `tests/Frontend/support/vue.mjs`

## Corrección focalizada de la prueba genérica de Inicio tras CI

El responsable comunicó el resultado del CI del incremento: 1667 pruebas aprobadas, una fallida, una omitida y 19128 aserciones. El único fallo era tests/Feature/ExampleTest.php: esperaba 200 en home, aunque el contrato aprobado redirige invitados a login y autenticados a dashboard. No es un defecto de la ruta productiva.

Tras inspeccionar ambos archivos se elimina únicamente ExampleTest.php, que solo contenía esa expectativa antigua. DashboardTest.php permanece íntegro: verifica redirección del invitado desde dashboard, acceso autenticado al panel, redirecciones de home según sesión y aislamiento de datos por propietario. La prueba genérica no aportaba cobertura vigente adicional.

Validación local exclusiva: php vendor/bin/pest tests/Feature/DashboardTest.php --compact: **3/3 y 22 aserciones**, con APP_ENV=testing, PostgreSQL stateoftheart_testing y las guardas existentes, sin peticiones HTTP inesperadas. php vendor/bin/pint --test tests/Feature/DashboardTest.php aprobado. Formato Markdown de los dos documentos afectados mediante vp fmt --write/--check; git diff --check y git diff --cached --check antes del commit local. Evidencia privada ignorada en storage/app/private/ui-ci-home-validation/.

El WARN de BibliographyLegacyTest por baseline privado v1 ausente en CI sigue documentado y aceptado: no se modifica esa prueba ni se incorpora el baseline o evidencia privada. No se repite la suite completa y no se afirma un nuevo resultado general de CI. Sin cambios en rutas, código productivo, infraestructura, dependencias, migraciones, CI/CD o ciencia.

Causa confirmada y selección focalizada aprobada: staging y commit local autorizados por el responsable. Mensaje: fix(tests): eliminar expectativa obsoleta de inicio. Hash comunicado en la entrega y conservado en Git/evidencia privada. Sin push, despliegue ni siguiente incremento. Gemini real permanece deshabilitado.
