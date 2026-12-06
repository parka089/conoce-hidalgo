<?php
require_once __DIR__ . '/../app/Auth.php';
require_once __DIR__ . '/../app/Database.php';
require_once __DIR__ . '/../app/Consent.php';

use App\Auth;
use App\Database;

\App\Consent::requireAcceptance();
Auth::startSession();
$error = '';
if (!isset($_SESSION['auth_csrf']) || !is_string($_SESSION['auth_csrf'])) {
    $_SESSION['auth_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['auth_csrf'];

$currentUser = Auth::user();
if ($currentUser) {
    header('Location: ' . ($currentUser['role'] === 'negocio' ? 'mi-negocio.php' : 'admin.php'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrfToken, $_POST['csrf_token']))) {
    $error = 'La sesión del formulario venció. Recarga la página e inténtalo de nuevo.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($email === '' || $password === '') {
        $error = 'Escribe tu correo y contraseña.';
    } else {
        try {
            $connection = Database::getConnection();
            $query = $connection->prepare('SELECT u.id, u.name, u.email, u.password_hash, u.role, u.status, b.suspension_reason FROM users u LEFT JOIN businesses b ON b.user_id = u.id WHERE u.email = :email LIMIT 1');
            $query->execute(['email' => $email]);
            $user = $query->fetch();

            $validUser = $user && password_verify($password, $user['password_hash']);
            $validRole = $user && in_array($user['role'], ['superadmin', 'negocio'], true);
            $canAccess = $validUser && $validRole && $user['status'] !== 'bloqueado'
                && ($user['role'] !== 'superadmin' || $user['status'] === 'activo');

            if ($validUser && $user['role'] === 'negocio' && $user['status'] === 'bloqueado') {
                $suspensionReason = trim((string) ($user['suspension_reason'] ?? ''));
                $error = 'Esta cuenta fue suspendida y el negocio se retiró del directorio.'
                    . ($suspensionReason !== '' ? ' Motivo: ' . $suspensionReason : ' Comunícate con el equipo de Conoce Hidalgo.');
            } elseif ($validUser && $user['role'] === 'superadmin' && $user['status'] === 'bloqueado') {
                $error = 'La cuenta de superadministrador está bloqueada. Contacta al responsable técnico para recuperar el acceso.';
            } elseif (!$canAccess) {
                $error = 'Correo o contraseña incorrectos, o cuenta sin acceso al portal.';
            } else {
                Auth::login($user);
                unset($_SESSION['auth_csrf']);
                header('Location: ' . ($user['role'] === 'superadmin' ? 'admin.php' : 'mi-negocio.php'));
                exit;
            }
        } catch (Throwable $exception) {
            $error = 'No fue posible conectar con la base de datos.';
        }
    }
}
?><!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Iniciar sesión - Conoce Hidalgo</title>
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
        .wrap { display:grid; place-items:center; min-height:calc(100vh - 62px); padding:30px 18px; }
        .card { width:min(470px,100%); padding:28px; border:1px solid var(--line); border-radius:8px; background:#fff; box-shadow:0 14px 35px rgba(23,53,44,.08); }
        .access-options { display:grid; grid-template-columns:1fr 1fr; gap:4px; margin-bottom:20px; padding:4px; border-radius:5px; background:#f0f4f2; }
        .access-options a { padding:9px 7px; border-radius:3px; color:var(--muted); font-size:.66rem; font-weight:800; text-align:center; }
        .access-options a[aria-current="page"] { color:#fff; background:var(--green); }
        .eyebrow { display:inline-block; padding:5px 9px; border-radius:12px; color:var(--green); background:#e0f4e9; font-size:.6rem; font-weight:800; }
        h1 { margin:12px 0 7px; color:var(--green); font-size:1.75rem; letter-spacing:-.04em; }
        .intro { margin:0 0 20px; color:var(--muted); font-size:.72rem; line-height:1.5; }
        label { display:block; margin:0 0 6px; color:var(--ink); font-size:.7rem; font-weight:800; }
        input { width:100%; margin-bottom:14px; padding:11px 12px; border:1px solid #d5e1dc; border-radius:5px; color:var(--ink); font:inherit; font-size:.75rem; }
        button { width:100%; padding:11px; border:0; border-radius:5px; color:#fff; background:var(--green); font:inherit; font-size:.72rem; font-weight:800; cursor:pointer; }
        .password-field { display:grid; grid-template-columns:1fr auto; margin-bottom:14px; }
        .password-field input { margin:0; border-radius:5px 0 0 5px; }
        .toggle-password { width:auto; padding:0 12px; border:1px solid #d5e1dc; border-left:0; border-radius:0 5px 5px 0; color:var(--green); background:#f0f4f2; font-size:.68rem; }
        .error { margin:0 0 14px; padding:9px; border-radius:4px; color:#9a351e; background:#fff0eb; font-size:.68rem; }
        .register { margin-top:18px; padding-top:17px; border-top:1px solid var(--line); color:var(--muted); font-size:.7rem; text-align:center; }
        .register a { color:var(--orange); font-weight:800; }
        .forgot-password { display:block; margin:-5px 0 16px; color:var(--green); font-size:.68rem; font-weight:700; text-align:right; }
    </style>
</head>
<body>
    <header class="topbar"><div class="nav"><a class="brand" href="index.php"><img class="brand-logo" src="assets/logo-conoce-hidalgo.png" alt="Conoce Hidalgo"></a><a href="index.php">Volver al inicio</a></div></header>
    <main class="wrap"><section class="card"><nav class="access-options" aria-label="Opciones de acceso"><a href="login.php" aria-current="page">Iniciar sesión</a><a href="registro.php">Registrar negocio</a></nav><span class="eyebrow">Acceso protegido</span><h1>Inicia sesión</h1><p class="intro">Accede para administrar tu negocio o gestionar la plataforma.</p><?php if ($error !== ''): ?><p class="error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?><form method="POST"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>"><label for="email">Correo electrónico</label><input id="email" name="email" type="email" autocomplete="email" placeholder="tu@correo.com" required><label for="password">Contraseña</label><div class="password-field"><input id="password" name="password" type="password" autocomplete="current-password" placeholder="Tu contraseña" required><button class="toggle-password" type="button" aria-controls="password" aria-pressed="false">Mostrar</button></div><a class="forgot-password" href="recuperar.php">¿Olvidaste tu contraseña?</a><button type="submit">Entrar</button></form></section></main>
    <script>
        document.querySelector('.toggle-password').addEventListener('click', (event) => {
            const button = event.currentTarget;
            const password = document.getElementById(button.getAttribute('aria-controls'));
            const isVisible = password.type === 'text';
            password.type = isVisible ? 'password' : 'text';
            button.textContent = isVisible ? 'Mostrar' : 'Ocultar';
            button.setAttribute('aria-pressed', String(!isVisible));
        });
    </script>
</body>
</html>
