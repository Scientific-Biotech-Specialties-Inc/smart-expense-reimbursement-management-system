<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('penalty_settlements')) {
            return;
        }

        Schema::create('penalty_settlements', function (Blueprint $table) {
            $table->id();
            $table->string('settlement_reference', 32)->unique();
            $table->string('transfer_note_code', 32);
            $table->foreignId('cash_advance_id')->constrained('cash_advances')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('company_payment_account_id')->constrained('company_payment_accounts')->restrictOnDelete();
            $table->string('payment_method', 50); // maya | gcash | bank_transfer
            $table->string('payment_provider', 80); // Maya | GCash | BDO | BPI
            $table->string('recipient_account_name', 150);
            $table->string('recipient_account_number', 100);
            $table->decimal('amount_paid', 15, 2);
            $table->date('payment_date');
            $table->string('reference_number', 100);
            $table->string('proof_file_path', 500);
            $table->string('proof_mime_type', 80);
            $table->string('proof_file_hash', 64);
            $table->string('metadata_status', 32)->default('passed'); // passed | clean_no_exif
            $table->json('metadata_flags_json')->nullable();
            $table->string('content_match_status', 32)->default('pending'); // pending | matched | flagged | verification_error
            $table->json('extracted_fields_json')->nullable();
            $table->string('status', 32)->default('pending_verification'); // pending_verification | verified | rejected
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('penalty_payment_id')->nullable()->constrained('penalty_payments')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'ps_user_status_idx');
            $table->index(['cash_advance_id', 'status'], 'ps_ca_status_idx');
            $table->index('proof_file_hash', 'ps_file_hash_idx');
            $table->index('reference_number', 'ps_reference_number_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('penalty_settlements');
    }
};
