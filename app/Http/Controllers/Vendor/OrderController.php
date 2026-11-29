<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\VendorOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $vendor = Auth::user()->vendor;

        $query = VendorOrder::with('order:id,order_number,customer_name,customer_phone,status,payment_method,payment_status,created_at')
            ->where('vendor_id', $vendor->id)
            ->latest();

        $status = $request->query('status');
        if (in_array($status, VendorOrder::STATUSES, true)) {
            $query->where('status', $status);
        }

        return Inertia::render('Vendor/Orders/Index', [
            'orders' => $query->paginate(15)->withQueryString()->through(fn (VendorOrder $vo) => [
                'id'            => $vo->id,
                'status'        => $vo->status,
                'item_count'    => $vo->item_count,
                'subtotal'      => (float) $vo->subtotal,
                'commission'    => (float) $vo->commission,
                'earning'       => (float) $vo->earning,
                'created_at'    => $vo->created_at->toIso8601String(),
                'delivered_at'  => $vo->delivered_at?->toIso8601String(),
                'order_number'  => $vo->order?->order_number,
                'customer'      => $vo->order?->customer_name,
                'customer_phone'=> $vo->order?->customer_phone,
                'payment_method'=> $vo->order?->payment_method,
                'payment_status'=> $vo->order?->payment_status,
                'order_status'  => $vo->order?->status,
            ]),
            'filter' => ['status' => $status],
            'counts' => [
                'pending'    => $this->countFor($vendor->id, ['pending']),
                'processing' => $this->countFor($vendor->id, ['processing', 'shipped']),
                'delivered'  => $this->countFor($vendor->id, ['delivered']),
            ],
        ]);
    }

    public function show(VendorOrder $vendorOrder)
    {
        abort_unless($vendorOrder->vendor_id === Auth::user()->vendor->id, 404);

        $vendorOrder->load('order.items');

        $items = $vendorOrder->order->items
            ->where('vendor_id', $vendorOrder->vendor_id)
            ->map(fn ($item) => [
                'id'          => $item->id,
                'product_name'=> $item->product_name,
                'image_url'   => $item->imageUrl(),
                'variant'     => $item->variant,
                'unit_price'  => (float) $item->unit_price,
                'quantity'    => $item->quantity,
                'line_total'  => (float) $item->line_total,
            ])
            ->values();

        $order = $vendorOrder->order;

        return Inertia::render('Vendor/Orders/Show', [
            'vendorOrder' => [
                'id'              => $vendorOrder->id,
                'status'          => $vendorOrder->status,
                'item_count'      => $vendorOrder->item_count,
                'subtotal'        => (float) $vendorOrder->subtotal,
                'commission_rate' => (float) $vendorOrder->commission_rate,
                'commission'      => (float) $vendorOrder->commission,
                'earning'         => (float) $vendorOrder->earning,
                'earning_credited'=> $vendorOrder->earning_credited,
                'delivered_at'    => $vendorOrder->delivered_at?->toIso8601String(),
                'created_at'      => $vendorOrder->created_at->toIso8601String(),
            ],
            'order' => [
                'order_number'     => $order->order_number,
                'status'           => $order->status,
                'payment_method'   => $order->payment_method,
                'payment_status'   => $order->payment_status,
                'customer_name'    => $order->customer_name,
                'customer_phone'   => $order->customer_phone,
                'customer_email'   => $order->customer_email,
                'shipping_address' => $order->shipping_address,
                'city'             => $order->city,
                'delivery_note'    => $order->delivery_note,
                'created_at'       => $order->created_at->toIso8601String(),
            ],
            'items' => $items,
        ]);
    }

    /**
     * Advance the vendor sub-order: pending → processing → shipped → delivered.
     * Delivering credits the vendor earning (idempotent, transactional).
     * Cancellation stays with the platform admin (whole-order stock/coupon rules).
     */
    public function updateStatus(Request $request, VendorOrder $vendorOrder)
    {
        abort_unless($vendorOrder->vendor_id === Auth::user()->vendor->id, 404);

        $data = $request->validate([
            'status' => ['required', Rule::in([
                VendorOrder::STATUS_PROCESSING,
                VendorOrder::STATUS_SHIPPED,
                VendorOrder::STATUS_DELIVERED,
            ])],
        ]);

        $next = $data['status'];
        $current = $vendorOrder->status;

        $allowed = [
            VendorOrder::STATUS_PENDING   => [VendorOrder::STATUS_PROCESSING, VendorOrder::STATUS_SHIPPED, VendorOrder::STATUS_DELIVERED],
            VendorOrder::STATUS_PROCESSING=> [VendorOrder::STATUS_SHIPPED, VendorOrder::STATUS_DELIVERED],
            VendorOrder::STATUS_SHIPPED   => [VendorOrder::STATUS_DELIVERED],
        ];

        if (! in_array($next, $allowed[$current] ?? [], true)) {
            return back()->with('error', 'এই স্ট্যাটাসে পরিবর্তন করা যাবে না।');
        }

        DB::transaction(function () use ($vendorOrder, $next) {
            $vendorOrder->forceFill([
                'status'       => $next,
                'delivered_at' => $next === VendorOrder::STATUS_DELIVERED ? now() : $vendorOrder->delivered_at,
            ])->save();

            if ($next === VendorOrder::STATUS_DELIVERED) {
                $vendorOrder->creditEarning();
            }
        });

        return back()->with('status', 'অর্ডার স্ট্যাটাস আপডেট হয়েছে।');
    }

    private function countFor(int $vendorId, array $statuses): int
    {
        return VendorOrder::where('vendor_id', $vendorId)->whereIn('status', $statuses)->count();
    }
}
