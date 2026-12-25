<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('legacy_transaction_archives') && ! Schema::hasTable('transaction_archives')) {
            Schema::rename('legacy_transaction_archives', 'transaction_archives');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('transaction_archives') && ! Schema::hasTable('legacy_transaction_archives')) {
            Schema::rename('transaction_archives', 'legacy_transaction_archives');
        }
    }
};
