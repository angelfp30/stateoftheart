# Estado operativo de Stateoftheart

Fotografía reemplazable al cerrar cada incremento; el histórico conserva las evidencias detalladas.
Actualizado: 25 de noviembre de 2026. La confirmación de GitHub proviene del responsable.

## Último hito publicado

- `ffa3644b4aef9304c3ed4625cf1af6cec94d5f80` — `feat(f2.3): preparar habilitacion real acotada de File Search`.
- Implementación y pruebas simuladas aprobadas; publicación y resultado correcto en GitHub confirmados por el responsable. No equivale a validación operativa Linux.
- Incremento anterior de precisión temporal de continuaciones database cerrado y publicado (`31e60a1`).

## Funcionalidades implementadas

- F0/F1: entorno y autenticación, proyectos por propietario y PDF privados, validación e integridad documental; F1 estabilizada.
- F2.1: prueba técnica de viabilidad condicionada; no acredita trazabilidad científica completa.
- F2.2: persistencia de AnalysisRun y snapshots documentales.
- F2.3: persistencia operativa, gateway HTTP tipado, admisión/exclusión y recuperación conservadora; creación de store C3, subida/indexación secuencial C4, inventario exacto y ready técnico C6, limpieza D, probados con HTTP simulado.
- Permiso acotado independiente del simulado: manifiesto firmado, estado acumulado separado, contexto de worker limitado a una ejecución, guardas en entradas/gateway e integración con daemon nativo Laravel.
- Cortes privados A (ready antes de limpieza) y B (ausencias confirmadas, limpieza completa y revocación), vinculados a ejecución/autorización y entre sí; evidencia local exclusivamente ficticia.
- Extracción científica y fases posteriores siguen pendientes; el ready técnico no inicia análisis.

## Garantías vigentes

- `allow_real=false`; `LINUX_OPERATIONALLY_APPROVED=false`; autoridad real sin aprovisionar. No hay autorización operativa para ensayo real.
- Testing con HTTP simulado y autoridades ficticias separadas por propósito, incapaces de autorizar transporte real. BD exclusiva: `stateoftheart_testing`.
- Permiso vinculado a run, propietario, operador, proyectos, fingerprint, perfil/política y cinco PDF con ID/orden/tamaño/SHA-256. Emisión única, plazos fijos y consumos acumulados; reiniciar/recargar no renueva nada.
- Fases preparación → solo limpieza → revoked; revocación terminal. Guardas antes de admisión y despacho, posesión efectiva, barreras duraderas y recuperación sin repetir mutaciones inciertas.
- Perfil exclusivo: cinco PDF sintéticos aprobados, una solicitud simultánea, intervalo 20 s desde fin de respuesta; conexión 5 s, HTTP total 15 s, par de subida 80 s, job 90 s, lease 105 s, retry_after 120 s.
- Presupuestos 86 ordinarias + 40 limpieza, techo compartido 126; preparación máxima 7200 s y vigencia total máxima 10800 s. `processing_enabled=false`; AnalysisRun queda queued sin started_at.
- Continuaciones database con redondeo hacia arriba y comprobación posterior de plazos; sesión de subida dentro del mismo proceso; cola/contexto aislados por run y bloqueo de workers genéricos.
- Autenticidad criptográfica en código; inmutabilidad de código/autoridad y resistencia a sustitución/rollback del diario dependen también de permisos efectivos de Ubuntu aún pendientes.

## Validación ya aprobada

