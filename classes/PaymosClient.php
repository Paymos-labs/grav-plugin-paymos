<?php

declare(strict_types=1);

namespace Grav\Plugin\Paymos;

use RuntimeException;

/**
 * Minimal HTTP client for the Paymos Merchant API.
 */
final class PaymosClient
{
    public const PRODUCTION_BASE_URL = 'https://api.paymos.io';
    public const SANDBOX_BASE_URL = 'https://sandbox-api.paymos.io';

    private string $apiKey;
    private string $baseUrl;
    private int $timeoutSeconds;
    /** @var callable|null */
    private $transport;

    /**
     * @param callable|null $transport Optional test transport: fn(string $method, string $url, array $headers, ?string $body): array{status:int, body:string}
     */
    public function __construct(
        string $apiKey,
        string $environment = 'sandbox',
        int $timeoutSeconds = 15,
        ?callable $transport = null,
        ?string $baseUrlOverride = null
    ) {
        $this->apiKey = trim($apiKey);
        $this->timeoutSeconds = max(5, min(60, $timeoutSeconds));
        $this->transport = $transport;
        if ($baseUrlOverride !== null && $baseUrlOverride !== '') {
            $this->baseUrl = rtrim($baseUrlOverride, '/');
        } else {
            $this->baseUrl = $environment === 'production'
                ? self::PRODUCTION_BASE_URL
                : self::SANDBOX_BASE_URL;
        }
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Create a hosted Paymos checkout invoice.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function createInvoice(array $params): array
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('Paymos API key is not configured.');
        }

        $amount = (string) ($params['amount'] ?? '');
        if (!preg_match('/^\d+(\.\d{1,8})?$/', $amount) || (float) $amount <= 0) {
            throw new RuntimeException('Invoice amount must be a positive decimal string.');
        }

        $currency = strtoupper(trim((string) ($params['currency'] ?? 'USD')));
        if (!preg_match('/^[A-Z0-9]{2,10}$/', $currency)) {
            throw new RuntimeException('Invalid currency code.');
        }

        $payload = [
            'amount' => $amount,
            'currency' => $currency,
        ];

        foreach (['externalOrderId', 'description', 'successUrl', 'cancelUrl', 'customerEmail'] as $field) {
            if (isset($params[$field]) && is_string($params[$field]) && trim($params[$field]) !== '') {
                $val = trim($params[$field]);
                if (($field === 'successUrl' || $field === 'cancelUrl') && !self::isValidHttpUrl($val)) {
                    throw new RuntimeException("Invalid {$field}: must be an http(s) URL.");
                }
                $payload[$field] = $val;
            }
        }

        if (isset($params['metadata']) && is_array($params['metadata'])) {
            $payload['metadata'] = $params['metadata'];
        }

        return $this->request('POST', '/api/v1/invoices', $payload);
    }

    /**
     * Fetch an invoice by ID.
     *
     * @return array<string, mixed>
     */
    public function getInvoice(string $invoiceId): array
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('Paymos API key is not configured.');
        }
        $clean = trim($invoiceId);
        if (!preg_match('/^[a-zA-Z0-9_-]{4,128}$/', $clean)) {
            throw new RuntimeException('Invalid invoice ID format.');
        }

        return $this->request('GET', '/api/v1/invoices/' . rawurlencode($clean), null);
    }

    public static function isValidHttpUrl(string $url): bool
    {
        $parsed = parse_url($url);
        if (!is_array($parsed)) {
            return false;
        }
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        return ($scheme === 'https' || $scheme === 'http') && !empty($parsed['host']);
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $payload): array
    {
        $url = $this->baseUrl . $path;
        $body = $payload !== null ? json_encode($payload, JSON_THROW_ON_ERROR) : null;
        $headers = [
            'X-Api-Key: ' . $this->apiKey,
            'Accept: application/json',
            'User-Agent: grav-plugin-paymos/1.0.0',
        ];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }

        if ($this->transport !== null) {
            $res = ($this->transport)($method, $url, $headers, $body);
        } else {
            $res = $this->curlRequest($method, $url, $headers, $body);
        }

        $status = (int) ($res['status'] ?? 0);
        $rawBody = (string) ($res['body'] ?? '');
        $decoded = $rawBody !== '' ? json_decode($rawBody, true) : null;

        if ($status < 200 || $status >= 300) {
            $detail = is_array($decoded)
                ? (string) ($decoded['detail'] ?? $decoded['message'] ?? $decoded['title'] ?? 'API request failed')
                : 'API request failed';
            throw new RuntimeException("Paymos API HTTP {$status}: {$detail}");
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('Paymos API returned invalid JSON.');
        }

        return $decoded;
    }

    /**
     * @param list<string> $headers
     * @return array{status:int, body:string}
     */
    private function curlRequest(string $method, string $url, array $headers, ?string $body): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is required by grav-plugin-paymos.');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL.');
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeoutSeconds),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $responseBody = curl_exec($ch);
        $curlError = curl_error($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($responseBody === false) {
            throw new RuntimeException('Paymos network error: ' . $curlError);
        }

        return ['status' => $statusCode, 'body' => (string) $responseBody];
    }
}
