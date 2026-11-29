<?php

namespace App\Services\Payments;

use App\Models\Order;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;

class AamarpayGateway extends BasePaymentGateway
{
    protected string $settingPrefix = 'pay_gateway_aamarpay_';

    public function key(): string
    {
        return 'aamarpay';
    }

    public function label(): string
    {
        return 'aamarPay';
    }

    protected function requiredSettings(): array
    {
        return ['store_id', 'signature_key'];
    }

    private function baseUrl(): string
    {
        return $this->isSandbox()
            ? 'https://sandbox.aamarpay.com/'
            : 'https://secure.aamarpay.com/';
    }

    public function createPayment(Order $order): string
    {
        $this->requireOrder($order);

        $response = $this->http()->asForm()->post($this->baseUrl().'jsonpost.php', [
            'store_id'      => (string) $this->setting('store_id'),
            'signature_key' => (string) $this->setting('signature_key'),
            'amount'        => $this->amount($order),
            'currency'      => 'BDT',
            'tran_id'       => (string) $order->order_number,
            'cus_name'      => (string) $order->customer_name,
            'cus_email'     => (string) ($order->customer_email ?: config('mail.from.address', 'customer@example.com')),
            'cus_phone'     => (string) $order->customer_phone,
            'cus_add1'      => (string) $order->shipping_address,
            'cus_add2'      => '',
            'cus_city'      => (string) $order->city,
            'cus_state'     => (string) $order->city,
            'cus_postcode'  => (string) ($order->postal_code ?: '1000'),
            'cus_country'   => 'Bangladesh',
            'desc'          => 'Order '.$order->order_number,
            'success_url'   => $this->callbackUrl($order, 'success'),
            'fail_url'      => $this->callbackUrl($order, 'fail'),
            'cancel_url'    => $this->callbackUrl($order, 'cancel'),
            'opt_a'         => (string) $order->confirmation_token,
            'type'          => 'json',
        ]);

        $data = (array) $response->json();
        $redirect = (string) ($data['payment_url'] ?? '');

        if (! $response->successful() || $redirect === '') {
            $this->abort('aamarPay could not create the payment: '.$this->errorMessage($response));
        }

        $this->rememberSession($order, (string) $order->order_number);

        return $redirect;
    }

    public function handleCallback(Request $request, string $action = 'callback'): PaymentResult
    {
        $order = $request->route('order');
        $this->requireOrder($order);

        if ($order->payment_status === 'verified') {
            return PaymentResult::paid($order, 'Payment already verified.', (string) $order->payment_txn_id);
        }

        if (in_array($action, ['fail', 'cancel'], true)) {
            $this->recordMeta($order, [
                'gateway'         => $this->key(),
                'callback_action' => $action,
                'last_event_at'   => now()->toIso8601String(),
            ]);

            return PaymentResult::failed($order, $action === 'cancel'
                ? 'The aamarPay payment was cancelled.'
                : 'The aamarPay payment failed.');
        }

        $requestId = (string) ($request->input('transaction_id') ?: $request->input('pg_txnid', ''));

        if ($requestId === '') {
            return PaymentResult::pending($order, 'aamarPay sent an incomplete payment notification.');
        }

        $check = $this->http()->get($this->baseUrl().'api/v1/trxcheck/request.php', [
            'request_id'    => $requestId,
            'store_id'      => (string) $this->setting('store_id'),
            'signature_key' => (string) $this->setting('signature_key'),
            'type'          => 'json',
        ]);

        if (! $check->successful()) {
            return PaymentResult::pending($order, 'aamarPay verification is temporarily unavailable.', [
                'gateway'            => $this->key(),
                'request_id'         => $requestId,
                'verify_http_status' => $check->status(),
            ]);
        }

        $data = (array) $check->json();
        if (isset($data[0]) && is_array($data[0])) {
            $data = $data[0];
        }

        $payStatus = (string) ($data['pay_status'] ?? '');
        $merTxnId = (string) ($data['mer_txnid'] ?? $data['merchant_txnid'] ?? '');

        $meta = [
            'gateway'        => $this->key(),
            'request_id'     => $requestId,
            'gateway_status' => $payStatus,
            'last_event_at'  => now()->toIso8601String(),
        ];

        if ($merTxnId !== '' && $merTxnId !== (string) $order->order_number) {
            return PaymentResult::failed($order, 'aamarPay returned a mismatched transaction reference.', $meta);
        }

        if (strcasecmp($payStatus, 'Successful') !== 0) {
            if (strcasecmp($payStatus, 'Pending') === 0) {
                return PaymentResult::pending($order, 'aamarPay is still processing this payment.', $meta);
            }

            return PaymentResult::failed($order, 'aamarPay payment failed: '.($payStatus ?: 'unknown status'), $meta);
        }

        if (! $this->amountMatches($order, $data['amount'] ?? null)) {
            return PaymentResult::failed($order, 'The aamarPay amount does not match the order total.', $meta);
        }

        $trxId = (string) ($data['pg_txnid'] ?? $data['trx_id'] ?? $requestId);

        return PaymentResult::paid($order, 'aamarPay payment completed.', $trxId, array_merge($meta, [
            'trx_id'    => $data['trx_id'] ?? null,
            'card_type' => $data['card_type'] ?? null,
        ]));
    }

    private function errorMessage(Response $response): string
    {
        $data = (array) $response->json();

        return (string) ($data['error'] ?? $data['message'] ?? $data['result'] ?? ('HTTP '.$response->status()));
    }
}
