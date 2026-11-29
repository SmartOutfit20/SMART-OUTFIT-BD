<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\VendorOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class PortalController extends Controller
{
    public function dashboard(Request $request)
    {
        $vendor = Auth::user()->vendor;

        $orders = VendorOrder::where('vendor_id', $vendor->id);

        $stats = [
            'products'       => $vendor->products()->count(),
            'pending_orders' => (clone $orders)->where('status', VendorOrder::STATUS_PENDING)->count(),
            'processing'     => (clone $orders)->whereIn('status', [VendorOrder::STATUS_PROCESSING, VendorOrder::STATUS_SHIPPED])->count(),
            'delivered'      => (clone $orders)->where('status', VendorOrder::STATUS_DELIVERED)->count(),
            'balance'        => (float) $vendor->balance,
            'total_earning'  => (float) $vendor->total_earning,
            'low_stock'      => $vendor->products()->where('stock_quantity', '<=', 5)->count(),
        ];

        $recent = VendorOrder::with('order:id,order_number,customer_name,customer_phone,status,created_at')
            ->where('vendor_id', $vendor->id)
            ->latest()
            ->limit(8)
            ->get()
            ->map(fn (VendorOrder $vo) => [
                'id'           => $vo->id,
                'status'       => $vo->status,
                'item_count'   => $vo->item_count,
                'subtotal'     => (float) $vo->subtotal,
                'earning'      => (float) $vo->earning,
                'created_at'   => $vo->created_at->toIso8601String(),
                'order_number' => $vo->order?->order_number,
                'customer'     => $vo->order?->customer_name,
            ]);

        return Inertia::render('Vendor/Dashboard', [
            'stats'  => $stats,
            'recent' => $recent,
        ]);
    }
}
