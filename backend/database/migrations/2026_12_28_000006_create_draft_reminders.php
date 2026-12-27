<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Unfinished operations the team group was reminded of. Each only once.
        Schema::create('draft_reminders', function (Blueprint $table) {
            $table->foreignId('draft_id')->primary()->constrained('operation_drafts')->cascadeOnDelete();
            $table->timestampTz('reminded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('draft_reminders');
    }
};
