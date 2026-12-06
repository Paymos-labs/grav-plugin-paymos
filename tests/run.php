<?php

declare(strict_types=1);

require_once __DIR__ . '/../classes/PaymosClient.php';
require_once __DIR__ . '/../classes/WebhookVerifier.php';

use Grav\Plugin\Paymos\PaymosClient;
use Grav\Plugin\Paymos\WebhookVerifier;

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $name): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS: {$name}\n";
    } else {
        $failed++;
        echo "FAIL: {$name}\n";
    }
}

function assertThrows(callable $fn, string $expectedSubstr, string $name): void
{
    global $passed, $failed;
    try {
        $fn();
        $failed++;
        echo "FAIL: {$name} (did not throw)\n";
    } catch (Throwable $e) {
        if (str_contains($e->getMessage(), $expectedSubstr)) {
            $passed++;
            echo "PASS: {$name}\n";
        } else {
            $failed++;
            echo "FAIL: {$name} (got: {$e->getMessage()})\n";
        }
    }
}

// 1. Environment base URL resolution
$sandbox = new PaymosClient('pm_test_123', 'sandbox');
$prod = new PaymosClient('pm_live_123', 'production');
assertTrue($sandbox->getBaseUrl() === 'https://sandbox-api.paymos.io', 'sandbox base URL');
assertTrue($prod->getBaseUrl() === 'https://api.paymos.io', 'production base URL');

// 2. Invoice creation sends expected method, path, headers, and JSON body
$captured = [];
$client = new PaymosClient('pm_live_abc', 'production', 20, function (string $m, string $u, array $h, ?string $b) use (&$captured): array {
    $captured = compact('m', 'u', 'h', 'b');
    return [
        'status' => 200,
        'body' => json_encode(['id' => 'inv_123', 'checkoutUrl' => 'https://pay.paymos.io/inv_123']),
    ];
});
$inv = $client->createInvoice([
    'amount' => '49.50',
    'currency' => 'usd',
    'externalOrderId' => 'ORD-100',
    'description' => 'Grav Pro',
    'successUrl' => 'https://merchant.example/ok',
    'cancelUrl' => 'https://merchant.example/cancel',
]);
assertTrue($inv['id'] === 'inv_123', 'createInvoice returns parsed id');
assertTrue($captured['m'] === 'POST' && $captured['u'] === 'https://api.paymos.io/api/v1/invoices', 'createInvoice endpoint');
assertTrue(in_array('X-Api-Key: pm_live_abc', $captured['h'], true), 'createInvoice sends X-Api-Key');
$sentJson = json_decode((string) $captured['b'], true);
assertTrue($sentJson['amount'] === '49.50' && $sentJson['currency'] === 'USD', 'createInvoice normalizes currency');

// 3. Input validation guards
assertThrows(fn () => (new PaymosClient('', 'sandbox'))->createInvoice(['amount' => '10']), 'API key', 'rejects empty api key');
assertThrows(fn () => $client->createInvoice(['amount' => '-5']), 'positive decimal', 'rejects negative amount');
assertThrows(fn () => $client->createInvoice(['amount' => '10', 'successUrl' => 'javascript:alert(1)']), 'Invalid successUrl', 'rejects non-http successUrl');
assertThrows(fn () => $client->getInvoice('../etc/passwd'), 'Invalid invoice ID', 'rejects path traversal invoice ID');

// 4. API error handling
$errClient = new PaymosClient('pm_live_abc', 'production', 15, fn () => ['status' => 422, 'body' => '{"detail":"Unsupported currency"}']);
assertThrows(fn () => $errClient->createInvoice(['amount' => '10', 'currency' => 'ZZZ']), 'HTTP 422: Unsupported currency', 'propagates HTTP error detail');

// 5. Webhook verification (valid, dual-secret rotation, tampered, expired, malformed)
$secret = 'whsec_test_secret_001';
$rawBody = '{"eventId":"evt_1","eventType":"invoice.paid","data":{"id":"inv_123"}}';
$ts = 1796590000;
$validSig = hash_hmac('sha256', $ts . '.' . $rawBody, $secret);
$otherSig = hash_hmac('sha256', $ts . '.' . $rawBody, 'whsec_old_secret');

assertTrue(WebhookVerifier::verify($rawBody, "t={$ts},v1={$validSig}", $secret, 300, $ts + 10), 'accepts valid webhook signature');
assertTrue(WebhookVerifier::verify($rawBody, "t={$ts},v1={$otherSig},v1={$validSig}", $secret, 300, $ts + 10), 'supports dual-v1 secret rotation');
assertTrue(!WebhookVerifier::verify($rawBody . ' ', "t={$ts},v1={$validSig}", $secret, 300, $ts + 10), 'rejects tampered body');
assertTrue(!WebhookVerifier::verify($rawBody, "t={$ts},v1={$validSig}", $secret, 300, $ts + 400), 'rejects expired timestamp');
assertTrue(!WebhookVerifier::verify($rawBody, 'malformed-header', $secret, 300, $ts), 'rejects malformed signature header');

$evt = WebhookVerifier::constructEvent($rawBody, "t={$ts},v1={$validSig}", $secret, 300, $ts + 5);
assertTrue($evt['eventType'] === 'invoice.paid' && $evt['eventId'] === 'evt_1', 'constructEvent decodes verified payload');

// 6. Verify blueprints.yaml & template files exist and have required fields
$bp = (string) file_get_contents(__DIR__ . '/../blueprints.yaml');
assertTrue(str_contains($bp, 'slug: paymos') && str_contains($bp, "grav: ['1.7', '2.0']"), 'blueprints.yaml declares Grav 1.7 and 2.0');
$tpl = (string) file_get_contents(__DIR__ . '/../templates/partials/paymos-button.html.twig');
assertTrue(str_contains($tpl, "nonce_field('paymos-checkout'") && str_contains($tpl, "|e('html_attr')"), 'Twig template uses CSRF nonce and html_attr escaping');

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
