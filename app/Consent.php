<?php

namespace App;

final class Consent
{
    public const VERSION = '2026-11-16-v1';
    private const COOKIE_NAME = 'conoce_hidalgo_consent';
    private const PUBLIC_PAGES = [
        'admin.php',
        'buscar.php',
        'index.php',
        'login.php',
        'mi-negocio.php',
        'negocio.php',
        'recuperar.php',
        'registro.php',
        'subscription-invoice-download.php',
    ];

    public static function requireAcceptance(): void
    {
        $scriptPath = parse_url((string) ($_SERVER['SCRIPT_NAME'] ?? ''), PHP_URL_PATH);
        $page = is_string($scriptPath) ? basename($scriptPath) : '';
        if (in_array($page, ['aviso-legal.php', 'consentimiento.php', 'politica-cookies.php', 'sanciones.php', 'terminos-negocios.php'], true)
            || self::isAccepted()) {
            return;
        }

        $consentPage = self::publicDirectory() . '/consentimiento.php';
        $returnTo = (string) ($_SERVER['REQUEST_URI'] ?? '/index.php');
        header('Cache-Control: no-store, private');
        header('Pragma: no-cache');
        header('Location: ' . $consentPage . '?return=' . rawurlencode($returnTo));
        exit;
    }

    public static function isAccepted(): bool
    {
        return ($_COOKIE[self::COOKIE_NAME] ?? '') === self::VERSION;
    }

    public static function accept(): void
    {
        $publicDirectory = self::publicDirectory();
        setcookie(self::COOKIE_NAME, self::VERSION, self::cookieOptions($publicDirectory, time() + 365 * 24 * 60 * 60));
        $_COOKIE[self::COOKIE_NAME] = self::VERSION;
    }

    public static function revoke(): void
    {
        $publicDirectory = self::publicDirectory();
        setcookie(self::COOKIE_NAME, '', self::cookieOptions($publicDirectory, time() - 3600));
        unset($_COOKIE[self::COOKIE_NAME]);
    }

    private static function cookieOptions(string $publicDirectory, int $expires): array
    {
        return [
            'expires' => $expires,
            'path' => $publicDirectory === '' ? '/' : $publicDirectory . '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    public static function returnTo(mixed $returnTo): string
    {
        $publicDirectory = self::publicDirectory();
        $defaultTarget = ($publicDirectory === '' ? '' : $publicDirectory) . '/index.php';
        if (!is_string($returnTo)) {
            return $defaultTarget;
        }

        $parts = parse_url($returnTo);
        $publicPrefix = $publicDirectory === '' ? '/' : $publicDirectory . '/';
        if ($parts === false || preg_match('/[\r\n]/', $returnTo) || isset($parts['scheme']) || isset($parts['host']) || !isset($parts['path'])
            || str_contains($parts['path'], '\\') || !str_starts_with($parts['path'], $publicPrefix)) {
            return $defaultTarget;
        }

        $page = basename($parts['path']);
        if (!in_array($page, self::PUBLIC_PAGES, true)) {
            return $defaultTarget;
        }

        return $publicPrefix . $page . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    private static function publicDirectory(): string
    {
        $scriptPath = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $lastSeparator = strrpos($scriptPath, '/');

        return $lastSeparator === false ? '' : rtrim(substr($scriptPath, 0, $lastSeparator), '/');
    }
}
