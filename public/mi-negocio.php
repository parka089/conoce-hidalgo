<?php
require_once __DIR__ . '/../app/Auth.php';
require_once __DIR__ . '/../app/Database.php';
require_once __DIR__ . '/../app/Billing.php';
require_once __DIR__ . '/../app/Facturama.php';
require_once __DIR__ . '/../app/Consent.php';

use App\Auth;
use App\Billing;
use App\Database;
use App\Facturama;

define('CONOCE_HIDALGO_BUSINESS_PAGE', true);

\App\Consent::requireAcceptance();
$config = include __DIR__ . '/../app/config.php';
Auth::startSession();
Auth::requireRole('negocio');
$user = Auth::user();

if (!isset($_SESSION['business_csrf'])) {
    $_SESSION['business_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['business_csrf'];
$error = '';
$notice = $_SESSION['business_notice'] ?? '';
$billingError = $_SESSION['business_error'] ?? '';
unset($_SESSION['business_notice']);
unset($_SESSION['business_error']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrfToken, $_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Solicitud no válida.');
    }
    if (($_POST['action'] ?? '') === 'logout') {
        Auth::logout();
        header('Location: login.php');
        exit;
    }
}

$connection = Database::getConnection();
$menuPdfColumnCheck = $connection->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'businesses' AND column_name = 'menu_pdf_path'");
$menuPdfColumnCheck->execute();
$menuPdfReady = (bool) $menuPdfColumnCheck->fetchColumn();
$logoColumnCheck = $connection->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'businesses' AND column_name = 'logo_path'");
$logoColumnCheck->execute();
$logoColumnReady = (bool) $logoColumnCheck->fetchColumn();
$tiktokColumnCheck = $connection->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'businesses' AND column_name = 'tiktok_url'");
$tiktokColumnCheck->execute();
$tiktokColumnReady = (bool) $tiktokColumnCheck->fetchColumn();
$businessQuery = $connection->prepare('SELECT * FROM businesses WHERE user_id = :user_id LIMIT 1');
$businessQuery->execute(['user_id' => $user['id']]);
$business = $businessQuery->fetch();

if (!$business) {
    http_response_code(404);
    exit('No encontramos un negocio asociado a esta cuenta.');
}
$businessMenuPdfPath = is_string($business['menu_pdf_path'] ?? null)
    && preg_match('/\Auploads\/businesses\/[a-f0-9]{32}\.pdf\z/', $business['menu_pdf_path'])
    ? $business['menu_pdf_path']
    : null;
$businessLogoPath = is_string($business['logo_path'] ?? null)
    && preg_match('/\Auploads\/businesses\/[a-f0-9]{32}\.(png|jpe?g)\z/', $business['logo_path'])
    && is_file(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $business['logo_path']))
    ? $business['logo_path']
    : null;

$accountQuery = $connection->prepare('SELECT status FROM users WHERE id = :user_id LIMIT 1');
$accountQuery->execute(['user_id' => $user['id']]);
if ($accountQuery->fetchColumn() === 'bloqueado') {
    Auth::logout();
    header('Location: login.php');
    exit;
}

$activeSubscriptionQuery = $connection->prepare("SELECT id, plan_code, start_date, end_date, amount, FLOOR(UNIX_TIMESTAMP(end_date) * 1000) AS end_timestamp_ms FROM subscriptions WHERE business_id = :business_id AND status = 'activa' AND (end_date IS NULL OR end_date > NOW()) ORDER BY created_at DESC, id DESC LIMIT 1");
$activeSubscriptionQuery->execute(['business_id' => $business['id']]);
$activeSubscription = $activeSubscriptionQuery->fetch();
$expiredSubscriptionQuery = $connection->prepare("SELECT id FROM subscriptions WHERE business_id = :business_id AND status = 'activa' AND end_date <= NOW() ORDER BY end_date DESC, id DESC LIMIT 1");
$expiredSubscriptionQuery->execute(['business_id' => $business['id']]);
$subscriptionExpired = !$activeSubscription && (bool) $expiredSubscriptionQuery->fetchColumn();
$subscriptionEndTimestamp = $activeSubscription && $activeSubscription['end_date'] !== null
    ? (int) $activeSubscription['end_timestamp_ms']
    : null;
