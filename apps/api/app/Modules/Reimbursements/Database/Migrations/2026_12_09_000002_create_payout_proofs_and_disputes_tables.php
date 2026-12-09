<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        // Users module creates user_payout_accounts with the same 2026_12_09_000001 prefix;
        // ensure the reimbursements.payout_account_id FK is attached once both tables exist.
        if (
            Schema::hasTable('reimbursements')
            && Schema::hasTable('user_payout_accounts')
            && Schema::hasColumn('reimbursements', 'payout_account_id')
        ) {
            $hasFk = collect(Schema::getForeignKeys('reimbursements'))
                ->contains(fn (array $fk) => ($fk['columns'] ?? []) === ['payout_account_id']);

            if (!$hasFk) {
                Schema::table('reimbursements', function (Blueprint $table) {
                    $table->foreign('payout_account_id')
                        ->references('id')
                        ->on('user_payout_accounts')
                        ->nullOnDelete();
                });
            }
        }

        if (!Schema::hasTable('payout_proofs')) {
            Schema::create('payout_proofs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('payout_id')->constrained('payouts')->cascadeOnDelete();
                $table->foreignId('uploaded_by')->constrained('users')->cascadeOnDelete();
                $table->enum('uploader_role', ['finance', 'employee']);
                $table->enum('proof_stage', [
                    'disbursement',
                    'dispute_initial',
                    'dispute_official_pdf',
                    'redisbursement',
                ]);
                $table->string('file_path', 255);
                $table->string('masked_file_path', 255)->nullable();
                $table->string('mime_type', 64);
                $table->char('file_hash', 64);
                $table->string('reference_number', 120)->nullable();
                $table->enum('metadata_status', ['passed', 'clean_no_exif', 'failed_tamper']);
                $table->json('metadata_flags_json')->nullable();
                $table->enum('content_match_status', [
                    'pending',
                    'passed',
                    'needs_override',
                    'failed_hard',
                    'overridden',
                    'verification_error',
                ])->default('pending');
                $table->json('extracted_fields_json')->nullable();
                $table->foreignId('override_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('override_reason')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index('payout_id', 'payout_proofs_payout_idx');
                $table->index(['payout_id', 'proof_stage'], 'payout_proofs_payout_stage_idx');
                $table->index('file_hash', 'payout_proofs_file_hash_idx');
                $table->index('reference_number', 'payout_proofs_reference_number_idx');
            });
        }

        if (!Schema::hasTable('payout_disputes')) {
            Schema::create('payout_disputes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('payout_id')->constrained('payouts')->cascadeOnDelete();
                $table->foreignId('opened_by')->constrained('users')->cascadeOnDelete();
                $table->foreignId('initial_proof_id')->constrained('payout_proofs')->cascadeOnDelete();
                $table->foreignId('official_pdf_proof_id')->nullable()->constrained('payout_proofs')->nullOnDelete();
                $table->text('reason');
                $table->enum('status', [
                    'open',
                    'awaiting_official_pdf',
                    'resolved_redisbursed',
                    'resolved_fee_only',
                    'resolved_confirmed',
                    'resolved_tampered',
                ])->default('open');
                $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('resolution_notes')->nullable();
                $table->decimal('difference_amount', 12, 2)->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->timestamps();

                $table->index('payout_id', 'payout_disputes_payout_idx');
                $table->index(['payout_id', 'status'], 'payout_disputes_payout_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_disputes');
        Schema::dropIfExists('payout_proofs');

        if (Schema::hasTable('reimbursements') && Schema::hasColumn('reimbursements', 'payout_account_id')) {
            $hasFk = collect(Schema::getForeignKeys('reimbursements'))
                ->contains(fn (array $fk) => ($fk['columns'] ?? []) === ['payout_account_id']);

            if ($hasFk) {
                Schema::table('reimbursements', function (Blueprint $table) {
                    $table->dropForeign(['payout_account_id']);
                });
            }
        }
    }
};
