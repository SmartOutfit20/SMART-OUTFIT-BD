<?php

namespace App\Services\Payments;

use App\Models\Order;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class NagadMerchantGateway extends BasePaymentGateway
{
    protected string $settingPrefix = 'pay_gateway_nagad_';

    public function key(): string
    {
        return 'nagad_merchant';
    }

    public function label(): string
    {
        return 'Nagad Merchant';
    }

    protected function requiredSettings(): array
    {
        return ['merchant_id', 'account_number', 'private_key', 'pg_public_key'];
    }

    private function baseUrl(): string
    {
        $custom = trim((string) $this->setting('base_url', ''));

        $base = $custom !== ''
            ? $custom
            : ($this->isSandbox()
                ? 'https://sandbox.mynagad.com:10060/remote-payment-gateway-1.0/api/dfs/'
                : 'https://api.mynagad.com/api/dfs/');

        return rtrim($base, '/').'/';
    }

    public function createPayment(Order $order): string
    {
        $this->requireOrder($order);

        $merchantId = (string) $this->setting('merchant_id');
        $datetime = now()->format('YmdHis');
        $challenge = Str::random(40);

        $sensitive = [
            'merchantId' => $merchantId,
            'datetime'   => $datetime,
            'orderId'    => (string) $order->order_number,
            'challenge'  => $challenge,
        ];

        $sensitiveJson = $this->encode($sensitive);

        $initialise = $this->http()->withHeaders($this->headers())->post(
            $this->baseUrl().'check-out/initialize/'.rawurlencode($merchantId).'/'.rawurlencode((string) $order->order_number),
            [
                'accountNumber' => (string) $this->setting('account_number'),
                'dateTime'      => $datetime,
                'sensitiveData' => $this->encrypt($sensitiveJson),
                'signature'     => $this->sign($sensitiveJson),
            ]
        );

        if (! $initialise->successful()) {
            $this->abort('Nagad could not initialise the payment: '.$this->errorMessage($initialise));
        }

        $initialiseData = (array) $initialise->json();
        if (empty($initialiseData['sensitiveData']) || empty($initialiseData['signature'])) {
            $this->abort('Nagad returned an incomplete initialise response.');
        }

        $plain = json_decode($this->decrypt((string) $initialiseData['sensitiveData']), true);
        $paymentReferenceId = is_array($plain) ? (string) ($plain['paymentReferenceId'] ?? '') : '';

        if ($paymentReferenceId === '') {
            $this->abort('Nagad did not return a payment reference.');
        }

        // Persist before the customer leaves so a fast callback can find the reference.
        $this->rememberSession($order, $paymentReferenceId, [
            'payment_reference_id' => $paymentReferenceId,
            'challenge'            => $plain['challenge'] ?? $challenge,
        ]);

        $completeSensitive = [
            'merchantId'   => $merchantId,
            'orderId'      => (string) $order->order_number,
            'currencyCode' => 'BDT',
            'amount'       => $this->amount($order),
            'challenge'    => $plain['challenge'] ?? $challenge,
        ];

        $completeJson = $this->encode($completeSensitive);

        $complete = $this->http()->withHeaders($this->headers())->post(
            $this->baseUrl().'check-out/complete/'.rawurlencode($paymentReferenceId),
            [
                'sensitiveData'        => $this->encrypt($completeJson),
                'signature'            => $this->sign($completeJson),
                'merchantCallbackURL'  => $this->callbackUrl($order),
            ]
        );

        if (! $complete->successful()) {
            $this->abort('Nagad could not start the checkout: '.$this->errorMessage($complete));
        }

        $completeData = (array) $complete->json();
        $redirect = (string) ($completeData['callBackUrl'] ?? $completeData['callbackUrl'] ?? '');

        if ($redirect === '') {
            $this->abort('Nagad did not return a checkout URL: '.$this->errorMessage($complete));
        }

        return $redirect;
    }

    public function handleCallback(Request $request, string $action = 'callback'): PaymentResult
    {
        $order = $request->route('order');
        $this->requireOrder($order);

        $storedRef = (string) ($order->payment_meta['payment_reference_id'] ?? '');
        $reference = (string) ($request->input('payment_ref_id')
            ?? $request->input('paymentReferenceId')
            ?? $storedRef);

        if ($reference === '') {
            return PaymentResult::failed($order, 'Nagad returned without a payment reference.');
        }

        if ($storedRef !== '' && $reference !== $storedRef) {
            return PaymentResult::failed($order, 'Nagad returned a mismatched payment reference.');
        }

        if ($order->payment_status === 'verified') {
            return PaymentResult::paid($order, 'Payment already verified.', (string) $order->payment_txn_id);
        }

        $verify = $this->http()->withHeaders($this->headers())->get(
            $this->baseUrl().'verify/payment/'.rawurlencode($reference)
        );

        if (! $verify->successful()) {
            return PaymentResult::pending($order, 'Nagad verification is temporarily unavailable.', [
                'gateway' => $this->key(),
                'payment_reference_id' => $reference,
                'verify_http_status' => $verify->status(),
            ]);
        }

        $raw = (array) $verify->json();
        $data = (array) ($raw['data'] ?? $raw);
        $status = (string) ($data['status'] ?? $raw['status'] ?? '');
        $returnedOrder = (string) ($data['orderId'] ?? $data['merchantOrderId'] ?? '');

        $meta = [
            'gateway'              => $this->key(),
            'payment_reference_id' => $reference,
            'gateway_status'       => $status,
            'last_event_at'        => now()->toIso8601String(),
        ];

        if ($returnedOrder !== '' && $returnedOrder !== (string) $order->order_number) {
            return PaymentResult::failed($order, 'Nagad returned a mismatched order reference.', $meta);
        }

        if (! $this->succeeded($status)) {
            if ($this->cancelled($status)) {
                return PaymentResult::failed($order, 'The Nagad payment was not completed.', $meta);
            }

            return PaymentResult::pending($order, 'Nagad is still confirming this payment.', $meta);
        }

        if (! $this->amountMatches($order, $data['amount'] ?? null)) {
            return PaymentResult::failed($order, 'The Nagad amount does not match the order total.', $meta);
        }

        $trxId = (string) ($data['issuerPaymentRefNo'] ?? $data['paymentReferenceId'] ?? '');

        return PaymentResult::paid($order, 'Nagad payment completed.', $trxId !== '' ? $trxId : $reference, array_merge($meta, [
            'issuer_payment_ref_no' => $trxId,
        ]));
    }

    private function headers(): array
    {
        return [
            'Content-Type'     => 'application/json',
            'X-KM-Api-Version' => 'v-0.2.0',
            'X-KM-IP-V4'       => (string) request()->ip(),
            'X-KM-Client-Type' => 'PC_WEB',
        ];
    }

    private function encode(array $payload): string
    {
        return (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
    }

    private function encrypt(string $payload): string
    {
        $key = openssl_pkey_get_public($this->normalisePem((string) $this->setting('pg_public_key'), 'PUBLIC KEY'));

        if ($key === false || ! openssl_public_encrypt($payload, $encrypted, $key, OPENSSL_PKCS1_PADDING)) {
            $this->abort('Nagad public key is invalid.');
        }

        return base64_encode($encrypted);
    }

    private function decrypt(string $payload): string
    {
        $key = openssl_pkey_get_private($this->normalisePem((string) $this->setting('private_key'), 'RSA PRIVATE KEY'));

        if ($key === false || ! openssl_private_decrypt(base64_decode($payload), $decrypted, $key, OPENSSL_PKCS1_PADDING)) {
            $this->abort('Nagad response could not be decrypted with the merchant private key.');
        }

        return $decrypted;
    }

    private function sign(string $payload): string
    {
        $key = openssl_pkey_get_private($this->normalisePem((string) $this->setting('private_key'), 'RSA PRIVATE KEY'));

        if ($key === false || ! openssl_sign($payload, $signature, $key, OPENSSL_ALGO_SHA256)) {
            $this->abort('Nagad merchant private key is invalid.');
        }

        return base64_encode($signature);
    }

    private function normalisePem(string $key, string $type): string
    {
        $key = trim($key);

        if (str_contains($key, '-----BEGIN')) {
            return $key;
        }

        $body = chunk_split(preg_replace('/\s+/', '', $key) ?? '', 64, "\n");

        return "-----BEGIN {$type}-----\n{$body}-----END {$type}-----\n";
    }

    private function errorMessage(Response $response): string
    {
        $data = (array) $response->json();

        return (string) ($data['message'] ?? $data['error'] ?? $data['reason'] ?? ('HTTP '.$response->status()));
    }
}
