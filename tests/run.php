<?php

declare(strict_types=1);

require_once __DIR__ . '/stubs.php';
require_once __DIR__ . '/../classes/PaymosClient.php';
require_once __DIR__ . '/../classes/WebhookVerifier.php';
require_once __DIR__ . '/../classes/CheckoutSigner.php';
require_once __DIR__ . '/../paymos.php';

use Grav\Common\Utils;
use Grav\Plugin\Paymos\CheckoutSigner;
use Grav\Plugin\Paymos\PaymosClient;
use Grav\Plugin\Paymos\WebhookVerifier;
use Grav\Plugin\PaymosPlugin;
use RocketTheme\Toolbox\Event\Event;

$passed = 0;
$failed = 0;

function strContains(string $haystack, string $needle): bool
{
    return $needle === '' || strpos($haystack, $needle) !== false;
}

function strStartsWith(string $haystack, string $prefix): bool
{
    return $prefix === '' || strpos($haystack, $prefix) === 0;
}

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
        if (strContains($e->getMessage(), $expectedSubstr)) {
            $passed++;
            echo "PASS: {$name}\n";
        } else {
            $failed++;
            echo "FAIL: {$name} (got: {$e->getMessage()})\n";
        }
    }
}

/**
 * Assert that a captured plugin HTTP response conforms to canonical Paymos RFC 9457 Problem Details.
 *
 * @param array{status:int, headers:array<string, string>, body:array<string, mixed>}|null $response
 * @param array<string, string> $expectedHeaders
 * @param list<string> $forbiddenSubstrings
 */
function assertProblemResponse(
    ?array $response,
    int $expectedStatus,
    string $expectedCode,
    string $expectedTitle,
    string $name,
    array $expectedHeaders = [],
    array $forbiddenSubstrings = []
): void {
    global $passed, $failed;

    if ($response === null) {
        $failed++;
        echo "FAIL: {$name} (response is null)\n";
        return;
    }

    $status = $response['status'];
    $headers = $response['headers'];
    $body = $response['body'];

    $headersOk = ($headers['Content-Type'] ?? '') === PaymosPlugin::PROBLEM_CONTENT_TYPE
        && ($headers['X-Content-Type-Options'] ?? '') === 'nosniff'
        && ($headers['Cache-Control'] ?? '') === 'no-store';
    foreach ($expectedHeaders as $headerName => $headerValue) {
        if (($headers[$headerName] ?? null) !== $headerValue) {
            $headersOk = false;
        }
    }

    $bodyOk = $status === $expectedStatus
        && array_keys($body) === ['type', 'title', 'status', 'detail', 'code']
        && !array_key_exists('error', $body)
        && $body['type'] === PaymosPlugin::PROBLEM_TYPE_PREFIX . $expectedCode
        && $body['title'] === $expectedTitle
        && $body['status'] === $expectedStatus
        && is_string($body['detail']) && $body['detail'] !== ''
        && $body['code'] === $expectedCode;

    $serialized = (string) json_encode($body, JSON_UNESCAPED_SLASHES);
    $leakFree = true;
    foreach ($forbiddenSubstrings as $forbidden) {
        if ($forbidden !== '' && stripos($serialized, $forbidden) !== false) {
            $leakFree = false;
        }
    }

    if ($headersOk && $bodyOk && $leakFree) {
        $passed++;
        echo "PASS: {$name}\n";
    } else {
        $failed++;
        echo "FAIL: {$name} (status={$status}, headers=" . json_encode($headers) . ", body={$serialized})\n";
    }
}

// ---------------------------------------------------------------------------
// Test helpers for PaymosPlugin integration tests (Grav 1.7 + Grav 2.0 mocks)
// ---------------------------------------------------------------------------

final class FakeConfig
{
    /** @var array<string, mixed> */
    private array $values;

    /**
     * @param array<string, mixed> $values
     */
    public function __construct(array $values)
    {
        $this->values = $values;
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    public function get(string $key, $default = null)
    {
        return array_key_exists($key, $this->values) ? $this->values[$key] : $default;
    }
}

final class FakeLog
{
    /** @var list<string> */
    public array $messages = [];

    public function warning(string $msg): void
    {
        $this->messages[] = 'WARN: ' . $msg;
    }

    public function error(string $msg): void
    {
        $this->messages[] = 'ERROR: ' . $msg;
    }
}

final class FakeTwig
{
    /** @var list<string> */
    public array $twig_paths = [];
    public ?string $lastTemplate = null;
    /** @var array<string, mixed> */
    public array $lastVars = [];

    /**
     * @param array<string, mixed> $vars
     */
    public function processTemplate(string $template, array $vars = []): string
    {
        $this->lastTemplate = $template;
        $this->lastVars = $vars;
        return json_encode($vars, JSON_THROW_ON_ERROR);
    }
}

final class FakeUri
{
    private string $path;

    public function __construct(string $path)
    {
        $this->path = $path;
    }

    public function path(): string
    {
        return $this->path;
    }
}

final class FakeGrav implements ArrayAccess
{
    /** @var array<string, mixed> */
    private array $services;
    /** @var array{url:string, code:int}|null */
    public ?array $redirected = null;
    /** @var list<array{name:string, event:Event}> */
    public array $events = [];

    /**
     * @param array<string, mixed> $services
     */
    public function __construct(array $services)
    {
        $this->services = $services;
    }

    public function redirect(string $url, int $code = 302): void
    {
        $this->redirected = ['url' => $url, 'code' => $code];
    }

    public function fireEvent(string $name, Event $event): void
    {
        $this->events[] = ['name' => $name, 'event' => $event];
    }

    #[\ReturnTypeWillChange]
    public function offsetExists($offset)
    {
        return array_key_exists($offset, $this->services);
    }

    #[\ReturnTypeWillChange]
    public function offsetGet($offset)
    {
        return $this->services[$offset] ?? null;
    }

    #[\ReturnTypeWillChange]
    public function offsetSet($offset, $value)
    {
        $this->services[$offset] = $value;
    }

    #[\ReturnTypeWillChange]
    public function offsetUnset($offset)
    {
        unset($this->services[$offset]);
    }
}

final class TestablePaymosPlugin extends PaymosPlugin
{
    /** @var callable */
    private $transport;
    /** @var array{status:int, headers:array<string, string>, body:array<string, mixed>}|null */
    public ?array $jsonResponse = null;
    public string $rawRequestBody = '';

    /**
     * @param FakeGrav $grav
     * @param FakeConfig $config
     * @param callable $transport
     */
    public function __construct(FakeGrav $grav, FakeConfig $config, callable $transport)
    {
        parent::__construct($grav, $config);
        $this->transport = $transport;
    }

    protected function buildClient(): PaymosClient
    {
        return new PaymosClient(
            (string) $this->config->get('plugins.paymos.api_key', ''),
            (string) $this->config->get('plugins.paymos.api_secret', ''),
            (string) $this->config->get('plugins.paymos.project_id', ''),
            (int) $this->config->get('plugins.paymos.timeout_seconds', 15),
            $this->transport
        );
    }

    protected function readRequestBody(): string
    {
        return $this->rawRequestBody;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $body
     */
    protected function emitJsonResponse(int $status, array $headers, array $body): void
    {
        $this->jsonResponse = ['status' => $status, 'headers' => $headers, 'body' => $body];
    }
}

final class Grav17DataObject
{
    /** @var array<string, mixed> */
    private array $data;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }
}

final class Grav17FormMock
{
    /** @var array<string, mixed> */
    private array $data;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public function value(): Grav17DataObject
    {
        return new Grav17DataObject($this->data);
    }
}

final class Grav20FormMock
{
    /** @var array<string, mixed> */
    private array $data;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function value(): array
    {
        return $this->data;
    }
}

// ---------------------------------------------------------------------------
// 1. Single canonical base URL for both Sandbox (pk_test_) and Production (pk_live_)
// ---------------------------------------------------------------------------
$client = new PaymosClient('pk_test_123', 'sk_test_123', 'prj_1');
assertTrue($client->getBaseUrl() === 'https://api.paymos.io', 'uses single canonical api.paymos.io host');

// ---------------------------------------------------------------------------
// 2. Canonical Paymos SDK conformance vectors (plugins/sdk-conformance/contract.json)
// ---------------------------------------------------------------------------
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

// ---------------------------------------------------------------------------
// 3. Invoice creation sends canonical method, path (/v1/invoices), headers, and JSON body
// ---------------------------------------------------------------------------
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
    'network' => 'TRC20', // Must be omitted automatically for fiat USD!
    'external_order_id' => 'ORD-100',
    'client_id' => 'buyer-1',
    'products' => [['title' => 'Grav Pro', 'quantity' => 1, 'unit_amount' => '49.50']],
]);
assertTrue($inv['invoice_id'] === 'inv_123', 'createInvoice returns parsed invoice_id');
assertTrue($captured['m'] === 'POST' && $captured['u'] === 'https://api.paymos.io/v1/invoices', 'createInvoice uses POST /v1/invoices');
$hasAuth = false;
$hasTs = false;
$hasUa = false;
foreach ($captured['h'] as $hdrLine) {
    if (strStartsWith($hdrLine, 'Authorization: HMAC-SHA256 pk_live_abc:')) {
        $hasAuth = true;
    }
    if (strStartsWith($hdrLine, 'X-Request-Timestamp: ')) {
        $hasTs = true;
    }
    if ($hdrLine === 'User-Agent: paymos-grav/1.0.5') {
        $hasUa = true;
    }
}
assertTrue($hasAuth, 'createInvoice sends HMAC-SHA256 Authorization header');
assertTrue($hasTs, 'createInvoice sends X-Request-Timestamp header');
assertTrue($hasUa, 'createInvoice sends User-Agent paymos-grav/1.0.5');
$sentJson = json_decode((string) $captured['b'], true);
assertTrue(
    $sentJson['project_id'] === 'prj_grav_1'
    && $sentJson['amount'] === '49.50'
    && $sentJson['currency'] === 'USD'
    && $sentJson['external_order_id'] === 'ORD-100'
    && !array_key_exists('network', $sentJson),
    'createInvoice sends canonical snake_case wire payload and omits network for fiat invoices'
);

