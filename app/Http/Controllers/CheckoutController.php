<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\BlockedIp;
use App\Models\BlockedDevice;
use App\Models\BlockedPhone;
use App\Services\CartService;
use App\Services\CouponService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use App\Support\BdPhoneValidator;
use App\Services\BdCourierService;
use App\Services\Payments\PaymentGatewayManager;

class CheckoutController extends Controller
{
    public function __construct(
        private CartService $cart,
        private CouponService $coupons,
        private PaymentGatewayManager $gateways,
    ) {}

    public function show()
    {
        $items = $this->cart->items();
        if ($items->isEmpty()) {
            return redirect()->route('cart.index')->with('status', 'Your cart is empty.');
        }

        $subtotal = $this->cart->subtotal();
        $coupon   = $this->coupons->summary($subtotal);
        $zone     = old('shipping_zone', 'inside_dhaka');
        $isFreeShipping = $items->isNotEmpty() && $items->every(
            fn ($item) => (bool) ($item->product?->is_free_shipping ?? false) || (bool) ($item->product?->is_digital ?? false)
        );
        $totals   = $this->orderTotals($subtotal, $coupon['discount'], $zone, $isFreeShipping);

        return Inertia::render('Storefront/Checkout', [
            'items'          => $items,
            'subtotal'       => $subtotal,
            'isFreeShipping' => $isFreeShipping,
            'shipInside'     => $isFreeShipping ? 0.0 : (float) setting('shipping_inside_dhaka', 60),
            'shipOutside'    => $isFreeShipping ? 0.0 : (float) setting('shipping_outside_dhaka', 120),
            'taxPercent'     => (float) setting('tax_percent', 0),
            'user'           => Auth::user(),
            'couponCode'     => $coupon['code'],
            'discount'       => $coupon['discount'],
            'totals'         => $totals,
            'paySettings'    => [
                'cod_enabled' => (string) setting('pay_cod_enabled', '1') === '1',
                'bkash_enabled' => (string) setting('pay_bkash_enabled', '1') === '1',
                'nagad_enabled' => (string) setting('pay_nagad_enabled', '1') === '1',
                'rocket_enabled' => (string) setting('pay_rocket_enabled', '1') === '1',
                'bkash_number' => setting('bkash_number'),
                'nagad_number' => setting('nagad_number'),
                'rocket_number' => setting('rocket_number'),
                'gateways' => $this->gateways->checkoutMethods(),
            ],
        ]);
    }

    public function applyCoupon(Request $request)
    {
        $items = $this->cart->items();
        if ($items->isEmpty()) {
            return redirect()->route('cart.index');
        }

        $request->validate(['code' => ['required', 'string', 'max:40']]);

        $result = $this->coupons->apply($request->input('code'), $this->cart->subtotal());

        return $result['ok']
            ? redirect()->route('checkout.show')->with('status', $result['message'])
            : redirect()->route('checkout.show')->withInput()->withErrors(['coupon' => $result['message']]);
    }

    public function removeCoupon()
    {
        $this->coupons->remove();

        return redirect()->route('checkout.show')->with('status', 'Coupon removed.');
    }

