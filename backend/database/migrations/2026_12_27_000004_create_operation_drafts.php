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
        // Something a user started. Nothing in it counts until it is confirmed and posted.
        Schema::create('operation_drafts', function (Blueprint $table) {
            $table->id();
            $table->string('type', 40)->nullable(); // null: a message whose kind nobody chose yet
            $table->string('state', 16)->default('pending');
            $table->integer('version')->default(1);
            $table->foreignId('season_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->foreignId('arrival_season_id')->nullable()->index()->constrained('seasons')->restrictOnDelete(); // the current one when it was opened
            $table->string('channel', 16);
            $table->foreignId('source_update_id')->nullable()->index()->constrained('telegram_updates')->nullOnDelete();
            $table->text('source_text')->nullable();
            $table->jsonb('answers')->default('{}');
            $table->jsonb('accepted_warnings')->default('[]');
            $table->string('basis')->nullable();
            $table->boolean('receipt_missing')->default(false); // a photo was sent and didn't arrive
            $table->jsonb('result')->nullable();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at')->nullable();
            $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['state', 'updated_at']);
        });

        Schema::create('operation_draft_attachments', function (Blueprint $table) {
            $table->foreignId('draft_id')->constrained('operation_drafts')->restrictOnDelete();
            $table->foreignId('attachment_id')->constrained()->restrictOnDelete();
            $table->primary(['draft_id', 'attachment_id']);
        });

        Schema::table('financial_transactions', function (Blueprint $table) {
            $table->foreign('source_draft_id')->references('id')->on('operation_drafts')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE audit_logs ADD CONSTRAINT audit_logs_draft_id_foreign FOREIGN KEY (draft_id) REFERENCES operation_drafts (id) ON DELETE RESTRICT;

            ALTER TABLE operation_drafts
                ADD CONSTRAINT operation_drafts_state_check CHECK (state IN ('pending', 'needs_review', 'posted', 'cancelled')),
                ADD CONSTRAINT operation_drafts_channel_check CHECK (channel IN ('telegram', 'panel')),
                ADD CONSTRAINT operation_drafts_posted_check CHECK (
                    (state = 'posted') = (posted_at IS NOT NULL)
                    AND (state = 'posted') = (confirmed_by_user_id IS NOT NULL)
                    AND (state = 'posted') = (result IS NOT NULL)
                    AND (state <> 'posted' OR type IS NOT NULL)),
                ADD CONSTRAINT operation_drafts_cancelled_check CHECK ((state = 'cancelled') = (cancelled_at IS NOT NULL));

            CREATE OR REPLACE FUNCTION operation_drafts_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
              -- Old messages are deleted one day. What they started stays as it is.
              IF TG_OP = 'UPDATE' AND NEW.source_update_id IS NULL
                AND to_jsonb(NEW) - 'source_update_id' = to_jsonb(OLD) - 'source_update_id' THEN
                RETURN NEW;
              END IF;
              IF OLD.state IN ('posted', 'cancelled') THEN
                RAISE EXCEPTION 'draft_not_open: %', OLD.id USING ERRCODE = 'UD040';
              END IF;
              IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
              IF (OLD.season_id IS NOT NULL AND NEW.season_id IS DISTINCT FROM OLD.season_id)
                OR NEW.arrival_season_id IS DISTINCT FROM OLD.arrival_season_id THEN
                RAISE EXCEPTION 'draft_season_fixed: %', OLD.id USING ERRCODE = 'UD041';
              END IF;
              RETURN NEW;
            END $$;
            CREATE TRIGGER operation_drafts_guard BEFORE UPDATE OR DELETE ON operation_drafts
                FOR EACH ROW EXECUTE FUNCTION operation_drafts_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE audit_logs DROP CONSTRAINT audit_logs_draft_id_foreign; ALTER TABLE financial_transactions DROP CONSTRAINT financial_transactions_source_draft_id_foreign;');
        Schema::dropIfExists('operation_draft_attachments');
        Schema::dropIfExists('operation_drafts');
        DB::unprepared('DROP FUNCTION operation_drafts_guard();');
    }
};