// Crypto invoice preserves validated network
$mockClient->createInvoice([
    'amount' => '100.00',
    'currency' => 'USDT',
    'network' => 'TRC20',
    'external_order_id' => 'ORD-101',
]);
$cryptoSent = json_decode((string) $captured['b'], true);
assertTrue(
    $cryptoSent['currency'] === 'USDT' && ($cryptoSent['network'] ?? null) === 'TRC20',
    'createInvoice includes network for supported crypto currency'
);

// Gold-backed XAUT is accepted as a supported crypto asset
$mockClient->createInvoice([
    'amount' => '0.25',
    'currency' => 'XAUT',
    'network' => 'ERC20',
    'external_order_id' => 'ORD-102',
]);
$xautSent = json_decode((string) $captured['b'], true);
assertTrue(
    $xautSent['currency'] === 'XAUT' && ($xautSent['network'] ?? null) === 'ERC20',
    'createInvoice accepts gold-backed XAUT with valid network'
);

// ---------------------------------------------------------------------------
// 4. Strict currency allowlist, amount bounds, HTTPS & SSRF guards
// ---------------------------------------------------------------------------
assertTrue(count(PaymosClient::SUPPORTED_CRYPTO_CURRENCIES) === 5, 'allowlist defines exactly 5 crypto assets');
assertTrue(count(PaymosClient::SUPPORTED_FIAT_CURRENCIES) === 45, 'allowlist defines exact 45 canonical Paymos fiat currencies');
assertTrue(PaymosClient::isSupportedCurrency('USD') && PaymosClient::isSupportedCurrency('EUR') && PaymosClient::isSupportedCurrency('TWD'), 'accepts canonical fiat currencies');
assertTrue(PaymosClient::isSupportedCurrency('USDT') && PaymosClient::isSupportedCurrency('USD1') && PaymosClient::isSupportedCurrency('XAUT'), 'accepts canonical crypto assets');
assertTrue(!PaymosClient::isSupportedCurrency('ZZZ') && !PaymosClient::isSupportedCurrency('BTC') && !PaymosClient::isSupportedCurrency('KZT'), 'rejects unsupported/retired currencies');

assertTrue(PaymosClient::isValidAmount('0.000000000000000001'), 'accepts 18 fractional digits');
assertTrue(PaymosClient::isValidAmount('99999999999999999999.999999999999999999'), 'accepts 20 integer and 18 fractional digits');
assertTrue(!PaymosClient::isValidAmount('0') && !PaymosClient::isValidAmount('0.00'), 'rejects zero amount');
assertTrue(!PaymosClient::isValidAmount('-5.00'), 'rejects negative amount');
assertTrue(!PaymosClient::isValidAmount('100000000000000000000'), 'rejects 21 integer digits');
assertTrue(!PaymosClient::isValidAmount('1.0000000000000000001'), 'rejects 19 fractional digits');
assertTrue(!PaymosClient::isValidAmount('1e5'), 'rejects scientific notation amount');

assertThrows(fn () => (new PaymosClient('', 'sk', 'prj_1'))->createInvoice(['amount' => '10', 'external_order_id' => 'o1']), 'must be configured', 'rejects empty api key');
assertThrows(fn () => $mockClient->createInvoice(['amount' => '-5', 'external_order_id' => 'o1']), 'positive decimal', 'rejects negative amount');
assertThrows(fn () => $mockClient->createInvoice(['amount' => '0.00', 'external_order_id' => 'o1']), 'positive decimal', 'rejects zero amount');
assertThrows(fn () => $mockClient->createInvoice(['amount' => '10', 'currency' => 'ZZZ', 'external_order_id' => 'o1']), 'Unsupported currency', 'rejects unknown currency ZZZ');
assertThrows(fn () => $mockClient->createInvoice(['amount' => '10', 'currency' => 'BTC', 'external_order_id' => 'o1']), 'Unsupported currency', 'rejects unsupported currency BTC');
assertThrows(fn () => $mockClient->createInvoice(['amount' => '10', 'currency' => 'USDT', 'network' => 'DOGE', 'external_order_id' => 'o1']), 'Unsupported Paymos network', 'rejects unsupported network');
assertThrows(fn () => $mockClient->createInvoice(['amount' => '10', 'external_order_id' => '']), 'external_order_id', 'rejects missing external_order_id');
assertThrows(fn () => $mockClient->getInvoice('../etc/passwd'), 'Invalid invoice ID', 'rejects path traversal invoice ID');

// HTTPS-only payment_url validation
assertTrue(PaymosClient::isValidHttpsUrl('https://pay.paymos.io/i/inv_123'), 'accepts valid HTTPS payment_url');
assertTrue(!PaymosClient::isValidHttpsUrl('http://pay.paymos.io/i/inv_123'), 'rejects cleartext HTTP payment_url');
assertTrue(!PaymosClient::isValidHttpsUrl('javascript:alert(1)'), 'rejects javascript: payment_url');
assertTrue(!PaymosClient::isValidHttpsUrl('/i/inv_123'), 'rejects relative payment_url');
assertTrue(!PaymosClient::isValidHttpsUrl('//evil.example/i/inv_123'), 'rejects protocol-relative payment_url');
assertTrue(!PaymosClient::isValidHttpsUrl('https://user:pass@pay.paymos.io/i/inv_123'), 'rejects userinfo in payment_url');

// base_url validation rejects cleartext HTTP and SSRF targets
assertTrue(PaymosClient::validateBaseUrl('https://api.paymos.io/') === 'https://api.paymos.io', 'validateBaseUrl accepts canonical HTTPS domain');
assertThrows(fn () => new PaymosClient('pk', 'sk', 'prj', 15, null, 'http://api.paymos.io'), 'https://', 'base_url rejects cleartext http://');
assertThrows(fn () => new PaymosClient('pk', 'sk', 'prj', 15, null, 'https://127.0.0.1'), 'IP address', 'base_url rejects loopback IPv4');
assertThrows(fn () => new PaymosClient('pk', 'sk', 'prj', 15, null, 'https://169.254.169.254'), 'IP address', 'base_url rejects cloud metadata IP');
assertThrows(fn () => new PaymosClient('pk', 'sk', 'prj', 15, null, 'https://10.0.0.1'), 'IP address', 'base_url rejects RFC1918 private IP');
assertThrows(fn () => new PaymosClient('pk', 'sk', 'prj', 15, null, 'https://[::1]'), 'IP address', 'base_url rejects IPv6 loopback');
assertThrows(fn () => new PaymosClient('pk', 'sk', 'prj', 15, null, 'https://localhost'), 'public domain', 'base_url rejects localhost');
assertThrows(fn () => new PaymosClient('pk', 'sk', 'prj', 15, null, 'https://metadata.google.internal'), 'local or internal', 'base_url rejects .internal metadata host');
assertThrows(fn () => new PaymosClient('pk', 'sk', 'prj', 15, null, 'https://printer.local'), 'local or internal', 'base_url rejects .local host');
assertThrows(fn () => new PaymosClient('pk', 'sk', 'prj', 15, null, 'https://user:pass@api.paymos.io'), 'https://', 'base_url rejects embedded credentials');

// ---------------------------------------------------------------------------
// 5. API error handling
// ---------------------------------------------------------------------------
$errClient = new PaymosClient('pk_live_abc', 'sk_live_abc', 'prj_grav_1', 15, fn () => ['status' => 400, 'body' => '{"detail":"Amount below minimum"}']);
assertThrows(fn () => $errClient->createInvoice(['amount' => '10', 'currency' => 'USD', 'external_order_id' => 'o2']), 'HTTP 400: Amount below minimum', 'propagates HTTP error detail');

