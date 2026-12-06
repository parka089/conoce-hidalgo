<?php
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../app/Database.php';
require_once __DIR__ . '/../app/Mailer.php';
require_once __DIR__ . '/../app/Consent.php';

use App\Database;
use App\Mailer;

\App\Consent::requireAcceptance();
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

if (!isset($_SESSION['password_reset_csrf'])) {
    $_SESSION['password_reset_csrf'] = bin2hex(random_bytes(32));
}

$error = '';
$notice = '';
$resetEmail = $_SESSION['password_reset_email'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!is_string($csrfToken) || !hash_equals($_SESSION['password_reset_csrf'], $csrfToken)) {
        http_response_code(403);
        exit('Solicitud no válida.');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'change_email') {
        unset($_SESSION['password_reset_email']);
        $resetEmail = '';
    } elseif ($action === 'send_code') {
        $email = trim($_POST['email'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Escribe un correo electrónico válido.';
        } elseif (!Mailer::isConfigured()) {
            $error = 'La recuperación por correo aún no está configurada en el servidor. Contacta al administrador.';
        } else {
            try {
                $connection = Database::getConnection();
                $connection->beginTransaction();

                $userQuery = $connection->prepare(
                    "SELECT id, name, email FROM users
                    WHERE email = :email
                        AND role IN ('superadmin', 'negocio')
                        AND status <> 'bloqueado'
                        AND (role <> 'superadmin' OR status = 'activo')
                    LIMIT 1 FOR UPDATE"
                );
                $userQuery->execute(['email' => $email]);
                $user = $userQuery->fetch();

                if ($user) {
                    $resetQuery = $connection->prepare('SELECT last_sent_at, send_count, send_window_started_at FROM password_reset_codes WHERE user_id = :user_id FOR UPDATE');
                    $resetQuery->execute(['user_id' => $user['id']]);
                    $resetChallenge = $resetQuery->fetch();
                    $currentTime = time();
                    $windowStartedAt = $resetChallenge ? strtotime($resetChallenge['send_window_started_at']) : $currentTime;
                    $sendCount = $resetChallenge ? (int) $resetChallenge['send_count'] : 0;

                    if ($resetChallenge && $currentTime - strtotime($resetChallenge['last_sent_at']) < 60) {
                        $connection->commit();
                    } elseif ($resetChallenge && $currentTime - $windowStartedAt < 3600 && $sendCount >= 5) {
                        $connection->commit();
                    } else {
                        $code = (string) random_int(0, 999999);
                        $code = str_pad($code, 6, '0', STR_PAD_LEFT);
                        $codeHash = password_hash($code, PASSWORD_DEFAULT);
                        $now = date('Y-m-d H:i:s', $currentTime);
                        $expiresAt = date('Y-m-d H:i:s', $currentTime + 900);
                        $newSendWindow = !$resetChallenge || $currentTime - $windowStartedAt >= 3600;
                        $nextWindowStartedAt = $newSendWindow
                            ? $now
                            : $resetChallenge['send_window_started_at'];
                        $nextSendCount = $newSendWindow ? 1 : $sendCount + 1;

                        $saveCode = $connection->prepare(
                            'INSERT INTO password_reset_codes
                                (user_id, code_hash, expires_at, attempts, last_sent_at, send_count, send_window_started_at)
                            VALUES (:user_id, :code_hash, :expires_at, 0, :last_sent_at, :send_count, :send_window_started_at)
                            ON DUPLICATE KEY UPDATE code_hash = VALUES(code_hash), expires_at = VALUES(expires_at),
                                attempts = 0, last_sent_at = VALUES(last_sent_at), send_count = VALUES(send_count),
                                send_window_started_at = VALUES(send_window_started_at)'
                        );
                        $saveCode->execute([
                            'user_id' => $user['id'],
                            'code_hash' => $codeHash,
                            'expires_at' => $expiresAt,
                            'last_sent_at' => $now,
                            'send_count' => $nextSendCount,
                            'send_window_started_at' => $nextWindowStartedAt,
                        ]);

                        Mailer::sendPasswordResetCode($user['email'], $code);
                        $connection->commit();
                    }
                } else {
                    $connection->commit();
                }

                $_SESSION['password_reset_email'] = $email;
                $resetEmail = $email;
                $notice = 'Si encontramos una cuenta con acceso para ese correo, enviaremos un código de verificación. Revisa también la carpeta de spam.';
            } catch (Throwable $exception) {
                if (isset($connection) && $connection->inTransaction()) {
                    $connection->rollBack();
                }
                error_log('Password reset code request failed.');
                $error = 'No fue posible enviar el código. Inténtalo más tarde o contacta al administrador.';
            }
        }
    } elseif ($action === 'reset_password') {
        $email = $_SESSION['password_reset_email'] ?? '';
        $code = trim($_POST['verification_code'] ?? '');
        $password = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if ($email === '' || !preg_match('/^\d{6}$/', $code)) {
            $error = 'Escribe el código de seis dígitos que recibiste por correo.';
        } elseif (strlen($password) < 8) {
            $error = 'La nueva contraseña debe tener al menos 8 caracteres.';
        } elseif ($password !== $confirmPassword) {
            $error = 'Las contraseñas no coinciden.';
        } else {
            try {
                $connection = Database::getConnection();
                $connection->beginTransaction();

                $challengeQuery = $connection->prepare(
                    "SELECT r.user_id, r.code_hash, r.expires_at, r.attempts
                    FROM password_reset_codes r
                    INNER JOIN users u ON u.id = r.user_id
                    WHERE u.email = :email
                        AND u.role IN ('superadmin', 'negocio')
                        AND u.status <> 'bloqueado'
                        AND (u.role <> 'superadmin' OR u.status = 'activo')
                    LIMIT 1 FOR UPDATE"
                );
                $challengeQuery->execute(['email' => $email]);
                $challenge = $challengeQuery->fetch();

                if (!$challenge || (int) $challenge['attempts'] >= 5 || strtotime($challenge['expires_at']) < time()) {
                    if ($challenge) {
                        $deleteExpired = $connection->prepare('DELETE FROM password_reset_codes WHERE user_id = :user_id');
                        $deleteExpired->execute(['user_id' => $challenge['user_id']]);
                    }
                    $connection->commit();
                    $error = 'El código venció o ya no es válido. Solicita uno nuevo.';
                } elseif (!password_verify($code, $challenge['code_hash'])) {
                    $attempt = $connection->prepare(
                        'UPDATE password_reset_codes SET attempts = attempts + 1 WHERE user_id = :user_id'
                    );
                    $attempt->execute(['user_id' => $challenge['user_id']]);
                    $connection->commit();
                    $error = 'El código no coincide. Verifícalo e intenta de nuevo.';
                } else {
                    $updatePassword = $connection->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :user_id');
                    $updatePassword->execute([
                        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                        'user_id' => $challenge['user_id'],
                    ]);
                    $deleteCode = $connection->prepare('DELETE FROM password_reset_codes WHERE user_id = :user_id');
                    $deleteCode->execute(['user_id' => $challenge['user_id']]);
                    $connection->commit();

                    unset($_SESSION['password_reset_email']);
                    $resetEmail = '';
                    $notice = 'Tu contraseña se cambió correctamente. Ya puedes iniciar sesión.';
                }
            } catch (Throwable $exception) {
                if (isset($connection) && $connection->inTransaction()) {
                    $connection->rollBack();
                }
                error_log('Password reset failed.');
                $error = 'No fue posible cambiar la contraseña. Inténtalo de nuevo.';
            }
        }
    }
}

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
?><!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Recuperar contraseña - Conoce Hidalgo</title>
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
        .nav a:last-child { margin-left:auto; color:var(--green); font-size:.72rem; font-weight:800; }
        .wrap { display:grid; place-items:center; min-height:calc(100vh - 62px); padding:30px 18px; }
        .card { width:min(470px,100%); padding:28px; border:1px solid var(--line); border-radius:8px; background:#fff; box-shadow:0 14px 35px rgba(23,53,44,.08); }
        .eyebrow { display:inline-block; padding:5px 9px; border-radius:12px; color:var(--green); background:#e0f4e9; font-size:.6rem; font-weight:800; }
        h1 { margin:12px 0 7px; color:var(--green); font-size:1.65rem; letter-spacing:-.04em; }
        .intro { margin:0 0 20px; color:var(--muted); font-size:.72rem; line-height:1.5; }
        label { display:block; margin:0 0 6px; color:var(--ink); font-size:.7rem; font-weight:800; }
        input { width:100%; margin-bottom:14px; padding:11px 12px; border:1px solid #d5e1dc; border-radius:5px; color:var(--ink); font:inherit; font-size:.75rem; }
        button { width:100%; padding:11px; border:0; border-radius:5px; color:#fff; background:var(--green); font:inherit; font-size:.72rem; font-weight:800; cursor:pointer; }
        .message { margin:0 0 14px; padding:9px; border-radius:4px; font-size:.68rem; line-height:1.5; }
        .error { color:#9a351e; background:#fff0eb; }
        .notice { color:#075c3c; background:#e0f4e9; }
        .back { display:block; margin-top:17px; color:var(--green); font-size:.7rem; font-weight:800; text-align:center; }
        .change-email { width:auto; margin-top:12px; padding:0; color:var(--green); background:transparent; font-size:.68rem; text-decoration:underline; }
    </style>
</head>
<body>
    <header class="topbar"><div class="nav"><a class="brand" href="index.php"><img class="brand-logo" src="assets/logo-conoce-hidalgo.png" alt="Conoce Hidalgo"></a><a href="login.php">Volver al inicio de sesión</a></div></header>
    <main class="wrap">
        <section class="card">
            <span class="eyebrow">Recuperación segura</span>
            <h1>Recupera tu contraseña</h1>
            <p class="intro">Te enviaremos un código de verificación de seis dígitos que vence en 15 minutos.</p>
            <?php if ($error !== ''): ?><p class="message error" role="alert"><?= $escape($error); ?></p><?php endif; ?>
            <?php if ($notice !== ''): ?><p class="message notice" role="status"><?= $escape($notice); ?></p><?php endif; ?>
            <?php if ($resetEmail === ''): ?>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['password_reset_csrf']); ?>">
                    <input type="hidden" name="action" value="send_code">
                    <label for="email">Correo de tu cuenta</label>
                    <input id="email" name="email" type="email" autocomplete="email" required>
                    <button type="submit">Enviar código de verificación</button>
                </form>
            <?php else: ?>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['password_reset_csrf']); ?>">
                    <input type="hidden" name="action" value="reset_password">
                    <label for="verification_code">Código enviado a <?= $escape($resetEmail); ?></label>
                    <input id="verification_code" name="verification_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
                    <label for="new_password">Nueva contraseña</label>
                    <input id="new_password" name="new_password" type="password" minlength="8" autocomplete="new-password" required>
                    <label for="confirm_password">Confirma la nueva contraseña</label>
                    <input id="confirm_password" name="confirm_password" type="password" minlength="8" autocomplete="new-password" required>
                    <button type="submit">Cambiar contraseña</button>
                </form>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['password_reset_csrf']); ?>">
                    <input type="hidden" name="action" value="change_email">
                    <button class="change-email" type="submit">Usar otro correo o solicitar un nuevo código</button>
                </form>
            <?php endif; ?>
            <a class="back" href="login.php">Volver al inicio de sesión</a>
        </section>
    </main>
</body>
</html>
