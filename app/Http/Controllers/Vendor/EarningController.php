<?php

namespace App\Http\Controllers\Vendor;

use App\Http\Controllers\Controller;
use App\Models\Vendor;
use App\Models\VendorOrder;
use App\Models\VendorWithdrawal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class EarningController extends Controller
{
    public function index()
    {
        $vendor = Auth::user()->vendor;

        $earnings = VendorOrder::where('vendor_id', $vendor->id)
            ->where('earning_credited', true)
            ->latest()
            ->paginate(15)
            ->through(fn (VendorOrder $vo) => [
                'id'           => $vo->id,
                'order_number' => $vo->order?->order_number,
                'subtotal'     => (float) $vo->subtotal,
                'commission'   => (float) $vo->commission,
                'earning'      => (float) $vo->earning,
                'delivered_at' => $vo->delivered_at?->toIso8601String(),
                'created_at'   => $vo->created_at->toIso8601String(),
            ]);

        $pendingEarnings = VendorOrder::where('vendor_id', $vendor->id)
            ->where('status', VendorOrder::STATUS_DELIVERED)
            ->where('earning_credited', false)
            ->sum('earning');

        $withdrawals = VendorWithdrawal::where('vendor_id', $vendor->id)
            ->latest()
            ->limit(20)
            ->get()
            ->map(fn (VendorWithdrawal $w) => [
                'id'              => $w->id,
                'amount'          => (float) $w->amount,
                'method'          => $w->method,
                'account_details' => $w->account_details,
                'note'            => $w->note,
                'status'          => $w->status,
                'admin_note'      => $w->admin_note,
                'created_at'      => $w->created_at->toIso8601String(),
            ]);

        return Inertia::render('Vendor/Earnings', [
            'stats' => [
                'balance'          => (float) $vendor->balance,
                'total_earning'    => (float) $vendor->total_earning,
                'total_withdrawn'  => (float) $vendor->total_withdrawn,
                'pending_earnings' => (float) $pendingEarnings,
                'commission_rate'  => (float) $vendor->commission_rate,
            ],
            'earnings'    => $earnings,
            'withdrawals' => $withdrawals,
        ]);
    }

    /** Request a payout: balance is held immediately; admin pays or refunds. */
    public function storeWithdrawal(Request $request)
    {
        $vendor = Auth::user()->vendor;

        $data = $request->validate([
            'amount'          => ['required', 'numeric', 'min:100'],
            'method'          => ['required', Rule::in(VendorWithdrawal::METHODS)],
            'account_details' => ['required', 'string', 'max:120'],
            'note'            => ['nullable', 'string', 'max:255'],
        ]);

        if (VendorWithdrawal::where('vendor_id', $vendor->id)->where('status', VendorWithdrawal::STATUS_PENDING)->exists()) {
            return back()->with('error', 'আপনার একটি উইথড্র অনুরোধ ইতিমধ্যে বিচারাধীন আছে।');
        }

        try {
            DB::transaction(function () use ($vendor, $data) {
                $locked = Vendor::where('id', $vendor->id)->lockForUpdate()->first();

                if ((float) $locked->balance < (float) $data['amount']) {
                    throw new \RuntimeException('পর্যাপ্ত ব্যালেন্স নেই।');
                }

                $locked->decrement('balance', $data['amount']);

                VendorWithdrawal::create([
                    'vendor_id'       => $locked->id,
                    'amount'          => $data['amount'],
                    'method'          => $data['method'],
                    'account_details' => $data['account_details'],
                    'note'            => $data['note'] ?? null,
                    'status'          => VendorWithdrawal::STATUS_PENDING,
                ]);
            });
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        return back()->with('status', 'উইথড্র অনুরোধ জমা হয়েছে। অ্যাডমিন অনুমোদন করলে পেমেন্ট হবে।');
    }
}
