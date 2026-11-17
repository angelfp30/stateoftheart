# Plataforma IAG: entorno local (F0)

Base existente: Laravel 13.40.0, Vue 3, Inertia 3 y Fortify. Se conserva la versión instalada; Laravel 12 es la referencia histórica del contexto maestro.

## Requisitos comprobados

- PHP 8.3.36 de Laragon, con `pdo_pgsql`, `pgsql`, `mbstring`, `openssl`, `curl`, `fileinfo`, XML y ZIP.
- Composer 2.10.3, Node.js 22.18.0 y npm 10.9.3.
- PostgreSQL 18.2 existente en Laragon, puerto 5432.

## Inicio local

1. Iniciar PostgreSQL desde Laragon.
2. Para usar el puerto 8000, ejecutar `php artisan serve --host=127.0.0.1 --port=8000` y abrir <http://localhost:8000>. No iniciar otra instancia si ya está funcionando.
3. Para editar el frontend con recarga automática, ejecutar `npm run dev` en otra terminal y mantenerla abierta. Detenerlo con Ctrl+C.
4. Para servir el frontend compilado, detener el servidor frontend y ejecutar `npm run build`.

Como alternativa, Apache de Laragon dispone de <http://stateoftheart.test>, con el virtual host apuntando a `public`. Usar una sola vía para servir PHP en esta aplicación: no ejecutar `php artisan serve` ni `composer dev` simultáneamente con su virtual host de Apache.

El `.env` local usa PostgreSQL, la base `stateoftheart` y `APP_URL=http://localhost:8000`. Mantener sus credenciales privadas. Antes de copiar `.env.example` en otra instalación, configurar PostgreSQL y acordar la creación de la base si no existe. La plantilla original usa SQLite.

El responsable confirmó manualmente el funcionamiento en el puerto 8000, el registro, inicio y cierre de sesión y la persistencia en PostgreSQL mediante DBeaver. F0 está aprobada funcionalmente; F1 requiere una autorización independiente.

Las migraciones existentes se aplicaron con `php artisan migrate --no-interaction`. Revisar su estado con `php artisan migrate:status`. No usar `migrate:fresh` sobre la base local.

## Verificaciones

Ejecutar la compilación antes de las pruebas y esperar a que termine; no compilar mientras las pruebas leen los artefactos del frontend.

```sh
composer check-platform-reqs
npm run build
npm run check
npm run types:check
php vendor/bin/pint --test
php vendor/bin/phpstan analyse --no-progress
php artisan test
```

Las pruebas usan exclusivamente PostgreSQL en `stateoftheart_testing`, con credenciales privadas en `.env.testing` y verificación de la identidad real antes de operaciones destructivas. Consulta `docs/F1_2.md` y la plantilla sin secretos `tests/testing.env.example`. La base de pruebas puede vaciarse durante la suite; la conexión de desarrollo permanece separada.

F0 y F1.1–F1.5 están aprobadas funcionalmente. F1.5 incorpora carga múltiple secuencial, progreso individual y el parche reproducible del inspector PDF; consulta docs/F1_5.md. La integración con Gemini y las fases posteriores requieren autorización independiente.

El inspector utiliza un parche acotado y reproducible de smalot/pdfparser 2.13.1 para arrays bfrange (issue #832). Composer lo aplica automáticamente; si instalas con --no-scripts, ejecuta composer pdfparser:patch antes de usar la aplicación. Consulta [instalación y mantenimiento del parche](patches/pdfparser/README.md).

F1.6 implementa descarga privada y eliminación recuperable de documentos y proyectos por lotes de diez, con exclusión local verificada en Laragon. Consulta [el informe y las pruebas manuales](docs/F1_6.md). El responsable aprobó las comprobaciones manuales y confirmó su publicación y el workflow de CI satisfactorio.

F1.7 consolida integridad independiente de límites de subida y diagnóstico de solo lectura coordinado por proyecto. Consulta [garantías, recuperación y cierre documental](docs/F1_7.md). Aprobada funcionalmente y autorizado su único commit de cierre. La publicación y verificación de CI quedan pendientes; no se inicia F2.
