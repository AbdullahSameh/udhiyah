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
        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->string('disk', 32);
            $table->string('path', 255)->unique();
            $table->string('mime', 64);
            $table->bigInteger('size');
            $table->char('sha256', 64)->index(); // not unique: one receipt can prove two payments
            $table->string('kind', 16);
            $table->foreignId('uploaded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('purged_at')->nullable();
        });

        // Evidence for a transaction. It never changes an amount (spec §9.5).
        Schema::create('receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained('financial_transactions')->restrictOnDelete();
            $table->foreignId('attachment_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('linked_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('linked_at')->useCurrent();

            $table->unique(['transaction_id', 'attachment_id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE attachments
                ADD CONSTRAINT attachments_size_check CHECK (size > 0),
                ADD CONSTRAINT attachments_kind_check CHECK (kind IN ('image', 'audio', 'document'));

            CREATE TRIGGER receipts_append_only BEFORE UPDATE OR DELETE ON receipts
                FOR EACH ROW EXECUTE FUNCTION forbid_update_delete();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('receipts');
        Schema::dropIfExists('attachments');
    }
};