// ---------------------------------------------------------------------------
// 6. Canonical dual-v1 webhook vector
// ---------------------------------------------------------------------------
$vecBody = '{"event_id":"evt_123","event_type":"invoice.paid","version":1,"occurred_at":1700000000,"data":{"invoice_id":"inv_123"}}';
$vecHdr = 't=1700000000,v1=ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff,v1=8f62822925c2d12af1b822edcc1e9392ce064c20d003cbbc11f131485348005b';
assertTrue(WebhookVerifier::verify($vecBody, $vecHdr, 'whsec_test_secret', 300, 1700000000), 'matches canonical dual-v1 webhook vector');
assertTrue(!WebhookVerifier::verify($vecBody . ' ', $vecHdr, 'whsec_test_secret', 300, 1700000000), 'rejects tampered body');
assertTrue(!WebhookVerifier::verify($vecBody, $vecHdr, 'whsec_test_secret', 300, 1700000400), 'rejects expired timestamp');
assertTrue(!WebhookVerifier::verify($vecBody, 'malformed-header', 'whsec_test_secret', 300, 1700000000), 'rejects malformed signature header');

$evt = WebhookVerifier::constructEvent($vecBody, $vecHdr, 'whsec_test_secret', 300, 1700000000);
assertTrue($evt['event_type'] === 'invoice.paid' && $evt['event_id'] === 'evt_123', 'constructEvent decodes verified payload');

// ---------------------------------------------------------------------------
// 7. CheckoutSigner unit tests
// ---------------------------------------------------------------------------
$fields = [
    'amount' => '49.00',
    'currency' => 'USD',
    'order_id' => 'ORDER-1042',
    'network' => '',
    'description' => 'Pro License',
];
$sig = CheckoutSigner::sign($fields, 'sk_test_secret_value');
assertTrue(preg_match('/\A[a-f0-9]{64}\z/', $sig) === 1, 'CheckoutSigner produces 64-char hex HMAC-SHA256');
assertTrue(CheckoutSigner::verify($fields, $sig, 'sk_test_secret_value'), 'CheckoutSigner verifies untampered fields');
assertTrue(!CheckoutSigner::verify(array_merge($fields, ['amount' => '0.01']), $sig, 'sk_test_secret_value'), 'CheckoutSigner rejects tampered amount (49.00 -> 0.01)');
assertTrue(!CheckoutSigner::verify(array_merge($fields, ['currency' => 'JPY']), $sig, 'sk_test_secret_value'), 'CheckoutSigner rejects tampered currency');
assertTrue(!CheckoutSigner::verify(array_merge($fields, ['order_id' => 'ORDER-9999']), $sig, 'sk_test_secret_value'), 'CheckoutSigner rejects tampered order_id');
assertTrue(!CheckoutSigner::verify(array_merge($fields, ['network' => 'TRC20']), $sig, 'sk_test_secret_value'), 'CheckoutSigner rejects tampered network');
assertTrue(!CheckoutSigner::verify(array_merge($fields, ['description' => 'Free']), $sig, 'sk_test_secret_value'), 'CheckoutSigner rejects tampered description');
assertTrue(!CheckoutSigner::verify($fields, '', 'sk_test_secret_value'), 'CheckoutSigner rejects missing signature');
assertTrue(!CheckoutSigner::verify($fields, $sig, ''), 'CheckoutSigner fails closed on empty api_secret');
assertThrows(fn () => CheckoutSigner::sign($fields, ''), 'api_secret', 'CheckoutSigner::sign rejects empty secret');

// Delimiter injection guard (pipe characters inside fields cannot collide)
$sigPipeA = CheckoutSigner::sign(['amount' => '10.00', 'currency' => 'USD', 'order_id' => 'a|b', 'network' => '', 'description' => 'c'], 'sk_test_secret_value');
$sigPipeB = CheckoutSigner::sign(['amount' => '10.00', 'currency' => 'USD', 'order_id' => 'a', 'network' => '', 'description' => 'b|c'], 'sk_test_secret_value');
assertTrue($sigPipeA !== $sigPipeB, 'CheckoutSigner prevents field-delimiter collision');

// ---------------------------------------------------------------------------
// 8. Grav 1.7 (Data object with toArray) AND Grav 2.0 (plain array) Form action tests
// ---------------------------------------------------------------------------
$baseConfig = [
    'plugins.paymos.api_key' => 'pk_test_grav',
    'plugins.paymos.api_secret' => 'sk_test_grav_secret',
    'plugins.paymos.project_id' => 'prj_grav_test',
    'plugins.paymos.default_currency' => 'USD',
    'plugins.paymos.checkout_route' => '/paymos/checkout',
    'plugins.paymos.webhook_route' => '/paymos/webhook',
    'plugins.paymos.timeout_seconds' => 15,
];

// Grav 2.0 Form mock ($form->value() returns plain array)
$grav20Log = new FakeLog();
$grav20 = new FakeGrav(['log' => $grav20Log, 'twig' => new FakeTwig(), 'uri' => new FakeUri('/')]);
$grav20Payload = null;
$plugin20 = new TestablePaymosPlugin($grav20, new FakeConfig($baseConfig), function (string $m, string $u, array $h, ?string $b) use (&$grav20Payload): array {
    $grav20Payload = json_decode((string) $b, true);
    return ['status' => 201, 'body' => '{"invoice_id":"inv_g20","payment_url":"https://pay.paymos.io/i/inv_g20"}'];
});
$event20 = new Event([
    'action' => 'paymos_checkout',
    'form' => new Grav20FormMock([
        'amount' => '25.00',
        'email' => 'customer@example.com',
        'description' => 'Workshop Ticket',
        'order_id' => 'GRAV20-ORD-1',
    ]),
    'params' => ['currency' => 'USD'],
]);
$plugin20->onFormProcessed($event20);
assertTrue(
    $grav20->redirected !== null
    && $grav20->redirected['url'] === 'https://pay.paymos.io/i/inv_g20'
    && $grav20->redirected['code'] === 303
    && $grav20Payload['amount'] === '25.00'
    && $grav20Payload['external_order_id'] === 'GRAV20-ORD-1'
    && $grav20Payload['client_id'] === 'customer@example.com'
    && !$event20->isPropagationStopped(),
    'onFormProcessed works with Grav 2.0 plain-array Form::value()'
);

// Grav 1.7 Form mock ($form->value() returns Data object with toArray())
$grav17Log = new FakeLog();
$grav17 = new FakeGrav(['log' => $grav17Log, 'twig' => new FakeTwig(), 'uri' => new FakeUri('/')]);
$grav17Payload = null;
$plugin17 = new TestablePaymosPlugin($grav17, new FakeConfig($baseConfig), function (string $m, string $u, array $h, ?string $b) use (&$grav17Payload): array {
    $grav17Payload = json_decode((string) $b, true);
    return ['status' => 201, 'body' => '{"invoice_id":"inv_g17","payment_url":"https://pay.paymos.io/i/inv_g17"}'];
});
$event17 = new Event([
    'action' => 'paymos_checkout',
    'form' => new Grav17FormMock([
        'amount' => '39.99',
        'email' => 'legacy@example.com',
        'description' => 'Grav 1.7 Order',
        'order_id' => 'GRAV17-ORD-1',
    ]),
    'params' => ['currency' => 'EUR'],
]);
$plugin17->onFormProcessed($event17);
assertTrue(
    $grav17->redirected !== null
    && $grav17->redirected['url'] === 'https://pay.paymos.io/i/inv_g17'
    && $grav17->redirected['code'] === 303
    && $grav17Payload['amount'] === '39.99'
    && $grav17Payload['currency'] === 'EUR'
    && $grav17Payload['external_order_id'] === 'GRAV17-ORD-1'
    && !$event17->isPropagationStopped(),
    'onFormProcessed works with Grav 1.7 Data-object Form::value()->toArray()'
);

// Non-HTTPS payment_url rejected in Form action
$gravBadUrl = new FakeGrav(['log' => new FakeLog(), 'twig' => new FakeTwig(), 'uri' => new FakeUri('/')]);
$pluginBadFormUrl = new TestablePaymosPlugin($gravBadUrl, new FakeConfig($baseConfig), fn () => [
    'status' => 201,
    'body' => '{"invoice_id":"inv_http","payment_url":"http://pay.paymos.io/i/inv_http"}',
]);
$eventBadUrl = new Event([
    'action' => 'paymos_checkout',
    'form' => new Grav20FormMock(['amount' => '15.00', 'order_id' => 'ORD-HTTP']),
    'params' => ['currency' => 'USD'],
]);
$pluginBadFormUrl->onFormProcessed($eventBadUrl);
assertTrue(
    $gravBadUrl->redirected === null
    && $eventBadUrl->isPropagationStopped()
    && count($gravBadUrl->events) === 1
    && $gravBadUrl->events[0]['name'] === 'onFormValidationError',
    'onFormProcessed rejects non-HTTPS payment_url without redirecting'
);

