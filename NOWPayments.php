<?php

namespace Paymenter\Extensions\Gateways\NOWPayments;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Gateway;
use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

#[ExtensionMeta(
    name: 'NOWPayments',
    description: 'Accept cryptocurrency payments through NOWPayments hosted invoices.',
    version: '1.1.0',
    author: 'Enjuu',
    url: 'https://nowpayments.io',
)]
class NOWPayments extends Gateway
{
    private const GATEWAY_NAME = 'NOWPayments';
    private const PRODUCTION_API_URL = 'https://api.nowpayments.io/v1';
    private const SANDBOX_API_URL = 'https://api-sandbox.nowpayments.io/v1';

    public function boot()
    {
        require __DIR__ . '/routes.php'; // Register webhook route
    }

    public function getMetadata()
    {
        return [
            'display_name' => 'NOWPayments',
            'version' => '1.1.0',
            'author' => 'Enjuu',
            'website' => 'https://nowpayments.io',
        ];
    }

    public function getConfig($values = [])
    {
        return [
            [
                'name' => 'api_key',
                'label' => 'API Key',
                'type' => 'password',
                'required' => true,
                'description' => 'Your NOWPayments API key.',
            ],
            [
                'name' => 'ipn_secret',
                'label' => 'IPN Secret Key',
                'type' => 'password',
                'required' => true,
                'description' => 'Your NOWPayments IPN secret key for webhook signature verification.',
            ],
            [
                'name' => 'currency',
                'label' => 'Fallback Fiat Currency',
                'type' => 'text',
                'required' => true,
                'default' => 'USD',
                'description' => 'Used only when an invoice has no currency code.',
                'validation' => 'required|string|size:3',
            ],
            [
                'name' => 'pay_currency',
                'label' => 'Default Crypto Currency',
                'type' => 'text',
                'required' => false,
                'description' => 'Optional. Leave empty to let the customer choose any enabled NOWPayments currency.',
                'validation' => 'nullable|string|max:32',
            ],
            [
                'name' => 'fixed_rate',
                'label' => 'Fixed Rate',
                'type' => 'checkbox',
                'required' => false,
                'default' => false,
                'description' => 'Ask NOWPayments to lock the exchange rate when possible.',
            ],
            [
                'name' => 'fee_paid_by_user',
                'label' => 'Fee Paid By Customer',
                'type' => 'checkbox',
                'required' => false,
                'default' => false,
                'description' => 'Add NOWPayments fees to the checkout amount.',
            ],
            [
                'name' => 'sandbox_mode',
                'label' => 'Sandbox Mode',
                'type' => 'checkbox',
                'required' => false,
                'default' => false,
                'description' => 'Use the NOWPayments sandbox API endpoint.',
            ],
        ];
    }

    public function canUseGateway($total, $currency, $type, $items = [])
    {
        return (float) $total > 0
            && trim((string) $this->setting('api_key')) !== ''
            && trim((string) $this->setting('ipn_secret')) !== '';
    }

    public function pay(Invoice $invoice, $total)
    {
        $apiKey = trim((string) $this->setting('api_key'));

        if ($apiKey === '') {
            Log::error('NOWPayments API key is missing.');

            return false;
        }

        $currency = strtolower($invoice->currency_code ?: trim((string) $this->setting('currency', 'USD')));
        $amount = $this->formatAmount($total);
        $payCurrency = strtolower(trim((string) $this->setting('pay_currency', '')));

        $paymentData = [
            'price_amount' => $amount,
            'price_currency' => $currency,
            'order_id' => (string) $invoice->id,
            'order_description' => 'Invoice #' . $invoice->id,
            'ipn_callback_url' => route('extensions.gateways.nowpayments.webhook'),
            'success_url' => route('invoices.show', $invoice) . '?checkPayment=true',
            'cancel_url' => route('invoices.show', $invoice),
            'is_fixed_rate' => $this->booleanSetting('fixed_rate'),
            'is_fee_paid_by_user' => $this->booleanSetting('fee_paid_by_user'),
        ];

        if ($payCurrency !== '') {
            $paymentData['pay_currency'] = $payCurrency;
        }

        $cacheKey = 'nowpayments_invoice_url_' . sha1(implode('|', [
            $invoice->id,
            $amount,
            $currency,
            $payCurrency,
            (int) $this->booleanSetting('fixed_rate'),
            (int) $this->booleanSetting('fee_paid_by_user'),
            (int) $this->booleanSetting('sandbox_mode'),
        ]));

        if ($paymentUrl = Cache::get($cacheKey)) {
            return $paymentUrl;
        }

        try {
            $response = $this->http()->post($this->apiUrl() . '/invoice', $paymentData);
        } catch (Throwable $exception) {
            Log::error('NOWPayments invoice request failed.', [
                'invoice_id' => $invoice->id,
                'message' => $exception->getMessage(),
            ]);

            return false;
        }

        if (!$response->successful()) {
            Log::error('NOWPayments invoice creation failed.', [
                'invoice_id' => $invoice->id,
                'status' => $response->status(),
                'response' => $response->body(),
            ]);

            return false;
        }

        $result = $response->json();
        $paymentUrl = $result['invoice_url'] ?? null;

        if (!$paymentUrl) {
            Log::error('NOWPayments invoice response did not include an invoice_url.', [
                'invoice_id' => $invoice->id,
                'response' => $result,
            ]);

            return false;
        }

        Cache::put($cacheKey, $paymentUrl, 604800);

        return $paymentUrl;
    }

