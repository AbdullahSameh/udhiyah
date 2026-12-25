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
        // Has no balance column: a balance is the opening balance plus the transactions (D-08).
        Schema::create('financial_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('kind', 16);
            $table->char('currency', 3)->default('EGP');
            $table->bigInteger('opening_balance');
            $table->date('opening_balance_on');
            $table->boolean('is_active')->default(true);
            $table->integer('version')->default(1);
            $table->timestampsTz();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE financial_accounts
                ADD CONSTRAINT financial_accounts_kind_check CHECK (kind IN ('cash', 'bank', 'wallet', 'other')),
                ADD CONSTRAINT financial_accounts_currency_check CHECK (currency = 'EGP'),
                ADD CONSTRAINT financial_accounts_opening_balance_check CHECK (opening_balance >= 0);
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_accounts');
    }
};
