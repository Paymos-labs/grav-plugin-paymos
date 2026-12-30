<?php

declare(strict_types=1);

namespace Grav\Plugin;

use Grav\Common\Plugin;
use Grav\Common\Utils;
use Grav\Plugin\Paymos\CheckoutSigner;
use Grav\Plugin\Paymos\PaymosClient;
use Grav\Plugin\Paymos\WebhookVerifier;
use RocketTheme\Toolbox\Event\Event;
use Twig\TwigFunction;

require_once __DIR__ . '/classes/PaymosClient.php';
require_once __DIR__ . '/classes/WebhookVerifier.php';
require_once __DIR__ . '/classes/CheckoutSigner.php';

/**
 * Paymos Crypto Payments plugin for Grav 1.7 and 2.0.
 */
class PaymosPlugin extends Plugin
{
    public const PROBLEM_CONTENT_TYPE = 'application/problem+json; charset=utf-8';
    public const PROBLEM_TYPE_PREFIX = 'https://paymos.io/docs/errors/codes#';

    public static function getSubscribedEvents(): array
    {
        return [
            'onPluginsInitialized' => ['onPluginsInitialized', 0],
        ];
    }

    public function onPluginsInitialized(): void
    {
        if ($this->isAdmin()) {
            return;
        }

        $this->enable([
            'onTwigTemplatePaths' => ['onTwigTemplatePaths', 0],
            'onTwigExtensions' => ['onTwigExtensions', 0],
            'onPagesInitialized' => ['onPagesInitialized', 0],
            'onFormProcessed' => ['onFormProcessed', 0],
        ]);
    }

    public function onTwigTemplatePaths(): void
    {
        $this->grav['twig']->twig_paths[] = __DIR__ . '/templates';
    }

    public function onTwigExtensions(): void
    {
        $twig = $this->grav['twig']->twig();
        $twig->addFunction(new TwigFunction(
            'paymos_button',
            [$this, 'renderPayButton'],
            ['is_safe' => ['html']]
        ));
    }

    /**
     * Render a CSRF-protected and HMAC-SHA256 signed Paymos payment button form.
     *
     * @param array<string, mixed> $options
     */
    public function renderPayButton(
        string $amount,
        string $label = 'Pay with Paymos',
        array $options = []
    ): string {
        $cleanAmount = self::stripLineBreaks(trim($amount));
        $currency = strtoupper(self::stripLineBreaks(trim((string) ($options['currency'] ?? $this->config->get('plugins.paymos.default_currency', 'USD')))));
        $network = strtoupper(self::stripLineBreaks(trim((string) ($options['network'] ?? ''))));
        if (!PaymosClient::isCryptoCurrency($currency)) {
            $network = '';
        }
        $rawDescription = self::stripLineBreaks(trim((string) ($options['description'] ?? '')));
        $rawOrderId = self::stripLineBreaks(trim((string) ($options['order_id'] ?? '')));

        foreach ([$cleanAmount, $currency, $network, $rawDescription, $rawOrderId] as $signedInput) {
            if ($signedInput !== '' && preg_match('//u', $signedInput) !== 1) {
                $this->grav['log']->warning('Paymos pay button omitted due to invalid UTF-8 input.');
                return '';
            }
        }

        $description = self::truncateUtf8($rawDescription, 200);
        $orderId = self::truncateUtf8($rawOrderId, 128);
        $checkoutRoute = $this->normalizeRoute((string) $this->config->get('plugins.paymos.checkout_route', '/paymos/checkout'));

        $apiSecret = trim((string) $this->config->get('plugins.paymos.api_secret', ''));
        $signature = '';
        if ($apiSecret !== '') {
            try {
                $signature = CheckoutSigner::sign([
                    'amount' => $cleanAmount,
                    'currency' => $currency,
                    'order_id' => $orderId,
                    'network' => $network,
                    'description' => $description,
                ], $apiSecret);
            } catch (\JsonException $e) {
                $this->logWarning('Paymos pay button could not be signed due to invalid UTF-8 input: ', $e);
                return '';
            }
        } else {
            $this->grav['log']->warning('Paymos pay button rendered without api_secret configured; checkout submissions will fail closed.');
        }

        return $this->grav['twig']->processTemplate('partials/paymos-button.html.twig', [
            'checkout_route' => $checkoutRoute,
            'amount' => $cleanAmount,
            'currency' => $currency,
            'network' => $network,
            'label' => $label,
            'description' => $description,
            'order_id' => $orderId,
            'paymos_sig' => $signature,
            'css_class' => (string) ($options['class'] ?? 'paymos-pay-btn'),
        ]);
    }

