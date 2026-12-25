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
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->text('notes')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('customer_phones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->index()->constrained()->restrictOnDelete();
            $table->string('phone_e164', 13)->unique();
            $table->boolean('is_primary');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });

        Schema::create('customer_phone_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->index()->constrained()->restrictOnDelete();
            $table->string('phone_e164', 13)->index();
            $table->boolean('was_primary');
            $table->timestampTz('attached_at')->nullable();
            $table->timestampTz('released_at')->useCurrent();
            $table->foreignId('released_by_user_id')->constrained('users')->restrictOnDelete();
            $table->text('reason');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE customer_phones
                ADD CONSTRAINT customer_phones_e164_format CHECK (phone_e164 ~ '^\+201[0125][0-9]{8}$');
            CREATE UNIQUE INDEX customer_phones_one_primary ON customer_phones (customer_id) WHERE is_primary;
            CREATE TRIGGER customer_phone_history_append_only BEFORE UPDATE OR DELETE ON customer_phone_history
                FOR EACH ROW EXECUTE FUNCTION forbid_update_delete();

            -- At most two numbers. Locking the customer makes simultaneous additions wait for each other.
            CREATE OR REPLACE FUNCTION customer_phones_enforce_limit() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              PERFORM 1 FROM customers WHERE id = NEW.customer_id FOR UPDATE;
              IF (SELECT count(*) FROM customer_phones WHERE customer_id = NEW.customer_id AND id <> NEW.id) >= 2 THEN
                RAISE EXCEPTION 'customer_phone_limit' USING ERRCODE = 'UD001';
              END IF;
              RETURN NEW;
            END $$;
            CREATE TRIGGER customer_phones_limit BEFORE INSERT OR UPDATE OF customer_id ON customer_phones
              FOR EACH ROW EXECUTE FUNCTION customer_phones_enforce_limit();

            -- At COMMIT: every customer has at least one number and exactly one primary.
            CREATE OR REPLACE FUNCTION assert_customer_phone_invariants() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE cid bigint; total int; prim int;
            BEGIN
              IF TG_TABLE_NAME = 'customers' THEN cid := NEW.id;
              ELSIF TG_OP = 'DELETE' THEN cid := OLD.customer_id; ELSE cid := NEW.customer_id; END IF;
              IF NOT EXISTS (SELECT 1 FROM customers WHERE id = cid) THEN RETURN NULL; END IF;
              SELECT count(*), count(*) FILTER (WHERE is_primary) INTO total, prim FROM customer_phones WHERE customer_id = cid;
              IF total < 1 THEN RAISE EXCEPTION 'customer_requires_phone' USING ERRCODE = 'UD002'; END IF;
              IF prim <> 1 THEN RAISE EXCEPTION 'customer_requires_one_primary' USING ERRCODE = 'UD003'; END IF;
              RETURN NULL;
            END $$;
            CREATE CONSTRAINT TRIGGER customers_phone_invariants AFTER INSERT ON customers
              DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION assert_customer_phone_invariants();
            CREATE CONSTRAINT TRIGGER customer_phones_invariants AFTER INSERT OR UPDATE OR DELETE ON customer_phones
              DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION assert_customer_phone_invariants();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_phone_history');
        Schema::dropIfExists('customer_phones');
        Schema::dropIfExists('customers');
        DB::unprepared('DROP FUNCTION customer_phones_enforce_limit(); DROP FUNCTION assert_customer_phone_invariants();');
    }
};
