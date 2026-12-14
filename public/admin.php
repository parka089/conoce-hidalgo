<?php
require_once __DIR__ . '/../app/Auth.php';
require_once __DIR__ . '/../app/Database.php';
require_once __DIR__ . '/../app/Consent.php';
require_once __DIR__ . '/../app/VideoValidation.php';

use App\Auth;
use App\Database;
use App\VideoValidation;

function assignBusinessValidity(PDO $connection, int $businessId, int $months): void
{
    $days = $months * 30;
    $periodQuery = $connection->prepare("SELECT MAX(end_date) FROM subscriptions
        WHERE business_id = :business_id AND status = 'activa'
            AND end_date IS NOT NULL AND end_date > NOW()");
    $periodQuery->execute(['business_id' => $businessId]);
    $periodStart = $periodQuery->fetchColumn();

    $connection->prepare("UPDATE subscriptions SET status = 'cancelada'
        WHERE business_id = :business_id AND status = 'activa'")
        ->execute(['business_id' => $businessId]);
    $insert = $connection->prepare("INSERT INTO subscriptions
        (business_id, provider, status, start_date, end_date, amount, plan_code)
        VALUES (:business_id, 'manual', 'activa', COALESCE(:start_date, NOW()),
            DATE_ADD(COALESCE(:end_date, NOW()), INTERVAL {$days} DAY), 0, 'manual_activation')");
    $insert->execute([
        'business_id' => $businessId,
        'start_date' => $periodStart ?: null,
        'end_date' => $periodStart ?: null,
    ]);
}

\App\Consent::requireAcceptance();
$config = include __DIR__ . '/../app/config.php';
Auth::startSession();
Auth::requireRole('superadmin');
$user = Auth::user();

if (!isset($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['admin_csrf'], $_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Solicitud no válida.');
    }
    if (($_POST['action'] ?? '') === 'logout') {
        Auth::logout();
        header('Location: login.php');
        exit;
    }
    if (($_POST['action'] ?? '') === 'create_announcement') {
        $title = trim((string) ($_POST['title'] ?? ''));
        $content = trim((string) ($_POST['content'] ?? ''));
        $amount = filter_var($_POST['duration_amount'] ?? null, FILTER_VALIDATE_INT);
        $unit = $_POST['duration_unit'] ?? '';
        $maxAmount = $unit === 'dias' ? 365 : 8760;
        $titleLength = mb_strlen($title, 'UTF-8');
        $contentLength = mb_strlen($content, 'UTF-8');
        if ($titleLength < 1 || $titleLength > 150 || $contentLength < 1 || $contentLength > 1000
            || !in_array($unit, ['horas', 'dias'], true) || $amount === false || $amount < 1 || $amount > $maxAmount) {
            $_SESSION['admin_notice'] = 'Revisa el anuncio: título (máx. 150), mensaje (máx. 1000) y una duración válida.';
            header('Location: admin.php#anuncios');
            exit;
        }
        $hours = $unit === 'dias' ? $amount * 24 : $amount;
        $mediaPath = null;
        $mediaType = null;
        $mediaFile = $_FILES['media'] ?? null;
        if ($mediaFile && ($mediaFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $allowedMedia = [
                'image/jpeg' => ['jpg', 'imagen', 5], 'image/png' => ['png', 'imagen', 5], 'image/webp' => ['webp', 'imagen', 5],
                'video/mp4' => ['mp4', 'video', 30], 'video/webm' => ['webm', 'video', 30],
            ];
            $detectedMime = $mediaFile['error'] === UPLOAD_ERR_OK ? (new finfo(FILEINFO_MIME_TYPE))->file($mediaFile['tmp_name']) : '';
            $rule = $allowedMedia[$detectedMime] ?? null;
            if ($rule === null || $mediaFile['size'] > $rule[2] * 1024 * 1024) {
                $_SESSION['admin_notice'] = 'Archivo no válido. Usa imagen JPG/PNG/WEBP (máx. 5 MB) o video MP4/WEBM (máx. 30 MB).';
                header('Location: admin.php#anuncios');
                exit;
            }
            if ($rule[1] === 'video' && !VideoValidation::isValidDuration($mediaFile['tmp_name'], 60.0)) {
                $_SESSION['admin_notice'] = 'El video del anuncio no debe durar más de 1 minuto.';
                header('Location: admin.php#anuncios');
                exit;
            }
            $announcementDirectory = __DIR__ . '/uploads/announcements';
            if (!is_dir($announcementDirectory) && !mkdir($announcementDirectory, 0755, true)) {
                $_SESSION['admin_notice'] = 'No se pudo preparar la carpeta de archivos de anuncios.';
                header('Location: admin.php#anuncios');
                exit;
            }
            $storedName = bin2hex(random_bytes(16)) . '.' . $rule[0];
            if (!move_uploaded_file($mediaFile['tmp_name'], $announcementDirectory . DIRECTORY_SEPARATOR . $storedName)) {
                $_SESSION['admin_notice'] = 'No se pudo guardar el archivo del anuncio.';
                header('Location: admin.php#anuncios');
                exit;
            }
            $mediaPath = 'uploads/announcements/' . $storedName;
            $mediaType = $rule[1];
        }
        $connection = Database::getConnection();
        $connection->beginTransaction();
        try {
            $activeQuery = $connection->query("SELECT id FROM site_announcements WHERE status = 'activo' AND starts_at <= NOW() AND ends_at >= NOW() FOR UPDATE");
            if (count($activeQuery->fetchAll()) >= 3) {
                $connection->rollBack();
                if ($mediaPath !== null) {
                    @unlink(__DIR__ . '/' . $mediaPath);
                }
                $_SESSION['admin_notice'] = 'Ya hay 3 anuncios activos. Elimina uno o espera a que termine para publicar otro.';
                header('Location: admin.php#anuncios');
                exit;
            }
            $insert = $connection->prepare("INSERT INTO site_announcements (title, content, media_path, media_type, starts_at, ends_at, status, created_by)
                VALUES (:title, :content, :media_path, :media_type, NOW(), DATE_ADD(NOW(), INTERVAL :hours HOUR), 'activo', :created_by)");
            $insert->bindValue(':title', $title);
            $insert->bindValue(':content', $content);
            $insert->bindValue(':media_path', $mediaPath, $mediaPath === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insert->bindValue(':media_type', $mediaType, $mediaType === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $insert->bindValue(':hours', $hours, PDO::PARAM_INT);
            $insert->bindValue(':created_by', $user['id'] ?? null, PDO::PARAM_INT);
            $insert->execute();
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            if ($mediaPath !== null) {
                @unlink(__DIR__ . '/' . $mediaPath);
            }
            error_log('No fue posible crear el anuncio: ' . $exception->getMessage());
            $_SESSION['admin_notice'] = 'No se pudo publicar el anuncio. Verifica que la migración 018 esté aplicada.';
            header('Location: admin.php#anuncios');
            exit;
        }
        $_SESSION['admin_notice'] = 'Anuncio publicado. Ya es visible para todos los visitantes.';
        header('Location: admin.php#anuncios');
        exit;
    }
    if (($_POST['action'] ?? '') === 'retire_announcement') {
        $announcementId = filter_var($_POST['announcement_id'] ?? null, FILTER_VALIDATE_INT);
        if ($announcementId === false || $announcementId < 1) {
            http_response_code(400);
            exit('Anuncio no válido.');
        }
        $retire = Database::getConnection()->prepare('SELECT media_path FROM site_announcements WHERE id = :id');
        $retire->execute(['id' => $announcementId]);
        $retiredMedia = $retire->fetchColumn();
        $deleteAnnouncement = Database::getConnection()->prepare('DELETE FROM site_announcements WHERE id = :id');
        $deleteAnnouncement->execute(['id' => $announcementId]);
        if ($deleteAnnouncement->rowCount() > 0 && $retiredMedia) {
            @unlink(__DIR__ . '/uploads/announcements/' . basename((string) $retiredMedia));
        }
        $_SESSION['admin_notice'] = 'Anuncio eliminado. Ya puedes publicar uno nuevo.';
        header('Location: admin.php#anuncios');
        exit;
    }
    if (($_POST['action'] ?? '') === 'create_category') {
        $categoryName = trim(preg_replace('/\s+/u', ' ', (string) ($_POST['category_name'] ?? '')));
        $categoryLength = mb_strlen($categoryName, 'UTF-8');
        if ($categoryLength < 2 || $categoryLength > 80) {
            $_SESSION['admin_notice'] = 'El nombre de la categoría debe tener entre 2 y 80 caracteres.';
        } else {
            try {
                $categoryInsert = Database::getConnection()->prepare("INSERT INTO business_categories (name, status) VALUES (:name, 'activo') ON DUPLICATE KEY UPDATE status = 'activo'");
                $categoryInsert->execute(['name' => $categoryName]);
                $_SESSION['admin_notice'] = 'Categoría disponible para nuevos negocios.';
            } catch (Throwable $exception) {
                error_log('No fue posible crear la categoría: ' . $exception->getMessage());
                $_SESSION['admin_notice'] = 'No se pudo crear la categoría.';
            }
        }
        header('Location: admin.php#categorias');
        exit;
    }
    if (($_POST['action'] ?? '') === 'delete_category') {
        $categoryId = filter_var($_POST['category_id'] ?? null, FILTER_VALIDATE_INT);
        if ($categoryId === false || $categoryId < 1) {
            http_response_code(400);
            exit('Categoría no válida.');
        }
        $categoryCheck = Database::getConnection()->prepare('SELECT c.name, (SELECT COUNT(*) FROM businesses b WHERE b.category = c.name) FROM business_categories c WHERE c.id = :id');
        $categoryCheck->execute(['id' => $categoryId]);
        $categoryRow = $categoryCheck->fetch(PDO::FETCH_NUM);
        if (!$categoryRow) {
            $_SESSION['admin_notice'] = 'La categoría ya no existe.';
        } elseif ((int) $categoryRow[1] > 0) {
            $_SESSION['admin_notice'] = 'No se puede eliminar "' . $categoryRow[0] . '": tiene ' . (int) $categoryRow[1] . ' negocio(s) vinculados. Elimina esas cuentas primero.';
        } else {
            $categoryDelete = Database::getConnection()->prepare('DELETE FROM business_categories WHERE id = :id');
            $categoryDelete->execute(['id' => $categoryId]);
            $_SESSION['admin_notice'] = 'Categoría eliminada.';
        }
        header('Location: admin.php#categorias');
        exit;
    }
    if (($_POST['action'] ?? '') === 'delete_business') {
        $businessId = filter_var($_POST['business_id'] ?? null, FILTER_VALIDATE_INT);
        $confirmationCode = $_POST['confirmation_code'] ?? '';
        if ($businessId === false || $businessId < 1 || !is_string($confirmationCode)) {
            http_response_code(400);
            exit('Negocio o código de confirmación no válido.');
        }
        if ($config['business_deletion_code'] === '') {
            $_SESSION['admin_notice'] = 'No se puede eliminar: configura SUPERADMIN_DELETE_CODE en el entorno de Apache/PHP.';
            header('Location: admin.php#comercios');
            exit;
        }
        if (!hash_equals($config['business_deletion_code'], $confirmationCode)) {
            $_SESSION['admin_notice'] = 'Código de confirmación incorrecto. No se eliminó ningún dato.';
            header('Location: admin.php#comercios');
            exit;
        }

        $connection = Database::getConnection();
        $connection->beginTransaction();
        try {
            $ownerQuery = $connection->prepare('SELECT b.user_id, u.role FROM businesses b INNER JOIN users u ON u.id = b.user_id WHERE b.id = :business_id LIMIT 1 FOR UPDATE');
            $ownerQuery->execute(['business_id' => $businessId]);
            $owner = $ownerQuery->fetch();
            if (!$owner) {
                $connection->rollBack();
                http_response_code(404);
                exit('No encontramos el negocio seleccionado.');
            }
            $otherBusinessQuery = $connection->prepare('SELECT COUNT(*) FROM businesses WHERE user_id = :user_id AND id <> :business_id');
            $otherBusinessQuery->execute(['user_id' => $owner['user_id'], 'business_id' => $businessId]);
            $deleteOwnerAccount = $owner['role'] === 'negocio' && (int) $otherBusinessQuery->fetchColumn() === 0;

            $photoPathsQuery = $connection->prepare('SELECT file_path FROM business_photos WHERE business_id = :business_id');
            $photoPathsQuery->execute(['business_id' => $businessId]);
            $mediaPaths = $photoPathsQuery->fetchAll(PDO::FETCH_COLUMN);
            $videoPathQuery = $connection->prepare('SELECT video_path FROM businesses WHERE id = :business_id AND video_path IS NOT NULL');
            $videoPathQuery->execute(['business_id' => $businessId]);
            $videoPath = $videoPathQuery->fetchColumn();
            if ($videoPath) {
                $mediaPaths[] = $videoPath;
            }

            $deleteBusinessVisits = $connection->prepare('DELETE FROM business_visits WHERE business_id = :business_id');
            $deleteBusinessVisits->execute(['business_id' => $businessId]);
            $deleteBusinessReviews = $deleteOwnerAccount
                ? $connection->prepare('DELETE FROM reviews WHERE business_id = :business_id OR user_id = :owner_id')
                : $connection->prepare('DELETE FROM reviews WHERE business_id = :business_id');
            $deleteBusinessReviews->execute($deleteOwnerAccount
                ? ['business_id' => $businessId, 'owner_id' => $owner['user_id']]
                : ['business_id' => $businessId]);
            if ($deleteOwnerAccount) {
                $deleteOwnerVisits = $connection->prepare('DELETE FROM business_visits WHERE reviewer_id = :owner_id');
                $deleteOwnerVisits->execute(['owner_id' => $owner['user_id']]);
            }

            $relatedTables = ['business_photos', 'coupons', 'business_announcements', 'subscriptions'];
            $menuTableExists = $connection->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'business_menu_items'");
            $menuTableExists->execute();
            if ($menuTableExists->fetchColumn()) {
                $relatedTables[] = 'business_menu_items';
            }
            foreach ($relatedTables as $table) {
                $deleteRelated = $connection->prepare('DELETE FROM ' . $table . ' WHERE business_id = :business_id');
                $deleteRelated->execute(['business_id' => $businessId]);
            }

            $deleteBusiness = $connection->prepare('DELETE FROM businesses WHERE id = :business_id AND user_id = :user_id');
            $deleteBusiness->execute(['business_id' => $businessId, 'user_id' => $owner['user_id']]);
            if ($deleteBusiness->rowCount() !== 1) {
                throw new RuntimeException('No fue posible eliminar el registro del negocio.');
            }
            if ($deleteOwnerAccount) {
                $deleteOwner = $connection->prepare("DELETE FROM users WHERE id = :user_id AND role = 'negocio'");
                $deleteOwner->execute(['user_id' => $owner['user_id']]);
                if ($deleteOwner->rowCount() !== 1) {
                    throw new RuntimeException('No fue posible eliminar la cuenta del propietario.');
                }
            }
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            error_log('No fue posible eliminar el negocio ' . $businessId . ': ' . $exception->getMessage());
            $_SESSION['admin_notice'] = 'No se pudo eliminar el negocio. No se completó ningún cambio; revisa el registro de errores del servidor.';
            header('Location: admin.php#comercios');
            exit;
        }

        $uploadDirectory = realpath(__DIR__ . '/uploads/businesses');
        $failedMediaRemovals = [];
        if ($uploadDirectory !== false) {
            foreach ($mediaPaths as $mediaPath) {
                $resolvedMediaPath = realpath(__DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) $mediaPath));
                if ($resolvedMediaPath !== false && str_starts_with($resolvedMediaPath, $uploadDirectory . DIRECTORY_SEPARATOR) && is_file($resolvedMediaPath) && !unlink($resolvedMediaPath)) {
                    $failedMediaRemovals[] = basename($resolvedMediaPath);
                }
            }
        }

        $_SESSION['admin_notice'] = $deleteOwnerAccount
            ? 'Negocio, cuenta del propietario y datos asociados eliminados definitivamente.'
            : 'Negocio y sus datos asociados eliminados definitivamente. La cuenta del propietario se conservó porque es administrativa o tiene otros negocios asociados.';
        if ($failedMediaRemovals) {
            $_SESSION['admin_notice'] .= ' No se pudieron borrar estos archivos: ' . implode(', ', $failedMediaRemovals) . '.';
        }
        header('Location: admin.php#comercios');
        exit;
    }
    if (($_POST['action'] ?? '') === 'verify_and_publish') {
        $businessId = filter_var($_POST['business_id'] ?? null, FILTER_VALIDATE_INT);
        if ($businessId === false || $businessId < 1) {
            http_response_code(400);
            exit('Negocio no válido.');
        }
        $connection = Database::getConnection();
        $businessQuery = $connection->prepare('SELECT b.verification_status, u.status AS owner_status
            FROM businesses b INNER JOIN users u ON u.id = b.user_id
            WHERE b.id = :business_id LIMIT 1');
        $businessQuery->execute(['business_id' => $businessId]);
        $business = $businessQuery->fetch();
        if (!$business) {
            http_response_code(404);
            exit('No encontramos el negocio seleccionado.');
        }
        if ($business['owner_status'] === 'bloqueado') {
            $_SESSION['admin_notice'] = 'No se puede publicar un negocio con la cuenta del propietario suspendida.';
            header('Location: admin.php#comercios');
            exit;
        }
        if ($business['verification_status'] !== 'aprobado') {
            $_SESSION['admin_notice'] = 'Para verificar por primera vez, asígnale meses desde el formulario de verificación.';
            header('Location: admin.php#comercios');
            exit;
        }
        $activeSubscriptionQuery = $connection->prepare("SELECT id FROM subscriptions
            WHERE business_id = :business_id AND status = 'activa'
                AND (end_date IS NULL OR end_date > NOW()) LIMIT 1");
        $activeSubscriptionQuery->execute(['business_id' => $businessId]);
        $hasActiveSubscription = (bool) $activeSubscriptionQuery->fetchColumn();
        if (!$hasActiveSubscription) {
            $_SESSION['admin_notice'] = 'Asígnale meses de vigencia antes de publicar la ficha.';
            header('Location: admin.php#comercios');
            exit;
        }
        $connection->prepare('UPDATE businesses SET is_published = 1 WHERE id = :business_id')
            ->execute(['business_id' => $businessId]);
        $_SESSION['admin_notice'] = 'La ficha pública del negocio está habilitada.';
        header('Location: admin.php#comercios');
        exit;
    }
    if (($_POST['action'] ?? '') === 'verify_and_activate') {
        $businessId = filter_var($_POST['business_id'] ?? null, FILTER_VALIDATE_INT);
        $months = filter_var($_POST['months'] ?? null, FILTER_VALIDATE_INT);
        if ($businessId === false || $businessId < 1 || $months === false || $months < 1 || $months > 36) {
            http_response_code(400);
            exit('Selecciona un negocio y una duración de entre 1 y 36 meses.');
        }

        $connection = Database::getConnection();
        $connection->beginTransaction();
        try {
            $businessQuery = $connection->prepare('SELECT b.verification_status, b.suspension_reason, u.role, u.status AS owner_status
                FROM businesses b INNER JOIN users u ON u.id = b.user_id
                WHERE b.id = :business_id LIMIT 1 FOR UPDATE');
            $businessQuery->execute(['business_id' => $businessId]);
            $business = $businessQuery->fetch();
            if (!$business || $business['role'] !== 'negocio') {
                $connection->rollBack();
                http_response_code(404);
                exit('No encontramos un negocio válido para verificar.');
            }
            if ($business['verification_status'] === 'aprobado') {
                $connection->rollBack();
                $_SESSION['admin_notice'] = 'Este negocio ya está verificado. Usa “Asignar meses” para extender su vigencia.';
                header('Location: admin.php#comercios');
                exit;
            }
            if ($business['owner_status'] === 'bloqueado' || $business['suspension_reason'] !== null) {
                $connection->rollBack();
                $_SESSION['admin_notice'] = 'Reactiva la cuenta antes de verificar y activar el negocio.';
                header('Location: admin.php#comercios');
                exit;
            }

            assignBusinessValidity($connection, $businessId, $months);
            $connection->prepare("UPDATE businesses
                SET verification_status = 'aprobado', rejection_reason = NULL, is_published = 1
                WHERE id = :business_id")
                ->execute(['business_id' => $businessId]);
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            error_log('No fue posible verificar y activar el negocio ' . $businessId . ': ' . $exception->getMessage());
            $_SESSION['admin_notice'] = 'No se pudo verificar y activar el negocio. No se completó ningún cambio; revisa el registro de errores del servidor.';
            header('Location: admin.php#comercios');
            exit;
        }

        $_SESSION['admin_notice'] = "Negocio verificado y habilitado por {$months} meses (30 días por mes).";
        header('Location: admin.php#comercios');
        exit;
    }
    if (($_POST['action'] ?? '') === 'grant_subscription') {
        $businessId = filter_var($_POST['business_id'] ?? null, FILTER_VALIDATE_INT);
        $months = filter_var($_POST['months'] ?? null, FILTER_VALIDATE_INT);
        if ($businessId === false || $businessId < 1 || $months === false || $months < 1 || $months > 36) {
            http_response_code(400);
            exit('Selecciona un negocio y una duración de entre 1 y 36 meses.');
        }
        $connection = Database::getConnection();
        $connection->beginTransaction();
        try {
            $businessQuery = $connection->prepare('SELECT b.verification_status, b.suspension_reason, u.role, u.status AS owner_status
                FROM businesses b INNER JOIN users u ON u.id = b.user_id
                WHERE b.id = :business_id LIMIT 1 FOR UPDATE');
            $businessQuery->execute(['business_id' => $businessId]);
            $business = $businessQuery->fetch();
            if (!$business || $business['role'] !== 'negocio') {
                $connection->rollBack();
                http_response_code(404);
                exit('No encontramos un negocio válido para activar.');
            }
            if ($business['owner_status'] === 'bloqueado' || $business['suspension_reason'] !== null) {
                $connection->rollBack();
                $_SESSION['admin_notice'] = 'Reactiva la cuenta antes de asignar meses de vigencia.';
                header('Location: admin.php#comercios');
                exit;
            }
            if ($business['verification_status'] !== 'aprobado') {
                $connection->rollBack();
                $_SESSION['admin_notice'] = 'Para un negocio nuevo, usa “Verificar y asignar meses”.';
                header('Location: admin.php#comercios');
                exit;
            }

            assignBusinessValidity($connection, $businessId, $months);
            $connection->prepare('UPDATE businesses SET is_published = 1 WHERE id = :business_id')
                ->execute(['business_id' => $businessId]);
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            error_log('No fue posible asignar vigencia al negocio ' . $businessId . ': ' . $exception->getMessage());
            $_SESSION['admin_notice'] = 'No se pudo activar la vigencia. No se completó ningún cambio; revisa el registro de errores del servidor.';
            header('Location: admin.php#comercios');
            exit;
        }

        $_SESSION['admin_notice'] = $business['verification_status'] === 'aprobado'
            ? "Se asignaron {$months} meses. El negocio está habilitado hasta su vencimiento."
            : "Se asignaron {$months} meses. El negocio aparecerá cuando también sea aprobado.";
        header('Location: admin.php#comercios');
        exit;
    }
    if (($_POST['action'] ?? '') === 'remove_business') {
        $businessId = filter_var($_POST['business_id'] ?? null, FILTER_VALIDATE_INT);
        $reason = trim($_POST['suspension_reason'] ?? '');
        if ($businessId === false || $businessId < 1 || $reason === '' || mb_strlen($reason, 'UTF-8') > 2000) {
            http_response_code(400);
            exit('Selecciona un negocio y escribe un motivo de suspensión de máximo 2000 caracteres.');
        }
        $connection = Database::getConnection();
        $connection->beginTransaction();
        try {
            $ownerQuery = $connection->prepare('SELECT b.user_id, u.role FROM businesses b INNER JOIN users u ON u.id = b.user_id WHERE b.id = :business_id LIMIT 1 FOR UPDATE');
            $ownerQuery->execute(['business_id' => $businessId]);
            $owner = $ownerQuery->fetch();
            if (!$owner) {
                $connection->rollBack();
                http_response_code(404);
                exit('No encontramos el negocio seleccionado.');
            }
            if ($owner['role'] !== 'negocio') {
                $connection->rollBack();
                $_SESSION['admin_notice'] = 'No se puede suspender una cuenta administrativa desde las acciones de un negocio.';
                header('Location: admin.php#comercios');
                exit;
            }
            $businessUpdate = $connection->prepare('UPDATE businesses SET is_published = 0, suspension_reason = :reason WHERE id = :business_id');
            $businessUpdate->execute(['reason' => $reason, 'business_id' => $businessId]);
            $ownerUpdate = $connection->prepare("UPDATE users SET status = 'bloqueado' WHERE id = :user_id AND role = 'negocio'");
            $ownerUpdate->execute(['user_id' => $owner['user_id']]);
            if ($ownerUpdate->rowCount() !== 1) {
                throw new RuntimeException('No fue posible suspender la cuenta del propietario.');
            }
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
        $_SESSION['admin_notice'] = 'Negocio retirado del directorio y cuenta suspendida. El motivo se mostrará al propietario al intentar ingresar.';
        header('Location: admin.php#comercios');
        exit;
    }
    if (($_POST['action'] ?? '') === 'reactivate_business') {
        $businessId = filter_var($_POST['business_id'] ?? null, FILTER_VALIDATE_INT);
        if ($businessId === false || $businessId < 1) {
            http_response_code(400);
            exit('Negocio no válido.');
        }
        $connection = Database::getConnection();
        $connection->beginTransaction();
        try {
            $ownerQuery = $connection->prepare('SELECT b.user_id, b.verification_status, u.role, u.status FROM businesses b INNER JOIN users u ON u.id = b.user_id WHERE b.id = :business_id LIMIT 1 FOR UPDATE');
            $ownerQuery->execute(['business_id' => $businessId]);
            $owner = $ownerQuery->fetch();
            if (!$owner || $owner['role'] !== 'negocio' || $owner['status'] !== 'bloqueado') {
                $connection->rollBack();
                $_SESSION['admin_notice'] = 'Este negocio no tiene una cuenta suspendida que se pueda reactivar.';
                header('Location: admin.php#comercios');
                exit;
            }
            $connection->prepare("UPDATE users SET status = 'activo' WHERE id = :user_id AND role = 'negocio'")->execute(['user_id' => $owner['user_id']]);
            $connection->prepare('UPDATE businesses SET suspension_reason = NULL, is_published = :published WHERE id = :business_id')
                ->execute(['published' => $owner['verification_status'] === 'aprobado' ? 1 : 0, 'business_id' => $businessId]);
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
        $_SESSION['admin_notice'] = 'Negocio desuspendido. El propietario ya puede ingresar; la ficha será visible si está aprobada y tiene vigencia activa.';
        header('Location: admin.php#comercios');
        exit;
    }
    if (($_POST['action'] ?? '') === 'reject_business') {
        $businessId = filter_var($_POST['business_id'] ?? null, FILTER_VALIDATE_INT);
        $reason = trim($_POST['rejection_reason'] ?? '');
        if ($businessId === false || $businessId < 1 || $reason === '') {
            http_response_code(400);
            exit('Selecciona un negocio y escribe el motivo del rechazo.');
        }
        $connection = Database::getConnection();
        $rejectQuery = $connection->prepare("UPDATE businesses SET verification_status = 'rechazado', rejection_reason = :rejection_reason, is_published = 0 WHERE id = :business_id");
        $rejectQuery->execute(['rejection_reason' => $reason, 'business_id' => $businessId]);
        $_SESSION['admin_notice'] = $rejectQuery->rowCount() > 0
            ? 'Negocio rechazado. El motivo ya aparece en el panel de su responsable.'
            : 'No se realizaron cambios en el negocio.';
        header('Location: admin.php#comercios');
        exit;
    }
}

$connection = Database::getConnection();
$adminNotice = $_SESSION['admin_notice'] ?? '';
unset($_SESSION['admin_notice']);
$metrics = [
    'total' => (int) $connection->query('SELECT COUNT(*) FROM businesses')->fetchColumn(),
    'verified' => (int) $connection->query("SELECT COUNT(*) FROM businesses WHERE verification_status = 'aprobado'")->fetchColumn(),
    'pending' => (int) $connection->query("SELECT COUNT(*) FROM businesses WHERE verification_status = 'pendiente'")->fetchColumn(),
    'subscribed' => (int) $connection->query("SELECT COUNT(DISTINCT business_id) FROM subscriptions WHERE status = 'activa' AND (end_date IS NULL OR end_date > NOW())")->fetchColumn(),
];

$monthStart = date('Y-m-01 00:00:00');
$nextMonthStart = date('Y-m-01 00:00:00', strtotime('first day of next month'));
$financialSummary = [
    'mensual' => ['label' => 'Mensual', 'month_count' => 0, 'month_amount' => 0.0, 'total_count' => 0, 'total_amount' => 0.0, 'payments' => []],
    'semestral' => ['label' => 'Semestral', 'month_count' => 0, 'month_amount' => 0.0, 'total_count' => 0, 'total_amount' => 0.0, 'payments' => []],
    'anual' => ['label' => 'Anual', 'month_count' => 0, 'month_amount' => 0.0, 'total_count' => 0, 'total_amount' => 0.0, 'payments' => []],
];
$billingPlans = $config['billing']['plans'];
$financialQuery = $connection->query("SELECT b.name AS business_name, b.municipality, s.plan_code, s.start_date, s.amount
    FROM subscriptions s
    INNER JOIN businesses b ON b.id = s.business_id
    WHERE s.provider_payment_id IS NOT NULL
    ORDER BY s.start_date DESC, s.id DESC");
foreach ($financialQuery->fetchAll() as $financialRow) {
    $durationMonths = (int) ($billingPlans[(string) $financialRow['plan_code']]['duration_months'] ?? 0);
    $periodKey = match ($durationMonths) {
        1 => 'mensual',
        6 => 'semestral',
        12 => 'anual',
        default => null,
    };
    if ($periodKey === null) {
        throw new RuntimeException('No se pudo clasificar un pago confirmado porque su plan no tiene una vigencia mensual, semestral o anual configurada.');
    }
    $isCurrentMonth = $financialRow['start_date'] >= $monthStart && $financialRow['start_date'] < $nextMonthStart;
    $amount = (float) $financialRow['amount'];
    $financialSummary[$periodKey]['payments'][] = $financialRow;
    $financialSummary[$periodKey]['total_count']++;
    $financialSummary[$periodKey]['total_amount'] += $amount;
    if (!$isCurrentMonth) {
        continue;
    }
    $financialSummary[$periodKey]['month_count']++;
    $financialSummary[$periodKey]['month_amount'] += $amount;
}

$municipalities = $connection->query('SELECT DISTINCT municipality FROM businesses ORDER BY municipality')->fetchAll(PDO::FETCH_COLUMN);
$search = trim($_GET['q'] ?? '');
$municipality = trim($_GET['municipio'] ?? '');
$verification = $_GET['verificacion'] ?? '';
$subscription = $_GET['suscripcion'] ?? '';
$validVerifications = ['pendiente', 'aprobado', 'rechazado'];
$validSubscriptions = ['activa', 'pendiente', 'cancelada', 'vencida', 'sin_suscripcion'];

$fromSql = "FROM businesses b
    INNER JOIN users u ON u.id = b.user_id
    LEFT JOIN subscriptions s ON s.id = (
        SELECT s2.id FROM subscriptions s2
        WHERE s2.business_id = b.id
        ORDER BY s2.created_at DESC, s2.id DESC
        LIMIT 1
    )";
$conditions = [];
$parameters = [];

if ($search !== '') {
    $conditions[] = '(b.name LIKE :business_name OR u.name LIKE :owner_name OR u.email LIKE :owner_email OR b.category LIKE :category)';
    $term = '%' . $search . '%';
    $parameters += ['business_name' => $term, 'owner_name' => $term, 'owner_email' => $term, 'category' => $term];
}
if ($municipality !== '') {
    $conditions[] = 'b.municipality = :municipality';
    $parameters['municipality'] = $municipality;
}
if (in_array($verification, $validVerifications, true)) {
    $conditions[] = 'b.verification_status = :verification';
    $parameters['verification'] = $verification;
} else {
    $verification = '';
}
if (in_array($subscription, $validSubscriptions, true)) {
    $conditions[] = match ($subscription) {
        'activa' => "s.status = 'activa' AND (s.end_date IS NULL OR s.end_date > NOW())",
        'vencida' => "s.status = 'activa' AND s.end_date <= NOW()",
        'sin_suscripcion' => 's.id IS NULL',
        default => 's.status = :subscription_status',
    };
    if (in_array($subscription, ['pendiente', 'cancelada'], true)) {
        $parameters['subscription_status'] = $subscription;
    }
} else {
    $subscription = '';
}

$whereSql = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
$countQuery = $connection->prepare('SELECT COUNT(*) ' . $fromSql . $whereSql);
$countQuery->execute($parameters);
$totalResults = (int) $countQuery->fetchColumn();
$perPage = 25;
$totalPages = max(1, (int) ceil($totalResults / $perPage));
$page = min(max(1, (int) ($_GET['pagina'] ?? 1)), $totalPages);
$offset = ($page - 1) * $perPage;

$businessQuery = $connection->prepare("SELECT b.id, b.name, b.category, b.municipality, b.phone, b.video_path, b.rejection_reason, b.suspension_reason, b.is_published, b.created_at,
    (SELECT GROUP_CONCAT(p.file_path ORDER BY p.display_order, p.id SEPARATOR '|') FROM business_photos p WHERE p.business_id = b.id) AS photo_paths,
    b.verification_status,
    u.name AS owner_name, u.email AS owner_email, u.status AS owner_status, s.provider, s.status AS subscription_status, s.start_date, s.end_date, s.amount,
    TIMESTAMPDIFF(SECOND, NOW(), s.end_date) AS seconds_remaining
    $fromSql$whereSql
    ORDER BY b.created_at DESC, b.id DESC
    LIMIT :limit OFFSET :offset");
foreach ($parameters as $name => $value) {
    $businessQuery->bindValue(':' . $name, $value);
}
$businessQuery->bindValue(':limit', $perPage, PDO::PARAM_INT);
$businessQuery->bindValue(':offset', $offset, PDO::PARAM_INT);
$businessQuery->execute();
$businesses = $businessQuery->fetchAll();

$expiryQuery = $connection->query("SELECT b.id, b.name, b.municipality, u.name AS owner_name, u.email AS owner_email,
        s.end_date, TIMESTAMPDIFF(SECOND, NOW(), s.end_date) AS seconds_remaining
    FROM businesses b
    INNER JOIN users u ON u.id = b.user_id
    INNER JOIN subscriptions s ON s.id = (
        SELECT s2.id FROM subscriptions s2
        WHERE s2.business_id = b.id
        ORDER BY s2.created_at DESC, s2.id DESC
        LIMIT 1
    )
    WHERE s.status = 'activa' AND s.end_date IS NOT NULL
    ORDER BY
        CASE WHEN s.end_date <= NOW() THEN 0 ELSE 1 END,
        CASE WHEN s.end_date <= NOW() THEN s.end_date END DESC,
        CASE WHEN s.end_date > NOW() THEN s.end_date END ASC,
        b.name ASC");
$expiringSubscriptions = $expiryQuery->fetchAll();

$municipalAudits = $connection->query("SELECT b.municipality,
        COUNT(DISTINCT b.id) AS total,
        COUNT(DISTINCT CASE WHEN b.verification_status = 'aprobado' THEN b.id END) AS verified,
        COUNT(DISTINCT CASE WHEN bv.id IS NOT NULL THEN b.id END) AS audited,
        COUNT(DISTINCT CASE WHEN bv.decision = 'aprobado' THEN b.id END) AS approved
    FROM businesses b
    LEFT JOIN business_visits bv ON bv.business_id = b.id
    GROUP BY b.municipality
    ORDER BY b.municipality")->fetchAll();
try {
    $staleQuery = $connection->query("SELECT id, media_path FROM site_announcements WHERE status <> 'activo' OR ends_at < NOW()");
    $staleDelete = $connection->prepare('DELETE FROM site_announcements WHERE id = :id');
    foreach ($staleQuery->fetchAll() as $stale) {
        $staleDelete->execute(['id' => $stale['id']]);
        if ($stale['media_path']) {
            @unlink(__DIR__ . '/uploads/announcements/' . basename((string) $stale['media_path']));
        }
    }
} catch (Throwable $exception) {
    error_log('No fue posible depurar anuncios vencidos: ' . $exception->getMessage());
}
$announcements = [];
$announcementsError = false;
try {
    $announcements = $connection->query("SELECT id, title, content, media_path, media_type, starts_at, ends_at,
            (status = 'activo' AND starts_at <= NOW() AND ends_at >= NOW()) AS is_active
        FROM site_announcements
        ORDER BY is_active DESC, ends_at DESC, id DESC
        LIMIT 10")->fetchAll();
} catch (Throwable $exception) {
    error_log('No fue posible cargar los anuncios: ' . $exception->getMessage());
    $announcementsError = true;
}
$categoryList = [];
$categoriesError = false;
try {
    $categoryList = $connection->query("SELECT c.id, c.name, (SELECT COUNT(*) FROM businesses b WHERE b.category = c.name) AS business_count FROM business_categories c WHERE c.status = 'activo' ORDER BY c.name")->fetchAll();
} catch (Throwable $exception) {
    error_log('No fue posible cargar las categorías: ' . $exception->getMessage());
    $categoriesError = true;
}
$activeAnnouncements = count(array_filter($announcements, static fn ($item) => (int) $item['is_active'] === 1));
$auditors = $connection->query("SELECT u.id, u.name, COUNT(bv.id) AS visit_count,
        MAX(bv.visit_date) AS last_visit,
        (SELECT b2.municipality
            FROM business_visits bv2
            INNER JOIN businesses b2 ON b2.id = bv2.business_id
            WHERE bv2.reviewer_id = u.id
            ORDER BY bv2.visit_date DESC, bv2.id DESC
            LIMIT 1) AS last_municipality
    FROM users u
    INNER JOIN business_visits bv ON bv.reviewer_id = u.id
    GROUP BY u.id, u.name
    ORDER BY last_visit DESC
    LIMIT 4")->fetchAll();

$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$verificationLabels = ['pendiente' => 'Pendiente de visita', 'aprobado' => 'Verificado', 'rechazado' => 'Rechazado'];
$subscriptionLabels = ['activa' => 'Activa', 'pendiente' => 'Pendiente', 'cancelada' => 'Cancelada'];
$pageQuery = $_GET;
unset($pageQuery['pagina']);
?><!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Panel de administración · Conoce Hidalgo</title>
    <link rel="icon" href="assets/logo-conoce-hidalgo.png" type="image/png">
    <link rel="stylesheet" href="assets/brand.css?v=3">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@700;800&display=swap" rel="stylesheet">
    <style>
        :root { --green:#075c3c; --green-dark:#073d2d; --orange:#d86b24; --ink:#18352c; --muted:#6d7c77; --paper:#fff; --canvas:#f2f5f7; --line:#e1e8e4; --blue:#35619a; }
        * { box-sizing:border-box; }
        body { margin:0; color:var(--ink); background:var(--canvas); font-family:'DM Sans',sans-serif; font-size:13px; }
        a { color:inherit; text-decoration:none; }
        button,input,select { font:inherit; }
        .sidebar { position:fixed; inset:0 auto 0 0; z-index:2; display:flex; flex-direction:column; width:218px; padding:19px 13px; border-right:1px solid var(--line); background:#fff; }
        .brand { display:flex; align-items:center; justify-content:center; padding:0 8px 22px; }
        .side-label { padding:0 9px 8px; color:#929d99; font-size:.55rem; font-weight:800; text-transform:uppercase; }
        .side-nav { display:grid; gap:3px; }
        .side-nav a { padding:10px 9px; border-radius:4px; color:#52625c; font-size:.68rem; font-weight:600; }
        .side-nav a.active { color:var(--green); background:#eaf4ee; }
        .side-nav a span { float:right; color:var(--orange); }
        .side-bottom { margin-top:auto; padding:12px 9px 0; border-top:1px solid var(--line); color:var(--muted); font-size:.6rem; line-height:1.5; }
        .workspace { min-height:100vh; margin-left:218px; }
        .topbar { display:flex; align-items:center; justify-content:space-between; min-height:54px; padding:0 25px; border-bottom:1px solid var(--line); background:#fff; }
        .topbar-title { color:var(--green-dark); font-size:.68rem; font-weight:800; }
        .account { display:flex; align-items:center; gap:9px; text-align:right; }
        .account b { display:block; font-size:.64rem; }
        .account small { display:block; color:var(--muted); font-size:.55rem; }
        .avatar { display:grid; place-items:center; width:29px; height:29px; border-radius:50%; color:#fff; background:var(--green); font-size:.62rem; font-weight:800; }
        .logout { padding:7px 10px; border:1px solid var(--line); border-radius:4px; color:var(--green); background:#fff; font-size:.62rem; font-weight:700; cursor:pointer; }
        main { width:min(1480px,100%); margin:auto; padding:25px; }
        .intro { display:flex; align-items:flex-end; justify-content:space-between; gap:18px; margin-bottom:17px; }
        .eyebrow { color:var(--green); font-size:.58rem; font-weight:800; text-transform:uppercase; }
        h1 { margin:6px 0 4px; color:#102f25; font-size:1.55rem; line-height:1.12; }
        .intro p { margin:0; color:var(--muted); font-size:.68rem; }
        .sync { color:var(--muted); font-size:.58rem; white-space:nowrap; }
        .metrics { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:10px; margin-bottom:13px; }
        .metric { min-height:94px; padding:14px; border:1px solid var(--line); border-radius:6px; background:#fff; }
        .metric-label { display:flex; align-items:center; justify-content:space-between; color:#5c6d66; font-size:.62rem; font-weight:600; }
        .metric-mark { display:grid; place-items:center; width:23px; height:23px; border-radius:4px; color:var(--green); background:#e7f3ec; font-size:.62rem; font-weight:800; }
        .metric strong { display:block; margin-top:9px; color:#122f26; font-size:1.3rem; line-height:1; }
        .metric small { display:block; margin-top:5px; color:var(--muted); font-size:.55rem; }
        .finance-details { position:relative; min-width:0; }
        .finance-trigger { display:block; width:100%; height:100%; color:inherit; text-align:left; cursor:pointer; }
        .finance-trigger::-webkit-details-marker { display:none; }
        .finance-trigger:focus-visible { outline:2px solid var(--green); outline-offset:2px; }
        .finance-panel { position:absolute; top:calc(100% + 8px); right:0; z-index:5; width:min(720px, calc(100vw - 260px)); max-height:75vh; overflow-y:auto; padding:15px; border:1px solid var(--line); border-radius:6px; background:#fff; box-shadow:0 12px 30px #18352c24; }
        .finance-panel-header { display:flex; align-items:center; justify-content:space-between; gap:12px; }
        .finance-panel h2 { margin:0; color:var(--green-dark); font-size:.86rem; }
        .finance-panel p { margin:5px 0 12px; color:var(--muted); font-size:.58rem; line-height:1.5; }
        .finance-close { padding:6px 9px; border:1px solid var(--line); border-radius:4px; color:var(--green-dark); background:#fff; font-size:.56rem; font-weight:700; cursor:pointer; }
        .finance-tabs { display:flex; gap:6px; margin-bottom:12px; border-bottom:1px solid var(--line); }
        .finance-tab { padding:8px 11px; border:0; border-bottom:2px solid transparent; color:var(--muted); background:transparent; font-size:.58rem; font-weight:700; cursor:pointer; }
        .finance-tab[aria-selected="true"] { border-bottom-color:var(--green); color:var(--green); }
        .finance-period[hidden] { display:none; }
        .finance-period-heading { display:flex; align-items:center; justify-content:space-between; gap:10px; margin-bottom:7px; }
        .finance-period-heading h3 { margin:0; color:var(--green-dark); font-size:.68rem; }
        .finance-totals { color:var(--muted); font-size:.53rem; line-height:1.6; text-align:right; }
        .finance-table-wrap { overflow-x:auto; }
        .finance-detail-table { width:100%; min-width:460px; border-collapse:collapse; text-align:left; }
        .finance-detail-table th,.finance-detail-table td { padding:8px; border-top:1px solid var(--line); font-size:.56rem; }
        .finance-detail-table th { color:#687871; background:#f6f8f7; font-size:.5rem; text-transform:uppercase; }
        .finance-detail-table td:last-child,.finance-detail-table th:last-child { text-align:right; white-space:nowrap; }
        .finance-empty { padding:10px 8px; color:var(--muted); font-size:.55rem; text-align:center; }
        .finance-note { display:block; margin-top:10px; color:var(--muted); font-size:.52rem; line-height:1.5; }
        .notice { display:flex; align-items:center; justify-content:space-between; gap:16px; margin-bottom:15px; padding:12px 15px; border-radius:6px; color:#fff; background:var(--green-dark); }
        .notice-copy { display:flex; align-items:center; gap:11px; }
        .notice-count { display:grid; place-items:center; flex:0 0 31px; height:31px; border-radius:4px; color:var(--green-dark); background:#d7eee2; font-size:.7rem; font-weight:800; }
        .notice strong { display:block; font-size:.66rem; }
        .notice p { margin:3px 0 0; color:#cce5d8; font-size:.57rem; }
        .notice a { padding:8px 10px; border-radius:4px; color:#fff; background:var(--orange); font-size:.58rem; font-weight:800; white-space:nowrap; }
        .directory { border:1px solid var(--line); border-radius:6px; background:#fff; }
        .directory-head { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:15px 15px 12px; }
        .directory-head h2 { margin:0; color:var(--green-dark); font-size:.86rem; }
        .directory-head p { margin:4px 0 0; color:var(--muted); font-size:.58rem; }
        .result-count { color:var(--muted); font-size:.58rem; white-space:nowrap; }
        .filters { display:grid; grid-template-columns:minmax(180px,1.4fr) repeat(3,minmax(130px,1fr)) auto; gap:7px; padding:0 15px 12px; }
        .filters input,.filters select { min-width:0; height:34px; padding:0 9px; border:1px solid #dfe7e3; border-radius:4px; color:var(--ink); background:#fff; font-size:.6rem; }
        .filter-actions { display:flex; gap:6px; }
        .filter-actions button,.filter-actions a { display:grid; place-items:center; height:34px; padding:0 10px; border:0; border-radius:4px; color:#fff; background:var(--green); font-size:.59rem; font-weight:800; cursor:pointer; }
        .filter-actions a { border:1px solid var(--line); color:var(--muted); background:#fff; }
        .quick-filters { display:flex; flex-wrap:wrap; align-items:center; gap:6px; padding:0 15px 12px; color:var(--muted); font-size:.55rem; }
        .quick-filters a { padding:5px 8px; border-radius:12px; color:#596a63; background:#f0f3f2; font-weight:700; }
        .quick-filters a.selected { color:#fff; background:var(--green); }
        .table-wrap { overflow-x:auto; border-top:1px solid var(--line); }
        table { width:100%; min-width:850px; border-collapse:collapse; text-align:left; }
        th { padding:10px 12px; color:#687871; background:#f6f8f7; font-size:.53rem; font-weight:800; text-transform:uppercase; white-space:nowrap; }
        td { padding:11px 12px; border-top:1px solid #edf0ee; color:#34483f; font-size:.59rem; vertical-align:middle; }
        tbody tr:hover { background:#fbfcfb; }
        .business-name { display:block; max-width:225px; color:#19392d; font-size:.63rem; font-weight:800; }
        .business-meta,.contact-meta { display:block; margin-top:4px; color:var(--muted); font-size:.54rem; }
        .contact-name { display:block; font-weight:700; }
        .badge { display:inline-flex; align-items:center; gap:5px; padding:5px 7px; border-radius:12px; font-size:.52rem; font-weight:800; white-space:nowrap; }
        .badge::before { width:5px; height:5px; border-radius:50%; background:currentColor; content:''; }
        .badge.aprobado,.badge.activa { color:#116448; background:#e4f4ea; }
        .badge.pendiente { color:#a65015; background:#fff0e2; }
        .badge.rechazado,.badge.cancelada,.badge.vencida,.badge.bloqueado { color:#a13d32; background:#fdebe8; }
        .verify-button { padding:6px 8px; border:0; border-radius:4px; color:#fff; background:var(--green); font-size:.54rem; font-weight:800; cursor:pointer; white-space:nowrap; }
        .published-label { color:#116448; font-size:.55rem; font-weight:800; white-space:nowrap; }
        .verification-actions { display:grid; gap:6px; min-width:155px; }
        .reject-details summary { color:#a13d32; font-size:.54rem; font-weight:800; cursor:pointer; }
        .reject-form { display:grid; gap:5px; width:190px; margin-top:5px; }
        .reject-form textarea { min-height:58px; padding:6px; border:1px solid #e7c9c4; border-radius:4px; font:inherit; font-size:.55rem; resize:vertical; }
        .reject-button { padding:6px 8px; border:0; border-radius:4px; color:#fff; background:#a13d32; font-size:.54rem; font-weight:800; cursor:pointer; }
        .delete-business-details summary { color:#8b241b; font-size:.54rem; font-weight:800; cursor:pointer; }
        .cancel-button { padding:6px 8px; border:1px solid var(--line); border-radius:4px; color:#52625c; background:#fff; font-size:.54rem; font-weight:800; cursor:pointer; }
        .delete-business-form { display:grid; gap:5px; width:190px; margin-top:5px; }
        .delete-business-form p { margin:0; color:#8b241b; font-size:.52rem; line-height:1.4; }
        .delete-business-form input { min-width:0; padding:6px; border:1px solid #e7c9c4; border-radius:4px; font:inherit; font-size:.55rem; }
        .delete-business-button { padding:6px 8px; border:0; border-radius:4px; color:#fff; background:#8b241b; font-size:.54rem; font-weight:800; cursor:pointer; }
        .delete-business-button:disabled { background:#89958f; cursor:not-allowed; }
        .suspended-label { color:#a13d32; font-size:.55rem; font-weight:800; white-space:nowrap; }
        .badge.neutral { color:#66746e; background:#eef1ef; }
        .provider { display:block; color:#284e3e; font-weight:700; }
        .amount { display:block; margin-top:4px; color:var(--muted); font-size:.54rem; }
        .grant-details { margin-top:7px; }
        .grant-details summary { color:var(--green); font-size:.53rem; font-weight:800; cursor:pointer; }
        .grant-form { display:grid; gap:5px; width:150px; margin-top:5px; }
        .grant-form label { display:grid; gap:3px; color:var(--muted); font-size:.52rem; }
        .grant-form input { width:100%; min-width:0; padding:6px; border:1px solid #dfe7e3; border-radius:4px; font:inherit; }
        .grant-form button { padding:6px 8px; border:0; border-radius:4px; color:#fff; background:var(--green); font-size:.54rem; font-weight:800; cursor:pointer; }
        .expiry-panel { margin:14px 0; padding:15px; border:1px solid var(--line); border-radius:6px; background:#fff; }
        .expiry-panel h2 { margin:0; color:var(--green-dark); font-size:.86rem; }
        .expiry-list { display:grid; gap:7px; margin:0; padding:0; list-style:none; }
        .expiry-item { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:9px 10px; border:1px solid var(--line); border-left:3px solid var(--orange); border-radius:4px; background:#fbfcfb; }
        .expiry-business { min-width:0; }
        .expiry-business strong,.expiry-business small { display:block; }
        .expiry-business strong { color:var(--green-dark); font-size:.61rem; }
        .expiry-business small { margin-top:3px; color:var(--muted); font-size:.53rem; }
        .expiry-days { flex:0 0 auto; text-align:right; }
        .expiry-days strong,.expiry-days small { display:block; }
        .expiry-days strong { color:#a65015; font-size:.62rem; }
        .expiry-days small { margin-top:3px; color:var(--muted); font-size:.52rem; }
        .expiry-empty { padding:14px 8px; color:var(--muted); background:#f6f8f7; font-size:.58rem; text-align:center; }
        .empty { padding:34px 16px; color:var(--muted); text-align:center; }
        .empty strong { display:block; margin-bottom:5px; color:var(--green-dark); font-size:.75rem; }
        .pagination { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:12px 15px; border-top:1px solid var(--line); color:var(--muted); font-size:.57rem; }
        .pagination-links { display:flex; gap:5px; }
        .pagination a,.pagination span { padding:6px 9px; border:1px solid var(--line); border-radius:4px; }
        .pagination .current { color:#fff; border-color:var(--green); background:var(--green); }
        .audit-section { display:grid; grid-template-columns:minmax(0,1.7fr) minmax(260px,.85fr); gap:12px; margin-top:14px; }
        .audit-panel { min-width:0; padding:16px; border:1px solid var(--line); border-radius:6px; background:#fff; }
        .audit-heading { display:flex; align-items:flex-start; justify-content:space-between; gap:12px; margin-bottom:13px; }
        .audit-heading h2 { margin:0; color:var(--green-dark); font-size:.86rem; }
        .audit-heading p { margin:4px 0 0; color:var(--muted); font-size:.58rem; line-height:1.5; }
        .audit-period { flex:0 0 auto; padding:5px 7px; border-radius:4px; color:#116448; background:#e4f4ea; font-size:.52rem; font-weight:800; }
        .municipality-list { display:grid; gap:11px; }
        .municipality-row { min-width:0; }
        .municipality-summary { display:flex; justify-content:space-between; gap:10px; margin-bottom:5px; font-size:.59rem; }
        .municipality-summary strong { overflow:hidden; text-overflow:ellipsis; }
        .municipality-summary span { flex:0 0 auto; color:#52625c; font-weight:700; }
        .audit-track { overflow:hidden; height:6px; border-radius:5px; background:#eaf0ed; }
        .audit-fill { height:100%; border-radius:inherit; background:#18734f; }
        .audit-fill.incomplete { background:var(--orange); }
        .audit-note { margin-top:13px; padding:10px; border-radius:4px; color:#52625c; background:#f5f8f6; font-size:.55rem; line-height:1.5; }
        .audit-note strong { display:block; margin-bottom:2px; color:var(--green-dark); }
        .auditor-list { display:grid; gap:8px; }
        .auditor-row { display:flex; align-items:center; gap:9px; padding:8px; border-radius:5px; background:#f4f7f6; }
        .auditor-avatar { display:grid; flex:0 0 28px; place-items:center; width:28px; height:28px; border-radius:50%; color:#fff; background:var(--green); font-size:.52rem; font-weight:800; }
        .auditor-info { min-width:0; flex:1; }
        .auditor-info strong { display:block; overflow:hidden; color:#233d32; font-size:.58rem; text-overflow:ellipsis; white-space:nowrap; }
        .auditor-info small { display:block; margin-top:3px; color:var(--muted); font-size:.52rem; }
        .auditor-count { flex:0 0 auto; color:#116448; font-size:.51rem; font-weight:800; }
        .audit-empty { padding:16px 8px; color:var(--muted); font-size:.58rem; text-align:center; }
        .announce-panel { margin-top:14px; }
        .announce-grid { display:grid; grid-template-columns:minmax(240px,1fr) minmax(0,1.4fr); gap:16px; }
        .announce-form { display:grid; gap:9px; align-content:start; }
        .announce-form label { display:grid; gap:4px; color:#52625c; font-size:.58rem; font-weight:700; }
        .announce-form input,.announce-form textarea,.announce-form select { min-width:0; padding:8px; border:1px solid #dfe7e3; border-radius:4px; color:var(--ink); background:#fff; font:inherit; font-size:.62rem; }
        .announce-form textarea { resize:vertical; }
        .announce-duration { display:grid; grid-template-columns:1fr 1fr; gap:8px; }
        .announce-form button:disabled { background:#89958f; cursor:not-allowed; }
        .announce-limit { color:#a13d32; font-size:.54rem; font-weight:700; }
        .announce-hint { color:var(--muted); font-size:.52rem; font-weight:500; }
        .announce-item .badge { margin-left:6px; }
        .announce-list { display:grid; gap:8px; align-content:start; }
        .announce-item { display:flex; justify-content:space-between; gap:10px; padding:10px; border:1px solid var(--line); border-left:4px solid var(--green); border-radius:5px; background:#f9fbfa; }
        .announce-item.is-off { border-left-color:#b5bfba; opacity:.65; }
        .announce-item strong { color:#19392d; font-size:.62rem; }
        .announce-item p { margin:4px 0; color:#52625c; font-size:.58rem; line-height:1.5; white-space:pre-line; }
        .announce-item small { color:var(--muted); font-size:.52rem; }
        @media (max-width:900px) { .announce-grid { grid-template-columns:1fr; } }
        @media (max-width:1050px) { .filters { grid-template-columns:repeat(2,minmax(0,1fr)); } .filter-actions { grid-column:1 / -1; } }
        @media (max-width:900px) { .audit-section { grid-template-columns:1fr; } }
        @media (max-width:760px) { .sidebar { position:static; width:auto; padding:10px 14px; border-right:0; border-bottom:1px solid var(--line); } .brand { padding:0 4px 10px; } .side-label,.side-bottom { display:none; } .side-nav { display:flex; gap:4px; overflow-x:auto; } .side-nav a { flex:0 0 auto; padding:8px; } .workspace { margin-left:0; } .topbar { padding:0 15px; } main { padding:18px 14px; } .metrics { grid-template-columns:repeat(2,minmax(0,1fr)); } .finance-panel { width:min(720px, calc(100vw - 28px)); } }
        @media (max-width:480px) { .topbar-title { font-size:.59rem; } .account { gap:6px; } .account div { display:none; } .intro { align-items:flex-start; flex-direction:column; gap:7px; } .sync { white-space:normal; } h1 { font-size:1.35rem; } .notice { align-items:flex-start; flex-direction:column; } .notice a { margin-left:42px; } .filters { grid-template-columns:1fr; } .filter-actions { grid-column:auto; } .directory-head { align-items:flex-start; flex-direction:column; } .result-count { white-space:normal; } .pagination { align-items:flex-start; flex-direction:column; } }
    </style>
</head>
<body>
    <aside class="sidebar">
        <a class="brand" href="admin.php"><img class="brand-logo admin-brand-logo" src="assets/logo-conoce-hidalgo.png" alt="Conoce Hidalgo"></a>
        <div class="side-label">Super admin</div>
        <nav class="side-nav" aria-label="Navegación administrativa">
            <a class="active" href="#resumen">Resumen</a>
            <a href="#comercios">Negocios registrados <span><?= number_format($metrics['total']); ?></span></a>
            <a href="admin.php?verificacion=pendiente#comercios">Verificaciones <span><?= number_format($metrics['pending']); ?></span></a>
            <a href="#suscripciones">Suscripciones <span><?= number_format(count($expiringSubscriptions)); ?></span></a>
            <a href="#auditorias">Auditorías físicas</a>
            <a href="#anuncios">Anuncios <span><?= $activeAnnouncements; ?>/3</span></a>
            <a href="#categorias">Categorías <span><?= count($categoryList); ?></span></a>
            <a href="cambiar-contrasena.php">Cambiar contraseña</a>
        </nav>
        <div class="side-bottom">Panel privado<br>Conoce Hidalgo</div>
    </aside>
    <div class="workspace">
        <header class="topbar">
            <span class="topbar-title">Panel Super Administrador</span>
            <div class="account"><div><b>JAIME TOLENTINO</b><small>Super administrador</small></div><span class="avatar">J</span><form method="POST"><input type="hidden" name="action" value="logout"><input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['admin_csrf']); ?>"><button class="logout" type="submit">Salir</button></form></div>
        </header>
        <main id="resumen">
            <section class="intro"><div><span class="eyebrow">Red estatal oficial de comercios</span><h1>Gestión global de comercios</h1><p>Consulta negocios registrados, verificaciones y suscripciones desde un solo lugar.</p></div><div class="sync">Datos actualizados al cargar esta página</div></section>
            <section class="metrics" aria-label="Resumen de comercios">
                <article class="metric"><div class="metric-label">Negocios registrados <span class="metric-mark">CH</span></div><strong><?= number_format($metrics['total']); ?></strong><small>En todo el directorio</small></article>
                <article class="metric"><div class="metric-label">Verificados <span class="metric-mark">OK</span></div><strong><?= number_format($metrics['verified']); ?></strong><small>Con revisión aprobada</small></article>
                <article class="metric"><div class="metric-label">Pendientes de visita <span class="metric-mark">!</span></div><strong><?= number_format($metrics['pending']); ?></strong><small>Requieren seguimiento</small></article>
                <details class="finance-details">
                    <summary class="metric finance-trigger"><div class="metric-label">Vigencias activas <span class="metric-mark">$</span></div><strong><?= number_format($metrics['subscribed']); ?></strong><small>Vigentes · clic para ver ingresos</small></summary>
                    <section class="finance-panel" aria-label="Control financiero de suscripciones">
                        <div class="finance-panel-header"><h2>Control financiero</h2><button class="finance-close" type="button" aria-label="Cerrar control financiero">Cerrar ×</button></div>
                        <p>Negocios y montos de los pagos confirmados, separados por vigencia de plan.</p>
                        <div class="finance-tabs" role="tablist" aria-label="Tipo de plan">
                            <?php foreach (['mensual', 'semestral', 'anual'] as $tabIndex => $periodKey): ?>
                                <button class="finance-tab" id="finance-tab-<?= $escape($periodKey); ?>" type="button" role="tab" aria-controls="finance-period-<?= $escape($periodKey); ?>" aria-selected="<?= $tabIndex === 0 ? 'true' : 'false'; ?>"><?= $escape(ucfirst($periodKey)); ?></button>
                            <?php endforeach; ?>
                        </div>
                        <?php foreach (['mensual', 'semestral', 'anual'] as $periodKey):
                            $periodSummary = $financialSummary[$periodKey];
                        ?>
                            <section class="finance-period" id="finance-period-<?= $escape($periodKey); ?>" role="tabpanel" aria-labelledby="finance-tab-<?= $escape($periodKey); ?>" <?= $periodKey !== 'mensual' ? 'hidden' : ''; ?>>
                                <div class="finance-period-heading">
                                    <h3>Planes <?= $escape($periodSummary['label']); ?></h3>
                                    <div class="finance-totals">
                                        Este mes: <?= number_format($periodSummary['month_count']); ?> cobros · $<?= number_format($periodSummary['month_amount'], 2); ?> MXN
                                        <br>Acumulado: <?= number_format($periodSummary['total_count']); ?> cobros · $<?= number_format($periodSummary['total_amount'], 2); ?> MXN
                                    </div>
                                </div>
                                <div class="finance-table-wrap">
                                    <table class="finance-detail-table">
                                        <thead><tr><th>Negocio</th><th>Municipio</th><th>Fecha de pago</th><th>Importe</th></tr></thead>
                                        <tbody>
                                            <?php if ($periodSummary['payments']): ?>
                                                <?php foreach ($periodSummary['payments'] as $payment): ?>
                                                    <tr><td><?= $escape($payment['business_name']); ?></td><td><?= $escape($payment['municipality']); ?></td><td><?= $escape(date('d/m/Y', strtotime($payment['start_date']))); ?></td><td>$<?= number_format((float) $payment['amount'], 2); ?> MXN</td></tr>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <tr><td class="finance-empty" colspan="4">Aún no hay pagos confirmados para este tipo de plan.</td></tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </section>
                        <?php endforeach; ?>
                        <small class="finance-note">El acumulado incluye pagos aprobados registrados desde que comenzó el seguimiento de pagos; autorizaciones recurrentes sin un cobro individual registrado no se contabilizan.</small>
                    </section>
                </details>
            </section>
            <?php if ($adminNotice !== ''): ?><div class="notice" role="status"><div class="notice-copy"><span class="notice-count">OK</span><div><strong><?= $escape($adminNotice); ?></strong></div></div></div><?php endif; ?>
            <?php if ($metrics['pending'] > 0): ?>
                <section class="notice"><div class="notice-copy"><span class="notice-count"><?= number_format($metrics['pending']); ?></span><div><strong>Negocios en espera de verificación presencial</strong><p>Revisa sus datos y consulta las solicitudes pendientes de visita.</p></div></div><a href="admin.php?verificacion=pendiente#comercios">Ver pendientes</a></section>
            <?php endif; ?>
            <section class="directory" id="comercios">
                <div class="directory-head"><div><h2>Directorio de comercios</h2><p>Propietarios, estado de verificación y datos de suscripción.</p></div><span class="result-count"><?= number_format($totalResults); ?> resultados</span></div>
                <form class="filters" method="GET" action="admin.php">
                    <input type="search" name="q" value="<?= $escape($search); ?>" placeholder="Buscar comercio, propietario o correo" aria-label="Buscar comercio, propietario o correo">
                    <select name="municipio" aria-label="Filtrar por municipio"><option value="">Todos los municipios</option><?php foreach ($municipalities as $option): ?><option value="<?= $escape($option); ?>" <?= $municipality === $option ? 'selected' : ''; ?>><?= $escape($option); ?></option><?php endforeach; ?></select>
                    <select name="verificacion" aria-label="Filtrar por verificación"><option value="">Todas las verificaciones</option><option value="pendiente" <?= $verification === 'pendiente' ? 'selected' : ''; ?>>Pendiente de visita</option><option value="aprobado" <?= $verification === 'aprobado' ? 'selected' : ''; ?>>Verificado</option><option value="rechazado" <?= $verification === 'rechazado' ? 'selected' : ''; ?>>Rechazado</option></select>
                    <select name="suscripcion" aria-label="Filtrar por suscripción"><option value="">Todas las suscripciones</option><option value="activa" <?= $subscription === 'activa' ? 'selected' : ''; ?>>Activa</option><option value="pendiente" <?= $subscription === 'pendiente' ? 'selected' : ''; ?>>Pendiente</option><option value="cancelada" <?= $subscription === 'cancelada' ? 'selected' : ''; ?>>Cancelada</option><option value="vencida" <?= $subscription === 'vencida' ? 'selected' : ''; ?>>Vencida</option><option value="sin_suscripcion" <?= $subscription === 'sin_suscripcion' ? 'selected' : ''; ?>>Sin suscripción</option></select>
                    <div class="filter-actions"><button type="submit">Filtrar</button><a href="admin.php" aria-label="Limpiar filtros" title="Limpiar filtros">Limpiar</a></div>
                </form>
                <div class="quick-filters"><span>Atajos:</span><a href="admin.php?verificacion=aprobado#comercios">Verificados</a><a href="admin.php?verificacion=pendiente#comercios">Requieren visita (<?= number_format($metrics['pending']); ?>)</a><a href="admin.php?suscripcion=activa#comercios">Suscripción activa (<?= number_format($metrics['subscribed']); ?>)</a></div>
                <?php if ($businesses): ?>
                    <div class="table-wrap"><table><thead><tr><th>Comercio y localidad</th><th>Propietario / contacto</th><th>Suscripción</th><th>Verificación</th><th>Registro</th><th>Acción</th></tr></thead><tbody>
                    <?php foreach ($businesses as $business):
                        $subscriptionStatus = $business['subscription_status'];
                        if ($subscriptionStatus === 'activa' && $business['end_date'] !== null && strtotime($business['end_date']) <= time()) {
                            $subscriptionStatus = 'vencida';
                        }
                        $isSubscriptionActive = $subscriptionStatus === 'activa';
                        $daysRemaining = $business['end_date'] !== null
                            ? max(0, (int) ceil((int) $business['seconds_remaining'] / 86400))
                            : null;
                        $subscriptionLabel = $subscriptionStatus === null ? 'Sin suscripción' : ($subscriptionLabels[$subscriptionStatus] ?? 'Sin suscripción');
                        $subscriptionClass = $subscriptionStatus ?? 'neutral';
                    ?>
                        <tr>
                            <td><span class="business-name"><?= $escape($business['name']); ?></span><span class="business-meta"><?= $escape($business['category']); ?> · <?= $escape($business['municipality']); ?></span><?php if ($business['photo_paths'] || $business['video_path']): ?><span class="business-meta">Evidencia: <?php foreach (array_filter(explode('|', (string) $business['photo_paths'])) as $photoNumber => $photoPath): ?><a href="<?= $escape($photoPath); ?>" target="_blank" rel="noopener noreferrer">Foto <?= $photoNumber + 1; ?></a> <?php endforeach; ?><?php if ($business['video_path']): ?><a href="<?= $escape($business['video_path']); ?>" target="_blank" rel="noopener noreferrer">Video</a><?php endif; ?></span><?php endif; ?></td>
                            <td><span class="contact-name"><?= $escape($business['owner_name']); ?></span><span class="contact-meta"><?= $escape($business['owner_email']); ?><?= $business['phone'] ? ' · ' . $escape($business['phone']) : ''; ?></span><?php if ($business['owner_status'] === 'bloqueado'): ?><span class="suspended-label">Cuenta suspendida: <?= $escape($business['suspension_reason']); ?></span><?php endif; ?></td>
                            <td>
                                <span class="badge <?= $escape($subscriptionClass); ?>"><?= $escape($subscriptionLabel); ?></span>
                                <span class="amount">
                                    <?php if ($business['provider'] === 'manual'): ?>
                                        Activación manual<?= $business['end_date'] ? ' · hasta ' . $escape(date('d/m/Y', strtotime($business['end_date']))) : ''; ?>
                                    <?php elseif ($business['provider']): ?>
                                        <?= $escape($business['provider']); ?> · $<?= number_format((float) $business['amount'], 2); ?> MXN
                                    <?php else: ?>
                                        Sin plan registrado
                                    <?php endif; ?>
                                </span>
                                <?php if ($daysRemaining !== null): ?>
                                    <span class="amount"><?= $daysRemaining > 0 ? 'Quedan ' . number_format($daysRemaining) . ' días' : '0 días restantes'; ?></span>
                                <?php endif; ?>
                                <?php if ($business['owner_status'] !== 'bloqueado' && $business['verification_status'] === 'aprobado'): ?>
                                    <details class="grant-details">
                                        <summary>Asignar meses</summary>
                                        <form class="grant-form" method="POST">
                                            <input type="hidden" name="action" value="grant_subscription">
                                            <input type="hidden" name="business_id" value="<?= (int) $business['id']; ?>">
                                            <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['admin_csrf']); ?>">
                                            <label>Meses (30 días c/u, máximo 36)<input type="number" name="months" min="1" max="36" value="1" required></label>
                                            <button type="submit">Aplicar meses</button>
                                        </form>
                                    </details>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge <?= $escape($business['verification_status']); ?>"><?= $escape($verificationLabels[$business['verification_status']] ?? $business['verification_status']); ?></span></td>
                            <td><?= $escape(date('d/m/Y', strtotime($business['created_at']))); ?></td>
                            <td>
                                <div class="verification-actions">
                                    <?php if ($business['owner_status'] === 'bloqueado'): ?>
                                        <span class="suspended-label">Negocio retirado y suspendido</span>
                                        <form method="POST" onsubmit="return confirm('¿Desuspender este negocio? El propietario podrá volver a ingresar.');">
                                            <input type="hidden" name="action" value="reactivate_business">
                                            <input type="hidden" name="business_id" value="<?= (int) $business['id']; ?>">
                                            <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['admin_csrf']); ?>">
                                            <button class="verify-button" type="submit">Desuspender negocio</button>
                                        </form>
                                    <?php else: ?>
                                        <?php if ($business['verification_status'] !== 'aprobado'): ?>
                                            <details class="grant-details">
                                                <summary>Verificar y asignar meses</summary>
                                                <form class="grant-form" method="POST">
                                                    <input type="hidden" name="action" value="verify_and_activate">
                                                    <input type="hidden" name="business_id" value="<?= (int) $business['id']; ?>">
                                                    <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['admin_csrf']); ?>">
                                                    <label>Meses (30 días c/u, máximo 36)<input type="number" name="months" min="1" max="36" required></label>
                                                    <button class="verify-button" type="submit">Verificar y aplicar meses</button>
                                                </form>
                                            </details>
                                        <?php elseif (!$business['is_published'] && $isSubscriptionActive): ?>
                                            <form method="POST">
                                                <input type="hidden" name="action" value="verify_and_publish">
                                                <input type="hidden" name="business_id" value="<?= (int) $business['id']; ?>">
                                                <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['admin_csrf']); ?>">
                                                <button class="verify-button" type="submit">Publicar ficha</button>
                                            </form>
                                        <?php elseif ($isSubscriptionActive && $business['is_published']): ?>
                                            <span class="published-label">Visible al público</span>
                                        <?php else: ?>
                                            <span class="suspended-label">Ficha pausada: asigna vigencia</span>
                                        <?php endif; ?>
                                        <details class="reject-details"><summary><?= $business['verification_status'] === 'rechazado' ? 'Editar motivo de rechazo' : 'Rechazar negocio'; ?></summary><form class="reject-form" method="POST"><input type="hidden" name="action" value="reject_business"><input type="hidden" name="business_id" value="<?= (int) $business['id']; ?>"><input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['admin_csrf']); ?>"><textarea name="rejection_reason" maxlength="2000" placeholder="Explica qué debe corregir el negocio" required><?= $escape($business['rejection_reason']); ?></textarea><button class="reject-button" type="submit">Confirmar rechazo</button><button class="cancel-button" type="button" data-cancel>Cancelar ×</button></form></details>
                                        <details class="reject-details"><summary>Retirar y suspender</summary><form class="reject-form" method="POST"><input type="hidden" name="action" value="remove_business"><input type="hidden" name="business_id" value="<?= (int) $business['id']; ?>"><input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['admin_csrf']); ?>"><textarea name="suspension_reason" maxlength="2000" placeholder="Motivo que verá el propietario al ingresar" required></textarea><button class="reject-button" type="submit">Retirar y suspender cuenta</button><button class="cancel-button" type="button" data-cancel>Cancelar ×</button></form></details>
                                    <?php endif; ?>
                                    <details class="delete-business-details"><summary>Eliminar definitivamente</summary><form class="delete-business-form" method="POST" onsubmit="return confirm('Esta acción eliminará permanentemente el negocio, su cuenta y los datos relacionados. No se puede deshacer. ¿Continuar?');"><input type="hidden" name="action" value="delete_business"><input type="hidden" name="business_id" value="<?= (int) $business['id']; ?>"><input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['admin_csrf']); ?>"><p>Elimina negocio, propietario y registros asociados. Esta acción es irreversible. Ingresa el código para confirmar:</p><input type="password" name="confirmation_code" inputmode="numeric" autocomplete="off" aria-label="Código de confirmación para eliminar" required><button class="delete-business-button" type="submit" <?= $config['business_deletion_code'] === '' ? 'disabled' : ''; ?>>Eliminar permanentemente</button><button class="cancel-button" type="button" data-cancel>Cancelar ×</button><?php if ($config['business_deletion_code'] === ''): ?><p>Configura SUPERADMIN_DELETE_CODE en Apache/PHP para habilitar esta acción.</p><?php endif; ?></form></details>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody></table></div>
                <?php else: ?>
                    <div class="empty"><strong><?= $totalResults === 0 && !$search && !$municipality && !$verification && !$subscription ? 'Aún no hay comercios registrados' : 'No encontramos comercios con esos filtros'; ?></strong><span><?= $totalResults === 0 && !$search && !$municipality && !$verification && !$subscription ? 'Los negocios aparecerán aquí cuando envíen su registro.' : 'Prueba con otros criterios o limpia los filtros.'; ?></span></div>
                <?php endif; ?>
                <?php if ($totalPages > 1): ?><nav class="pagination" aria-label="Paginación"><span>Página <?= number_format($page); ?> de <?= number_format($totalPages); ?></span><div class="pagination-links"><?php if ($page > 1): $pageQuery['pagina'] = $page - 1; ?><a href="?<?= $escape(http_build_query($pageQuery)); ?>#comercios">Anterior</a><?php endif; ?><?php for ($pageNumber = max(1, $page - 2); $pageNumber <= min($totalPages, $page + 2); $pageNumber++): $pageQuery['pagina'] = $pageNumber; ?><a class="<?= $pageNumber === $page ? 'current' : ''; ?>" href="?<?= $escape(http_build_query($pageQuery)); ?>#comercios"><?= number_format($pageNumber); ?></a><?php endfor; ?><?php if ($page < $totalPages): $pageQuery['pagina'] = $page + 1; ?><a href="?<?= $escape(http_build_query($pageQuery)); ?>#comercios">Siguiente</a><?php endif; ?></div></nav><?php endif; ?>
            </section>
            <section class="audit-panel expiry-panel" id="suscripciones" aria-label="Vigencias de negocios ordenadas por vencimiento">
                <div class="audit-heading"><div><h2>Vigencias por vencer</h2><p>Negocios ordenados desde los que tienen menos días disponibles. Las vigencias vencidas aparecen primero.</p></div></div>
                <?php if ($expiringSubscriptions): ?>
                    <ol class="expiry-list">
                        <?php foreach ($expiringSubscriptions as $expiringSubscription):
                            $secondsRemaining = (int) $expiringSubscription['seconds_remaining'];
                            $daysRemaining = max(0, (int) ceil($secondsRemaining / 86400));
                        ?>
                            <li class="expiry-item">
                                <div class="expiry-business">
                                    <strong><?= $escape($expiringSubscription['name']); ?></strong>
                                    <small><?= $escape($expiringSubscription['owner_name']); ?> · <?= $escape($expiringSubscription['municipality']); ?> · <?= $escape($expiringSubscription['owner_email']); ?></small>
                                </div>
                                <div class="expiry-days">
                                    <strong><?= $daysRemaining > 0 ? 'Quedan ' . number_format($daysRemaining) . ' días' : '0 días disponibles'; ?></strong>
                                    <small><?= $secondsRemaining > 0 ? 'Vence el ' : 'Venció el '; ?><?= $escape(date('d/m/Y', strtotime($expiringSubscription['end_date']))); ?></small>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php else: ?>
                    <div class="expiry-empty">Todavía no hay negocios con una vigencia asignada.</div>
                <?php endif; ?>
            </section>
            <section class="audit-section" id="auditorias" aria-label="Auditorías físicas">
                <article class="audit-panel">
                    <div class="audit-heading"><div><span class="eyebrow">Estándar de confianza Guía Hidalgo</span><h2>Avance de auditorías físicas por municipio</h2><p>Porcentaje de comercios verificados respecto al total registrado en cada municipio.</p></div><span class="audit-period">Datos registrados</span></div>
                    <?php if ($municipalAudits): ?>
                        <div class="municipality-list">
                            <?php foreach ($municipalAudits as $audit):
                                $auditPercent = $audit['total'] > 0 ? (int) round(((int) $audit['verified'] / (int) $audit['total']) * 100) : 0;
                            ?>
                                <div class="municipality-row">
                                    <div class="municipality-summary"><strong><?= $escape($audit['municipality']); ?></strong><span><?= number_format((int) $audit['verified']); ?> / <?= number_format((int) $audit['total']); ?> verificados (<?= number_format($auditPercent); ?>%)</span></div>
                                    <div class="audit-track" role="progressbar" aria-label="Avance de auditorías en <?= $escape($audit['municipality']); ?>" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $auditPercent; ?>"><div class="audit-fill <?= $auditPercent < 70 ? 'incomplete' : ''; ?>" style="width:<?= $auditPercent; ?>%"></div></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="audit-empty">Aún no hay comercios para mostrar.</div>
                    <?php endif; ?>
                    <div class="audit-note"><strong><?= number_format(array_sum(array_map(static fn ($audit) => (int) $audit['verified'], $municipalAudits))); ?> comercios verificados en total</strong>El avance de cada barra es: negocios verificados ÷ negocios registrados del municipio.</div>
                </article>
                <article class="audit-panel">
                    <div class="audit-heading"><div><h2>Actividad de inspectores</h2><p>Personal con visitas registradas y municipio de su última actividad.</p></div><span class="audit-period">En terreno</span></div>
                    <?php if ($auditors): ?>
                        <div class="auditor-list">
                            <?php foreach ($auditors as $auditor):
                                $initials = mb_strtoupper(mb_substr($auditor['name'], 0, 2, 'UTF-8'), 'UTF-8');
                            ?>
                                <div class="auditor-row"><span class="auditor-avatar" aria-hidden="true"><?= $escape($initials); ?></span><div class="auditor-info"><strong><?= $escape($auditor['name']); ?></strong><small>Última visita: <?= $escape($auditor['last_municipality']); ?> · <?= $escape(date('d/m/Y', strtotime($auditor['last_visit']))); ?></small></div><span class="auditor-count"><?= number_format((int) $auditor['visit_count']); ?> visitas</span></div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="audit-empty">Las visitas realizadas aparecerán aquí junto con el personal que las registró.</div>
                    <?php endif; ?>
                    <div class="audit-note"><strong>Monitoreo GPS no disponible</strong>El sistema todavía no almacena la ubicación en tiempo real de los inspectores.</div>
                </article>
            </section>
            <section class="audit-panel announce-panel" id="anuncios" aria-label="Anuncios del sitio">
                <div class="audit-heading"><div><span class="eyebrow">Comunicados públicos</span><h2>Anuncios para todos los visitantes</h2><p>Máximo 3 anuncios activos al mismo tiempo. Los visitantes los ven en el inicio y pasan al siguiente deslizando.</p></div><span class="audit-period"><?= $activeAnnouncements; ?> / 3 activos</span></div>
                <?php if ($announcementsError): ?>
                    <div class="audit-empty">No se pudo cargar la tabla de anuncios. Aplica la migración <code>018_global_categories_and_announcements.sql</code>.</div>
                <?php else: ?>
                    <div class="announce-grid">
                        <form class="announce-form" method="POST" action="admin.php#anuncios" enctype="multipart/form-data">
                            <input type="hidden" name="action" value="create_announcement">
                            <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['admin_csrf']); ?>">
                            <label>Título<input type="text" name="title" maxlength="150" required <?= $activeAnnouncements >= 3 ? 'disabled' : ''; ?>></label>
                            <label>Mensaje<textarea name="content" maxlength="1000" rows="4" required <?= $activeAnnouncements >= 3 ? 'disabled' : ''; ?>></textarea></label>
                            <label>Imagen o video (opcional)<input type="file" name="media" accept="image/jpeg,image/png,image/webp,video/mp4,video/webm" <?= $activeAnnouncements >= 3 ? 'disabled' : ''; ?>><small class="announce-hint">JPG, PNG o WEBP hasta 5 MB · MP4 o WEBM hasta 30 MB y máximo 1 minuto</small></label>
                            <div class="announce-duration">
                                <label>Duración<input type="number" name="duration_amount" min="1" max="8760" value="1" required <?= $activeAnnouncements >= 3 ? 'disabled' : ''; ?>></label>
                                <label>Unidad<select name="duration_unit" <?= $activeAnnouncements >= 3 ? 'disabled' : ''; ?>><option value="horas">Horas</option><option value="dias" selected>Días</option></select></label>
                            </div>
                            <button class="verify-button" type="submit" <?= $activeAnnouncements >= 3 ? 'disabled' : ''; ?>>Publicar anuncio</button>
                            <?php if ($activeAnnouncements >= 3): ?><small class="announce-limit">Ya hay 3 anuncios activos. Elimina uno para publicar otro.</small><?php endif; ?>
                        </form>
                        <div class="announce-list">
                            <?php if ($announcements): foreach ($announcements as $item): ?>
                                <article class="announce-item <?= (int) $item['is_active'] === 1 ? '' : 'is-off'; ?>">
                                    <div><strong><?= $escape($item['title']); ?></strong><?php if ($item['media_path']): ?><span class="badge neutral"><?= $item['media_type'] === 'video' ? 'Con video' : 'Con imagen'; ?></span><?php endif; ?><p><?= $escape($item['content']); ?></p><small><?= (int) $item['is_active'] === 1 ? 'Activo hasta ' : 'Finalizó el '; ?><?= $escape(date('d/m/Y H:i', strtotime($item['ends_at']))); ?></small></div>
                                    <?php if ((int) $item['is_active'] === 1): ?>
                                        <form method="POST" action="admin.php#anuncios" onsubmit="return confirm('¿Eliminar este anuncio? Se borrará de forma definitiva.');"><input type="hidden" name="action" value="retire_announcement"><input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['admin_csrf']); ?>"><input type="hidden" name="announcement_id" value="<?= (int) $item['id']; ?>"><button class="reject-button" type="submit">Eliminar</button></form>
                                    <?php endif; ?>
                                </article>
                            <?php endforeach; else: ?>
                                <div class="audit-empty">Aún no has publicado anuncios.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </section>
            <section class="audit-panel announce-panel" id="categorias" aria-label="Categorías de negocios">
                <div class="audit-heading"><div><span class="eyebrow">Catálogo</span><h2>Categorías de negocios</h2><p>Las categorías nuevas aparecen en el registro y el buscador. Al eliminar una, solo se permite si no tiene negocios vinculados.</p></div><span class="audit-period"><?= count($categoryList); ?> categorías</span></div>
                <?php if ($categoriesError): ?>
                    <div class="audit-empty">No se pudieron cargar las categorías.</div>
                <?php else: ?>
                    <div class="announce-grid">
                        <form class="announce-form" method="POST" action="admin.php#categorias">
                            <input type="hidden" name="action" value="create_category">
                            <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['admin_csrf']); ?>">
                            <label>Nueva categoría<input type="text" name="category_name" minlength="2" maxlength="80" required></label>
                            <button class="verify-button" type="submit">Crear categoría</button>
                        </form>
                        <div class="announce-list">
                            <?php foreach ($categoryList as $item): ?>
                                <article class="announce-item">
                                    <div><strong><?= $escape($item['name']); ?></strong><small><?= (int) $item['business_count']; ?> negocio(s) vinculados</small></div>
                                    <?php if ((int) $item['business_count'] > 0): ?><button class="reject-button" type="button" disabled title="Tiene negocios vinculados" style="opacity:.45;cursor:not-allowed">Eliminar</button><?php else: ?><form method="POST" action="admin.php#categorias" onsubmit="return confirm('¿Eliminar esta categoría?');"><input type="hidden" name="action" value="delete_category"><input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['admin_csrf']); ?>"><input type="hidden" name="category_id" value="<?= (int) $item['id']; ?>"><button class="reject-button" type="submit">Eliminar</button></form><?php endif; ?>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </section>
        </main>
    </div>
    <script>
        const announceMediaInput = document.querySelector('.announce-form input[name="media"]');
        if (announceMediaInput) {
            announceMediaInput.addEventListener('change', () => {
                announceMediaInput.setCustomValidity('');
                const file = announceMediaInput.files[0];
                if (!file || !file.type.startsWith('video/')) return;

                const videoUrl = URL.createObjectURL(file);
                const video = document.createElement('video');
                video.preload = 'metadata';
                video.onloadedmetadata = () => {
                    URL.revokeObjectURL(videoUrl);
                    announceMediaInput.setCustomValidity(
                        video.duration > 60
                            ? 'El video del anuncio no debe durar más de 1 minuto.'
                            : ''
                    );
                };
                video.onerror = () => {
                    URL.revokeObjectURL(videoUrl);
                    announceMediaInput.setCustomValidity('Selecciona un video MP4 o WEBM válido.');
                };
                video.src = videoUrl;
            });
        }
        document.querySelectorAll('[data-cancel]').forEach((button) => {
            button.addEventListener('click', () => {
                const details = button.closest('details');
                button.closest('form').reset();
                if (details) {
                    details.open = false;
                }
            });
        });
        document.querySelectorAll('.finance-details').forEach((details) => {
            const closeButton = details.querySelector('.finance-close');
            const tabs = details.querySelectorAll('.finance-tab');
            const panels = details.querySelectorAll('.finance-period');

            closeButton.addEventListener('click', () => {
                details.open = false;
                details.querySelector('.finance-trigger').focus();
            });

            tabs.forEach((tab) => {
                tab.addEventListener('click', () => {
                    tabs.forEach((item) => item.setAttribute('aria-selected', String(item === tab)));
                    panels.forEach((panel) => {
                        panel.hidden = panel.id !== tab.getAttribute('aria-controls');
                    });
                });
            });
        });
    </script>
    <script src="assets/collapse.js?v=1"></script>
</body>
</html>
