<?php

namespace App\Services\Payments;

use App\Models\Order;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;

class BkashMerchantGateway extends BasePaymentGateway
{
    protected string $settingPrefix = 'pay_gateway_bkash_';

    public function key(): string
    {
        return 'bkash_merchant';
    }

    public function label(): string
    {
        return 'bKash Merchant';
    }

    protected function requiredSettings(): array
    {
        return ['app_key', 'app_secret', 'username', 'password'];
    }

    private function baseUrl(): string
    {
        return $this->isSandbox()
            ? 'https://tokenized.sandbox.bka.sh/v1.2.0-beta'
            : 'https://tokenized.pay.bka.sh/v1.2.0-beta';
    }

    private function grantToken(): string
    {
        $response = $this->http()->withHeaders([
            'username' => (string) $this->setting('username'),
            'password' => (string) $this->setting('password'),
        ])->post($this->baseUrl().'/tokenized/checkout/token/grant', [
            'app_key'    => (string) $this->setting('app_key'),
            'app_secret' => (string) $this->setting('app_secret'),
        ]);

        if (! $response->successful() || ! $response->json('id_token')) {
            $this->abort('bKash authentication failed: '.$this->errorMessage($response));
        }

        return (string) $response->json('id_token');
    }

    private function authorisedPost(string $path, array $payload): Response
    {
        return $this->http()->withToken($this->grantToken())->withHeaders([
            'X-App-Key' => (string) $this->setting('app_key'),
        ])->post($this->baseUrl().$path, $payload);
    }

    public function createPayment(Order $order): string
    {
        $this->requireOrder($order);

        $response = $this->authorisedPost('/tokenized/checkout/create', [
            'mode'                  => '0011',
            'payerReference'        => (string) $order->customer_phone,
            'callbackURL'           => $this->callbackUrl($order),
            'amount'                => $this->amount($order),
            'currency'              => 'BDT',
            'intent'                => 'sale',
            'merchantInvoiceNumber' => (string) $order->order_number,
        ]);

        $paymentId = (string) $response->json('paymentID');
        $redirect = (string) $response->json('bkashURL');

        if (! $response->successful() || $paymentId === '' || $redirect === '') {
            $this->abort('bKash could not create the payment: '.$this->errorMessage($response));
        }

        $this->rememberSession($order, $paymentId, [
            'payment_id'      => $paymentId,
            'merchant_invoice'=> (string) $order->order_number,
        ]);

        return $redirect;
    }

    public function handleCallback(Request $request, string $action = 'callback'): PaymentResult
    {
        $order = $request->route('order');
        $this->requireOrder($order);

        $paymentId = (string) ($order->payment_meta['payment_id'] ?? $request->input('paymentID', ''));

        if ($paymentId === '') {
            return PaymentResult::failed($order, 'bKash returned without a payment ID.', [
                'gateway' => $this->key(),
                'callback_status' => $request->input('status'),
            ]);
        }

        if ($order->payment_status === 'verified') {
            return PaymentResult::paid($order, 'Payment already verified.', (string) $order->payment_txn_id);
        }

        $callbackStatus = $this->statusLower($request->input('status'));

        if (in_array($callbackStatus, ['cancel', 'failure', 'failed'], true)) {
            $this->recordMeta($order, [
                'gateway'         => $this->key(),
                'callback_status' => $callbackStatus,
                'payment_id'      => $paymentId,
                'last_event_at'   => now()->toIso8601String(),
            ]);

            return PaymentResult::failed($order, $callbackStatus === 'cancel'
                ? 'The bKash payment was cancelled.'
                : 'The bKash payment did not complete.');
        }

        $executed = $this->authorisedPost('/tokenized/checkout/execute', ['paymentID' => $paymentId]);
        $data = (array) $executed->json();

        // A retried callback can hit "already executed"; fall back to the status query.
        if (! $executed->successful() || ($data['transactionStatus'] ?? null) === null) {
            $queried = $this->authorisedPost('/tokenized/checkout/payment/status', ['paymentID' => $paymentId]);
            if ($queried->successful()) {
                $data = (array) $queried->json();
            }
        }

        $transactionStatus = (string) ($data['transactionStatus'] ?? '');
        $returnedPaymentId = (string) ($data['paymentID'] ?? $paymentId);

        if ($returnedPaymentId !== $paymentId) {
            return PaymentResult::failed($order, 'bKash returned a mismatched payment reference.');
        }

        $meta = [
            'gateway'         => $this->key(),
            'payment_id'      => $paymentId,
            'callback_status' => $callbackStatus ?: null,
            'last_event_at'   => now()->toIso8601String(),
            'gateway_status'  => $transactionStatus,
        ];

        if ($transactionStatus === 'Completed') {
            if (! $this->amountMatches($order, $data['amount'] ?? null)) {
                return PaymentResult::failed($order, 'The bKash amount does not match the order total.', $meta);
            }

            $trxId = (string) ($data['trxID'] ?? '');

            return PaymentResult::paid($order, 'bKash payment completed.', $trxId !== '' ? $trxId : null, array_merge($meta, [
                'trx_id' => $trxId,
            ]));
        }

        if (in_array($transactionStatus, ['Initiated', 'Pending', 'Processing'], true)) {
            return PaymentResult::pending($order, 'bKash is still processing this payment.', $meta);
        }

        return PaymentResult::failed($order, 'bKash payment failed: '.($transactionStatus ?: 'unknown status'), $meta);
    }

    private function errorMessage(Response $response): string
    {
        $data = (array) $response->json();

        return (string) ($data['errorMessage'] ?? $data['message'] ?? $data['error'] ?? ('HTTP '.$response->status()));
    }
}