// ---------------------------------------------------------------------------
// 9. End-to-end pay button signing & checkout POST tamper protection tests
// ---------------------------------------------------------------------------
$makeCheckoutRunner = function (array $configOverrides, callable $transport): array {
    global $baseConfig;
    $twig = new FakeTwig();
    $log = new FakeLog();
    $grav = new FakeGrav([
        'twig' => $twig,
        'log' => $log,
        'uri' => new FakeUri('/paymos/checkout'),
    ]);
    $plugin = new TestablePaymosPlugin($grav, new FakeConfig(array_merge($baseConfig, $configOverrides)), $transport);
    return [$plugin, $grav, $twig, $log];
};

// 9a. Valid signed button POST succeeds and api_secret never leaks into rendered button variables
$apiCalls = 0;
$lastBody = null;
[$btnPlugin, $btnGrav, $btnTwig] = $makeCheckoutRunner([], function (string $m, string $u, array $h, ?string $b) use (&$apiCalls, &$lastBody): array {
    $apiCalls++;
    $lastBody = json_decode((string) $b, true);
    return ['status' => 201, 'body' => '{"invoice_id":"inv_btn_1","payment_url":"https://pay.paymos.io/i/inv_btn_1"}'];
});
$rendered = $btnPlugin->renderPayButton('49.00', 'Pay $49', [
    'currency' => 'USD',
    'order_id' => 'ORDER-1042',
    'description' => 'Pro License',
    'network' => 'TRC20', // Must be cleared for fiat USD
]);
assertTrue(!strContains($rendered, 'sk_test_grav_secret'), 'renderPayButton never leaks api_secret into rendered template');
assertTrue($btnTwig->lastVars['network'] === '', 'renderPayButton clears network for fiat currency');
assertTrue(preg_match('/\A[a-f0-9]{64}\z/', (string) $btnTwig->lastVars['paymos_sig']) === 1, 'renderPayButton populates paymos_sig HMAC');

$_SERVER['REQUEST_METHOD'] = 'POST';
Utils::$nonceValid = true;
$_POST = [
    'paymos-nonce' => Utils::$expectedNonce,
    'amount' => $btnTwig->lastVars['amount'],
    'currency' => $btnTwig->lastVars['currency'],
    'order_id' => $btnTwig->lastVars['order_id'],
    'description' => $btnTwig->lastVars['description'],
    'paymos_sig' => $btnTwig->lastVars['paymos_sig'],
];
$btnPlugin->onPagesInitialized();
assertTrue(
    $apiCalls === 1
    && $btnGrav->redirected !== null
    && $btnGrav->redirected['url'] === 'https://pay.paymos.io/i/inv_btn_1'
    && $btnGrav->redirected['code'] === 303
    && $lastBody['amount'] === '49.00'
    && $lastBody['currency'] === 'USD'
    && $lastBody['external_order_id'] === 'ORDER-1042'
    && !array_key_exists('network', $lastBody),
    'valid signed pay button POST succeeds and redirects to HTTPS payment_url'
);

// 9b. Tampering amount (49.00 -> 0.01) is rejected BEFORE createInvoice
$tamperCalls = 0;
[$tPlugin, $tGrav] = $makeCheckoutRunner([], function () use (&$tamperCalls): array {
    $tamperCalls++;
    return ['status' => 201, 'body' => '{"invoice_id":"inv_x","payment_url":"https://pay.paymos.io/i/inv_x"}'];
});
$_POST['amount'] = '0.01';
$tPlugin->onPagesInitialized();
assertTrue(
    $tamperCalls === 0 && $tGrav->redirected === null,
    'tampering amount (49.00 -> 0.01) stops before API call and redirect'
);
assertProblemResponse(
    $tPlugin->jsonResponse,
    403,
    'invalid_checkout_signature',
    'Forbidden',
    'tampering amount (49.00 -> 0.01) returns RFC 9457 HTTP 403 Problem Details'
);

// 9c. Tampering currency (USD -> JPY) is rejected BEFORE createInvoice
[$tcPlugin, $tcGrav] = $makeCheckoutRunner([], function () use (&$tamperCalls): array {
    $tamperCalls++;
    return ['status' => 201, 'body' => '{"invoice_id":"inv_x","payment_url":"https://pay.paymos.io/i/inv_x"}'];
});
$_POST['amount'] = '49.00';
$_POST['currency'] = 'JPY';
$tcPlugin->onPagesInitialized();
assertTrue(
    $tamperCalls === 0 && $tcGrav->redirected === null,
    'tampering currency (USD -> JPY) stops before API call and redirect'
);
assertProblemResponse(
    $tcPlugin->jsonResponse,
    403,
    'invalid_checkout_signature',
    'Forbidden',
    'tampering currency (USD -> JPY) returns RFC 9457 HTTP 403 Problem Details'
);

// 9d. Tampering order_id is rejected BEFORE createInvoice
[$toPlugin, $toGrav] = $makeCheckoutRunner([], function () use (&$tamperCalls): array {
    $tamperCalls++;
    return ['status' => 201, 'body' => '{"invoice_id":"inv_x","payment_url":"https://pay.paymos.io/i/inv_x"}'];
});
$_POST['currency'] = 'USD';
$_POST['order_id'] = 'ORDER-HIJACK';
$toPlugin->onPagesInitialized();
assertTrue(
    $tamperCalls === 0 && $toGrav->redirected === null,
    'tampering order_id stops before API call and redirect'
);
assertProblemResponse(
    $toPlugin->jsonResponse,
    403,
    'invalid_checkout_signature',
    'Forbidden',
    'tampering order_id returns RFC 9457 HTTP 403 Problem Details'
);

// 9e. Missing signature is rejected BEFORE createInvoice
[$msPlugin, $msGrav] = $makeCheckoutRunner([], function () use (&$tamperCalls): array {
    $tamperCalls++;
    return ['status' => 201, 'body' => '{"invoice_id":"inv_x","payment_url":"https://pay.paymos.io/i/inv_x"}'];
});
$_POST['order_id'] = 'ORDER-1042';
unset($_POST['paymos_sig']);
$msPlugin->onPagesInitialized();
assertTrue(
    $tamperCalls === 0 && $msGrav->redirected === null,
    'missing paymos_sig stops before API call and redirect'
);
assertProblemResponse(
    $msPlugin->jsonResponse,
    403,
    'invalid_checkout_signature',
    'Forbidden',
    'missing paymos_sig returns RFC 9457 HTTP 403 Problem Details'
);

// 9f. Missing server-side api_secret fails closed
[$nsPlugin, $nsGrav] = $makeCheckoutRunner(['plugins.paymos.api_secret' => ''], function () use (&$tamperCalls): array {
    $tamperCalls++;
    return ['status' => 201, 'body' => '{"invoice_id":"inv_x","payment_url":"https://pay.paymos.io/i/inv_x"}'];
});
$_POST['paymos_sig'] = $btnTwig->lastVars['paymos_sig'];
$nsPlugin->onPagesInitialized();
assertTrue(
    $tamperCalls === 0 && $nsGrav->redirected === null,
    'missing api_secret stops before API call and redirect'
);
assertProblemResponse(
    $nsPlugin->jsonResponse,
    403,
    'invalid_checkout_signature',
    'Forbidden',
    'missing api_secret fails closed with RFC 9457 HTTP 403 Problem Details',
    [],
    ['api_secret']
);

// 9g. Invalid currency is rejected even if signed
$badCurrCalls = 0;
[$bcPlugin, $bcGrav, $bcTwig] = $makeCheckoutRunner([], function () use (&$badCurrCalls): array {
    $badCurrCalls++;
    return ['status' => 201, 'body' => '{"invoice_id":"inv_x","payment_url":"https://pay.paymos.io/i/inv_x"}'];
});
$bcPlugin->renderPayButton('49.00', 'Pay', ['currency' => 'ZZZ', 'order_id' => 'ORD-BAD-CURR']);
$_POST = [
    'paymos-nonce' => Utils::$expectedNonce,
    'amount' => $bcTwig->lastVars['amount'],
    'currency' => $bcTwig->lastVars['currency'],
    'order_id' => $bcTwig->lastVars['order_id'],
    'paymos_sig' => $bcTwig->lastVars['paymos_sig'],
];
$bcPlugin->onPagesInitialized();
assertTrue(
    $badCurrCalls === 0 && $bcGrav->redirected === null,
    'invalid currency (ZZZ) stops before API call and redirect'
);
assertProblemResponse(
    $bcPlugin->jsonResponse,
    400,
    'unsupported_currency',
    'Bad Request',
    'invalid currency (ZZZ) returns RFC 9457 HTTP 400 Problem Details'
);