    public function onPagesInitialized(): void
    {
        $uri = $this->grav['uri'];
        $route = $this->normalizeRoute((string) $uri->path());
        $webhookRoute = $this->normalizeRoute((string) $this->config->get('plugins.paymos.webhook_route', '/paymos/webhook'));
        $checkoutRoute = $this->normalizeRoute((string) $this->config->get('plugins.paymos.checkout_route', '/paymos/checkout'));

        if ($route === $webhookRoute) {
            $this->handleWebhookRequest();
            return;
        }

        if ($route === $checkoutRoute) {
            $this->handleCheckoutRequest();
        }
    }

    /**
     * Extract submitted values from a Grav Form object across both Grav 1.7
     * (Data object with toArray()) and Grav 2.0 (plain array).
     *
     * @param mixed $form
     * @return array<string, mixed>
     */
    public static function extractFormData($form): array
    {
        if (!is_object($form) || !method_exists($form, 'value')) {
            return [];
        }

        $values = $form->value();
        if (is_array($values)) {
            return $values;
        }
        if (is_object($values) && method_exists($values, 'toArray')) {
            $converted = $values->toArray();
            return is_array($converted) ? $converted : [];
        }

        return [];
    }

    /**
     * Handle Grav Form `paymos_checkout` process action.
     */
    public function onFormProcessed(Event $event): void
    {
        $action = (string) ($event['action'] ?? '');
        if ($action !== 'paymos_checkout') {
            return;
        }

        $form = $event['form'];
        $params = is_array($event['params'] ?? null) ? $event['params'] : [];
        $data = self::extractFormData($form);

        $amountField = self::scalarToString($params['amount_field'] ?? 'amount');
        if ($amountField === '') {
            $amountField = 'amount';
        }
        $amount = trim(self::scalarToString($params['amount'] ?? ($data[$amountField] ?? '')));
        $currency = strtoupper(trim(self::scalarToString($params['currency'] ?? $this->config->get('plugins.paymos.default_currency', 'USD'))));
        $network = strtoupper(trim(self::scalarToString($params['network'] ?? '')));
        $description = self::truncateUtf8(trim(self::scalarToString($params['description'] ?? ($data['description'] ?? ''))), 200);
        $rawOrderId = trim(self::scalarToString($params['order_id'] ?? ($data['order_id'] ?? '')));
        $orderId = $rawOrderId !== '' ? self::truncateUtf8($rawOrderId, 128) : ('grav-' . bin2hex(random_bytes(8)));
        $emailField = self::scalarToString($params['email_field'] ?? 'email');
        if ($emailField === '') {
            $emailField = 'email';
        }
        $clientId = isset($data[$emailField]) && is_string($data[$emailField]) ? trim($data[$emailField]) : '';

        $invoiceParams = [
            'amount' => $amount,
            'currency' => $currency,
            'external_order_id' => $orderId,
        ];
        if (PaymosClient::isCryptoCurrency($currency) && $network !== '') {
            $invoiceParams['network'] = $network;
        }
        if ($clientId !== '') {
            $invoiceParams['client_id'] = $clientId;
        }
        if ($description !== '') {
            $invoiceParams['products'] = [[
                'title' => $description,
                'quantity' => 1,
                'unit_amount' => $amount,
            ]];
        }

        try {
            $invoice = $this->buildClient()->createInvoice($invoiceParams);
            $checkoutUrl = (string) ($invoice['payment_url'] ?? $invoice['paymentUrl'] ?? '');
            if (!PaymosClient::isAllowedPaymentUrl($checkoutUrl)) {
                throw new \RuntimeException('Paymos did not return an allowlisted HTTPS payment_url.');
            }

            $this->grav->redirect($checkoutUrl, 303);
        } catch (\Throwable $e) {
            $this->logError('Paymos checkout form error: ', $e);
            $this->grav->fireEvent('onFormValidationError', new Event([
                'form' => $form,
                'message' => 'Unable to start Paymos checkout. Please try again later.',
            ]));
            $event->stopPropagation();
        }
    }

