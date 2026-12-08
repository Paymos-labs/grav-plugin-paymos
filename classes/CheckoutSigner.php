<?php

declare(strict_types=1);

namespace Grav\Plugin\Paymos;

use RuntimeException;

/**
 * Computes and verifies server-side HMAC-SHA256 signatures for Paymos
 * checkout button parameters so visitors cannot tamper with hidden inputs
 * (amount, currency, order_id, network, description) before invoice creation.
 */
final class CheckoutSigner
{
    public const DOMAIN_PREFIX = 'paymos-grav-checkout-v1|';

    /**
     * Canonicalize checkout fields into a deterministic, unambiguous string.
     *
     * @param array<string, mixed> $fields
     */
    public static function canonicalPayload(array $fields): string
    {
        $normalized = [
            'amount' => isset($fields['amount']) && is_string($fields['amount']) ? $fields['amount'] : '',
            'currency' => isset($fields['currency']) && is_string($fields['currency']) ? $fields['currency'] : '',
            'order_id' => isset($fields['order_id']) && is_string($fields['order_id']) ? $fields['order_id'] : '',
            'network' => isset($fields['network']) && is_string($fields['network']) ? $fields['network'] : '',
            'description' => isset($fields['description']) && is_string($fields['description']) ? $fields['description'] : '',
        ];

        return self::DOMAIN_PREFIX . json_encode(
            $normalized,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Sign checkout fields using the server-side API secret.
     *
     * @param array<string, mixed> $fields
     */
    public static function sign(array $fields, string $secret): string
    {
        $cleanSecret = trim($secret);
        if ($cleanSecret === '') {
            throw new RuntimeException('Paymos api_secret must be configured to sign checkout buttons.');
        }

        return hash_hmac('sha256', self::canonicalPayload($fields), $cleanSecret);
    }

    /**
     * Verify a checkout button signature in constant time. Fails closed on
     * empty secret, missing/malformed signature, or any field mismatch.
     *
     * @param array<string, mixed> $fields
     */
    public static function verify(array $fields, string $signature, string $secret): bool
    {
        $cleanSecret = trim($secret);
        $cleanSig = strtolower(trim($signature));

        if ($cleanSecret === '' || !preg_match('/\A[a-f0-9]{64}\z/', $cleanSig)) {
            return false;
        }

        try {
            $canonical = self::canonicalPayload($fields);
        } catch (\JsonException $e) {
            return false;
        }

        $expected = hash_hmac('sha256', $canonical, $cleanSecret);
        return hash_equals($expected, $cleanSig);
    }
}
