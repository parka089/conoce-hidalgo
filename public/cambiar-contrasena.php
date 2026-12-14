<?php
require_once __DIR__ . '/../app/Auth.php';
require_once __DIR__ . '/../app/Database.php';
require_once __DIR__ . '/../app/Consent.php';

use App\Auth;
use App\Database;

\App\Consent::requireAcceptance();
Auth::startSession();
Auth::requireRole('superadmin', 'negocio');
$user = Auth::user();

if (!isset($_SESSION['password_csrf'])) {
    $_SESSION['password_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['password_csrf'];
$error = '';
$notice = $_SESSION['password_notice'] ?? '';
unset($_SESSION['password_notice']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrfToken, $_POST['csrf_token'])) {
        http_response_code(403);
        exit('Solicitud no válida.');
    }

    $currentPassword = $_POST['current_password'] ?? null;
    $newPassword = $_POST['new_password'] ?? null;
    $confirmPassword = $_POST['confirm_password'] ?? null;
    if (!is_string($currentPassword) || !is_string($newPassword) || !is_string($confirmPassword)) {
        $error = 'Completa los campos de contraseña correctamente.';
    } elseif (!hash_equals($newPassword, $confirmPassword)) {
        $error = 'La confirmación no coincide con la nueva contraseña.';
    } elseif (mb_strlen($newPassword, 'UTF-8') < 8
        || preg_match('/\p{Lu}/u', $newPassword) !== 1
        || preg_match('/\p{Ll}/u', $newPassword) !== 1
        || preg_match('/\p{N}/u', $newPassword) !== 1
        || preg_match('/[^\p{L}\p{N}\s]/u', $newPassword) !== 1) {
        $error = 'La contraseña debe tener al menos 8 caracteres e incluir una mayúscula, una minúscula, un número y un símbolo.';
    } else {
        $connection = Database::getConnection();
        $passwordQuery = $connection->prepare("SELECT password_hash FROM users WHERE id = :user_id AND role IN ('superadmin', 'negocio') LIMIT 1");
        $passwordQuery->execute(['user_id' => $user['id']]);
        $currentHash = $passwordQuery->fetchColumn();

        if (!is_string($currentHash) || !password_verify($currentPassword, $currentHash)) {
            $error = 'La contraseña actual es incorrecta.';
        } elseif (password_verify($newPassword, $currentHash)) {
            $error = 'La nueva contraseña debe ser diferente a la actual.';
        } else {
            $updatePassword = $connection->prepare("UPDATE users SET password_hash = :password_hash WHERE id = :user_id AND password_hash = :current_hash AND role IN ('superadmin', 'negocio')");
            $updatePassword->execute([
                'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                'user_id' => $user['id'],
                'current_hash' => $currentHash,
            ]);
            if ($updatePassword->rowCount() !== 1) {
                $error = 'No se pudo actualizar la contraseña. Vuelve a intentarlo.';
            } else {
                session_regenerate_id(true);
                $_SESSION['password_notice'] = 'Tu contraseña se actualizó correctamente.';
                header('Location: cambiar-contrasena.php');
                exit;
            }
        }
    }
}

$backLink = $user['role'] === 'superadmin' ? 'admin.php' : 'mi-negocio.php';
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cambiar contraseña | Conoce Hidalgo</title>
    <style>
        body { margin:0; padding:24px; color:#19392d; background:#f3f6f4; font:16px/1.5 Arial,sans-serif; }
        main { width:min(100%,520px); margin:7vh auto; padding:28px; border:1px solid #dce5df; border-radius:10px; background:#fff; box-shadow:0 8px 24px #19392d12; }
        h1 { margin:0 0 8px; font-size:1.55rem; }
        p { color:#52625c; }
        form { display:grid; gap:12px; margin-top:22px; }
        label { display:grid; gap:6px; font-weight:700; }
        input { box-sizing:border-box; width:100%; padding:11px; border:1px solid #cbd8d0; border-radius:5px; font:inherit; }
        button,.back { display:inline-block; padding:10px 14px; border:0; border-radius:5px; color:#fff; background:#176044; font:inherit; font-weight:700; text-decoration:none; cursor:pointer; }
        .back { margin-top:16px; color:#176044; background:#e9f2ec; }
        .notice,.error { padding:11px; border-radius:5px; }
        .notice { color:#15563b; background:#e7f4eb; }
        .error { color:#8c2f25; background:#fff0ed; }
        .hint { margin:0; font-size:.9rem; }
    </style>
</head>
<body>
    <main>
        <h1>Cambiar contraseña</h1>
        <p>Actualiza la contraseña de tu cuenta <?= $escape($user['email']); ?>.</p>
        <?php if ($notice !== ''): ?><p class="notice" role="status"><?= $escape($notice); ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p class="error" role="alert"><?= $escape($error); ?></p><?php endif; ?>
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken); ?>">
            <label>Contraseña actual<input name="current_password" type="password" autocomplete="current-password" required></label>
            <label>Nueva contraseña<input name="new_password" type="password" minlength="8" autocomplete="new-password" required></label>
            <label>Confirmar nueva contraseña<input name="confirm_password" type="password" minlength="8" autocomplete="new-password" required></label>
            <p class="hint">Debe tener al menos 8 caracteres e incluir mayúscula, minúscula, número y símbolo.</p>
            <button type="submit">Guardar nueva contraseña</button>
        </form>
        <a class="back" href="<?= $escape($backLink); ?>">Volver al panel</a>
    </main>
</body>
</html>
