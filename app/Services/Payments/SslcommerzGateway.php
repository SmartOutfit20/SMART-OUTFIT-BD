<?php

namespace App\Services\Payments;

use App\Models\Order;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;

class SslcommerzGateway extends BasePaymentGateway
{
    protected string $settingPrefix = 'pay_gateway_sslcommerz_';

    public function key(): string
    {
        return 'sslcommerz';
    }

    public function label(): string
    {
        return 'SSLCommerz';
    }

    protected function requiredSettings(): array
    {
        return ['store_id', 'store_password'];
    }

    private function baseUrl(): string
    {
        return $this->isSandbox()
            ? 'https://sandbox.sslcommerz.com'
            : 'https://securepay.sslcommerz.com';
    }

    public function createPayment(Order $order): string
    {
        $this->requireOrder($order);

        $order->loadMissing('items');

        $payload = [
            'store_id'         => (string) $this->setting('store_id'),
            'store_passwd'     => (string) $this->setting('store_password'),
            'total_amount'     => $this->amount($order),
            'currency'         => 'BDT',
            'tran_id'          => (string) $order->order_number,
            'success_url'      => $this->callbackUrl($order, 'success'),
            'fail_url'         => $this->callbackUrl($order, 'fail'),
            'cancel_url'       => $this->callbackUrl($order, 'cancel'),
            'ipn_url'          => $this->callbackUrl($order, 'ipn'),
            'cus_name'         => (string) $order->customer_name,
            'cus_email'        => (string) ($order->customer_email ?: config('mail.from.address', 'customer@example.com')),
            'cus_add1'         => (string) $order->shipping_address,
            'cus_add2'         => '',
            'cus_city'         => (string) $order->city,
            'cus_state'        => (string) $order->city,
            'cus_postcode'     => (string) ($order->postal_code ?: '1000'),
            'cus_country'      => 'Bangladesh',
            'cus_phone'        => (string) $order->customer_phone,
            'shipp_name'       => (string) $order->customer_name,
            'shipp_add1'       => (string) $order->shipping_address,
            'shipp_city'       => (string) $order->city,
            'shipp_postcode'   => (string) ($order->postal_code ?: '1000'),
            'shipp_country'    => 'Bangladesh',
            'num_of_item'      => (string) $order->items->sum('quantity'),
            'product_name'     => 'Order '.$order->order_number,
            'product_category' => 'ecommerce',
            'product_profile'  => 'general',
            'shipping_method'  => 'NO',
            'value_a'          => (string) $order->confirmation_token,
        ];

        $response = $this->http()->asForm()->post($this->baseUrl().'/gwprocess/v4/api.php', $payload);
        $data = (array) $response->json();

        $redirect = (string) ($data['GatewayPageURL'] ?? '');

        if (! $response->successful() || $redirect === '') {
            $this->abort('SSLCommerz could not create the session: '.$this->errorMessage($response));
        }

        $this->rememberSession($order, (string) $order->order_number, [
            'session_key' => $data['sessionkey'] ?? null,
        ]);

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
                'gateway'       => $this->key(),
                'callback_action' => $action,
                'gateway_status'  => $request->input('status'),
                'last_event_at'   => now()->toIso8601String(),
            ]);

            return PaymentResult::failed($order, $action === 'cancel'
                ? 'The SSLCommerz payment was cancelled.'
                : 'The SSLCommerz payment failed.');
        }

        $valId = (string) $request->input('val_id', '');

        if ($valId === '') {
            return PaymentResult::pending($order, 'SSLCommerz sent an incomplete payment notification.');
        }

        $validation = $this->http()->get($this->baseUrl().'/validator/api/validationserverAPI.php', [
            'val_id'       => $valId,
            'store_id'     => (string) $this->setting('store_id'),
            'store_passwd' => (string) $this->setting('store_password'),
            'format'       => 'json',
        ]);

        if (! $validation->successful()) {
            return PaymentResult::pending($order, 'SSLCommerz validation is temporarily unavailable.', [
                'gateway' => $this->key(),
                'val_id'  => $valId,
                'verify_http_status' => $validation->status(),
            ]);
        }

        $data = (array) $validation->json();
        $status = (string) ($data['status'] ?? '');
        $tranId = (string) ($data['tran_id'] ?? '');

        $meta = [
            'gateway'        => $this->key(),
            'val_id'         => $valId,
            'gateway_status' => $status,
            'tran_id'        => $tranId,
            'last_event_at'  => now()->toIso8601String(),
        ];

        if ($tranId === '' || $tranId !== (string) $order->order_number) {
            return PaymentResult::failed($order, 'SSLCommerz returned a mismatched transaction reference.', $meta);
        }

        if (! in_array(strtoupper($status), ['VALID', 'VALIDATED'], true)) {
            return PaymentResult::failed($order, 'SSLCommerz could not validate this payment.', $meta);
        }

        if (strtoupper((string) ($data['currency'] ?? '')) !== 'BDT' || ! $this->amountMatches($order, $data['amount'] ?? null)) {
            return PaymentResult::failed($order, 'The SSLCommerz amount does not match the order total.', $meta);
        }

        $trxId = (string) ($data['bank_tran_id'] ?? $data['val_id'] ?? $valId);

        return PaymentResult::paid($order, 'SSLCommerz payment completed.', $trxId, array_merge($meta, [
            'bank_tran_id' => $data['bank_tran_id'] ?? null,
            'card_type'    => $data['card_type'] ?? null,
        ]));
    }

    private function errorMessage(Response $response): string
    {
        $data = (array) $response->json();

        return (string) ($data['failedreason'] ?? $data['error'] ?? $data['message'] ?? ('HTTP '.$response->status()));
    }
}
