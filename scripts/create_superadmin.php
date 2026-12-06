<?php

use App\Database;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

if (!function_exists('stream_isatty') || !stream_isatty(STDIN) || !function_exists('exec')) {
    fwrite(STDERR, "Ejecuta este script desde una terminal interactiva con stty disponible.\n");
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';

function prompt(string $label): string
{
    fwrite(STDOUT, $label);
    $value = fgets(STDIN);

    return is_string($value) ? trim($value) : '';
}

function promptHidden(string $label): string
{
    fwrite(STDOUT, $label);
    $output = [];
    $exitCode = 1;
    exec('stty -echo < /dev/tty 2>/dev/null', $output, $exitCode);
    if ($exitCode !== 0) {
        fwrite(STDOUT, PHP_EOL);
        throw new RuntimeException('No fue posible ocultar la contraseña en esta terminal.');
    }

    try {
        $value = fgets(STDIN);
    } finally {
        exec('stty echo < /dev/tty 2>/dev/null');
        fwrite(STDOUT, PHP_EOL);
    }

    if (!is_string($value)) {
        throw new RuntimeException('No fue posible leer la contraseña.');
    }

    return rtrim($value, "\r\n");
}

$email = prompt('Correo de la cuenta superadmin: ');
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
    fwrite(STDERR, "El correo no es válido.\n");
    exit(1);
}

try {
    $connection = Database::getConnection();
    $existingAdmin = $connection->query("SELECT id FROM users WHERE role = 'superadmin' LIMIT 1")->fetchColumn();
    if ($existingAdmin !== false) {
        throw new RuntimeException('Ya existe un superadministrador; este script solo provisiona el primero.');
    }

    $findUser = $connection->prepare('SELECT id, name FROM users WHERE email = :email LIMIT 1');
    $findUser->execute(['email' => $email]);
    $existingUser = $findUser->fetch();
    $name = $existingUser
        ? (string) $existingUser['name']
        : prompt('Nombre del superadministrador: ');

    if (!$existingUser && ($name === '' || mb_strlen($name, 'UTF-8') > 120)) {
        throw new RuntimeException('El nombre es obligatorio y no debe exceder 120 caracteres.');
    }

    $confirmation = $existingUser
        ? prompt('La cuenta existente será promovida y su contraseña reemplazada. Escribe PROMOVER para continuar: ')
        : prompt('Se creará una cuenta superadmin nueva. Escribe CREAR para continuar: ');
    $expectedConfirmation = $existingUser ? 'PROMOVER' : 'CREAR';
    if (!hash_equals($expectedConfirmation, $confirmation)) {
        throw new RuntimeException('Confirmación cancelada.');
    }

    $password = promptHidden('Contraseña nueva (mínimo 12 caracteres): ');
    $passwordConfirmation = promptHidden('Confirma la contraseña: ');
    if ($password !== $passwordConfirmation) {
        throw new RuntimeException('Las contraseñas no coinciden.');
    }
    if (
        strlen($password) < 12
        || preg_match('/\p{Lu}/u', $password) !== 1
        || preg_match('/\p{Ll}/u', $password) !== 1
        || preg_match('/\p{N}/u', $password) !== 1
        || preg_match('/[^\p{L}\p{N}\s]/u', $password) !== 1
    ) {
        throw new RuntimeException('La contraseña debe incluir 12 caracteres, mayúscula, minúscula, número y símbolo.');
    }

    $lockName = 'conocehidalgo_create_superadmin';
    $lockQuery = $connection->prepare('SELECT GET_LOCK(:lock_name, 10)');
    $lockQuery->execute(['lock_name' => $lockName]);
    if ((int) $lockQuery->fetchColumn() !== 1) {
        throw new RuntimeException('No fue posible reservar el aprovisionamiento del superadministrador.');
    }

    try {
        $connection->beginTransaction();
        $existingAdmin = $connection->query("SELECT id FROM users WHERE role = 'superadmin' LIMIT 1")->fetchColumn();
        if ($existingAdmin !== false) {
            throw new RuntimeException('Ya existe un superadministrador; no se realizaron cambios.');
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if ($existingUser) {
            $promoteUser = $connection->prepare("UPDATE users SET password_hash = :password_hash, role = 'superadmin', status = 'activo' WHERE id = :user_id");
            $promoteUser->execute([
                'password_hash' => $passwordHash,
                'user_id' => $existingUser['id'],
            ]);
        } else {
            $createAdmin = $connection->prepare("INSERT INTO users (name, email, password_hash, role, status) VALUES (:name, :email, :password_hash, 'superadmin', 'activo')");
            $createAdmin->execute([
                'name' => $name,
                'email' => $email,
                'password_hash' => $passwordHash,
            ]);
        }

        $connection->commit();
    } finally {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
        $releaseLock = $connection->prepare('SELECT RELEASE_LOCK(:lock_name)');
        $releaseLock->execute(['lock_name' => $lockName]);
    }

    fwrite(STDOUT, $existingUser
        ? "La cuenta fue promovida a superadministrador y su contraseña fue actualizada.\n"
        : "La cuenta superadministrador fue creada.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, 'No se pudo provisionar el superadministrador: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