    public function store(Request $request)
    {
        $items = $this->cart->items();
        if ($items->isEmpty()) {
            return redirect()->route('cart.index')->with('status', 'Your cart is empty.');
        }

        $validated = $request->validate([
            'customer_name'   => ['required', 'string', 'max:120'],
            'customer_phone'  => ['required', 'string', 'max:20'],
            'customer_email'  => ['nullable', 'email', 'max:120'],
            'shipping_address'=> ['required', 'string', 'max:255'],
            'city'            => ['nullable', 'string', 'max:80'],
            'postal_code'     => ['nullable', 'string', 'max:20'],
            'shipping_zone'   => ['required', Rule::in(['inside_dhaka', 'outside_dhaka'])],
            'payment_method'  => ['required', Rule::in(array_merge($this->availablePaymentMethods(), array_keys($this->gateways->available())))],
            'payment_sender_number' => ['nullable', 'string', 'max:40', Rule::requiredIf(fn () => in_array($request->payment_method, ['bkash', 'nagad', 'rocket'], true))],
            'payment_txn_id'  => ['nullable', 'string', 'max:60', Rule::requiredIf(fn () => in_array($request->payment_method, ['bkash', 'nagad', 'rocket'], true))],
            'delivery_note'   => ['nullable', 'string', 'max:500'],
        ]);

        // ─── Always enforce: must be at least a plausible BD number format ────
        // Full smart validation is done by the Fake Order Guard below.
        // This basic check just ensures the phone field isn't completely empty garbage.
        $rawPhone = trim((string) ($validated['customer_phone'] ?? ''));
        if (! preg_match('/^[\+\d][\d\s\-]{7,19}$/', $rawPhone)) {
            return back()->withInput()->withErrors([
                'customer_phone' => 'একটি সঠিক ফোন নম্বর দিন। বাংলাদেশী নম্বর হতে হবে (যেমন: 01712345678)।',
            ]);
        }

        $clientIp   = $request->ip();
        $userAgent  = $request->userAgent() ?? '';
        $deviceHash = hash('sha256', $userAgent);

        // ─── Fake Order Guard ─────────────────────────────────────────────────
        $fogEnabled = (string) setting('fog_enabled', '1') === '1';

        if ($fogEnabled) {
            // 1. IP Block
            if ((string) setting('fog_ip_block_enabled', '1') === '1') {
                if (BlockedIp::where('ip_address', $clientIp)->exists()) {
                    return back()->withInput()->withErrors([
                        'cart' => 'আপনার ডিভাইস/আইপি সাময়িকভাবে ব্লক করা হয়েছে। সন্দেহজনক কার্যক্রমের কারণে অর্ডার দেওয়া যাচ্ছে না।',
                    ]);
                }
            }

            // 2. Device Fingerprint Block
            if ((string) setting('fog_device_block_enabled', '1') === '1') {
                if (BlockedDevice::where('device_hash', $deviceHash)->exists()) {
                    return back()->withInput()->withErrors([
                        'cart' => 'আপনার ডিভাইস ব্লক করা হয়েছে। অর্ডার দেওয়া সম্ভব নয়।',
                    ]);
                }
            }

            // 3. Phone Number Block
            if ((string) setting('fog_phone_block_enabled', '1') === '1') {
                $phone = $validated['customer_phone'] ?? '';
                // Check normalized form too (with/without +88 prefix)
                $phoneNorm = BdPhoneValidator::normalize($phone);
                if ($phone && (
                    BlockedPhone::where('phone', $phone)->exists() ||
                    BlockedPhone::where('phone', $phoneNorm)->exists()
                )) {
                    return back()->withInput()->withErrors([
                        'customer_phone' => 'এই ফোন নম্বর থেকে অর্ডার দেওয়া ব্লক করা হয়েছে।',
                    ]);
                }
            }

            // 4. Fake/Invalid BD Number Block
            if ((string) setting('fog_fake_number_block_enabled', '1') === '1') {
                $phone = $validated['customer_phone'] ?? '';
                if ($phone) {
                    if (! BdPhoneValidator::isValid($phone)) {
                        return back()->withInput()->withErrors([
                            'customer_phone' => 'অনুগ্রহ করে একটি সঠিক বাংলাদেশী ফোন নম্বর দিন (01X-XXXXXXXX)।',
                        ]);
                    }
                    if (BdPhoneValidator::isFake($phone)) {
                        return back()->withInput()->withErrors([
                            'customer_phone' => 'এই ফোন নম্বরটি বৈধ মনে হচ্ছে না। সঠিক নম্বর দিয়ে আবার চেষ্টা করুন।',
                        ]);
                    }
                }
            }

            // 5. Max total orders per phone
            $maxOrdersPerPhone = (int) setting('fog_max_orders_per_phone', 0);
            if ($maxOrdersPerPhone > 0 && ! empty($validated['customer_phone'])) {
                $phoneNorm = BdPhoneValidator::normalize($validated['customer_phone']);
                $totalByPhone = Order::where(function($q) use ($validated, $phoneNorm) {
                    $q->where('customer_phone', $validated['customer_phone'])
                      ->orWhere('customer_phone', $phoneNorm);
                })->count();
                if ($totalByPhone >= $maxOrdersPerPhone) {
                    return back()->withInput()->withErrors([
                        'customer_phone' => "এই নম্বর থেকে সর্বোচ্চ {$maxOrdersPerPhone}টি অর্ডার করা যাবে।",
                    ]);
                }
            }

            // 6. IP Cooldown Timer
            $ipCooldown = (int) setting('fog_ip_cooldown_minutes', setting('fraud_order_time_limit_minutes', 0));
            if ($ipCooldown > 0) {
                $recentByIp = Order::where('ip_address', $clientIp)
                    ->where('created_at', '>=', now()->subMinutes($ipCooldown))
                    ->exists();
                if ($recentByIp) {
                    return back()->withInput()->withErrors([
                        'cart' => "আপনি ইতিমধ্যে একটি অর্ডার দিয়েছেন। পরবর্তী অর্ডারের জন্য {$ipCooldown} মিনিট অপেক্ষা করুন।",
                    ]);
                }
            }

            // 7. Phone Cooldown Timer
            $phoneCooldown = (int) setting('fog_phone_cooldown_minutes', 0);
            if ($phoneCooldown > 0 && ! empty($validated['customer_phone'])) {
                $recentByPhone = Order::where('customer_phone', $validated['customer_phone'])
                    ->where('created_at', '>=', now()->subMinutes($phoneCooldown))
                    ->exists();
                if ($recentByPhone) {
                    return back()->withInput()->withErrors([
                        'customer_phone' => "এই নম্বর থেকে সম্প্রতি অর্ডার দেওয়া হয়েছে। {$phoneCooldown} মিনিট পর আবার চেষ্টা করুন।",
                    ]);
                }
            }

            // 8. BD Courier Fraud Check (auto check at checkout)
            if ((string) setting('fog_bdcourier_enabled', '0') === '1' &&
                (string) setting('fog_bdcourier_auto_check_checkout', '0') === '1') {
                $phone = $validated['customer_phone'] ?? '';
                if ($phone) {
                    $courier = new BdCourierService();
                    $result  = $courier->cached($phone);
                    // Fail-open: if API is unreachable, allow order
                    if ($result && $courier->shouldBlock($result)) {
                        return back()->withInput()->withErrors([
                            'customer_phone' => $courier->blockMessage($result),
                        ]);
                    }
                }
            }
        }
        // ─────────────────────────────────────────────────────────────────────


        $subtotal = (float) $items->sum('line_total');
        $coupon   = $this->coupons->coupon();
        $discount = 0.0;

        if ($coupon) {
            $error = $coupon->validateForSubtotal($subtotal);
            if ($error) {
                $this->coupons->remove();

                return back()->withInput()->withErrors(['coupon' => $error]);
            }
            $discount = $coupon->calculateDiscount($subtotal);
        }

        $isFreeShipping = $items->isNotEmpty() && $items->every(
            fn ($item) => (bool) ($item->product?->is_free_shipping ?? false) || (bool) ($item->product?->is_digital ?? false)
        );
        $totals = $this->orderTotals($subtotal, $discount, $validated['shipping_zone'], $isFreeShipping);
        $shipping = $totals['shipping'];
        $tax      = $totals['tax'];
        $total    = $totals['total'];

        $isCod = $validated['payment_method'] === 'cod';
        $hasManualProof = in_array($validated['payment_method'], ['bkash', 'nagad', 'rocket'], true);

        try {
            $order = DB::transaction(function () use ($validated, $items, $subtotal, $discount, $shipping, $tax, $total, $hasManualProof, $coupon, $clientIp, $deviceHash, $request) {
                $order = Order::create([
                    'order_number'    => Order::generateOrderNumber(),
                    'user_id'         => Auth::user()?->getKey(),
                    'customer_name'   => $validated['customer_name'],
                    'customer_phone'  => $validated['customer_phone'],
                    'customer_email'  => $validated['customer_email'] ?? null,
                    'shipping_address'=> $validated['shipping_address'],
                    'city'            => filled($validated['city'] ?? null)
                        ? $validated['city']
                        : ($validated['shipping_zone'] === 'inside_dhaka' ? 'ঢাকা' : 'ঢাকার বাইরে'),
                    'postal_code'     => $validated['postal_code'] ?? null,
                    'shipping_zone'   => $validated['shipping_zone'],
                    'coupon_id'       => $coupon?->id,
                    'coupon_code'     => $coupon?->code,
                    'ip_address'      => $clientIp,
                    'user_agent'      => $request->userAgent(),
                    'device_hash'     => $deviceHash,
                    'source'          => session('order_source'),
                    'subtotal'        => $subtotal,
                    'discount_amount' => $discount,
                    'shipping_charge' => $shipping,
                    'tax'             => $tax,
                    'total'           => $total,
                    'payment_method'  => $validated['payment_method'],
                    'payment_sender_number' => $hasManualProof ? ($validated['payment_sender_number'] ?? null) : null,
                    'payment_txn_id'  => $hasManualProof ? ($validated['payment_txn_id'] ?? null) : null,
                    'payment_status'  => 'pending',
                    'status'          => 'pending',
                    'delivery_note'   => $validated['delivery_note'] ?? null,
                ]);

                foreach ($items as $item) {
                    $product = Product::where('id', $item->product_id)->lockForUpdate()->first();
                    if (! $product || $item->qty > $product->stock_quantity) {
                        $name = $product ? "\"{$product->name}\"" : "\"{$item->name}\"";
                        $avail = $product ? $product->stock_quantity : 0;
                        throw new \RuntimeException("{$name} only has {$avail} in stock. Please update your cart.");
                    }

                    // Check and decrement variant stock if variant is set
                    if (! empty($item->variant)) {
                        $matched = $product->getMatchedVariants($item->variant);
                        foreach ($matched as $v) {
                            $varModel = ProductVariant::where('id', $v->id)->lockForUpdate()->first();
                            if (! $varModel || $varModel->stock < $item->qty) {
                                $vLabel = "{$v->type}: {$v->value}";
                                $vAvail = $varModel ? $varModel->stock : 0;
                                throw new \RuntimeException("\"{$product->name}\" ({$vLabel}) only has {$vAvail} in stock. Please update your cart.");
                            }
                            $varModel->decrement('stock', $item->qty);
                        }
                    }

                    OrderItem::create([
                        'order_id'     => $order->id,
                        'product_id'   => $item->product_id,
                        'product_name' => $item->name,
                        'image'        => $item->product->primaryImage()?->path,
                        'variant'      => $item->variant,
                        'unit_price'   => $item->price,
                        'quantity'     => $item->qty,
                        'line_total'   => $item->line_total,
                    ]);

                    $product->decrement('stock_quantity', $item->qty);
                }

                // Multi-vendor: stamp vendor_id on items + create per-vendor sub-orders.
                $order->splitForVendors();

                if ($coupon) {
                    $coupon->incrementUsage();
                }

                return $order;
            });
        } catch (\RuntimeException $e) {
            return back()
                ->withInput()
                ->withErrors(['cart' => $e->getMessage()]);
        }

        $this->cart->clear();
        $this->coupons->remove();

        // ─── Transactional emails (fire-and-forget; never interrupt redirect) ─
        $order->load('items');
        send_order_email(
            $order,
            'emails.order_placed',
            'Order received — ' . $order->order_number . ' | ' . site_name()
        );
        send_admin_order_alert($order);
        \defer(fn () => \App\Services\SmsService::sendOrderPlaced($order));
        // ─────────────────────────────────────────────────────────────────────

        // ─── Meta Conversions API (CAPI) ─────────────────────────────────────
        try {
            \App\Services\MetaCapiService::sendPurchaseEvent($order, $request);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Meta CAPI checkout trigger error: ' . $e->getMessage());
        }
        // ─────────────────────────────────────────────────────────────────────

        session(['recent_order' => $order->order_number]);

        // Hosted gateways need a full-page hand-off so the browser leaves for
        // the gateway's own domain (Inertia would otherwise try to XHR it).
        if ($order->isGatewayPayment()) {
            return Inertia::location(route('payment.start', [
                'order' => $order->order_number,
                'token' => $order->confirmation_token,
            ]));
        }

        return redirect()->route('order.confirmation', [
            'order' => $order->order_number,
            'token' => $order->confirmation_token,
        ]);
    }

