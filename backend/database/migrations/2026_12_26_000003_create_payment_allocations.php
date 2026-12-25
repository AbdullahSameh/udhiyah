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
        // What a transaction covers. Moving money voids a row and adds another, so the history is complete.
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('transaction_id')->index();
            $table->unsignedBigInteger('season_id');
            $table->unsignedBigInteger('reservation_id')->nullable()->index();
            $table->unsignedBigInteger('farm_order_id')->nullable()->index();
            $table->unsignedBigInteger('farm_installment_id')->nullable()->index();
            $table->bigInteger('amount');
            $table->string('status', 8)->default('active');
            $table->timestampTz('voided_at')->nullable();
            $table->foreignId('voided_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            // As exact as posted_at: what was saved together with the transaction has the same time.
            $table->timestampTz('created_at', 6)->useCurrent();

            foreach (['transaction_id' => 'financial_transactions', 'reservation_id' => 'reservations', 'farm_order_id' => 'farm_orders', 'farm_installment_id' => 'farm_installments'] as $column => $target) {
                $table->foreign([$column, 'season_id'])->references(['id', 'season_id'])->on($target)->restrictOnDelete();
            }
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE payment_allocations
                ADD CONSTRAINT payment_allocations_amount_check CHECK (amount > 0),
                ADD CONSTRAINT payment_allocations_target_check CHECK (num_nonnulls(reservation_id, farm_order_id, farm_installment_id) = 1),
                ADD CONSTRAINT payment_allocations_status_check CHECK (status IN ('active', 'voided')),
                ADD CONSTRAINT payment_allocations_voided_check CHECK (
                    (status = 'voided') = (voided_at IS NOT NULL) AND (status = 'voided') = (void_reason IS NOT NULL));

            -- The one change ever allowed: active becomes voided, with a reason.
            CREATE OR REPLACE FUNCTION payment_allocations_guard_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              IF TG_OP = 'UPDATE' AND OLD.status = 'active' AND NEW.status = 'voided' AND NEW.void_reason IS NOT NULL
                 AND (NEW.id, NEW.transaction_id, NEW.season_id, NEW.reservation_id, NEW.farm_order_id, NEW.farm_installment_id,
                      NEW.amount, NEW.created_by_user_id, NEW.created_at)
                     IS NOT DISTINCT FROM (OLD.id, OLD.transaction_id, OLD.season_id, OLD.reservation_id, OLD.farm_order_id,
                      OLD.farm_installment_id, OLD.amount, OLD.created_by_user_id, OLD.created_at) THEN
                RETURN NEW;
              END IF;
              RAISE EXCEPTION 'allocation_only_voided_once: %', TG_OP USING ERRCODE = 'UD021';
            END $$;
            CREATE TRIGGER payment_allocations_change BEFORE UPDATE OR DELETE ON payment_allocations
              FOR EACH ROW EXECUTE FUNCTION payment_allocations_guard_change();

            -- Locking the transaction makes simultaneous allocations of it, or its reversal, wait for each other.
            CREATE OR REPLACE FUNCTION payment_allocations_check() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE t financial_transactions%ROWTYPE; target_farm bigint;
            BEGIN
              SELECT * INTO t FROM financial_transactions WHERE id = NEW.transaction_id FOR UPDATE;
              -- A reversal gets its copies in the transaction that posts it, and nothing afterwards.
              IF EXISTS (SELECT 1 FROM financial_transactions WHERE reverses_tx_id = t.id)
                 OR (t.type = 'reversal' AND NOT (TG_OP = 'INSERT' AND t.posted_at = now())) THEN
                RAISE EXCEPTION 'allocations_fixed' USING ERRCODE = 'UD033';
              END IF;
              IF NEW.status <> 'active' THEN RETURN NULL; END IF;

              IF t.customer_id IS NOT NULL THEN
                IF NEW.reservation_id IS NULL THEN RAISE EXCEPTION 'allocation_target' USING ERRCODE = 'UD031'; END IF;
              ELSE
                SELECT o.farm_id INTO target_farm FROM farm_orders o
                  WHERE o.id = coalesce(NEW.farm_order_id, (SELECT farm_order_id FROM farm_installments WHERE id = NEW.farm_installment_id));
                IF t.farm_id IS NULL OR target_farm IS DISTINCT FROM t.farm_id THEN
                  RAISE EXCEPTION 'allocation_target' USING ERRCODE = 'UD031';
                END IF;
              END IF;

              IF (SELECT sum(amount) FROM payment_allocations WHERE transaction_id = t.id AND status = 'active') > t.amount THEN
                RAISE EXCEPTION 'allocations_exceed_transaction' USING ERRCODE = 'UD030';
              END IF;
              RETURN NULL;
            END $$;
            CREATE TRIGGER payment_allocations_consistency AFTER INSERT OR UPDATE ON payment_allocations
              FOR EACH ROW EXECUTE FUNCTION payment_allocations_check();

            -- At COMMIT: a reversal takes the money back from exactly the places its original put it.
            CREATE OR REPLACE FUNCTION assert_reversal_mirrors_original() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              IF EXISTS (
                SELECT 1 FROM (
                  SELECT reservation_id, farm_order_id, farm_installment_id, amount,
                         count(*) FILTER (WHERE transaction_id = NEW.id) AS copies,
                         count(*) FILTER (WHERE transaction_id = NEW.reverses_tx_id) AS originals
                  FROM payment_allocations WHERE transaction_id IN (NEW.id, NEW.reverses_tx_id) AND status = 'active'
                  GROUP BY reservation_id, farm_order_id, farm_installment_id, amount
                ) a WHERE copies <> originals) THEN
                RAISE EXCEPTION 'reversal_allocations_differ' USING ERRCODE = 'UD032';
              END IF;
              RETURN NULL;
            END $$;
            CREATE CONSTRAINT TRIGGER financial_transactions_mirror AFTER INSERT ON financial_transactions
              DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.reverses_tx_id IS NOT NULL)
              EXECUTE FUNCTION assert_reversal_mirrors_original();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER financial_transactions_mirror ON financial_transactions;');
        Schema::dropIfExists('payment_allocations');
        DB::unprepared(<<<'SQL'
            DROP FUNCTION payment_allocations_guard_change();
            DROP FUNCTION payment_allocations_check();
            DROP FUNCTION assert_reversal_mirrors_original();
            SQL);
    }
};
