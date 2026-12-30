# v1.0.5
## [Unreleased]

## [1.0.6] - 2026-12-30

- fix(plugins,sdks): harden webhook env parity, retry storms, SSRF, redirects & release scripts (Waves 3-10)

## 12/09/2026

1. [](#improved)
    * Converted all HTTP error responses on `/paymos/checkout` and `/paymos/webhook` to canonical Paymos RFC 9457 Problem Details (`application/problem+json; charset=utf-8`, `X-Content-Type-Options: nosniff`, `Cache-Control: no-store`, and `Allow: POST` on `405`) with `{ type, title, status, detail, code }` and static caller-safe messages
    * Redacted Paymos API keys, webhook secrets, and HMAC tokens before server-side error and warning logging

# v1.0.4
## 12/09/2026

1. [](#bugfix)
    * Validated UTF-8 across all `renderPayButton()` signed fields before `mb_substr()` truncation so invalid UTF-8 fails closed consistently across PHP 7.4–8.4 with or without `mbstring`

# v1.0.3
## 12/09/2026

1. [](#bugfix)
    * Normalized `\r`/`\n` line breaks in `renderPayButton()` fields so browser `\r\n` form submission cannot break HMAC verification
    * Caught `JsonException` in `renderPayButton()` on malformed UTF-8 input so the page logs a warning and omits the button instead of raising an uncaught 500 error

# v1.0.2
## 12/08/2026

1. [](#bugfix)
    * Fixed Grav 2.0 compatibility in the `paymos_checkout` form action where `$form->value()` returns a plain `array` instead of a `Data` object
2. [](#improved)
    * Added server-side HMAC-SHA256 tamper protection (`paymos_sig`) verified with `hash_equals()` for `paymos_button` checkout fields (`amount`, `currency`, `order_id`, `network`, `description`)
    * Enforced strict currency allowlist (5 supported crypto assets + 45 Paymos fiat currencies), strict positive decimal amount validation, and automatic omission of `network` on fiat invoices
    * Required `https://` URLs for `payment_url` redirects and `base_url` overrides with SSRF host validation
    * Added `php >= 7.4.0` minimum dependency in `blueprints.yaml`
    * Added `.gitattributes` `export-ignore` rules so tests and CI files are excluded from GPM release packages
    * Updated webhook listener example in `README.md` with `event_id` deduplication and order `amount`/`currency`/`external_order_id` verification guidance

# v1.0.1
## 12/07/2026

1. [](#improved)
    * Updated plugin metadata and documentation for Paymos's 4 stablecoins (USDT, USDC, USD1, DAI) and gold-backed XAUT across 13 deposit networks (11 withdrawal networks)
    * Added canonical Paymos API signing and dual-`v1` webhook conformance tests

# v1.0.0
## 12/06/2026

1. [](#new)
    * Initial release of Paymos Crypto Payments for Grav 1.7 and 2.0
    * Added server-side `PaymosClient` for creating and fetching hosted Paymos invoices
    * Added `paymos_button` Twig function with CSRF nonce protection and strict HTML escaping
    * Added `paymos_checkout` Grav Form process action
    * Added `/paymos/webhook` endpoint with HMAC-SHA256 `X-Webhook-Signature` verification, dual-secret rotation, replay protection, and `onPaymosWebhookVerified` Grav event
