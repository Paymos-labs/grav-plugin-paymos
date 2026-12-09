# Paymos Crypto Payments for Grav

Accept 4 stablecoins (**USDT, USDC, USD1, DAI**) and **gold-backed XAUT** across **13 mainnet networks** for deposits (11 networks for withdrawals; NEAR and Sui are deposit-only) directly in **Grav 1.7 and Grav 2.0** (PHP `>= 7.4.0`).

## Features

- **Canonical Paymos HMAC-SHA256 API client**: Signs every `POST /v1/invoices` and `GET /v1/invoices/{id}` request against `https://api.paymos.io` with `X-Request-Timestamp` and `Authorization: HMAC-SHA256 {api_key}:{base64}`. Sandbox (`pk_test_*`) and Production (`pk_live_*`) use the same endpoint and API contract.
- **Tamper-protected Twig payment button (`paymos_button`)**: Embed a one-click checkout button in any Twig template or page. Each button is protected by both a Grav CSRF nonce and a server-side HMAC-SHA256 signature (`paymos_sig`) over `amount`, `currency`, `order_id`, `network`, and `description`, verified in constant time (`hash_equals`) before invoice creation.
- **Grav Forms integration (`paymos_checkout` action)**: Trigger hosted Paymos checkout directly after a Grav Form submission across both Grav 1.7 and Grav 2.0.
- **Strict validation and HTTPS-only redirects**: Enforces Paymos's canonical currency allowlist (5 supported crypto assets + 45 fiat currencies), strict decimal amount validation, automatic omission of `network` on fiat invoices, and `https://`-only `payment_url` redirects.
- **Verified webhook endpoint (`/paymos/webhook`)**: Validates `X-Webhook-Signature` (`t=<unix>,v1=<hex>`) using constant-time HMAC-SHA256 with dual-secret rotation and replay protection, then dispatches the `onPaymosWebhookVerified` Grav event.

## Installation

Install via GPM once listed, or manually extract this repository into `user/plugins/paymos`:

```bash
bin/gpm install paymos
```

## Configuration

Copy `paymos.yaml` to `user/config/plugins/paymos.yaml` or configure via the Grav Admin plugin panel:

```yaml
enabled: true
api_key: 'pk_test_...'       # or pk_live_... for Production
api_secret: 'sk_test_...'
project_id: 'prj_...'
webhook_secret: 'whsec_...'
webhook_route: /paymos/webhook
checkout_route: /paymos/checkout
default_currency: USD
timeout_seconds: 15
```

## Usage

### 1. Twig Payment Button

```twig
{{ paymos_button('49.00', 'Pay $49 with Paymos', {
    currency: 'USD',
    description: 'Pro License',
    order_id: 'ORDER-1042'
}) }}
```

For crypto-denominated buttons, you may also pass an optional `network` (for example `TRC20`, `ERC20`, `BASE`, `SOL`, `TON`). `network` is omitted automatically for fiat currencies.

### 2. Grav Form Action

```yaml
form:
  name: order-form
  fields:
    email:
      type: email
      validate:
        required: true
  process:
    - paymos_checkout:
        amount: '25.00'
        currency: USD
        description: 'Workshop Registration'
```

### 3. Listening to Verified Webhooks

```php
public static function getSubscribedEvents(): array
{
    return [
        'onPaymosWebhookVerified' => ['onPaymosWebhookVerified', 0],
    ];
}

public function onPaymosWebhookVerified(\RocketTheme\Toolbox\Event\Event $event): void
{
    $eventType = (string) $event['eventType'];
    $eventId   = (string) $event['eventId'];
    $payload   = (array) $event['payload'];

    // 1. Deduplicate deliveries on event_id (webhooks are at-least-once).
    if ($eventId === '' || $this->hasProcessedWebhookEvent($eventId)) {
        return;
    }

    if ($eventType !== 'invoice.paid' && $eventType !== 'invoice.paid_over') {
        return;
    }

    $data            = (array) ($payload['data'] ?? []);
    $order           = (array) ($data['order'] ?? []);
    $externalOrderId = (string) ($order['external_id'] ?? $data['external_order_id'] ?? '');
    $settledAmount   = (string) ($order['amount'] ?? '');
    $settledCurrency = strtoupper((string) ($order['currency'] ?? ''));
    $isTest          = (bool) ($data['is_test'] ?? false);

    // 2. Always look up your own stored order record by external_order_id and verify:
    //    - $settledAmount matches your expected order amount
    //    - $settledCurrency matches your expected order currency
    //    - $isTest matches your expected environment (false in Production)
    //    - the order has not already been fulfilled
    //    Then fulfill the order and persist $eventId as processed.
}
```

## Error Responses (RFC 9457)

All HTTP error responses from `/paymos/checkout` and `/paymos/webhook` return canonical Paymos **RFC 9457 Problem Details** with `Content-Type: application/problem+json; charset=utf-8`, `X-Content-Type-Options: nosniff`, `Cache-Control: no-store`, and `Allow: POST` on `405 Method Not Allowed`. Raw exception messages and server configuration secrets are never echoed over HTTP:

```json
{
  "type": "https://paymos.io/docs/errors/codes#webhook_signature_invalid",
  "title": "Unauthorized",
  "status": 401,
  "detail": "Invalid webhook signature.",
  "code": "webhook_signature_invalid"
}
```

Successful webhook deliveries return `200 OK` with `Content-Type: application/json; charset=utf-8` and `{"received":true}`.

## Testing

```bash
php tests/run.php
```

## Documentation & Links

- [Paymos Overview & API Documentation](https://paymos.io/docs/overview)
- [Paymos Error Codes](https://paymos.io/docs/errors/codes)
- [Paymos Website](https://paymos.io)

## License

MIT — see [LICENSE](LICENSE).
