<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_digital')->default(false)->after('is_free_shipping');
            $table->string('digital_file_path')->nullable()->after('is_digital');
            $table->string('digital_file_name')->nullable()->after('digital_file_path');
            $table->unsignedInteger('download_limit')->nullable()->after('digital_file_name');
        });

        Schema::create('order_downloads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('token', 64)->unique();
            $table->string('file_path');
            $table->string('file_name')->nullable();
            $table->unsignedInteger('download_count')->default(0);
            $table->unsignedInteger('download_limit')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['order_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_downloads');

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['is_digital', 'digital_file_path', 'digital_file_name', 'download_limit']);
        });
    }
};
