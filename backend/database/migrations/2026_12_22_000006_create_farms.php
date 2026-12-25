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
        Schema::create('farm_owners', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('phone', 30)->nullable();
            $table->text('notes')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('farms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('farm_owner_id')->index()->constrained()->restrictOnDelete();
            $table->string('name', 150);
            $table->string('location', 255)->nullable();
            $table->text('notes')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });

        // The one place a purchase price is stored: one per farm and season (D-17). NULL means not agreed yet.
        Schema::create('farm_season_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('season_id')->constrained()->restrictOnDelete();
            $table->foreignId('farm_id')->index()->constrained()->restrictOnDelete();
            $table->bigInteger('purchase_price_per_kg')->nullable();
            $table->timestampTz('price_set_at')->nullable();
            $table->foreignId('price_set_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->unique(['season_id', 'farm_id'], 'farm_season_prices_season_farm_unique');
        });

        Schema::create('farm_season_price_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('farm_season_price_id')->index()->constrained()->restrictOnDelete();
            $table->bigInteger('old_price_per_kg')->nullable();
            $table->bigInteger('new_price_per_kg')->nullable();
            $table->text('reason')->nullable();
            $table->jsonb('impact')->nullable();
            $table->foreignId('changed_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('changed_at')->useCurrent();
        });

        Schema::create('farm_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('season_id')->constrained()->restrictOnDelete();
            $table->foreignId('farm_id')->index()->constrained()->restrictOnDelete();
            $table->integer('agreed_count');
            $table->text('notes')->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->unique(['id', 'season_id']);
            $table->unique(['id', 'season_id', 'farm_id']);
            $table->index(['season_id', 'farm_id']);
            $table->foreign(['season_id', 'farm_id'], 'farm_orders_farm_season_price_fk')
                ->references(['season_id', 'farm_id'])->on('farm_season_prices')->restrictOnDelete();
        });

        Schema::create('farm_order_amendments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('farm_order_id')->index()->constrained()->restrictOnDelete();
            $table->integer('old_count');
            $table->integer('new_count');
            $table->text('reason');
            $table->foreignId('amended_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('amended_at')->useCurrent();
        });

        Schema::create('farm_installments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('farm_order_id');
            $table->unsignedBigInteger('season_id');
            $table->smallInteger('seq');
            $table->date('due_on')->nullable();
            $table->bigInteger('planned_amount')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['farm_order_id', 'seq']);
            $table->unique(['id', 'season_id']);
            $table->foreign(['farm_order_id', 'season_id'])->references(['id', 'season_id'])->on('farm_orders')->restrictOnDelete();
        });

        Schema::create('cows', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('season_id');
            $table->unsignedBigInteger('farm_id');
            $table->unsignedBigInteger('farm_order_id');
            $table->string('tag', 50)->nullable();
            $table->decimal('weight_kg', 8, 2)->nullable();
            $table->timestampTz('weighed_at')->nullable();
            $table->timestampTz('removed_at')->nullable();
            $table->foreignId('removed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('removed_reason')->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->unique(['id', 'season_id']);
            $table->index('farm_order_id');
            $table->foreign(['farm_order_id', 'season_id', 'farm_id'])
                ->references(['id', 'season_id', 'farm_id'])->on('farm_orders')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE farm_season_prices
                ADD CONSTRAINT farm_season_prices_price_check CHECK (purchase_price_per_kg > 0);
            ALTER TABLE farm_orders
                ADD CONSTRAINT farm_orders_agreed_count_check CHECK (agreed_count >= 0);
            ALTER TABLE farm_installments
                ADD CONSTRAINT farm_installments_planned_amount_check CHECK (planned_amount > 0);
            ALTER TABLE cows
                ADD CONSTRAINT cows_weight_check CHECK (weight_kg > 0),
                ADD CONSTRAINT cows_removed_check CHECK ((removed_at IS NULL) = (removed_reason IS NULL));
            CREATE UNIQUE INDEX cows_season_farm_tag_unique ON cows (season_id, farm_id, tag)
                WHERE tag IS NOT NULL AND removed_at IS NULL;

            CREATE TRIGGER farm_season_price_changes_append_only BEFORE UPDATE OR DELETE ON farm_season_price_changes
                FOR EACH ROW EXECUTE FUNCTION forbid_update_delete();
            CREATE TRIGGER farm_order_amendments_append_only BEFORE UPDATE OR DELETE ON farm_order_amendments
                FOR EACH ROW EXECUTE FUNCTION forbid_update_delete();
            SQL);
    }

    public function down(): void
    {
        foreach (['cows', 'farm_installments', 'farm_order_amendments', 'farm_orders', 'farm_season_price_changes', 'farm_season_prices', 'farms', 'farm_owners'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
