# Conoce Hidalgo

Plataforma web para descubrir negocios locales verificados del estado de Hidalgo. La idea principal es ofrecer un directorio confiable de negocios con verificación física, reseñas auténticas y cupones promocionales gestionados por los establecimientos.

## Objetivo

- Mostrar negocios con verificación física obligatoria.
- Permitir búsqueda por categoría, municipio y valoración.
- Gestionar autenticación por roles: superadministrador, negocio y usuario final.
- Administrar cupones, reseñas y suscripciones.

## Estructura del proyecto

- `public/`: vistas públicas y assets del frontend.
- `app/`: configuración y lógica base del proyecto.
- `database/`: scripts SQL para la base de datos.

## Rendimiento y producción

El inicio guarda las estadísticas agregadas del directorio en APCu durante 60 segundos cuando la extensión está disponible; sin APCu funciona sin caché. Para habilitarlo en producción, instala y activa APCu para la versión de PHP usada por Apache y verifica que `apc.enabled=1`. Las estadísticas pueden tardar hasta un minuto en reflejar cambios.

En bases existentes, aplica `database/migrations/017_public_traffic_indexes.sql`; las instalaciones nuevas ya incluyen esos índices en `database/schema.sql`. Usa almacenamiento/CDN para imágenes y ejecuta pruebas de carga en un entorno de producción equivalente antes de fijar una capacidad objetivo. Esta aplicación, por sí sola, no garantiza 10,000 usuarios concurrentes.

## Requisitos

- PHP 8.1+
- Servidor web local (Apache/Nginx) o el servidor embebido de PHP.
- MySQL 8+
- Extensiones PHP `pdo_mysql`, `mbstring`, `fileinfo` y `openssl`; `curl` para Facturama.
- Extensión `zip` en el PHP CLI o `unzip`/`7z` para instalar dependencias con Composer.
- Google Maps (integración por embed básico o API de Maps cuando se requiera interactividad avanzada)

## Google Maps

La integración actual usa un iframe de Google Maps con una ubicación por defecto en Hidalgo para mostrar negocios en el mapa sin depender de claves en local.

Si más adelante se desea una versión con marcadores interactivos y geolocalización avanzada, se puede agregar la clave de la API en `src/config.php` bajo `google_maps.api_key` y activar la versión JS del mapa.

## Vigencia de negocios

Al registrarse, el responsable recibe una cuenta activa y entra de inmediato a una vista privada del negocio. Al verificar un negocio por primera vez, el superadministrador asigna de 1 a 36 meses desde el directorio; cada mes equivale exactamente a 30 días. Para negocios ya verificados, puede extender la vigencia desde la misma tabla. Cada asignación se suma al tiempo vigente que aún le quede al negocio. El panel del superadministrador incluye una lista ordenada por días disponibles, de menor a mayor; el dueño también ve su cuenta regresiva. La vigencia activa las herramientas y, junto con la aprobación, muestra la ficha pública.

Cuando vence la vigencia, el responsable conserva el acceso a su cuenta, pero su ficha se oculta del directorio hasta que el superadministrador asigne más meses. El panel muestra una cuenta regresiva y el historial de vigencias. Desde administración, un negocio también puede retirarse del directorio y suspenderse con un motivo; el propietario verá ese motivo al intentar iniciar sesión. Esta acción conserva los datos del negocio y bloquea su cuenta.

El dueño puede solicitar opcionalmente un CFDI 4.0 por cada pago confirmado desde “Membresía y facturación”. Los importes de los planes incluyen IVA del 16%. Para habilitar la emisión, configura en Apache/PHP las credenciales de la API de Facturama (`FACTURAMA_USERNAME`, `FACTURAMA_PASSWORD`), el emisor (`FACTURAMA_ISSUER_RFC`, `FACTURAMA_ISSUER_NAME`, `FACTURAMA_ISSUER_REGIME`), el código postal de expedición (`FACTURAMA_EXPEDITION_POSTAL_CODE`) y la clave de producto SAT (`FACTURAMA_PRODUCT_CODE`). `FACTURAMA_UNIT_CODE` y `FACTURAMA_UNIT` son opcionales; por omisión se usan `E48` y `Unidad de servicio`. El ambiente predeterminado es sandbox (`https://apisandbox.facturama.mx`); para emitir CFDI con validez fiscal configura `FACTURAMA_API_URL=https://api.facturama.mx`, completa el perfil fiscal del emisor y sus certificados en la cuenta Facturama. Mantén las credenciales únicamente en variables de entorno.

En bases de datos existentes, aplica todas las migraciones que aún no estén instaladas en orden numérico (`database/migrations/001_...sql` a `database/migrations/024_...sql`); haz una copia de seguridad antes de ejecutarlas. Si una base ya ejecutó la numeración anterior, verifica su esquema y no repitas las migraciones renombradas: `018_review_likes.sql` pasó a `019_review_likes.sql`, `019_site_announcement_media.sql` a `020_site_announcement_media.sql`, `020_business_menu_pdf.sql` a `021_business_menu_pdf.sql`, `021_business_terms_acceptance.sql` a `022_business_terms_acceptance.sql` y `022_business_logo.sql` a `023_business_logo.sql`. La migración `024_business_tiktok.sql` agrega el enlace de TikTok a las fichas comerciales. En instalaciones nuevas, `database/schema.sql` ya incluye el esquema actual. El PDF del menú puede pesar hasta 10 MB; en PHP configura `upload_max_filesize` en al menos `20M`. La ficha aparece al público cuando el negocio está aprobado, publicado y tiene una vigencia activa. Los dueños pueden eliminar permanentemente el texto de un comentario desde su panel; la calificación se conserva.

