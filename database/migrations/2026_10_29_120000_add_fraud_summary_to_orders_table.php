<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('fraud_success_rate', 5, 1)->nullable()->after('source');
            $table->string('fraud_risk_level', 20)->nullable()->after('fraud_success_rate');
            $table->string('fraud_risk_label', 40)->nullable()->after('fraud_risk_level');
            $table->timestamp('fraud_checked_at')->nullable()->after('fraud_risk_label');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'fraud_success_rate',
                'fraud_risk_level',
                'fraud_risk_label',
                'fraud_checked_at',
            ]);
        });
    }
};
