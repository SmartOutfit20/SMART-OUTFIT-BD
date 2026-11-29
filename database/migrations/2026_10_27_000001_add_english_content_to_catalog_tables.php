<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->string('name_en', 120)->nullable()->after('name');
            $table->text('description_en')->nullable()->after('description');
            $table->string('meta_title_en', 180)->nullable()->after('meta_title');
            $table->string('meta_description_en', 500)->nullable()->after('meta_description');
            $table->string('meta_keywords_en', 500)->nullable()->after('meta_keywords');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('name_en', 180)->nullable()->after('name');
            $table->text('short_description_en')->nullable()->after('short_description');
            $table->longText('description_en')->nullable()->after('description');
            $table->string('meta_title_en', 180)->nullable()->after('meta_title');
            $table->string('meta_description_en', 500)->nullable()->after('meta_description');
            $table->string('meta_keywords_en', 500)->nullable()->after('meta_keywords');
        });

        Schema::table('landing_pages', function (Blueprint $table) {
            $table->string('title_en', 160)->nullable()->after('title');
            $table->json('content_en')->nullable()->after('content');
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn(['name_en', 'description_en', 'meta_title_en', 'meta_description_en', 'meta_keywords_en']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['name_en', 'short_description_en', 'description_en', 'meta_title_en', 'meta_description_en', 'meta_keywords_en']);
        });

        Schema::table('landing_pages', function (Blueprint $table) {
            $table->dropColumn(['title_en', 'content_en']);
        });
    }
};
