<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_heartbeats', function (Blueprint $table) {
            $table->string('name', 64)->primary();
            $table->timestampTz('beat_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_heartbeats');
    }
};