// 9h. Non-HTTPS payment_url returned by API is rejected with HTTP 502
foreach (['http://pay.paymos.io/i/inv_1', 'javascript:alert(1)', '/relative/checkout', '//evil.example/pay'] as $badUrl) {
    [$buPlugin, $buGrav, $buTwig] = $makeCheckoutRunner([], fn () => [
        'status' => 201,
        'body' => json_encode(['invoice_id' => 'inv_bad_url', 'payment_url' => $badUrl], JSON_THROW_ON_ERROR),
    ]);
    $buPlugin->renderPayButton('10.00', 'Pay', ['currency' => 'USD', 'order_id' => 'ORD-URL']);
    $_POST = [
        'paymos-nonce' => Utils::$expectedNonce,
        'amount' => $buTwig->lastVars['amount'],
        'currency' => $buTwig->lastVars['currency'],
        'order_id' => $buTwig->lastVars['order_id'],
        'paymos_sig' => $buTwig->lastVars['paymos_sig'],
    ];
    $buPlugin->onPagesInitialized();
    assertTrue(
        $buGrav->redirected === null,
        "checkout POST does not redirect to non-HTTPS payment_url ({$badUrl})"
    );
    assertProblemResponse(
        $buPlugin->jsonResponse,
        502,
        'invalid_payment_url',
        'Bad Gateway',
        "checkout POST rejects non-HTTPS payment_url ({$badUrl}) with RFC 9457 HTTP 502 Problem Details",
        [],
        [$badUrl]
    );
}

// 9i. Signed crypto button (USDT + TRC20) succeeds; tampering network (TRC20 -> ERC20) is rejected
$cryptoBtnCalls = 0;
$cryptoBtnBody = null;
[$cbPlugin, $cbGrav, $cbTwig] = $makeCheckoutRunner([], function (string $m, string $u, array $h, ?string $b) use (&$cryptoBtnCalls, &$cryptoBtnBody): array {
    $cryptoBtnCalls++;
    $cryptoBtnBody = json_decode((string) $b, true);
    return ['status' => 201, 'body' => '{"invoice_id":"inv_usdt","payment_url":"https://pay.paymos.io/i/inv_usdt"}'];
});
$cbPlugin->renderPayButton('100.00', 'Pay 100 USDT', ['currency' => 'USDT', 'network' => 'TRC20', 'order_id' => 'ORD-USDT-1']);
$_POST = [
    'paymos-nonce' => Utils::$expectedNonce,
    'amount' => $cbTwig->lastVars['amount'],
    'currency' => $cbTwig->lastVars['currency'],
    'network' => $cbTwig->lastVars['network'],
    'order_id' => $cbTwig->lastVars['order_id'],
    'paymos_sig' => $cbTwig->lastVars['paymos_sig'],
];
$cbPlugin->onPagesInitialized();
assertTrue(
    $cryptoBtnCalls === 1
    && $cbGrav->redirected !== null
    && $cbGrav->redirected['url'] === 'https://pay.paymos.io/i/inv_usdt'
    && ($cryptoBtnBody['network'] ?? null) === 'TRC20',
    'valid signed crypto button POST includes validated network'
);

$netTamperCalls = 0;
[$ntPlugin, $ntGrav] = $makeCheckoutRunner([], function () use (&$netTamperCalls): array {
    $netTamperCalls++;
    return ['status' => 201, 'body' => '{"invoice_id":"inv_x","payment_url":"https://pay.paymos.io/i/inv_x"}'];
});
$_POST['network'] = 'ERC20';
$ntPlugin->onPagesInitialized();
assertTrue(
    $netTamperCalls === 0 && $ntGrav->redirected === null,
    'tampering network (TRC20 -> ERC20) stops before API call and redirect'
);
assertProblemResponse(
    $ntPlugin->jsonResponse,
    403,
    'invalid_checkout_signature',
    'Forbidden',
    'tampering network (TRC20 -> ERC20) returns RFC 9457 HTTP 403 Problem Details'
);

// 9j. Button rendered without order_id auto-generates order_id on valid POST, rejects injected order_id
$autoIdCalls = 0;
$autoIdBody = null;
[$aiPlugin, $aiGrav, $aiTwig] = $makeCheckoutRunner([], function (string $m, string $u, array $h, ?string $b) use (&$autoIdCalls, &$autoIdBody): array {
    $autoIdCalls++;
    $autoIdBody = json_decode((string) $b, true);
    return ['status' => 201, 'body' => '{"invoice_id":"inv_auto","payment_url":"https://pay.paymos.io/i/inv_auto"}'];
});
$aiPlugin->renderPayButton('19.00', 'Pay $19', ['currency' => 'USD']);
$_POST = [
    'paymos-nonce' => Utils::$expectedNonce,
    'amount' => $aiTwig->lastVars['amount'],
    'currency' => $aiTwig->lastVars['currency'],
    'paymos_sig' => $aiTwig->lastVars['paymos_sig'],
];
$aiPlugin->onPagesInitialized();
assertTrue(
    $autoIdCalls === 1
    && $aiGrav->redirected !== null
    && strStartsWith((string) ($autoIdBody['external_order_id'] ?? ''), 'grav-'),
    'valid signed button without order_id auto-generates grav-* external_order_id'
);

$injOrderCalls = 0;
[$ioPlugin, $ioGrav] = $makeCheckoutRunner([], function () use (&$injOrderCalls): array {
    $injOrderCalls++;
    return ['status' => 201, 'body' => '{"invoice_id":"inv_x","payment_url":"https://pay.paymos.io/i/inv_x"}'];
});
$_POST['order_id'] = 'INJECTED-ORDER';
$ioPlugin->onPagesInitialized();
assertTrue(
    $injOrderCalls === 0 && $ioGrav->redirected === null,
    'injecting unsigned order_id stops before API call and redirect'
);
assertProblemResponse(
    $ioPlugin->jsonResponse,
    403,
    'invalid_checkout_signature',
    'Forbidden',
    'injecting unsigned order_id onto orderless button returns RFC 9457 HTTP 403 Problem Details'
);

// ---------------------------------------------------------------------------
// 10. Security hardening regression tests (audit findings)
// ---------------------------------------------------------------------------

// 10a. Reject CR/LF/NUL in api_key in both __construct and authorizationHeader (before trim!)
foreach (["pk_live_abc\r\nX-Injected: 1", "\npk_live_abc", "pk_live_abc\r", "pk_live_abc\0", "\0pk_live_abc"] as $badKey) {
    assertThrows(
        fn () => new PaymosClient($badKey, 'sk_test_123', 'prj_1'),
        'control characters',
        'PaymosClient::__construct rejects CR/LF/NUL in api_key'
    );
    assertThrows(
        fn () => PaymosClient::authorizationHeader($badKey, 'sk_test_123', '1700000000', 'POST', '/v1/invoices', '', '{}'),
        'control characters',
        'PaymosClient::authorizationHeader rejects CR/LF/NUL in api_key'
    );
}

// 10b. Reject raw leading/trailing CR/LF/NUL/whitespace in isValidHttpsUrl & validateBaseUrl
foreach ([
    "https://pay.paymos.io/i/inv_1\r\n",
    "\r\nhttps://pay.paymos.io/i/inv_1",
    "https://pay.paymos.io/i/inv_1\0",
    "\0https://pay.paymos.io/i/inv_1",
    " https://pay.paymos.io/i/inv_1",
    "https://pay.paymos.io/i/inv_1 ",
    "https://pay.paymos.io/i/inv_1\t",
] as $rawBadPaymentUrl) {
    assertTrue(!PaymosClient::isValidHttpsUrl($rawBadPaymentUrl), 'isValidHttpsUrl rejects raw leading/trailing control/whitespace');
}

foreach ([
    "https://api.paymos.io\r\n",
    "\r\nhttps://api.paymos.io",
    "https://api.paymos.io\nX-Evil: 1",
    "https://api.paymos.io\0",
    "\0https://api.paymos.io",
    "https://api.paymos.io\t",
] as $rawBadBaseUrl) {
    assertThrows(
        fn () => PaymosClient::validateBaseUrl($rawBadBaseUrl),
        'control characters',
        'validateBaseUrl rejects leading/trailing/embedded CR/LF/NUL/tab before trim'
    );
    assertThrows(
        fn () => new PaymosClient('pk_test_1', 'sk_test_1', 'prj_1', 15, null, $rawBadBaseUrl),
        'control characters',
        'PaymosClient::__construct rejects control chars in baseUrlOverride'
    );
}

