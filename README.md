# Paymos Stablecoin Payments for Grav

Accept non-custodial **USDT, USDC, USD1, DAI, and gold-backed XAUT** payments across 13 blockchain networks directly in **Grav 1.7 and Grav 2.0**.

## Features

- **Server-side Paymos API client**: API keys and webhook secrets stay in Grav config (`user/config/plugins/paymos.yaml`) and are never exposed to the browser.
- **CSRF-protected Twig payment button (`paymos_button`)**: Embed a one-click checkout button in any Twig template or page.
- **Grav Forms integration (`paymos_checkout` action)**: Trigger hosted Paymos checkout directly after a Grav Form submission.
- **Verified webhook endpoint (`/paymos/webhook`)**: Validates `X-Webhook-Signature` (`t=<unix>,v1=<hex>`) using constant-time HMAC-SHA256 with dual-secret rotation and 300-second replay protection, then dispatches the `onPaymosWebhookVerified` Grav event for your theme or custom plugin.
- **Sandbox & Production environments**: Test end-to-end against `sandbox-api.paymos.io` before going live on `api.paymos.io`.

## Installation

Install via GPM once listed, or manually extract this repository into `user/plugins/paymos`:

```bash
bin/gpm install paymos
```

## Configuration

Copy `paymos.yaml` to `user/config/plugins/paymos.yaml` or configure via the Grav Admin plugin panel:

```yaml
enabled: true
environment: sandbox # or production
api_key: 'pm_live_...'
webhook_secret: 'whsec_...'
webhook_route: /paymos/webhook
checkout_route: /paymos/checkout
default_currency: USD
success_url: 'https://example.com/thank-you'
cancel_url: 'https://example.com/checkout'
timeout_seconds: 15
```

## Usage

### 1. Twig Payment Button

```twig
{{ paymos_button('49.00', 'Pay $49 with USDT / USDC', {
    currency: 'USD',
    description: 'Pro License',
    order_id: 'ORDER-1042'
}) }}
```

### 2. Grav Form Action

Add `paymos_checkout` to your form's `process` section:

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

Subscribe to `onPaymosWebhookVerified` in any Grav plugin:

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
