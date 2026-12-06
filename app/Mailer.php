<?php

namespace App;

use PHPMailer\PHPMailer\Exception as MailException;
use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;

class Mailer
{
    public static function isConfigured(): bool
    {
        $config = self::config();

        return $config['host'] !== ''
            && $config['username'] !== ''
            && $config['password'] !== ''
            && filter_var($config['from_address'], FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function sendPasswordResetCode(string $recipient, string $code): void
    {
        if (!self::isConfigured()) {
            throw new RuntimeException('El envío de correo no está configurado.');
        }

        $config = self::config();
        $mailer = new PHPMailer(true);
        $mailer->isSMTP();
        $mailer->Host = $config['host'];
        $mailer->SMTPAuth = true;
        $mailer->Username = $config['username'];
        $mailer->Password = $config['password'];
        $mailer->Port = $config['port'];
        $mailer->CharSet = PHPMailer::CHARSET_UTF8;

        $mailer->SMTPSecure = match ($config['encryption']) {
            'tls' => PHPMailer::ENCRYPTION_STARTTLS,
            'ssl' => PHPMailer::ENCRYPTION_SMTPS,
            default => throw new RuntimeException('La configuración de cifrado SMTP no es válida.'),
        };

        $mailer->setFrom($config['from_address'], $config['from_name']);
        $mailer->addAddress($recipient);
        $mailer->isHTML(true);
        $mailer->Subject = 'Código para recuperar tu contraseña - Conoce Hidalgo';
        $mailer->Body = '<p>Solicitaste cambiar la contraseña de tu cuenta de Conoce Hidalgo.</p>'
            . '<p>Tu código de verificación es: <strong>' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '</strong></p>'
            . '<p>El código vence en 15 minutos. Si no solicitaste este cambio, ignora este mensaje.</p>';
        $mailer->AltBody = "Solicitaste cambiar la contraseña de tu cuenta de Conoce Hidalgo.\n"
            . "Tu código de verificación es: {$code}\n"
            . "El código vence en 15 minutos. Si no solicitaste este cambio, ignora este mensaje.";

        try {
            $mailer->send();
        } catch (MailException $exception) {
            throw new RuntimeException('No fue posible enviar el correo de recuperación.', 0, $exception);
        }
    }

    private static function config(): array
    {
        $config = include __DIR__ . '/config.php';

        return $config['mail'];
    }
}
