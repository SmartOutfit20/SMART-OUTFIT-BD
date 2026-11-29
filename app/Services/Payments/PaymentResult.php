<?php

namespace App\Services\Payments;

use App\Models\Order;

final class PaymentResult
{
    public function __construct(
        public readonly Order $order,
        public readonly string $state,
        public readonly string $message,
        public readonly ?string $transactionId = null,
        public readonly array $meta = [],
    ) {
    }

    public static function paid(Order $order, string $message, ?string $transactionId = null, array $meta = []): self
    {
        return new self($order, 'paid', $message, $transactionId, $meta);
    }

    public static function failed(Order $order, string $message, array $meta = []): self
    {
        return new self($order, 'failed', $message, null, $meta);
    }

    public static function pending(Order $order, string $message, array $meta = []): self
    {
        return new self($order, 'pending', $message, null, $meta);
    }
}
