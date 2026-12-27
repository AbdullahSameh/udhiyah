<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_outbox', function (Blueprint $table) {
            // The operation a message in the group is about: a reply to the message is about it too.
            $table->foreignId('draft_id')->nullable()->index()->constrained('operation_drafts')->nullOnDelete();
            $table->index(['chat_id', 'telegram_message_id']);
        });
    }

    public function down(): void
    {
        Schema::table('telegram_outbox', function (Blueprint $table) {
            $table->dropIndex(['chat_id', 'telegram_message_id']);
            $table->dropConstrainedForeignId('draft_id');
        });
    }
};