// Leading/trailing \r\n or \0 in payment_url rejected in BOTH onFormProcessed and handleCheckoutRequest
foreach (["https://pay.paymos.io/i/inv_1\r\n", "\0https://pay.paymos.io/i/inv_1"] as $crlfPaymentUrl) {
    $gravFormCrlf = new FakeGrav(['log' => new FakeLog(), 'twig' => new FakeTwig(), 'uri' => new FakeUri('/')]);
    $pluginFormCrlf = new TestablePaymosPlugin($gravFormCrlf, new FakeConfig($baseConfig), fn () => [
        'status' => 201,
        'body' => json_encode(['invoice_id' => 'inv_crlf', 'payment_url' => $crlfPaymentUrl], JSON_THROW_ON_ERROR),
    ]);
    $evFormCrlf = new Event([
        'action' => 'paymos_checkout',
        'form' => new Grav20FormMock(['amount' => '12.00', 'order_id' => 'ORD-CRLF']),
        'params' => ['currency' => 'USD'],
    ]);
    $pluginFormCrlf->onFormProcessed($evFormCrlf);
    assertTrue(
        $gravFormCrlf->redirected === null && $evFormCrlf->isPropagationStopped(),
        'onFormProcessed rejects leading/trailing CR/LF/NUL in payment_url'
    );

    [$btnCrlf, $gravBtnCrlf, $twigBtnCrlf] = $makeCheckoutRunner([], fn () => [
        'status' => 201,
        'body' => json_encode(['invoice_id' => 'inv_crlf', 'payment_url' => $crlfPaymentUrl], JSON_THROW_ON_ERROR),
    ]);
    $btnCrlf->renderPayButton('12.00', 'Pay', ['currency' => 'USD', 'order_id' => 'ORD-CRLF']);
    $_POST = [
        'paymos-nonce' => Utils::$expectedNonce,
        'amount' => $twigBtnCrlf->lastVars['amount'],
        'currency' => $twigBtnCrlf->lastVars['currency'],
        'order_id' => $twigBtnCrlf->lastVars['order_id'],
        'paymos_sig' => $twigBtnCrlf->lastVars['paymos_sig'],
    ];
    $btnCrlf->onPagesInitialized();
    assertTrue(
        $gravBtnCrlf->redirected === null,
        'handleCheckoutRequest blocks redirect on leading/trailing CR/LF/NUL in payment_url'
    );
    assertProblemResponse(
        $btnCrlf->jsonResponse,
        502,
        'invalid_payment_url',
        'Bad Gateway',
        'handleCheckoutRequest rejects leading/trailing CR/LF/NUL in payment_url with RFC 9457 HTTP 502'
    );
}

// 10c. Invalid UTF-8 fails closed in CheckoutSigner::verify() and handleCheckoutRequest() (HTTP 403, never 500)
$invalidUtf8 = "\xC3\x28";
assertTrue(
    !CheckoutSigner::verify(
        ['amount' => '49.00', 'currency' => 'USD', 'order_id' => $invalidUtf8, 'network' => '', 'description' => ''],
        str_repeat('a', 64),
        'sk_test_grav_secret'
    ),
    'CheckoutSigner::verify catches JsonException on invalid UTF-8 and returns false'
);
$utf8Calls = 0;
[$uPlugin, $uGrav] = $makeCheckoutRunner([], function () use (&$utf8Calls): array {
    $utf8Calls++;
    return ['status' => 201, 'body' => '{"invoice_id":"inv_u","payment_url":"https://pay.paymos.io/i/inv_u"}'];
});
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [
    'paymos-nonce' => Utils::$expectedNonce,
    'amount' => '49.00',
    'currency' => 'USD',
    'order_id' => $invalidUtf8,
    'paymos_sig' => str_repeat('a', 64),
];
$uPlugin->onPagesInitialized();
assertTrue(
    $utf8Calls === 0 && $uGrav->redirected === null,
    'handleCheckoutRequest stops before API call on invalid UTF-8 POST input'
);
assertProblemResponse(
    $uPlugin->jsonResponse,
    403,
    'invalid_checkout_signature',
    'Forbidden',
    'handleCheckoutRequest fails closed with RFC 9457 HTTP 403 on invalid UTF-8 POST input'
);

// 10d. Array POST params in handleCheckoutRequest() and array form fields in onFormProcessed()
$arrPostCalls = 0;
[$apPlugin, $apGrav] = $makeCheckoutRunner([], function () use (&$arrPostCalls): array {
    $arrPostCalls++;
    return ['status' => 201, 'body' => '{"invoice_id":"inv_a","payment_url":"https://pay.paymos.io/i/inv_a"}'];
});
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [
    'paymos-nonce' => Utils::$expectedNonce,
    'amount' => ['0.01'],
    'currency' => 'USD',
    'paymos_sig' => ['x'],
];
$apPlugin->onPagesInitialized();
assertTrue(
    $arrPostCalls === 0 && $apGrav->redirected === null,
    'handleCheckoutRequest stops before API call on array POST params'
);
assertProblemResponse(
    $apPlugin->jsonResponse,
    403,
    'invalid_checkout_signature',
    'Forbidden',
    'handleCheckoutRequest safely rejects array POST params with RFC 9457 HTTP 403'
);

$arrFormCalls = 0;
$gravArrForm = new FakeGrav(['log' => new FakeLog(), 'twig' => new FakeTwig(), 'uri' => new FakeUri('/')]);
$pluginArrForm = new TestablePaymosPlugin($gravArrForm, new FakeConfig($baseConfig), function () use (&$arrFormCalls): array {
    $arrFormCalls++;
    return ['status' => 201, 'body' => '{"invoice_id":"inv_af","payment_url":"https://pay.paymos.io/i/inv_af"}'];
});
$evArrForm = new Event([
    'action' => 'paymos_checkout',
    'form' => new Grav20FormMock([
        'amount' => ['0.01'],
        'description' => ['nested'],
        'order_id' => ['nested-ord'],
    ]),
    'params' => ['currency' => 'USD'],
]);
$pluginArrForm->onFormProcessed($evArrForm);
assertTrue(
    $arrFormCalls === 0
    && $gravArrForm->redirected === null
    && $evArrForm->isPropagationStopped(),
    'onFormProcessed guards array form fields cleanly without Array to string conversion'
);

// 10e. Twig '0' falsy HMAC fix: order_id='0' and description='0' are signed, preserved, and verify cleanly
$zeroCalls = 0;
$zeroBody = null;
[$zPlugin, $zGrav, $zTwig] = $makeCheckoutRunner([], function (string $m, string $u, array $h, ?string $b) use (&$zeroCalls, &$zeroBody): array {
    $zeroCalls++;
    $zeroBody = json_decode((string) $b, true);
    return ['status' => 201, 'body' => '{"invoice_id":"inv_zero","payment_url":"https://pay.paymos.io/i/inv_zero"}'];
});
$zPlugin->renderPayButton('10.00', 'Pay $10', ['currency' => 'USD', 'order_id' => '0', 'description' => '0']);
$_POST = [
    'paymos-nonce' => Utils::$expectedNonce,
    'amount' => $zTwig->lastVars['amount'],
    'currency' => $zTwig->lastVars['currency'],
    'order_id' => $zTwig->lastVars['order_id'],
    'description' => $zTwig->lastVars['description'],
    'paymos_sig' => $zTwig->lastVars['paymos_sig'],
];
$zPlugin->onPagesInitialized();
assertTrue(
    $zeroCalls === 1
    && $zGrav->redirected !== null
    && $zeroBody['external_order_id'] === '0'
    && ($zeroBody['products'][0]['title'] ?? null) === '0',
    'pay button with string "0" order_id and description signs and verifies cleanly'
);

// 10f. WebhookVerifier hardening: duplicate t=, negative tolerance, tolerance=0 stale rejection
$dupTHdr = 't=1700000000,t=1700000000,v1=8f62822925c2d12af1b822edcc1e9392ce064c20d003cbbc11f131485348005b';
assertTrue(!WebhookVerifier::verify($vecBody, $dupTHdr, 'whsec_test_secret', 300, 1700000000), 'WebhookVerifier rejects duplicate t= header');
$dupBadTHdr = 't=1700000000,t=notanumber,v1=8f62822925c2d12af1b822edcc1e9392ce064c20d003cbbc11f131485348005b';
assertTrue(!WebhookVerifier::verify($vecBody, $dupBadTHdr, 'whsec_test_secret', 300, 1700000000), 'WebhookVerifier rejects mixed duplicate/malformed t= header');
assertTrue(!WebhookVerifier::verify($vecBody, $vecHdr, 'whsec_test_secret', -1, 1700000000), 'WebhookVerifier rejects negative tolerance');
assertTrue(WebhookVerifier::verify($vecBody, $vecHdr, 'whsec_test_secret', 0, 1700000000), 'WebhookVerifier accepts exact timestamp when tolerance=0');
assertTrue(!WebhookVerifier::verify($vecBody, $vecHdr, 'whsec_test_secret', 0, 1700000001), 'WebhookVerifier rejects stale timestamp when tolerance=0');

// 10g. mb_strlen UTF-8 128-char boundary alignment on external_order_id
if (function_exists('mb_strlen')) {
    $utf8Order128 = str_repeat('é', 128);
    $utf8Order129 = str_repeat('é', 129);
    $res128 = $mockClient->createInvoice(['amount' => '10.00', 'currency' => 'USD', 'external_order_id' => $utf8Order128]);
    assertTrue($res128['invoice_id'] === 'inv_123', 'createInvoice accepts 128-character multibyte UTF-8 external_order_id');
    assertThrows(
        fn () => $mockClient->createInvoice(['amount' => '10.00', 'currency' => 'USD', 'external_order_id' => $utf8Order129]),
        'external_order_id',
        'createInvoice rejects 129-character multibyte UTF-8 external_order_id'
    );
}

