<?php

use App\Models\Setting;
use Illuminate\Support\Facades\Storage;

if (! function_exists('setting')) {
    /** Read a value from the settings table. */
    function setting(string $key, $default = null)
    {
        return Setting::get($key, $default);
    }
}

if (! function_exists('testing_mode')) {
    /**
     * Whether admin write actions are locked (TESTING_MODE in the .env file).
     * Reads live env / .env file so toggling works without config:cache surprises.
     */
    function testing_mode(): bool
    {
        return once(function () {
            foreach ([$_ENV, $_SERVER] as $bag) {
                if (array_key_exists('TESTING_MODE', $bag) && $bag['TESTING_MODE'] !== '' && $bag['TESTING_MODE'] !== null) {
                    return filter_var($bag['TESTING_MODE'], FILTER_VALIDATE_BOOLEAN);
                }
            }

            $path = base_path('.env');
            if (is_readable($path)) {
                $lines = file($path, FILE_IGNORE_NEW_LINES);
                if ($lines !== false) {
                    foreach ($lines as $line) {
                        $line = trim($line);
                        if ($line === '' || str_starts_with($line, '#')) {
                            continue;
                        }
                        if (! preg_match('/^TESTING_MODE\s*=\s*(.*)$/i', $line, $m)) {
                            continue;
                        }
                        $raw = trim($m[1], " \t\"'");

                        return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
                    }
                }
            }

            return filter_var(config('app.testing_mode', false), FILTER_VALIDATE_BOOLEAN);
        });
    }
}

if (! function_exists('money')) {
    /** Format an amount using the store currency symbol from Settings. */
    function money($amount): string
    {
        $symbol = currency_symbol();
        $decimals = (int) (app(\App\Services\SiteSettings::class)->currency()['decimals'] ?? 0);

        return $symbol . number_format((float) $amount, $decimals);
    }
}

if (! function_exists('currency_symbol')) {
    function currency_symbol(): string
    {
        $symbol = trim((string) setting('currency_symbol', ''));

        if ($symbol !== '') {
            return $symbol;
        }

        return (string) (app(\App\Services\SiteSettings::class)->currency()['symbol'] ?? "\u{09F3}");
    }
}

if (! function_exists('shipping_zone_label')) {
    function shipping_zone_label(string $zone): string
    {
        return match ($zone) {
            'inside_dhaka' => (string) setting('shipping_inside_label', 'Inside Dhaka'),
            'outside_dhaka' => (string) setting('shipping_outside_label', 'Outside Dhaka'),
            default => $zone,
        };
    }
}

