<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Vendor;
use App\Models\VendorWithdrawal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class VendorController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->query('status');

        $vendors = Vendor::with('user:id,name,email,phone')
            ->withCount(['products', 'orders'])
            ->when(in_array($status, Vendor::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->latest()
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Vendor $v) => [
                'id'              => $v->id,
                'shop_name'       => $v->shop_name,
                'slug'            => $v->slug,
                'logo'            => $v->logoUrl(),
                'status'          => $v->status,
                'commission_rate' => (float) $v->commission_rate,
                'balance'         => (float) $v->balance,
                'total_earning'   => (float) $v->total_earning,
                'total_withdrawn' => (float) $v->total_withdrawn,
                'products_count'  => $v->products_count,
                'orders_count'    => $v->orders_count,
                'approved_at'     => $v->approved_at?->toIso8601String(),
                'created_at'      => $v->created_at->toIso8601String(),
                'user'            => $v->user ? [
                    'name'  => $v->user->name,
                    'email' => $v->user->email,
                    'phone' => $v->user->phone,
                ] : null,
            ]);

        return Inertia::render('Admin/Vendors/Index', [
            'vendors'    => $vendors,
            'filter'     => ['status' => $status],
            'counts'     => [
                'pending'   => Vendor::where('status', Vendor::STATUS_PENDING)->count(),
                'active'    => Vendor::where('status', Vendor::STATUS_ACTIVE)->count(),
                'suspended' => Vendor::where('status', Vendor::STATUS_SUSPENDED)->count(),
            ],
            'withdrawals' => VendorWithdrawal::with('vendor:id,shop_name')
                ->latest()
                ->paginate(10)
                ->withQueryString()
                ->through(fn (VendorWithdrawal $w) => [
                    'id'              => $w->id,
                    'amount'          => (float) $w->amount,
                    'method'          => $w->method,
                    'account_details' => $w->account_details,
                    'note'            => $w->note,
                    'status'          => $w->status,
                    'admin_note'      => $w->admin_note,
                    'created_at'      => $w->created_at->toIso8601String(),
                    'vendor'          => $w->vendor ? ['shop_name' => $w->vendor->shop_name] : null,
                ]),
        ]);
    }

    /** Approve a pending vendor (activates the shop). */
    public function approve(Vendor $vendor)
    {
        $vendor->forceFill([
            'status'          => Vendor::STATUS_ACTIVE,
            'commission_rate' => (float) $vendor->commission_rate > 0
                ? $vendor->commission_rate
                : Vendor::defaultCommissionRate(),
            'approved_at'     => now(),
            'approved_by'     => Auth::id(),
        ])->save();

        return back()->with('status', "Vendor \"{$vendor->shop_name}\" approved.");
    }

    /** Suspend an active vendor (shop hidden, portal blocked). */
    public function suspend(Vendor $vendor)
    {
        $vendor->update(['status' => Vendor::STATUS_SUSPENDED]);

        return back()->with('status', "Vendor \"{$vendor->shop_name}\" suspended.");
    }

    /** Update shop info + per-vendor commission rate. */
    public function update(Request $request, Vendor $vendor)
    {
        $data = $request->validate([
            'shop_name'       => ['sometimes', 'required', 'string', 'max:120'],
            'commission_rate' => ['sometimes', 'required', 'numeric', 'min:0', 'max:100'],
            'description'     => ['nullable', 'string', 'max:1000'],
            'phone'           => ['nullable', 'string', 'max:40'],
            'address'         => ['nullable', 'string', 'max:255'],
            'status'          => ['sometimes', 'required', Rule::in(Vendor::STATUSES)],
        ]);

        if (isset($data['status'])) {
            if ($data['status'] === Vendor::STATUS_ACTIVE && ! $vendor->approved_at) {
                $data['approved_at'] = now();
                $data['approved_by'] = Auth::id();
            }
            if ($data['status'] !== Vendor::STATUS_ACTIVE) {
                $data['approved_at'] = $vendor->approved_at;
            }
        }

        $vendor->update($data);

        return back()->with('status', "Vendor \"{$vendor->shop_name}\" updated.");
    }

    /** Admin processes a withdrawal request (approve / mark paid / reject). */
    public function processWithdrawal(Request $request, VendorWithdrawal $withdrawal)
    {
        $data = $request->validate([
            'status'      => ['required', Rule::in(['approved', 'paid', 'rejected'])],
            'admin_note'  => ['nullable', 'string', 'max:500'],
        ]);

        if ($withdrawal->status !== VendorWithdrawal::STATUS_PENDING) {
            return back()->with('error', 'This withdrawal has already been processed.');
        }

        \DB::transaction(function () use ($withdrawal, $data) {
            if ($data['status'] === 'rejected') {
                $withdrawal->vendor()->lockForUpdate()->increment('balance', $withdrawal->amount);
            }

            if ($data['status'] === 'paid') {
                $withdrawal->vendor()->lockForUpdate()->increment('total_withdrawn', $withdrawal->amount);
            }

            $withdrawal->update([
                'status'        => $data['status'],
                'admin_note'    => $data['admin_note'] ?? null,
                'processed_by'  => Auth::id(),
                'processed_at'  => now(),
            ]);
        });

        return back()->with('status', "Withdrawal #{$withdrawal->id} marked as {$data['status']}.");
    }
}
