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
        Schema::create('seasons', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->smallInteger('year')->unique();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->string('status', 16)->default('open');
            $table->boolean('is_current')->default(false);
            $table->bigInteger('selling_price_per_kg')->nullable();
            $table->timestampTz('selling_price_set_at')->nullable();
            $table->foreignId('selling_price_set_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->bigInteger('slaughter_fee_per_cow')->nullable();
            $table->timestampTz('slaughter_fee_set_at')->nullable();
            $table->foreignId('slaughter_fee_set_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->integer('version')->default(1);
            $table->timestampTz('closed_at')->nullable();
            $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });

        Schema::create('season_price_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('season_id')->index()->constrained()->restrictOnDelete();
            $table->string('field', 32);
            $table->bigInteger('old_value')->nullable();
            $table->bigInteger('new_value')->nullable();
            $table->text('reason')->nullable();
            $table->jsonb('impact')->nullable();
            $table->foreignId('changed_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('changed_at')->useCurrent();
        });

        // A slaughtering fee of 0 means free; NULL means not set yet (D-25).
        DB::unprepared(<<<'SQL'
            ALTER TABLE seasons
                ADD CONSTRAINT seasons_year_check CHECK (year BETWEEN 2000 AND 2100),
                ADD CONSTRAINT seasons_dates_check CHECK (ends_on >= starts_on),
                ADD CONSTRAINT seasons_status_check CHECK (status IN ('open', 'closed')),
                ADD CONSTRAINT seasons_closed_at_check CHECK ((status = 'closed') = (closed_at IS NOT NULL)),
                ADD CONSTRAINT seasons_selling_price_check CHECK (selling_price_per_kg > 0),
                ADD CONSTRAINT seasons_slaughter_fee_check CHECK (slaughter_fee_per_cow >= 0);
            CREATE UNIQUE INDEX seasons_single_current ON seasons (is_current) WHERE is_current;

            ALTER TABLE season_price_changes
                ADD CONSTRAINT season_price_changes_field_check CHECK (field IN ('selling_price_per_kg', 'slaughter_fee_per_cow'));
            CREATE TRIGGER season_price_changes_append_only BEFORE UPDATE OR DELETE ON season_price_changes
                FOR EACH ROW EXECUTE FUNCTION forbid_update_delete();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('season_price_changes');
        Schema::dropIfExists('seasons');
    }
};