$previousSubscriptionQuery = $connection->prepare("SELECT id FROM subscriptions WHERE business_id = :business_id AND (status = 'activa' OR end_date IS NOT NULL OR provider_payment_id IS NOT NULL) LIMIT 1");
$previousSubscriptionQuery->execute(['business_id' => $business['id']]);
$hasPreviousSubscription = (bool) $previousSubscriptionQuery->fetchColumn();
$facturamaReady = Facturama::isConfigured();
$subscriptionHistoryQuery = $connection->prepare("
    SELECT s.id, s.plan_code, s.start_date, s.end_date, s.amount, s.provider, s.provider_payment_id,
        (s.provider_payment_id LIKE 'TEST-%') AS is_test_payment,
        i.id AS invoice_id, i.status AS invoice_status, i.cfdi_uuid
    FROM subscriptions s
    LEFT JOIN subscription_invoices i ON i.subscription_id = s.id
    WHERE s.business_id = :business_id
        AND (s.provider_payment_id IS NOT NULL OR s.provider = 'manual')
        AND s.end_date IS NOT NULL
    ORDER BY s.created_at DESC, s.id DESC
");
$subscriptionHistoryQuery->execute(['business_id' => $business['id']]);
$subscriptionHistory = $subscriptionHistoryQuery->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $businessId = (int) $business['id'];

    if ($action === 'update_business_profile') {
        $addressInput = $_POST['address'] ?? null;
        $facebookInput = $_POST['facebook_url'] ?? null;
        $instagramInput = $_POST['instagram_url'] ?? null;
        $tiktokInput = $_POST['tiktok_url'] ?? null;
        $whatsappInput = $_POST['whatsapp_phone'] ?? null;
        $logoFile = $_FILES['logo'] ?? null;
        $logoUpload = null;

        if (!is_string($addressInput) || !is_string($facebookInput) || !is_string($instagramInput) || !is_string($tiktokInput) || !is_string($whatsappInput)) {
            $error = 'Revisa la dirección y los enlaces de redes sociales.';
        } else {
            $address = trim($addressInput);
            $facebookUrl = trim($facebookInput);
            $instagramUrl = trim($instagramInput);
            $tiktokUrl = trim($tiktokInput);
            $whatsappPhoneInput = trim($whatsappInput);
            $whatsappPhone = preg_replace('/\D+/', '', $whatsappPhoneInput);
            if (strlen($whatsappPhone) === 10) {
                $whatsappPhone = '52' . $whatsappPhone;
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

            if ($address === '' || mb_strlen($address, 'UTF-8') > 255
                || mb_strlen($facebookUrl, 'UTF-8') > 255 || mb_strlen($instagramUrl, 'UTF-8') > 255 || mb_strlen($tiktokUrl, 'UTF-8') > 255) {
                $error = 'La dirección es obligatoria y no debe exceder 255 caracteres. Revisa también la longitud de los enlaces.';
            } elseif (!$validSocialUrl($facebookUrl, 'facebook.com') || !$validSocialUrl($instagramUrl, 'instagram.com') || !$validSocialUrl($tiktokUrl, 'tiktok.com')) {
                $error = 'Ingresa enlaces HTTPS válidos de Facebook, Instagram y TikTok.';
            } elseif ($tiktokUrl !== '' && !$tiktokColumnReady) {
                $error = 'Para guardar TikTok, primero debe aplicarse la migración database/migrations/024_business_tiktok.sql.';
            } elseif ($whatsappPhoneInput !== '' && (strlen($whatsappPhone) < 12 || strlen($whatsappPhone) > 15)) {
                $error = 'El WhatsApp debe tener entre 10 y 15 dígitos, incluido el código de país.';
            } elseif (is_array($logoFile) && ($logoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
                && (($logoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                    || !is_string($logoFile['tmp_name'] ?? null)
                    || !is_uploaded_file($logoFile['tmp_name'])
                    || !is_int($logoFile['size'] ?? null)
                    || $logoFile['size'] < 1
                    || $logoFile['size'] > 5 * 1024 * 1024)) {
                $error = 'El logo debe ser JPG, JPEG o PNG válido, pesar máximo 5 MB y cargarse correctamente.';
            } elseif (is_array($logoFile) && ($logoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE && !$logoColumnReady) {
                $error = 'Para cargar un logo, primero debe aplicarse la migración database/migrations/023_business_logo.sql.';
            } else {
                if (is_array($logoFile) && ($logoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $logoMime = (new finfo(FILEINFO_MIME_TYPE))->file($logoFile['tmp_name']);
                    $logoImageInfo = getimagesize($logoFile['tmp_name']);
                    $allowedLogoMime = ['image/jpeg', 'image/png'];
                    if (!in_array($logoMime, $allowedLogoMime, true)
                        || !is_array($logoImageInfo)
                        || !in_array($logoImageInfo['mime'] ?? null, $allowedLogoMime, true)) {
                        $error = 'El logo debe estar en formato JPG, JPEG o PNG.';
                    } else {
                        $logoUpload = $logoFile['tmp_name'];
                        $logoExtension = $logoMime === 'image/png' ? 'png' : 'jpg';
                    }
                }
                $logoPath = null;
                if ($logoUpload !== null) {
                    $uploadDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'businesses';
                    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
                        $error = 'No fue posible preparar el almacenamiento del logo.';
                    } else {
                        $logoFileName = bin2hex(random_bytes(16)) . '.' . $logoExtension;
                        if (!move_uploaded_file($logoUpload, $uploadDirectory . DIRECTORY_SEPARATOR . $logoFileName)) {
                            $error = 'No fue posible guardar el logo del negocio.';
                        } else {
                            $logoPath = 'uploads/businesses/' . $logoFileName;
                        }
                    }
                }
                if ($error === '') {
                    $updateFields = 'address = :address, facebook_url = :facebook_url, instagram_url = :instagram_url, whatsapp_phone = :whatsapp_phone';
                    if ($tiktokColumnReady) {
                        $updateFields .= ', tiktok_url = :tiktok_url';
                    }
                    if ($logoPath !== null) {
                        $updateFields .= ', logo_path = :logo_path';
                    }
                    $updateProfile = $connection->prepare('UPDATE businesses SET ' . $updateFields . ' WHERE id = :business_id AND user_id = :user_id');
                    $updateParameters = [
                        'address' => $address,
                        'facebook_url' => $facebookUrl !== '' ? $facebookUrl : null,
                        'instagram_url' => $instagramUrl !== '' ? $instagramUrl : null,
                        'whatsapp_phone' => $whatsappPhone !== '' ? $whatsappPhone : null,
                        'business_id' => $businessId,
                        'user_id' => $user['id'],
                    ];
                    if ($tiktokColumnReady) {
                        $updateParameters['tiktok_url'] = $tiktokUrl !== '' ? $tiktokUrl : null;
                    }
                    if ($logoPath !== null) {
                        $updateParameters['logo_path'] = $logoPath;
                    }
                    try {
                        $updateProfile->execute($updateParameters);
                    } catch (Throwable $exception) {
                        if ($logoPath !== null) {
                            $newLogoFile = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $logoPath);
                            if (is_file($newLogoFile)) {
                                unlink($newLogoFile);
                            }
                        }
                        throw $exception;
                    }
                    if ($logoPath !== null && is_string($business['logo_path'] ?? null)
                        && preg_match('/\Auploads\/businesses\/[a-f0-9]{32}\.(png|jpe?g)\z/', $business['logo_path'])) {
                        $previousLogoFile = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $business['logo_path']);
                        if (is_file($previousLogoFile)) {
                            unlink($previousLogoFile);
                        }
                    }
                    $_SESSION['business_notice'] = $logoPath !== null
                        ? 'Ficha, redes sociales y logo actualizados.'
                        : 'Dirección y redes sociales actualizadas.';
                    header('Location: mi-negocio.php#perfil');
                    exit;
                }
            }
        }
    } elseif ($action === 'remove_business_logo') {
        if (!$logoColumnReady) {
            $error = 'No se puede eliminar el logo porque falta aplicar la migración database/migrations/023_business_logo.sql.';
        } else {
            $currentLogoPath = is_string($business['logo_path'] ?? null) ? $business['logo_path'] : '';
            if (!preg_match('/\Auploads\/businesses\/[a-f0-9]{32}\.(png|jpe?g)\z/', $currentLogoPath)) {
                $error = 'Este negocio no tiene un logo válido que pueda eliminarse.';
            } else {
                try {
                    $removeLogo = $connection->prepare('UPDATE businesses SET logo_path = NULL WHERE id = :business_id AND user_id = :user_id');
                    $removeLogo->execute([
                        'business_id' => $businessId,
                        'user_id' => $user['id'],
                    ]);
                    if ($removeLogo->rowCount() === 1) {
                        $logoFile = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $currentLogoPath);
                        if (is_file($logoFile)) {
                            unlink($logoFile);
                        }
                        $_SESSION['business_notice'] = 'Logo eliminado.';
                        header('Location: mi-negocio.php#perfil');
                        exit;
                    }
                    $error = 'No fue posible eliminar el logo del negocio.';
                } catch (Throwable $exception) {
                    error_log('No fue posible eliminar el logo del negocio ' . $businessId . ': ' . $exception->getMessage());
                    $error = 'No fue posible eliminar el logo. Inténtalo de nuevo.';
                }
            }
        }
    } elseif ($action === 'generate_subscription_invoice') {
        $subscriptionId = filter_var($_POST['subscription_id'] ?? null, FILTER_VALIDATE_INT);
        $receiver = [
            'rfc' => strtoupper(trim((string) ($_POST['receiver_rfc'] ?? ''))),
            'name' => trim((string) ($_POST['receiver_name'] ?? '')),
            'regime' => (string) ($_POST['receiver_regime'] ?? ''),
            'postal_code' => trim((string) ($_POST['receiver_postal_code'] ?? '')),
            'cfdi_use' => (string) ($_POST['receiver_cfdi_use'] ?? ''),
            'email' => trim((string) ($_POST['receiver_email'] ?? '')),
        ];
        $paymentForm = (string) ($_POST['payment_form'] ?? '');
        $validRegimes = ['601', '603', '605', '606', '607', '608', '610', '611', '612', '614', '615', '616', '620', '621', '622', '623', '624', '625', '626'];
        $validCfdiUses = ['G01', 'G02', 'G03', 'I01', 'I02', 'I03', 'I04', 'I05', 'I06', 'I07', 'I08', 'D01', 'D02', 'D03', 'D04', 'D05', 'D06', 'D07', 'D08', 'D09', 'D10', 'S01', 'CP01', 'CN01'];
        $validPaymentForms = ['01', '02', '03', '04', '05', '06', '08', '12', '13', '14', '15', '17', '23', '24', '25', '26', '27', '28', '29', '30', '31'];
        if ($subscriptionId === false || $subscriptionId < 1
            || !preg_match('/^[A-Z&Ñ]{3,4}[0-9]{6}[A-Z0-9]{3}$/', $receiver['rfc'])
            || $receiver['name'] === '' || mb_strlen($receiver['name'], 'UTF-8') > 150
            || !in_array($receiver['regime'], $validRegimes, true)
            || !preg_match('/^[0-9]{5}$/', $receiver['postal_code'])
            || !in_array($receiver['cfdi_use'], $validCfdiUses, true)
            || !filter_var($receiver['email'], FILTER_VALIDATE_EMAIL)
            || mb_strlen($receiver['email'], 'UTF-8') > 150
            || !in_array($paymentForm, $validPaymentForms, true)) {
            $error = 'Revisa los datos fiscales y la forma de pago seleccionada.';
        } elseif (!$facturamaReady) {
            $error = 'La emisión de CFDI todavía no está configurada. Contacta al administrador.';
        } else {
            try {
                $connection->beginTransaction();
                $paidSubscriptionQuery = $connection->prepare("
                    SELECT s.id, s.amount, s.plan_code, s.provider_payment_id, s.end_date
                    FROM subscriptions s
                    WHERE s.id = :subscription_id AND s.business_id = :business_id
                        AND s.provider_payment_id IS NOT NULL
                        AND s.provider_payment_id NOT LIKE 'TEST-%'
                        AND s.end_date IS NOT NULL
                    FOR UPDATE
                ");
                $paidSubscriptionQuery->execute([
                    'subscription_id' => $subscriptionId,
                    'business_id' => $businessId,
                ]);
                $paidSubscription = $paidSubscriptionQuery->fetch();
                if (!$paidSubscription) {
                    throw new RuntimeException('No encontramos un pago elegible para facturar en este negocio.');
                }

                $invoiceQuery = $connection->prepare('SELECT id, status FROM subscription_invoices WHERE subscription_id = :subscription_id LIMIT 1 FOR UPDATE');
                $invoiceQuery->execute(['subscription_id' => $subscriptionId]);
                $existingInvoice = $invoiceQuery->fetch();
                if ($existingInvoice && $existingInvoice['status'] !== 'error') {
                    throw new RuntimeException('Este pago ya tiene una solicitud de factura en proceso o timbrada.');
                }
                if ($existingInvoice) {
                    $saveInvoice = $connection->prepare("UPDATE subscription_invoices SET status = 'generando', receiver_rfc = :receiver_rfc, receiver_name = :receiver_name, receiver_regime = :receiver_regime, receiver_postal_code = :receiver_postal_code, receiver_cfdi_use = :receiver_cfdi_use, receiver_email = :receiver_email, payment_form = :payment_form, error_message = NULL WHERE id = :invoice_id");
                    $saveInvoice->execute($receiver + [
                        'payment_form' => $paymentForm,
                        'invoice_id' => $existingInvoice['id'],
                    ]);
                    $invoiceId = (int) $existingInvoice['id'];
                } else {
                    $saveInvoice = $connection->prepare("INSERT INTO subscription_invoices (subscription_id, status, receiver_rfc, receiver_name, receiver_regime, receiver_postal_code, receiver_cfdi_use, receiver_email, payment_form) VALUES (:subscription_id, 'generando', :receiver_rfc, :receiver_name, :receiver_regime, :receiver_postal_code, :receiver_cfdi_use, :receiver_email, :payment_form)");
                    $saveInvoice->execute($receiver + [
                        'subscription_id' => $subscriptionId,
                        'payment_form' => $paymentForm,
                    ]);
                    $invoiceId = (int) $connection->lastInsertId();
                }
                $connection->commit();

                $totalCents = (int) round((float) $paidSubscription['amount'] * 100);
                $subtotalCents = (int) round($totalCents / 1.16);
                $taxCents = $totalCents - $subtotalCents;
                $facturamaResponse = Facturama::issueSubscriptionInvoice(
                    $receiver,
                    $paidSubscription,
                    $paymentForm,
                    $subtotalCents,
                    $taxCents
                );
                $markInvoiceIssued = $connection->prepare("UPDATE subscription_invoices SET status = 'timbrada', facturama_id = :facturama_id, cfdi_uuid = :cfdi_uuid, error_message = NULL WHERE id = :invoice_id AND status = 'generando'");
                $markInvoiceIssued->execute([
                    'facturama_id' => $facturamaResponse['Id'],
                    'cfdi_uuid' => $facturamaResponse['Uuid'],
                    'invoice_id' => $invoiceId,
                ]);
                $_SESSION['business_notice'] = 'Tu CFDI fue timbrado por Facturama.';
                header('Location: mi-negocio.php#suscripcion');
                exit;
            } catch (Throwable $exception) {
                if ($connection->inTransaction()) {
                    $connection->rollBack();
                }
                error_log('No fue posible emitir el CFDI de la suscripción ' . (int) $subscriptionId . ': ' . $exception->getMessage());
                if (isset($invoiceId)) {
                    $invoiceStatus = $exception->getCode() >= 400 && $exception->getCode() < 500 ? 'error' : 'incierta';
                    $failedInvoice = $connection->prepare('UPDATE subscription_invoices SET status = :status, error_message = :error_message WHERE id = :invoice_id AND status = \'generando\'');
                    $failedInvoice->execute([
                        'status' => $invoiceStatus,
                        'error_message' => $invoiceStatus === 'error' ? mb_substr($exception->getMessage(), 0, 500, 'UTF-8') : 'El proveedor no confirmó el resultado. Verifica la factura antes de volver a intentarlo.',
                        'invoice_id' => $invoiceId,
                    ]);
                }
                $_SESSION['business_error'] = $exception->getMessage();
                header('Location: mi-negocio.php#suscripcion');
                exit;
            }
        }
    } elseif (in_array($action, ['add_business_photos', 'replace_business_photo', 'set_business_cover', 'move_business_photo', 'delete_business_photo'], true)) {
        $resolveBusinessPhotoPath = static function (string $photoPath): ?string {
            if (!str_starts_with($photoPath, 'uploads/businesses/')) {
                return null;
            }
            $uploadDirectory = realpath(__DIR__ . '/uploads/businesses');
            $resolvedPath = realpath(__DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $photoPath));
            if ($uploadDirectory === false || $resolvedPath === false || !str_starts_with($resolvedPath, $uploadDirectory . DIRECTORY_SEPARATOR)) {
                return null;
            }

            return $resolvedPath;
        };
        $removeBusinessPhotoFile = static function (string $photoPath) use ($resolveBusinessPhotoPath): bool {
            $resolvedPath = $resolveBusinessPhotoPath($photoPath);
            if ($resolvedPath === null) {
                return false;
            }

            return !is_file($resolvedPath) || unlink($resolvedPath);
        };
        $photoId = filter_var($_POST['photo_id'] ?? null, FILTER_VALIDATE_INT);

        if ($action === 'add_business_photos') {
            $photoFiles = $_FILES['photos'] ?? null;
            $validPhotos = [];
            if (!is_array($photoFiles) || !is_array($photoFiles['name'] ?? null) || !is_array($photoFiles['error'] ?? null) || !is_array($photoFiles['size'] ?? null) || !is_array($photoFiles['tmp_name'] ?? null)) {
                $error = 'Selecciona al menos una foto válida para subir.';
            } else {
                $photoCountQuery = $connection->prepare('SELECT COUNT(*) FROM business_photos WHERE business_id = :business_id');
                $photoCountQuery->execute(['business_id' => $businessId]);
                $currentPhotoCount = (int) $photoCountQuery->fetchColumn();
                $mimeExtensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                $fileInfo = new finfo(FILEINFO_MIME_TYPE);
                foreach ($photoFiles['name'] as $index => $fileName) {
                    $uploadError = $photoFiles['error'][$index] ?? UPLOAD_ERR_NO_FILE;
                    if ($fileName === '' || $uploadError === UPLOAD_ERR_NO_FILE) {
                        continue;
                    }
                    if ($uploadError !== UPLOAD_ERR_OK || ($photoFiles['size'][$index] ?? 0) > 5 * 1024 * 1024) {
                        $error = 'Cada fotografía debe pesar máximo 5 MB y cargarse correctamente.';
                        break;
                    }
                    $mimeType = $fileInfo->file($photoFiles['tmp_name'][$index]);
                    if (!isset($mimeExtensions[$mimeType])) {
                        $error = 'Las fotografías deben ser JPG, PNG o WEBP.';
                        break;
                    }
                    $validPhotos[] = [
                        'tmp_name' => $photoFiles['tmp_name'][$index],
                        'extension' => $mimeExtensions[$mimeType],
                    ];
                }
                if ($error === '' && !$validPhotos) {
                    $error = 'Selecciona al menos una foto para subir.';
                } elseif ($error === '' && $currentPhotoCount + count($validPhotos) > 15) {
                    $error = 'Tu negocio puede tener un máximo de 15 fotos.';
                }
            }

            if ($error === '') {
                $savedPhotoPaths = [];
                try {
                    $uploadDirectory = __DIR__ . '/uploads/businesses';
                    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
                        throw new RuntimeException('No fue posible preparar el almacenamiento de fotos.');
                    }
                    $maxOrderQuery = $connection->prepare('SELECT COALESCE(MAX(display_order), -1) FROM business_photos WHERE business_id = :business_id');
                    $maxOrderQuery->execute(['business_id' => $businessId]);
                    $nextOrder = (int) $maxOrderQuery->fetchColumn() + 1;
                    $coverCountQuery = $connection->prepare('SELECT COUNT(*) FROM business_photos WHERE business_id = :business_id AND is_cover = 1');
                    $coverCountQuery->execute(['business_id' => $businessId]);
                    $needsCover = (int) $coverCountQuery->fetchColumn() === 0;
                    $insertPhoto = $connection->prepare('INSERT INTO business_photos (business_id, file_path, display_order, is_cover) VALUES (:business_id, :file_path, :display_order, :is_cover)');
                    $connection->beginTransaction();
                    foreach ($validPhotos as $offset => $photo) {
                        $fileName = bin2hex(random_bytes(16)) . '.' . $photo['extension'];
                        if (!move_uploaded_file($photo['tmp_name'], $uploadDirectory . DIRECTORY_SEPARATOR . $fileName)) {
                            throw new RuntimeException('No fue posible guardar una de las fotos.');
                        }
                        $photoPath = 'uploads/businesses/' . $fileName;
                        $savedPhotoPaths[] = $photoPath;
                        $insertPhoto->execute([
                            'business_id' => $businessId,
                            'file_path' => $photoPath,
                            'display_order' => $nextOrder + $offset,
                            'is_cover' => (int) ($needsCover && $offset === 0),
                        ]);
                    }
                    $connection->commit();
                    $_SESSION['business_notice'] = 'Fotos agregadas a la galería.';
                    header('Location: mi-negocio.php#galeria');
                    exit;
                } catch (Throwable $exception) {
                    if ($connection->inTransaction()) {
                        $connection->rollBack();
                    }
                    foreach ($savedPhotoPaths as $savedPhotoPath) {
                        if (!$removeBusinessPhotoFile($savedPhotoPath)) {
                            error_log('No fue posible limpiar una foto tras un fallo al subirla: ' . basename($savedPhotoPath));
                        }
                    }
                    error_log('No fue posible agregar fotos al negocio ' . $businessId . ': ' . $exception->getMessage());
                    $error = 'No fue posible guardar las fotos. Inténtalo de nuevo.';
                }
            }
        } elseif ($action === 'replace_business_photo') {
            $photoQuery = $connection->prepare('SELECT id, file_path FROM business_photos WHERE id = :photo_id AND business_id = :business_id LIMIT 1');
            $photoQuery->execute(['photo_id' => $photoId, 'business_id' => $businessId]);
            $ownedPhoto = $photoId === false ? false : $photoQuery->fetch();
            $photoFile = $_FILES['photo'] ?? null;
            if ($photoId === false || $photoId < 1 || !$ownedPhoto) {
                $error = 'No encontramos esa foto en la galería de tu negocio.';
            } elseif (!is_array($photoFile) || ($photoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || ($photoFile['size'] ?? 0) > 5 * 1024 * 1024) {
                $error = 'Selecciona una foto válida de hasta 5 MB para reemplazar la imagen.';
            } else {
                $mimeExtensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($photoFile['tmp_name']);
                if (!isset($mimeExtensions[$mimeType])) {
                    $error = 'La foto debe estar en formato JPG, PNG o WEBP.';
                } else {
                    $uploadDirectory = __DIR__ . '/uploads/businesses';
                    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
                        $error = 'No fue posible preparar el almacenamiento de fotos.';
                    } else {
                        $fileName = bin2hex(random_bytes(16)) . '.' . $mimeExtensions[$mimeType];
                        $newPhotoPath = 'uploads/businesses/' . $fileName;
                        if (!move_uploaded_file($photoFile['tmp_name'], $uploadDirectory . DIRECTORY_SEPARATOR . $fileName)) {
                            $error = 'No fue posible guardar la nueva foto.';
                        } else {
                            try {
                                $replacePhoto = $connection->prepare('UPDATE business_photos SET file_path = :file_path WHERE id = :photo_id AND business_id = :business_id');
                                $replacePhoto->execute(['file_path' => $newPhotoPath, 'photo_id' => $photoId, 'business_id' => $businessId]);
                                if ($replacePhoto->rowCount() !== 1) {
                                    throw new RuntimeException('La foto dejó de pertenecer al negocio durante la actualización.');
                                }
                                $_SESSION['business_notice'] = 'Foto actualizada.';
                                if (!$removeBusinessPhotoFile($ownedPhoto['file_path'])) {
                                    error_log('No fue posible eliminar el archivo anterior al reemplazar una foto del negocio ' . $businessId . ': ' . basename($ownedPhoto['file_path']));
                                    $_SESSION['business_notice'] .= ' No se pudo eliminar el archivo anterior.';
                                }
                                header('Location: mi-negocio.php#galeria');
                                exit;
                            } catch (Throwable $exception) {
                                if (!$removeBusinessPhotoFile($newPhotoPath)) {
                                    error_log('No fue posible limpiar una foto tras un fallo al reemplazarla: ' . basename($newPhotoPath));
                                }
                                error_log('No fue posible reemplazar una foto del negocio ' . $businessId . ': ' . $exception->getMessage());
                                $error = 'No fue posible actualizar la foto. Inténtalo de nuevo.';
                            }
                        }
                    }
                }
            }
        } elseif ($action === 'set_business_cover') {
            $connection->beginTransaction();
            $photoQuery = $connection->prepare('SELECT id FROM business_photos WHERE id = :photo_id AND business_id = :business_id LIMIT 1 FOR UPDATE');
            $photoQuery->execute(['photo_id' => $photoId, 'business_id' => $businessId]);
            if ($photoId === false || $photoId < 1 || !$photoQuery->fetchColumn()) {
                $connection->rollBack();
                $error = 'No encontramos esa foto en la galería de tu negocio.';
            } else {
                $clearCover = $connection->prepare('UPDATE business_photos SET is_cover = 0 WHERE business_id = :business_id');
                $clearCover->execute(['business_id' => $businessId]);
                $setCover = $connection->prepare('UPDATE business_photos SET is_cover = 1 WHERE id = :photo_id AND business_id = :business_id');
                $setCover->execute(['photo_id' => $photoId, 'business_id' => $businessId]);
                $connection->commit();
                $_SESSION['business_notice'] = 'Foto de portada actualizada.';
                header('Location: mi-negocio.php#galeria');
                exit;
            }
        } elseif ($action === 'move_business_photo') {
            $direction = $_POST['direction'] ?? '';
            $connection->beginTransaction();
            $photoQuery = $connection->prepare('SELECT id, display_order FROM business_photos WHERE business_id = :business_id ORDER BY display_order, id FOR UPDATE');
            $photoQuery->execute(['business_id' => $businessId]);
            $orderedPhotos = $photoQuery->fetchAll();
            $photoPosition = false;
            foreach ($orderedPhotos as $position => $orderedPhoto) {
                if ((int) $orderedPhoto['id'] === $photoId) {
                    $photoPosition = $position;
                    break;
                }
            }
            $targetPosition = $direction === 'up' ? $photoPosition - 1 : $photoPosition + 1;
            if ($photoId === false || $photoId < 1 || $photoPosition === false || !isset($orderedPhotos[$targetPosition])) {
                $connection->rollBack();
                $error = 'No se pudo cambiar el orden de la foto seleccionada.';
            } else {
                $movingPhoto = $orderedPhotos[$photoPosition];
                $targetPhoto = $orderedPhotos[$targetPosition];
                $swapOrder = $connection->prepare('UPDATE business_photos SET display_order = CASE id WHEN :moving_id THEN :target_order WHEN :target_id THEN :moving_order END WHERE business_id = :business_id AND id IN (:moving_id_filter, :target_id_filter)');
                $swapOrder->execute([
                    'moving_id' => $movingPhoto['id'],
                    'target_order' => $targetPhoto['display_order'],
                    'target_id' => $targetPhoto['id'],
                    'moving_order' => $movingPhoto['display_order'],
                    'business_id' => $businessId,
                    'moving_id_filter' => $movingPhoto['id'],
                    'target_id_filter' => $targetPhoto['id'],
                ]);
                $connection->commit();
                $_SESSION['business_notice'] = 'Orden de las fotos actualizado.';
                header('Location: mi-negocio.php#galeria');
                exit;
            }
        } elseif ($action === 'delete_business_photo') {
            $photoQuery = $connection->prepare('SELECT id, file_path, is_cover FROM business_photos WHERE id = :photo_id AND business_id = :business_id LIMIT 1');
            $photoQuery->execute(['photo_id' => $photoId, 'business_id' => $businessId]);
            $ownedPhoto = $photoId === false ? false : $photoQuery->fetch();
            if ($photoId === false || $photoId < 1 || !$ownedPhoto) {
                $error = 'No encontramos esa foto en la galería de tu negocio.';
            } else {
                $connection->beginTransaction();
                $deletePhoto = $connection->prepare('DELETE FROM business_photos WHERE id = :photo_id AND business_id = :business_id');
                $deletePhoto->execute(['photo_id' => $photoId, 'business_id' => $businessId]);
                if ($ownedPhoto['is_cover']) {
                    $nextCoverQuery = $connection->prepare('SELECT id FROM business_photos WHERE business_id = :business_id ORDER BY display_order, id LIMIT 1');
                    $nextCoverQuery->execute(['business_id' => $businessId]);
                    $nextCoverId = $nextCoverQuery->fetchColumn();
                    if ($nextCoverId) {
                        $setNextCover = $connection->prepare('UPDATE business_photos SET is_cover = 1 WHERE id = :photo_id AND business_id = :business_id');
                        $setNextCover->execute(['photo_id' => $nextCoverId, 'business_id' => $businessId]);
                    }
                }
                $connection->commit();
                $_SESSION['business_notice'] = 'Foto eliminada de la galería.';
                if (!$removeBusinessPhotoFile($ownedPhoto['file_path'])) {
                    error_log('No fue posible eliminar el archivo de una foto borrada del negocio ' . $businessId . ': ' . basename($ownedPhoto['file_path']));
                    $_SESSION['business_notice'] .= ' No se pudo borrar el archivo guardado.';
                }
                header('Location: mi-negocio.php#galeria');
                exit;
            }
        }
    } elseif ($action === 'toggle_comments') {
        $requestedCommentsEnabled = $_POST['comments_enabled'] ?? null;
        if (!is_string($requestedCommentsEnabled) || !in_array($requestedCommentsEnabled, ['0', '1'], true)) {
            $error = 'Selecciona una opción válida para los comentarios de tu negocio.';
        } else {
            $commentsEnabled = $requestedCommentsEnabled === '1';
            $updateComments = $connection->prepare('UPDATE businesses SET comments_enabled = :comments_enabled WHERE id = :business_id AND user_id = :user_id');
            $updateComments->execute([
                'comments_enabled' => (int) $commentsEnabled,
                'business_id' => $businessId,
                'user_id' => $user['id'],
            ]);
            $_SESSION['business_notice'] = $commentsEnabled
                ? 'Los clientes ya pueden publicar comentarios en tu negocio.'
                : 'Se desactivaron los nuevos comentarios de tu negocio. Las reseñas existentes siguen visibles.';
            header('Location: mi-negocio.php#comentarios-control');
            exit;
        }
    } elseif ($action === 'delete_review_comment') {
        $reviewId = filter_var($_POST['review_id'] ?? null, FILTER_VALIDATE_INT);
        if ($reviewId === false || $reviewId < 1) {
            $error = 'Selecciona un comentario válido para eliminar.';
        } else {
            try {
                $connection->beginTransaction();
                $removeComment = $connection->prepare("UPDATE reviews SET comment = NULL WHERE id = :review_id AND business_id = :business_id AND comment IS NOT NULL AND comment <> ''");
                $removeComment->execute(['review_id' => $reviewId, 'business_id' => $businessId]);
                if ($removeComment->rowCount() !== 1) {
                    $connection->rollBack();
                    $error = 'No encontramos un comentario activo de tu negocio con ese identificador.';
                } else {
                    $removeCommentLikes = $connection->prepare('DELETE FROM review_likes WHERE review_id = :review_id');
                    $removeCommentLikes->execute(['review_id' => $reviewId]);
                    $connection->commit();
                    $_SESSION['business_notice'] = 'Comentario eliminado.';
                    header('Location: mi-negocio.php#comentarios');
                    exit;
                }
            } catch (Throwable $exception) {
                if ($connection->inTransaction()) {
                    $connection->rollBack();
                }
                error_log('No fue posible eliminar el comentario ' . $reviewId . ' del negocio ' . $businessId . ': ' . $exception->getMessage());
                $error = 'No fue posible eliminar el comentario. Inténtalo de nuevo.';
            }
        }
    } elseif (in_array($action, ['upload_menu_pdf', 'delete_menu_pdf'], true) && !$menuPdfReady) {
        $error = 'No se pudo guardar el menú PDF porque falta aplicar la migración database/migrations/021_business_menu_pdf.sql.';
    } elseif ($action === 'moderate_review') {
        $reviewId = filter_var($_POST['review_id'] ?? null, FILTER_VALIDATE_INT);
        $moderationStatus = $_POST['moderation_status'] ?? '';
        if ($reviewId === false || $reviewId < 1 || !in_array($moderationStatus, ['aprobado', 'rechazado'], true)) {
            $error = 'Selecciona una reseña y una acción válida.';
        } else {
            $moderateReview = $connection->prepare("UPDATE reviews SET moderation_status = :moderation_status WHERE id = :review_id AND business_id = :business_id AND moderation_status = 'pendiente'");
            $moderateReview->execute([
                'moderation_status' => $moderationStatus,
                'review_id' => $reviewId,
                'business_id' => $business['id'],
            ]);
            if ($moderateReview->rowCount() !== 1) {
                $error = 'La reseña ya fue revisada o no pertenece a tu negocio.';
            } else {
                $_SESSION['business_notice'] = $moderationStatus === 'aprobado' ? 'Reseña aprobada y publicada.' : 'Reseña rechazada.';
                header('Location: mi-negocio.php#comentarios');
                exit;
            }
        }
    } elseif (in_array($action, ['toggle_publication', 'create_coupon', 'create_announcement', 'toggle_announcement', 'toggle_coupon', 'delete_coupon', 'delete_announcement', 'reply_review'], true) && !$activeSubscription) {
        $error = 'Activa un plan para administrar tu negocio.';
    } elseif ($action === 'toggle_publication') {
        $shouldPublish = !$business['is_published'];
        if ($shouldPublish && $business['verification_status'] !== 'aprobado') {
            $error = 'La ficha podrá publicarse después de que el equipo apruebe la verificación presencial.';
        } else {
            $update = $connection->prepare('UPDATE businesses SET is_published = :is_published WHERE id = :business_id AND user_id = :user_id');
            $update->execute(['is_published' => (int) $shouldPublish, 'business_id' => $businessId, 'user_id' => $user['id']]);
            $_SESSION['business_notice'] = $shouldPublish ? 'Tu negocio ya está publicado en la guía.' : 'La publicación de tu negocio está pausada.';
            header('Location: mi-negocio.php');
            exit;
        }
    } elseif ($action === 'upload_menu_pdf') {
        $menuPdf = $_FILES['menu_pdf'] ?? null;
        $menuPdfError = is_array($menuPdf) ? ($menuPdf['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        $menuPdfTmpName = is_array($menuPdf) ? ($menuPdf['tmp_name'] ?? null) : null;
        $menuPdfSize = is_array($menuPdf) ? ($menuPdf['size'] ?? null) : null;
        if ($menuPdfError === UPLOAD_ERR_NO_FILE) {
            $error = 'Selecciona un archivo PDF para subir.';
        } elseif ($menuPdfError !== UPLOAD_ERR_OK || !is_string($menuPdfTmpName) || !is_uploaded_file($menuPdfTmpName)
            || !is_int($menuPdfSize) || $menuPdfSize < 1 || $menuPdfSize > 10 * 1024 * 1024) {
            $error = 'El menú debe ser un PDF válido de máximo 10 MB.';
        } elseif ((new finfo(FILEINFO_MIME_TYPE))->file($menuPdfTmpName) !== 'application/pdf'
            || file_get_contents($menuPdfTmpName, false, null, 0, 5) !== '%PDF-') {
            $error = 'El archivo seleccionado no es un PDF válido.';
        } else {
            $uploadDirectory = __DIR__ . '/uploads/businesses';
            if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
                $error = 'No fue posible preparar la carpeta para guardar el menú PDF.';
            } else {
                $newMenuPdfPath = 'uploads/businesses/' . bin2hex(random_bytes(16)) . '.pdf';
                if (!move_uploaded_file($menuPdfTmpName, __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $newMenuPdfPath))) {
                    $error = 'No fue posible guardar el menú PDF. Inténtalo de nuevo.';
                } else {
                    try {
                        $updateMenuPdf = $connection->prepare('UPDATE businesses SET menu_pdf_path = :menu_pdf_path WHERE id = :business_id AND user_id = :user_id');
                        $updateMenuPdf->execute([
                            'menu_pdf_path' => $newMenuPdfPath,
                            'business_id' => $businessId,
                            'user_id' => $user['id'],
                        ]);
                        $oldMenuPdfPath = $business['menu_pdf_path'] ?? '';
                        if ($oldMenuPdfPath !== '' && str_starts_with($oldMenuPdfPath, 'uploads/businesses/')) {
                            $oldMenuPdfFile = realpath(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $oldMenuPdfPath));
                            $businessUploadsDirectory = realpath(__DIR__ . '/uploads/businesses');
                            if ($oldMenuPdfFile !== false && $businessUploadsDirectory !== false
                                && str_starts_with($oldMenuPdfFile, $businessUploadsDirectory . DIRECTORY_SEPARATOR)
                                && is_file($oldMenuPdfFile) && !unlink($oldMenuPdfFile)) {
                                error_log('No fue posible eliminar el menú PDF reemplazado del negocio ' . $businessId . '.');
                            }
                        }
                        $_SESSION['business_notice'] = 'Menú PDF actualizado.';
                        header('Location: mi-negocio.php#menu');
                        exit;
                    } catch (Throwable $exception) {
                        if (is_file(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $newMenuPdfPath))
                            && !unlink(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $newMenuPdfPath))) {
                            error_log('No fue posible limpiar un menú PDF tras un fallo al guardarlo para el negocio ' . $businessId . '.');
                        }
                        error_log('No fue posible guardar el menú PDF del negocio ' . $businessId . ': ' . $exception->getMessage());
                        $error = 'No fue posible guardar el menú PDF. Inténtalo de nuevo.';
                    }
                }
            }
        }
    } elseif ($action === 'delete_menu_pdf') {
        $oldMenuPdfPath = $business['menu_pdf_path'] ?? '';
        $deleteMenuPdf = $connection->prepare('UPDATE businesses SET menu_pdf_path = NULL WHERE id = :business_id AND user_id = :user_id');
        $deleteMenuPdf->execute(['business_id' => $businessId, 'user_id' => $user['id']]);
        if ($oldMenuPdfPath !== '' && str_starts_with($oldMenuPdfPath, 'uploads/businesses/')) {
            $oldMenuPdfFile = realpath(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $oldMenuPdfPath));
            $businessUploadsDirectory = realpath(__DIR__ . '/uploads/businesses');
            if ($oldMenuPdfFile !== false && $businessUploadsDirectory !== false
                && str_starts_with($oldMenuPdfFile, $businessUploadsDirectory . DIRECTORY_SEPARATOR)
                && is_file($oldMenuPdfFile) && !unlink($oldMenuPdfFile)) {
                error_log('No fue posible eliminar el menú PDF del negocio ' . $businessId . '.');
            }
        }
        $_SESSION['business_notice'] = 'Menú PDF eliminado.';
        header('Location: mi-negocio.php#menu');
        exit;
    } elseif ($action === 'create_coupon') {
        $title = trim($_POST['title'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $discount = filter_var($_POST['discount_value'] ?? null, FILTER_VALIDATE_FLOAT);
        $limit = filter_var($_POST['redemption_limit'] ?? null, FILTER_VALIDATE_INT);
        $validFrom = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $_POST['valid_from'] ?? '');
        $validUntil = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $_POST['valid_until'] ?? '');
        $nowMinute = (new DateTimeImmutable('now'))->setTime((int) date('G'), (int) date('i'));
        $validDatesParsed = $validFrom !== false && $validUntil !== false;
        $validDatesNotPast = $validDatesParsed && $validFrom >= $nowMinute && $validUntil >= $nowMinute;

        if ($title === '' || $description === '' || $discount === false || $discount <= 0 || $discount > 100 || $limit === false || $limit < 0) {
            $error = 'Revisa el título, descripción y porcentaje de descuento (mayor que 0 y hasta 100%), además del límite de canjes.';
        } elseif (!$validDatesParsed || !$validDatesNotPast || $validUntil <= $validFrom) {
            $error = 'Indica fechas desde hoy en adelante; la fecha de término debe ser posterior al inicio.';
        } else {
            $couponStatus = $business['verification_status'] === 'aprobado' && $business['is_published'] ? 'activo' : 'inactivo';
            $insert = $connection->prepare('INSERT INTO coupons (business_id, title, description, discount_value, valid_from, valid_until, redemption_limit, status) VALUES (:business_id, :title, :description, :discount_value, :valid_from, :valid_until, :redemption_limit, :status)');
            $insert->execute([
                'business_id' => $businessId,
                'title' => $title,
                'description' => $description,
                'discount_value' => $discount,
                'valid_from' => $validFrom->format('Y-m-d H:i:s'),
                'valid_until' => $validUntil->format('Y-m-d H:i:s'),
                'redemption_limit' => $limit,
                'status' => $couponStatus,
            ]);
            $_SESSION['business_notice'] = $couponStatus === 'activo' ? 'Promoción creada.' : 'Promoción guardada. Se activará al aprobarse tu negocio.';
            header('Location: mi-negocio.php#cupones');
            exit;
        }
    } elseif ($action === 'create_announcement') {
        $title = trim($_POST['announcement_title'] ?? '');
        $content = trim($_POST['announcement_content'] ?? '');
        $startsAt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $_POST['starts_at'] ?? '');
        $endsAt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $_POST['ends_at'] ?? '');
        $nowMinute = (new DateTimeImmutable('now'))->setTime((int) date('G'), (int) date('i'));
        $datesParsed = $startsAt !== false && $endsAt !== false;
        $datesNotPast = $datesParsed && $startsAt >= $nowMinute && $endsAt >= $nowMinute;

        if ($title === '' || $content === '') {
            $error = 'Escribe el título y el contenido del anuncio.';
        } elseif (!$datesParsed || !$datesNotPast || $endsAt <= $startsAt) {
            $error = 'Indica fechas desde hoy en adelante; el término debe ser posterior al inicio.';
        } else {
            $announcementStatus = $business['verification_status'] === 'aprobado' && $business['is_published'] ? 'activo' : 'inactivo';
            $insert = $connection->prepare('INSERT INTO business_announcements (business_id, title, content, starts_at, ends_at, status) VALUES (:business_id, :title, :content, :starts_at, :ends_at, :status)');
            $insert->execute([
                'business_id' => $businessId,
                'title' => $title,
                'content' => $content,
                'starts_at' => $startsAt->format('Y-m-d H:i:s'),
                'ends_at' => $endsAt->format('Y-m-d H:i:s'),
                'status' => $announcementStatus,
            ]);
            $_SESSION['business_notice'] = $announcementStatus === 'activo' ? 'Anuncio publicado.' : 'Anuncio guardado como pausado. Se podrá activar cuando el negocio esté verificado y publicado.';
            header('Location: mi-negocio.php#anuncios');
            exit;
        }
    } elseif ($action === 'toggle_announcement') {
        $announcementId = filter_var($_POST['announcement_id'] ?? null, FILTER_VALIDATE_INT);
        $requestedStatus = ($_POST['status'] ?? '') === 'activo' ? 'activo' : 'inactivo';
        if ($announcementId === false) {
            $error = 'No se encontró el anuncio seleccionado.';
        } elseif ($requestedStatus === 'activo' && ($business['verification_status'] !== 'aprobado' || !$business['is_published'])) {
            $error = 'Publica el negocio después de su verificación para activar anuncios.';
        } else {
            $update = $connection->prepare('UPDATE business_announcements SET status = :status WHERE id = :announcement_id AND business_id = :business_id');
            $update->execute(['status' => $requestedStatus, 'announcement_id' => $announcementId, 'business_id' => $businessId]);
            $_SESSION['business_notice'] = $requestedStatus === 'activo' ? 'Anuncio publicado.' : 'Anuncio pausado.';
            header('Location: mi-negocio.php#anuncios');
            exit;
        }
    } elseif ($action === 'toggle_coupon') {
        $couponId = filter_var($_POST['coupon_id'] ?? null, FILTER_VALIDATE_INT);
        $requestedStatus = ($_POST['status'] ?? '') === 'activo' ? 'activo' : 'inactivo';
        if ($couponId === false) {
            $error = 'No se encontró la promoción seleccionada.';
        } elseif ($requestedStatus === 'activo' && ($business['verification_status'] !== 'aprobado' || !$business['is_published'])) {
            $error = 'Las promociones podrán activarse cuando el negocio esté verificado y publicado.';
        } else {
            $couponQuery = $connection->prepare('SELECT valid_until FROM coupons WHERE id = :coupon_id AND business_id = :business_id');
            $couponQuery->execute(['coupon_id' => $couponId, 'business_id' => $businessId]);
            $couponEnd = $couponQuery->fetchColumn();
            if (!$couponEnd) {
                $error = 'No encontramos esa promoción en tu negocio.';
            } elseif ($requestedStatus === 'activo' && strtotime($couponEnd) < time()) {
                $error = 'No es posible activar una promoción vencida.';
            } else {
                $update = $connection->prepare('UPDATE coupons SET status = :status WHERE id = :coupon_id AND business_id = :business_id');
                $update->execute(['status' => $requestedStatus, 'coupon_id' => $couponId, 'business_id' => $businessId]);
                $_SESSION['business_notice'] = $requestedStatus === 'activo' ? 'Promoción activada.' : 'Promoción pausada.';
                header('Location: mi-negocio.php#cupones');
                exit;
            }
        }
    } elseif ($action === 'delete_coupon') {
        $couponId = filter_var($_POST['coupon_id'] ?? null, FILTER_VALIDATE_INT);
        if ($couponId === false) {
            $error = 'No se encontró la promoción seleccionada.';
        } else {
            $delete = $connection->prepare('DELETE FROM coupons WHERE id = :coupon_id AND business_id = :business_id');
            $delete->execute(['coupon_id' => $couponId, 'business_id' => $businessId]);
            $_SESSION['business_notice'] = 'Promoción eliminada.';
            header('Location: mi-negocio.php#cupones');
            exit;
        }
    } elseif ($action === 'delete_announcement') {
        $announcementId = filter_var($_POST['announcement_id'] ?? null, FILTER_VALIDATE_INT);
        if ($announcementId === false || $announcementId < 1) {
            $error = 'No se encontró el anuncio seleccionado.';
        } else {
            $delete = $connection->prepare('DELETE FROM business_announcements WHERE id = :announcement_id AND business_id = :business_id');
            $delete->execute(['announcement_id' => $announcementId, 'business_id' => $businessId]);
            if ($delete->rowCount() !== 1) {
                $error = 'No encontramos ese anuncio en tu negocio.';
            } else {
                $_SESSION['business_notice'] = 'Anuncio eliminado.';
                header('Location: mi-negocio.php#anuncios');
                exit;
            }
        }
    } elseif ($action === 'reply_review') {
        $reviewId = filter_var($_POST['review_id'] ?? null, FILTER_VALIDATE_INT);
        $reply = trim($_POST['business_reply'] ?? '');
        if ($reviewId === false || $reviewId < 1 || $reply === '') {
            $error = 'Escribe una respuesta para la reseña seleccionada.';
        } elseif (mb_strlen($reply, 'UTF-8') > 2000) {
            $error = 'La respuesta no puede exceder 2,000 caracteres.';
        } else {
            $ownedReview = $connection->prepare("SELECT id FROM reviews WHERE id = :review_id AND business_id = :business_id AND moderation_status = 'aprobado' LIMIT 1");
            $ownedReview->execute(['review_id' => $reviewId, 'business_id' => $businessId]);
            if (!$ownedReview->fetchColumn()) {
                $error = 'Solo puedes responder reseñas aprobadas de tu negocio.';
            } else {
                $replyQuery = $connection->prepare('UPDATE reviews SET business_reply = :business_reply, business_replied_at = NOW() WHERE id = :review_id AND business_id = :business_id');
                $replyQuery->execute(['business_reply' => $reply, 'review_id' => $reviewId, 'business_id' => $businessId]);
                $_SESSION['business_notice'] = 'Respuesta oficial publicada.';
                header('Location: mi-negocio.php#comentarios');
                exit;
            }
        }
    }
}

