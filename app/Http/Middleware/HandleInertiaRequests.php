<?php

namespace App\Http\Middleware;

use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\Feature;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductReview;
use App\Services\CartService;
use App\Services\SiteSettings;
use App\Support\ThemeManager;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /** @var string */
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Admin pages render through the Vue entry; every other page renders
     * through the active storefront theme's own root view and JS entry.
     */
    public function rootView(Request $request)
    {
        return $this->isAdminArea($request) ? 'app' : ThemeManager::rootView();
    }

    /**
     * Props shared with every page.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $site = app(SiteSettings::class)->payload();
        $isAdmin = $this->isAdminArea($request);

        return [
            ...parent::share($request),
            'appName' => $site['site_name'],
            'site' => $site,
            // Admin panel language: saved default plus the list the switcher offers.
            'locale' => $site['admin_locale'],
            'locales' => collect(config('locales.list'))
                ->map(fn ($l, $code) => ['code' => $code, ...$l])
                ->values(),
            // Storefront language follows the header switcher cookie.
            'site_locale' => $isAdmin ? null : app()->getLocale(),
            'site_locales' => collect(config('locales.list'))
                ->map(fn ($l, $code) => ['code' => $code, ...$l])
                ->values(),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'avatar_url' => $user->avatarUrl(),
                    'role' => $user->role ?? 'customer',
                    'permissions' => $user->permissions ?? [],
                    'is_admin' => $user->isAdmin(),
                    'is_super_admin' => $user->isSuperAdmin(),
                    'initials' => collect(explode(' ', trim($user->name)))
                        ->filter()
                        ->take(2)
                        ->map(fn ($part) => Str::upper(Str::substr($part, 0, 1)))
                        ->implode(''),
                ] : null,
            ],
            'notifications' => fn () => $user ? [
                'unread' => $user->unreadNotifications()->count(),
                'recent' => $user->notifications()->latest()->limit(50)->get()->map(fn ($n) => [
                    'id' => $n->id,
                    'title' => $n->data['title'] ?? 'Notification',
                    'body' => $n->data['body'] ?? '',
                    'level' => $n->data['level'] ?? 'info',
                    'url' => $n->data['url'] ?? null,
                    'read' => $n->read_at !== null,
                    'created_at' => $n->created_at->toIso8601String(),
                ])->all(),
            ] : ['unread' => 0, 'recent' => []],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'status' => fn () => $request->session()->get('status'),
                'cart_open' => fn () => $request->session()->get('cart_open'),
            ],
            // Vendor portal identity (null for everyone else).
            'vendor' => fn () => $user?->vendor ? [
                'id'              => $user->vendor->id,
                'shop_name'       => $user->vendor->shop_name,
                'slug'            => $user->vendor->slug,
                'status'          => $user->vendor->status,
                'commission_rate' => (float) $user->vendor->commission_rate,
                'balance'         => (float) $user->vendor->balance,
                'total_earning'   => (float) $user->vendor->total_earning,
                'logo'            => $user->vendor->logoUrl(),
            ] : null,
            'testing_mode' => testing_mode(),
            'frontend_theme' => ThemeManager::activeKey(),
            'storefrontFeatures' => fn () => $isAdmin ? null : ThemeManager::featuresFor(),
            'theme_preview' => $isAdmin ? null : (
                ThemeManager::isPreviewing()
                    ? [
                        'key' => ThemeManager::activeKey(),
                        'name' => ThemeManager::active()['name'] ?? ThemeManager::activeKey(),
                        'live_key' => ThemeManager::liveKey(),
                        'live_name' => ThemeManager::all()[ThemeManager::liveKey()]['name'] ?? ThemeManager::liveKey(),
                        'demo_url' => ThemeManager::demoUrl(ThemeManager::activeKey()),
                        'exit_url' => route('theme.preview.exit'),
                    ]
                    : null
            ),
            'app' => [
                'name' => $site['site_name'],
                'logo_url' => logo_url(),
                'has_custom_logo' => has_custom_logo(),
                'favicon_url' => favicon_url(),
                'currency_symbol' => setting('currency_symbol', '৳'),
                'footer_text' => setting('footer_text', 'Your one-stop marketplace for quality products at great prices. We deliver the best items directly to your doorstep with care.'),
                'header_template' => setting('header_template', 'modern_tabbed'),
                'header_nav_bg' => setting('header_nav_bg', ''),
                'header_nav_text' => setting('header_nav_text', ''),
                'header_nav_hover' => setting('header_nav_hover', ''),
                'settings' => [
                    'header_template' => setting('header_template', 'modern_tabbed'),
                    'header_nav_bg' => setting('header_nav_bg', ''),
                    'header_nav_text' => setting('header_nav_text', ''),
                    'header_nav_hover' => setting('header_nav_hover', ''),
                    'footer_text' => setting('footer_text', 'Your one-stop marketplace for quality products at great prices. We deliver the best items directly to your doorstep with care.'),
                    'footer_credit_enabled' => setting('footer_credit_enabled', '1') !== '0',
                    'footer_credit_prefix' => setting('footer_credit_prefix', 'DESIGNED BY'),
                    'footer_credit_name' => footer_credit_name(),
                    'footer_credit_url' => footer_credit_url(),
                    'chat_enabled' => setting('chat_enabled', '1') === '1',
                    'whatsapp_number' => setting('whatsapp_number', ''),
                    'call_number' => setting('call_number', ''),
                    'messenger_page' => setting('messenger_page', ''),
                    'contact_phone' => setting('contact_phone', ''),
                    'contact_email' => setting('contact_email', ''),
                    'contact_address' => setting('contact_address', ''),
                    'contact_hours' => setting('contact_hours', ''),
                    'facebook_url' => setting('facebook_url', ''),
                    'instagram_url' => setting('instagram_url', ''),
                    'twitter_url' => setting('twitter_url', ''),
                    'product_card_preset' => setting('product_card_preset', 'preset-1'),
                    'product_card_bg_color' => setting('product_card_bg_color', '#FFFFFF'),
                    'product_card_text_color' => setting('product_card_text_color', '#111827'),
                    'product_card_btn_bg_color' => setting('product_card_btn_bg_color', '#f15a24'),
                    'product_card_btn_text_color' => setting('product_card_btn_text_color', '#ffffff'),
                    'product_card_secondary_btn_bg_color' => setting('product_card_secondary_btn_bg_color', '#e11d48'),
                    'product_card_secondary_btn_text_color' => setting('product_card_secondary_btn_text_color', '#ffffff'),
                    'product_card_buy_text' => setting('product_card_buy_text', setting('default_cta_text', 'অর্ডার করুন')),
                    'product_card_view_text' => setting('product_card_view_text', 'বিস্তারিত দেখুন'),
                    'product_card_options_text' => setting('product_card_options_text', setting('product_card_buy_text', 'অর্ডার করুন')),
                    'product_cta_action' => setting('product_cta_action', 'checkout'),
                    'product_card_shadow_style' => setting('product_card_shadow_style', 'subtle'),
                    'product_card_shadow_color' => setting('product_card_shadow_color', '#000000'),
                    'product_card_border_color' => setting('product_card_border_color', '#f1f5f9'),
                    'product_card_border_radius' => setting('product_card_border_radius', 'preset-default'),

                    'product_page_add_cart_text' => setting('product_page_add_cart_text', 'ADD TO CART'),
                    'product_page_add_cart_bg_color' => setting('product_page_add_cart_bg_color', '#f15a24'),
                    'product_page_add_cart_text_color' => setting('product_page_add_cart_text_color', '#ffffff'),

                    'product_page_buy_text' => setting('product_page_buy_text', 'ORDER NOW'),
                    'product_page_buy_bg_color' => setting('product_page_buy_bg_color', '#0b1c21'),
                    'product_page_buy_text_color' => setting('product_page_buy_text_color', '#ffffff'),

                    'product_page_cod_enabled' => setting('product_page_cod_enabled', '1') === '1',
                    'product_page_cod_text' => setting('product_page_cod_text', 'ক্যাশ অন ডেলিভারিতে অর্ডার করুন'),
                    'product_page_cod_bg_color' => setting('product_page_cod_bg_color', '#16a34a'),
                    'product_page_cod_text_color' => setting('product_page_cod_text_color', '#ffffff'),

                    'product_page_whatsapp_enabled' => setting('product_page_whatsapp_enabled', '1') === '1',
                    'product_page_whatsapp_text' => setting('product_page_whatsapp_text', 'WhatsApp Order'),
                    'product_page_whatsapp_number' => setting('product_page_whatsapp_number', setting('whatsapp_number', '')),
                    'product_page_whatsapp_bg_color' => setting('product_page_whatsapp_bg_color', '#25D366'),
                    'product_page_whatsapp_text_color' => setting('product_page_whatsapp_text_color', '#ffffff'),

                    'product_page_call_enabled' => setting('product_page_call_enabled', '1') === '1',
                    'product_page_call_text' => setting('product_page_call_text', 'Call For Order'),
                    'product_page_call_number' => setting('product_page_call_number', setting('call_number', setting('contact_phone', ''))),
                    'product_page_call_bg_color' => setting('product_page_call_bg_color', '#294294'),
                    'product_page_call_text_color' => setting('product_page_call_text_color', '#ffffff'),

                    'product_mobile_sticky_enabled' => setting('product_mobile_sticky_enabled', '1') === '1',
                    'product_mobile_sticky_add_cart_text' => setting('product_mobile_sticky_add_cart_text', 'কার্টে রাখুন'),
                    'product_mobile_sticky_add_cart_bg_color' => setting('product_mobile_sticky_add_cart_bg_color', '#ffffff'),
                    'product_mobile_sticky_add_cart_text_color' => setting('product_mobile_sticky_add_cart_text_color', '#f43f5e'),
                    'product_mobile_sticky_add_cart_border_color' => setting('product_mobile_sticky_add_cart_border_color', '#f43f5e'),
                    'product_mobile_sticky_buy_text' => setting('product_mobile_sticky_buy_text', 'অর্ডার করুন'),
                    'product_mobile_sticky_buy_bg_color' => setting('product_mobile_sticky_buy_bg_color', '#f43f5e'),
                    'product_mobile_sticky_buy_text_color' => setting('product_mobile_sticky_buy_text_color', '#ffffff'),

                    'ship_inside' => (float) setting('shipping_inside_dhaka', 60),
                    'ship_outside' => (float) setting('shipping_outside_dhaka', 120),
                    'ship_inside_label' => setting('shipping_inside_label', 'ঢাকার ভেতরে'),
                    'ship_outside_label' => setting('shipping_outside_label', 'ঢাকার বাইরে'),
                    'pay_cod_enabled' => setting('pay_cod_enabled', '1') === '1',
                    'show_cards_in_footer' => setting('show_cards_in_footer', '0') === '1',
                    'pay_bkash_enabled' => setting('pay_bkash_enabled', '1') === '1',
                    'pay_nagad_enabled' => setting('pay_nagad_enabled', '1') === '1',
                    'pay_rocket_enabled' => setting('pay_rocket_enabled', '1') === '1',
                    'bkash_number' => setting('bkash_number', ''),
                    'nagad_number' => setting('nagad_number', ''),
                    'rocket_number' => setting('rocket_number', ''),
                    'currency_symbol' => setting('currency_symbol', '৳'),
                    'cod_delivery_upfront' => setting('cod_delivery_upfront', '1') === '1',
                    'checkout_delivery_note_enabled' => setting('checkout_delivery_note_enabled', '1') === '1',
                    'checkout_delivery_note_label' => setting('checkout_delivery_note_label', 'ডেলিভারি সংক্রান্ত বিশেষ নোট (ঐচ্ছিক)'),
                    'default_cta_text' => setting('default_cta_text', 'Shop now'),
                    'home_view_more_label' => setting('home_view_more_label', 'View all'),
                    'search_placeholder' => setting('search_placeholder', 'What are you looking for?'),
                    'header_promo_text' => setting('header_promo_text', ''),
                    'header_promo_link' => setting('header_promo_link', ''),
                    'theme6_primary_color' => setting('theme6_primary_color', '#039137'),
                ],
            ],
            'admin_badges' => fn () => $isAdmin && $user ? [
                'pending_orders' => Order::where('payment_status', 'pending')->count(),
                'pending_reviews' => ProductReview::pending()->count(),
                'new_messages' => ContactMessage::new()->count(),
            ] : null,
            'admin_theme' => fn () => $isAdmin ? [
                'preset' => setting('admin_theme_preset', 'orange'),
                'primary_color' => setting('admin_primary_color', '#f97316'),
                'link_color' => setting('admin_link_color', ''),
                'sidebar_style' => setting('admin_sidebar_style', 'light'),
            ] : null,
            'brand_theme' => [
                'preset' => setting('admin_theme_preset', 'orange'),
                'primary_color' => ThemeManager::activeKey() === 'theme6'
                    ? setting('theme6_primary_color', setting('admin_primary_color', '#039137'))
                    : setting('admin_primary_color', '#f97316'),
                'link_color' => setting('admin_link_color', ''),
            ],
            'cartCount' => fn () => $isAdmin ? 0 : app(CartService::class)->count(),
            'cartItems' => fn () => $isAdmin ? collect() : app(CartService::class)->items(),
            'cartSubtotal' => fn () => $isAdmin ? 0.0 : app(CartService::class)->subtotal(),
            'categories' => fn () => $isAdmin ? [] : Category::whereNull('parent_id')
                ->forTheme()
                ->with([
                    'children' => fn ($q) => $q->where('is_active', true)->select('id', 'name', 'name_en', 'slug', 'parent_id', 'icon', 'icon_image', 'image'),
                    'children.children' => fn ($q) => $q->where('is_active', true)->select('id', 'name', 'name_en', 'slug', 'parent_id', 'icon', 'icon_image', 'image'),
                ])
                ->where('is_active', true)
                ->orderBy('position')
                ->get(['id', 'name', 'name_en', 'slug', 'parent_id', 'icon', 'icon_image', 'image'])
                ->values()
                ->toArray(),
            'hasFlashSale' => fn () => $isAdmin ? false : Product::published()->forTheme()->where('is_flash_sale', true)->exists(),
            'storeFeatures' => fn () => $isAdmin ? [] : Feature::where('is_active', true)->orderBy('position')->get(),
            'promoText' => fn () => $isAdmin ? '' : \App\Support\ThemeManager::promoText(),
            'promoLink' => fn () => $isAdmin ? '' : \App\Support\ThemeManager::promoLink(),
            'footer' => fn () => $isAdmin ? [] : app(\App\Services\FooterContent::class)->payload(),
            'popup' => fn () => $isAdmin ? ['enabled' => false] : [
                'enabled' => setting('popup_enabled', '0') === '1',
                'title' => setting('popup_title', ''),
                'text' => setting('popup_text', ''),
                'image' => setting('popup_image') ? (str_starts_with(setting('popup_image'), 'http') ? setting('popup_image') : asset(setting('popup_image'))) : '',
                'link' => setting('popup_link', ''),
                'delay_seconds' => (int) setting('popup_delay_seconds', '3'),
                'btn_label' => setting('popup_btn_label', 'Shop Now'),
                'frequency' => setting('popup_frequency', 'once_per_session'),
            ],
            'seoDefaults' => fn () => $isAdmin ? null : storefront_seo_defaults(),
        ];
    }

    /** Routes served by the Vue admin shell (including the legacy workspace pages). */
    private function isAdminArea(Request $request): bool
    {
        return $request->is(
            'admin',
            'admin/*',
            'dashboard',
            'analytics',
            'notifications',
            'notifications/*',
            'profile',
            'profile/*',
            'entries',
            'entries/*',
            'staff',
            'staff/*',
            'settings',
            'settings/*',
            'sync',
            'sync/*',
        );
    }
}
