<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use App\Models\Category;
use App\Models\ContactFormField;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\Request;
use Inertia\Response;

class PageController extends Controller
{
    public function terms(): Response
    {
        return Inertia::render('Storefront/Page', [
            'title'   => 'Terms of Service',
            'heading' => 'Terms of Service',
            'body'    => $this->legalBody('terms_content', $this->defaultTerms()),
        ]);
    }

    public function privacy(): Response
    {
        return Inertia::render('Storefront/Page', [
            'title'   => 'Privacy Policy',
            'heading' => 'Privacy Policy',
            'body'    => $this->legalBody('privacy_content', $this->defaultPrivacy()),
        ]);
    }

    public function refund(): Response
    {
        return Inertia::render('Storefront/Page', [
            'title'   => 'Refund Policy',
            'heading' => 'Refund Policy',
            'body'    => $this->legalBody('refund_content', $this->defaultRefund()),
        ]);
    }

    /** English body wins when the storefront is in English and an override exists. */
    private function legalBody(string $key, string $default): string
    {
        if (app()->getLocale() === 'en') {
            $english = trim((string) setting($key.'_en', ''));
            if ($english !== '') {
                return $english;
            }
        }

        $base = trim((string) setting($key, ''));

        return $base !== '' ? $base : $default;
    }

    public function contact()
    {
        return Inertia::render('Storefront/Contact', [
            'title'   => 'Contact',
            'fields'  => ContactFormField::active()->ordered()->get(),
            'phone'   => trim((string) setting('contact_phone', '')),
            'email'   => trim((string) setting('contact_email', '')),
            'address' => trim((string) setting('contact_address', '')),
            'hours'   => trim((string) setting('contact_hours', '')),
        ]);
    }

    public function blog()
    {
        return Inertia::render('Storefront/Blog');
    }

    public function categories(): Response
    {
        return Inertia::render('Storefront/Categories');
    }

