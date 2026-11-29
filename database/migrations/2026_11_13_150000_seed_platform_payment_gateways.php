<?php

use App\Models\PlatformSetting;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Same public sandbox credentials used for store checkout — for SaaS package billing.
        $defaults = [
            'pay_gateway_bkash_enabled' => '1',
            'pay_gateway_bkash_mode' => 'sandbox',
            'pay_gateway_bkash_app_key' => '4f6o0cjiki2rfm34kfdadl1eqq',
            'pay_gateway_bkash_app_secret' => '2is7hdktrekvrbljjh44ll3d9l1dtjo4pasmjvs5vl5qr3fug4b',
            'pay_gateway_bkash_username' => 'sandboxTokenizedUser02',
            'pay_gateway_bkash_password' => 'sandboxTokenizedUser02@12345',

            'pay_gateway_nagad_enabled' => '0',
            'pay_gateway_nagad_mode' => 'sandbox',

            'pay_gateway_sslcommerz_enabled' => '1',
            'pay_gateway_sslcommerz_mode' => 'sandbox',
            'pay_gateway_sslcommerz_store_id' => 'testbox',
            'pay_gateway_sslcommerz_store_password' => 'qwerty',

            'pay_gateway_aamarpay_enabled' => '1',
            'pay_gateway_aamarpay_mode' => 'sandbox',
            'pay_gateway_aamarpay_store_id' => 'aamarpaytest',
            'pay_gateway_aamarpay_signature_key' => 'dbb74894e82415a2f7ff0ec3a97e4183',

            'pay_gateway_eps_enabled' => '0',
            'pay_gateway_eps_mode' => 'sandbox',
        ];

        foreach ($defaults as $key => $value) {
            if (PlatformSetting::query()->where('key', $key)->exists()) {
                continue;
            }
            PlatformSetting::put($key, $value);
        }
    }

    public function down(): void
    {
        // Keep credentials — disabling is safer than wiping live keys on rollback.
    }
};
