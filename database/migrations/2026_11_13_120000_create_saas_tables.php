<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('status')->default('trial'); // trial|active|past_due|suspended
            $table->timestamp('trial_ends_at')->nullable();
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->decimal('price', 12, 2)->default(0);
            $table->unsignedInteger('interval_days')->default(30);
            $table->json('limits')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->string('status')->default('trialing'); // trialing|active|past_due|cancelled|expired
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('gateway')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('gateway')->nullable();
            $table->string('trx_id')->nullable();
            $table->string('status')->default('pending'); // pending|paid|failed|cancelled
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        Schema::create('tenant_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('host')->unique();
            $table->boolean('is_primary')->default(false);
            $table->string('verification_token', 64)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create('platform_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->longText('value')->nullable();
            $table->timestamps();
        });

        Schema::create('platform_pages', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique(); // home|pricing|features|contact
            $table->string('title')->nullable();
            $table->json('sections')->nullable();
            $table->boolean('is_published')->default(true);
            $table->timestamps();
        });

        $tenantTables = [
            'users', 'settings', 'categories', 'products', 'banners', 'orders',
            'brands', 'coupons', 'landing_pages', 'vendors', 'newsletter_subscribers',
            'features', 'contact_messages', 'abandoned_checkouts',
        ];

        foreach ($tenantTables as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if (Schema::hasColumn($table, 'tenant_id')) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->foreignId('tenant_id')->nullable()->after('id')->constrained('tenants')->nullOnDelete();
                $blueprint->index('tenant_id');
            });
        }

        if (Schema::hasTable('settings') && Schema::hasColumn('settings', 'key')) {
            Schema::table('settings', function (Blueprint $table) {
                $table->dropUnique(['key']);
            });
            Schema::table('settings', function (Blueprint $table) {
                $table->unique(['tenant_id', 'key']);
            });
        }

        // Backfill: default tenant owns existing data.
        $ownerId = DB::table('users')->where('role', 'admin')->orderBy('id')->value('id')
            ?? DB::table('users')->orderBy('id')->value('id');

        $tenantId = DB::table('tenants')->insertGetId([
            'name' => 'Default Store',
            'slug' => 'store',
            'status' => 'active',
            'trial_ends_at' => null,
            'owner_user_id' => $ownerId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($tenantTables as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id')) {
                DB::table($table)->whereNull('tenant_id')->update(['tenant_id' => $tenantId]);
            }
        }

        // Keep store owner as tenant admin; add a dedicated platform admin if missing.
        if (! DB::table('users')->where('role', 'platform_admin')->exists()) {
            DB::table('users')->insert([
                'name' => 'Platform Admin',
                'email' => 'saas@surokkhait.com',
                'password' => bcrypt('12345678'),
                'role' => 'platform_admin',
                'tenant_id' => null,
                'email_verified_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $planId = DB::table('plans')->insertGetId([
            'name' => 'Starter',
            'slug' => 'starter',
            'price' => 999,
            'interval_days' => 30,
            'limits' => json_encode([
                'products' => 100,
                'orders_per_month' => 500,
                'themes' => 6,
                'custom_domain' => true,
            ]),
            'is_active' => true,
            'sort_order' => 1,
            'description' => 'Perfect for new stores',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('plans')->insert([
            [
                'name' => 'Growth',
                'slug' => 'growth',
                'price' => 1999,
                'interval_days' => 30,
                'limits' => json_encode([
                    'products' => 500,
                    'orders_per_month' => 2000,
                    'themes' => 6,
                    'custom_domain' => true,
                ]),
                'is_active' => true,
                'sort_order' => 2,
                'description' => 'For growing brands',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'name' => 'Business',
                'slug' => 'business',
                'price' => 3999,
                'interval_days' => 30,
                'limits' => json_encode([
                    'products' => 0,
                    'orders_per_month' => 0,
                    'themes' => 6,
                    'custom_domain' => true,
                ]),
                'is_active' => true,
                'sort_order' => 3,
                'description' => 'Unlimited catalog',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('subscriptions')->insert([
            'tenant_id' => $tenantId,
            'plan_id' => $planId,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addYear(),
            'gateway' => 'manual',
            'meta' => json_encode(['seeded' => true]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('tenant_domains')->insert([
            'tenant_id' => $tenantId,
            'host' => 'store.'.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost'),
            'is_primary' => true,
            'verification_token' => bin2hex(random_bytes(16)),
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->seedPlatformCms();
    }

    private function seedPlatformCms(): void
    {
        $settings = [
            'site_name' => 'BD Shoper SaaS',
            'tagline' => 'Launch your online store in minutes',
            'primary_color' => '#0f766e',
            'cta_text' => 'Start free trial',
            'cta_url' => '/register-store',
            'footer_text' => '© {year} BD Shoper. All rights reserved.',
        ];

        foreach ($settings as $key => $value) {
            DB::table('platform_settings')->insert([
                'key' => $key,
                'value' => $value,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('platform_pages')->insert([
            [
                'slug' => 'home',
                'title' => 'Home',
                'sections' => json_encode([
                    'hero' => [
                        'headline' => 'Sell online with your own store',
                        'subheadline' => 'Themes, checkout, payments and custom domain — managed from one admin.',
                        'cta' => 'Create your store',
                    ],
                    'features' => [
                        ['title' => 'Ready themes', 'text' => 'Pick a storefront and go live the same day.'],
                        ['title' => 'BD payments', 'text' => 'bKash, Nagad, SSLCommerz and more.'],
                        ['title' => 'Custom domain', 'text' => 'Connect yourshop.com when you are ready.'],
                    ],
                ]),
                'is_published' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'slug' => 'pricing',
                'title' => 'Pricing',
                'sections' => json_encode([
                    'headline' => 'Simple monthly plans',
                    'subheadline' => 'Start on trial, renew anytime with bKash or SSLCommerz.',
                ]),
                'is_published' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'slug' => 'features',
                'title' => 'Features',
                'sections' => json_encode([
                    'headline' => 'Everything you need to sell',
                    'items' => [
                        'Product catalog & variants',
                        'Flash sale & coupons',
                        'Order & courier tools',
                        'Multi-vendor ready',
                    ],
                ]),
                'is_published' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'slug' => 'contact',
                'title' => 'Contact',
                'sections' => json_encode([
                    'headline' => 'Talk to us',
                    'email' => 'support@example.com',
                    'phone' => '',
                ]),
                'is_published' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_pages');
        Schema::dropIfExists('platform_settings');
        Schema::dropIfExists('tenant_domains');
        Schema::dropIfExists('subscription_payments');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('plans');

        $tenantTables = [
            'users', 'settings', 'categories', 'products', 'banners', 'orders',
            'brands', 'coupons', 'landing_pages', 'vendors', 'newsletter_subscribers',
            'features', 'contact_messages', 'abandoned_checkouts',
        ];

        foreach ($tenantTables as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'tenant_id')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropConstrainedForeignId('tenant_id');
                });
            }
        }

        Schema::dropIfExists('tenants');
    }
};
