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
        // Everything one transaction writes to the log gets the same number, so it can be told as one operation.
        // The column comes first and its default afterwards: entries from before keep no number.
        DB::unprepared(<<<'SQL'
            CREATE SEQUENCE IF NOT EXISTS operation_numbers; -- migrate:fresh leaves it behind

            CREATE OR REPLACE FUNCTION current_operation() RETURNS bigint LANGUAGE plpgsql VOLATILE AS $$
            DECLARE number text := current_setting('udhiyah.operation', true);
            BEGIN
                IF coalesce(number, '') = '' THEN
                    number := nextval('operation_numbers')::text;
                    PERFORM set_config('udhiyah.operation', number, true); -- true: until the end of this transaction
                END IF;
                RETURN number::bigint;
            END $$;

            ALTER TABLE audit_logs ADD COLUMN operation_id bigint NULL;
            ALTER TABLE audit_logs ALTER COLUMN operation_id SET DEFAULT current_operation();
            CREATE INDEX audit_logs_operation_index ON audit_logs (operation_id);
            SQL);

        // The primary key is what makes a second notice impossible.
        Schema::create('announced_operations', function (Blueprint $table) {
            $table->unsignedBigInteger('operation_id')->primary();
            $table->foreignId('outbox_id')->nullable()->constrained('telegram_outbox')->nullOnDelete();
            $table->timestampTz('announced_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announced_operations');
        DB::unprepared('ALTER TABLE audit_logs DROP COLUMN operation_id; DROP FUNCTION current_operation(); DROP SEQUENCE operation_numbers;');
    }
};