$couponQuery = $connection->prepare('SELECT * FROM coupons WHERE business_id = :business_id ORDER BY created_at DESC, id DESC');
$couponQuery->execute(['business_id' => $business['id']]);
$coupons = $couponQuery->fetchAll();
$announcementQuery = $connection->prepare('SELECT * FROM business_announcements WHERE business_id = :business_id ORDER BY created_at DESC, id DESC');
$announcementQuery->execute(['business_id' => $business['id']]);
$announcements = $announcementQuery->fetchAll();
$reviewQuery = $connection->prepare("SELECT r.id, r.rating, r.comment, r.business_reply, r.business_replied_at, r.moderation_status, r.created_at, COALESCE(r.reviewer_name, u.name, 'Visitante') AS reviewer_name FROM reviews r LEFT JOIN users u ON u.id = r.user_id WHERE r.business_id = :business_id ORDER BY r.created_at DESC, r.id DESC LIMIT 50");
$reviewQuery->execute(['business_id' => $business['id']]);
$reviews = $reviewQuery->fetchAll();
$reviewStatsQuery = $connection->prepare("SELECT COUNT(*) AS review_count, SUM(CASE WHEN moderation_status = 'aprobado' THEN 1 ELSE 0 END) AS approved_count, SUM(CASE WHEN moderation_status = 'pendiente' THEN 1 ELSE 0 END) AS pending_count, COALESCE(AVG(CASE WHEN moderation_status = 'aprobado' THEN rating END), 0) AS average_rating, SUM(CASE WHEN moderation_status = 'aprobado' AND (business_reply IS NULL OR business_reply = '') THEN 1 ELSE 0 END) AS unanswered_count FROM reviews WHERE business_id = :business_id");
$reviewStatsQuery->execute(['business_id' => $business['id']]);
$reviewStats = $reviewStatsQuery->fetch();
$activeCouponCount = count(array_filter($coupons, static fn ($coupon) => $coupon['status'] === 'activo' && strtotime($coupon['valid_from']) <= time() && strtotime($coupon['valid_until']) >= time()));
$activeAnnouncementCount = count(array_filter($announcements, static fn ($announcement) => $announcement['status'] === 'activo' && strtotime($announcement['starts_at']) <= time() && strtotime($announcement['ends_at']) >= time()));
$businessPhotoQuery = $connection->prepare('SELECT id, file_path, display_order, is_cover FROM business_photos WHERE business_id = :business_id ORDER BY display_order, id');
$businessPhotoQuery->execute(['business_id' => $business['id']]);
$businessPhotos = $businessPhotoQuery->fetchAll();
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$formatPercent = static fn ($value): string => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
$verificationLabels = ['pendiente' => 'En revisión', 'aprobado' => 'Verificado', 'rechazado' => 'Requiere correcciones'];
$accountStatus = $business['verification_status'];
$canPublish = $accountStatus === 'aprobado';
$profileFields = ['name', 'category', 'subcategory', 'municipality', 'address', 'neighborhood', 'postal_code', 'phone', 'contact_email', 'business_hours', 'description'];
$profileCompletion = (int) round(count(array_filter($profileFields, static fn ($field) => trim((string) ($business[$field] ?? '')) !== '')) / count($profileFields) * 100);
?><!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mi negocio · Conoce Hidalgo</title>
    <link rel="icon" href="assets/logo-conoce-hidalgo.png" type="image/png">
    <link rel="stylesheet" href="assets/brand.css?v=3">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@700;800&display=swap" rel="stylesheet">
    <style>
        :root { --green:#075c3c; --green-dark:#073d2d; --orange:#d86b24; --ink:#18352c; --muted:#6d7c77; --canvas:#f2f5f7; --line:#e1e8e4; }
        * { box-sizing:border-box; }
        body { margin:0; color:var(--ink); background:var(--canvas); font-family:'DM Sans',sans-serif; font-size:13px; }
        a { color:inherit; text-decoration:none; }
        button,input,textarea { font:inherit; }
        .topbar { display:flex; align-items:center; justify-content:space-between; min-height:58px; padding:0 max(20px,calc((100% - 1120px)/2)); border-bottom:1px solid var(--line); background:#fff; }
        .brand { color:var(--green); font-weight:800; }
        .brand small { display:block; color:var(--muted); font-size:.55rem; }
        .account { display:flex; align-items:center; gap:12px; }
        .account-name { color:var(--muted); font-size:.65rem; }
        .logout { padding:7px 10px; border:1px solid var(--line); border-radius:4px; color:var(--green); background:#fff; font-size:.62rem; font-weight:700; cursor:pointer; }
        main { width:min(1120px,calc(100% - 36px)); margin:0 auto; padding:24px 0 45px; }
        .comments-control { margin-bottom:12px; }
        .page-heading { display:flex; align-items:flex-end; justify-content:space-between; gap:16px; margin-bottom:16px; }
        .eyebrow { color:var(--green); font-size:.57rem; font-weight:800; text-transform:uppercase; }
        h1 { margin:5px 0 4px; color:#102f25; font-size:1.55rem; }
        .page-heading p { margin:0; color:var(--muted); font-size:.67rem; }
        .status { padding:7px 10px; border-radius:4px; font-size:.6rem; font-weight:800; white-space:nowrap; }
        .status.aprobado { color:#116448; background:#e4f4ea; }
        .status.pendiente { color:#a65015; background:#fff0e2; }
        .status.rechazado { color:#a13d32; background:#fdebe8; }
        .notice,.error { margin-bottom:12px; padding:10px 12px; border-radius:4px; font-size:.65rem; }
        .notice { color:#116448; background:#e4f4ea; }
        .billing-error { margin-bottom:12px; padding:10px 12px; border-radius:4px; color:#9a351e; background:#fff0eb; font-size:.65rem; }
        .error { color:#9a351e; background:#fff0eb; }
        .rejection-notice { margin-bottom:12px; padding:12px; border:1px solid #f0d4ce; border-radius:5px; color:#80382d; background:#fff3f0; font-size:.64rem; line-height:1.5; }
        .rejection-notice strong { display:block; margin-bottom:4px; }
        .summary { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:10px; margin-bottom:12px; }
        .summary-item,.panel { border:1px solid var(--line); border-radius:6px; background:#fff; }
        .summary-item { padding:13px; }
        .summary-item span { display:block; color:var(--muted); font-size:.59rem; }
        .summary-item strong { display:block; margin-top:6px; color:var(--green-dark); font-size:.88rem; }
        .content-grid { display:grid; grid-template-columns:minmax(0,1fr) minmax(280px,.8fr); gap:12px; align-items:start; }
        .panel { min-width:0; padding:15px; }
        .panel + .panel { margin-top:12px; }
        .panel-heading { display:flex; align-items:flex-start; justify-content:space-between; gap:10px; margin-bottom:12px; }
        h2 { margin:0; color:var(--green-dark); font-size:.88rem; }
        .panel-heading p { margin:4px 0 0; color:var(--muted); font-size:.58rem; line-height:1.5; }
        .business-details { display:grid; grid-template-columns:1fr 1fr; gap:11px; margin:0; }
        .business-details div { min-width:0; }
        .business-details dt { color:var(--muted); font-size:.55rem; }
        .business-details dd { margin:3px 0 0; overflow-wrap:anywhere; font-size:.63rem; font-weight:700; }
        .review-moderation { display:flex; flex-wrap:wrap; gap:6px; margin-top:9px; }
        .business-media { display:grid; grid-template-columns:repeat(auto-fill,minmax(120px,1fr)); gap:8px; }
        .business-media img,.business-media video { display:block; width:100%; max-height:200px; border-radius:4px; background:#eef2ef; object-fit:cover; }
        .photo-manager-count { color:var(--muted); font-size:.58rem; white-space:nowrap; }
        .photo-manager-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(190px,1fr)); gap:9px; }
        .photo-manager-card { min-width:0; padding:7px; border:1px solid #e8eeeb; border-radius:5px; }
        .photo-manager-card > img { display:block; width:100%; height:120px; border-radius:4px; background:#eef2ef; object-fit:cover; }
        .photo-cover-badge { display:inline-block; margin-top:6px; padding:4px 6px; border-radius:3px; color:#116448; background:#e4f4ea; font-size:.5rem; font-weight:800; }
        .photo-manager-actions { display:flex; flex-wrap:wrap; align-items:center; gap:6px; margin-top:7px; }
        .photo-manager-actions form { margin:0; }
        .photo-order-actions { display:flex; gap:4px; }
        .photo-manager .button { padding:6px 8px; }
        .photo-manager .button:disabled { opacity:.45; }
        .photo-replace-form { display:flex; flex-wrap:wrap; align-items:center; gap:4px; }
        .photo-replace-form label { flex-basis:100%; margin:0; color:var(--muted); font-size:.52rem; }
        .photo-replace-form input[type="file"] { display:block; width:100%; margin-top:4px; font-size:.52rem; }
        .photo-add-form { display:flex; flex-wrap:wrap; align-items:center; gap:8px; margin-top:12px; padding-top:10px; border-top:1px solid var(--line); }
        .photo-add-form label { flex-basis:100%; margin:0; color:var(--muted); font-size:.56rem; }
        .photo-add-form input { max-width:100%; font-size:.56rem; }
        .photo-limit-notice,.business-video-preview { margin:10px 0 0; color:var(--muted); font-size:.58rem; }
        .business-video-preview video { display:block; width:min(100%,480px); max-height:300px; margin-top:7px; border-radius:4px; background:#10251e; }
        .business-video-preview h3 { margin:0; color:var(--green-dark); font-size:.68rem; }
        .profile-editor { margin-top:14px; padding-top:12px; border-top:1px solid var(--line); }
        .profile-editor h3 { margin:0 0 5px; color:var(--green-dark); font-size:.68rem; }
        .profile-editor p { margin:0 0 10px; color:var(--muted); font-size:.55rem; line-height:1.5; }
        .profile-readonly-details { margin-bottom:10px; }
        .profile-edit-details { padding-top:8px; border-top:1px solid var(--line); }
        .profile-edit-details summary { color:var(--green); font-size:.56rem; font-weight:800; cursor:pointer; }
        .profile-edit-details[open] > form { margin-top:10px; }
        .profile-edit-details > form + form { margin-top:8px; }
        .profile-logo-preview { display:block; max-width:110px; max-height:72px; margin:0 0 8px; object-fit:contain; }
        .publication { display:flex; align-items:center; justify-content:space-between; gap:12px; margin-top:14px; padding-top:12px; border-top:1px solid var(--line); }
        .publication p { margin:0; color:var(--muted); font-size:.58rem; line-height:1.5; }
        .button { padding:8px 11px; border:0; border-radius:4px; color:#fff; background:var(--green); font-size:.6rem; font-weight:800; cursor:pointer; }
        .button.secondary { color:var(--green); border:1px solid var(--line); background:#fff; }
        .button:disabled { color:#89958f; background:#eef1ef; cursor:not-allowed; }
        .form-grid { display:grid; grid-template-columns:1fr 1fr; gap:9px; }
        .field.full { grid-column:1 / -1; }
        label { display:block; margin-bottom:5px; color:#52625c; font-size:.57rem; font-weight:700; }
        input,textarea { width:100%; min-width:0; padding:8px; border:1px solid #dfe7e3; border-radius:4px; color:var(--ink); background:#fff; font-size:.61rem; }
        textarea { min-height:62px; resize:vertical; }
        .coupon-list,.review-list { display:grid; gap:8px; margin-top:12px; }
        .coupon-row,.review-row { padding:10px; border:1px solid #e8eeeb; border-radius:4px; }
        .coupon-row { display:flex; justify-content:space-between; gap:10px; }
        .menu-item-form { flex:1 1 320px; min-width:0; }
        .menu-item-form .form-grid { align-items:end; }
        .coupon-row h3 { margin:0 0 4px; font-size:.65rem; }
        .coupon-row p,.review-row p { margin:0; color:var(--muted); font-size:.57rem; line-height:1.45; }
        .coupon-meta { margin-top:5px; color:var(--muted); font-size:.53rem; }
        .announcement-row { display:flex; justify-content:space-between; gap:10px; padding:10px; border:1px solid #e8eeeb; border-radius:4px; }
        .announcement-row h3 { margin:0 0 4px; font-size:.65rem; }
        .announcement-row p { margin:0; color:var(--muted); font-size:.57rem; line-height:1.45; }
        .announcement-meta { margin-top:5px; color:var(--muted); font-size:.53rem; }
        .coupon-actions { display:flex; flex:0 0 auto; align-items:flex-start; gap:6px; }
        .schedule-field { display:grid; grid-template-columns:minmax(0,1fr) auto; align-items:end; gap:6px; }
        .schedule-controls { min-width:0; }
        .schedule-datetime { display:grid; grid-template-columns:minmax(115px,1fr) 52px 62px 58px; gap:5px; }
        .schedule-datetime input,.schedule-datetime select { width:100%; min-width:0; height:36px; }
        .schedule-accept { padding:8px 10px; }
        .schedule-accept:disabled { color:#89958f; background:#eef1ef; cursor:not-allowed; }
        .schedule-field-message { grid-column:1 / -1; min-height:1em; color:var(--muted); font-size:.53rem; }
        .schedule-field-message[data-state="accepted"] { color:var(--green); font-weight:700; }
        .coupon-status { align-self:flex-start; padding:4px 6px; border-radius:10px; color:#116448; background:#e4f4ea; font-size:.5rem; font-weight:800; }
        .coupon-status.inactivo { color:#66746e; background:#eef1ef; }
        .review-top { display:flex; align-items:center; justify-content:space-between; gap:8px; margin-bottom:5px; }
        .review-top strong { font-size:.61rem; }
        .review-top span { color:#a65015; font-size:.5rem; }
        .review-top .approved { color:#116448; }
        .rating { color:#d86b24; font-weight:800; }
        .empty { padding:14px 6px; color:var(--muted); font-size:.59rem; text-align:center; }
        @media (max-width:800px) { .content-grid { grid-template-columns:1fr; } }
        @media (max-width:560px) { main { width:calc(100% - 24px); padding-top:18px; } .topbar { padding:0 12px; } .page-heading { align-items:flex-start; flex-direction:column; } .summary { grid-template-columns:1fr 1fr; } .summary-item:last-child { grid-column:1 / -1; } .business-details,.form-grid,.invoice-form { grid-template-columns:1fr; } .field.full { grid-column:auto; } .publication { align-items:flex-start; flex-direction:column; } .coupon-row { flex-direction:column; } .schedule-field { grid-template-columns:1fr; } .schedule-datetime { grid-template-columns:minmax(0,1fr) 60px 62px 58px; } }
        .preview-grid { display:grid; grid-template-columns:minmax(0,1fr) minmax(260px,.72fr); gap:12px; align-items:start; }
        .preview-panel,.plan-card { padding:16px; border:1px solid var(--line); border-radius:6px; background:#fff; }
        .preview-panel h2 { margin:0 0 12px; color:var(--green-dark); font-size:.9rem; }
        .preview-panel p { color:var(--muted); font-size:.63rem; line-height:1.55; }
        .preview-name { margin:0 0 7px; color:#102f25; font-size:1.2rem; }
        .preview-meta { color:var(--muted); font-size:.6rem; }
        .plan-list { display:grid; gap:9px; }
        .subscription-countdown { display:flex; flex-direction:column; align-items:flex-start; gap:5px; padding:12px; border-radius:5px; color:var(--green-dark); background:#edf7f1; }
        .subscription-countdown span { font-size:1.3rem; font-weight:800; font-variant-numeric:tabular-nums; }
        .subscription-countdown small { color:var(--muted); }
        .subscription-countdown.expired { color:#8f3f31; background:#fff1ed; }
        .invoice-heading { margin:15px 0 4px; color:var(--green-dark); font-size:.78rem; }
        .invoice-description,.invoice-status { color:var(--muted); font-size:.62rem; line-height:1.5; }
        .subscription-history { display:grid; gap:8px; }
        .subscription-history-item { display:flex; align-items:flex-start; justify-content:space-between; flex-wrap:wrap; gap:10px; padding:10px; border:1px solid var(--line); border-radius:5px; }
        .subscription-history-item > div:first-child { display:grid; gap:4px; }
        .subscription-history-item small { color:var(--muted); font-size:.6rem; }
        .invoice-request summary { color:var(--green); font-size:.62rem; font-weight:800; cursor:pointer; }
        .invoice-form { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:8px; width:min(100%,640px); margin-top:10px; }
        .invoice-form label { display:grid; gap:4px; color:var(--ink); font-size:.58rem; font-weight:700; }
        .invoice-form input,.invoice-form select { width:100%; min-width:0; padding:8px; border:1px solid var(--line); border-radius:4px; background:#fff; font:inherit; font-size:.62rem; }
        .invoice-form .invoice-notice,.invoice-form button { grid-column:1 / -1; }
        .invoice-notice { margin:0; color:var(--muted); font-size:.58rem; line-height:1.5; }
        .invoice-actions { display:flex; align-items:center; flex-wrap:wrap; gap:6px; color:var(--green-dark); font-size:.6rem; }
        .plan-card h3 { margin:0; color:var(--green-dark); font-size:.78rem; }
        .plan-price { display:block; margin:8px 0; color:var(--green); font-size:1.2rem; font-weight:800; }
        .plan-price small { color:var(--muted); font-size:.58rem; font-weight:500; }
        .plan-card form { margin-top:10px; }
        .payment-contact { padding:16px; border:1px solid #d6e8dd; border-radius:6px; background:#f4faf6; }
        .payment-contact h3 { margin:0 0 6px; color:var(--green-dark); font-size:.8rem; }
        .payment-contact p { margin:0; color:var(--muted); font-size:.63rem; line-height:1.55; }
        .payment-contact-links { display:flex; flex-wrap:wrap; gap:8px; margin-top:12px; }
        .payment-contact-links a { padding:8px 11px; border-radius:4px; color:#fff; background:var(--green); font-size:.6rem; font-weight:800; }
        .payment-contact-links a:last-child { background:#35619a; }
        .preview-badge { display:inline-block; margin-bottom:10px; padding:5px 8px; border-radius:12px; color:#a65015; background:#fff0e2; font-size:.54rem; font-weight:800; }
        @media (max-width:760px) { .preview-grid { grid-template-columns:1fr; } }
        .topbar { gap:14px; }
        .topbar-brand { display:flex; flex:0 0 auto; align-items:center; color:var(--green); font-size:.7rem; font-weight:800; }
        .topbar-business { min-width:0; margin-right:auto; color:#34483f; font-size:.61rem; font-weight:800; }
        .topbar-business small { display:block; margin-top:3px; color:var(--muted); font-size:.51rem; }
        .topbar-actions { display:flex; align-items:center; gap:8px; }
        .dashboard-link { padding:7px 9px; border-radius:4px; color:#fff; background:var(--green); font-size:.54rem; font-weight:800; }
        .active-dashboard { display:grid; grid-template-columns:184px minmax(0,1fr); gap:14px; align-items:start; }
        .dashboard-sidebar { position:sticky; top:12px; display:grid; gap:12px; padding:10px; border:1px solid var(--line); border-radius:5px; background:#fff; }
        .sidebar-business { padding:6px 6px 10px; border-bottom:1px solid var(--line); }
        .sidebar-business strong { display:block; color:var(--green-dark); font-size:.61rem; }
        .sidebar-business small { display:block; margin-top:4px; color:var(--muted); font-size:.51rem; }
        .dashboard-nav { display:grid; gap:3px; }
        .dashboard-nav a { padding:8px 7px; border-radius:4px; color:#53635d; font-size:.56rem; font-weight:700; }
        .dashboard-nav a.active { color:#fff; background:var(--green-dark); }
        .dashboard-nav span { float:right; padding:2px 4px; border-radius:7px; color:#395d48; background:#e5f1e8; font-size:.46rem; }
        .dashboard-nav .logout-link { margin-top:8px; border-top:1px solid var(--line); color:#a13d32; }
        .active-content { min-width:0; }
        .verification-banner { display:flex; align-items:center; justify-content:space-between; gap:14px; margin-bottom:11px; padding:12px 16px; border-radius:6px; color:#fff; background:var(--green-dark); font-size:.58rem; }
        .verification-banner strong { display:block; margin-bottom:3px; font-size:.7rem; }
        .verification-banner p { margin:0; color:#bce3d0; }
        .verification-badge { padding:6px 9px; border:1px solid rgba(255,255,255,.5); border-radius:4px; color:#fff; white-space:nowrap; }
        .dashboard-hero { display:flex; align-items:center; justify-content:space-between; gap:16px; min-height:126px; margin-bottom:11px; padding:17px; border-radius:6px; color:#fff; background:linear-gradient(105deg,#073d2d,#174e3e); }
        .dashboard-hero .eyebrow { color:#d2ecdc; }
        .dashboard-hero h1 { margin:6px 0; color:#fff; font-size:1.22rem; }
        .dashboard-hero p { max-width:600px; margin:0; color:#d2e2d9; font-size:.57rem; line-height:1.5; }
        .hero-actions { display:flex; flex:0 0 auto; gap:6px; }
        .hero-actions a { padding:8px 9px; border-radius:4px; color:var(--green-dark); background:#fff; font-size:.52rem; font-weight:800; white-space:nowrap; }
        .hero-actions a:last-child { color:#fff; background:var(--orange); }
        .active-dashboard .summary { grid-template-columns:repeat(4,minmax(0,1fr)); gap:8px; margin-bottom:10px; }
        .active-dashboard .summary-item { min-height:91px; padding:11px; }
        .metric-extra { display:block; margin-top:7px; color:var(--muted); font-size:.49rem; }
        .dashboard-tabs { display:flex; flex-wrap:wrap; gap:7px; margin:10px 0; padding:8px; border:1px solid var(--line); border-radius:5px; background:#fff; }
        .dashboard-tabs a { padding:7px 8px; border-radius:4px; color:#4e5f58; font-size:.54rem; font-weight:800; }
        .dashboard-tabs a.active { color:#fff; background:var(--green-dark); }
        .dashboard-tabs span { margin-left:4px; padding:2px 4px; border-radius:8px; background:#e5f1e8; font-size:.45rem; }
        .review-toolbar { display:flex; align-items:center; flex-wrap:wrap; gap:6px; margin-bottom:8px; padding:8px; border:1px solid var(--line); border-radius:5px; background:#fff; }
        .review-toolbar strong { margin-right:3px; color:#52625c; font-size:.51rem; }
        .review-filter { padding:5px 7px; border:0; border-radius:10px; color:#4e5f58; background:#eef2ef; font-size:.48rem; font-weight:700; cursor:pointer; }
        .review-filter.active { color:#fff; background:var(--green); }
        .review-filter.unanswered { color:#9a351e; background:#fff0eb; }
        .active-dashboard .content-grid { grid-template-columns:1fr; gap:10px; }
        .active-dashboard .content-grid > div { display:contents; }
        .active-dashboard .content-grid > #comentarios { order:-1; }
        .active-dashboard .panel { scroll-margin-top:14px; }
        .review-card { padding:12px; border:1px solid #e8eeeb; border-radius:5px; background:#fff; }
        .review-customer { display:flex; align-items:flex-start; justify-content:space-between; gap:10px; }
        .review-customer strong { font-size:.62rem; }
        .review-customer small { display:block; margin-top:3px; color:var(--muted); font-size:.49rem; }
        .review-status { padding:4px 6px; border-radius:9px; color:#a13d32; background:#fdebe8; font-size:.47rem; font-weight:800; white-space:nowrap; }
        .review-status.answered { color:#116448; background:#e4f4ea; }
        .review-comment { margin:9px 0; color:#43534c; font-size:.59rem; line-height:1.55; }
        .official-reply-box { margin-top:10px; padding:10px; border-radius:4px; background:#eff4ff; }
        .official-reply-box label { color:#334b67; }
        .official-reply-box textarea { min-height:67px; font-size:.56rem; }
        .reply-tools { display:flex; align-items:center; flex-wrap:wrap; gap:6px; margin:5px 0; }
        .reply-template { padding:4px 6px; border:0; border-radius:3px; color:#48607d; background:#e1eaff; font-size:.45rem; cursor:pointer; }
        .reply-note { margin-right:auto; color:#67798f; font-size:.47rem; }
        .reply-submit { padding:7px 9px; border:0; border-radius:4px; color:#fff; background:var(--green-dark); font-size:.5rem; font-weight:800; cursor:pointer; }
        .posted-reply { margin-top:9px; padding:9px 10px; border-left:2px solid var(--green); background:#f5f8f6; }
        .posted-reply strong { font-size:.52rem; }
        .posted-reply p { margin:5px 0; color:#43534c; font-size:.56rem; line-height:1.5; }
        .posted-reply small { color:var(--muted); font-size:.47rem; }
        .review-summary { margin-bottom:10px; color:var(--muted); font-size:.54rem; }
        @media (max-width:850px) { .active-dashboard { grid-template-columns:1fr; } .dashboard-sidebar { position:static; } .dashboard-nav { display:flex; overflow-x:auto; } .dashboard-nav a { flex:0 0 auto; white-space:nowrap; } .dashboard-nav .logout-link { margin-top:0; border-top:0; } }
        @media (max-width:620px) { .topbar { align-items:flex-start; flex-wrap:wrap; padding:10px 12px; } .topbar-business { min-width:calc(100% - 160px); } .topbar-actions { margin-left:auto; } .hero-actions { flex-wrap:wrap; } .dashboard-hero { align-items:flex-start; flex-direction:column; } .active-dashboard .summary { grid-template-columns:repeat(2,minmax(0,1fr)); } .review-customer { flex-direction:column; } }
        @media (max-width:620px) { .verification-banner { align-items:flex-start; flex-direction:column; } }
    </style>
</head>
<body>
    <header class="topbar"><a class="topbar-brand" href="mi-negocio.php"><img class="brand-logo" src="assets/logo-conoce-hidalgo.png" alt="Conoce Hidalgo"></a><div class="topbar-business"><strong><?= $escape($business['name']); ?></strong><small><?= $business['verification_status'] === 'aprobado' ? '● Sello Verificado Presencial' : 'Perfil en revisión'; ?> · <?= $escape($business['municipality']); ?></small></div><div class="topbar-actions"><a class="dashboard-link" href="#menu">Crear mi menú</a><?php if ($activeSubscription): ?><?php if ($business['is_published']): ?><a class="button secondary" href="negocio.php?id=<?= (int) $business['id']; ?>">Ver ficha pública</a><?php endif; ?><a class="dashboard-link" href="#cupones">Crear publicación / cupón</a><?php endif; ?><a class="dashboard-link" href="cambiar-contrasena.php">Cambiar contraseña</a><form method="POST"><input type="hidden" name="action" value="logout"><input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>"><button class="logout" type="submit">Cerrar sesión</button></form></div></header>
    <main>
        <section class="panel comments-control" id="comentarios-control">
            <div class="panel-heading"><div><h2>Comentarios de clientes</h2><p><?= $business['comments_enabled'] ? 'Los clientes pueden publicar nuevos comentarios en tu negocio.' : 'Los clientes no pueden publicar comentarios nuevos. Las reseñas existentes siguen visibles.'; ?></p></div></div>
            <form method="POST"><input type="hidden" name="action" value="toggle_comments"><input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>"><input type="hidden" name="comments_enabled" value="<?= $business['comments_enabled'] ? '0' : '1'; ?>"><button class="button secondary" type="submit"><?= $business['comments_enabled'] ? 'Desactivar comentarios' : 'Activar comentarios'; ?></button></form>
        </section>
        <?php if (!$activeSubscription): ?>
            <div class="page-heading"><div><span class="eyebrow">Cuenta privada del negocio</span><h1><?= $escape($business['name']); ?></h1><p><?= $subscriptionExpired ? 'Tu vigencia terminó. Contacta al equipo para que asigne meses nuevos y reactive tu ficha pública.' : 'La ficha pública se habilita cuando el equipo aprueba el negocio y le asigna meses de vigencia.'; ?></p></div><span class="status <?= $escape($accountStatus); ?>"><?= $escape($verificationLabels[$accountStatus] ?? $accountStatus); ?></span></div>
            <?php if ($billingError !== ''): ?><div class="billing-error" role="alert"><?= $escape($billingError); ?></div><?php endif; ?>
            <?php if ($accountStatus === 'rechazado'): ?>
                <div class="rejection-notice" role="alert"><strong>Tu solicitud necesita correcciones</strong><div><?= nl2br($escape($business['rejection_reason'] ?: 'Comunícate con el equipo de Conoce Hidalgo para conocer los detalles.')); ?></div></div>
            <?php elseif ($accountStatus === 'pendiente'): ?>
                <div class="notice" role="status">Tu registro está pendiente de autorización. El negocio permanecerá privado hasta que el equipo confirme el pago y apruebe la información.</div>
            <?php endif; ?>
            <?php if ($subscriptionExpired): ?><div class="notice" role="status">Tu vigencia terminó. Contacta al equipo para asignar meses nuevos y recuperar las herramientas del panel.</div><?php endif; ?>
            <div class="preview-grid">
                <section class="preview-panel">
                    <span class="preview-badge"><?= $subscriptionExpired ? 'Ficha pausada por suscripción vencida' : ($accountStatus === 'aprobado' ? 'Ficha visible al público' : 'No visible al público'); ?></span>
                    <h2 class="preview-name"><?= $escape($business['name']); ?></h2>
                    <div class="preview-meta"><?= $escape($business['category']); ?> · <?= $escape($business['municipality']); ?></div>
                    <p><?= nl2br($escape($business['description'] ?: 'Agrega una descripción de tu negocio.')); ?></p>
                    <p><strong>Dirección:</strong> <?= $escape($business['address']); ?><br><strong>Teléfono:</strong> <?= $escape($business['phone'] ?: 'Sin registrar'); ?></p>
                    <?php require __DIR__ . '/business-profile-editor.php'; ?>
                    <?php if ($accountStatus === 'aprobado' && !$activeSubscription): ?><p>Tu negocio está aprobado. El equipo debe asignarle meses de vigencia para habilitar la ficha pública y las herramientas.</p><?php endif; ?>
                    <?php if ($reviews): ?>
                        <div class="review-list">
                            <h2>Reseñas pendientes de revisión</h2>
                            <?php foreach ($reviews as $review): ?>
                                <?php if ($review['moderation_status'] === 'pendiente'): ?>
                                    <article class="review-card">
                                        <strong><?= $escape($review['reviewer_name']); ?> · <?= (int) $review['rating']; ?>/5</strong>
                                        <p class="review-comment"><?= nl2br($escape($review['comment'])); ?></p>
                                        <div class="review-moderation">
                                            <?php foreach (['aprobado' => 'Aprobar y publicar', 'rechazado' => 'Rechazar'] as $status => $label): ?>
                                                <form method="POST">
                                                    <input type="hidden" name="action" value="moderate_review">
                                                    <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>">
                                                    <input type="hidden" name="review_id" value="<?= (int) $review['id']; ?>">
                                                    <input type="hidden" name="moderation_status" value="<?= $escape($status); ?>">
                                                    <button class="button <?= $status === 'rechazado' ? 'secondary' : ''; ?>" type="submit"><?= $escape($label); ?></button>
                                                </form>
                                            <?php endforeach; ?>
                                        </div>
                                    </article>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>
            <?php if ($notice !== ''): ?><div class="notice" role="status"><?= $escape($notice); ?></div><?php endif; ?>
            <?php if ($error !== ''): ?><div class="error" role="alert"><?= $escape($error); ?></div><?php endif; ?>
            <?php require __DIR__ . '/business-photo-manager.php'; ?>
            <?php require __DIR__ . '/business-menu-panel.php'; ?>
                <?php require __DIR__ . '/subscription-billing-panel.php'; ?>
                <?php if (in_array($accountStatus, ['pendiente', 'aprobado'], true)): ?>
                <?php if (!$hasPreviousSubscription): ?>
                    <section class="plan-list" id="planes">
                        <h2>Pago y autorización de tu negocio</h2>
                        <div class="payment-contact">
                            <h3>Comunícate con Conoce Hidalgo</h3>
                            <p>Escríbenos para recibir las instrucciones de pago. Cuando el equipo confirme el pago, asignará los meses de vigencia acordados. La ficha pública se habilita cuando el negocio también está aprobado.</p>
                            <nav class="payment-contact-links" aria-label="Contactar a Conoce Hidalgo">
                                <a href="mailto:conocehidalgo1@gmail.com">Correo electrónico</a>
                                <a href="https://wa.me/527751595198" target="_blank" rel="noopener noreferrer">WhatsApp · 775 159 5198</a>
                                <a href="https://www.facebook.com/share/1A8gyZfydt/" target="_blank" rel="noopener noreferrer">Facebook</a>
                            </nav>
                        </div>
                    </section>
                <?php else: ?>
                    <section class="plan-list" id="planes">
                        <h2>Renueva tus herramientas de gestión</h2>
                        <div class="payment-contact">
                        <h3>Comunícate con Conoce Hidalgo para renovar</h3>
                        <p>Comparte tu comprobante de pago por correo o WhatsApp. Cuando el equipo confirme la renovación, asignará los meses nuevos; si tu negocio está aprobado, la ficha volverá a estar visible.</p>
                            <nav class="payment-contact-links" aria-label="Contactar a Conoce Hidalgo">
                                <a href="mailto:conocehidalgo1@gmail.com">Correo electrónico</a>
                                <a href="https://wa.me/527751595198" target="_blank" rel="noopener noreferrer">WhatsApp · 775 159 5198</a>
                                <a href="https://www.facebook.com/share/1A8gyZfydt/" target="_blank" rel="noopener noreferrer">Facebook</a>
                            </nav>
                        </div>
                    </section>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php else: ?>
        <div class="active-dashboard">
            <aside class="dashboard-sidebar"><div class="sidebar-business"><strong><?= $escape($business['name']); ?></strong><small><?= $accountStatus === 'aprobado' ? 'Negocio verificado' : ($accountStatus === 'rechazado' ? 'Requiere correcciones' : 'En revisión'); ?> · <?= $escape($business['municipality']); ?></small></div><nav class="dashboard-nav" aria-label="Panel del comercio"><a class="active" href="#resumen">▦ &nbsp; Resumen General</a><a href="#comentarios">☆ &nbsp; Opiniones y Reseñas <span><?= number_format((int) $reviewStats['unanswered_count']); ?> nuevas</span></a><a href="#menu">▤ &nbsp; Menú PDF <span><?= $businessMenuPdfPath !== null ? 'Cargado' : 'Opcional'; ?></span></a><a href="#cupones">◇ &nbsp; Cupones y Ofertas <span><?= number_format($activeCouponCount); ?> activos</span></a><a href="#anuncios">☼ &nbsp; Anuncios y Destacados <span><?= number_format($activeAnnouncementCount); ?> en curso</span></a><a href="#perfil">▤ &nbsp; Perfil y Ficha Pública</a><a href="#galeria">▧ &nbsp; Galería y Fotos</a><a href="#suscripcion">▣ &nbsp; Membresía y Facturación</a><a class="logout-link" href="negocio.php?id=<?= (int) $business['id']; ?>">↗ &nbsp; Ver página pública</a></nav></aside>
            <div class="active-content">
        <?php if ($accountStatus === 'aprobado'): ?><section class="verification-banner" role="status"><div><strong>✓ ESTABLECIMIENTO VERIFICADO PRESENCIALMENTE</strong><p>Este negocio fue revisado por nuestro equipo.</p></div><span class="verification-badge">Verificado</span></section><?php endif; ?>
        <section class="dashboard-hero" id="resumen"><div><span class="eyebrow">DIRECTORIO OFICIAL DEL ESTADO　<?= $accountStatus === 'aprobado' ? '● Sello Verificado Presencial' : ($accountStatus === 'rechazado' ? '● Verificación rechazada' : '● Verificación pendiente'); ?></span><h1>Panel de Gestión de Negocio · <?= $escape($business['name']); ?></h1><p>Gestiona tu reputación, publica ofertas canjeables con códigos QR verificados y promociones destacadas. Mantén al día tu ficha y las opiniones de tus clientes.</p></div><div class="hero-actions"><?php if ($business['is_published']): ?><a href="negocio.php?id=<?= (int) $business['id']; ?>">◉ Ver Ficha Pública</a><?php endif; ?><a href="#anuncios">＋ Crear Publicación / Cupón</a></div></section>
        <?php if ($accountStatus === 'rechazado'): ?><div class="rejection-notice" role="alert"><strong>Tu solicitud necesita correcciones</strong><div><?= nl2br($escape($business['rejection_reason'] ?: 'Comunícate con el equipo de Conoce Hidalgo para conocer los detalles.')); ?></div></div><?php endif; ?>
        <?php if ($notice !== ''): ?><div class="notice" role="status"><?= $escape($notice); ?></div><?php endif; ?>
        <?php if ($billingError !== ''): ?><div class="billing-error" role="alert"><?= $escape($billingError); ?></div><?php endif; ?>
        <?php if ($error !== ''): ?><div class="error" role="alert"><?= $escape($error); ?></div><?php endif; ?>
        <section class="summary" aria-label="Resumen del negocio"><article class="summary-item"><span>Calificación general</span><strong><?= number_format((float) $reviewStats['average_rating'], 1); ?> <small>/ 5.0 ★</small></strong><span class="metric-extra"><?= number_format((int) $reviewStats['approved_count']); ?> opiniones aprobadas</span></article><article class="summary-item"><span>Cupones activos</span><strong><?= number_format($activeCouponCount); ?></strong><span class="metric-extra"><?= number_format(count($coupons)); ?> registrados</span></article><article class="summary-item"><span>Anuncios &amp; alcance</span><strong><?= number_format($activeAnnouncementCount); ?> activos</strong><span class="metric-extra">Promociones visibles al público</span></article><article class="summary-item"><span>Estado del perfil</span><strong><?= number_format($profileCompletion); ?>% <small>completo</small></strong><span class="metric-extra"><?= $business['is_published'] ? 'Visible al público' : 'Ficha no publicada'; ?></span></article></section>
        <?php require __DIR__ . '/subscription-billing-panel.php'; ?>
        <nav class="dashboard-tabs" aria-label="Secciones del panel"><a class="active" href="#comentarios">☆ Opiniones y Reseñas <span><?= number_format((int) $reviewStats['unanswered_count']); ?> nuevas</span></a><a href="#menu">▤ Menú PDF <span><?= $businessMenuPdfPath !== null ? 'Cargado' : 'Opcional'; ?></span></a><a href="#cupones">◇ Cupones y Ofertas <span><?= number_format($activeCouponCount); ?> activos</span></a><a href="#anuncios">☼ Anuncios y Destacados <span><?= number_format($activeAnnouncementCount); ?> en curso</span></a></nav>
        <div class="review-toolbar" aria-label="Filtros de reseñas"><strong>FILTRAR:</strong><button class="review-filter active" type="button" data-review-filter="all">Todas (<?= number_format((int) $reviewStats['approved_count']); ?>)</button><button class="review-filter" type="button" data-review-filter="five">★ 5 Estrellas</button><button class="review-filter unanswered" type="button" data-review-filter="unanswered">● Pendientes de respuesta (<?= number_format((int) $reviewStats['unanswered_count']); ?>)</button><button class="review-filter" type="button" data-review-filter="pending">Pendientes de aprobación (<?= number_format((int) $reviewStats['pending_count']); ?>)</button><button class="review-filter" type="button" data-review-filter="month">Este mes</button></div>
        <div class="content-grid">
            <div>
                <section class="panel" id="perfil">
                    <div class="panel-heading"><div><h2>Mi ficha comercial</h2><p>La información enviada durante el registro de tu negocio.</p></div><?php if ($business['is_published']): ?><a class="button secondary" href="negocio.php?id=<?= (int) $business['id']; ?>">Ver ficha</a><?php else: ?><span class="button secondary" aria-disabled="true">Ficha privada</span><?php endif; ?></div>
                    <dl class="business-details"><div><dt>Responsable</dt><dd><?= $escape($user['name']); ?></dd></div><div><dt>Categoría</dt><dd><?= $escape($business['category']); ?></dd></div><div><dt>Municipio</dt><dd><?= $escape($business['municipality']); ?></dd></div><div><dt>Teléfono</dt><dd><?= $escape($business['phone'] ?: 'No registrado'); ?></dd></div><div class="field full"><dt>Dirección</dt><dd><?= $escape($business['address']); ?></dd></div></dl>
                    <?php require __DIR__ . '/business-profile-editor.php'; ?>
                    <div class="publication"><p><?= $canPublish ? 'Tu negocio puede aparecer en el directorio público.' : 'La publicación se habilitará cuando el equipo apruebe la verificación presencial.'; ?></p><form method="POST"><input type="hidden" name="action" value="toggle_publication"><input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>"><button class="button <?= $business['is_published'] ? 'secondary' : ''; ?>" type="submit" <?= !$canPublish && !$business['is_published'] ? 'disabled' : ''; ?>><?= $business['is_published'] ? 'Pausar publicación' : 'Publicar mi negocio'; ?></button></form></div>
                </section>
                <?php require __DIR__ . '/business-photo-manager.php'; ?>
                <?php require __DIR__ . '/business-menu-panel.php'; ?>
                <section class="panel" id="cupones">
                    <div class="panel-heading"><div><h2>Cupones y promociones</h2><p>Crea promociones o pausa las que ya no estén vigentes. El usuario podrá abrir un cupón activo y presentarlo en tu negocio.</p></div></div>
                    <?php if ($business['verification_status'] === 'aprobado' && $business['is_published']): ?><p class="notice">Al guardar, la promoción se publicará en tu ficha durante la vigencia indicada. Puedes pausarla cuando quieras.</p><?php else: ?><p class="notice">Puedes preparar promociones desde ahora. Para que se publiquen, el negocio debe estar aprobado y publicado; después podrás activarlas desde esta cuenta.</p><?php endif; ?>
                    <form method="POST" data-schedule-form><input type="hidden" name="action" value="create_coupon"><input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>"><div class="form-grid">
                    <div class="field schedule-field">
                        <div class="schedule-controls"><label for="valid_from">Válido desde</label><div class="schedule-datetime"><input id="valid_from_date" type="date" min="<?= date('Y-m-d'); ?>" required data-schedule-part="date" data-schedule-default-now><select aria-label="Hora" data-schedule-part="hour" required><?php for ($hour = 1; $hour <= 12; $hour++): ?><option value="<?= $hour; ?>"><?= str_pad((string) $hour, 2, '0', STR_PAD_LEFT); ?></option><?php endfor; ?></select>                        <select aria-label="Minutos" data-schedule-part="minute" required><?php for ($minute = 0; $minute <= 59; $minute++): ?><option value="<?= str_pad((string) $minute, 2, '0', STR_PAD_LEFT); ?>"><?= str_pad((string) $minute, 2, '0', STR_PAD_LEFT); ?></option><?php endfor; ?></select><select aria-label="AM o PM" data-schedule-part="period" required><option value="AM">AM</option><option value="PM">PM</option></select></div><input id="valid_from" name="valid_from" type="hidden" required data-schedule-date data-allow-current-minute></div>
                        <button class="button secondary schedule-accept" type="button" data-accept-date disabled>Aceptar</button><span class="schedule-field-message" data-date-message aria-live="polite">Selecciona y acepta esta fecha y hora.</span>
                    </div>
                    <div class="field schedule-field">
                        <div class="schedule-controls"><label for="valid_until">Válido hasta</label><div class="schedule-datetime"><input id="valid_until_date" type="date" min="<?= date('Y-m-d'); ?>" required data-schedule-part="date"><select aria-label="Hora" data-schedule-part="hour" required><?php for ($hour = 1; $hour <= 12; $hour++): ?><option value="<?= $hour; ?>"><?= str_pad((string) $hour, 2, '0', STR_PAD_LEFT); ?></option><?php endfor; ?></select><select aria-label="Minutos" data-schedule-part="minute" required><?php for ($minute = 0; $minute <= 59; $minute++): ?><option value="<?= str_pad((string) $minute, 2, '0', STR_PAD_LEFT); ?>"><?= str_pad((string) $minute, 2, '0', STR_PAD_LEFT); ?></option><?php endfor; ?></select><select aria-label="AM o PM" data-schedule-part="period" required><option value="AM">AM</option><option value="PM">PM</option></select></div><input id="valid_until" name="valid_until" type="hidden" required data-schedule-date></div>
                        <button class="button secondary schedule-accept" type="button" data-accept-date disabled>Aceptar</button><span class="schedule-field-message" data-date-message aria-live="polite">Selecciona y acepta esta fecha y hora.</span>
                    </div>
                    <div class="field full"><label for="title">Título de la promoción</label><input id="title" name="title" maxlength="150" required></div><div class="field full"><label for="description">Descripción y condiciones</label><textarea id="description" name="description" required></textarea></div><div class="field"><label for="discount_value">Porcentaje de descuento</label><input id="discount_value" name="discount_value" type="number" min="0.01" max="100" step="0.01" placeholder="Ej. 25" required><small>Ingresa un porcentaje mayor que 0 y hasta 100%.</small></div><div class="field"><label for="redemption_limit">Límite anunciado de canjes (0 = sin límite; no se contabilizan en línea)</label><input id="redemption_limit" name="redemption_limit" type="number" min="0" step="1" value="0" required></div><div class="field full"><button class="button" type="submit" disabled><?= $business['verification_status'] === 'aprobado' && $business['is_published'] ? 'Crear y publicar promoción' : 'Guardar promoción'; ?></button></div></div></form>
                    <?php if ($coupons): ?><div class="coupon-list"><?php foreach ($coupons as $coupon): $couponActive = $coupon['status'] === 'activo'; $couponScheduled = strtotime($coupon['valid_from']) > time(); $couponExpired = strtotime($coupon['valid_until']) < time(); $couponVisibleNow = $couponActive && !$couponScheduled && !$couponExpired; ?><article class="coupon-row"><div><h3><?= $escape($coupon['title']); ?></h3><p><?= $escape($coupon['description']); ?></p><div class="coupon-meta">Descuento: <?= $formatPercent($coupon['discount_value']); ?>% · <?= number_format((int) $coupon['redemption_limit']); ?> canjes · Hasta <?= $escape(date('d/m/Y', strtotime($coupon['valid_until']))); ?></div></div><div class="coupon-actions"><span class="coupon-status <?= $couponVisibleNow ? '' : 'inactivo'; ?>"><?= !$couponActive ? 'Pausada' : ($couponScheduled ? 'Programada' : ($couponExpired ? 'Vencida' : 'Publicada')); ?></span><form method="POST"><input type="hidden" name="action" value="toggle_coupon"><input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>"><input type="hidden" name="coupon_id" value="<?= (int) $coupon['id']; ?>"><input type="hidden" name="status" value="<?= $couponActive ? 'inactivo' : 'activo'; ?>"><button class="button secondary" type="submit"><?= $couponActive ? 'Pausar' : 'Publicar'; ?></button></form><form method="POST" onsubmit="return confirm('¿Eliminar esta promoción?');"><input type="hidden" name="action" value="delete_coupon"><input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>"><input type="hidden" name="coupon_id" value="<?= (int) $coupon['id']; ?>"><button class="button secondary" type="submit">Eliminar</button></form></div></article><?php endforeach; ?></div><?php else: ?><div class="empty">Aún no has creado promociones.</div><?php endif; ?>
                </section>
                <section class="panel" id="anuncios">
                    <div class="panel-heading"><div><h2>Anuncios</h2><p>Publica novedades y avisos independientes de tus cupones; los usuarios podrán consultarlos en tu ficha.</p></div></div>
                    <?php if ($business['verification_status'] === 'aprobado' && $business['is_published']): ?><p class="notice">Al guardar, el anuncio se publicará en tu ficha durante las fechas indicadas. Puedes pausarlo cuando quieras.</p><?php else: ?><p class="notice">Puedes preparar anuncios desde ahora. Para que se publiquen, el negocio debe estar aprobado y publicado; después podrás activarlos desde esta cuenta.</p><?php endif; ?>
                    <form method="POST" data-schedule-form><input type="hidden" name="action" value="create_announcement"><input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>"><div class="form-grid">
                    <div class="field schedule-field">
                        <div class="schedule-controls"><label for="starts_at">Publicar desde</label><div class="schedule-datetime"><input id="starts_at_date" type="date" min="<?= date('Y-m-d'); ?>" required data-schedule-part="date"><select aria-label="Hora" data-schedule-part="hour" required><?php for ($hour = 1; $hour <= 12; $hour++): ?><option value="<?= $hour; ?>"><?= str_pad((string) $hour, 2, '0', STR_PAD_LEFT); ?></option><?php endfor; ?></select><select aria-label="Minutos" data-schedule-part="minute" required><?php for ($minute = 0; $minute <= 59; $minute++): ?><option value="<?= str_pad((string) $minute, 2, '0', STR_PAD_LEFT); ?>"><?= str_pad((string) $minute, 2, '0', STR_PAD_LEFT); ?></option><?php endfor; ?></select><select aria-label="AM o PM" data-schedule-part="period" required><option value="AM">AM</option><option value="PM">PM</option></select></div><input id="starts_at" name="starts_at" type="hidden" required data-schedule-date></div>
                        <button class="button secondary schedule-accept" type="button" data-accept-date disabled>Aceptar</button><span class="schedule-field-message" data-date-message aria-live="polite">Selecciona y acepta esta fecha y hora.</span>
                    </div>
                    <div class="field schedule-field">
                        <div class="schedule-controls"><label for="ends_at">Publicar hasta</label><div class="schedule-datetime"><input id="ends_at_date" type="date" min="<?= date('Y-m-d'); ?>" required data-schedule-part="date"><select aria-label="Hora" data-schedule-part="hour" required><?php for ($hour = 1; $hour <= 12; $hour++): ?><option value="<?= $hour; ?>"><?= str_pad((string) $hour, 2, '0', STR_PAD_LEFT); ?></option><?php endfor; ?></select><select aria-label="Minutos" data-schedule-part="minute" required><?php for ($minute = 0; $minute <= 59; $minute++): ?><option value="<?= str_pad((string) $minute, 2, '0', STR_PAD_LEFT); ?>"><?= str_pad((string) $minute, 2, '0', STR_PAD_LEFT); ?></option><?php endfor; ?></select><select aria-label="AM o PM" data-schedule-part="period" required><option value="AM">AM</option><option value="PM">PM</option></select></div><input id="ends_at" name="ends_at" type="hidden" required data-schedule-date></div>
                        <button class="button secondary schedule-accept" type="button" data-accept-date disabled>Aceptar</button><span class="schedule-field-message" data-date-message aria-live="polite">Selecciona y acepta esta fecha y hora.</span>
                    </div>
                    <div class="field full"><label for="announcement_title">Título del anuncio</label><input id="announcement_title" name="announcement_title" maxlength="150" required></div><div class="field full"><label for="announcement_content">Mensaje</label><textarea id="announcement_content" name="announcement_content" required></textarea></div><div class="field full"><button class="button" type="submit" disabled><?= $business['verification_status'] === 'aprobado' && $business['is_published'] ? 'Crear y publicar anuncio' : 'Guardar anuncio'; ?></button></div></div></form>
                    <?php if ($announcements): ?><div class="coupon-list"><?php foreach ($announcements as $announcement): $announcementActive = $announcement['status'] === 'activo'; $announcementScheduled = strtotime($announcement['starts_at']) > time(); $announcementExpired = strtotime($announcement['ends_at']) < time(); $announcementVisibleNow = $announcementActive && !$announcementScheduled && !$announcementExpired; ?><article class="announcement-row"><div><h3><?= $escape($announcement['title']); ?></h3><p><?= $escape($announcement['content']); ?></p><div class="announcement-meta">Vigencia: <?= $escape(date('d/m/Y', strtotime($announcement['starts_at']))); ?> a <?= $escape(date('d/m/Y', strtotime($announcement['ends_at']))); ?></div></div><div class="coupon-actions"><span class="coupon-status <?= $announcementVisibleNow ? '' : 'inactivo'; ?>"><?= !$announcementActive ? 'Pausado' : ($announcementScheduled ? 'Programado' : ($announcementExpired ? 'Vencido' : 'Publicado')); ?></span><form method="POST"><input type="hidden" name="action" value="toggle_announcement"><input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>"><input type="hidden" name="announcement_id" value="<?= (int) $announcement['id']; ?>"><input type="hidden" name="status" value="<?= $announcementActive ? 'inactivo' : 'activo'; ?>"><button class="button secondary" type="submit"><?= $announcementActive ? 'Pausar' : 'Publicar'; ?></button></form><form method="POST" onsubmit="return confirm('¿Eliminar este anuncio?');"><input type="hidden" name="action" value="delete_announcement"><input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>"><input type="hidden" name="announcement_id" value="<?= (int) $announcement['id']; ?>"><button class="button secondary" type="submit">Eliminar</button></form></div></article><?php endforeach; ?></div><?php else: ?><div class="empty">Aún no has creado anuncios.</div><?php endif; ?>
                </section>
            </div>
            <section class="panel" id="comentarios">
                <div class="panel-heading"><div><h2>Opiniones y Reseñas</h2><p><?= number_format((int) $reviewStats['approved_count']); ?> opiniones verificadas · Responde oficialmente a tus clientes.</p></div></div>
                <div class="review-summary">Calificación general <strong><?= number_format((float) $reviewStats['average_rating'], 1); ?> / 5.0</strong> · <?= number_format((int) $reviewStats['unanswered_count']); ?> requieren respuesta</div>
                <?php if ($reviews): ?><div class="review-list"><?php foreach ($reviews as $review): $reviewApproved = $review['moderation_status'] === 'aprobado'; $reviewAnswered = $review['business_reply'] !== null && $review['business_reply'] !== ''; $reviewHasComment = $review['comment'] !== null && $review['comment'] !== ''; ?><article class="review-card" data-review-card data-rating="<?= (int) $review['rating']; ?>" data-answered="<?= $reviewAnswered ? '1' : '0'; ?>" data-status="<?= $reviewApproved ? 'approved' : 'pending'; ?>" data-month="<?= $escape(date('Y-m', strtotime($review['created_at']))); ?>" <?= $reviewApproved ? '' : 'hidden'; ?>><div class="review-customer"><div><strong><?= $escape($review['reviewer_name']); ?></strong><small><span class="rating"><?= str_repeat('★', max(0, min(5, (int) $review['rating']))); ?></span> · <?= $escape(date('d/m/Y', strtotime($review['created_at']))); ?></small></div><span class="review-status <?= $reviewAnswered ? 'answered' : ''; ?>"><?= !$reviewApproved ? 'En revisión' : ($reviewAnswered ? 'Respondida oficialmente' : 'Requiere respuesta'); ?></span></div><?php if ($reviewHasComment): ?><p class="review-comment">“<?= nl2br($escape($review['comment'])); ?>”</p><form method="POST" onsubmit="return confirm('¿Eliminar permanentemente este comentario? Esta acción no se puede deshacer.');"><input type="hidden" name="action" value="delete_review_comment"><input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>"><input type="hidden" name="review_id" value="<?= (int) $review['id']; ?>"><button class="button secondary" type="submit">Eliminar comentario</button></form><?php endif; ?><?php if (!$reviewApproved): ?><div class="review-moderation"><?php foreach (['aprobado' => 'Aprobar y publicar', 'rechazado' => 'Rechazar'] as $status => $label): ?><form method="POST"><input type="hidden" name="action" value="moderate_review"><input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>"><input type="hidden" name="review_id" value="<?= (int) $review['id']; ?>"><input type="hidden" name="moderation_status" value="<?= $escape($status); ?>"><button class="button <?= $status === 'rechazado' ? 'secondary' : ''; ?>" type="submit"><?= $escape($label); ?></button></form><?php endforeach; ?></div><?php endif; ?><?php if ($reviewAnswered): ?><div class="posted-reply"><strong>Respuesta oficial de <?= $escape($business['name']); ?></strong><p><?= nl2br($escape($review['business_reply'])); ?></p><small>Publicada <?= $escape(date('d/m/Y H:i', strtotime($review['business_replied_at']))); ?></small></div><?php endif; ?><?php if ($reviewApproved): ?><details class="reply-details" <?= $reviewAnswered ? '' : 'open'; ?>><summary><?= $reviewAnswered ? 'Editar respuesta oficial' : 'Responder como ' . $escape($business['name']) . ' (Oficial)'; ?></summary><form class="official-reply-box" method="POST"><input type="hidden" name="action" value="reply_review"><input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>"><input type="hidden" name="review_id" value="<?= (int) $review['id']; ?>"><label for="reply-<?= (int) $review['id']; ?>">Respuesta pública oficial</label><textarea id="reply-<?= (int) $review['id']; ?>" name="business_reply" maxlength="2000" required placeholder="Agradece la visita o responde a la experiencia del cliente."><?= $reviewAnswered ? $escape($review['business_reply']) : ''; ?></textarea><div class="reply-tools"><button class="reply-template" type="button" data-reply-template="¡Muchas gracias por visitarnos y compartir tu experiencia! Nos alegra saber que disfrutaste tu visita.">Agradecimiento tradicional</button><button class="reply-template" type="button" data-reply-template="¡Gracias por recomendarnos! Te esperamos pronto para que conozcas nuestras próximas promociones.">Invitación a volver</button><span class="reply-note">Esta respuesta será pública y se notificará al cliente.</span><button class="reply-submit" type="submit"><?= $reviewAnswered ? 'Actualizar respuesta' : 'Publicar respuesta oficial'; ?></button></div></form></details><?php endif; ?></article><?php endforeach; ?></div><?php else: ?><div class="empty">Cuando tus clientes dejen opiniones, aparecerán aquí.</div><?php endif; ?>
            </section>
        </div>
        </div>
        </div>
        <?php endif; ?>
    </main>
    <script src="assets/collapse.js?v=1"></script>
    <?php if ($activeSubscription): ?>
        <script>
            document.querySelectorAll('[data-schedule-form]').forEach((form) => {
                const fields = [...form.querySelectorAll('[data-schedule-date]')].map((input) => ({
                    input,
                    acceptButton: input.closest('.schedule-field').querySelector('[data-accept-date]'),
                    message: input.closest('.schedule-field').querySelector('[data-date-message]'),
                    dateInput: input.closest('.schedule-field').querySelector('[data-schedule-part="date"]'),
                    hourInput: input.closest('.schedule-field').querySelector('[data-schedule-part="hour"]'),
                    minuteInput: input.closest('.schedule-field').querySelector('[data-schedule-part="minute"]'),
                    periodInput: input.closest('.schedule-field').querySelector('[data-schedule-part="period"]'),
                    accepted: false,
                }));
                const submitButton = form.querySelector('button[type="submit"]');
                const toLocalIsoMinute = (field) => {
                    if (!field.dateInput.value) return '';
                    let hour = Number(field.hourInput.value);
                    if (field.periodInput.value === 'PM' && hour !== 12) hour += 12;
                    if (field.periodInput.value === 'AM' && hour === 12) hour = 0;
                    return `${field.dateInput.value}T${String(hour).padStart(2, '0')}:${field.minuteInput.value}`;
                };
                const hasPastDateTime = (field) => {
                    if (!field.input.value) return false;
                    const selected = new Date(field.input.value);
                    const now = new Date();
                    if (field.input.hasAttribute('data-allow-current-minute')) {
                        selected.setSeconds(0, 0);
                        now.setSeconds(0, 0);
                    }
                    return selected < now;
                };
                const updateSubmitState = () => {
                    const [startDate, endDate] = fields;
                    const validOrder = !startDate.accepted || !endDate.accepted
                        || new Date(endDate.input.value) > new Date(startDate.input.value);
                    const validFuture = fields.every((field) => !hasPastDateTime(field));
                    if (!validFuture) {
                        fields.forEach((field) => {
                            if (field.accepted && hasPastDateTime(field)) {
                                field.accepted = false;
                                field.message.textContent = 'Selecciona una fecha y hora desde ahora en adelante.';
                                field.message.dataset.state = 'error';
                            }
                        });
                    } else if (!validOrder) {
                        endDate.accepted = false;
                        endDate.message.textContent = 'El término debe ser posterior al inicio.';
                        endDate.message.dataset.state = 'error';
                    }
                    submitButton.disabled = fields.some((field) => !field.accepted) || !validOrder || !validFuture;
                };

                fields.forEach((field) => {
                    if (field.dateInput.hasAttribute('data-schedule-default-now')) {
                        const defaultStart = new Date();
                        defaultStart.setSeconds(0, 0);
                        field.dateInput.value = [
                            defaultStart.getFullYear(),
                            String(defaultStart.getMonth() + 1).padStart(2, '0'),
                            String(defaultStart.getDate()).padStart(2, '0'),
                        ].join('-');
                        const hour = defaultStart.getHours();
                        field.hourInput.value = String(hour % 12 || 12);
                        field.minuteInput.value = String(defaultStart.getMinutes()).padStart(2, '0');
                        field.periodInput.value = hour >= 12 ? 'PM' : 'AM';
                        field.input.value = toLocalIsoMinute(field);
                    }
                    const resetSelection = () => {
                        field.accepted = false;
                        field.input.value = toLocalIsoMinute(field);
                        field.acceptButton.disabled = !field.input.value;
                        field.message.textContent = 'Selecciona y acepta esta fecha y hora.';
                        field.message.dataset.state = '';
                        updateSubmitState();
                    };
                    [field.dateInput, field.hourInput, field.minuteInput, field.periodInput].forEach((control) => {
                        control.addEventListener('change', resetSelection);
                        control.addEventListener('input', resetSelection);
                    });
                    field.acceptButton.addEventListener('click', () => {
                        field.input.value = toLocalIsoMinute(field);
                        if (!field.input.value) {
                            field.message.textContent = 'Selecciona una fecha y hora válidas.';
                            field.message.dataset.state = 'error';
                            return;
                        }
                        if (hasPastDateTime(field)) {
                            field.accepted = false;
                            field.message.textContent = 'No puedes programar una fecha u hora que ya pasó.';
                            field.message.dataset.state = 'error';
                            updateSubmitState();
                            return;
                        }
                        field.accepted = true;
                        field.message.textContent = 'Fecha y hora aceptadas.';
                        field.message.dataset.state = 'accepted';
                        updateSubmitState();
                    });
                    field.acceptButton.disabled = !field.input.value;
                });

                form.addEventListener('submit', (event) => {
                    updateSubmitState();
                    if (submitButton.disabled) {
                        event.preventDefault();
                        fields.forEach((field) => {
                            if (!field.accepted) {
                                field.message.textContent = 'Selecciona y acepta esta fecha y hora.';
                                field.message.dataset.state = 'error';
                            }
                        });
                    }
                });
            });
            const reviewCards = [...document.querySelectorAll('[data-review-card]')];
            document.querySelectorAll('[data-review-filter]').forEach((button) => {
                button.addEventListener('click', () => {
                    document.querySelectorAll('[data-review-filter]').forEach((filter) => filter.classList.toggle('active', filter === button));
                    const filter = button.dataset.reviewFilter;
                    const month = new Date().toISOString().slice(0, 7);
                    reviewCards.forEach((card) => {
                        const visible = filter === 'all' ? card.dataset.status === 'approved'
                            : filter === 'pending' ? card.dataset.status === 'pending'
                            : filter === 'five' ? card.dataset.status === 'approved' && card.dataset.rating === '5'
                                : filter === 'unanswered' ? card.dataset.status === 'approved' && card.dataset.answered === '0'
                                    : card.dataset.status === 'approved' && card.dataset.month === month;
                        card.hidden = !visible;
                    });
                });
            });
            document.querySelectorAll('[data-reply-template]').forEach((button) => {
                button.addEventListener('click', () => {
                    const textarea = button.closest('form')?.querySelector('textarea[name="business_reply"]');
                    if (textarea) {
                        textarea.value = button.dataset.replyTemplate;
                        textarea.focus();
                    }
                });
            });
            const subscriptionCountdown = document.querySelector('[data-subscription-countdown]');
            if (subscriptionCountdown) {
                const expirationTime = Number(subscriptionCountdown.dataset.subscriptionCountdown);
                const updateCountdown = () => {
                    const remaining = expirationTime - Date.now();
                    if (remaining <= 0) {
                        subscriptionCountdown.textContent = 'Vencida';
                        window.location.reload();
                        return;
                    }
                    const days = Math.floor(remaining / 86400000);
                    subscriptionCountdown.textContent = days > 0 ? `${days} días` : 'Menos de 1 día';
                };
                updateCountdown();
                window.setInterval(updateCountdown, 60000);
            }
        </script>
    <?php endif; ?>
</body>
</html>