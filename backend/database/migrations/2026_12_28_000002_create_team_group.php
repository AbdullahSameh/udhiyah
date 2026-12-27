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
        // The one Telegram group of the team and its settings: a single row, written the first time it is needed.
        Schema::create('team_group', function (Blueprint $table) {
            $table->smallInteger('id')->primary();
            $table->bigInteger('chat_id')->nullable();
            $table->string('title', 255)->nullable();
            $table->string('status', 12)->default('unlinked');
            $table->string('locale', 2)->default('ar');
            $table->time('summary_at')->default('22:00');
            $table->smallInteger('overdue_hours')->default(4);
            $table->char('code_hash', 64)->nullable();
            $table->timestampTz('code_expires_at')->nullable();
            $table->foreignId('linked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('linked_at')->nullable();
            $table->timestampTz('last_summary_at')->nullable();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE team_group
                ADD CONSTRAINT team_group_single CHECK (id = 1),
                ADD CONSTRAINT team_group_status_check CHECK (status IN ('unlinked', 'active', 'paused', 'unreachable')),
                ADD CONSTRAINT team_group_locale_check CHECK (locale IN ('ar', 'en')),
                ADD CONSTRAINT team_group_overdue_check CHECK (overdue_hours BETWEEN 1 AND 72),
                ADD CONSTRAINT team_group_linked_check CHECK ((status = 'unlinked') = (chat_id IS NULL));
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('team_group');
    }
};
