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
        // Append-only: a mistake is reversed and, if needed, replaced by another row.
        Schema::create('financial_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('season_id')->constrained()->restrictOnDelete();
            $table->string('type', 24);
            $table->string('direction', 8);
            $table->bigInteger('amount');
            $table->char('currency', 3)->default('EGP');
            $table->foreignId('account_id')->index()->constrained('financial_accounts')->restrictOnDelete();
            $table->foreignId('to_account_id')->nullable()->index()->constrained('financial_accounts')->restrictOnDelete();
            $table->string('method', 24)->nullable();
            $table->date('occurred_on');
            $table->foreignId('customer_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->foreignId('farm_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->string('outflow_category', 16)->nullable();
            $table->string('payee_text', 150)->nullable();
            $table->string('paid_by_note', 150)->nullable();
            $table->text('reason')->nullable();
            $table->string('external_ref', 100)->nullable();
            $table->string('idempotency_key', 100)->unique();
            $table->unsignedBigInteger('reverses_tx_id')->nullable()->unique();
            $table->unsignedBigInteger('refund_of_tx_id')->nullable()->index();
            $table->unsignedBigInteger('correction_of_tx_id')->nullable()->index();
            $table->unsignedBigInteger('source_draft_id')->nullable(); // drafts come in M3
            $table->foreignId('posted_by_user_id')->constrained('users')->restrictOnDelete();
            // Only the database sets it, with every microsecond: a new reversal is recognized by posted_at = now().
            $table->timestampTz('posted_at', 6)->useCurrent();

            $table->unique(['id', 'season_id']);
            $table->index(['season_id', 'occurred_on']);
            foreach (['reverses_tx_id', 'refund_of_tx_id', 'correction_of_tx_id'] as $column) {
                $table->foreign([$column, 'season_id'])->references(['id', 'season_id'])->on('financial_transactions')->restrictOnDelete();
            }
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE financial_transactions
                ADD CONSTRAINT financial_transactions_amount_check CHECK (amount > 0),
                ADD CONSTRAINT financial_transactions_currency_check CHECK (currency = 'EGP'),
                ADD CONSTRAINT financial_transactions_method_check CHECK (method IN
                    ('cash', 'instapay', 'vodafone_cash', 'other_wallet', 'bank_transfer', 'other')),
                ADD CONSTRAINT financial_transactions_method_required_check CHECK (method IS NOT NULL OR direction = 'internal'),
                ADD CONSTRAINT financial_transactions_category_check CHECK (outflow_category IN ('slaughtering', 'other')),
                ADD CONSTRAINT financial_transactions_direction_check CHECK (
                    (type = 'customer_payment' AND direction = 'in')
                    OR (type IN ('customer_refund', 'farm_payment', 'other_outflow') AND direction = 'out')
                    OR (type = 'transfer' AND direction = 'internal')
                    OR (type = 'reversal' AND direction IN ('in', 'out', 'internal'))),
                -- A reversal takes these from the transaction it reverses; its trigger compares them.
                ADD CONSTRAINT financial_transactions_party_check CHECK (type = 'reversal' OR (
                    (customer_id IS NOT NULL) = (type IN ('customer_payment', 'customer_refund'))
                    AND (farm_id IS NOT NULL) = (type = 'farm_payment')
                    AND (outflow_category IS NOT NULL) = (type = 'other_outflow')
                    AND (to_account_id IS NOT NULL) = (type = 'transfer'))),
                ADD CONSTRAINT financial_transactions_accounts_check CHECK (to_account_id <> account_id),
                ADD CONSTRAINT financial_transactions_reason_check CHECK (
                    type NOT IN ('reversal', 'customer_refund', 'other_outflow') OR btrim(coalesce(reason, '')) <> ''),
                ADD CONSTRAINT financial_transactions_reverses_check CHECK ((type = 'reversal') = (reverses_tx_id IS NOT NULL));

            CREATE TRIGGER financial_transactions_append_only BEFORE UPDATE OR DELETE ON financial_transactions
                FOR EACH ROW EXECUTE FUNCTION forbid_update_delete();

            -- A reversal is the same money going the other way. Locking the original makes a new allocation on it wait.
            CREATE OR REPLACE FUNCTION financial_transactions_check_reversal() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE o financial_transactions%ROWTYPE;
            BEGIN
              SELECT * INTO o FROM financial_transactions WHERE id = NEW.reverses_tx_id FOR UPDATE;
              IF NOT FOUND THEN RETURN NEW; END IF; -- the foreign key reports it
              IF o.type = 'reversal'
                 OR (NEW.season_id, NEW.amount, NEW.method, NEW.customer_id, NEW.farm_id, NEW.outflow_category, NEW.occurred_on)
                    IS DISTINCT FROM (o.season_id, o.amount, o.method, o.customer_id, o.farm_id, o.outflow_category, o.occurred_on)
                 OR NEW.direction <> (CASE o.direction WHEN 'in' THEN 'out' WHEN 'out' THEN 'in' ELSE 'internal' END)
                 OR (o.type = 'transfer' AND (NEW.account_id, NEW.to_account_id) IS DISTINCT FROM (o.to_account_id, o.account_id))
                 OR (o.type <> 'transfer' AND (NEW.account_id, NEW.to_account_id) IS DISTINCT FROM (o.account_id, NULL::bigint)) THEN
                RAISE EXCEPTION 'reversal_differs_from_original' USING ERRCODE = 'UD032';
              END IF;
              RETURN NEW;
            END $$;
            CREATE TRIGGER financial_transactions_reversal BEFORE INSERT ON financial_transactions
              FOR EACH ROW WHEN (NEW.reverses_tx_id IS NOT NULL) EXECUTE FUNCTION financial_transactions_check_reversal();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_transactions');
        DB::unprepared('DROP FUNCTION financial_transactions_check_reversal();');
    }
};
