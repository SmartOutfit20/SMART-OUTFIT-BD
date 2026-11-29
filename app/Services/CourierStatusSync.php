<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CourierStatusSync
{
    public function __construct(protected CourierManagerService $couriers) {}

    /**
     * Ask the courier for the latest parcel status and, when it is delivered
     * or cancelled, move the order to the same status.
     */
    public function syncOrder(Order $order, bool $force = false): bool
    {
        $code = $order->courier_consignment_id ?: $order->courier_tracking_code;
        if (! $order->courier_provider || ! $code) {
            return false;
        }

        if (! $force && in_array($order->status, ['delivered', 'cancelled'], true)) {
            return false;
        }

        if (! $this->providerConfigured((string) $order->courier_provider)) {
            return false;
        }

        $cacheKey = 'courier-status-sync:'.$order->id;
        if (! $force && ! Cache::add($cacheKey, 1, now()->addMinutes(8))) {
            return false;
        }

        try {
            $result = $this->couriers->resolve($order->courier_provider)->checkStatus((string) $code);
        } catch (\Throwable $e) {
            Log::warning('[Courier] status check failed', [
                'order' => $order->order_number,
                'provider' => $order->courier_provider,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        if (($result['ok'] ?? false) !== true) {
            return false;
        }

        return $this->apply($order, (string) ($result['courier_status'] ?? ''));
    }

    /** Refresh open parcels. Returns how many order statuses actually changed. */
    public function syncOpen(int $limit = 20, bool $force = false): int
    {
        $updated = 0;

        $orders = Order::query()
            ->whereNotNull('courier_provider')
            ->where(function ($query) {
                $query->whereNotNull('courier_consignment_id')
                    ->orWhereNotNull('courier_tracking_code');
            })
            ->whereNotIn('status', ['delivered', 'cancelled'])
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($orders as $order) {
            if ($this->syncOrder($order, $force)) {
                $updated++;
            }
        }

        return $updated;
    }

    public function findOrder(string $trackingCode, ?string $invoice = null): ?Order
    {
        $order = Order::query()
            ->where(function ($query) use ($trackingCode) {
                $query->where('courier_tracking_code', $trackingCode)
                    ->orWhere('courier_consignment_id', $trackingCode);
            })
            ->first();

        if (! $order && $invoice) {
            $order = Order::query()->where('order_number', $invoice)->first();
        }

        return $order;
    }

    /** Apply a courier status string. True when the shop order status changes. */
    public function apply(Order $order, string $courierStatus): bool
    {
        $courierStatus = trim($courierStatus);
        if ($courierStatus === '' || strtolower($courierStatus) === 'unknown') {
            return false;
        }

        return DB::transaction(function () use ($order, $courierStatus) {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->first();
            if (! $locked) {
                return false;
            }

            $mapped = self::mapOrderStatus($courierStatus);
            $statusChanged = $mapped !== null && $mapped !== $locked->status;

            $locked->courier_status = $courierStatus;

            if ($statusChanged && $mapped === 'cancelled' && $locked->shouldRestoreStockOnCancel()) {
                $locked->restoreStock();
                $locked->releaseCoupon();
            }

            if ($statusChanged) {
                $locked->status = $mapped;
            }

            $locked->save();

            return $statusChanged;
        });
    }

    public static function mapOrderStatus(string $courierStatus): ?string
    {
        $status = strtolower(trim($courierStatus));
        $status = str_replace(['-', ' '], '_', $status);

        if ($status === '' || str_contains($status, 'approval') || str_contains($status, 'pending')) {
            return null;
        }

        if ($status === 'delivered' || $status === 'partial_delivered' || $status === 'partial_delivery' || str_ends_with($status, '_delivered')) {
            return 'delivered';
        }

        if (
            in_array($status, ['cancelled', 'canceled', 'cancel', 'returned', 'return', 'paid_return', 'pickup_cancelled', 'delivery_failed'], true)
            || str_contains($status, 'cancel')
            || str_contains($status, 'return')
        ) {
            return 'cancelled';
        }

        return null;
    }

    protected function providerConfigured(string $provider): bool
    {
        return match (strtolower($provider)) {
            'steadfast' => filled(setting('steadfast_api_key') ?: config('services.steadfast.api_key'))
                && filled(setting('steadfast_secret_key') ?: config('services.steadfast.secret_key')),
            'pathao' => filled(setting('pathao_client_id') ?: config('services.pathao.client_id'))
                && filled(setting('pathao_client_secret') ?: config('services.pathao.client_secret'))
                && filled(setting('pathao_username') ?: config('services.pathao.username'))
                && filled(setting('pathao_password') ?: config('services.pathao.password')),
            'redx' => filled(setting('redx_api_token') ?: config('services.redx.api_token')),
            default => false,
        };
    }
}