if (! function_exists('configure_mail_from_settings')) {
    /**
     * Apply the admin-managed mail configuration at runtime and return the active mailer.
     * DB settings take priority; falls back to .env / config values when a DB field is empty.
     * Falls back to the "log" mailer when SMTP host is completely missing, so the OTP flow
     * keeps working even before real credentials are entered.
     */
    function configure_mail_from_settings(?array $overrides = null): string
    {
        $mailer = $overrides['mail_mailer'] ?? (setting('mail_mailer', 'log') ?: 'log');

        if ($mailer === 'smtp') {
            $encryption = $overrides['mail_encryption'] ?? (setting('mail_encryption', 'tls') ?: 'tls');

            // DB value wins; fall back to .env / config when DB field is blank.
            $host     = $overrides['mail_host'] ?? (setting('mail_host') ?: config('mail.mailers.smtp.host', ''));
            $port     = (int) ($overrides['mail_port'] ?? (setting('mail_port') ?: config('mail.mailers.smtp.port', 587)));
            $username = $overrides['mail_username'] ?? (setting('mail_username') ?: config('mail.mailers.smtp.username') ?: null);
            $password = $overrides['mail_password'] ?? (setting('mail_password') ?: config('mail.mailers.smtp.password') ?: null);

            // If we still have no host, fall back to log so mail doesn't crash silently.
            if (empty($host)) {
                config(['mail.default' => 'log']);
                try {
                    \Illuminate\Support\Facades\Mail::purge();
                } catch (\Throwable) {}

                return 'log';
            }

            // Determine scheme: port 465 or ssl encryption requires 'smtps', otherwise 'smtp'
            $scheme = ($encryption === 'ssl' || $port === 465) ? 'smtps' : 'smtp';

            config([
                'mail.default'                 => 'smtp',
                'mail.mailers.smtp.transport'  => 'smtp',
                'mail.mailers.smtp.scheme'     => $scheme,
                'mail.mailers.smtp.host'       => $host,
                'mail.mailers.smtp.port'       => $port,
                'mail.mailers.smtp.username'   => $username,
                'mail.mailers.smtp.password'   => $password,
                'mail.mailers.smtp.encryption' => ($encryption === 'none') ? null : $encryption,
                'mail.mailers.smtp.auto_tls'   => ($encryption !== 'none'),
            ]);
        } else {
            config(['mail.default' => 'log']);
            $mailer = 'log';
        }

        $fromAddress = $overrides['mail_from_address'] ?? (setting('mail_from_address') ?: config('mail.from.address'));
        $fromName    = $overrides['mail_from_name'] ?? (setting('mail_from_name') ?: site_name());

        config([
            'mail.from.address' => $fromAddress,
            'mail.from.name'    => $fromName,
        ]);

        try {
            \Illuminate\Support\Facades\Mail::purge('smtp');
            \Illuminate\Support\Facades\Mail::purge();
        } catch (\Throwable) {}

        return $mailer;
    }
}

if (! function_exists('otp_enabled')) {
    /** Whether email OTP verification is switched on in the admin panel. */
    function otp_enabled(): bool
    {
        return (string) setting('otp_enabled', '1') === '1';
    }
}

if (! function_exists('otp_admin_login_enabled')) {
    /** Whether admin/staff logins must confirm a code emailed to them. */
    function otp_admin_login_enabled(): bool
    {
        return otp_enabled() && (string) setting('otp_admin_login', '0') === '1';
    }
}

if (! function_exists('otp_customer_registration_enabled')) {
    /** Whether new customers must verify their email before the account is usable. */
    function otp_customer_registration_enabled(): bool
    {
        return otp_enabled() && (string) setting('otp_customer_registration', '1') === '1';
    }
}

