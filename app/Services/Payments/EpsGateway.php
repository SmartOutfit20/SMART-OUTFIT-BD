<?php

namespace App\Services\Payments;

use App\Models\Order;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class EpsGateway extends BasePaymentGateway
{
    protected string $settingPrefix = 'pay_gateway_eps_';

    public function key(): string
    {
        return 'eps';
    }

    public function label(): string
    {
        return 'EPS';
    }

    protected function requiredSettings(): array
    {
        return ['username', 'password', 'device_type_id', 'hash_key', 'merchant_id', 'store_id'];
    }

    private function baseUrl(): string
    {
        return $this->isSandbox()
            ? 'https://sandboxpgapi.eps.com.bd'
            : 'https://pgapi.eps.com.bd';
    }

    public function createPayment(Order $order): string
    {
        $this->requireOrder($order);

        $order->loadMissing('items');

        $token = $this->token();
        $merchantTransactionId = 'EPS'.$order->order_number.now()->format('ymdHis').Str::upper(Str::random(3));

        $payload = [
            'deviceTypeId'          => (string) $this->setting('device_type_id'),
            'merchantId'            => (string) $this->setting('merchant_id'),
            'storeId'               => (string) $this->setting('store_id'),
            'transactionTypeId'     => 1,
            'financialEntityId'     => 0,
            'version'               => '1',
            'transactionDate'       => now()->toIso8601String(),
            'transitionStatusId'    => 0,
            'valueD'                => '',
            'merchantTransactionId' => $merchantTransactionId,
            'totalAmount'           => $this->amount($order),
            'currency'              => 'BDT',
            'ipAddress'             => (string) request()->ip(),
            'CustomerOrderId'       => (string) $order->order_number,
            'successUrl'            => $this->callbackUrl($order, 'success'),
            'failUrl'               => $this->callbackUrl($order, 'fail'),
            'cancelUrl'             => $this->callbackUrl($order, 'cancel'),
            'customerName'          => (string) $order->customer_name,
            'customerEmail'         => (string) ($order->customer_email ?: config('mail.from.address', 'customer@example.com')),
            'customerAddress'       => (string) $order->shipping_address,
            'customerAddress2'      => '',
            'customerCity'          => (string) $order->city,
            'customerState'         => (string) $order->city,
            'customerPostcode'      => (string) ($order->postal_code ?: '1000'),
            'customerCountry'       => 'Bangladesh',
            'customerPhone'         => (string) $order->customer_phone,
            'shipmentName'          => (string) $order->customer_name,
            'shipmentAddress'       => (string) $order->shipping_address,
            'shipmentAddress2'      => '',
            'shipmentCity'          => (string) $order->city,
            'shipmentState'         => (string) $order->city,
            'shipmentPostcode'      => (string) ($order->postal_code ?: '1000'),
            'shipmentCountry'       => 'Bangladesh',
            'shippingMethod'        => 'Home Delivery',
            'noOfItem'              => (string) $order->items->sum('quantity'),
            'productName'           => $order->items->pluck('product_name')->implode(', '),
            'productProfile'        => 'ecommerce',
            'productCategory'       => 'ecommerce',
            'valueA'                => (string) $order->confirmation_token,
            'ProductList'           => $order->items->map(fn ($item) => [
                'ProductName'     => (string) $item->product_name,
                'NoOfItem'        => (string) $item->quantity,
                'ProductProfile'  => (string) $item->product_id,
                'ProductCategory' => 'ecommerce',
                'ProductPrice'    => number_format((float) $item->line_total, 2, '.', ''),
            ])->values()->all(),
        ];

        $response = $this->http()->withHeaders([
            'x-hash'        => $this->hash($merchantTransactionId),
            'Authorization' => 'Bearer '.$token,
            'Content-Type'  => 'application/json',
        ])->post($this->baseUrl().'/v1/EPSEngine/InitializeEPS', $payload);

        $data = (array) $response->json();
        $redirect = (string) $this->value($data, ['RedirectURL', 'redirectURL', 'redirectUrl']);

        if (! $response->successful() || $redirect === '') {
            $this->abort('EPS could not create the payment: '.$this->errorMessage($response));
        }

        $this->rememberSession($order, $merchantTransactionId, [
            'merchant_transaction_id' => $merchantTransactionId,
            'eps_transaction_id'      => $this->value($data, ['EPSTransactionId', 'epsTransactionId']),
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

        $merchantTransactionId = (string) (
            $request->input('MerchantTransactionId')
            ?: $order->payment_txn_id
            ?: ($order->payment_meta['merchant_transaction_id'] ?? '')
        );

        if ($merchantTransactionId === '') {
            return PaymentResult::failed($order, 'EPS returned without a merchant transaction ID.');
        }

        if ((string) $order->payment_txn_id !== '' && $merchantTransactionId !== (string) $order->payment_txn_id) {
            return PaymentResult::failed($order, 'EPS returned a mismatched transaction reference.');
        }

        $status = $this->checkStatus($merchantTransactionId);
        $gatewayStatus = (string) $this->value($status, ['Status', 'status', 'TransactionStatus', 'transactionStatus']);
        $amount = $this->value($status, ['Amount', 'amount', 'TotalAmount', 'totalAmount', 'TransactionAmount', 'transactionAmount']);
        $trxId = (string) $this->value($status, ['EPSTransactionId', 'epsTransactionId', 'TransactionId', 'transactionId']);

        $meta = [
            'gateway'                 => $this->key(),
            'merchant_transaction_id' => $merchantTransactionId,
            'gateway_status'          => $gatewayStatus,
            'callback_action'         => $action,
            'last_event_at'           => now()->toIso8601String(),
        ];

        if ($gatewayStatus === '') {
            return PaymentResult::pending($order, 'EPS is still confirming this payment.', $meta);
        }

        if ($this->cancelled($gatewayStatus) || in_array($action, ['fail', 'cancel'], true)) {
            return PaymentResult::failed($order, $action === 'cancel'
                ? 'The EPS payment was cancelled.'
                : 'The EPS payment was not completed.', $meta);
        }

        if (! $this->succeeded($gatewayStatus)) {
            return PaymentResult::pending($order, 'EPS is still confirming this payment.', $meta);
        }

        if ($amount === null || ! $this->amountMatches($order, $amount)) {
            return PaymentResult::pending($order, 'EPS did not confirm the order amount yet.', $meta);
        }

        return PaymentResult::paid($order, 'EPS payment completed.', $trxId !== '' ? $trxId : $merchantTransactionId, $meta);
    }

    private function token(): string
    {
        $response = $this->http()->withHeaders([
            'x-hash'       => $this->hash((string) $this->setting('username')),
            'Content-Type' => 'application/json',
        ])->post($this->baseUrl().'/v1/Auth/GetToken', [
            'userName' => (string) $this->setting('username'),
            'password' => (string) $this->setting('password'),
        ]);

        $data = (array) $response->json();
        $token = (string) ($data['token'] ?? '');

        if (! $response->successful() || $token === '') {
            $this->abort('EPS authentication failed: '.$this->errorMessage($response));
        }

        return $token;
    }

    private function checkStatus(string $merchantTransactionId): array
    {
        $token = $this->token();

        $response = $this->http()->withHeaders([
            'x-hash'        => $this->hash($merchantTransactionId),
            'Authorization' => 'Bearer '.$token,
            'Content-Type'  => 'application/json',
        ])->get($this->baseUrl().'/v1/EPSEngine/CheckMerchantTransactionStatus', [
            'merchantTransactionId' => $merchantTransactionId,
        ]);

        if (! $response->successful()) {
            return [];
        }

        $data = (array) $response->json();

        return (array) ($data['data'] ?? $data);
    }

    private function hash(string $payload): string
    {
        return base64_encode(hash_hmac('sha512', $payload, (string) $this->setting('hash_key'), true));
    }

    private function value(array $data, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
                return $data[$key];
            }
        }

        return null;
    }

    private function errorMessage(Response $response): string
    {
        $data = (array) $response->json();

        return (string) ($this->value($data, ['ErrorMessage', 'errorMessage', 'Message', 'message'])
            ?? ('HTTP '.$response->status()));
    }
}
