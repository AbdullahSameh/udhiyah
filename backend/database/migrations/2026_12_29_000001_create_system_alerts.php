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
        // Technical problems: one row each, open until it is over.
        Schema::create('system_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 30);
            $table->unsignedInteger('count')->default(0);
            $table->timestampTz('opened_at');
            $table->timestampTz('told_at');
            $table->timestampTz('reopened_at')->nullable(); // it came back shortly after its end, and nobody was told yet
            $table->timestampTz('closed_at')->nullable();
        });

        DB::unprepared('CREATE UNIQUE INDEX system_alerts_one_open ON system_alerts (kind) WHERE closed_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('system_alerts');
    }
};