El registro permite revisar los datos, horarios y archivos antes de crear la cuenta, además de agregar enlaces opcionales de Facebook, Instagram, TikTok y WhatsApp. En el paso “Material para tu Ficha” se pueden subir hasta 15 fotos (JPG, PNG o WEBP; máximo 5 MB por foto; las mayores se optimizan automáticamente en el navegador), un video opcional MP4 o WEBM de hasta 20 MB y 1 minuto, un menú PDF opcional de hasta 10 MB y un logo JPG, JPEG o PNG de hasta 5 MB. El total combinado de fotos, video y PDF no debe exceder 35 MB. En Apache/PHP, configura `upload_max_filesize` en al menos `20M`, `post_max_size` en al menos `45M` y `max_file_uploads` en al menos `18`.

Durante el registro, el responsable debe aceptar el Aviso Legal, los Términos para Negocios y la Política de Moderación y Sanciones. La aplicación guarda en `users` la fecha y la versión aceptada (`2026-11-16`); las versiones vigentes están publicadas en `public/aviso-legal.php`, `public/terminos-negocios.php` y `public/sanciones.php`.

Antes de navegar por el directorio, el registro o las cuentas, cada navegador debe aceptar el Aviso Legal, la Política de Moderación y Sanciones y la Política de Cookies. Los documentos legales siguen disponibles para consultarlos antes de aceptar. El consentimiento se conserva durante un año en la cookie `conoce_hidalgo_consent`; al actualizar la versión, se vuelve a solicitar. La Política de Cookies está en `public/politica-cookies.php`.

Configura estas variables de entorno en Apache/PHP:

- `APP_BASE_URL`: URL pública completa del sitio, por ejemplo `https://tudominio.mx`.
- `APP_ENV`: usa `production` en el servidor; conserva `development` para el entorno local.
- `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`: conexión MySQL de producción.
- `SUPERADMIN_DELETE_CODE`: código de confirmación configurado en el entorno de Apache/PHP para autorizar la eliminación definitiva de un negocio. No lo guardes en el repositorio.
- `SMTP_PASSWORD`: contraseña de aplicación de Google para enviar códigos de recuperación desde `conocehidalgo1@gmail.com`. No uses la contraseña normal de Google ni la guardes en el repositorio.
- `SMTP_HOST`, `SMTP_PORT`, `SMTP_USERNAME`, `SMTP_ENCRYPTION`, `MAIL_FROM_ADDRESS` y `MAIL_FROM_NAME`: ajustes SMTP opcionales; por defecto se usa Gmail con TLS en el puerto 587.
- `FACTURAMA_USERNAME`, `FACTURAMA_PASSWORD`, `FACTURAMA_API_URL`, `FACTURAMA_ISSUER_RFC`, `FACTURAMA_ISSUER_NAME`, `FACTURAMA_ISSUER_REGIME`, `FACTURAMA_EXPEDITION_POSTAL_CODE` y `FACTURAMA_PRODUCT_CODE`: datos de Facturama; configura el endpoint de producción solo cuando la cuenta y los certificados estén listos.

La aplicación lee estas variables con `getenv()`; configura el entorno en el pool de PHP-FPM (por ejemplo, `env[DB_HOST] = ...`) o en el servicio PHP correspondiente, no en archivos del repositorio. `APP_BASE_URL` se carga en la configuración; las rutas internas actuales son relativas y no dependen de esa variable. Para AWS detrás de un Application Load Balancer, limita el acceso directo a la instancia y asegúrate de que el balanceador establezca `X-Forwarded-Proto` con el protocolo real.

Para desplegar en Apache/Linux, usa `public/` como `DocumentRoot` para mantener el código y los scripts fuera del área pública. Permite `.htaccess` para que se aplique `Options -Indexes`; si decides servir desde la raíz del proyecto, habilita también `mod_rewrite`. Instala las dependencias desde el directorio del proyecto con `composer install --no-dev --optimize-autoloader`; el PHP CLI debe tener `zip` activo o disponer de `unzip`/`7z`. Conserva `public/uploads/.htaccess` en el artefacto, pero no publiques los archivos subidos por usuarios. Provisiona el primer administrador desde una terminal interactiva con `php scripts/create_superadmin.php`; el script solo funciona por CLI, crea un usuario o promueve uno existente y reemplaza su contraseña, y se detiene si ya hay un superadministrador. El proceso CLI también necesita las variables de producción: las configuradas únicamente en PHP-FPM no se heredan automáticamente por la terminal. Cárgalas desde una fuente protegida del servidor, no desde argumentos visibles ni archivos del repositorio.

Las cuentas de negocio y superadministración pueden cambiar su contraseña desde la opción “Cambiar contraseña” de su panel; se solicita confirmar la contraseña actual y la nueva contraseña debe incluir mayúscula, minúscula, número y símbolo. La recuperación de contraseña envía un código de un solo uso que vence en 15 minutos, permite hasta cinco intentos de validación y limita los envíos a uno por minuto y cinco por hora. En instalaciones existentes, aplica `database/migrations/010_password_reset_codes.sql`. Para Gmail, habilita la verificación en dos pasos y crea una contraseña de aplicación; configura esa contraseña como `SMTP_PASSWORD` en Apache/PHP y reinicia Apache para que tome el cambio.

## Ejecución local

```bash
php -S localhost:8000 -t public
```

Luego abre:

- http://localhost:8000

## Rutas de ejemplo

- `/` : landing page
- `/buscar.php` : buscador de negocios
- `/login.php` : autenticación
- `/admin.php` : panel administrativo
- `/negocio.php` : perfil del negocio

## Modelo de negocio

La plataforma valida cada negocio mediante una visita física antes de publicarlo. Una vez verificado, puede publicar cupones y gestionar reseñas, con un flujo de aprobación para el superadministrador.
