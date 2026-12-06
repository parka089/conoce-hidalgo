<?php
require_once __DIR__ . '/../app/Consent.php';

use App\Consent;

header('Cache-Control: no-store, private');
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['revoke'] ?? '') === '1') {
    Consent::revoke();
    header('Location: index.php');
    exit;
}

$returnTo = Consent::returnTo($_POST['return'] ?? $_GET['return'] ?? null);
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['accept_rules'] ?? '') !== '1' || ($_POST['accept_cookies'] ?? '') !== '1') {
        http_response_code(400);
        $error = 'Para continuar, debes aceptar las normas de uso y la Política de Cookies.';
    } else {
        Consent::accept();
        header('Location: ' . $returnTo, true, 303);
        exit;
    }
}
?><!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Antes de continuar - Conoce Hidalgo</title>
    <link rel="stylesheet" href="legal.css">
    <style>
        body { min-height:100vh; background:linear-gradient(rgba(4,34,26,.58),rgba(4,34,26,.72)),url('assets/fondo-hidalgo.png') center / cover fixed; }
        .consent-card { width:min(1000px,calc(100% - 32px)); margin:clamp(18px,4vh,42px) auto; padding:clamp(22px,5vw,52px); background:rgba(255,255,255,.98); }
        .consent-intro { max-width:780px; margin-bottom:28px; }
        .consent-document { padding:20px 0; border-top:1px solid var(--line); }
        .consent-document h2 { margin:0 0 12px; font-size:1.35rem; }
        .consent-document h3 { margin:22px 0 5px; color:var(--green-dark); font-size:1rem; }
        .consent-document p,.consent-document ul { font-size:.94rem; line-height:1.7; }
        .consent-document li { margin:.4em 0; }
        .consent-acceptance { margin-top:28px; padding-top:20px; border-top:2px solid var(--line); }
        .consent-check { display:flex; align-items:flex-start; gap:10px; margin:18px 0; padding:14px; border:1px solid var(--line); border-radius:7px; background:#f8faf8; }
        .consent-check input { flex:0 0 auto; width:18px; height:18px; margin:3px 0 0; accent-color:var(--green); }
        .consent-check label { line-height:1.55; }
        .consent-button { width:100%; padding:13px 18px; border:0; border-radius:6px; color:#fff; background:var(--green); font:inherit; font-weight:800; cursor:pointer; }
        .consent-error { padding:10px 12px; border-radius:5px; color:#8d2d1f; background:#fff0eb; }
        @media (max-width:560px) { .consent-card { width:calc(100% - 20px); margin:10px auto; padding:20px 16px; } .consent-document p,.consent-document ul { font-size:.88rem; } }
    </style>
</head>
<body>
<main class="legal-main consent-card">
    <span class="legal-kicker">Antes de entrar</span>
    <h1>Revisa y acepta para continuar</h1>
    <div class="consent-intro">
        <p>Lee las normas completas y la Política de Cookies. Para continuar al sitio, marca las dos casillas al final de esta página y pulsa “Aceptar”.</p>
        <p class="legal-updated">Última actualización: 16 de noviembre de 2026</p>
    </div>

    <section class="consent-document" aria-labelledby="legal-terms">
        <h2 id="legal-terms">Aviso Legal y Deslinde de Responsabilidad</h2>
        <h3>1. Naturaleza de la plataforma</h3>
        <p>Conoce Hidalgo es una plataforma informativa que publica negocios locales previamente verificados, reseñas de usuarios y promociones. Conoce Hidalgo no vende, ofrece, presta ni comercializa los productos o servicios de los negocios publicados, y no es su agente, representante, socio, franquiciante, empleador ni garante. Cualquier compra, contratación o servicio se celebra únicamente entre el usuario y el negocio.</p>
        <h3>2. Productos y servicios de los negocios</h3>
        <p>Conoce Hidalgo no se hace responsable de la calidad, seguridad, legalidad, precio, disponibilidad, garantía, entrega o cumplimiento de los productos y servicios ofrecidos por los negocios, ni de los daños, pérdidas o inconformidades que pudieran derivarse de la relación entre el usuario y el negocio. Cualquier reclamación debe dirigirse directamente al negocio; cuando corresponda, el usuario puede acudir a PROFECO u otra autoridad competente.</p>
        <h3>3. Alcance de la verificación</h3>
        <p>La verificación presencial únicamente confirma que el negocio existe en el domicilio declarado y que operaba al momento de la visita. No implica certificación, aval, recomendación ni garantía de calidad, licencias, permisos, cumplimiento normativo ni de la veracidad futura de la información. El negocio es el único responsable de mantener su información actualizada y de contar con las licencias y permisos que su actividad requiera.</p>
        <h3>4. Información publicada por terceros</h3>
        <p>Los textos, imágenes, horarios, precios, promociones y datos de cada ficha son proporcionados por cada negocio; las reseñas son opiniones personales de sus autores y no representan la opinión de Conoce Hidalgo. Aunque aplicamos moderación, no garantizamos que toda la información sea exacta, completa o actual.</p>
        <h3>5. Promociones y cupones</h3>
        <p>Los cupones son ofrecidos y respaldados exclusivamente por cada negocio. Conoce Hidalgo no garantiza su aceptación ni se hace responsable de su incumplimiento. Si recibimos reportes comprobados, podemos aplicar las medidas descritas en la Política de Moderación y Sanciones.</p>
        <h3>6. Enlaces y servicios externos</h3>
        <p>El sitio puede incluir enlaces, mapas o servicios de terceros, como pasarelas de pago y servicios de cartografía. Conoce Hidalgo no controla esos servicios ni responde por su contenido o funcionamiento.</p>
        <h3>7. Medidas que puede aplicar Conoce Hidalgo</h3>
        <p>Ante información falsa, publicidad engañosa, promociones no honradas, reseñas fraudulentas, suplantación u otro incumplimiento de los términos, Conoce Hidalgo podrá, a su criterio y dentro de la plataforma:</p>
        <ul>
            <li>Rechazar, editar o retirar fichas, imágenes, cupones o reseñas.</li>
            <li>Cerrar cupones y suspender temporalmente una ficha.</li>
            <li>Despublicar o dar de baja definitivamente un negocio, retirar su distintivo de verificación o negarle un nuevo registro.</li>
            <li>Suspender o cancelar cuentas de usuario.</li>
            <li>Conservar evidencia y atender requerimientos de autoridad competente.</li>
        </ul>
        <p>Conoce Hidalgo no es una autoridad: no resuelve controversias comerciales, no ordena reembolsos ni indemnizaciones, ni impone sanciones fuera de la plataforma. Esos asuntos corresponden a las partes o a las autoridades competentes.</p>
        <h3>8. Disponibilidad del servicio</h3>
        <p>Procuramos mantener el sitio disponible, pero no garantizamos que opere sin interrupciones o errores, y no respondemos por pérdidas derivadas de fallas técnicas, mantenimiento o causas fuera de nuestro control razonable.</p>
        <h3>9. Alcance de este aviso</h3>
        <p>Lo anterior aplica en la máxima medida permitida por la ley y no limita los derechos irrenunciables que la legislación otorga a los consumidores.</p>
        <h3>10. Reportes y contacto</h3>
        <p>Para reportar una ficha, un cupón o una reseña, utiliza el botón “Reportar” cuando esté disponible o escribe a <a href="mailto:conocehidalgo1@gmail.com">conocehidalgo1@gmail.com</a>, indicando el negocio, la liga y la descripción del problema. Revisaremos cada reporte dentro de la plataforma.</p>
    </section>

    <section class="consent-document" aria-labelledby="moderation-terms">
        <h2 id="moderation-terms">Política de Moderación y Sanciones</h2>
        <h3>Conductas sancionables de negocios</h3>
        <ul>
            <li>Proporcionar información o documentación falsa durante el registro.</li>
            <li>Publicar datos, imágenes, precios o promociones engañosos.</li>
            <li>Negarse a honrar un cupón publicado.</li>
            <li>Crear, comprar o solicitar reseñas, o presionar a usuarios para modificarlas.</li>
            <li>Suplantar a otro negocio o utilizar imágenes sin autorización.</li>
            <li>Cerrar definitivamente o dejar de operar en el domicilio verificado sin actualizar la información.</li>
        </ul>
        <h3>Responsabilidad del negocio</h3>
        <p>El negocio es el único responsable de sus productos, servicios, precios, promociones, facturación a sus clientes, garantías, permisos y cumplimiento de las leyes que le sean aplicables, incluida la protección al consumidor. En la medida permitida por la ley, el negocio se obliga a sacar en paz y a salvo a Conoce Hidalgo frente a reclamaciones, sanciones o gastos —incluidos honorarios razonables de abogados— derivados de la información que publique, sus promociones o su relación con los usuarios.</p>
        <h3>Sin relación de representación</h3>
        <p>La suscripción únicamente da acceso a la publicación del perfil y a las herramientas disponibles para administrar el negocio. No crea relación laboral, de asociación, representación, franquicia ni agencia entre el negocio y Conoce Hidalgo, ni implica que Conoce Hidalgo garantice ventas, clientes o resultados.</p>
        <h3>Medidas y reservas de Conoce Hidalgo</h3>
        <p>Según la naturaleza y gravedad del caso, Conoce Hidalgo podrá rechazar, editar, ocultar o retirar contenido; cerrar cupones o suspender temporalmente fichas; despublicar o dar de baja negocios; retirar distintivos de verificación; rechazar nuevos registros; suspender o cancelar cuentas; conservar evidencia y atender requerimientos de autoridad competente.</p>
        <p>Conoce Hidalgo actúa únicamente sobre la plataforma; no es una autoridad ni resuelve controversias comerciales, ordena reembolsos o indemnizaciones, ni impone sanciones fuera de ella. Los asuntos comerciales corresponden a las partes y, cuando proceda, a las autoridades competentes. Esta política no limita los derechos irrenunciables que reconoce la ley.</p>
        <h3>Reportes y revisión</h3>
        <p>Para reportar una ficha, cupón o reseña, utiliza el botón “Reportar” cuando esté disponible o escribe a <a href="mailto:conocehidalgo1@gmail.com">conocehidalgo1@gmail.com</a>. Incluye el enlace, el nombre del negocio y una descripción clara; puedes adjuntar evidencia pertinente. Revisaremos los reportes y podremos pedir información adicional antes de tomar medidas.</p>
        <p>Los Términos para Negocios completos están disponibles en <a href="terminos-negocios.php" target="_blank" rel="noopener">esta página</a> y se aceptan expresamente al registrar un negocio.</p>
    </section>

    <section class="consent-document" aria-labelledby="business-terms">
        <h2 id="business-terms">Términos para Negocios</h2>
        <p>Estos términos aplican a los negocios que solicitan o mantienen un perfil en Conoce Hidalgo y a las personas que los representan. Se aceptan expresamente al registrar un negocio.</p>
        <h3>1. Información y documentación</h3>
        <p>El negocio debe proporcionar información verdadera, completa y actualizada, y contar con autorización para publicar los textos, imágenes y demás materiales que envíe. El negocio es responsable de mantener sus datos al día y de informar cambios relevantes sobre su domicilio u operación.</p>
        <h3>2. Verificación y publicación</h3>
        <p>La verificación presencial confirma únicamente la existencia y operación del negocio en el domicilio declarado al momento de la visita. No constituye certificación, aval, recomendación ni garantía de calidad, licencias, permisos o cumplimiento normativo. La publicación y permanencia de un perfil están sujetas a revisión y moderación por Conoce Hidalgo.</p>
        <h3>3. Responsabilidad del negocio</h3>
        <p>El negocio es el único responsable de sus productos, servicios, precios, promociones, facturación a sus clientes, garantías, permisos y cumplimiento de las leyes que le sean aplicables, incluida la protección al consumidor. La relación de compraventa o prestación de servicios se establece directamente entre el negocio y el usuario.</p>
        <p>En la medida permitida por la ley, el negocio se obliga a sacar en paz y a salvo a Conoce Hidalgo frente a reclamaciones, sanciones o gastos —incluidos honorarios razonables de abogados— derivados de la información que publique, sus promociones o su relación con los usuarios.</p>
        <h3>4. Promociones y reseñas</h3>
        <p>El negocio es responsable de definir las condiciones de sus promociones y de honrar los cupones que publique. No debe crear, comprar, solicitar ni manipular reseñas, ni presionar a usuarios para que las publiquen o modifiquen.</p>
        <h3>5. Sin relación de representación</h3>
        <p>La suscripción únicamente da acceso a la publicación del perfil y a las herramientas disponibles para administrar el negocio. No crea relación laboral, de asociación, representación, franquicia ni agencia entre el negocio y Conoce Hidalgo, ni implica que Conoce Hidalgo garantice ventas, clientes o resultados.</p>
        <h3>6. Moderación y reservas</h3>
        <p>Conoce Hidalgo se reserva el derecho de aceptar o rechazar solicitudes, moderar o retirar contenido, y suspender o dar de baja perfiles conforme a la Política de Moderación y Sanciones. La suscripción no impide la aplicación de estas medidas.</p>
        <h3>7. Alcance de la responsabilidad</h3>
        <p>Conoce Hidalgo es una plataforma informativa. Los negocios son responsables de sus productos y servicios; Conoce Hidalgo no garantiza su calidad ni responde por la relación comercial entre el negocio y el usuario. Estos términos no limitan los derechos irrenunciables que la legislación reconoce a los consumidores.</p>
    </section>

    <section class="consent-document" aria-labelledby="cookie-terms">
        <h2 id="cookie-terms">Política de Cookies</h2>
        <p>Actualmente no utilizamos cookies propias de publicidad ni de analítica.</p>
        <h3>Cookies que utiliza el sitio</h3>
        <ul>
            <li><strong>conoce_hidalgo_consent:</strong> recuerda que aceptaste las normas y esta política para no volver a mostrar la pantalla inicial. Dura hasta 12 meses o hasta que cambie la versión del consentimiento.</li>
            <li><strong>PHPSESSID:</strong> mantiene la sesión mientras navegas, permite iniciar sesión y protege formularios. Es una cookie de sesión y normalmente se elimina al cerrar el navegador.</li>
            <li><strong>public_review_voter:</strong> genera un identificador aleatorio para ayudar a limitar reseñas duplicadas. Dura hasta 12 meses; el servidor guarda un hash del identificador para asociarlo con las reseñas.</li>
        </ul>
        <h3>Almacenamiento del navegador y servicios externos</h3>
        <p>El registro de negocios puede guardar temporalmente un borrador en el almacenamiento de sesión del navegador; algunos paneles guardan localmente la preferencia de contraer o expandir secciones. Estos datos no se envían como cookies.</p>
        <p>Al utilizar mapas u otros servicios externos, proveedores como Google Maps pueden procesar datos o utilizar tecnologías propias conforme a sus políticas. Conoce Hidalgo no controla las cookies ni el tratamiento realizado por esos terceros.</p>
        <h3>Administración de cookies</h3>
        <p>Puedes borrar o bloquear cookies desde la configuración de tu navegador. Si eliminas la cookie de consentimiento, volveremos a solicitarlo; si bloqueas cookies necesarias, algunas funciones —como mantener la sesión o enviar reseñas— podrían no funcionar correctamente. Para dudas, escribe a <a href="mailto:conocehidalgo1@gmail.com">conocehidalgo1@gmail.com</a>.</p>
    </section>

    <form class="consent-acceptance" method="POST">
        <h2>Aceptación</h2>
        <p>Las dos casillas son obligatorias para continuar. Puedes consultar los documentos completos en cualquier momento.</p>
        <input type="hidden" name="return" value="<?= htmlspecialchars($returnTo, ENT_QUOTES, 'UTF-8'); ?>">
        <div class="consent-check">
            <input id="accept_rules" name="accept_rules" type="checkbox" value="1" required>
            <label for="accept_rules">He leído y acepto las normas de uso, el Aviso Legal y la Política de Moderación y Sanciones.</label>
        </div>
        <div class="consent-check">
            <input id="accept_cookies" name="accept_cookies" type="checkbox" value="1" required>
            <label for="accept_cookies">He leído y acepto el uso de cookies descrito en la Política de Cookies.</label>
        </div>
        <?php if ($error !== ''): ?><p class="consent-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>
        <button class="consent-button" type="submit">Aceptar y continuar navegando</button>
    </form>
</main>
</body>
</html>
