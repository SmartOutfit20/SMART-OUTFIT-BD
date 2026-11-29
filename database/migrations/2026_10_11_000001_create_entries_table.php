<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Generated on the client. Makes offline-sync replays idempotent:
            // the same queued operation can never create a duplicate row.
            $table->uuid('client_uuid')->nullable()->unique();

            $table->string('title');
            $table->string('category', 40)->default('general');
            $table->decimal('amount', 12, 2)->default(0);
            $table->string('status', 20)->default('pending');
            $table->text('notes')->nullable();
            $table->date('entry_date');
            $table->timestamps();

            $table->index(['user_id', 'entry_date']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entries');
    }
};