if (! function_exists('send_order_email')) {
    /**
     * Send a transactional order email to the customer.
     * Silently logs and swallows any mail transport errors so the order flow is never interrupted.
     *
     * @param  \App\Models\Order  $order  The order (must have items loaded)
     * @param  string  $view  Blade view, e.g. 'emails.order_placed'
     * @param  string  $subject  Email subject line
     */
    function send_order_email(\App\Models\Order $order, string $view, string $subject): void
    {
        $email = trim((string) ($order->customer_email ?? ''));
        if ($email === '') {
            return; // Customer did not provide an email — nothing to send
        }

        $siteName = site_name();

        try {
            configure_mail_from_settings();
            $tplKey = ($view === 'emails.order_verified') ? 'order_verified' : 'order_placed';
            $settingKey = ($tplKey === 'order_verified') ? 'mail_notify_customer_order_verified' : 'mail_notify_customer_order_placed';

            // Check if customer order notification is disabled in settings
            if (setting($settingKey, '1') === '0') {
                return;
            }

            $tpl = \App\Services\EmailTemplateService::getTemplate($tplKey);

            if (! empty($tpl['is_enabled'])) {
                $trackingUrl = url('/track-order?order_number=' . urlencode($order->order_number));
                $variables = [
                    '{site_name}'          => $siteName,
                    '{order_number}'       => $order->order_number,
                    '{customer_name}'      => $order->customer_name ?: 'Valued Customer',
                    '{customer_phone}'     => $order->customer_phone ?: '—',
                    '{customer_email}'     => $order->customer_email ?: '—',
                    '{shipping_address}'   => $order->shipping_address ?: '—',
                    '{city}'               => $order->city ?: '—',
                    '{payment_method}'     => $order->paymentMethodLabel(),
                    '{order_total}'        => money($order->total),
                    '{subtotal}'           => money($order->subtotal),
                    '{shipping_cost}'      => money($order->shipping_charge ?? 0),
                    '{discount_amount}'    => money($order->discount_amount ?? 0),
                    '{order_tracking_url}' => $trackingUrl,
                    '{contact_phone}'      => (string) setting('contact_phone', ''),
                    '{contact_email}'      => (string) setting('contact_email', ''),
                    '{year}'               => date('Y'),
                ];

                $itemsHtml = '';
                foreach ($order->items as $item) {
                    $variant = $item->variant ? ' <span style="color:#64748b;font-size:12px;">(' . e($item->variant) . ')</span>' : '';
                    $lineTotal = money($item->line_total);
                    $itemsHtml .= '<tr><td style="padding:10px 12px;font-size:13px;color:#1f2937;border-bottom:1px solid #f1f5f9;"><strong>' . e($item->product_name) . '</strong>' . $variant . '</td><td style="padding:10px 12px;font-size:13px;color:#1f2937;text-align:center;border-bottom:1px solid #f1f5f9;">' . $item->quantity . '</td><td style="padding:10px 12px;font-size:13px;color:#1f2937;text-align:right;border-bottom:1px solid #f1f5f9;font-weight:600;">' . $lineTotal . '</td></tr>';
                }
                $variables['_custom_items_html'] = $itemsHtml;

                $finalSubject = \App\Services\EmailTemplateService::renderSubject($tplKey, $variables) ?: $subject;
                $html = \App\Services\EmailTemplateService::renderHtml($tplKey, $variables);

                \Illuminate\Support\Facades\Mail::html($html, function ($message) use ($email, $finalSubject) {
                    $message->to($email)->subject($finalSubject);
                });
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Order email ({$view}) failed: " . $e->getMessage());
        }
    }
}

if (! function_exists('notify_admins')) {
    /**
     * Drop an in-app (database) notification in every super admin's bell.
     * Never interrupts the calling flow — failures are reported and swallowed.
     *
     * @param  'info'|'success'|'warning'|'danger'  $level
     */
    function notify_admins(string $title, string $body, string $level = 'info', ?string $url = null): void
    {
        try {
            \App\Models\User::query()
                ->where('role', \App\Models\User::ROLE_ADMIN)
                ->get()
                ->each(fn (\App\Models\User $admin) => $admin->notify(
                    new \App\Notifications\SystemNotice($title, $body, $level, $url)
                ));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}

if (! function_exists('send_admin_order_alert')) {
    /**
     * Send a new-order notification to the store admin / management emails.
     * Respects the admin notification toggle and sends to mail_admin_order_recipients (or contact_email).
     * Silently logs and swallows any mail transport errors.
     */
    function send_admin_order_alert(\App\Models\Order $order): void
    {
        // 1. In-app bell notification (always, regardless of email settings)
        notify_admins(
            'New order · '.$order->order_number,
            trim($order->customer_name).' · '.setting('currency_symbol', '৳').number_format((float) $order->total, 2).' · '.strtoupper((string) $order->payment_method),
            'success',
            route('admin.orders.show', $order),
        );

        // 2. Dispatch Telegram notification if enabled
        try {
            \App\Services\TelegramService::sendOrderNotification($order);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Telegram order notification failed: ' . $e->getMessage());
        }

        // 3. Dispatch Admin Email notification if enabled
        if (setting('mail_notify_admin_new_order', '1') === '0') {
            return;
        }

        $tpl = \App\Services\EmailTemplateService::getTemplate('admin_new_order');
        if (empty($tpl['is_enabled'])) {
            return;
        }

        $rawRecipients = trim((string) setting('mail_admin_order_recipients', ''));
        if ($rawRecipients === '') {
            $rawRecipients = trim((string) setting('contact_email', ''));
        }

        $emails = array_filter(array_map('trim', explode(',', $rawRecipients)), function ($e) {
            return filter_var($e, FILTER_VALIDATE_EMAIL);
        });

        if (empty($emails)) {
            return;
        }

        $siteName = site_name();

        try {
            configure_mail_from_settings();
            $tplKey = 'admin_new_order';

            $adminOrderUrl = route('admin.orders.show', $order);
            $variables = [
                '{site_name}'          => $siteName,
                '{order_number}'       => $order->order_number,
                '{customer_name}'      => $order->customer_name ?: 'Valued Customer',
                '{customer_phone}'     => $order->customer_phone ?: '—',
                '{customer_email}'     => $order->customer_email ?: '—',
                '{shipping_address}'   => $order->shipping_address ?: '—',
                '{city}'               => $order->city ?: '—',
                '{payment_method}'     => $order->paymentMethodLabel(),
                '{order_total}'        => money($order->total),
                '{subtotal}'           => money($order->subtotal),
                '{shipping_cost}'      => money($order->shipping_charge ?? 0),
                '{discount_amount}'    => money($order->discount_amount ?? 0),
                '{admin_order_url}'    => $adminOrderUrl,
                '{contact_phone}'      => (string) setting('contact_phone', ''),
                '{contact_email}'      => (string) setting('contact_email', ''),
                '{year}'               => date('Y'),
            ];

            $itemsHtml = '';
            foreach ($order->items as $item) {
                $variant = $item->variant ? ' <span style="color:#64748b;font-size:12px;">(' . e($item->variant) . ')</span>' : '';
                $lineTotal = money($item->line_total);
                $itemsHtml .= '<tr><td style="padding:10px 12px;font-size:13px;color:#1f2937;border-bottom:1px solid #f1f5f9;"><strong>' . e($item->product_name) . '</strong>' . $variant . '</td><td style="padding:10px 12px;font-size:13px;color:#1f2937;text-align:center;border-bottom:1px solid #f1f5f9;">' . $item->quantity . '</td><td style="padding:10px 12px;font-size:13px;color:#1f2937;text-align:right;border-bottom:1px solid #f1f5f9;font-weight:600;">' . $lineTotal . '</td></tr>';
            }
            $variables['_custom_items_html'] = $itemsHtml;

            $finalSubject = \App\Services\EmailTemplateService::renderSubject($tplKey, $variables) ?: "[New Order Alert] #{$order->order_number} — {$siteName}";
            $html = \App\Services\EmailTemplateService::renderHtml($tplKey, $variables);

            foreach ($emails as $recipient) {
                \Illuminate\Support\Facades\Mail::html($html, function ($message) use ($recipient, $finalSubject) {
                    $message->to($recipient)->subject($finalSubject);
                });
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Admin order alert failed: " . $e->getMessage());
        }
    }
}

if (! function_exists('site_name')) {
    /** Canonical storefront / admin site name (Settings → site_name). */
    function site_name(): string
    {
        $name = trim((string) setting('site_name', config('app.name', 'Surokkha IT')));

        return $name !== '' ? $name : (string) config('app.name', 'Surokkha IT');
    }
}

if (! function_exists('footer_credit_name')) {
    /** Footer “developed by” label — defaults to Surokkha IT (legacy PROJOSS is upgraded). */
    function footer_credit_name(): string
    {
        $name = trim((string) setting('footer_credit_name', ''));

        if ($name === '' || strcasecmp($name, 'PROJOSS') === 0) {
            return 'Surokkha IT';
        }

        return $name;
    }
}

if (! function_exists('footer_credit_url')) {
    function footer_credit_url(): string
    {
        $url = trim((string) setting('footer_credit_url', ''));

        if ($url === '' || str_contains(strtolower($url), 'projoss.com')) {
            return 'https://surokkhait.com';
        }

        return $url;
    }
}

if (! function_exists('branding_asset_url')) {
    /** Resolve a branding path (uploads/… or legacy storage) to a public URL. */
    function branding_asset_url(string $path): string
    {
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        $relative = ltrim($path, '/');
        if (str_starts_with($relative, 'uploads/')) {
            return asset($relative);
        }

        return asset('storage/' . $relative);
    }
}

if (! function_exists('branding_asset_is_usable')) {
    /** True when a stored branding path can actually be served. */
    function branding_asset_is_usable(string $path): bool
    {
        $path = trim($path);
        if ($path === '') {
            return false;
        }
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return true;
        }

        $relative = ltrim($path, '/');
        if (str_starts_with($relative, 'uploads/')) {
            return is_file(public_path($relative));
        }

        return is_file(public_path('storage/' . $relative))
            || is_file(storage_path('app/public/' . $relative));
    }
}

if (! function_exists('branding_cache_buster')) {
    /** Query string so logo/favicon updates are visible after seed/reset. */
    function branding_cache_buster(?string $path = null): string
    {
        if ($path) {
            $path = trim($path);
            if ($path !== '' && ! str_starts_with($path, 'http://') && ! str_starts_with($path, 'https://')) {
                $relative = ltrim($path, '/');
                $full = str_starts_with($relative, 'uploads/')
                    ? public_path($relative)
                    : public_path('storage/' . $relative);
                if (is_file($full)) {
                    return '?v=' . filemtime($full);
                }
            }
        }

        return '?v=' . time();
    }
}

if (! function_exists('branding_favicon_file')) {
    /**
     * Branding filename for favicon/PWA — only the global favicon upload (General settings),
     * not the theme logo or header logo.
     */
    function branding_favicon_file(): ?string
    {
        $file = trim((string) app(\App\Services\SiteSettings::class)->get('favicon', ''));
        if ($file === '') {
            return null;
        }

        if (Storage::disk('branding')->exists($file)) {
            return $file;
        }

        if (is_file(public_path('uploads/branding/'.$file))) {
            return $file;
        }

        return null;
    }
}

if (! function_exists('favicon_url')) {
    /** Site favicon: General settings upload, or bundled default — never the storefront logo. */
    function favicon_url(): string
    {
        $site = app(\App\Services\SiteSettings::class);
        $file = branding_favicon_file();

        if ($file) {
            $url = $site->url($file);

            return ($url ?: asset('uploads/branding/'.$file)).branding_cache_buster('uploads/branding/'.$file);
        }

        $default = public_path('images/app/icon-192.png');

        return asset('images/app/icon-192.png').(is_file($default) ? ('?v='.filemtime($default)) : '');
    }
}

if (! function_exists('logo_url')) {
    /**
     * The site logo URL.
     * Priority for storefront: dedicated footer/dark logo (when requested) →
     * active theme logo → global header logo → bundled default.
     */
    function logo_url(string $variant = 'default'): string
    {
        $site = app(\App\Services\SiteSettings::class);
        $payload = $site->payload();

        if (in_array($variant, ['footer', 'dark'], true) && ($payload['footer_logo_url'] ?? null)) {
            return $payload['footer_logo_url'];
        }

        $themeKey = \App\Support\ThemeManager::activeKey();
        $themeLogo = $site->url($site->get(\App\Support\ThemeManager::logoSettingKey($themeKey)));
        if ($themeLogo) {
            return $themeLogo;
        }

        if ($payload['header_logo_url'] ?? null) {
            return $payload['header_logo_url'];
        }

        $default = public_path('images/default-logo.png');

        return asset('images/default-logo.png') . (is_file($default) ? ('?v=' . filemtime($default)) : '');
    }
}

if (! function_exists('has_custom_logo')) {
    /** Whether an admin-uploaded logo is set (theme-specific or global header). */
    function has_custom_logo(): bool
    {
        $site = app(\App\Services\SiteSettings::class);
        $themeKey = \App\Support\ThemeManager::activeKey();

        if ($site->get(\App\Support\ThemeManager::logoSettingKey($themeKey))) {
            return true;
        }

        $payload = $site->payload();

        return ! empty($payload['header_logo_url']);
    }
}

if (! function_exists('absolute_asset_url')) {
    /** Turn a relative asset path or URL into an absolute URL for OG/social tags. */
    function absolute_asset_url(?string $path): string
    {
        $path = trim((string) $path);
        if ($path === '') {
            return '';
        }
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return url($path);
    }
}

if (! function_exists('storefront_seo_defaults')) {
    /**
     * Default SEO values from admin settings (Store settings → SEO defaults).
     *
     * @return array{title: string, description: string, keywords: string, image: string}
     */
    function storefront_seo_defaults(): array
    {
        $title = trim((string) setting('default_meta_title', ''));
        $logo = logo_url();
        $image = $logo;
        if (str_contains($image, 'default-logo.png')) {
            $image = asset('images/app/icon-512.png');
        }

        return [
            'title' => $title !== '' ? $title : site_name(),
            'description' => trim((string) setting('default_meta_description', '')),
            'keywords' => trim((string) setting('default_meta_keywords', '')),
            'image' => absolute_asset_url($image),
            'type' => 'website',
        ];
    }
}

if (! function_exists('storefront_seo_for_product')) {
    /** @return array{title: string, description: string, keywords: string, image: string, type: string} */
    function storefront_seo_for_product(\App\Models\Product $product): array
    {
        $defaults = storefront_seo_defaults();
        $title = trim((string) ($product->meta_title ?: $product->name));
        $description = trim((string) ($product->meta_description ?: $product->short_description ?: ''));
        $keywords = trim((string) ($product->meta_keywords ?: ''));
        $image = absolute_asset_url($product->imageUrl());

        return [
            'title' => $title !== '' ? $title : $defaults['title'],
            'description' => $description !== '' ? $description : $defaults['description'],
            'keywords' => $keywords !== '' ? $keywords : $defaults['keywords'],
            'image' => $image !== '' ? $image : $defaults['image'],
            'type' => 'product',
        ];
    }
}

if (! function_exists('storefront_seo_for_request')) {
    /** SEO payload for the current storefront request (server-rendered head tags). */
    function storefront_seo_for_request(?\Illuminate\Http\Request $request = null): array
    {
        $request ??= request();
        $seo = storefront_seo_defaults();

        if ($request->routeIs('product.show')) {
            $product = $request->route('product');
            if ($product instanceof \App\Models\Product) {
                return storefront_seo_for_product($product);
            }
        }

        return $seo;
    }
}

if (! function_exists('tracking_gtm_id')) {
    /** Valid Google Tag Manager container ID (GTM-XXXX), or null when unset/invalid. */
    function tracking_gtm_id(): ?string
    {
        $id = strtoupper(trim((string) setting('tracking_gtm_id', '')));

        return preg_match('/^GTM-[A-Z0-9]+$/', $id) ? $id : null;
    }
}

if (! function_exists('tracking_ga4_id')) {
    /** Valid GA4 measurement ID (G-XXXX), or null when unset/invalid. */
    function tracking_ga4_id(): ?string
    {
        $id = strtoupper(trim((string) setting('tracking_ga4_id', '')));

        return preg_match('/^G-[A-Z0-9]+$/', $id) ? $id : null;
    }
}

if (! function_exists('tracking_ga4_api_secret')) {
    /** GA4 Measurement Protocol API Secret. */
    function tracking_ga4_api_secret(): ?string
    {
        $secret = trim((string) setting('tracking_ga4_api_secret', ''));

        return ! empty($secret) ? $secret : null;
    }
}

if (! function_exists('tracking_meta_pixel_id')) {
    /** Valid Meta (Facebook) Pixel ID (numeric), or null when unset/invalid. */
    function tracking_meta_pixel_id(): ?string
    {
        $id = trim((string) setting('tracking_meta_pixel_id', ''));

        return preg_match('/^[A-Za-z0-9_-]+$/', $id) ? $id : null;
    }
}

if (! function_exists('tracking_meta_capi_enabled')) {
    /** Whether Meta Conversions API (CAPI) is enabled. */
    function tracking_meta_capi_enabled(): bool
    {
        return setting('tracking_meta_capi_enabled') === '1' && ! empty(setting('tracking_meta_capi_token'));
    }
}

if (! function_exists('tracking_meta_capi_token')) {
    /** Meta Conversions API Access Token. */
    function tracking_meta_capi_token(): ?string
    {
        $token = trim((string) setting('tracking_meta_capi_token', ''));

        return ! empty($token) ? $token : null;
    }
}

if (! function_exists('tracking_meta_test_event_code')) {
    /** Meta Test Event Code (optional, for Events Manager test events). */
    function tracking_meta_test_event_code(): ?string
    {
        $code = trim((string) setting('tracking_meta_test_event_code', ''));

        return ! empty($code) ? $code : null;
    }
}

if (! function_exists('tracking_google_ads_id')) {
    /** Google Ads Tag / Conversion ID (e.g. AW-XXXXXXXXX or numeric). */
    function tracking_google_ads_id(): ?string
    {
        $id = trim((string) setting('tracking_google_ads_id', ''));

        return ! empty($id) ? $id : null;
    }
}

if (! function_exists('tracking_google_ads_label')) {
    /** Google Ads Purchase Conversion Label. */
    function tracking_google_ads_label(): ?string
    {
        $label = trim((string) setting('tracking_google_ads_label', ''));

        return ! empty($label) ? $label : null;
    }
}

if (! function_exists('tracking_tiktok_pixel_id')) {
    /** TikTok Pixel ID. */
    function tracking_tiktok_pixel_id(): ?string
    {
        $id = trim((string) setting('tracking_tiktok_pixel_id', ''));

        return ! empty($id) ? $id : null;
    }
}

if (! function_exists('tracking_any_enabled')) {
    /** Whether any storefront tracking tag or custom script is configured. */
    function tracking_any_enabled(): bool
    {
        return tracking_gtm_id()
            || tracking_ga4_id()
            || tracking_meta_pixel_id()
            || tracking_google_ads_id()
            || tracking_tiktok_pixel_id()
            || ! empty(setting('custom_header_scripts'));
    }
}

if (! function_exists('image_url')) {
    /**
     * Resolve an image reference to a usable URL.
     * - Full URLs (http…) are returned as-is.
     * - Stored paths resolve against the public storage disk.
     * - Missing values fall back to a neutral local SVG placeholder (not stock photos).
     */
    function image_url(?string $path, string $seed = 'Projoss'): string
    {
        if ($path) {
            if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
                return $path;
            }
            if (str_starts_with($path, 'public/uploads/')) {
                return asset(ltrim(substr($path, strlen('public/')), '/'));
            }
            if (str_starts_with($path, '/uploads/') || str_starts_with($path, 'uploads/')) {
                return asset(ltrim($path, '/'));
            }

            return asset('storage/' . ltrim($path, '/'));
        }

        $label = e(mb_substr(trim($seed) !== '' ? $seed : site_name(), 0, 28));
        $svg = <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="600" height="720" viewBox="0 0 600 720">
  <rect width="600" height="720" fill="#f5f5f4"/>
  <rect x="40" y="40" width="520" height="640" rx="24" fill="#e7e5e4"/>
  <text x="300" y="370" text-anchor="middle" fill="#a8a29e" font-family="system-ui,sans-serif" font-size="26">{$label}</text>
</svg>
SVG;

        return 'data:image/svg+xml;charset=utf-8,' . rawurlencode($svg);
    }
}
