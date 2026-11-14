# Primera tarea para Codex — F0: Fundación del proyecto

> **No es un prompt para implementar todo el sistema.** Es la primera fase, limitada a preparar un repositorio comprobable con el stack pactado.

## Mensaje inicial sugerido para Codex

> El proyecto se desarrollará localmente en Windows utilizando Laragon como entorno de PHP y servidor web. Se utilizará PostgreSQL como base de datos, pudiendo aprovechar una instalación existente. Antes de instalar dependencias, se deberán verificar las versiones y extensiones disponibles, evitando instalaciones duplicadas y conflictos de puertos.
>
> Estamos iniciando el desarrollo de una plataforma web descrita en `CONTEXTO_MAESTRO.md`. Respeta `AGENTS.md`.
>
> **Realiza exclusivamente la fase F0**: revisa primero el estado real del directorio/repositorio y del entorno; verifica las versiones instaladas y su compatibilidad; configura una base de proyecto Laravel con Vue 3, Inertia.js y PostgreSQL, autenticación básica y arranque local. Conserva los archivos existentes y no sobrescribas ni reinstales algo sin explicar por qué. Utiliza las opciones oficiales del ecosistema siempre que sean compatibles.
>
> **No desarrolles todavía** CRUD de proyectos, carga de PDF, integración con Gemini, File Search, prompts ni reportes. No agregues evaluación experimental, fichas ni paneles de expertos.
>
> Antes de realizar operaciones destructivas, propón el plan y solicita aprobación. Al terminar, ejecuta las verificaciones disponibles, informa archivos modificados, comandos y resultados, limitaciones y `git status`. No hagas commit ni comiences F1 hasta que yo apruebe F0.

## Alcance preciso de F0

**Objetivo:** conseguir una base reproducible que se ejecute en local y permita iniciar sesión, con una conexión comprobada a PostgreSQL.

### 1. Inspección inicial

- Determinar si hay proyecto existente, archivos sin versionar y Git inicializado.
- Identificar sistema operativo, PHP, Composer, Node/npm y PostgreSQL; señalar incompatibilidades antes de instalar.
- Confirmar si la autenticación ya está incluida en el starter elegido; no agregar varias soluciones distintas.
- Leer `AGENTS.md` y las secciones 1, 2, 4, 9, 11 y 14 del contexto maestro cuando sean relevantes.

### 2. Base de aplicación

- Crear/configurar Laravel con **Vue 3 + Inertia.js** mediante starter oficial o alternativa compatible y sencilla.
- Configurar PostgreSQL usando variables de entorno; mantener `.env` fuera de Git y una plantilla `.env.example` sin secretos.
- Usar autenticación mínima (registro, login y logout) según el starter seleccionado.
- Habilitar Vite y el flujo de desarrollo local.
- Documentar comandos de inicio en README breve.
- Inicializar o revisar `.gitignore` para excluir credenciales, artefactos temporales y archivos privados.

### 3. Pruebas y aceptación

Se considera F0 terminada solo si puede demostrarse:

- La aplicación inicia localmente sin errores críticos.
- Vue + Inertia renderizan al menos una pantalla funcional.
- Se puede registrar/iniciar/cerrar sesión mediante el mecanismo elegido.
- La aplicación conecta con PostgreSQL y se ejecutan las migraciones requeridas.
- La compilación frontend y pruebas pertinentes se ejecutan o se documentan claramente sus bloqueos.
- Git muestra los archivos esperados, sin credenciales o dependencias instaladas dentro del repositorio.

### 4. Entrega esperada de Codex

1. Resumen de decisiones de instalación y versiones usadas.
2. Relación de archivos creados/modificados.
3. Comandos realmente ejecutados y resultados.
4. Instrucciones para arrancar el proyecto en una nueva terminal.
5. Problemas identificados y deuda técnica, si existiera.
6. `git status` final.
7. Propuesta breve para F1, **sin implementarla**.

**Regla de cierre:** esperar confirmación del responsable antes de hacer commit o pasar a F1.

---

## Para el usuario: cómo iniciar la sesión con Codex

1. Coloca `CONTEXTO_MAESTRO.md`, `AGENTS.md` y este archivo en la **raíz del repositorio** o carpeta vacía donde crearás el proyecto.
2. Abre esa carpeta en VS Code y abre Codex con acceso al workspace correspondiente.
3. Pega el mensaje inicial anterior, o dile: **«Lee AGENTS.md y ejecuta exclusivamente F0_INICIO_CODEX.md»**.
4. Revisa lo que Codex proponga y sus cambios antes de autorizar acciones destructivas o avanzar.
5. Reserva las discusiones sobre metodología, fichas, validez científica y cambios del alcance para el chat de planificación; luego actualiza `CONTEXTO_MAESTRO.md` antes de pedir nuevas funcionalidades.
