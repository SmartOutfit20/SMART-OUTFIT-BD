<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('paid_at')->nullable()->after('payment_status');
            $table->json('payment_meta')->nullable()->after('paid_at');
        });

        $now = now();

        // Publicly documented sandbox credentials for bKash, SSLCommerz and
        // aamarPay. Nagad and EPS issue per-merchant sandbox keys, so those
        // gateways start disabled until the merchant pastes their own.
        $defaults = [
            'pay_gateway_bkash_enabled'      => '1',
            'pay_gateway_bkash_mode'         => 'sandbox',
            'pay_gateway_bkash_app_key'      => '4f6o0cjiki2rfm34kfdadl1eqq',
            'pay_gateway_bkash_app_secret'   => '2is7hdktrekvrbljjh44ll3d9l1dtjo4pasmjvs5vl5qr3fug4b',
            'pay_gateway_bkash_username'     => 'sandboxTokenizedUser02',
            'pay_gateway_bkash_password'     => 'sandboxTokenizedUser02@12345',

            'pay_gateway_nagad_enabled'      => '0',
            'pay_gateway_nagad_mode'         => 'sandbox',
            'pay_gateway_nagad_merchant_id'  => '',
            'pay_gateway_nagad_account_number' => '',
            'pay_gateway_nagad_private_key'  => '',
            'pay_gateway_nagad_pg_public_key' => '',

            'pay_gateway_sslcommerz_enabled' => '1',
            'pay_gateway_sslcommerz_mode'    => 'sandbox',
            'pay_gateway_sslcommerz_store_id' => 'testbox',
            'pay_gateway_sslcommerz_store_password' => 'qwerty',

            'pay_gateway_aamarpay_enabled'   => '1',
            'pay_gateway_aamarpay_mode'      => 'sandbox',
            'pay_gateway_aamarpay_store_id'  => 'aamarpaytest',
            'pay_gateway_aamarpay_signature_key' => 'dbb74894e82415a2f7ff0ec3a97e4183',

            'pay_gateway_eps_enabled'        => '0',
            'pay_gateway_eps_mode'           => 'sandbox',
            'pay_gateway_eps_username'       => '',
            'pay_gateway_eps_password'       => '',
            'pay_gateway_eps_device_type_id' => '',
            'pay_gateway_eps_hash_key'       => '',
            'pay_gateway_eps_merchant_id'    => '',
            'pay_gateway_eps_store_id'       => '',
        ];

        foreach ($defaults as $key => $value) {
            DB::table('settings')->insertOrIgnore([
                'key'        => $key,
                'value'      => $value,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        \App\Models\Setting::forgetCache();
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['paid_at', 'payment_meta']);
        });

        DB::table('settings')->where('key', 'like', 'pay_gateway_%')->delete();

        \App\Models\Setting::forgetCache();
    }
};
