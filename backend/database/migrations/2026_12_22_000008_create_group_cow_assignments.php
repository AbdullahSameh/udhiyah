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
        // One row per time a cow belongs to a group; a change ends the row and adds another.
        Schema::create('group_cow_assignments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('group_id')->index();
            $table->unsignedBigInteger('cow_id')->index();
            $table->unsignedBigInteger('season_id');
            $table->timestampTz('started_at')->useCurrent();
            $table->foreignId('started_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('ended_at')->nullable();
            $table->foreignId('ended_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('end_reason', 16)->nullable();

            $table->foreign(['group_id', 'season_id'])->references(['id', 'season_id'])->on('cow_groups')->restrictOnDelete();
            $table->foreign(['cow_id', 'season_id'])->references(['id', 'season_id'])->on('cows')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE group_cow_assignments
                ADD CONSTRAINT group_cow_assignments_end_reason_check CHECK (end_reason IN ('unassigned', 'replaced')),
                ADD CONSTRAINT group_cow_assignments_ended_check CHECK ((ended_at IS NULL) = (end_reason IS NULL));
            CREATE UNIQUE INDEX group_cow_assignments_active_cow_unique ON group_cow_assignments (cow_id) WHERE ended_at IS NULL;
            CREATE UNIQUE INDEX group_cow_assignments_active_group_unique ON group_cow_assignments (group_id) WHERE ended_at IS NULL;
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('group_cow_assignments');
    }
};
