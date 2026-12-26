<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What Telegram sent, stored before anything is done with it (NFR-02).
        Schema::create('telegram_updates', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('bot_id');
            $table->bigInteger('update_id');
            $table->string('kind', 32);
            $table->bigInteger('telegram_user_id')->nullable();
            $table->bigInteger('chat_id')->nullable();
            $table->jsonb('payload')->nullable();
            $table->string('status', 16)->default('received');
            $table->smallInteger('attempts')->default(0);
            $table->string('last_error', 100)->nullable(); // an exception class, never a message
            $table->timestampTz('received_at')->useCurrent();
            $table->timestampTz('processed_at')->nullable();

            $table->unique(['bot_id', 'update_id']);
            $table->index(['telegram_user_id', 'status']);
        });

        DB::statement("ALTER TABLE telegram_updates ADD CONSTRAINT telegram_updates_status_check CHECK (status IN ('received', 'processed', 'ignored', 'failed'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_updates');
    }
};
