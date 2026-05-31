# NOWPayments Gateway for Paymenter

Accept cryptocurrency payments in Paymenter using NOWPayments hosted invoices and IPN callbacks.

This extension creates a NOWPayments invoice, redirects the customer to the hosted checkout page, verifies NOWPayments webhook signatures, and updates the Paymenter invoice transaction status.

## Features

- Hosted NOWPayments checkout through the `/v1/invoice` API.
- Optional fixed-rate invoices.
- Optional customer-paid NOWPayments fees.
- Optional default crypto currency, while still allowing customer choice when left empty.
- Production and sandbox API modes.
- HMAC-SHA512 IPN signature verification.
- Paymenter transaction updates for successful, processing, and failed payments.

## Requirements

### Paymenter

- A working Paymenter installation.
- Paymenter v1.x or newer.
- PHP and PHP extensions required by your Paymenter version. Current Paymenter installation docs use PHP 8.3 with common Laravel extensions, including `curl`, `mbstring`, `xml`, `zip`, `intl`, `bcmath`, `mysql`, and `redis`.
- Access to the Paymenter installation directory, usually `/var/www/paymenter`.
- Ability to run Artisan and Composer commands from the Paymenter root directory.
- A public HTTPS domain pointing to Paymenter.

### NOWPayments

- A NOWPayments account.
- At least one payout wallet configured in NOWPayments.
- A NOWPayments API key.
- A NOWPayments IPN secret key.
- IPN callbacks enabled in NOWPayments.

### Server

- Outbound HTTPS access from Paymenter to:

  ```text
  https://api.nowpayments.io
  https://api-sandbox.nowpayments.io
  ```

- Inbound unauthenticated POST access to:

  ```text
  https://yourdomain.com/extensions/gateways/nowpayments/webhook
  ```

- The webhook endpoint must not be protected by login, basic auth, maintenance mode, or firewall rules that block NOWPayments.
- NOWPayments says webhook endpoints should respond within 3000 ms and cannot be localhost URLs.

## Files

Install the extension with this exact structure:

```text
extensions/
`-- Gateways/
    `-- NOWPayments/
        |-- NOWPayments.php
        |-- routes.php
        `-- README.md