- Ensayo completo: 91 pruebas / 2445 aserciones; regresiones adicionales de File Search: 487 / 5767; selección final firmada: 37 / 487. Selecciones parcialmente solapadas: no sumar.
- Pint, PHPStan y comprobaciones de diff aprobados en el incremento funcional. GitHub correcto confirmado por el responsable; estas pruebas no acreditan timeout/terminación efectivos en Linux.
- Detalle, selecciones intermedias, incidencias y ubicación de artefactos privados: [Validación y alcance de la aprobación](F2_3.md#validación-y-alcance-de-la-aprobación).

## Incremento actual

- Optimización de instrucciones y contexto: AGENTS permanente, skill reutilizable `stateoftheart-workflow` y este resumen operativo.
- Autorización exclusivamente documental; pendiente revisión. Sin staging, commit ni push autorizados para este incremento.
- El repositorio ignora actualmente AGENTS.md y .agents/; sus cambios son locales. No se modifica esa configuración en este incremento.

## Bloqueos y siguientes hitos

Las l?neas operativa y cient?fica pueden avanzar por incrementos autorizados independientes mediante simulaci?n, sin habilitar transporte real ni saltarse dependencias t?cnicas imprescindibles. La validaci?n Linux pendiente no bloquea por s? sola el desarrollo cient?fico simulado.

- **L?nea operativa:** Linux CI con HTTP simulado ? worker daemon nativo (PCNTL/POSIX, timeout 90 s ante bloqueos HTTP/BD, exclusi?n y recuperaci?n tras terminaci?n abrupta) ? validaci?n en Ubuntu ? ensayo real con autorizaci?n independiente.
- **L?nea cient?fica:** recuperaci?n de informaci?n mediante File Search ? extracci?n por art?culo ? comparaci?n ? brechas ? s?ntesis ? DOCX e interfaz, respetando selecci?n P3 antes de redacci?n P4 y trazabilidad posterior P5/P6. Definir el alcance y las dependencias de cada incremento antes de implementarlo.

Pendientes operativos obligatorios antes del ensayo real:

- Acreditar salida de PID/descendientes/grupo antes de recuperar; `queue:work --once` no acredita timeout nativo. Verificar duplicados/anticipaciones, m?rgenes reserva/90/105/120 y conservaci?n de estado/evidencia. Cambiar workflows requiere autorizaci?n espec?fica.
- En Ubuntu: PHP CLI/FPM, almacenamiento persistente, usuarios/permisos, autoridad/c?digo inmutables y diario protegido contra truncado/sustituci?n/rollback; futura supervisi?n systemd, reinicio y backups. CI no sustituye esta validaci?n.
- Despu?s: autorizaci?n independiente del ensayo real, identidad/acceso/proyecto proveedor y costes, run nuevo y cinco sint?ticos aprobados, emisi?n offline ?nica, custodia A/B y procedimiento de revocaci?n/recuperaci?n. No emitir permisos ni habilitar transporte por anticipado.

Primero, cerrar la revisi?n documental actual; cualquier staging, commit o push requiere autorizaci?n posterior.

## Referencias para consulta focalizada

- [CONTEXTO_MAESTRO](../CONTEXTO_MAESTRO.md): §§2 decisiones, 6 P0–P6, 9 seguridad, 11 fases; leer solo las implicadas.
- [F1.7](F1_7.md#alcance-y-estado): cierre documental; [F2.1](F2_1.md#estado-y-alcance): viabilidad y límites; [F2.2](F2_2.md#alcance): persistencia de ejecuciones.
- [F2.3 vigente](F2_3.md#habilitación-acotada-independiente-del-entorno--25-de-noviembre-de-2026): habilitación independiente del entorno; sus decisiones prevalecen sobre propuestas históricas obsoletas.
- [Frontera Ubuntu](F2_3.md#frontera-de-confianza-y-requisitos-ubuntu-pendientes), [cortes A/B](F2_3.md#cortes-privados-a-y-b), [validación Linux pendiente](F2_3.md#incremento-operativo-linux-pendiente-sin-cambiar-workflows).
- [Precisión database](F2_3.md#cierre-aprobado-de-nginx-y-precisión-de-la-cola-database): conservar ceilSecond y verificación de plazos. Las fotografías de entrega antiguas del histórico no sustituyen este estado.
