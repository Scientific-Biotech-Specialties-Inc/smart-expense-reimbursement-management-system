<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reimbursements', function (Blueprint $table) {
            if (!Schema::hasColumn('reimbursements', 'liquidation_id')) {
                $table->foreignId('liquidation_id')
                    ->nullable()
                    ->after('receipt_id')
                    ->constrained('liquidations')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('reimbursements', function (Blueprint $table) {
            if (Schema::hasColumn('reimbursements', 'liquidation_id')) {
                $table->dropConstrainedForeignId('liquidation_id');
            }
        });
    }
};