    public function confirmation(Order $order, Request $request)
    {
        // Require the secret confirmation token to view this page.
        // Without it, anyone who guesses the order number can see customer PII.
        // (SEV-5: order number brute-force mitigation)
        $token = $request->query('token');
        if (! $token || ! hash_equals((string) $order->confirmation_token, (string) $token)) {
            return redirect()
                ->route('track')
                ->with('status', 'Use Track Order with your order number and phone to view order details.');
        }

        $order->load('items');

        // Build tracking payload for the client-side purchase event.
        // OrderConfirmation.jsx will call trackPurchase() with this data.
        $trackingOrder = [
            'order_number'    => $order->order_number,
            'total'           => (float) $order->total,
            'subtotal'        => (float) $order->subtotal,
            'tax'             => (float) $order->tax,
            'shipping_charge' => (float) $order->shipping_charge,
            'coupon_code'     => $order->coupon_code,
            'currency'        => setting('currency_code', 'BDT'),
            'items'           => $order->items->map(fn ($item) => [
                'product_id'   => (string) $item->product_id,
                'product_name' => $item->product_name,
                'unit_price'   => (float) $item->unit_price,
                'quantity'     => (int) $item->quantity,
                'variant'      => $item->variant,
            ])->values()->all(),
        ];

        return Inertia::render('Storefront/OrderConfirmation', [
            'order'         => $order,
            'trackingOrder' => $trackingOrder,
            'downloads'     => $order->customerDownloads(),
        ]);
    }

