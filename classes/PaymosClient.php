<?php

declare(strict_types=1);

namespace Grav\Plugin\Paymos;

use RuntimeException;

/**
 * Minimal HTTP client for the Paymos Merchant API (https://api.paymos.io).
 *
 * Uses canonical Paymos HMAC-SHA256 request signing:
 *   Authorization: HMAC-SHA256 {api_key}:{base64_hmac_sha256}
 *   X-Request-Timestamp: {unix_seconds}
 * Sandbox and Production share https://api.paymos.io and are selected by credentials (pk_test_* vs pk_live_*).
 */
final class PaymosClient
{
    public const DEFAULT_BASE_URL = 'https://api.paymos.io';

    public const SUPPORTED_NETWORKS = [
        'TRC20', 'ERC20', 'BEP20', 'POLYGON', 'ARBITRUM',
        'OPTIMISM', 'BASE', 'TON', 'AVAX', 'SOL', 'NEAR', 'SUI', 'PLASMA',
    ];

    private string $apiKey;
    private string $apiSecret;
    private string $projectId;
    private string $baseUrl;
    private int $timeoutSeconds;
    /** @var callable|null */
    private $transport;

    /**
     * @param callable|null $transport Optional test transport: fn(string $method, string $url, array $headers, ?string $body): array{status:int, body:string}
     */
    public function __construct(
        string $apiKey,
        string $apiSecret,
        string $projectId,
        int $timeoutSeconds = 15,
        ?callable $transport = null,
        ?string $baseUrlOverride = null
    ) {
        $this->apiKey = trim($apiKey);
        $this->apiSecret = trim($apiSecret);
        $this->projectId = trim($projectId);
        $this->timeoutSeconds = max(5, min(60, $timeoutSeconds));
        $this->transport = $transport;
        $this->baseUrl = ($baseUrlOverride !== null && trim($baseUrlOverride) !== '')
            ? rtrim(trim($baseUrlOverride), '/')
            : self::DEFAULT_BASE_URL;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public static function stringToSign(
        string $timestamp,
        string $method,
        string $path,
        string $query = '',
        string $body = ''
    ): string {
        $bodyHash = $body === '' ? '' : hash('sha256', $body);
        return $timestamp . "\n" . strtoupper($method) . "\n" . $path . "\n" . $query . "\n" . $bodyHash;
    }

    public static function authorizationHeader(
        string $apiKey,
        string $apiSecret,
        string $timestamp,
        string $method,
        string $path,
        string $query = '',
        string $body = ''
    ): string {
        $stringToSign = self::stringToSign($timestamp, $method, $path, $query, $body);
        $signature = base64_encode(hash_hmac('sha256', $stringToSign, $apiSecret, true));
        return "HMAC-SHA256 {$apiKey}:{$signature}";
    }

    /**
     * Create a hosted Paymos checkout invoice via POST /v1/invoices.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function createInvoice(array $params): array
    {
        if ($this->apiKey === '' || $this->apiSecret === '' || $this->projectId === '') {
            throw new RuntimeException('Paymos apiKey, apiSecret, and projectId must be configured.');
        }

        $amount = trim((string) ($params['amount'] ?? ''));
        if (!preg_match('/^\d+(\.\d{1,18})?$/', $amount) || (float) $amount <= 0) {
            throw new RuntimeException('Invoice amount must be a positive decimal string.');
        }

        $currency = strtoupper(trim((string) ($params['currency'] ?? 'USD')));
        if (!preg_match('/^[A-Z0-9]{2,10}$/', $currency)) {
            throw new RuntimeException('Invalid currency code.');
        }

        $externalOrderId = trim((string) ($params['external_order_id'] ?? $params['externalOrderId'] ?? ''));
        if ($externalOrderId === '' || strlen($externalOrderId) > 128) {
            throw new RuntimeException('external_order_id is required (1-128 chars).');
        }

        $payload = [
            'project_id' => $this->projectId,
            'amount' => $amount,
            'currency' => $currency,
            'external_order_id' => $externalOrderId,
        ];

        if (isset($params['network']) && is_string($params['network']) && trim($params['network']) !== '') {
            $net = strtoupper(trim($params['network']));
            if (!in_array($net, self::SUPPORTED_NETWORKS, true)) {
                throw new RuntimeException("Unsupported Paymos network: {$net}");
            }
            $payload['network'] = $net;
        }

        if (isset($params['client_id']) && is_string($params['client_id']) && trim($params['client_id']) !== '') {
            $cid = trim($params['client_id']);
            $payload['client_id'] = function_exists('mb_substr') ? mb_substr($cid, 0, 200) : substr($cid, 0, 200);
        }

        if (isset($params['customer_fee_percent']) && is_numeric($params['customer_fee_percent'])) {
            $feePct = (int) $params['customer_fee_percent'];
            if ($feePct < 0 || $feePct > 100) {
                throw new RuntimeException('customer_fee_percent must be between 0 and 100.');
            }
            $payload['customer_fee_percent'] = $feePct;
        }

        if (isset($params['products']) && is_array($params['products']) && $params['products'] !== []) {
            $payload['products'] = array_values($params['products']);
        }

        return $this->request('POST', '/v1/invoices', $payload);
    }

    /**
     * Fetch an invoice by ID via GET /v1/invoices/{id}.
     *
     * @return array<string, mixed>
     */
    public function getInvoice(string $invoiceId): array
    {
        if ($this->apiKey === '' || $this->apiSecret === '') {
            throw new RuntimeException('Paymos apiKey and apiSecret must be configured.');
        }
        $clean = trim($invoiceId);
        if (!preg_match('/^[a-zA-Z0-9_-]{4,128}$/', $clean)) {
            throw new RuntimeException('Invalid invoice ID format.');
        }

        return $this->request('GET', '/v1/invoices/' . rawurlencode($clean), null);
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
    private function request(string $method, string $path, ?array $payload, string $query = ''): array
    {
        $url = $this->baseUrl . $path . $query;
        $body = $payload !== null ? json_encode($payload, JSON_THROW_ON_ERROR) : '';
        $timestamp = (string) time();
        $authHeader = self::authorizationHeader($this->apiKey, $this->apiSecret, $timestamp, $method, $path, $query, $body);

        $headers = [
            'Authorization: ' . $authHeader,
            'X-Request-Timestamp: ' . $timestamp,
            'Accept: application/json',
            'User-Agent: paymos-grav/1.0.1',
        ];
        if ($body !== '') {
            $headers[] = 'Content-Type: application/json';
        }

        if ($this->transport !== null) {
            $res = ($this->transport)($method, $url, $headers, $body === '' ? null : $body);
        } else {
            $res = $this->curlRequest($method, $url, $headers, $body === '' ? null : $body);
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
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeoutSeconds),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_FOLLOWLOCATION => false,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $response = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($response === false) {
            throw new RuntimeException('Paymos HTTP transport error: ' . $err);
        }

        return ['status' => $status, 'body' => (string) $response];
    }
}
