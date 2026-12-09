<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('company_payment_accounts')) {
            Schema::create('company_payment_accounts', function (Blueprint $table) {
                $table->id();
                $table->string('channel_type', 32); // maya | gcash | bank_transfer
                $table->string('provider_name', 80); // Maya | GCash | BDO | BPI
                $table->string('account_name', 150);
                $table->string('account_number', 100);
                $table->text('instructions')->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['channel_type', 'is_active'], 'cpa_channel_active_idx');
            });
        }

        if (DB::table('company_payment_accounts')->count() === 0) {
            $now = now();
            DB::table('company_payment_accounts')->insert([
                [
                    'channel_type' => 'maya',
                    'provider_name' => 'Maya',
                    'account_name' => 'Science Biotech Specialties Inc.',
                    'account_number' => '09171234501',
                    'instructions' => 'Send via Maya Wallet or Maya Bank Transfer and place the required transfer note in the message/remarks field.',
                    'is_active' => true,
                    'sort_order' => 1,
                    'updated_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'channel_type' => 'gcash',
                    'provider_name' => 'GCash',
                    'account_name' => 'Science Biotech Specialties Inc.',
                    'account_number' => '09171234502',
                    'instructions' => 'Send via GCash Express Send and include the required transfer note in the message field.',
                    'is_active' => true,
                    'sort_order' => 2,
                    'updated_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'channel_type' => 'bank_transfer',
                    'provider_name' => 'BDO',
                    'account_name' => 'Science Biotech Specialties Inc.',
                    'account_number' => '001234567890',
                    'instructions' => 'Transfer via BDO Online / InstaPay / PESONet and enter the required transfer note in the remarks field.',
                    'is_active' => true,
                    'sort_order' => 3,
                    'updated_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'channel_type' => 'bank_transfer',
                    'provider_name' => 'BPI',
                    'account_name' => 'Science Biotech Specialties Inc.',
                    'account_number' => '3091234567',
                    'instructions' => 'Transfer via BPI Online / InstaPay / PESONet and enter the required transfer note in the remarks field.',
                    'is_active' => true,
                    'sort_order' => 4,
                    'updated_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('company_payment_accounts');
    }
};