    public function webhook(Request $request)
    {
        $rawContent = $request->getContent();
        $data = json_decode($rawContent, true);

        if ($rawContent === '' || json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            Log::error('Invalid JSON in NOWPayments webhook.', [
                'error' => json_last_error_msg(),
            ]);

            return response()->json(['error' => 'Invalid JSON'], 400);
        }

        if (!$this->hasValidSignature($data, $request->header('x-nowpayments-sig'))) {
            Log::error('Invalid NOWPayments webhook signature.', [
                'payment_id' => $data['payment_id'] ?? null,
                'order_id' => $data['order_id'] ?? null,
            ]);

            return response()->json(['error' => 'Invalid signature'], 401);
        }

        $paymentId = $data['payment_id'] ?? null;
        $invoiceId = $data['order_id'] ?? null;
        $paymentStatus = strtolower((string) ($data['payment_status'] ?? ''));

        if (!$paymentId || !$invoiceId || $paymentStatus === '') {
            Log::error('Missing required fields in NOWPayments webhook.', [
                'payment_id' => $paymentId,
                'order_id' => $invoiceId,
                'payment_status' => $paymentStatus,
            ]);

            return response()->json(['error' => 'Missing required fields'], 400);
        }

        $invoice = Invoice::find($invoiceId);

        if (!$invoice) {
            Log::warning('NOWPayments webhook referenced an unknown invoice.', [
                'invoice_id' => $invoiceId,
                'payment_id' => $paymentId,
            ]);

            return response()->json(['error' => 'Invoice not found'], 404);
        }

        if (!$this->currencyMatchesInvoice($data, $invoice)) {
            Log::warning('NOWPayments webhook currency did not match the invoice currency.', [
                'invoice_id' => $invoiceId,
                'payment_id' => $paymentId,
                'invoice_currency' => $invoice->currency_code,
                'callback_currency' => $data['price_currency'] ?? null,
            ]);

            return response()->json(['error' => 'Currency mismatch'], 400);
        }

        $amount = (float) ($data['price_amount'] ?? 0);
        $transactionId = 'nowpayments_' . $paymentId;

        switch ($paymentStatus) {
            case 'finished':
                ExtensionHelper::addPayment(
                    $invoice->id,
                    self::GATEWAY_NAME,
                    $amount,
                    transactionId: $transactionId
                );

                Log::info('NOWPayments payment completed.', [
                    'invoice_id' => $invoice->id,
                    'payment_id' => $paymentId,
                    'amount' => $amount,
                ]);
                break;

            case 'confirming':
            case 'confirmed':
            case 'sending':
                ExtensionHelper::addProcessingPayment(
                    $invoice->id,
                    self::GATEWAY_NAME,
                    $amount,
                    transactionId: $transactionId
                );

                Log::info('NOWPayments payment is processing.', [
                    'invoice_id' => $invoice->id,
                    'payment_id' => $paymentId,
                    'status' => $paymentStatus,
                ]);
                break;

            case 'partially_paid':
                Log::warning('NOWPayments partial payment received.', [
                    'invoice_id' => $invoice->id,
                    'payment_id' => $paymentId,
                    'expected' => $amount,
                    'actually_paid' => $data['actually_paid'] ?? null,
                    'actually_paid_at_fiat' => $data['actually_paid_at_fiat'] ?? null,
                ]);
                break;

            case 'expired':
            case 'failed':
            case 'refunded':
                ExtensionHelper::addFailedPayment(
                    $invoice->id,
                    self::GATEWAY_NAME,
                    $amount,
                    transactionId: $transactionId
                );

                Log::warning('NOWPayments payment failed.', [
                    'invoice_id' => $invoice->id,
                    'payment_id' => $paymentId,
                    'status' => $paymentStatus,
                ]);
                break;

            case 'waiting':
                Log::info('NOWPayments payment is waiting for funds.', [
                    'invoice_id' => $invoice->id,
                    'payment_id' => $paymentId,
                    'status' => $paymentStatus,
                ]);
                break;

            default:
                Log::warning('Unknown NOWPayments payment status.', [
                    'invoice_id' => $invoice->id,
                    'payment_id' => $paymentId,
                    'status' => $paymentStatus,
                ]);
        }

        return response()->json(['success' => true]);
    }

    private function http()
    {
        return Http::acceptJson()
            ->asJson()
            ->timeout(15)
            ->withHeaders([
                'x-api-key' => trim((string) $this->setting('api_key')),
            ]);
    }

    private function apiUrl(): string
    {
        return $this->booleanSetting('sandbox_mode') ? self::SANDBOX_API_URL : self::PRODUCTION_API_URL;
    }

    private function setting(string $key, mixed $default = null): mixed
    {
        $value = $this->config($key);

        return $value === null || $value === '' ? $default : $value;
    }

    private function booleanSetting(string $key): bool
    {
        return filter_var($this->setting($key, false), FILTER_VALIDATE_BOOLEAN);
    }

    private function formatAmount($amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }

    private function hasValidSignature(array $data, ?string $receivedSignature): bool
    {
        $ipnSecret = trim((string) $this->setting('ipn_secret'));

        if ($ipnSecret === '' || !$receivedSignature) {
            return false;
        }

        $sortedData = $this->sortByKey($data);
        $signedPayload = json_encode($sortedData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($signedPayload === false) {
            return false;
        }

        $calculatedSignature = hash_hmac('sha512', $signedPayload, $ipnSecret);

        return hash_equals($calculatedSignature, strtolower(trim($receivedSignature)));
    }

    private function sortByKey(array $data): array
    {
        ksort($data);

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->sortByKey($value);
            }
        }

        return $data;
    }

    private function currencyMatchesInvoice(array $data, Invoice $invoice): bool
    {
        $callbackCurrency = strtoupper((string) ($data['price_currency'] ?? ''));
        $invoiceCurrency = strtoupper((string) ($invoice->currency_code ?? ''));

        return $callbackCurrency === '' || $invoiceCurrency === '' || $callbackCurrency === $invoiceCurrency;
    }
}
