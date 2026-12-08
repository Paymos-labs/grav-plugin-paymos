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

    /**
     * Verify signature and return decoded webhook event array.
     *
     * @return array<string, mixed>
     */
    public static function constructEvent(
        string $rawBody,
        string $signatureHeader,
        string $secret,
        int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS,
        ?int $now = null
    ): array {
        if (!self::verify($rawBody, $signatureHeader, $secret, $toleranceSeconds, $now)) {
            throw new RuntimeException('Invalid Paymos webhook signature.');
        }

        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid Paymos webhook JSON payload.');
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
