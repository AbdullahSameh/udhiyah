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
        // What the business keeps of a cancelled reservation's money (D-27). It isn't a transaction: no money moves.
        Schema::table('reservations', function (Blueprint $table) {
            $table->bigInteger('kept_amount')->default(0);
            $table->text('kept_reason')->nullable();
            $table->timestampTz('kept_set_at')->nullable();
            $table->foreignId('kept_set_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE reservations
                ADD CONSTRAINT reservations_kept_amount_check CHECK (kept_amount >= 0),
                ADD CONSTRAINT reservations_kept_cancelled_check CHECK (kept_amount = 0 OR status = 'cancelled'),
                ADD CONSTRAINT reservations_kept_reason_check CHECK (kept_amount = 0 OR kept_reason IS NOT NULL);
            SQL);
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('kept_set_by_user_id');
            $table->dropColumn(['kept_amount', 'kept_reason', 'kept_set_at']);
        });
    }
};
