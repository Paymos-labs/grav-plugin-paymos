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
                $this->grav['log']->warning('Paymos pay button could not be signed due to invalid UTF-8 input: ' . $e->getMessage());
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
            if (!PaymosClient::isValidHttpsUrl($checkoutUrl)) {
                throw new \RuntimeException('Paymos did not return a valid HTTPS payment_url.');
            }

            $this->grav->redirect($checkoutUrl, 303);
        } catch (\Throwable $e) {
            $this->grav['log']->error('Paymos checkout form error: ' . $e->getMessage());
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
            $this->sendJson(405, ['error' => 'Method not allowed']);
            return;
        }

        $nonce = isset($_POST['paymos-nonce']) && is_string($_POST['paymos-nonce']) ? $_POST['paymos-nonce'] : '';
        if (!Utils::verifyNonce($nonce, 'paymos-checkout')) {
            $this->sendJson(403, ['error' => 'Invalid security token']);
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
            $this->sendJson(403, ['error' => 'Invalid checkout signature']);
            return;
        }

        $amount = trim($postedAmount);
        if (!PaymosClient::isValidAmount($amount)) {
            $this->sendJson(400, ['error' => 'Invalid payment amount']);
            return;
        }

        $currency = strtoupper(trim($postedCurrency));
        if (!PaymosClient::isSupportedCurrency($currency)) {
            $this->sendJson(400, ['error' => 'Unsupported currency']);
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
                $this->sendJson(400, ['error' => 'Unsupported network']);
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
            if (!PaymosClient::isValidHttpsUrl($checkoutUrl)) {
                $this->sendJson(502, ['error' => 'Invalid payment URL received']);
                return;
            }

            $this->grav->redirect($checkoutUrl, 303);
        } catch (\Throwable $e) {
            $this->grav['log']->error('Paymos checkout error: ' . $e->getMessage());
            $this->sendJson(400, ['error' => 'Could not create Paymos invoice']);
        }
    }

    private function handleWebhookRequest(): void
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            $this->sendJson(405, ['error' => 'Method not allowed']);
            return;
        }

        $secret = (string) $this->config->get('plugins.paymos.webhook_secret', '');
        $rawBody = $this->readRequestBody();
        $signature = isset($_SERVER['HTTP_X_WEBHOOK_SIGNATURE']) && is_string($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'])
            ? $_SERVER['HTTP_X_WEBHOOK_SIGNATURE']
            : '';

        try {
            $payload = WebhookVerifier::constructEvent($rawBody, $signature, $secret);
        } catch (\Throwable $e) {
            $this->grav['log']->warning('Paymos webhook rejected: ' . $e->getMessage());
            $this->sendJson(401, ['error' => 'Invalid webhook signature']);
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
     * @param array<string, mixed> $body
     */
    protected function sendJson(int $status, array $body): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
        exit;
    }
}
