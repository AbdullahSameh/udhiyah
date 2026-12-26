<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What one person is doing in the bot right now. Losing it loses no data.
        Schema::create('telegram_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('link_id')->unique()->constrained('telegram_links')->cascadeOnDelete();
            $table->foreignId('draft_id')->nullable()->index()->constrained('operation_drafts')->nullOnDelete();
            $table->string('awaiting', 40)->nullable();
            $table->jsonb('data')->default('{}');
            $table->timestampTz('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_sessions');
    }
};