    private function orderTotals(float $subtotal, float $discount, string $shippingZone, bool $isFreeShipping = false): array
    {
        $taxable  = max(0, $subtotal - $discount);
        $shipping = $isFreeShipping ? 0.0 : ($shippingZone === 'inside_dhaka'
            ? (float) setting('shipping_inside_dhaka', 60)
            : (float) setting('shipping_outside_dhaka', 120));
        $tax      = round($taxable * (float) setting('tax_percent', 0) / 100, 2);
        $total    = $taxable + $shipping + $tax;

        return compact('shipping', 'tax', 'total');
    }

    /** COD is always available; mobile banking only when a merchant number is configured. */
    /** Enabled methods only; mobile banking also requires a merchant number. */
    private function availablePaymentMethods(): array
    {
        $methods = [];

        if ((string) setting('pay_cod_enabled', '1') === '1') {
            $methods[] = 'cod';
        }
        if ((string) setting('pay_bkash_enabled', '1') === '1' && setting('bkash_number')) {
            $methods[] = 'bkash';
        }
        if ((string) setting('pay_nagad_enabled', '1') === '1' && setting('nagad_number')) {
            $methods[] = 'nagad';
        }
        if ((string) setting('pay_rocket_enabled', '1') === '1' && setting('rocket_number')) {
            $methods[] = 'rocket';
        }

        return $methods;
    }
}
