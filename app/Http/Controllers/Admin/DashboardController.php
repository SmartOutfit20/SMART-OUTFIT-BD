<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AbandonedCheckout;
use App\Models\ContactMessage;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\SiteVisit;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $requested = (string) $request->query('range', '14d');
        $range = in_array($requested, ['7d', '14d', '30d'], true) ? $requested : '14d';
        $days = (int) $range;

        $appTz = config('app.timezone', 'UTC');
        $nowDhaka = now('Asia/Dhaka');

        $startDhaka = $nowDhaka->copy()->subDays($days - 1)->startOfDay();
        $endDhaka = $nowDhaka->copy()->endOfDay();
        $start = $startDhaka->copy()->setTimezone($appTz);
        $end = $endDhaka->copy()->setTimezone($appTz);

        // One query, bucketed by Dhaka calendar day.
        $periodOrders = Order::query()
            ->whereBetween('created_at', [$start, $end])
            ->where('status', '!=', 'cancelled')
            ->get(['id', 'total', 'created_at']);

        $grouped = $periodOrders->groupBy(
            fn (Order $order) => $order->created_at->copy()->setTimezone('Asia/Dhaka')->format('Y-m-d')
        );

        $series = collect(range($days - 1, 0))->map(function (int $daysAgo) use ($nowDhaka, $grouped) {
            $day = $nowDhaka->copy()->subDays($daysAgo);
            $bucket = $grouped->get($day->format('Y-m-d'));

            return [
                'label'   => $day->translatedFormat('d M'),
                'date'    => $day->translatedFormat('d M Y'),
                'revenue' => (float) ($bucket?->sum('total') ?? 0),
                'orders'  => (int) ($bucket?->count() ?? 0),
            ];
        });

        $periodRevenue = (float) $periodOrders->sum('total');
        $periodOrdersCount = $periodOrders->count();
        $periodAov = $periodOrdersCount > 0 ? $periodRevenue / $periodOrdersCount : 0;

        // Previous window of the same length, for deltas.
        $prevEndDhaka = $startDhaka->copy()->subSecond();
        $prevStartDhaka = $prevEndDhaka->copy()->subDays($days - 1)->startOfDay();
        $prevStart = $prevStartDhaka->copy()->setTimezone($appTz);
        $prevEnd = $prevEndDhaka->copy()->setTimezone($appTz);

        $previous = Order::query()
            ->whereBetween('created_at', [$prevStart, $prevEnd])
            ->where('status', '!=', 'cancelled')
            ->get(['id', 'total']);

        $prevRevenue = (float) $previous->sum('total');
        $prevOrders = $previous->count();
        $prevAov = $prevOrders > 0 ? $prevRevenue / $prevOrders : 0;

        $newCustomers = User::whereNotIn('role', User::STAFF_ROLES)
            ->whereBetween('created_at', [$start, $end])
            ->count();

        $prevNewCustomers = User::whereNotIn('role', User::STAFF_ROLES)
            ->whereBetween('created_at', [$prevStart, $prevEnd])
            ->count();

        $growth = fn (float $current, float $previousValue): float => $previousValue > 0
            ? round((($current - $previousValue) / $previousValue) * 100, 1)
            : ($current > 0 ? 100.0 : 0.0);

        $todayBucket = $grouped->get($nowDhaka->format('Y-m-d'));

        $statusCounts = Order::query()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $statusBreakdown = collect(['pending', 'confirmed', 'processing', 'shipped', 'delivered', 'cancelled'])
            ->mapWithKeys(fn (string $status) => [$status => (int) ($statusCounts[$status] ?? 0)]);

        $lowStockBase = Product::published()->where('stock_quantity', '<=', 5);

        $topProductRows = OrderItem::query()
            ->whereHas('order', fn ($q) => $q->whereBetween('created_at', [$start, $end])->where('status', '!=', 'cancelled'))
            ->select('product_id', 'product_name', DB::raw('SUM(quantity) as units_sold'), DB::raw('SUM(line_total) as revenue'))
            ->groupBy('product_id', 'product_name')
            ->orderByDesc('revenue')
            ->take(5)
            ->get();

        $topProductModels = Product::with('images')
            ->whereIn('id', $topProductRows->pluck('product_id')->filter())
            ->get()
            ->keyBy('id');

        $topProducts = $topProductRows->map(function (OrderItem $row) use ($topProductModels) {
            $product = $topProductModels->get($row->product_id);

            return [
                'id'     => $row->product_id,
                'name'   => $row->product_name ?: ($product?->name ?? 'Deleted product'),
                'image'  => $product?->imageUrl(),
                'units'  => (int) $row->units_sold,
                'revenue' => (float) $row->revenue,
            ];
        });

        $lowStockProducts = (clone $lowStockBase)
            ->with('images')
            ->orderBy('stock_quantity')
            ->take(5)
            ->get()
            ->map(fn (Product $product) => [
                'id'    => $product->id,
                'name'  => $product->name,
                'sku'   => $product->sku,
                'image' => $product->imageUrl(),
                'stock' => (int) $product->stock_quantity,
            ]);

        return Inertia::render('Admin/Commerce/Dashboard', [
            'range'      => $range,
            'rangeLabel' => $range === '7d' ? 'Last 7 days' : ($range === '30d' ? 'Last 30 days' : 'Last 14 days'),
            'today'      => [
                'revenue' => (float) ($todayBucket?->sum('total') ?? 0),
                'orders'  => (int) ($todayBucket?->count() ?? 0),
            ],
            'visits'     => [
                'today' => (int) (SiteVisit::where('date', now()->toDateString())->value('page_views') ?? 0),
                'total' => (int) (SiteVisit::sum('page_views') ?? 0),
            ],
            'metrics' => [
                'revenue'           => $periodRevenue,
                'orders'            => $periodOrdersCount,
                'aov'               => $periodAov,
                'new_customers'     => $newCustomers,
                'total_customers'   => User::whereNotIn('role', User::STAFF_ROLES)->count(),
                'orders_count'      => Order::count(),
                'all_time_revenue'  => (float) Order::where('payment_status', 'verified')->sum('total'),
                'products_count'    => Product::count(),
                'low_stock'         => (clone $lowStockBase)->count(),
                'out_of_stock'      => Product::published()->where('stock_quantity', '<=', 0)->count(),
                'pending_payments'  => Order::where('payment_status', 'pending')->count(),
                'unread_messages'   => ContactMessage::new()->count(),
                'pending_reviews'   => ProductReview::pending()->count(),
                'abandoned_carts'   => AbandonedCheckout::where('is_recovered', false)->count(),
            ],
            'growth' => [
                'revenue'   => $growth($periodRevenue, $prevRevenue),
                'orders'    => $growth($periodOrdersCount, $prevOrders),
                'aov'       => $growth($periodAov, $prevAov),
                'customers' => $growth($newCustomers, $prevNewCustomers),
            ],
            'series'          => $series,
            'statusBreakdown' => $statusBreakdown,
            'recentOrders'    => Order::withCount('items')->latest('id')->take(6)->get()->map(fn (Order $order) => [
                'id'                   => $order->id,
                'order_number'         => $order->order_number,
                'customer_name'        => $order->customer_name,
                'customer_phone'       => $order->customer_phone,
                'total'                => (float) $order->total,
                'status'               => $order->status,
                'payment_status'       => $order->payment_status,
                'payment_method'       => $order->payment_method,
                'payment_method_label' => $order->paymentMethodLabel(),
                'items_count'          => (int) $order->items_count,
                'created_at'           => $order->created_at?->toIso8601String(),
                'created_at_formatted' => $order->created_at?->setTimezone('Asia/Dhaka')->translatedFormat('d M, h:i A'),
            ]),
            'topProducts' => $topProducts,
            'lowStockProducts' => $lowStockProducts,
            'recentCustomers' => User::whereNotIn('role', User::STAFF_ROLES)
                ->withCount('orders')
                ->latest()
                ->take(5)
                ->get(['id', 'name', 'email', 'created_at'])
                ->map(fn (User $user) => [
                    'id'           => $user->id,
                    'name'         => $user->name,
                    'email'        => $user->email,
                    'orders_count' => (int) $user->orders_count,
                    'joined'       => $user->created_at?->setTimezone('Asia/Dhaka')->translatedFormat('d M Y'),
                ]),
        ]);
    }
}