```

The folder name, namespace, and class are intentionally cased as `NOWPayments`. Keep that casing on Linux servers.

## Installation

1. Go to your Paymenter root directory:

   ```bash
   cd /var/www/paymenter
   ```

2. Create the gateway directory:

   ```bash
   mkdir -p extensions/Gateways/NOWPayments
   ```

3. Copy the extension files into the directory:

   ```text
   extensions/Gateways/NOWPayments/NOWPayments.php
   extensions/Gateways/NOWPayments/routes.php
   extensions/Gateways/NOWPayments/README.md
   ```

4. Clear Paymenter caches:

   ```bash
   php artisan optimize:clear
   ```

5. If your install uses optimized Composer autoloading, refresh it:

   ```bash
   composer dump-autoload
   ```

6. Make sure the Paymenter web server user can read the extension files.

7. Open the Paymenter admin panel and add or enable the `NOWPayments` gateway.

## Paymenter Configuration

In the Paymenter admin panel, open the `NOWPayments` gateway settings and configure these fields.

| Field | Required | Example | Description |
| --- | --- | --- | --- |
| `api_key` | Yes | `K...` | NOWPayments API key. Stored as a password field. |
| `ipn_secret` | Yes | `your-secret` | NOWPayments IPN secret key used to verify webhook signatures. Stored as a password field. |
| `currency` | Yes | `USD` | Fallback fiat currency used only when the Paymenter invoice has no currency code. |
| `pay_currency` | No | `btc`, `eth`, `usdttrc20` | Default crypto currency for checkout. Leave empty to let the customer choose. |
| `fixed_rate` | No | enabled | Requests a fixed exchange rate from NOWPayments when available. |
| `fee_paid_by_user` | No | disabled | Adds NOWPayments fees to the customer checkout amount. |
| `sandbox_mode` | No | disabled | Uses the NOWPayments sandbox API instead of production. |

The gateway is only offered when the invoice total is greater than zero and both `api_key` and `ipn_secret` are configured.

## NOWPayments Dashboard Setup

1. Log in to your NOWPayments dashboard.
2. Add and verify your payout wallet.
3. Generate or copy your API key.
4. Generate an IPN secret key.
5. Enable IPN notifications.
6. Set the callback URL to:

   ```text
   https://yourdomain.com/extensions/gateways/nowpayments/webhook
   ```

7. Save the same IPN secret key in the Paymenter gateway settings.

The extension also sends `ipn_callback_url` when it creates each hosted invoice, so the configured Paymenter URL is included in the NOWPayments invoice request.

## How Payments Flow

1. A customer chooses `NOWPayments` on a Paymenter invoice.
2. Paymenter calls `NOWPayments::pay()`.
3. The extension creates a hosted invoice through NOWPayments.
4. The customer is redirected to the NOWPayments `invoice_url`.
5. NOWPayments sends IPN callbacks to Paymenter as the payment status changes.
6. The extension verifies the `x-nowpayments-sig` header before trusting the callback.
7. Paymenter records the transaction status.

## Webhook Security

NOWPayments signs IPN callbacks with HMAC-SHA512. The signature check works like this:

1. Read the `x-nowpayments-sig` header.
2. Decode the JSON request body.
3. Sort the callback body alphabetically by key.
4. Encode the sorted data as JSON.
5. Sign it with the configured IPN secret:

   ```php
   hash_hmac('sha512', $sortedJson, $ipnSecret)
   ```

6. Compare the calculated signature with `hash_equals`.

Do not remove this verification. Without it, anyone who can reach the webhook URL could spoof payment callbacks.

## Payment Status Mapping

| NOWPayments status | Paymenter handling |
| --- | --- |
| `finished` | Records a successful payment. |
| `confirming` | Records a processing payment. |
| `confirmed` | Records a processing payment. |
| `sending` | Records a processing payment. |
| `waiting` | Logs the status only. No transaction is recorded yet. |
| `partially_paid` | Logs the partial payment for manual review. |
| `expired` | Records a failed payment. |
| `failed` | Records a failed payment. |
| `refunded` | Records a failed payment. |

Only `finished` marks the invoice paid. Crypto payments can pass through several intermediate states before that final status.

## Sandbox Testing

1. Enable `sandbox_mode` in the Paymenter gateway settings.
2. Use sandbox-compatible NOWPayments credentials.
3. Create a test invoice in Paymenter.
4. Choose the `NOWPayments` gateway.
5. Confirm that Paymenter redirects to a NOWPayments hosted invoice.
6. Confirm that callbacks reach:

   ```text
   /extensions/gateways/nowpayments/webhook
   ```

7. Check `storage/logs/laravel.log` for webhook activity or errors.

Disable `sandbox_mode` before accepting real payments.

## Production Checklist

- Paymenter runs on a public HTTPS URL.
- Paymenter `APP_URL` matches the public domain.
- The gateway has a production NOWPayments API key.
- The gateway has the correct production IPN secret key.
- `sandbox_mode` is disabled.
- The webhook URL is reachable from the public internet.
- Firewall, WAF, and Cloudflare rules allow NOWPayments POST callbacks.
- You have tested at least one low-value real payment before advertising crypto payments.

## Troubleshooting

### Gateway does not appear at checkout

- Check that the invoice total is greater than zero.
- Check that `api_key` and `ipn_secret` are configured.
- Clear Paymenter cache with:

  ```bash
  php artisan optimize:clear
  ```

### Customer is not redirected to NOWPayments

- Check `storage/logs/laravel.log`.
- Verify the API key is valid for the selected mode.
- Disable `sandbox_mode` when using production credentials.
- Enable `sandbox_mode` only when using sandbox credentials.
- Confirm the invoice currency is supported by NOWPayments.

### Webhook returns invalid signature

- Confirm the exact same IPN secret is configured in NOWPayments and Paymenter.
- Make sure no proxy or firewall modifies the JSON body.
- Confirm NOWPayments is sending the `x-nowpayments-sig` header.
- Regenerate the IPN secret only if you can update Paymenter immediately after.

### Payment stays processing

- Wait for NOWPayments to send the final `finished` status.
- Check the NOWPayments payment history for the transaction.
- Confirm the webhook URL is reachable and not blocked.
- Review Paymenter logs for callback errors.

### Payment was partially paid

`partially_paid` is logged but not automatically credited as a complete payment. Review the NOWPayments transaction manually and decide whether to refund, request the remaining amount, or credit the invoice manually.

## Updating

1. Put Paymenter in maintenance mode if this is a production store:

   ```bash
   php artisan down
   ```

2. Replace the files in:

   ```text
   extensions/Gateways/NOWPayments
   ```

3. Clear caches:

   ```bash
   php artisan optimize:clear
   composer dump-autoload
   ```

4. Bring Paymenter back online:

   ```bash
   php artisan up
   ```

5. Create a small test invoice and verify the redirect and webhook.

## Uninstalling

1. Disable or remove the gateway in the Paymenter admin panel.
2. Remove the extension directory:

   ```bash
   rm -rf extensions/Gateways/NOWPayments
   ```

3. Clear caches:

   ```bash
   php artisan optimize:clear
   ```

Removing the extension does not remove historical invoice transactions already recorded in Paymenter.

## References

- NOWPayments API documentation: https://documenter.getpostman.com/view/7907941/2s93JusNJt
- NOWPayments IPN setup: https://nowpayments.zendesk.com/hc/en-us/articles/21395546303389-IPN-and-how-to-setup
- Paymenter extension docs: https://paymenter.org/development/extensions/
- Paymenter gateway extension docs: https://paymenter.org/development/extensions/gateway
- Paymenter configuration docs: https://paymenter.org/development/extensions/configuration
- Paymenter installation docs: https://paymenter.org/docs/installation/install

## License

This extension is released under the MIT License. See `LICENSE` for details.
