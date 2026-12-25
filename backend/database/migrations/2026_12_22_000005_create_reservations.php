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
        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('season_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->index()->constrained()->restrictOnDelete();
            $table->string('beneficiary_name', 150)->nullable();
            $table->smallInteger('share_numerator');
            $table->smallInteger('share_denominator');
            $table->smallInteger('share_units');
            $table->string('status', 16)->default('active');
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('cancel_reason')->nullable();
            $table->text('notes')->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->unique(['id', 'season_id'], 'reservations_id_season_unique'); // target of same-season foreign keys
            $table->index(['season_id', 'status']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE reservations
                ADD CONSTRAINT reservations_share_denominator_check CHECK (share_denominator BETWEEN 1 AND 7),
                ADD CONSTRAINT reservations_share_numerator_check CHECK (share_numerator BETWEEN 1 AND share_denominator),
                ADD CONSTRAINT reservations_share_exact_check CHECK (share_units * share_denominator = share_numerator * 420),
                ADD CONSTRAINT reservations_share_units_check CHECK (share_units BETWEEN 60 AND 420),
                ADD CONSTRAINT reservations_status_check CHECK (status IN ('active', 'cancelled')),
                ADD CONSTRAINT reservations_cancelled_at_check CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL));
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('reservations');
    }
};