// 10h. End-to-end handleWebhookRequest() via onPagesInitialized()
$makeWebhookRunner = function (string $webhookSecret, string $method, string $body, string $sigHeader): array {
    global $baseConfig;
    $grav = new FakeGrav([
        'twig' => new FakeTwig(),
        'log' => new FakeLog(),
        'uri' => new FakeUri('/paymos/webhook'),
    ]);
    $cfg = new FakeConfig(array_merge($baseConfig, ['plugins.paymos.webhook_secret' => $webhookSecret]));
    $plugin = new TestablePaymosPlugin($grav, $cfg, fn () => ['status' => 200, 'body' => '{}']);
    $plugin->rawRequestBody = $body;
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] = $sigHeader;
    $plugin->onPagesInitialized();
    return [$plugin, $grav];
};

$nowTs = time();
$liveWhBody = '{"event_id":"evt_e2e_1","event_type":"invoice.paid","version":1,"occurred_at":' . $nowTs . ',"data":{"invoice_id":"inv_e2e","order":{"external_id":"ORD-E2E","amount":"49.00","currency":"USD"}}}';
$liveWhSig = hash_hmac('sha256', $nowTs . '.' . $liveWhBody, 'whsec_e2e_secret');
$liveWhHeader = 't=' . $nowTs . ',v1=' . str_repeat('0', 64) . ',v1=' . $liveWhSig;

[$whGetPlugin, $whGetGrav] = $makeWebhookRunner('whsec_e2e_secret', 'GET', $liveWhBody, $liveWhHeader);
assertTrue($whGetGrav->events === [], 'handleWebhookRequest GET does not dispatch webhook events');
assertProblemResponse(
    $whGetPlugin->jsonResponse,
    405,
    'method_not_allowed',
    'Method Not Allowed',
    'handleWebhookRequest rejects non-POST with RFC 9457 HTTP 405 and Allow: POST',
    ['Allow' => 'POST']
);

[$whBadPlugin, $whBadGrav] = $makeWebhookRunner('whsec_e2e_secret', 'POST', $liveWhBody, 't=' . $nowTs . ',v1=' . str_repeat('0', 64));
assertTrue($whBadGrav->events === [], 'handleWebhookRequest invalid signature does not dispatch webhook events');
assertProblemResponse(
    $whBadPlugin->jsonResponse,
    401,
    'webhook_signature_invalid',
    'Unauthorized',
    'handleWebhookRequest rejects invalid signature with RFC 9457 HTTP 401 without exception leakage',
    [],
    ['Invalid Paymos webhook signature', 'whsec_e2e_secret']
);

[$whEmptySecPlugin, $whEmptySecGrav] = $makeWebhookRunner('', 'POST', $liveWhBody, $liveWhHeader);
assertTrue($whEmptySecGrav->events === [], 'handleWebhookRequest empty webhook_secret does not dispatch webhook events');
assertProblemResponse(
    $whEmptySecPlugin->jsonResponse,
    401,
    'webhook_signature_invalid',
    'Unauthorized',
    'handleWebhookRequest fails closed with RFC 9457 HTTP 401 when webhook_secret is empty',
    [],
    ['Invalid Paymos webhook signature', 'webhook_secret']
);

// Validly signed malformed JSON webhook body also fails closed without leaking exception message
$badJsonWhBody = '{not-valid-json';
$badJsonWhSig = hash_hmac('sha256', $nowTs . '.' . $badJsonWhBody, 'whsec_e2e_secret');
[$whBadJsonPlugin, $whBadJsonGrav] = $makeWebhookRunner('whsec_e2e_secret', 'POST', $badJsonWhBody, 't=' . $nowTs . ',v1=' . $badJsonWhSig);
assertTrue($whBadJsonGrav->events === [], 'handleWebhookRequest malformed JSON does not dispatch webhook events');
assertProblemResponse(
    $whBadJsonPlugin->jsonResponse,
    401,
    'webhook_signature_invalid',
    'Unauthorized',
    'handleWebhookRequest rejects malformed JSON payload with RFC 9457 HTTP 401 without leaking Json/RuntimeException message',
    [],
    ['Invalid Paymos webhook JSON payload', 'not-valid-json']
);

[$whOkPlugin, $whOkGrav] = $makeWebhookRunner('whsec_e2e_secret', 'POST', $liveWhBody, $liveWhHeader);
assertTrue(
    $whOkPlugin->jsonResponse !== null
    && $whOkPlugin->jsonResponse['status'] === 200
    && ($whOkPlugin->jsonResponse['headers']['Content-Type'] ?? '') === 'application/json; charset=utf-8'
    && ($whOkPlugin->jsonResponse['headers']['X-Content-Type-Options'] ?? '') === 'nosniff'
    && ($whOkPlugin->jsonResponse['headers']['Cache-Control'] ?? '') === 'no-store'
    && $whOkPlugin->jsonResponse['body'] === ['received' => true]
    && count($whOkGrav->events) === 1
    && $whOkGrav->events[0]['name'] === 'onPaymosWebhookVerified'
    && $whOkGrav->events[0]['event']['eventType'] === 'invoice.paid'
    && $whOkGrav->events[0]['event']['eventId'] === 'evt_e2e_1',
    'handleWebhookRequest verifies dual-v1 signature, dispatches onPaymosWebhookVerified, and returns HTTP 200 application/json'
);

// 10i. renderPayButton() handles invalid UTF-8 (returns '' instead of uncaught JsonException) and strips \r/\n line breaks
[$utf8BtnPlugin, $utf8BtnGrav, $utf8BtnTwig, $utf8BtnLog] = $makeCheckoutRunner([], fn () => ['status' => 201, 'body' => '{}']);
$utf8Rendered = $utf8BtnPlugin->renderPayButton('25.00', 'Pay', [
    'currency' => 'USD',
    'description' => "Broken\xC3\x28UTF8",
    'order_id' => 'ORD-UTF8',
]);
assertTrue(
    $utf8Rendered === '' && $utf8BtnTwig->lastTemplate === null && count($utf8BtnLog->messages) >= 1,
    'renderPayButton catches JsonException on invalid UTF-8 description, logs warning, and returns empty string'
);

$nlCalls = 0;
$nlBody = null;
[$nlPlugin, $nlGrav, $nlTwig] = $makeCheckoutRunner([], function (string $m, string $u, array $h, ?string $b) use (&$nlCalls, &$nlBody): array {
    $nlCalls++;
    $nlBody = json_decode((string) $b, true);
    return ['status' => 201, 'body' => '{"invoice_id":"inv_nl","payment_url":"https://pay.paymos.io/i/inv_nl"}'];
});
$nlPlugin->renderPayButton('35.00', 'Pay $35', [
    'currency' => 'USD',
    'description' => "Pro Plan\r\nMonthly\nBilling\rRenewal",
    'order_id' => "ORD-NL\n01",
]);
assertTrue(
    $nlTwig->lastTemplate !== null
    && $nlTwig->lastVars['description'] === 'Pro Plan Monthly Billing Renewal'
    && $nlTwig->lastVars['order_id'] === 'ORD-NL 01'
    && strpos($nlTwig->lastVars['description'], "\n") === false
    && strpos($nlTwig->lastVars['description'], "\r") === false,
    'renderPayButton normalizes CR/LF line breaks in description and order_id before signing'
);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [
    'paymos-nonce' => Utils::$expectedNonce,
    'amount' => $nlTwig->lastVars['amount'],
    'currency' => $nlTwig->lastVars['currency'],
    'order_id' => $nlTwig->lastVars['order_id'],
    'description' => $nlTwig->lastVars['description'],
    'paymos_sig' => $nlTwig->lastVars['paymos_sig'],
];
$nlPlugin->onPagesInitialized();
assertTrue(
    $nlCalls === 1
    && is_array($nlGrav->redirected)
    && ($nlGrav->redirected['url'] ?? null) === 'https://pay.paymos.io/i/inv_nl'
    && ($nlBody['products'][0]['title'] ?? null) === 'Pro Plan Monthly Billing Renewal'
    && ($nlBody['external_order_id'] ?? null) === 'ORD-NL 01',
    'line-break-normalized pay button verifies and creates Paymos invoice cleanly'
);

// 10j. Complete RFC 9457 ProblemDetails coverage on checkout endpoint + zero exception leakage + secret log redaction

// Checkout GET -> 405 Method Not Allowed with Allow: POST
[$coGetPlugin, $coGetGrav] = $makeCheckoutRunner([], fn () => ['status' => 201, 'body' => '{}']);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = [];
$coGetPlugin->onPagesInitialized();
assertTrue($coGetGrav->redirected === null, 'handleCheckoutRequest GET does not redirect');
assertProblemResponse(
    $coGetPlugin->jsonResponse,
    405,
    'method_not_allowed',
    'Method Not Allowed',
    'handleCheckoutRequest rejects non-POST with RFC 9457 HTTP 405 and Allow: POST',
    ['Allow' => 'POST']
);

