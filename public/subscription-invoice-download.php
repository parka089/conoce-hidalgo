<?php
require_once __DIR__ . '/../app/Auth.php';
require_once __DIR__ . '/../app/Database.php';
require_once __DIR__ . '/../app/Facturama.php';
require_once __DIR__ . '/../app/Consent.php';

use App\Auth;
use App\Database;
use App\Facturama;

\App\Consent::requireAcceptance();
Auth::startSession();
Auth::requireRole('negocio');
$subscriptionId = filter_var($_GET['subscription_id'] ?? null, FILTER_VALIDATE_INT);
$format = $_GET['format'] ?? '';
if ($subscriptionId === false || $subscriptionId < 1 || !in_array($format, ['pdf', 'xml'], true)) {
    http_response_code(400);
    exit('La descarga solicitada no es válida.');
}

$query = Database::getConnection()->prepare("
    SELECT i.facturama_id, i.cfdi_uuid
    FROM subscription_invoices i
    INNER JOIN subscriptions s ON s.id = i.subscription_id
    INNER JOIN businesses b ON b.id = s.business_id
    WHERE s.id = :subscription_id AND b.user_id = :user_id AND i.status = 'timbrada'
    LIMIT 1
");
$query->execute([
    'subscription_id' => $subscriptionId,
    'user_id' => Auth::user()['id'],
]);
$invoice = $query->fetch();
if (!$invoice) {
    http_response_code(404);
    exit('No encontramos una factura timbrada para este pago.');
}

try {
    $document = Facturama::downloadInvoice($invoice['facturama_id'], $format);
    header('Content-Type: ' . $document['content_type']);
    header('Content-Disposition: attachment; filename="CFDI-' . $invoice['cfdi_uuid'] . '.' . $format . '"');
    header('X-Content-Type-Options: nosniff');
    echo $document['content'];
} catch (Throwable $exception) {
    error_log('No fue posible descargar el CFDI ' . $invoice['cfdi_uuid'] . ': ' . $exception->getMessage());
    http_response_code(502);
    exit('Facturama no pudo entregar el archivo en este momento. Inténtalo de nuevo más tarde.');
}