    public function about(): Response
    {
        $points = trim((string) setting('about_points', ''));
        $pointList = $points === ''
            ? ['Various kinds of products', 'Large customer reach', 'Universal standard', 'Easy to use checkout']
            : array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $points))));

        return Inertia::render('Storefront/About', [
            'bannerTitle' => (string) setting('about_banner_title', ''),
            'bannerImage' => (string) setting('about_banner_image', '/assets/images/frontend/about_us/6723853527b291730381109.png'),
            'subtitle'    => (string) setting('about_subtitle', 'Who we are'),
            'heading'     => (string) setting('about_heading', ''),
            'content'     => $this->legalBody('about_content', $this->defaultAbout()),
            'points'      => $pointList,
            'stats'       => [
                ['value' => Product::published()->count(), 'label' => 'Products'],
                ['value' => Category::count(), 'label' => 'Categories'],
                ['value' => Product::published()->whereNotNull('brand')->where('brand', '!=', '')->distinct()->count('brand'), 'label' => 'Brands'],
                ['value' => Order::count(), 'label' => 'Orders Placed'],
            ],
            'quote'       => (string) setting('about_quote', ''),
            'quoteAuthor' => (string) setting('about_quote_author', ''),
            'quoteRole'   => (string) setting('about_quote_role', ''),
        ]);
    }

    public function faq(): Response
    {
        $raw = trim((string) setting('faq_items', ''));
        $items = null;

        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $items = collect($decoded)
                    ->filter(fn ($item) => is_array($item) && (($item['q'] ?? '') !== ''))
                    ->map(fn ($item) => ['q' => (string) $item['q'], 'a' => (string) ($item['a'] ?? '')])
                    ->values()
                    ->all();
            }
        }

        return Inertia::render('Storefront/Faq', [
            'title'    => (string) setting('faq_title', 'Frequently Asked Questions'),
            'subtitle' => (string) setting('faq_subtitle', 'Everything you need to know before placing an order.'),
            'items'    => $items ?: $this->defaultFaq(),
        ]);
    }

    public function cookie(): Response
    {
        return Inertia::render('Storefront/Page', [
            'title'   => 'Cookie Policy',
            'heading' => 'Cookie Policy',
            'body'    => $this->legalBody('cookie_content', $this->defaultCookie()),
        ]);
    }

    /**
     * Generic CMS-style page by slug (contact redirects to dedicated view).
     */
    public function show(string $slug): mixed
    {
        if ($slug === 'contact') {
            return $this->contact();
        }

        if ($slug === 'terms') {
            return $this->terms();
        }

        if ($slug === 'privacy') {
            return $this->privacy();
        }

        if ($slug === 'refund-policy' || $slug === 'refund') {
            return $this->refund();
        }

        if ($slug === 'about' || $slug === 'about-us') {
            return $this->about();
        }

        if ($slug === 'faq') {
            return $this->faq();
        }

        if ($slug === 'cookie-policy' || $slug === 'cookies') {
            return $this->cookie();
        }

        abort(404);
    }

    private function defaultAbout(): string
    {
        $site = site_name();

        return "<p>{$site} is a web-based commercial center with online business stores across the country. From fashion and electronics to beauty and home essentials, we bring a wide range of products to your doorstep with secure checkout, fast delivery and friendly support.</p>";
    }

    private function defaultFaq(): array
    {
        return [
            ['q' => 'How can I place an order?', 'a' => 'Browse our products, select the item you want, choose the quantity and click "Add to Cart". Once you are ready, proceed to checkout, enter your shipping and payment information and confirm your order.'],
            ['q' => 'What payment methods do you accept?', 'a' => 'We accept cash on delivery and mobile banking (bKash, Nagad, Rocket). Available methods are shown at checkout.'],
            ['q' => 'How can I track my order?', 'a' => 'Visit the Track Order page and enter your order number along with the phone number used at checkout.'],
            ['q' => 'What is your return policy?', 'a' => 'We offer a return policy for most items. If you are not satisfied with your purchase, contact support as long as the item is in its original condition. Certain items may not be eligible for return.'],
            ['q' => 'How long will it take to receive my order?', 'a' => 'Inside Dhaka orders usually arrive within 1–2 business days. Outside Dhaka deliveries typically take 3–5 business days depending on your location.'],
            ['q' => 'Can I change or cancel my order after placing it?', 'a' => 'You can request changes or cancellation within a limited time frame. Please contact our customer service team as soon as possible.'],
            ['q' => 'Do you ship internationally?', 'a' => 'Currently we deliver only within the country. Shipping fees and delivery times vary based on your zone.'],
            ['q' => 'How do I apply a discount code to my order?', 'a' => 'Enter your promotional code in the coupon field on the cart or checkout page. Once applied, the discount is reflected in your order total.'],
            ['q' => 'Is my payment information secure?', 'a' => 'Order and payment details are handled over a secure connection. Mobile banking transaction IDs are stored only to verify your order.'],
            ['q' => 'What should I do if I receive a damaged or incorrect item?', 'a' => 'Contact our customer service within 48 hours of receiving the order and we will arrange a replacement or refund as soon as possible.'],
            ['q' => 'Can I create a wishlist?', 'a' => 'Yes. Click the heart icon on any product to add it to your wishlist, then open the wishlist page to review your saved items.'],
            ['q' => 'What should I do if I forget my password?', 'a' => 'Click "Forgot password" on the login page and follow the instructions to reset it using a verification code.'],
            ['q' => 'How can I contact customer support?', 'a' => 'Use the contact form on our website or call the hotline listed in the footer. Our support team is happy to help.'],
        ];
    }

    private function defaultCookie(): string
    {
        return '<h5 class="mb-2">What are cookies?</h5><p class="mb-4">Cookies are small text files stored by your browser that help a website remember your preferences and improve your experience.</p><h5 class="mb-2">How we use cookies</h5><p class="mb-4">We use cookies to keep your cart and session active, remember your language and recently viewed products, and understand how visitors use the site so we can improve it.</p><h5 class="mb-2">Managing cookies</h5><p>You can clear or block cookies in your browser settings. Some features, such as the shopping cart and login, may not work correctly without cookies.</p>';
    }

    private function defaultTerms(): string
    {
        $site = site_name();

        return "Welcome to {$site}. By placing an order you agree to provide accurate delivery and payment details, accept our shipping timelines, and understand that product availability may change. Orders may be cancelled if payment verification fails. For returns and support, contact us using the details on this website.";
    }

    private function defaultPrivacy(): string
    {
        $site = site_name();

        return "{$site} collects account, order, and delivery information needed to fulfill purchases. We do not sell your personal data. Payment transaction IDs for mobile banking are stored only to verify your order. Contact us to request account updates or deletion where applicable.";
    }

    private function defaultRefund(): string
    {
        $site = site_name();

        return "If you are not entirely satisfied with your purchase, we're here to help. Contact {$site} support to initiate a return or exchange. Products must be in their original condition and packaging. Refunds are processed to the original method of payment after we receive and inspect the returned item.";
    }
}
