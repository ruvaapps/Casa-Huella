# AGENTS.md

## Contexto rapido
- Proyecto web PHP + HTML vanilla sin framework ni build step. El backend son scripts sueltos en raiz y el estado de negocio vive en `clients/<folder>/`.
- `index.html` es landing + login modal + flujo de contacto; `autogestion.html` es vista cliente; `admin.html` es panel de carga/gestion.
- `src/Main.java` es independiente (hello world) y no participa en la app web.

## Arquitectura y flujo de datos
- Auth servidor: `auth.php` crea `$_SESSION['user']` (email, folder, role) y genera carpetas `clients/<folder>/{photos,reports}`.
- Verificacion de sesion: `auth-verify.php`; cierre de sesion esperado: `logout.php`.
- Alta de cliente: `create-client.php` crea carpeta por email usando `email_to_folder`.
- Carga de archivos/reportes: `admin-upload.php` con `action=photo|report`.
- Lectura de archivos: `list-client-files.php` devuelve `{ success, folder, photos[], reports[] }` con URLs absolutas via `web_abs()`.
- Listado de clientes: `list-clients.php` escanea `/clients` y usa `meta.json` cuando existe.

## Convenciones especificas del repo
- Normalizacion de carpeta basada en email se repite en varios archivos (`email_to_folder`, `sanitize_folder`); mantener la misma regex y reemplazo `@/. -> -`.
- Frontend usa fallback localStorage cuando falla backend: claves `ch_user`, `ch_admin`, `ch_clients`, `ch_photos`, `ch_reports`.
- Endpoints devuelven JSON simple con `success` y `message`; varios frontends parsean texto y luego JSON manualmente (toleran respuestas no JSON).
- `list-client-files.php` acepta folder por sesion o por `?folder=` (importante para debug y links directos).

## Workflows de desarrollo (reales en el codigo)
- Ejecutar local con PHP activo (requerido por `contact-send.php` y auth):
```powershell
php -S localhost:8000
```
- Abrir `http://localhost:8000/index.html` (no usar `file://` ni preview estatico para probar formularios PHP).
- Health-check de correo: GET a `contact-send.php` devuelve JSON de estado.
- Datos de prueba: `auth.php` incluye fallback demo `cliente@ejemplo.com` / `demo1234` si no existe `users.json`.

## Integraciones y puntos delicados
- Correo: `contact-send.php` usa `mail()` y loggea fallos en `contact-send.log`.
- Persistencia principal: filesystem (`clients/...`), no base de datos.
- `admin.html` intenta borrar archivos con `action=delete`, pero `admin-upload.php` no implementa esa accion (riesgo funcional actual).
- `logout.php` contiene bloques PHP mezclados (login/check/logout en el mismo archivo); los frontends llaman GET y esperan cierre de sesion.
- `list-client-files.php` y `list-clients.php` exponen `Access-Control-Allow-Origin: *`; revisar si se endurece seguridad.

## Recomendaciones para agentes al editar
- Si tocas auth/folders, actualiza todos los puntos que convierten email->folder (`auth.php`, `create-client.php`, `admin-upload.php`, `list-client-files.php`, JS en `admin.html`/`autogestion.html`).
- Conserva compatibilidad de forma de respuesta JSON (`success`, `message`, colecciones) porque hay parseo defensivo en frontend.
- Antes de asumir bug de frontend, verificar primero respuesta cruda del endpoint (patron usado en `index.html` y `autogestion.html` para diagnostico).

