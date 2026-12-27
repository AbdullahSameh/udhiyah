<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The one message in the team group that shows an operation and can change it.
        Schema::create('telegram_group_cards', function (Blueprint $table) {
            $table->foreignId('draft_id')->primary()->constrained('operation_drafts')->cascadeOnDelete();
            $table->foreignId('outbox_id')->nullable()->index()->constrained('telegram_outbox')->nullOnDelete();
            $table->bigInteger('source_message_id');
            $table->string('awaiting', 40)->nullable();
            $table->jsonb('data')->default('{}');
            $table->foreignId('touched_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('touched_at');
            $table->string('shown', 32)->nullable();
            $table->index(['touched_by_user_id', 'touched_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_group_cards');
    }
};
