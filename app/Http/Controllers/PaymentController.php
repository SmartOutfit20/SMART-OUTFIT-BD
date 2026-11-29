<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentGatewayManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class PaymentController extends Controller
{
    public function start(Request $request, Order $order, PaymentGatewayManager $gateways)
    {
        $this->ensureToken($request, $order);

        abort_unless($order->isGatewayPayment(), 404);
        abort_unless($gateways->has($order->payment_method), 404);

        if ($order->payment_status === 'verified') {
            return redirect()->route('payment.status', $this->routeParams($order));
        }

        $driver = $gateways->driver($order->payment_method);

        if (! $driver->isEnabled() || ! $driver->isConfigured()) {
            return redirect()
                ->route('payment.status', $this->routeParams($order))
                ->with('error', 'This payment method is not available right now. Please choose another method.');
        }

        try {
            $url = $driver->createPayment($order);
        } catch (PaymentGatewayException $e) {
            Log::warning('Payment gateway start failed', [
                'order'   => $order->order_number,
                'gateway' => $order->payment_method,
                'error'   => $e->getMessage(),
            ]);

            return redirect()
                ->route('payment.status', $this->routeParams($order))
                ->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Payment gateway start crashed', [
                'order'   => $order->order_number,
                'gateway' => $order->payment_method,
                'error'   => $e->getMessage(),
            ]);

            return redirect()
                ->route('payment.status', $this->routeParams($order))
                ->with('error', 'We could not reach the payment gateway. Please try again.');
        }

        return redirect()->away($url);
    }

    public function status(Request $request, Order $order, PaymentGatewayManager $gateways)
    {
        $this->ensureToken($request, $order);

        $order->loadMissing('items');

        $gateway = collect($gateways->checkoutMethods())
            ->firstWhere('key', $order->payment_method);

        if (! $gateway && $order->isGatewayPayment()) {
            $definition = $gateways->definition($order->payment_method);
            $gateway = [
                'key'   => $order->payment_method,
                'label' => $definition['label'],
                'short' => $definition['short'],
                'brand' => $definition['brand'],
                'color' => $definition['color'],
                'logo'  => $definition['logo'],
                'sandbox' => $gateways->driver($order->payment_method)->isSandbox(),
            ];
        }

        return Inertia::render('Storefront/PaymentStatus', [
            'order' => [
                'order_number'         => $order->order_number,
                'customer_name'        => $order->customer_name,
                'customer_phone'       => $order->customer_phone,
                'payment_method'       => $order->payment_method,
                'payment_method_label' => $order->paymentMethodLabel(),
                'payment_status'       => $order->payment_status,
                'status'               => $order->status,
                'total'                => (float) $order->total,
                'created_at_formatted' => $order->created_at?->format('d M Y, h:i A'),
                'paid_at_formatted'    => $order->paid_at?->format('d M Y, h:i A'),
                'payment_txn_id'       => $order->payment_txn_id,
                'gateway_txn_id'       => $order->payment_meta['trx_id']
                    ?? $order->payment_meta['bank_tran_id']
                    ?? $order->payment_meta['issuer_payment_ref_no']
                    ?? null,
            ],
            'downloads' => $order->customerDownloads(),
            'gateway'  => $gateway,
            'token'    => $order->confirmation_token,
            'retryUrl' => $order->isGatewayPayment()
                ? route('payment.start', $this->routeParams($order))
                : null,
            'orderUrl' => route('order.confirmation', $this->routeParams($order)),
        ]);
    }

    public function callback(
        Request $request,
        string $gateway,
        string $action,
        Order $order,
        PaymentGatewayManager $gateways,
    ) {
        abort_unless($gateways->has($gateway), 404);

        try {
            $result = $gateways->driver($gateway)->handleCallback($request, $action);
        } catch (PaymentGatewayException $e) {
            Log::warning('Payment callback verification failed', [
                'order'   => $order->order_number,
                'gateway' => $gateway,
                'action'  => $action,
                'error'   => $e->getMessage(),
            ]);

            return $this->finish($request, $order, 'error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Payment callback crashed', [
                'order'   => $order->order_number,
                'gateway' => $gateway,
                'action'  => $action,
                'error'   => $e->getMessage(),
            ]);

            return $this->finish($request, $order, 'error', 'We could not verify this payment yet. Please check your order status shortly.');
        }

        if ($result->state === 'paid') {
            $changed = $result->order->markPaymentVerified($result->transactionId, $result->meta);

            if ($changed) {
                $this->notifyPaid($result->order);
            }

            return $this->finish($request, $result->order, 'status', $result->message, 'paid');
        }

        if ($result->state === 'failed') {
            $result->order->markPaymentRejected($result->meta);

            return $this->finish($request, $result->order, 'error', $result->message, 'failed');
        }

        $result->order->forceFill([
            'payment_meta' => array_merge((array) ($result->order->payment_meta ?? []), $result->meta),
        ])->save();

        return $this->finish($request, $result->order, 'status', $result->message, 'pending');
    }

    private function notifyPaid(Order $order): void
    {
        $order->loadMissing('items');

        notify_admins(
            'Payment confirmed · '.$order->order_number,
            setting('currency_symbol', '৳').number_format((float) $order->total, 2).' verified via '.strtoupper((string) $order->payment_method).'.',
            'success',
            route('admin.orders.show', $order),
        );

        send_order_email(
            $order,
            'emails.order_verified',
            'Payment confirmed — '.$order->order_number.' | '.site_name()
        );

        try {
            \App\Services\TelegramService::sendOrderVerifiedNotification($order);
        } catch (\Throwable $e) {
            Log::warning('Telegram order verified notification failed: '.$e->getMessage());
        }
    }

    private function finish(Request $request, Order $order, string $flashKey, string $message, ?string $state = null)
    {
        $params = $this->routeParams($order);

        if ($request->wantsJson()) {
            return response()->json([
                'status'     => $state ?? $flashKey,
                'message'    => $message,
                'order'      => $order->order_number,
                'status_url' => route('payment.status', $params),
            ]);
        }

        return redirect()
            ->route('payment.status', $params)
            ->with($flashKey, $message);
    }

    private function routeParams(Order $order): array
    {
        return [
            'order' => $order->order_number,
            'token' => $order->confirmation_token,
        ];
    }

    private function ensureToken(Request $request, Order $order): void
    {
        $token = (string) $request->query('token', '');

        abort_unless(
            $token !== '' && hash_equals((string) $order->confirmation_token, $token),
            403
        );
    }
}
