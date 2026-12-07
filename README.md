# Paymos Crypto Payments for Grav

Accept 4 stablecoins (**USDT, USDC, USD1, DAI**) and **gold-backed XAUT** across **13 mainnet networks** for deposits (11 networks for withdrawals; NEAR and Sui are deposit-only) directly in **Grav 1.7 and Grav 2.0**.

## Features

- **Canonical Paymos HMAC-SHA256 API client**: Signs every `POST /v1/invoices` and `GET /v1/invoices/{id}` request against `https://api.paymos.io` with `X-Request-Timestamp` and `Authorization: HMAC-SHA256 {api_key}:{base64}`. Sandbox (`pk_test_*`) and Production (`pk_live_*`) use the same endpoint and API contract.
- **CSRF-protected Twig payment button (`paymos_button`)**: Embed a one-click checkout button in any Twig template or page.
- **Grav Forms integration (`paymos_checkout` action)**: Trigger hosted Paymos checkout directly after a Grav Form submission.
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
    $eventType = $event['eventType'];
    $payload = $event['payload'];
    // Fulfill order when $eventType === 'invoice.paid'
}
```

## Testing

```bash
php tests/run.php
```

## Documentation & Links

- [Paymos Overview & API Documentation](https://paymos.io/docs/overview)
- [Paymos Website](https://paymos.io)

## License

MIT — see [LICENSE](LICENSE).
