<?php

namespace App\Services\Payments;

use App\Models\Order;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

abstract class BasePaymentGateway implements PaymentGatewayInterface
{
    protected string $settingPrefix = '';

    abstract protected function requiredSettings(): array;

    public function isEnabled(): bool
    {
        return (string) setting($this->settingPrefix.'enabled', '0') === '1';
    }

    public function isSandbox(): bool
    {
        return (string) setting($this->settingPrefix.'mode', 'sandbox') !== 'live';
    }

    public function isConfigured(): bool
    {
        foreach ($this->requiredSettings() as $key) {
            if (trim((string) setting($this->settingPrefix.$key, '')) === '') {
                return false;
            }
        }

        return true;
    }

    public function isAvailable(): bool
    {
        return $this->isEnabled() && $this->isConfigured();
    }

    protected function setting(string $key, mixed $default = null): mixed
    {
        return setting($this->settingPrefix.$key, $default);
    }

    protected function amount(Order $order): string
    {
        return number_format((float) $order->total, 2, '.', '');
    }

    protected function http(int $timeout = 30): PendingRequest
    {
        return Http::timeout($timeout)->acceptJson();
    }

    protected function callbackUrl(Order $order, string $action = 'callback'): string
    {
        return route('payment.callback', [
            'gateway' => $this->key(),
            'action'  => $action,
            'order'   => $order->order_number,
        ]);
    }

    protected function amountMatches(Order $order, mixed $amount): bool
    {
        if ($amount === null || $amount === '') {
            return false;
        }

        return abs((float) $order->total - (float) $amount) < 0.01;
    }

    /** Persist the merchant reference + gateway metadata before redirecting away. */
    protected function rememberSession(Order $order, string $merchantReference, array $meta = []): void
    {
        $order->forceFill([
            'payment_txn_id' => $merchantReference,
            'payment_meta'   => array_merge((array) ($order->payment_meta ?? []), [
                'gateway'      => $this->key(),
                'mode'         => $this->isSandbox() ? 'sandbox' : 'live',
                'merchant_ref' => $merchantReference,
                'updated_at'   => now()->toIso8601String(),
            ], $meta),
        ])->save();
    }

    protected function recordMeta(Order $order, array $meta): void
    {
        $order->forceFill([
            'payment_meta' => array_merge((array) ($order->payment_meta ?? []), $meta),
        ])->save();
    }

    /** Throw a gateway-agnostic exception with a readable message. */
    protected function abort(string $message): never
    {
        throw new PaymentGatewayException($message);
    }

    protected function requireOrder(Order $order): Order
    {
        if ($order->payment_method !== $this->key()) {
            $this->abort('This order was not created with '.$this->label().'.');
        }

        return $order;
    }

    protected function statusLower(mixed $status): string
    {
        return strtolower(trim((string) $status));
    }

    protected function succeeded(mixed $status): bool
    {
        return in_array($this->statusLower($status), ['success', 'successful', 'completed', 'complete', 'paid', 'valid', 'validated'], true);
    }

    protected function cancelled(mixed $status): bool
    {
        return in_array($this->statusLower($status), ['cancel', 'cancelled', 'canceled', 'fail', 'failed', 'failure', 'declined', 'rejected', 'expired'], true);
    }
}
