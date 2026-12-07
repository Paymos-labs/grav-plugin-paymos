<?php

declare(strict_types=1);

namespace Grav\Plugin;

use Grav\Common\Plugin;
use Grav\Common\Utils;
use Grav\Plugin\Paymos\PaymosClient;
use Grav\Plugin\Paymos\WebhookVerifier;
use RocketTheme\Toolbox\Event\Event;
use Twig\TwigFunction;

require_once __DIR__ . '/classes/PaymosClient.php';
require_once __DIR__ . '/classes/WebhookVerifier.php';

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
     * Render a CSRF-protected Paymos payment button form for a fixed amount.
     *
     * @param array<string, mixed> $options
     */
    public function renderPayButton(
        string $amount,
        string $label = 'Pay with Paymos',
        array $options = []
    ): string {
        $currency = strtoupper(trim((string) ($options['currency'] ?? $this->config->get('plugins.paymos.default_currency', 'USD'))));
        $checkoutRoute = $this->normalizeRoute((string) $this->config->get('plugins.paymos.checkout_route', '/paymos/checkout'));

        return $this->grav['twig']->processTemplate('partials/paymos-button.html.twig', [
            'checkout_route' => $checkoutRoute,
            'amount' => $amount,
            'currency' => $currency,
            'label' => $label,
            'description' => (string) ($options['description'] ?? ''),
            'order_id' => (string) ($options['order_id'] ?? ''),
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
        $data = $form->value()->toArray();

        $amountField = (string) ($params['amount_field'] ?? 'amount');
        $amount = (string) ($params['amount'] ?? ($data[$amountField] ?? ''));
        $currency = (string) ($params['currency'] ?? $this->config->get('plugins.paymos.default_currency', 'USD'));
        $description = trim((string) ($params['description'] ?? ($data['description'] ?? '')));
        $orderId = (string) ($params['order_id'] ?? ($data['order_id'] ?? ('grav-' . bin2hex(random_bytes(8)))));
        $emailField = (string) ($params['email_field'] ?? 'email');
        $clientId = isset($data[$emailField]) && is_string($data[$emailField]) ? trim($data[$emailField]) : '';

        $invoiceParams = [
            'amount' => $amount,
            'currency' => $currency,
            'external_order_id' => $orderId,
        ];
        if ($clientId !== '') {
            $invoiceParams['client_id'] = $clientId;
        }
        if ($description !== '') {
            $invoiceParams['products'] = [[
                'title' => function_exists('mb_substr') ? mb_substr($description, 0, 200) : substr($description, 0, 200),
                'quantity' => 1,
                'unit_amount' => $amount,
            ]];
        }

        try {
            $invoice = $this->buildClient()->createInvoice($invoiceParams);
            $checkoutUrl = (string) ($invoice['payment_url'] ?? $invoice['paymentUrl'] ?? '');
            if (!PaymosClient::isValidHttpUrl($checkoutUrl)) {
                throw new \RuntimeException('Paymos did not return a valid payment_url.');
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

        $nonce = (string) ($_POST['paymos-nonce'] ?? '');
        if (!Utils::verifyNonce($nonce, 'paymos-checkout')) {
            $this->sendJson(403, ['error' => 'Invalid security token']);
            return;
        }

        $amount = trim((string) ($_POST['amount'] ?? ''));
        $currency = strtoupper(trim((string) ($_POST['currency'] ?? $this->config->get('plugins.paymos.default_currency', 'USD'))));
        $rawDesc = trim((string) ($_POST['description'] ?? ''));
        $description = function_exists('mb_substr') ? mb_substr($rawDesc, 0, 200) : substr($rawDesc, 0, 200);
        $rawOrderId = trim((string) ($_POST['order_id'] ?? ('grav-' . bin2hex(random_bytes(8)))));
        $orderId = function_exists('mb_substr') ? mb_substr($rawOrderId, 0, 128) : substr($rawOrderId, 0, 128);

        $invoiceParams = [
            'amount' => $amount,
            'currency' => $currency,
            'external_order_id' => $orderId,
        ];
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
            if (!PaymosClient::isValidHttpUrl($checkoutUrl)) {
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
        $rawBody = (string) file_get_contents('php://input');
        $signature = (string) ($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '');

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

    private function buildClient(): PaymosClient
    {
        return new PaymosClient(
            (string) $this->config->get('plugins.paymos.api_key', ''),
            (string) $this->config->get('plugins.paymos.api_secret', ''),
            (string) $this->config->get('plugins.paymos.project_id', ''),
            (int) $this->config->get('plugins.paymos.timeout_seconds', 15)
        );
    }

    private function normalizeRoute(string $route): string
    {
        $trimmed = '/' . ltrim(trim($route), '/');
        return $trimmed === '/' ? '/' : rtrim($trimmed, '/');
    }

    /**
     * @param array<string, mixed> $body
     */
    private function sendJson(int $status, array $body): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
        exit;
    }
}