    private function handleCheckoutRequest(): void
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            $this->sendProblem(405, 'method_not_allowed', 'Only POST requests are allowed.', ['Allow' => 'POST']);
            return;
        }

        $nonce = isset($_POST['paymos-nonce']) && is_string($_POST['paymos-nonce']) ? $_POST['paymos-nonce'] : '';
        if (!Utils::verifyNonce($nonce, 'paymos-checkout')) {
            $this->sendProblem(403, 'invalid_security_token', 'Invalid security token.');
            return;
        }

        $postedAmount = isset($_POST['amount']) && is_string($_POST['amount']) ? $_POST['amount'] : '';
        $postedCurrency = isset($_POST['currency']) && is_string($_POST['currency']) ? $_POST['currency'] : '';
        $postedNetwork = isset($_POST['network']) && is_string($_POST['network']) ? $_POST['network'] : '';
        $postedDescription = isset($_POST['description']) && is_string($_POST['description']) ? $_POST['description'] : '';
        $postedOrderId = isset($_POST['order_id']) && is_string($_POST['order_id']) ? $_POST['order_id'] : '';
        $postedSignature = isset($_POST['paymos_sig']) && is_string($_POST['paymos_sig']) ? $_POST['paymos_sig'] : '';

        $apiSecret = trim((string) $this->config->get('plugins.paymos.api_secret', ''));
        $signedFields = [
            'amount' => $postedAmount,
            'currency' => $postedCurrency,
            'order_id' => $postedOrderId,
            'network' => $postedNetwork,
            'description' => $postedDescription,
        ];

        if ($apiSecret === '' || !CheckoutSigner::verify($signedFields, $postedSignature, $apiSecret)) {
            $this->grav['log']->warning('Paymos checkout rejected: missing or invalid HMAC signature.');
            $this->sendProblem(403, 'invalid_checkout_signature', 'Invalid checkout signature.');
            return;
        }

        $amount = trim($postedAmount);
        if (!PaymosClient::isValidAmount($amount)) {
            $this->sendProblem(400, 'requested_amount_invalid', 'Invalid payment amount.');
            return;
        }

        $currency = strtoupper(trim($postedCurrency));
        if (!PaymosClient::isSupportedCurrency($currency)) {
            $this->sendProblem(400, 'unsupported_currency', 'Unsupported currency.');
            return;
        }

        $description = self::truncateUtf8(trim($postedDescription), 200);
        $rawOrderId = trim($postedOrderId);
        $orderId = $rawOrderId !== '' ? self::truncateUtf8($rawOrderId, 128) : ('grav-' . bin2hex(random_bytes(8)));

        $invoiceParams = [
            'amount' => $amount,
            'currency' => $currency,
            'external_order_id' => $orderId,
        ];

        // Omit network for fiat invoices; allow validated network only for supported crypto assets.
        if (PaymosClient::isCryptoCurrency($currency) && trim($postedNetwork) !== '') {
            $cleanNetwork = strtoupper(trim($postedNetwork));
            if (!in_array($cleanNetwork, PaymosClient::SUPPORTED_NETWORKS, true)) {
                $this->sendProblem(400, 'unsupported_network', 'Unsupported network.');
                return;
            }
            $invoiceParams['network'] = $cleanNetwork;
        }

        if ($description !== '') {
            $invoiceParams['products'] = [[
                'title' => $description,
                'quantity' => 1,
                'unit_amount' => $amount,
            ]];
        }

        try {
            $invoice = $this->buildClient()->createInvoice($invoiceParams);
            $checkoutUrl = (string) ($invoice['payment_url'] ?? $invoice['paymentUrl'] ?? '');
            if (!PaymosClient::isAllowedPaymentUrl($checkoutUrl)) {
                $this->sendProblem(502, 'invalid_payment_url', 'Invalid payment URL received from Paymos.');
                return;
            }

            $this->grav->redirect($checkoutUrl, 303);
        } catch (\Throwable $e) {
            $this->logError('Paymos checkout error: ', $e);
            $this->sendProblem(400, 'invoice_creation_failed', 'Could not create Paymos invoice.');
        }
    }

    private function handleWebhookRequest(): void
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            $this->sendProblem(405, 'method_not_allowed', 'Only POST requests are allowed.', ['Allow' => 'POST']);
            return;
        }

        $apiKey = (string) $this->config->get('plugins.paymos.api_key', '');
        $secret = (string) $this->config->get('plugins.paymos.webhook_secret', '');
        $rawBody = $this->readRequestBody();
        $signature = isset($_SERVER['HTTP_X_WEBHOOK_SIGNATURE']) && is_string($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'])
            ? $_SERVER['HTTP_X_WEBHOOK_SIGNATURE']
            : '';

        try {
            $payload = WebhookVerifier::constructEvent(
                $rawBody,
                $signature,
                $secret,
                WebhookVerifier::DEFAULT_TOLERANCE_SECONDS,
                null,
                $apiKey,
                true
            );
        } catch (\Throwable $e) {
            $this->logWarning('Paymos webhook rejected: ', $e);
            if ($e->getCode() === WebhookVerifier::CODE_ENVIRONMENT_MISMATCH) {
                $this->sendProblem(
                    403,
                    'environment_mismatch',
                    'Webhook environment does not match configured Paymos credentials.'
                );
                return;
            }
            $this->sendProblem(401, 'webhook_signature_invalid', 'Invalid webhook signature.');
            return;
        }

        $this->grav->fireEvent('onPaymosWebhookVerified', new Event([
            'payload' => $payload,
            'eventType' => (string) ($payload['event_type'] ?? $payload['eventType'] ?? ''),
            'eventId' => (string) ($payload['event_id'] ?? $payload['eventId'] ?? ''),
        ]));

        $this->sendJson(200, ['received' => true]);
    }

    protected function buildClient(): PaymosClient
    {
        return new PaymosClient(
            (string) $this->config->get('plugins.paymos.api_key', ''),
            (string) $this->config->get('plugins.paymos.api_secret', ''),
            (string) $this->config->get('plugins.paymos.project_id', ''),
            (int) $this->config->get('plugins.paymos.timeout_seconds', 15)
        );
    }

    protected function readRequestBody(): string
    {
        return (string) file_get_contents('php://input');
    }

    /**
     * Convert a scalar value (string, int, float) to string; returns empty string for non-scalars.
     *
     * @param mixed $value
     */
    private static function scalarToString($value): string
    {
        return (is_string($value) || is_int($value) || is_float($value)) ? (string) $value : '';
    }

    private static function stripLineBreaks(string $value): string
    {
        $cleaned = preg_replace('/[\r\n]+/', ' ', $value);
        return trim(is_string($cleaned) ? $cleaned : $value);
    }

    private static function truncateUtf8(string $value, int $maxLength): string
    {
        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength, 'UTF-8') : substr($value, 0, $maxLength);
    }

    private function normalizeRoute(string $route): string
    {
        $trimmed = '/' . ltrim(trim($route), '/');
        return $trimmed === '/' ? '/' : rtrim($trimmed, '/');
    }

    /**
     * Redact API keys, webhook secrets, and HMAC tokens before writing server logs.
     */
    public static function redactSecrets(string $message): string
    {
        $redacted = preg_replace('/\b(?:pk|sk|rk)_(?:live|test)_[A-Za-z0-9_-]+/', '[REDACTED_KEY]', $message);
        $message = is_string($redacted) ? $redacted : $message;

        $redacted = preg_replace('/\bwhsec_[A-Za-z0-9_-]+/', '[REDACTED_SECRET]', $message);
        $message = is_string($redacted) ? $redacted : $message;

        $redacted = preg_replace('/\bHMAC-SHA256\s+\S+/i', 'HMAC-SHA256 [REDACTED]', $message);
        $message = is_string($redacted) ? $redacted : $message;

        $redacted = preg_replace(
            '/\b(api[_-]?secret|webhook[_-]?secret|x-webhook-signature|secret|token|password)\s*([:=])\s*([^\s,;}"\']+)/i',
            '$1$2[REDACTED]',
            $message
        );

        return is_string($redacted) ? $redacted : $message;
    }

    private function logError(string $prefix, \Throwable $e): void
    {
        $logger = $this->grav['log'];
        $logger->error($prefix . self::redactSecrets($e->getMessage()));
    }

    private function logWarning(string $prefix, \Throwable $e): void
    {
        $logger = $this->grav['log'];
        $logger->warning($prefix . self::redactSecrets($e->getMessage()));
    }

    private static function httpStatusTitle(int $status): string
    {
        switch ($status) {
            case 400:
                return 'Bad Request';
            case 401:
                return 'Unauthorized';
            case 403:
                return 'Forbidden';
            case 404:
                return 'Not Found';
            case 405:
                return 'Method Not Allowed';
            case 409:
                return 'Conflict';
            case 413:
                return 'Payload Too Large';
            case 415:
                return 'Unsupported Media Type';
            case 422:
                return 'Unprocessable Content';
            case 429:
                return 'Too Many Requests';
            case 500:
                return 'Internal Server Error';
            case 502:
                return 'Bad Gateway';
            case 503:
                return 'Service Unavailable';
            case 504:
                return 'Gateway Timeout';
            default:
                return $status >= 500 ? 'Internal Server Error' : 'Bad Request';
        }
    }

    /**
     * Send a canonical Paymos RFC 9457 Problem Details HTTP error response.
     *
     * Every $detail string passed to this helper MUST be a static, caller-safe
     * description; raw exception messages, stack traces, and configuration state
     * are never echoed over HTTP.
     *
     * @param array<string, string> $extraHeaders
     */
    protected function sendProblem(int $status, string $code, string $detail, array $extraHeaders = []): void
    {
        $headers = [
            'Content-Type' => self::PROBLEM_CONTENT_TYPE,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ];

        foreach ($extraHeaders as $name => $value) {
            $cleanName = trim((string) $name);
            $cleanValue = trim((string) $value);
            if ($cleanName === '' || preg_match('/[\r\n\0]/', $cleanName) === 1 || preg_match('/[\r\n\0]/', $cleanValue) === 1) {
                continue;
            }
            if (strtolower($cleanName) === 'content-type') {
                continue;
            }
            $headers[$cleanName] = $cleanValue;
        }

        $this->emitJsonResponse($status, $headers, [
            'type' => self::PROBLEM_TYPE_PREFIX . $code,
            'title' => self::httpStatusTitle($status),
            'status' => $status,
            'detail' => $detail,
            'code' => $code,
        ]);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $extraHeaders
     */
    protected function sendJson(int $status, array $body, array $extraHeaders = []): void
    {
        $headers = [
            'Content-Type' => 'application/json; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ];

        foreach ($extraHeaders as $name => $value) {
            $cleanName = trim((string) $name);
            $cleanValue = trim((string) $value);
            if ($cleanName === '' || preg_match('/[\r\n\0]/', $cleanName) === 1 || preg_match('/[\r\n\0]/', $cleanValue) === 1) {
                continue;
            }
            $headers[$cleanName] = $cleanValue;
        }

        $this->emitJsonResponse($status, $headers, $body);
    }

    /**
     * Emit an HTTP JSON response with status code and headers.
     * Extracted for deterministic unit testing without terminating the PHP process.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $body
     */
    protected function emitJsonResponse(int $status, array $headers, array $body): void
    {
        http_response_code($status);
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
        echo (string) json_encode($body, JSON_UNESCAPED_SLASHES);
        exit;
    }
}
