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
        Schema::create('cow_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('season_id')->index()->constrained()->restrictOnDelete();
            $table->string('status', 16)->default('open');
            $table->text('notes')->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->unique(['id', 'season_id']);
        });

        // One row per stay in a group. A change ends the row and adds another, so the history is complete.
        Schema::create('group_members', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('group_id')->index();
            $table->unsignedBigInteger('reservation_id')->index();
            $table->unsignedBigInteger('season_id');
            $table->smallInteger('share_units');
            $table->timestampTz('started_at')->useCurrent();
            $table->foreignId('started_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('ended_at')->nullable();
            $table->foreignId('ended_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('end_reason', 16)->nullable();

            $table->foreign(['group_id', 'season_id'])->references(['id', 'season_id'])->on('cow_groups')->restrictOnDelete();
            $table->foreign(['reservation_id', 'season_id'])->references(['id', 'season_id'])->on('reservations')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE cow_groups
                ADD CONSTRAINT cow_groups_status_check CHECK (status IN ('open', 'closed'));
            ALTER TABLE group_members
                ADD CONSTRAINT group_members_share_units_check CHECK (share_units BETWEEN 60 AND 420),
                ADD CONSTRAINT group_members_end_reason_check CHECK (end_reason IN ('released', 'moved', 'share_changed', 'cancelled')),
                ADD CONSTRAINT group_members_ended_check CHECK ((ended_at IS NULL) = (end_reason IS NULL));
            CREATE UNIQUE INDEX group_members_one_active_per_reservation ON group_members (reservation_id) WHERE ended_at IS NULL;

            -- At most 7 participants and one whole cow. Locking the group makes simultaneous additions wait for each other.
            CREATE OR REPLACE FUNCTION group_members_enforce_capacity() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE members int; units int;
            BEGIN
              IF NEW.ended_at IS NOT NULL THEN RETURN NULL; END IF;
              PERFORM 1 FROM cow_groups WHERE id = NEW.group_id FOR UPDATE;
              SELECT count(*), coalesce(sum(share_units), 0) INTO members, units
                FROM group_members WHERE group_id = NEW.group_id AND ended_at IS NULL;
              IF members > 7 THEN RAISE EXCEPTION 'group_participant_limit' USING ERRCODE = 'UD010'; END IF;
              IF units > 420 THEN RAISE EXCEPTION 'group_capacity_exceeded' USING ERRCODE = 'UD011'; END IF;
              RETURN NULL;
            END $$;
            CREATE TRIGGER group_members_capacity AFTER INSERT OR UPDATE ON group_members
              FOR EACH ROW EXECUTE FUNCTION group_members_enforce_capacity();

            -- At COMMIT: a member's units equal the reservation's, and a cancelled reservation is in no group.
            CREATE OR REPLACE FUNCTION assert_membership_consistency() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE rid bigint;
            BEGIN
              -- IF, not CASE: one expression naming both columns fails on whichever table lacks one (42703)
              IF TG_TABLE_NAME = 'reservations' THEN rid := NEW.id; ELSE rid := NEW.reservation_id; END IF;
              IF EXISTS (SELECT 1 FROM group_members gm JOIN reservations r ON r.id = gm.reservation_id
                         WHERE gm.reservation_id = rid AND gm.ended_at IS NULL AND gm.share_units <> r.share_units) THEN
                RAISE EXCEPTION 'member_share_mismatch' USING ERRCODE = 'UD012'; END IF;
              IF EXISTS (SELECT 1 FROM group_members gm JOIN reservations r ON r.id = gm.reservation_id
                         WHERE gm.reservation_id = rid AND gm.ended_at IS NULL AND r.status = 'cancelled') THEN
                RAISE EXCEPTION 'cancelled_reservation_in_group' USING ERRCODE = 'UD013'; END IF;
              RETURN NULL;
            END $$;
            CREATE CONSTRAINT TRIGGER group_members_consistency AFTER INSERT OR UPDATE ON group_members
              DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION assert_membership_consistency();
            CREATE CONSTRAINT TRIGGER reservations_membership_consistency AFTER UPDATE OF share_units, status ON reservations
              DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION assert_membership_consistency();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER reservations_membership_consistency ON reservations;');
        Schema::dropIfExists('group_members');
        Schema::dropIfExists('cow_groups');
        DB::unprepared('DROP FUNCTION group_members_enforce_capacity(); DROP FUNCTION assert_membership_consistency();');
    }
};
