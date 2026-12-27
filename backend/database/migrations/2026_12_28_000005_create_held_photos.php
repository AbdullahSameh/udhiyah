<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Photos in the team group that came without an operation. Only Telegram's number of the file, never the file.
        Schema::create('telegram_held_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->bigInteger('chat_id');
            $table->bigInteger('message_id');
            $table->string('file_id', 255);
            $table->string('album', 64)->nullable();
            $table->boolean('is_too_big')->default(false);
            $table->boolean('is_refused')->default(false);
            $table->foreignId('draft_id')->nullable()->unique()->constrained('operation_drafts')->cascadeOnDelete();
            $table->timestampTz('sent_at');
            $table->timestampTz('created_at');
            $table->unique(['chat_id', 'message_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_held_photos');
    }
};
