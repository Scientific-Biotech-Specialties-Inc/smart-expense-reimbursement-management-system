<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('penalty_payments')) {
            return;
        }

        Schema::create('penalty_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_advance_id')->constrained('cash_advances')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('reimbursement_id')->nullable()->constrained('reimbursements')->nullOnDelete();
            $table->decimal('amount', 15, 2);
            $table->string('payment_method', 50)->default('reimbursement_deduction');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'cash_advance_id'], 'penalty_payments_user_ca_idx');
            $table->index('reimbursement_id', 'penalty_payments_reimbursement_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('penalty_payments');
    }
};
