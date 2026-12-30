<?php

declare(strict_types=1);

namespace Grav\Plugin\Paymos;

use RuntimeException;

/**
 * Verifies Paymos X-Webhook-Signature headers (t=<unix>,v1=<hmac_sha256_hex>)
 * with dual-v1 secret rotation and replay timestamp tolerance.
 */
final class WebhookVerifier
{
    public const DEFAULT_TOLERANCE_SECONDS = 300;
    public const CODE_INVALID_PAYLOAD = 400;
    public const CODE_INVALID_SIGNATURE = 401;
    public const CODE_ENVIRONMENT_MISMATCH = 403;

    public static function resolveApiKeyIsTest(string $apiKey): ?bool
    {
        $clean = trim($apiKey);
        if (strpos($clean, 'pk_live_') === 0 || strpos($clean, 'rk_live_') === 0) {
            return false;
        }
        if (strpos($clean, 'pk_test_') === 0 || strpos($clean, 'rk_test_') === 0) {
            return true;
        }

        return null;
    }

    public static function resolveSecretIsTest(string $secret): ?bool
    {
        $clean = trim($secret);
        if (strpos($clean, 'whsec_live_') === 0) {
            return false;
        }
        if (strpos($clean, 'whsec_test_') === 0) {
            return true;
        }

        return null;
    }

    /**
     * Enforce environment parity across configured api_key, matched webhook_secret prefix,
     * and strict boolean data.is_test in the decoded payload.
     *
     * @param array<string, mixed> $payload
     * @throws RuntimeException with code CODE_ENVIRONMENT_MISMATCH (403)
     */
    public static function assertEnvironmentParity(array $payload, string $secret, string $apiKey = ''): void
    {
        $apiKeyIsTest = self::resolveApiKeyIsTest($apiKey);
        $secretIsTest = self::resolveSecretIsTest($secret);

        if ($apiKeyIsTest !== null && $secretIsTest !== null && $apiKeyIsTest !== $secretIsTest) {
            throw new RuntimeException(
                'Paymos webhook environment mismatch (environment_mismatch): webhook secret prefix conflicts with api_key.',
                self::CODE_ENVIRONMENT_MISMATCH
            );
        }

        $expectedIsTest = $apiKeyIsTest !== null ? $apiKeyIsTest : $secretIsTest;
        if ($expectedIsTest === null) {
            return;
        }

        $data = $payload['data'] ?? null;
        if (
            !is_array($data)
            || !array_key_exists('is_test', $data)
            || !is_bool($data['is_test'])
            || $data['is_test'] !== $expectedIsTest
        ) {
            throw new RuntimeException(
                'Paymos webhook environment mismatch (environment_mismatch): payload data.is_test does not match configured environment.',
                self::CODE_ENVIRONMENT_MISMATCH
            );
        }
    }

    /**
     * Verify signature and return decoded webhook event array.
     * When $apiKey is provided or $enforceEnvironment is true, also enforces strict boolean
     * data.is_test and api_key/whsec_* environment parity (throwing code 403 on mismatch).
     *
     * @return array<string, mixed>
     */
    public static function constructEvent(
        string $rawBody,
        string $signatureHeader,
        string $secret,
        int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
        ?int $now = null,
        ?string $apiKey = null,
        bool $enforceEnvironment = false
    ): array {
        if (!self::verify($rawBody, $signatureHeader, $secret, $toleranceSeconds, $now)) {
            throw new RuntimeException('Invalid Paymos webhook signature.', self::CODE_INVALID_SIGNATURE);
        }

        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded) || ($decoded !== [] && array_keys($decoded) === range(0, count($decoded) - 1))) {
            throw new RuntimeException('Invalid Paymos webhook JSON payload.', self::CODE_INVALID_PAYLOAD);
        }

        if ($enforceEnvironment || ($apiKey !== null && trim($apiKey) !== '')) {
            self::assertEnvironmentParity($decoded, $secret, $apiKey ?? '');
        }

        return $decoded;
    }

    public static function verify(
        string $rawBody,
        string $signatureHeader,
        string $secret,
        int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
        ?int $now = null
    ): bool {
        if ($toleranceSeconds < 0) {
            return false;
        }

        $secret = trim($secret);
        $signatureHeader = trim($signatureHeader);
        if ($secret === '' || $signatureHeader === '') {
            return false;
        }

        $timestamp = null;
        $timestampCount = 0;
        $signatures = [];

        foreach (explode(',', $signatureHeader) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) {
                continue;
            }
            $key = trim($kv[0]);
            $val = trim($kv[1]);
            if ($key === 't') {
                $timestampCount++;
                if (ctype_digit($val)) {
                    $timestamp = (int) $val;
                } else {
                    return false;
                }
            } elseif ($key === 'v1' && preg_match('/\A[a-fA-F0-9]{64}\z/', $val)) {
                $signatures[] = strtolower($val);
            }
        }

        if ($timestampCount !== 1 || $timestamp === null || $signatures === []) {
            return false;
        }

        $currentTime = $now ?? time();
        if (abs($currentTime - $timestamp) > $toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        foreach ($signatures as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }

        return false;
    }
}
