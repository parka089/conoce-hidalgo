<?php

namespace App;

use RuntimeException;

class Facturama
{
    public static function isConfigured(): bool
    {
        $config = include __DIR__ . '/config.php';
        $settings = $config['facturama'];

        return $settings['username'] !== ''
            && $settings['password'] !== ''
            && $settings['issuer_rfc'] !== ''
            && $settings['issuer_name'] !== ''
            && $settings['issuer_regime'] !== ''
            && $settings['expedition_postal_code'] !== ''
            && $settings['product_code'] !== ''
            && function_exists('curl_init');
    }

    public static function issueSubscriptionInvoice(
        array $receiver,
        array $subscription,
        string $paymentForm,
        int $subtotalCents,
        int $taxCents
    ): array {
        $config = include __DIR__ . '/config.php';
        $settings = $config['facturama'];
        if (!self::isConfigured()) {
            throw new RuntimeException('La facturación CFDI todavía no está configurada.');
        }
        if (!in_array($settings['api_url'], ['https://apisandbox.facturama.mx', 'https://api.facturama.mx'], true)) {
            throw new RuntimeException('La dirección de Facturama no es válida.');
        }

        $subtotal = $subtotalCents / 100;
        $tax = $taxCents / 100;
        $total = ($subtotalCents + $taxCents) / 100;
        $payload = [
            'CfdiType' => 'I',
            'ExpeditionPlace' => $settings['expedition_postal_code'],
            'PaymentForm' => $paymentForm,
            'PaymentMethod' => 'PUE',
            'Issuer' => [
                'Rfc' => $settings['issuer_rfc'],
                'Name' => $settings['issuer_name'],
                'FiscalRegime' => $settings['issuer_regime'],
            ],
            'Receiver' => [
                'Rfc' => $receiver['rfc'],
                'Name' => $receiver['name'],
                'CfdiUse' => $receiver['cfdi_use'],
                'FiscalRegime' => $receiver['regime'],
                'TaxZipCode' => $receiver['postal_code'],
                'Email' => $receiver['email'],
            ],
            'Items' => [[
                'ProductCode' => $settings['product_code'],
                'IdentificationNumber' => 'CH-SUB-' . $subscription['id'],
                'Description' => 'Suscripción ' . ($config['billing']['plans'][$subscription['plan_code']]['name'] ?? 'Conoce Hidalgo'),
                'Unit' => $settings['unit'],
                'UnitCode' => $settings['unit_code'],
                'UnitPrice' => $subtotal,
                'Quantity' => 1,
                'Subtotal' => $subtotal,
                'TaxObject' => '02',
                'Taxes' => [[
                    'Total' => $tax,
                    'Name' => 'IVA',
                    'Base' => $subtotal,
                    'Rate' => 0.16,
                    'IsRetention' => false,
                    'IsFederalTax' => true,
                ]],
                'Total' => $total,
            ]],
        ];

        $response = self::request('POST', '/3/cfdis', $payload);
        if (empty($response['Id'])) {
            throw new RuntimeException('Facturama no confirmó el timbrado del CFDI.');
        }

        $response['Uuid'] = $response['Uuid'] ?? null;
        return $response;
    }

    public static function downloadInvoice(string $invoiceId, string $format): array
    {
        if (!in_array($format, ['pdf', 'xml'], true) || !preg_match('/^[A-Za-z0-9_-]{1,100}$/', $invoiceId)) {
            throw new RuntimeException('La descarga solicitada no es válida.');
        }

        $response = self::request('GET', '/api/Cfdi/' . $format . '/issued/' . rawurlencode($invoiceId));
        $contentType = $response['__content_type'] ?? '';
        $body = $response['__body'] ?? '';
        if (str_contains($contentType, 'application/json')) {
            $document = json_decode($body, true);
            $encodedContent = $document['Content'] ?? '';
            if (is_string($encodedContent)) {
                $encodedContent = strtr($encodedContent, '-_', '+/');
                $encodedContent .= str_repeat('=', (4 - strlen($encodedContent) % 4) % 4);
                $body = base64_decode($encodedContent, true) ?: '';
            }
        }
        if ($body === '') {
            throw new RuntimeException('Facturama no devolvió el archivo solicitado.');
        }

        return ['content' => $body, 'content_type' => $format === 'pdf' ? 'application/pdf' : 'application/xml'];
    }

    private static function request(string $method, string $path, ?array $payload = null): array
    {
        $config = include __DIR__ . '/config.php';
        $settings = $config['facturama'];
        $curl = curl_init(rtrim($settings['api_url'], '/') . $path);
        if ($curl === false) {
            throw new RuntimeException('No fue posible iniciar la conexión con Facturama.');
        }

        $headers = ['Accept: application/json'];
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $settings['username'] . ':' . $settings['password'],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 35,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($payload !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
            $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        }
        curl_setopt_array($curl, $options);
        $body = curl_exec($curl);
        $curlError = curl_error($curl);
        $statusCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $contentType = (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
        curl_close($curl);

        if ($body === false) {
            throw new RuntimeException('No fue posible confirmar la respuesta de Facturama: ' . $curlError, 0);
        }
        if ($statusCode < 200 || $statusCode >= 300) {
            $response = json_decode($body, true);
            $message = is_array($response) ? (string) ($response['Message'] ?? $response['message'] ?? '') : '';
            throw new RuntimeException(
                $message !== '' ? $message : 'Facturama rechazó la operación (HTTP ' . $statusCode . ').',
                $statusCode
            );
        }
        if ($method === 'GET') {
            return ['__body' => $body, '__content_type' => $contentType];
        }

        $response = json_decode($body, true);
        if (!is_array($response)) {
            throw new RuntimeException('Facturama devolvió una respuesta no válida.');
        }

        return $response;
    }
}
