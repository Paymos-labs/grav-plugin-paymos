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

// 1. Single canonical base URL for both Sandbox (pk_test_) and Production (pk_live_)
$client = new PaymosClient('pk_test_123', 'sk_test_123', 'prj_1');
assertTrue($client->getBaseUrl() === 'https://api.paymos.io', 'uses single canonical api.paymos.io host');

// 2. Canonical Paymos SDK conformance vectors (plugins/sdk-conformance/contract.json)
assertTrue(
    PaymosClient::authorizationHeader(
        'pk_test_key',
        'sk_test_secret',
        '1700000000',
        'POST',
        '/v1/invoices',
        '',
        '{"amount":"10.00"}'
    ) === 'HMAC-SHA256 pk_test_key:AS+pbf8GlSGee9Oh5XhpasBpXB488AGEoqjDMx+dwak=',
    'matches canonical post_signing vector'
);
assertTrue(
    PaymosClient::authorizationHeader(
        'pk_test_key',
        'sk_test_secret',
        '1700000000',
        'POST',
        '/v1/invoices/inv_74BPZFhr9qy9Uz2fbRkdJX/cancel',
        '',
        ''
    ) === 'HMAC-SHA256 pk_test_key:3vOr/bIyVDPQWapX33E1H5tdzAseP+orHIX0q/HNuR8=',
    'matches canonical post_empty_body_signing vector'
);
assertTrue(
    PaymosClient::authorizationHeader(
        'pk_test_key',
        'sk_test_secret',
        '1700000000',
        'GET',
        '/v1/invoices',
        '?limit=50&project_id=prj%2Fa&status=paid&status=paid_over',
        ''
    ) === 'HMAC-SHA256 pk_test_key:O8M5GGSzzJAgj5w1jDViIWS4njJvohvnZi7+twuG+e0=',
    'matches canonical get_query_signing vector'
);

// 3. Invoice creation sends canonical method, path (/v1/invoices), headers, and JSON body
$captured = [];
$mockClient = new PaymosClient('pk_live_abc', 'sk_live_abc', 'prj_grav_1', 20, function (string $m, string $u, array $h, ?string $b) use (&$captured): array {
    $captured = compact('m', 'u', 'h', 'b');
    return [
        'status' => 200,
        'body' => (string) json_encode([
            'invoice_id' => 'inv_123',
            'payment_url' => 'https://pay.paymos.io/i/inv_123',
            'status' => 'awaiting_client',
        ]),
    ];
});
$inv = $mockClient->createInvoice([
    'amount' => '49.50',
    'currency' => 'usd',
    'external_order_id' => 'ORD-100',
    'client_id' => 'buyer-1',
    'products' => [['title' => 'Grav Pro', 'quantity' => 1, 'unit_amount' => '49.50']],
]);
assertTrue($inv['invoice_id'] === 'inv_123', 'createInvoice returns parsed invoice_id');
assertTrue($captured['m'] === 'POST' && $captured['u'] === 'https://api.paymos.io/v1/invoices', 'createInvoice uses POST /v1/invoices');
$hasAuth = false;
$hasTs = false;
foreach ($captured['h'] as $hdrLine) {
    if (str_starts_with($hdrLine, 'Authorization: HMAC-SHA256 pk_live_abc:')) {
        $hasAuth = true;
    }
    if (str_starts_with($hdrLine, 'X-Request-Timestamp: ')) {
        $hasTs = true;
    }
}
assertTrue($hasAuth, 'createInvoice sends HMAC-SHA256 Authorization header');
assertTrue($hasTs, 'createInvoice sends X-Request-Timestamp header');
$sentJson = json_decode((string) $captured['b'], true);
assertTrue(
    $sentJson['project_id'] === 'prj_grav_1'
    && $sentJson['amount'] === '49.50'
    && $sentJson['currency'] === 'USD'
    && $sentJson['external_order_id'] === 'ORD-100',
    'createInvoice sends canonical snake_case wire payload'
);

// 4. Input validation guards
assertThrows(fn () => (new PaymosClient('', 'sk', 'prj_1'))->createInvoice(['amount' => '10', 'external_order_id' => 'o1']), 'must be configured', 'rejects empty api key');
assertThrows(fn () => $mockClient->createInvoice(['amount' => '-5', 'external_order_id' => 'o1']), 'positive decimal', 'rejects negative amount');
assertThrows(fn () => $mockClient->createInvoice(['amount' => '10', 'external_order_id' => '']), 'external_order_id', 'rejects missing external_order_id');
assertThrows(fn () => $mockClient->getInvoice('../etc/passwd'), 'Invalid invoice ID', 'rejects path traversal invoice ID');

// 5. API error handling
$errClient = new PaymosClient('pk_live_abc', 'sk_live_abc', 'prj_grav_1', 15, fn () => ['status' => 400, 'body' => '{"detail":"Unsupported currency"}']);
assertThrows(fn () => $errClient->createInvoice(['amount' => '10', 'currency' => 'ZZZ', 'external_order_id' => 'o2']), 'HTTP 400: Unsupported currency', 'propagates HTTP error detail');

// 6. Canonical dual-v1 webhook vector
$vecBody = '{"event_id":"evt_123","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_123"}}';
$vecHdr = 't=1700000000,v1=ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff,v1=8f62822925c2d12af1b822edcc1e9392ce064c20d003cbbc11f131485348005b';
assertTrue(WebhookVerifier::verify($vecBody, $vecHdr, 'whsec_test_secret', 300, 1700000000), 'matches canonical dual-v1 webhook vector');
assertTrue(!WebhookVerifier::verify($vecBody . ' ', $vecHdr, 'whsec_test_secret', 300, 1700000000), 'rejects tampered body');
assertTrue(!WebhookVerifier::verify($vecBody, $vecHdr, 'whsec_test_secret', 300, 1700000400), 'rejects expired timestamp');
assertTrue(!WebhookVerifier::verify($vecBody, 'malformed-header', 'whsec_test_secret', 300, 1700000000), 'rejects malformed signature header');

$evt = WebhookVerifier::constructEvent($vecBody, $vecHdr, 'whsec_test_secret', 300, 1700000000);
assertTrue($evt['event_type'] === 'invoice.paid' && $evt['event_id'] === 'evt_123', 'constructEvent decodes verified payload');

// 7. Verify blueprints.yaml & template files
$bp = (string) file_get_contents(__DIR__ . '/../blueprints.yaml');
assertTrue(str_contains($bp, 'slug: paymos') && str_contains($bp, "grav: ['1.7', '2.0']"), 'blueprints.yaml declares Grav 1.7 and 2.0');
$tpl = (string) file_get_contents(__DIR__ . '/../templates/partials/paymos-button.html.twig');
assertTrue(str_contains($tpl, "nonce_field('paymos-checkout'") && str_contains($tpl, "|e('html_attr')"), 'Twig template uses CSRF nonce and html_attr escaping');

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
