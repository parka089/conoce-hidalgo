<?php

namespace App;

class Auth
{
    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
            $forwardedProto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';
            $forwardedProto = is_string($forwardedProto)
                ? strtolower(trim($forwardedProto))
                : '';

            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'secure' => in_array($https, ['on', '1'], true) || $forwardedProto === 'https',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_start();
        }
    }

    public static function login(array $user): void
    {
        self::startSession();
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id' => $user['id'] ?? null,
            'name' => $user['name'] ?? 'Usuario',
            'email' => $user['email'] ?? '',
            'role' => $user['role'] ?? 'usuario',
        ];
    }

    public static function logout(): void
    {
        self::startSession();
        $_SESSION = [];
        session_destroy();
    }

    public static function user(): ?array
    {
        self::startSession();
        return $_SESSION['user'] ?? null;
    }

    public static function requireRole(string ...$roles): void
    {
        $user = self::user();
        if (!$user || !in_array($user['role'], $roles, true)) {
            header('Location: login.php');
            exit;
        }
    }
}
