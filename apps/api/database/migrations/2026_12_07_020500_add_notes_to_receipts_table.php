<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('receipts', 'notes')) {
            Schema::table('receipts', function (Blueprint $table) {
                $table->text('notes')->nullable()->after('admin_notes');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('receipts', 'notes')) {
            Schema::table('receipts', function (Blueprint $table) {
                $table->dropColumn('notes');
            });
        }
    }
};
