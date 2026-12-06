# v1.0.0
## 2026-12-06

1. [](#new)
    * Initial release of Paymos Stablecoin Payments for Grav 1.7 and 2.0
    * Added server-side `PaymosClient` for creating and fetching hosted Paymos invoices
    * Added `paymos_button` Twig function with CSRF nonce protection and strict HTML escaping
    * Added `paymos_checkout` Grav Form process action
    * Added `/paymos/webhook` endpoint with HMAC-SHA256 `X-Webhook-Signature` verification, dual-secret rotation, replay protection, and `onPaymosWebhookVerified` Grav event
