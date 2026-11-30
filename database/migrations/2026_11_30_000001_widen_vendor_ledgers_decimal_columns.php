<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE vendor_ledgers
            MODIFY debit DECIMAL(15, 2) NULL,
            MODIFY credit DECIMAL(15, 2) NULL,
            MODIFY previous_balance DECIMAL(15, 2) NULL,
            MODIFY closing_balance DECIMAL(15, 2) NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE vendor_ledgers
            MODIFY debit DECIMAL(10, 2) NULL,
            MODIFY credit DECIMAL(10, 2) NULL,
            MODIFY previous_balance DECIMAL(10, 2) NULL,
            MODIFY closing_balance DECIMAL(10, 2) NULL');
    }
};
