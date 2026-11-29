<?php

namespace App\Services\Payments;

use App\Models\Order;
use Illuminate\Http\Request;

interface PaymentGatewayInterface
{
    public function key(): string;

    public function label(): string;

    /** The store owner has switched the gateway on. */
    public function isEnabled(): bool;

    /** Every required credential is present. */
    public function isConfigured(): bool;

    public function isSandbox(): bool;

    /** Create a hosted checkout session and return the gateway redirect URL. */
    public function createPayment(Order $order): string;

    /** Verify a gateway return/IPN server-to-server before changing order state. */
    public function handleCallback(Request $request, string $action = 'callback'): PaymentResult;
}
