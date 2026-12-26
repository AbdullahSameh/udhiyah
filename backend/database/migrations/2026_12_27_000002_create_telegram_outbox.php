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
        // What the bot says is saved together with what it did, and sent afterwards.
        Schema::create('telegram_outbox', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('chat_id');
            $table->string('operation', 8);
            $table->jsonb('payload');
            $table->string('dedupe_key', 100)->unique();
            $table->string('status', 8)->default('pending');
            $table->smallInteger('attempts')->default(0);
            $table->timestampTz('next_attempt_at')->useCurrent();
            $table->bigInteger('telegram_message_id')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('sent_at')->nullable();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE telegram_outbox
                ADD CONSTRAINT telegram_outbox_operation_check CHECK (operation IN ('send', 'edit', 'answer')),
                ADD CONSTRAINT telegram_outbox_status_check CHECK (status IN ('pending', 'sent', 'failed'));
            CREATE INDEX telegram_outbox_pending ON telegram_outbox (id) WHERE status = 'pending';
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_outbox');
    }
};
