<?php
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Database.php';
require_once __DIR__ . '/../app/Auth.php';
require_once __DIR__ . '/../app/Consent.php';
require_once __DIR__ . '/../app/VideoValidation.php';

use App\Auth;
use App\Database;
use App\VideoValidation;

\App\Consent::requireAcceptance();
Auth::startSession();
if (!isset($_SESSION['auth_csrf']) || !is_string($_SESSION['auth_csrf'])) {
    $_SESSION['auth_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['auth_csrf'];
$config = include __DIR__ . '/../app/config.php';
$businessCategories = [];
$error = '';
$categoryLoadFailed = false;
$termsColumnsReady = false;
$tiktokColumnReady = false;
$registrationMediaColumns = [];
try {
    $connection = Database::getConnection();
    $categoryQuery = $connection->query("SELECT name FROM business_categories WHERE status = 'activo' ORDER BY name");
    $businessCategories = $categoryQuery->fetchAll(PDO::FETCH_COLUMN);
    $termsColumnsCheck = $connection->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name IN ('terms_accepted_at', 'terms_version')");
    $termsColumnsReady = (int) $termsColumnsCheck->fetchColumn() === 2;
    $tiktokColumnCheck = $connection->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'businesses' AND column_name = 'tiktok_url'");
    $tiktokColumnReady = (int) $tiktokColumnCheck->fetchColumn() === 1;
    $mediaColumnsQuery = $connection->query("SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND ((table_name = 'businesses' AND column_name IN ('video_path', 'menu_pdf_path', 'logo_path')) OR (table_name = 'business_photos' AND column_name IN ('business_id', 'file_path', 'display_order', 'is_cover')))");
    foreach ($mediaColumnsQuery->fetchAll(PDO::FETCH_ASSOC) as $mediaColumn) {
        $registrationMediaColumns[$mediaColumn['table_name']][$mediaColumn['column_name']] = true;
    }
} catch (Throwable $exception) {
    error_log('No fue posible cargar las categorías para el registro de negocios: ' . $exception->getMessage());
    $categoryLoadFailed = true;
    $error = 'No se pudieron cargar las categorías. Inténtalo de nuevo más tarde.';
}
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrfToken, $_POST['csrf_token']))) {
    $error = 'La sesión del formulario venció. Recarga la página e inténtalo de nuevo.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $businessName = trim($_POST['business_name'] ?? '');
    $category = trim($_POST['category'] ?? '');
    $municipality = trim($_POST['municipality'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $preferredPlan = 'inicial_6_meses';
    $legalName = trim($_POST['legal_name'] ?? '');
    $subcategory = trim($_POST['subcategory'] ?? '');
    $neighborhood = trim($_POST['neighborhood'] ?? '');
    $postalCode = trim($_POST['postal_code'] ?? '');
    $contactEmail = trim($_POST['contact_email'] ?? $email);
    $facebookUrlInput = $_POST['facebook_url'] ?? '';
    $instagramUrlInput = $_POST['instagram_url'] ?? '';
    $tiktokUrlInput = $_POST['tiktok_url'] ?? '';
    $whatsappPhoneInput = $_POST['whatsapp_phone'] ?? '';
    $socialInputIsValid = is_string($facebookUrlInput) && is_string($instagramUrlInput) && is_string($tiktokUrlInput) && is_string($whatsappPhoneInput);
    $facebookUrl = is_string($facebookUrlInput) ? trim($facebookUrlInput) : '';
    $instagramUrl = is_string($instagramUrlInput) ? trim($instagramUrlInput) : '';
    $tiktokUrl = is_string($tiktokUrlInput) ? trim($tiktokUrlInput) : '';
    $whatsappPhoneInput = is_string($whatsappPhoneInput) ? trim($whatsappPhoneInput) : '';
    $whatsappPhone = preg_replace('/\D+/', '', $whatsappPhoneInput);
    $termsAccepted = ($_POST['accept_terms'] ?? '') === '1';
    if (strlen($whatsappPhone) === 10) {
        $whatsappPhone = '52' . $whatsappPhone;
    }
    $scheduleInput = $_POST['schedule'] ?? [];
    $scheduleDays = [
        'monday' => 'Lunes',
        'tuesday' => 'Martes',
        'wednesday' => 'Miércoles',
        'thursday' => 'Jueves',
        'friday' => 'Viernes',
        'saturday' => 'Sábado',
        'sunday' => 'Domingo',
    ];
    $businessHours = [];
    $scheduleIsValid = is_array($scheduleInput);
    if ($scheduleIsValid) {
        foreach ($scheduleDays as $dayKey => $dayLabel) {
            $daySchedule = $scheduleInput[$dayKey] ?? null;
            if (!is_array($daySchedule)) {
                $scheduleIsValid = false;
                break;
            }
            $isClosed = ($daySchedule['closed'] ?? '') === '1';
            if ($isClosed) {
                $businessHours[$dayKey] = ['day' => $dayLabel, 'closed' => true];
                continue;
            }
            $opensAt = $daySchedule['open'] ?? '';
            $closesAt = $daySchedule['close'] ?? '';
            if (!is_string($opensAt) || !is_string($closesAt) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $opensAt) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $closesAt)) {
                $scheduleIsValid = false;
                break;
            }
            $businessHours[$dayKey] = ['day' => $dayLabel, 'closed' => false, 'open' => $opensAt, 'close' => $closesAt];
        }
    }
    $photoUploads = [];
    $singleMediaUploads = [];
    $totalMediaSize = 0;
    $mimeExtensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'application/pdf' => 'pdf',
    ];
    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $validateMediaUpload = static function (array $file, array $allowedMimes, int $maxSize, string $label, bool $verifyImage = false) use ($fileInfo, $mimeExtensions): array {
        $uploadError = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        $tmpName = $file['tmp_name'] ?? null;
        $size = $file['size'] ?? null;
        if ($uploadError !== UPLOAD_ERR_OK || !is_string($tmpName) || !is_uploaded_file($tmpName) || !is_int($size) || $size < 1 || $size > $maxSize) {
            return ['file' => null, 'error' => $label . ' no se cargó correctamente o supera el tamaño permitido.'];
        }
        $mimeType = $fileInfo->file($tmpName);
        $imageInfo = $verifyImage ? @getimagesize($tmpName) : null;
        if (!is_string($mimeType) || !in_array($mimeType, $allowedMimes, true)
            || ($verifyImage && (!is_array($imageInfo) || !in_array($imageInfo['mime'] ?? null, $allowedMimes, true)))) {
            return ['file' => null, 'error' => $label . ' tiene un formato no permitido.'];
        }

        return [
            'file' => ['tmp_name' => $tmpName, 'size' => $size, 'extension' => $mimeExtensions[$mimeType]],
            'error' => '',
        ];
    };
    $photoFileInput = $_FILES['photos'] ?? null;
    if ($photoFileInput !== null) {
        if (!is_array($photoFileInput) || !is_array($photoFileInput['name'] ?? null) || !is_array($photoFileInput['error'] ?? null)
            || !is_array($photoFileInput['tmp_name'] ?? null) || !is_array($photoFileInput['size'] ?? null)) {
            $error = 'Selecciona fotos válidas para tu ficha.';
        } elseif (count($photoFileInput['name']) > 15) {
            $error = 'Puedes agregar un máximo de 15 fotos.';
        } else {
            foreach ($photoFileInput['name'] as $index => $originalName) {
                $uploadError = $photoFileInput['error'][$index] ?? UPLOAD_ERR_NO_FILE;
                if ($uploadError === UPLOAD_ERR_NO_FILE && (!is_string($originalName) || $originalName === '')) {
                    continue;
                }
                $photoResult = $validateMediaUpload([
                    'error' => $uploadError,
                    'tmp_name' => $photoFileInput['tmp_name'][$index] ?? null,
                    'size' => $photoFileInput['size'][$index] ?? null,
                ], ['image/jpeg', 'image/png', 'image/webp'], 5 * 1024 * 1024, 'Cada foto', true);
                if ($photoResult['error'] !== '') {
                    $error = $photoResult['error'];
                    break;
                }
                $photoUploads[] = $photoResult['file'];
                $totalMediaSize += $photoResult['file']['size'];
            }
        }
    }
    $optionalMedia = [
        'logo' => ['mimes' => ['image/jpeg', 'image/png'], 'max_size' => 5 * 1024 * 1024, 'label' => 'El logo', 'verify_image' => true],
        'video' => ['mimes' => ['video/mp4', 'video/webm'], 'max_size' => 20 * 1024 * 1024, 'label' => 'El video'],
        'menu_pdf' => ['mimes' => ['application/pdf'], 'max_size' => 10 * 1024 * 1024, 'label' => 'El menú PDF'],
    ];
    foreach ($optionalMedia as $fieldName => $mediaRequirements) {
        if ($error !== '') {
            break;
        }
        $file = $_FILES[$fieldName] ?? null;
        if ($file === null || (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE)) {
            continue;
        }
        if (!is_array($file)) {
            $error = 'No se pudo leer uno de los archivos seleccionados.';
            break;
        }
        $uploadResult = $validateMediaUpload(
            $file,
            $mediaRequirements['mimes'],
            $mediaRequirements['max_size'],
            $mediaRequirements['label'],
            $mediaRequirements['verify_image'] ?? false
        );
        if ($uploadResult['error'] !== '') {
            $error = $uploadResult['error'];
            break;
        }
        if ($fieldName === 'menu_pdf' && file_get_contents($uploadResult['file']['tmp_name'], false, null, 0, 5) !== '%PDF-') {
            $error = 'El archivo seleccionado no es un PDF válido.';
            break;
        }
        if ($fieldName === 'video' && !VideoValidation::isValidDuration($uploadResult['file']['tmp_name'], 60.0)) {
            $error = 'El video no debe durar más de 1 minuto.';
            break;
        }
        $singleMediaUploads[$fieldName] = $uploadResult['file'];
        if ($fieldName !== 'logo') {
            $totalMediaSize += $uploadResult['file']['size'];
        }
    }
    if ($error === '' && $totalMediaSize > 35 * 1024 * 1024) {
        $error = 'El total combinado de fotos, video y menú no debe exceder 35 MB.';
    }
    if ($error === '' && $photoUploads && !(isset($registrationMediaColumns['business_photos']['business_id'], $registrationMediaColumns['business_photos']['file_path'], $registrationMediaColumns['business_photos']['display_order'], $registrationMediaColumns['business_photos']['is_cover']))) {
        $error = 'Para cargar fotos, aplica las migraciones database/migrations/005_business_registration_profile.sql y database/migrations/015_business_photo_management.sql.';
    }
    if ($error === '' && isset($singleMediaUploads['logo']) && !isset($registrationMediaColumns['businesses']['logo_path'])) {
        $error = 'Para cargar el logo, aplica database/migrations/023_business_logo.sql.';
    }
    if ($error === '' && isset($singleMediaUploads['menu_pdf']) && !isset($registrationMediaColumns['businesses']['menu_pdf_path'])) {
        $error = 'Para cargar el menú, aplica database/migrations/021_business_menu_pdf.sql.';
    }
    if ($error === '' && isset($singleMediaUploads['video']) && !isset($registrationMediaColumns['businesses']['video_path'])) {
        $error = 'Para cargar el video, aplica database/migrations/009_business_registration_video.sql.';
    }
    $validSocialUrl = static function (string $url, string $domain): bool {
        if ($url === '') {
            return true;
        }
        $parts = parse_url($url);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $host = strtolower($parts['host']);
        return ($host === $domain || str_ends_with($host, '.' . $domain)) && filter_var($url, FILTER_VALIDATE_URL) !== false;
    };

    if ($error !== '' || mb_strlen($legalName, 'UTF-8') > 150 || mb_strlen($subcategory, 'UTF-8') > 100 || mb_strlen($neighborhood, 'UTF-8') > 120 || mb_strlen($postalCode, 'UTF-8') > 10 || mb_strlen($facebookUrl, 'UTF-8') > 255 || mb_strlen($instagramUrl, 'UTF-8') > 255 || mb_strlen($tiktokUrl, 'UTF-8') > 255 || mb_strlen($description, 'UTF-8') > 350 || mb_strlen($phone, 'UTF-8') > 30) {
        $error = $error !== '' ? $error : 'Uno de los campos excede la longitud permitida.';
    } elseif ($name === '' || $email === '' || $password === '' || $businessName === '' || $category === '' || $municipality === '' || $address === '' || $neighborhood === '' || $postalCode === '' || $phone === '' || $description === '') {
        $error = 'Completa todos los campos obligatorios.';
    } elseif (!in_array($category, $businessCategories, true)) {
        $error = 'Selecciona una categoría válida.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || !filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) {
        $error = 'Escribe correos electrónicos válidos.';
    } elseif (!preg_match('/^[0-9]{5}$/', $postalCode)) {
        $error = 'El código postal debe tener exactamente 5 números.';
    } elseif (!preg_match('/^[0-9]{10}$/', $phone)) {
        $error = 'El teléfono debe tener exactamente 10 números.';
    } elseif (!$scheduleIsValid) {
        $error = 'Completa un horario válido para cada día o marca el día como cerrado.';
    } elseif (!$termsColumnsReady) {
        $error = 'No se pueden registrar cuentas hasta aplicar la migración database/migrations/022_business_terms_acceptance.sql.';
    } elseif (!$termsAccepted) {
        $error = 'Debes aceptar el aviso legal, los términos para negocios y la política de moderación.';
    } elseif (!$socialInputIsValid) {
        $error = 'Revisa los enlaces de redes sociales y el número de WhatsApp.';
    } elseif (!$validSocialUrl($facebookUrl, 'facebook.com') || !$validSocialUrl($instagramUrl, 'instagram.com') || !$validSocialUrl($tiktokUrl, 'tiktok.com')) {
        $error = 'Ingresa enlaces HTTPS válidos de Facebook, Instagram y TikTok.';
    } elseif ($tiktokUrl !== '' && !$tiktokColumnReady) {
        $error = 'Para registrar TikTok, primero debe aplicarse la migración database/migrations/024_business_tiktok.sql.';
    } elseif ($whatsappPhoneInput !== '' && (strlen($whatsappPhone) < 12 || strlen($whatsappPhone) > 15)) {
        $error = 'El WhatsApp debe tener entre 10 y 15 dígitos, incluido el código de país.';
    } elseif (mb_strlen($password, 'UTF-8') < 8 || preg_match('/\p{Lu}/u', $password) !== 1 || preg_match('/\p{Ll}/u', $password) !== 1 || preg_match('/\p{N}/u', $password) !== 1 || preg_match('/[^\p{L}\p{N}\s]/u', $password) !== 1) {
        $error = 'La contraseña debe tener al menos 8 caracteres e incluir una mayúscula, una minúscula, un número y un símbolo.';
    } else {
        $businessHoursJson = json_encode($businessHours, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $savedMediaFiles = [];
        try {
            $connection = Database::getConnection();
            $connection->beginTransaction();
            $userQuery = $connection->prepare("INSERT INTO users (name, email, password_hash, role, status, terms_accepted_at, terms_version) VALUES (:name, :email, :password_hash, 'negocio', 'activo', CURRENT_TIMESTAMP, :terms_version)");
            $userQuery->execute([
                'name' => $name,
                'email' => $email,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'terms_version' => '2026-11-16',
            ]);
            $registeredUserId = (int) $connection->lastInsertId();
            $businessColumns = 'user_id, name, category, municipality, address, phone, description, verification_status, preferred_plan, legal_name, subcategory, neighborhood, postal_code, contact_email, social_url, facebook_url, instagram_url, whatsapp_phone, business_hours, video_path, is_published';
            $businessValues = ':user_id, :name, :category, :municipality, :address, :phone, :description, \'pendiente\', :preferred_plan, :legal_name, :subcategory, :neighborhood, :postal_code, :contact_email, NULL, :facebook_url, :instagram_url, :whatsapp_phone, :business_hours, NULL, 0';
            if ($tiktokColumnReady) {
                $businessColumns .= ', tiktok_url';
                $businessValues .= ', :tiktok_url';
            }
            $businessQuery = $connection->prepare('INSERT INTO businesses (' . $businessColumns . ') VALUES (' . $businessValues . ')');
            $businessParameters = [
                'user_id' => $registeredUserId,
                'name' => $businessName,
                'category' => $category,
                'municipality' => $municipality,
                'address' => $address,
                'phone' => $phone,
                'description' => $description,
                'preferred_plan' => $preferredPlan,
                'legal_name' => $legalName ?: null,
                'subcategory' => $subcategory ?: null,
                'neighborhood' => $neighborhood,
                'postal_code' => $postalCode,
                'contact_email' => $contactEmail,
                'facebook_url' => $facebookUrl ?: null,
                'instagram_url' => $instagramUrl ?: null,
                'whatsapp_phone' => $whatsappPhone ?: null,
                'business_hours' => $businessHoursJson,
            ];
            if ($tiktokColumnReady) {
                $businessParameters['tiktok_url'] = $tiktokUrl ?: null;
            }
            $businessQuery->execute($businessParameters);
            $registeredBusinessId = (int) $connection->lastInsertId();
            if ($photoUploads || $singleMediaUploads) {
                $uploadDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'businesses';
                if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
                    throw new RuntimeException('No fue posible preparar la carpeta de archivos del negocio.');
                }
                $saveMediaUpload = static function (array $upload) use ($uploadDirectory, &$savedMediaFiles): string {
                    $fileName = bin2hex(random_bytes(16)) . '.' . $upload['extension'];
                    $filePath = $uploadDirectory . DIRECTORY_SEPARATOR . $fileName;
                    if (!move_uploaded_file($upload['tmp_name'], $filePath)) {
                        throw new RuntimeException('No fue posible guardar uno de los archivos del negocio.');
                    }
                    $savedMediaFiles[] = $filePath;

                    return 'uploads/businesses/' . $fileName;
                };
                $mediaColumns = [
                    'logo' => 'logo_path',
                    'video' => 'video_path',
                    'menu_pdf' => 'menu_pdf_path',
                ];
                $mediaAssignments = [];
                $mediaParameters = ['business_id' => $registeredBusinessId];
                foreach ($mediaColumns as $fieldName => $columnName) {
                    if (isset($singleMediaUploads[$fieldName])) {
                        $parameter = $fieldName . '_path';
                        $mediaAssignments[] = $columnName . ' = :' . $parameter;
                        $mediaParameters[$parameter] = $saveMediaUpload($singleMediaUploads[$fieldName]);
                    }
                }
                if ($mediaAssignments) {
                    $updateMedia = $connection->prepare('UPDATE businesses SET ' . implode(', ', $mediaAssignments) . ' WHERE id = :business_id');
                    $updateMedia->execute($mediaParameters);
                }
                if ($photoUploads) {
                    $insertPhoto = $connection->prepare('INSERT INTO business_photos (business_id, file_path, display_order, is_cover) VALUES (:business_id, :file_path, :display_order, :is_cover)');
                    foreach ($photoUploads as $index => $photoUpload) {
                        $insertPhoto->execute([
                            'business_id' => $registeredBusinessId,
                            'file_path' => $saveMediaUpload($photoUpload),
                            'display_order' => $index,
                            'is_cover' => (int) ($index === 0),
                        ]);
                    }
                }
            }
            $connection->commit();
        } catch (Throwable $exception) {
            if (isset($connection) && $connection->inTransaction()) {
                $connection->rollBack();
            }
            foreach ($savedMediaFiles as $savedMediaFile) {
                if (is_file($savedMediaFile) && !unlink($savedMediaFile)) {
                    error_log('No fue posible limpiar un archivo de registro tras un fallo: ' . basename($savedMediaFile));
                }
            }
            error_log('No fue posible registrar el negocio: ' . $exception->getMessage());
            $error = 'No fue posible crear la cuenta o guardar los archivos. Verifica los datos e inténtalo de nuevo.';
        }
        if ($error === '') {
            Auth::login(['id' => $registeredUserId, 'name' => $name, 'email' => $email, 'role' => 'negocio']);
            unset($_SESSION['auth_csrf']);
            $_SESSION['business_csrf'] = bin2hex(random_bytes(32));
            $_SESSION['business_notice'] = '¡Cuenta creada automáticamente! Tu negocio queda pendiente de validación. Para recibir las instrucciones y completar el pago, comunícate con Conoce Hidalgo por correo, WhatsApp o Facebook.';
            header('Location: mi-negocio.php');
            exit;
        }
    }
}
?><!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Registrar negocio - <?= $config['app_name']; ?></title>
    <link rel="icon" href="assets/logo-conoce-hidalgo.png" type="image/png">
    <link rel="stylesheet" href="assets/brand.css?v=2">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@700;800&display=swap" rel="stylesheet">
    <style>
        :root { --green:#075c3c; --orange:#d86b24; --ink:#17352c; --muted:#71817d; --lavender:#f7f5ff; --line:#e1e8e4; }
        * { box-sizing:border-box; }
        body { margin:0; color:var(--ink); background:var(--lavender); font-family:'DM Sans',sans-serif; }
        a { color:inherit; text-decoration:none; }
        .topbar { background:#fff; border-bottom:1px solid var(--line); }
        .nav { display:flex; align-items:center; min-height:62px; width:min(1050px,calc(100% - 36px)); margin:auto; }
        .brand { color:var(--green); font-family:'Playfair Display',serif; font-size:1rem; line-height:.85; }
        .brand small { display:block; color:var(--muted); font-family:'DM Sans',sans-serif; font-size:.48rem; font-weight:800; letter-spacing:.2em; text-transform:uppercase; }
        .nav a:last-child { margin-left:auto; color:var(--green); font-size:.72rem; font-weight:800; }
        .wrap { width:min(760px,calc(100% - 36px)); margin:28px auto 50px; }
        .intro { margin-bottom:16px; }
        .eyebrow { display:inline-block; padding:5px 9px; border-radius:12px; color:var(--green); background:#e0f4e9; font-size:.6rem; font-weight:800; }
        h1 { margin:12px 0 7px; color:var(--green); font-size:2rem; letter-spacing:-.04em; }
        .intro p { margin:0; color:var(--muted); font-size:.72rem; }
        .form-card { padding:22px; border:1px solid var(--line); border-radius:8px; background:#fff; }
        .form-card h2 { margin:0 0 14px; color:var(--green-dark); font-size:1rem; }
        .grid { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
        .full { grid-column:1 / -1; }
        label { display:block; margin:0 0 6px; color:var(--ink); font-size:.68rem; font-weight:800; }
        input, textarea, select { width:100%; padding:10px 11px; border:1px solid #d5e1dc; border-radius:5px; color:var(--ink); background:#fff; font:inherit; font-size:.72rem; }
        textarea { min-height:80px; resize:vertical; }
        .hint { margin:14px 0; color:var(--muted); font-size:.65rem; line-height:1.4; }
        .terms-acceptance { display:flex; align-items:flex-start; gap:8px; margin:14px 0; color:var(--ink); font-size:.65rem; line-height:1.5; }
        .terms-acceptance input { flex:0 0 auto; width:15px; height:15px; margin:2px 0 0; accent-color:var(--green); }
        .terms-acceptance a { color:var(--green); font-weight:800; text-decoration:underline; }
        button { padding:11px 15px; border:0; border-radius:5px; color:#fff; background:var(--orange); font:inherit; font-size:.72rem; font-weight:800; cursor:pointer; }
        .error,.success { margin-bottom:14px; padding:10px; border-radius:4px; font-size:.68rem; }
        .error { color:#9a351e; background:#fff0eb; }
        .success { color:var(--green); background:#e5f6eb; }
        @media (max-width:560px) { .grid { grid-template-columns:1fr; } .full { grid-column:auto; } }
    </style>
    <link rel="stylesheet" href="registro.css?v=14">
</head>
<body data-map="<?= htmlspecialchars($config['google_maps']['embed_url'], ENT_QUOTES, 'UTF-8'); ?>">
    <header class="topbar"><div class="nav"><a class="brand" href="index.php"><img class="brand-logo" src="assets/logo-conoce-hidalgo.png" alt="Conoce Hidalgo"></a><a href="login.php">Acceso de administrador</a></div></header>
    <main class="wrap"><div class="intro"><span class="eyebrow">Registro de negocios</span><h1>Incluye tu negocio en la guía.</h1><p>Envía tus datos. El equipo revisará la información antes de publicar el establecimiento.</p></div><section class="form-card"><?php if ($error !== ''): ?><p class="error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?><?php if ($success): ?><p class="success">Solicitud enviada. Tu negocio quedará pendiente de verificación.</p><a href="index.php" style="color:var(--green);font-size:.72rem;font-weight:800;">Volver al inicio</a><?php else: ?><form method="POST" enctype="multipart/form-data"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>"><h2>Datos del responsable</h2><div class="grid"><div><label for="name">Nombre del responsable *</label><input id="name" name="name" required></div><div><label for="email">Correo electrónico *</label><input id="email" name="email" type="email" required></div><div><label for="password">Contraseña *</label><input id="password" name="password" type="password" minlength="8" autocomplete="new-password" aria-describedby="password-requirements" required><small id="password-requirements" class="field-hint">Debe tener al menos 8 caracteres, una mayúscula, una minúscula, un número y un símbolo.</small></div></div><h2 style="margin-top:22px;">Datos del negocio</h2><div class="grid"><div><label for="business_name">Nombre del negocio *</label><input id="business_name" name="business_name" required></div><div><label for="category">Categoría *</label><select id="category" name="category" required><option value="">Selecciona una categoría</option><?php foreach ($businessCategories as $categoryOption): ?><option value="<?= htmlspecialchars($categoryOption, ENT_QUOTES, 'UTF-8'); ?>" <?= ($_POST['category'] ?? '') === $categoryOption ? 'selected' : ''; ?>><?= htmlspecialchars($categoryOption, ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div><div><label for="municipality">Municipio</label><input id="municipality" name="municipality" placeholder="Ej. Pachuca de Soto" required></div><div><label for="phone">Teléfono</label><input id="phone" name="phone"></div><div class="full"><label for="address">Dirección *</label><input id="address" name="address" required></div><div class="full"><label for="description">Descripción</label><textarea id="description" name="description" placeholder="Cuéntanos qué ofrece tu negocio"></textarea></div></div><p class="hint">Al enviar, crearás tu cuenta y tu negocio quedará pendiente de autorización. La contratación tiene una duración mínima de 6 meses. Para realizar el pago y solicitar la autorización, comunícate con nosotros desde el panel de tu negocio.</p><label class="terms-acceptance" for="accept_terms"><input id="accept_terms" name="accept_terms" type="checkbox" value="1" required <?= ($_POST['accept_terms'] ?? '') === '1' ? 'checked' : ''; ?>><span>Declaro que la información proporcionada es verdadera y que soy responsable de mis productos, servicios y promociones. He leído y acepto el <a href="aviso-legal.php" target="_blank" rel="noopener">Aviso Legal y Deslinde de Responsabilidad</a>, los <a href="terminos-negocios.php" target="_blank" rel="noopener">Términos para Negocios</a> y la <a href="sanciones.php" target="_blank" rel="noopener">Política de Moderación y Sanciones</a>.</span></label><button type="submit">Crear cuenta</button></form><?php endif; ?></section></main>
    <script src="registro.js?v=24" defer></script>
</body>
</html>
