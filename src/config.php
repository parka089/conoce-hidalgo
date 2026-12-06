<?php

date_default_timezone_set('America/Mexico_City');

$appEnvironment = strtolower(trim((string) (getenv('APP_ENV') ?: 'development')));
$appBaseUrl = rtrim(trim((string) (getenv('APP_BASE_URL') ?: 'http://localhost:8000')), '/');
if (!in_array($appEnvironment, ['development', 'production'], true)) {
    throw new RuntimeException('APP_ENV debe ser development o production.');
}

if ($appEnvironment === 'production') {
    $requiredEnvironmentVariables = [
        'APP_BASE_URL',
        'DB_HOST',
        'DB_DATABASE',
        'DB_USERNAME',
        'DB_PASSWORD',
        'SMTP_HOST',
        'SMTP_USERNAME',
        'SMTP_PASSWORD',
    ];
    $missingEnvironmentVariables = array_filter(
        $requiredEnvironmentVariables,
        static function (string $name): bool {
            $value = getenv($name);
            return $value === false || $value === '';
        }
    );
    if ($missingEnvironmentVariables) {
        throw new RuntimeException('Faltan variables de entorno requeridas para producción: ' . implode(', ', $missingEnvironmentVariables));
    }

    $baseUrlParts = parse_url($appBaseUrl);
    if (!is_array($baseUrlParts) || strtolower($baseUrlParts['scheme'] ?? '') !== 'https' || empty($baseUrlParts['host'])) {
        throw new RuntimeException('APP_BASE_URL debe ser una URL pública HTTPS válida en producción.');
    }
}

return [
    'app_name' => 'ConoceHidalgo',
    'environment' => $appEnvironment,
    'base_url' => $appBaseUrl,
    'business_categories' => [
        'Agencias y Viajes',
        'Alimentos y Bebidas',
        'Automotriz y Vehículos',
        'Belleza y Cuidado Personal',
        'Centros Nocturnos y Bares',
        'Comida Mexicana y Local',
        'Deportes y Gimnasios',
        'Emprendedores y Pymes',
        'Eventos y Salones de Fiesta',
        'Hogar y Construcción',
        'Hospedaje y Hoteles',
        'Industria y Comercializadoras',
        'Mascotas y Veterinaria',
        'Moda y Accesorios',
        'Salud y Medicina',
        'Servicios Profesionales',
        'Tecnología y Educación',
        'Turismo y Atracciones',
    ],
    'google_maps' => [
        'embed_url' => 'https://www.google.com/maps?q=Pachuca%20Hidalgo&z=11&output=embed',
        'api_key' => '',
        'default_location' => 'Pachuca, Hidalgo',
    ],
    'db' => [
        'host' => getenv('DB_HOST') ?: 'localhost',
        'port' => getenv('DB_PORT') ?: '3306',
        'database' => getenv('DB_DATABASE') ?: 'conoce_hidalgo',
        'username' => getenv('DB_USERNAME') ?: 'root',
        'password' => getenv('DB_PASSWORD') ?: '',
    ],
    'mail' => [
        'host' => getenv('SMTP_HOST') ?: 'smtp.gmail.com',
        'port' => (int) (getenv('SMTP_PORT') ?: 587),
        'username' => getenv('SMTP_USERNAME') ?: 'conocehidalgo1@gmail.com',
        'password' => getenv('SMTP_PASSWORD') ?: '',
        'encryption' => getenv('SMTP_ENCRYPTION') ?: 'tls',
        'from_address' => getenv('MAIL_FROM_ADDRESS') ?: (getenv('SMTP_USERNAME') ?: 'conocehidalgo1@gmail.com'),
        'from_name' => getenv('MAIL_FROM_NAME') ?: 'Conoce Hidalgo',
    ],
    'roles' => [
        'superadmin',
        'negocio',
        'usuario',
    ],
    'business_deletion_code' => getenv('SUPERADMIN_DELETE_CODE') ?: ($_SERVER['SUPERADMIN_DELETE_CODE'] ?? ''),
    'billing' => [
        'plans' => [
            'inicial_6_meses' => ['name' => 'Suscripción inicial de 6 meses', 'amount' => 1500.00, 'duration_months' => 6],
            'mensual' => ['name' => 'Renovación mensual', 'amount' => 250.00, 'duration_months' => 1],
            'seis_meses' => ['name' => 'Renovación por 6 meses (10% de descuento)', 'amount' => 1350.00, 'duration_months' => 6],
            'anual' => ['name' => 'Renovación anual (20% de descuento)', 'amount' => 2400.00, 'duration_months' => 12],
        ],
    ],
    'facturama' => [
        'username' => getenv('FACTURAMA_USERNAME') ?: '',
        'password' => getenv('FACTURAMA_PASSWORD') ?: '',
        'api_url' => getenv('FACTURAMA_API_URL') ?: 'https://apisandbox.facturama.mx',
        'issuer_rfc' => getenv('FACTURAMA_ISSUER_RFC') ?: '',
        'issuer_name' => getenv('FACTURAMA_ISSUER_NAME') ?: '',
        'issuer_regime' => getenv('FACTURAMA_ISSUER_REGIME') ?: '',
        'expedition_postal_code' => getenv('FACTURAMA_EXPEDITION_POSTAL_CODE') ?: '',
        'product_code' => getenv('FACTURAMA_PRODUCT_CODE') ?: '',
        'unit_code' => getenv('FACTURAMA_UNIT_CODE') ?: 'E48',
        'unit' => getenv('FACTURAMA_UNIT') ?: 'Unidad de servicio',
    ],
];