// Checkout invalid CSRF nonce -> 403 Forbidden (invalid_security_token)
[$coNoncePlugin, $coNonceGrav] = $makeCheckoutRunner([], fn () => ['status' => 201, 'body' => '{}']);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['paymos-nonce' => 'bad-nonce'];
$coNoncePlugin->onPagesInitialized();
assertTrue($coNonceGrav->redirected === null, 'handleCheckoutRequest invalid nonce does not redirect');
assertProblemResponse(
    $coNoncePlugin->jsonResponse,
    403,
    'invalid_security_token',
    'Forbidden',
    'handleCheckoutRequest rejects invalid CSRF nonce with RFC 9457 HTTP 403 Problem Details'
);

// Checkout invalid amount (0.00 even when signed) -> 400 Bad Request (requested_amount_invalid)
$badAmtCalls = 0;
[$coAmtPlugin, $coAmtGrav, $coAmtTwig] = $makeCheckoutRunner([], function () use (&$badAmtCalls): array {
    $badAmtCalls++;
    return ['status' => 201, 'body' => '{}'];
});
$coAmtPlugin->renderPayButton('0.00', 'Pay', ['currency' => 'USD', 'order_id' => 'ORD-ZERO']);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [
    'paymos-nonce' => Utils::$expectedNonce,
    'amount' => $coAmtTwig->lastVars['amount'],
    'currency' => $coAmtTwig->lastVars['currency'],
    'order_id' => $coAmtTwig->lastVars['order_id'],
    'paymos_sig' => $coAmtTwig->lastVars['paymos_sig'],
];
$coAmtPlugin->onPagesInitialized();
assertTrue($badAmtCalls === 0 && $coAmtGrav->redirected === null, 'invalid amount (0.00) stops before API call');
assertProblemResponse(
    $coAmtPlugin->jsonResponse,
    400,
    'requested_amount_invalid',
    'Bad Request',
    'handleCheckoutRequest rejects invalid payment amount with RFC 9457 HTTP 400 Problem Details'
);

// Checkout unsupported crypto network (USDT + DOGE even when signed) -> 400 Bad Request (unsupported_network)
$badNetCalls = 0;
[$coNetPlugin, $coNetGrav, $coNetTwig] = $makeCheckoutRunner([], function () use (&$badNetCalls): array {
    $badNetCalls++;
    return ['status' => 201, 'body' => '{}'];
});
$coNetPlugin->renderPayButton('50.00', 'Pay', ['currency' => 'USDT', 'network' => 'DOGE', 'order_id' => 'ORD-BAD-NET']);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [
    'paymos-nonce' => Utils::$expectedNonce,
    'amount' => $coNetTwig->lastVars['amount'],
    'currency' => $coNetTwig->lastVars['currency'],
    'network' => $coNetTwig->lastVars['network'],
    'order_id' => $coNetTwig->lastVars['order_id'],
    'paymos_sig' => $coNetTwig->lastVars['paymos_sig'],
];
$coNetPlugin->onPagesInitialized();
assertTrue($badNetCalls === 0 && $coNetGrav->redirected === null, 'unsupported network (DOGE) stops before API call');
assertProblemResponse(
    $coNetPlugin->jsonResponse,
    400,
    'unsupported_network',
    'Bad Request',
    'handleCheckoutRequest rejects unsupported network with RFC 9457 HTTP 400 Problem Details',
    [],
    ['DOGE']
);

// Checkout upstream exception -> 400 invoice_creation_failed with ZERO exception leakage and redacted server log
$sensitiveExceptionMsg = 'Upstream failure at /srv/internal/paymos.php with sk_live_SUPERSECRET999 and whsec_HOOKSECRET888 and HMAC-SHA256 pk_live_KEY123:sigvalue==';
[$coErrPlugin, $coErrGrav, $coErrTwig, $coErrLog] = $makeCheckoutRunner([], function () use ($sensitiveExceptionMsg): array {
    throw new RuntimeException($sensitiveExceptionMsg);
});
$coErrPlugin->renderPayButton('49.00', 'Pay', ['currency' => 'USD', 'order_id' => 'ORD-ERR']);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [
    'paymos-nonce' => Utils::$expectedNonce,
    'amount' => $coErrTwig->lastVars['amount'],
    'currency' => $coErrTwig->lastVars['currency'],
    'order_id' => $coErrTwig->lastVars['order_id'],
    'paymos_sig' => $coErrTwig->lastVars['paymos_sig'],
];
$coErrPlugin->onPagesInitialized();
assertTrue($coErrGrav->redirected === null, 'handleCheckoutRequest exception does not redirect');
assertProblemResponse(
    $coErrPlugin->jsonResponse,
    400,
    'invoice_creation_failed',
    'Bad Request',
    'handleCheckoutRequest exception returns static RFC 9457 HTTP 400 without leaking exception message or secrets',
    [],
    ['/srv/internal/paymos.php', 'sk_live_SUPERSECRET999', 'whsec_HOOKSECRET888', 'pk_live_KEY123', 'Upstream failure']
);
$errLogJoined = implode("\n", $coErrLog->messages);
assertTrue(
    count($coErrLog->messages) === 1
    && !strContains($errLogJoined, 'sk_live_SUPERSECRET999')
    && !strContains($errLogJoined, 'whsec_HOOKSECRET888')
    && !strContains($errLogJoined, 'pk_live_KEY123:sigvalue==')
    && strContains($errLogJoined, '[REDACTED_KEY]')
    && strContains($errLogJoined, '[REDACTED_SECRET]')
    && strContains($errLogJoined, 'HMAC-SHA256 [REDACTED]'),
    'handleCheckoutRequest redacts keys, webhook secrets, and HMAC tokens before writing server logs'
);

// Unit test for PaymosPlugin::redactSecrets()
$redactedSample = PaymosPlugin::redactSecrets(
    'keys pk_test_AAA111 sk_live_BBB222 rk_live_CCC333 whsec_DDD444 api_secret=mysecretvalue HMAC-SHA256 pk_live_x:abc=='
);
assertTrue(
    !strContains($redactedSample, 'pk_test_AAA111')
    && !strContains($redactedSample, 'sk_live_BBB222')
    && !strContains($redactedSample, 'rk_live_CCC333')
    && !strContains($redactedSample, 'whsec_DDD444')
    && !strContains($redactedSample, 'mysecretvalue')
    && !strContains($redactedSample, 'pk_live_x:abc=='),
    'PaymosPlugin::redactSecrets scrubs all Paymos key prefixes, webhook secrets, and HMAC tokens'
);

// ---------------------------------------------------------------------------
// 11. Verify blueprints.yaml, CHANGELOG.md, .gitattributes & Twig template
// ---------------------------------------------------------------------------
$bp = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../blueprints.yaml'));
assertTrue(
    strContains($bp, 'slug: paymos')
    && strContains($bp, 'version: 1.0.5')
    && strContains($bp, "grav: ['1.7', '2.0']")
    && strContains($bp, "{ name: php, version: '>=7.4.0' }"),
    'blueprints.yaml declares version 1.0.5, Grav 1.7/2.0, and PHP >=7.4.0'
);

$tpl = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../templates/partials/paymos-button.html.twig'));
assertTrue(
    strContains($tpl, "nonce_field('paymos-checkout'")
    && strContains($tpl, 'name="paymos_sig"')
    && strContains($tpl, "{% if network != '' %}")
    && strContains($tpl, "{% if description != '' %}")
    && strContains($tpl, "{% if order_id != '' %}")
    && strContains($tpl, "|e('html_attr')"),
    'Twig template uses CSRF nonce, paymos_sig HMAC input, strict != \'\' checks for "0" values, and html_attr escaping'
);

$cl = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../CHANGELOG.md'));
assertTrue(
    strContains($cl, "# v1.0.5\n## 12/09/2026")
    && strContains($cl, "# v1.0.4\n## 12/09/2026")
    && strContains($cl, "# v1.0.3\n## 12/09/2026")
    && strContains($cl, "# v1.0.2\n## 12/08/2026")
    && strContains($cl, "# v1.0.1\n## 12/07/2026")
    && strContains($cl, "# v1.0.0\n## 12/06/2026")
    && strContains($cl, '[](#bugfix)')
    && strContains($cl, '[](#improved)')
    && strContains($cl, '[](#new)'),
    'CHANGELOG.md follows official Grav format for v1.0.5 through v1.0.0'
);

$ga = (string) file_get_contents(__DIR__ . '/../.gitattributes');
assertTrue(
    strContains($ga, '/tests export-ignore')
    && strContains($ga, '/.github export-ignore')
    && strContains($ga, '/.gitattributes export-ignore')
    && strContains($ga, '/.gitignore export-ignore'),
    '.gitattributes excludes tests, workflows, and git metadata from GPM archives'
);

echo "\nSUMMARY: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
