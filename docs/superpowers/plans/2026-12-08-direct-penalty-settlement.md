# Direct Liquidation Monetary Penalty Settlement Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use `subagent-driven-development` (recommended) or `executing-plans` to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.
> **Git Governance (A-11):** Do NOT run `git commit` or `git push` unless the user explicitly approves committing changes.

**Goal:** Enable employees to settle overdue liquidation monetary penalties directly (Cash, Bank Transfer, E-wallet with proof upload for Finance verification) and enable Finance/Admin to directly record offline or payroll penalty settlements — all feeding the existing immutable `penalty_payments` FIFO ledger.

**Architecture:** Introduce a `penalty_settlements` parent header table (`pending | approved | rejected`, `source = employee_submission | finance_direct`) and add a nullable `penalty_settlement_id` FK to the existing append-only `penalty_payments` table. `PenaltyPaymentService` shares one atomic FIFO allocation core (`lockForUpdate()` + pre-sync via `PenaltySyncService`) across reimbursement deductions and direct settlements, while `PenaltySettlementService` enforces proof upload (`Storage::disk('supabase')`), duplicate hash/reference detection, password re-verification, anti-self-approval, audit logging, and template notifications.

**Tech Stack:** Laravel 13 (PHP `^8.3`, Modular Monolith), MySQL, Supabase Storage (`Storage::disk('supabase')`), PHPUnit, Vue 3 + Pinia + Tailwind CSS + Lucide Vue Next, Vitest + Vue Test Utils.

**Spec:** [`docs/superpowers/specs/2026-12-08-direct-penalty-settlement-design.md`](../specs/2026-12-08-direct-penalty-settlement-design.md)

## Global Constraints

- **Immutability:** `penalties`, `penalty_payments`, and `audit_logs` remain strictly append-only; `PenaltySettlement` blocks hard deletes via a `deleting()` guard.
- **Module Boundaries:** All new backend code lives in `app/Modules/Penalties` except cross-module FIFO/summary methods in `app/Modules/Shared/Services/PenaltyPaymentService.php`, audit trail integration in `app/Modules/AuditLogs/Services/AuditLogService.php`, and reimbursement deduction preview warning in `app/Modules/Reimbursements`.
- **Auth & Status Codes:** Auth failures return `401`, RBAC/self-approval/IDOR violations return `403`, state/race/duplicate conflicts return `409`, and input validation failures return `422`.
- **Uploads:** JPEG/PNG/PDF only, max `2MB`, stored in `Storage::disk('supabase')` with `try-catch` and cleanup on DB rollback; SHA-256 `proof_file_hash` persisted.
- **UI/UX Standards:** Reuse `BaseButton`, `StatusBadge`, `BaseModal`, `DecisionConfirmationModal`, `ImagePreviewModal`, `BaseUtilityToolbar`, `BasePagination`, `ActionDropdownMenu`, and `SkeletonLoader`; display Medium Date Format (`Dec 8, 2026`) and `PHP 1,250.00` currency; apply `gemini-frontend-design` + `ux-motion` before editing UI files.
- **Canonical Docs:** Update `docs/SERMS.md` first, then record entries in `docs/CHANGELOG.md` and `docs/DOC_CHANGELOG.md`.

---

## File Structure

| Action | File | Responsibility |
| --- | --- | --- |
| Create | `apps/api/app/Modules/Penalties/Database/Migrations/2026_12_08_000003_create_penalty_settlements_table.php` | Create `penalty_settlements` table & indexes |
| Create | `apps/api/app/Modules/Penalties/Database/Migrations/2026_12_08_000004_add_penalty_settlement_id_to_penalty_payments_table.php` | Add nullable `penalty_settlement_id` FK & index to `penalty_payments` |
| Create | `apps/api/app/Modules/Penalties/Models/PenaltySettlement.php` | Eloquent model with constants, casts, relationships, and `deleting()` guard |
| Modify | `apps/api/app/Modules/Penalties/Models/PenaltyPayment.php` | Add direct method constants, `penalty_settlement_id` fillable/cast, and `settlement()` relation |
| Create | `apps/api/app/Modules/Penalties/Exceptions/PenaltySettlementConflictException.php` | Domain exception mapped to `409 Conflict` with optional structured context |
| Modify | `apps/api/app/Modules/Shared/Services/PenaltyPaymentService.php` | Pre-sync daily penalties, extract shared FIFO allocator, add `settleDirectPayment()`, `previewDirectSettlement()`, and pending total SQL helpers |
| Create | `apps/api/app/Modules/Penalties/Services/PenaltySettlementService.php` | Employee submit, Finance direct record, approve, reject, proof upload/cleanup/stream, duplicate checks, notifications, audit logs |
| Create | `apps/api/app/Modules/Penalties/Http/Controllers/PenaltySettlementController.php` | 7 HTTP endpoints under `/api/penalties/settlements` and `/api/penalties/admin/settlements` |
| Modify | `apps/api/app/Modules/Penalties/routes/api.php` | Wire new settlement routes with `auth.external`, `throttle:serms-api`, and `throttle:serms-password` |
| Modify | `apps/api/app/Modules/AuditLogs/Services/AuditLogService.php` | Include `penalty_settlement` & `PENALTY_SETTLED_DIRECT` events in `buildUserPenaltyTrail()` |
| Create | `apps/api/tests/Feature/Penalties/DirectPenaltySettlementTest.php` | Comprehensive PHPUnit feature test suite covering all 12 spec scenarios |
| Modify | `apps/web/src/stores/penalty.js` | Add settlement state & API actions (`fetchMySettlements`, `submitPenaltySettlement`, `fetchAdminSettlements`, `recordDirectSettlement`, `approveSettlement`, `rejectSettlement`) |
| Create | `apps/web/src/components/penalties/PenaltySettlementModal.vue` | Reusable employee + finance direct settlement modal with live FIFO preview & password encryption |
| Create | `apps/web/src/components/penalties/PenaltySettlementModal.test.js` | Vitest tests for modal modes, validation, FIFO preview, and submission |
| Modify | `apps/web/src/views/PenaltiesView.vue` & `PenaltiesView.test.js` | Add "Pay Monetary Penalty" CTA & Direct Payment History section |
| Modify | `apps/web/src/views/admin/AdminPenaltiesView.vue` & `AdminPenaltiesView.test.js` | Add Direct Settlements queue/history tab, Approve/Reject, and Record Direct Payment |
| Modify | `apps/web/src/components/penalties/EmployeePenaltyDetailsModal.vue` | Add Record Direct Payment action button |
| Modify | `apps/web/src/components/reimbursements/PenaltyDeductionSummaryCard.vue` & `PenaltyDeductionSummaryCard.test.js` | Show amber warning callout when `pending_direct_settlement_total > 0` |
| Modify | `docs/SERMS.md`, `docs/CHANGELOG.md`, `docs/DOC_CHANGELOG.md` | Document direct penalty settlement workflow and changelog entries |

---

### Task 1: Schema Migrations & Models (`PenaltySettlement` + `PenaltyPayment` FK)

**Files:**
- Create: `apps/api/app/Modules/Penalties/Database/Migrations/2026_12_08_000003_create_penalty_settlements_table.php`
- Create: `apps/api/app/Modules/Penalties/Database/Migrations/2026_12_08_000004_add_penalty_settlement_id_to_penalty_payments_table.php`
- Create: `apps/api/app/Modules/Penalties/Models/PenaltySettlement.php`
- Modify: `apps/api/app/Modules/Penalties/Models/PenaltyPayment.php`
- Test: `apps/api/tests/Feature/Penalties/DirectPenaltySettlementTest.php`

**Interfaces:**
- Produces:
  - `PenaltySettlement` model with constants `SOURCE_EMPLOYEE_SUBMISSION`, `SOURCE_FINANCE_DIRECT`, `STATUS_PENDING`, `STATUS_APPROVED`, `STATUS_REJECTED`, `METHOD_CASH`, `METHOD_BANK_TRANSFER`, `METHOD_E_WALLET`, `METHOD_PAYROLL_DEDUCTION`, `EMPLOYEE_ALLOWED_METHODS`, `ALL_METHODS`, and relations `user()`, `submitter()`, `reviewer()`, `payments()`.
  - `PenaltyPayment` constants `METHOD_CASH`, `METHOD_BANK_TRANSFER`, `METHOD_E_WALLET`, `METHOD_PAYROLL_DEDUCTION`, column `penalty_settlement_id`, relation `settlement()`.

- [ ] **Step 1: Write failing model & immutability test**

Create `apps/api/tests/Feature/Penalties/DirectPenaltySettlementTest.php`:

```php
<?php

namespace Tests\Feature\Penalties;

use App\Modules\Penalties\Models\PenaltyPayment;
use App\Modules\Penalties\Models\PenaltySettlement;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DirectPenaltySettlementTest extends TestCase
{
    use RefreshDatabase;

    public function test_penalty_settlement_table_and_delete_guard_exist(): void
    {
        $this->assertTrue(Schema::hasTable('penalty_settlements'));
        $this->assertTrue(Schema::hasColumn('penalty_payments', 'penalty_settlement_id'));

        $user = User::factory()->create();
        $settlement = PenaltySettlement::create([
            'user_id' => $user->id,
            'submitted_by' => $user->id,
            'source' => PenaltySettlement::SOURCE_EMPLOYEE_SUBMISSION,
            'amount' => 150.00,
            'payment_method' => PenaltySettlement::METHOD_CASH,
            'payment_date' => now()->toDateString(),
            'status' => PenaltySettlement::STATUS_PENDING,
        ]);

        $this->expectException(\RuntimeException::class);
        $settlement->delete();
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run (from `apps/api`):
```powershell
php artisan test --filter=DirectPenaltySettlementTest
```
Expected: FAIL (`Class "App\Modules\Penalties\Models\PenaltySettlement" not found` or missing table).

- [ ] **Step 3: Create the two migrations**

Create `apps/api/app/Modules/Penalties/Database/Migrations/2026_12_08_000003_create_penalty_settlements_table.php`:

```php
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
            $table->string('reference_code', 40)->nullable()->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('submitted_by')->constrained('users')->cascadeOnDelete();
            $table->string('source', 30)->default('employee_submission');
            $table->decimal('amount', 15, 2);
            $table->string('payment_method', 30);
            $table->string('payment_reference', 120)->nullable();
            $table->date('payment_date');
            $table->string('proof_path', 500)->nullable();
            $table->char('proof_file_hash', 64)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status'], 'penalty_settlements_user_status_idx');
            $table->index(['status', 'created_at'], 'penalty_settlements_status_created_idx');
            $table->index('proof_file_hash', 'penalty_settlements_proof_hash_idx');
            $table->index(['payment_method', 'payment_reference'], 'penalty_settlements_method_ref_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('penalty_settlements');
    }
};
```

Create `apps/api/app/Modules/Penalties/Database/Migrations/2026_12_08_000004_add_penalty_settlement_id_to_penalty_payments_table.php`:

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('penalty_payments') || Schema::hasColumn('penalty_payments', 'penalty_settlement_id')) {
            return;
        }

        Schema::table('penalty_payments', function (Blueprint $table) {
            $table->foreignId('penalty_settlement_id')
                ->nullable()
                ->after('reimbursement_id')
                ->constrained('penalty_settlements')
                ->nullOnDelete();

            $table->index('penalty_settlement_id', 'penalty_payments_settlement_idx');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('penalty_payments') || !Schema::hasColumn('penalty_payments', 'penalty_settlement_id')) {
            return;
        }

        Schema::table('penalty_payments', function (Blueprint $table) {
            $table->dropIndex('penalty_payments_settlement_idx');
            $table->dropConstrainedForeignId('penalty_settlement_id');
        });
    }
};
```

- [ ] **Step 4: Create `PenaltySettlement` model and update `PenaltyPayment` model**

Create `apps/api/app/Modules/Penalties/Models/PenaltySettlement.php`:

```php
<?php

namespace App\Modules\Penalties\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Header record for direct (non-reimbursement) monetary penalty payments.
 */
class PenaltySettlement extends Model
{
    public const SOURCE_EMPLOYEE_SUBMISSION = 'employee_submission';
    public const SOURCE_FINANCE_DIRECT = 'finance_direct';

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    public const METHOD_CASH = 'cash';
    public const METHOD_BANK_TRANSFER = 'bank_transfer';
    public const METHOD_E_WALLET = 'e_wallet';
    public const METHOD_PAYROLL_DEDUCTION = 'payroll_deduction';

    public const EMPLOYEE_ALLOWED_METHODS = [
        self::METHOD_CASH,
        self::METHOD_BANK_TRANSFER,
        self::METHOD_E_WALLET,
    ];

    public const ALL_METHODS = [
        self::METHOD_CASH,
        self::METHOD_BANK_TRANSFER,
        self::METHOD_E_WALLET,
        self::METHOD_PAYROLL_DEDUCTION,
    ];

    protected $table = 'penalty_settlements';

    protected $fillable = [
        'reference_code',
        'user_id',
        'submitted_by',
        'source',
        'amount',
        'payment_method',
        'payment_reference',
        'payment_date',
        'proof_path',
        'proof_file_hash',
        'notes',
        'status',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'submitted_by' => 'integer',
        'reviewed_by' => 'integer',
        'amount' => 'decimal:2',
        'payment_date' => 'date:Y-m-d',
        'reviewed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::deleting(function () {
            throw new \RuntimeException('Immutable breach: deleting penalty_settlements records is strictly prohibited.');
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function payments()
    {
        return $this->hasMany(PenaltyPayment::class, 'penalty_settlement_id');
    }
}
```

Update `apps/api/app/Modules/Penalties/Models/PenaltyPayment.php`:
- Add constants `METHOD_CASH = 'cash'`, `METHOD_BANK_TRANSFER = 'bank_transfer'`, `METHOD_E_WALLET = 'e_wallet'`, `METHOD_PAYROLL_DEDUCTION = 'payroll_deduction'`.
- Add `'penalty_settlement_id'` to `$fillable` and `'penalty_settlement_id' => 'integer'` to `$casts`.
- Add `public function settlement() { return $this->belongsTo(PenaltySettlement::class, 'penalty_settlement_id'); }`.

- [ ] **Step 5: Run test to verify it passes**

Run (from `apps/api`):
```powershell
php artisan test --filter=DirectPenaltySettlementTest
```
Expected: PASS (1 test passing).

---

### Task 2: `PenaltyPaymentService` Shared FIFO Allocator, Pre-Sync & Pending Totals

**Files:**
- Create: `apps/api/app/Modules/Penalties/Exceptions/PenaltySettlementConflictException.php`
- Modify: `apps/api/app/Modules/Shared/Services/PenaltyPaymentService.php`
- Test: `apps/api/tests/Feature/Penalties/DirectPenaltySettlementTest.php`

**Interfaces:**
- Consumes: `PenaltySettlement`, `PenaltyPayment`, `PenaltySyncService::syncAdvance()`, `AuditLogService::log()`.
- Produces:
  - `PenaltySettlementConflictException(string $message, array $context = [])` (HTTP 409 domain exception).
  - `PenaltyPaymentService::syncUserOverdueAdvances(int $userId): void`
  - `PenaltyPaymentService::getPendingSettlementTotalForUser(int $userId): float`
  - `PenaltyPaymentService::getPendingSettlementTotalsByUser(?array $userIds = null): array`
  - `PenaltyPaymentService::previewDirectSettlement(int $userId, float $amount): array`
  - `PenaltyPaymentService::settleDirectPayment(PenaltySettlement $settlement, User $actor, string $ipAddress): array`
  - `PenaltyPaymentService::previewDeduction()` extended with `'pending_direct_settlement_total' => float`.

- [ ] **Step 1: Write failing unit/feature tests for FIFO direct settlement & stale-balance conflict**

Add to `apps/api/tests/Feature/Penalties/DirectPenaltySettlementTest.php`:
- `test_settle_direct_payment_allocates_fifo_across_multiple_advances_and_updates_balances`: Creates 2 overdue CAs (`CA-1` with PHP 200 penalty, `CA-2` with PHP 300 penalty), settles PHP 350 directly inside `DB::transaction()`, asserts `CA-1` unpaid = `0`, `CA-2` unpaid = `150`, both `outstanding_balance` decremented, `penalty_payments` has 2 rows linked to `penalty_settlement_id`, and `PENALTY_SETTLED_DIRECT` audit logs exist.
- `test_settle_direct_payment_throws_conflict_when_live_unpaid_is_less_than_settlement_amount`: Asserts `PenaltySettlementConflictException` is thrown with `live_unpaid_total` in context.

- [ ] **Step 2: Run test to verify it fails**

Run:
```powershell
php artisan test --filter=DirectPenaltySettlementTest
```
Expected: FAIL (missing `PenaltySettlementConflictException` / `settleDirectPayment`).

- [ ] **Step 3: Create `PenaltySettlementConflictException` and update `PenaltyPaymentService`**

Create `apps/api/app/Modules/Penalties/Exceptions/PenaltySettlementConflictException.php`:

```php
<?php

namespace App\Modules\Penalties\Exceptions;

use RuntimeException;

class PenaltySettlementConflictException extends RuntimeException
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        string $message,
        private readonly array $context = [],
        int $code = 409
    ) {
        parent::__construct($message, $code);
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->context;
    }
}
```

Update `apps/api/app/Modules/Shared/Services/PenaltyPaymentService.php`:
1. Add `syncUserOverdueAdvances(int $userId): void` calling `app(PenaltySyncService::class)->syncAdvance($advance, true)` for eligible overdue `CashAdvance` rows of `$userId`.
2. Add `getPendingSettlementTotalForUser(int $userId): float` and `getPendingSettlementTotalsByUser(?array $userIds = null): array` querying `penalty_settlements` where `status = 'pending'` using SQL `SUM(amount)`.
3. In `previewDeduction()`, add `'pending_direct_settlement_total' => $this->getPendingSettlementTotalForUser($userId)`.
4. Add `previewDirectSettlement(int $userId, float $amount): array` returning `unpaid_penalty_total`, `pending_settlement_total`, `available_payable_amount`, `payment_amount`, `remaining_penalty_after`, and FIFO `allocations`.
5. Extract private `allocateFifoPayments(...)` helper used by both `settleViaReimbursement()` and `settleDirectPayment(PenaltySettlement $settlement, User $actor, string $ipAddress): array`:
   - In `settleDirectPayment()`, call `getUnpaidPenaltiesForUser((int) $settlement->user_id, true)`.
   - If `$unpaidTotal < round((float) $settlement->amount, 2)`: throw `new PenaltySettlementConflictException(...)` with `['live_unpaid_total' => $unpaidTotal, 'requested_amount' => round((float) $settlement->amount, 2)]`.
   - Write immutable `PenaltyPayment` rows with `'penalty_settlement_id' => $settlement->id`, `'payment_method' => $settlement->payment_method`, `'reimbursement_id' => null`, `'recorded_by' => $actor->id`, update `cash_advances.outstanding_balance`, and write `PENALTY_SETTLED_DIRECT` audit logs.

- [ ] **Step 4: Run tests to verify both new and existing penalty deduction tests pass**

Run:
```powershell
php artisan test --filter="DirectPenaltySettlementTest|ReimbursementPenaltyDeductionTest"
```
Expected: PASS (all existing reimbursement deduction tests remain green + new direct FIFO tests pass).

---

### Task 3: `PenaltySettlementService` (Submit, Direct Record, Approve, Reject, Proof Lifecycle & Notifications)

**Files:**
- Create: `apps/api/app/Modules/Penalties/Services/PenaltySettlementService.php`
- Modify: `apps/api/app/Modules/AuditLogs/Services/AuditLogService.php`
- Test: `apps/api/tests/Feature/Penalties/DirectPenaltySettlementTest.php`

**Interfaces:**
- Consumes: `PenaltyPaymentService`, `PenaltySettlement`, `Storage::disk('supabase')`, `AuditLogService::log()`, `NotificationService`.
- Produces:
  - `PenaltySettlementService::getEmployeeSettlementSummary(User $user, int $perPage = 10): array`
  - `PenaltySettlementService::getAdminSettlements(array $filters): array`
  - `PenaltySettlementService::submitByEmployee(User $employee, array $validated, UploadedFile $proof, string $ipAddress): PenaltySettlement`
  - `PenaltySettlementService::recordByFinance(User $actor, User $employee, array $validated, ?UploadedFile $proof, string $ipAddress): array`
  - `PenaltySettlementService::approve(PenaltySettlement $settlement, User $actor, string $ipAddress): array`
  - `PenaltySettlementService::reject(PenaltySettlement $settlement, User $actor, string $reason, string $ipAddress): PenaltySettlement`
  - `PenaltySettlementService::resolveProofStream(PenaltySettlement $settlement): array`

- [ ] **Step 1: Implement `PenaltySettlementService`**

Create `apps/api/app/Modules/Penalties/Services/PenaltySettlementService.php` implementing:
- Duplicate checks before upload/insert:
  - `assertNoDuplicateProofHash(string $hash): void` — checks `PenaltySettlement::whereIn('status', ['pending', 'approved'])->where('proof_file_hash', $hash)->exists()` → throws `PenaltySettlementConflictException` (`409`).
  - `assertNoDuplicatePaymentReference(string $method, ?string $reference): void` — for `bank_transfer` / `e_wallet`, checks case-insensitive trimmed `(payment_method, payment_reference)` in `pending`/`approved` → throws `PenaltySettlementConflictException` (`409`).
- Proof storage helper:
  - `storeProof(UploadedFile $file, int $userId): array{path: string, hash: string}` — computes `hash_file('sha256', $file->getRealPath())`, runs duplicate hash check, uploads to `Storage::disk('supabase')->putFile("penalty-settlements/{$userId}", $file)` inside `try-catch` (logs context and throws on failure).
  - `cleanupProof(?string $path): void` — deletes from `Storage::disk('supabase')` inside `try-catch` (logs warning on cleanup failure, never swallows primary exception).
- Transaction atomicity & locks:
  - `submitByEmployee`: syncs daily penalties (`syncUserOverdueAdvances`), uploads proof, opens `DB::transaction()`, locks overdue `cash_advances` (`lockForUpdate()`), verifies `amount <= max(0, live_unpaid - pending_sum)` (throws `ValidationException` `422` if exceeded), creates `PenaltySettlement`, sets `reference_code = sprintf('PS-%s-%d', now()->format('Ymd'), $settlement->id)`, writes `PENALTY_SETTLEMENT_SUBMITTED` audit log, and dispatches admin notification in `DB::afterCommit()`. On `\Throwable`, calls `cleanupProof($proofPath)` and rethrows.
  - `recordByFinance`: blocks self-recording (`403` via `AuthorizationException`), syncs daily penalties, uploads optional proof, opens `DB::transaction()`, locks overdue `cash_advances`, creates `PenaltySettlement` (`source = 'finance_direct'`, `status = 'approved'`, `reviewed_by = $actor->id`, `reviewed_at = now()`), calls `PenaltyPaymentService::settleDirectPayment()`, logs `PENALTY_SETTLEMENT_APPROVED`, notifies employee in `DB::afterCommit()`. Cleans up proof on `\Throwable`.
  - `approve`: blocks self-approval (`403`), syncs daily penalties, opens `DB::transaction()`, locks `PenaltySettlement::where('id', $settlement->id)->lockForUpdate()->firstOrFail()`, verifies `status === 'pending'` (else throws `PenaltySettlementConflictException` `409`), calls `PenaltyPaymentService::settleDirectPayment()`, transitions `status = 'approved'`, `reviewed_by`, `reviewed_at`, logs `PENALTY_SETTLEMENT_APPROVED`, notifies employee in `DB::afterCommit()`.
  - `reject`: blocks self-rejection (`403`), opens `DB::transaction()`, locks `PenaltySettlement`, verifies `status === 'pending'` (else `409`), updates `status = 'rejected'`, `reviewed_by`, `reviewed_at`, `rejection_reason = trim($reason)`, logs `PENALTY_SETTLEMENT_REJECTED` (`after_state.comment = trim($reason)`), notifies employee in `DB::afterCommit()`.

- [ ] **Step 2: Surface direct settlement events in `AuditLogService::buildUserPenaltyTrail()`**

Modify `apps/api/app/Modules/AuditLogs/Services/AuditLogService.php`:
- Include `PENALTY_SETTLED_VIA_REIMBURSEMENT` and `PENALTY_SETTLED_DIRECT` in the `cash_advance` `action_type` filter.
- Query user's `PenaltySettlement` IDs and add an `orWhere` branch for `entity_type = 'penalty_settlement'` with `whereIn('entity_id', $settlementIds)` (guarded with `!empty($settlementIds)` so `audit_logs_entity_action_idx` is always used).

- [ ] **Step 3: Run existing penalty & audit tests**

Run:
```powershell
php artisan test --filter="PenaltyModuleTest|DirectPenaltySettlementTest"
```
Expected: PASS.

---

### Task 4: `PenaltySettlementController`, Routes & Full Backend Feature Test Suite

**Files:**
- Create: `apps/api/app/Modules/Penalties/Http/Controllers/PenaltySettlementController.php`
- Modify: `apps/api/app/Modules/Penalties/routes/api.php`
- Modify: `apps/api/tests/Feature/Penalties/DirectPenaltySettlementTest.php`

**Interfaces:**
- Consumes: `PenaltySettlementService`, `PasswordVerificationService::verify()`.
- Produces HTTP API under `/api/penalties`:
  - `GET /settlements/me`
  - `POST /settlements`
  - `GET /settlements/{id}/proof`
  - `GET /admin/settlements`
  - `POST /admin/settlements` (`throttle:serms-password`)
  - `POST /admin/settlements/{id}/approve` (`throttle:serms-password`)
  - `POST /admin/settlements/{id}/reject` (`throttle:serms-password`)

- [ ] **Step 1: Create `PenaltySettlementController` and wire routes**

Create `apps/api/app/Modules/Penalties/Http/Controllers/PenaltySettlementController.php`:
- Trim `payment_reference`, `notes`, and `rejection_reason` before `$request->validate(...)`.
- Validate `amount`: `['required', 'numeric', 'gt:0', 'max:9999999999.99', 'regex:/^\d+(\.\d{1,2})?$/']`.
- Validate `payment_date`: `['required', 'date', 'before_or_equal:' . now(config('app.timezone'))->toDateString()]`.
- Validate `proof`: `['required', 'file', 'mimes:jpeg,jpg,png,pdf', 'max:2048']` on `submit`, and `['nullable', 'file', 'mimes:jpeg,jpg,png,pdf', 'max:2048']` on `adminRecord`.
- Enforce `PasswordVerificationService::verify($request, (string) $request->input('password', ''))` on `adminRecord`, `adminApprove`, and `adminReject` (returning `422` if invalid).
- Catch `PenaltySettlementConflictException` and return `response()->json(['message' => $e->getMessage(), 'data' => $e->context()], 409)`.
- On `proof(Request $request, int $id)`: verify `$settlement->user_id === $user->id || $user->hasAdminPrivileges()` (else `403`), check `proof_path` exists (else `404`), stream file from `Storage::disk('supabase')` with proper `Content-Type` inside `try-catch`.

Update `apps/api/app/Modules/Penalties/routes/api.php`:

```php
Route::middleware(['auth.external', 'throttle:serms-api'])->group(function () {
    Route::get('/me', [PenaltyController::class, 'me']);

    Route::get('/settlements/me', [PenaltySettlementController::class, 'me']);
    Route::post('/settlements', [PenaltySettlementController::class, 'submit']);
    Route::get('/settlements/{id}/proof', [PenaltySettlementController::class, 'proof'])->whereNumber('id');

    Route::prefix('admin')->group(function () {
        Route::get('/overview', [PenaltyController::class, 'adminOverview']);
        Route::get('/strikes', [PenaltyController::class, 'adminStrikes']);
        Route::get('/users/{userId}', [PenaltyController::class, 'adminUserDetail'])->whereNumber('userId');

        Route::get('/settlements', [PenaltySettlementController::class, 'adminIndex']);
        Route::post('/settlements', [PenaltySettlementController::class, 'adminRecord'])
            ->middleware('throttle:serms-password');
        Route::post('/settlements/{id}/approve', [PenaltySettlementController::class, 'adminApprove'])
            ->whereNumber('id')
            ->middleware('throttle:serms-password');
        Route::post('/settlements/{id}/reject', [PenaltySettlementController::class, 'adminReject'])
            ->whereNumber('id')
            ->middleware('throttle:serms-password');
    });
});
```

- [ ] **Step 2: Add all 12 spec test cases to `DirectPenaltySettlementTest.php`**

Cover every scenario in Spec Section 8:
1. Employee submits partial & full direct payments (`cash`, `bank_transfer`, `e_wallet`) with fake `Storage::fake('supabase')` proof → `201`, `status = pending`, audit log created.
2. Finance approves pending settlement → multi-CA FIFO `penalty_payments`, `outstanding_balance` decremented, `PENALTY_SETTLEMENT_APPROVED` + `PENALTY_SETTLED_DIRECT` logged.
3. Finance directly records `payroll_deduction` / `cash` (with and without proof) → `201`, immediate `approved` + FIFO `penalty_payments`.
4. Finance rejects pending settlement with valid reason → `status = rejected`, zero `penalty_payments`, `PENALTY_SETTLEMENT_REJECTED` logged; whitespace-only / `< 10` char reason → `422`.
5. Repeated approval on already-approved settlement → `409 Conflict`, `penalty_payments` count unchanged.
6. Reimbursement payout settles penalty while direct submission is `pending` → subsequent approval returns `409 Conflict` with live remaining balance.
7. Validation boundaries: `0`, `-10`, `0.001`, `amount > (unpaid - pending)`, `payroll_deduction` by employee, missing `payment_reference` for `e_wallet`/`bank_transfer`, future `payment_date` → `422`.
8. Duplicate `proof_file_hash` or duplicate `(payment_method, payment_reference)` in `pending`/`approved` → `409 Conflict`.
9. RBAC & IDOR: Finance self-approval/self-recording → `403`; non-admin calling admin endpoints → `403`; Employee B accessing Employee A's proof → `403`; mass-assigned `user_id`/`status` ignored.
10. Employee with active strike hold can still `POST /api/penalties/settlements` → `201 Created`.
11. Storage upload exception → `500`/`503` with zero `penalty_settlements` rows; DB failure after upload → uploaded proof deleted from `supabase` disk.
12. `LiquidationController::revert()` subtracts direct `penalty_payments` when recomputing `restoredBalance`.

- [ ] **Step 3: Run the full backend penalty & reimbursement test suites**

Run (from `apps/api`):
```powershell
php artisan test --filter="DirectPenaltySettlementTest|ReimbursementPenaltyDeductionTest|PenaltyModuleTest|PenaltyLogicTest|PenaltyCapTest"
```
Expected: ALL PASS.

---

### Task 5: Frontend Pinia Store (`usePenaltyStore`) & Reusable `PenaltySettlementModal.vue`

> **Mandatory UI Gate (A-13):** Before writing or editing any Vue component in Tasks 5–7, read both `C:\Users\mobar\.gemini\config\plugins\demolab\skills\gemini-frontend-design\SKILL.md` and `C:\Users\mobar\.gemini\config\skills\ux-motion\SKILL.md`.

**Files:**
- Modify: `apps/web/src/stores/penalty.js`
- Create: `apps/web/src/components/penalties/PenaltySettlementModal.vue`
- Create: `apps/web/src/components/penalties/PenaltySettlementModal.test.js`

**Interfaces:**
- Consumes: `/api/serms/penalties/settlements/*`, `apiFetch`, `extractErrorMessage`, `unwrapPayload`, existing client-side password encryption helper (`encryptPayload` / `usePasswordEncryption` — inspect `GrantPayoutModal.vue` / `DecisionConfirmationModal.vue` to reuse exact helper per A-09).
- Produces:
  - `usePenaltyStore`: `mySettlementsSummary`, `adminSettlements`, `isSettlementSubmitting`, `fetchMySettlements()`, `submitPenaltySettlement(formData)`, `fetchAdminSettlements(params)`, `recordDirectSettlement(formData)`, `approveSettlement(id, passwordPayload)`, `rejectSettlement(id, { reason, ...passwordPayload })`.
  - `PenaltySettlementModal.vue` props: `isOpen`, `mode` (`'employee' | 'finance'`), `employee` (id, name, unpaidPenaltyTotal, pendingSettlementTotal, overdueAdvances), emits `close`, `submitted`.

- [ ] **Step 1: Extend `apps/web/src/stores/penalty.js`**

Add reactive state and actions matching the existing `apiFetch` / `unwrapPayload` / `extractErrorMessage` conventions (note: for `FormData` uploads, do not force `Content-Type: application/json` so the browser sets the multipart boundary).

- [ ] **Step 2: Build `PenaltySettlementModal.vue` (reusing `BaseModal`, `BaseButton`, `StatusBadge`)**

- Renders live unpaid penalty total, pending submissions total, and available payable balance (`PHP X,XXX.XX`).
- Computes real-time client-side FIFO preview across `employee.overdueAdvances` as `amount` changes.
- `employee` mode: methods `Cash`, `Bank Transfer`, `E-wallet`; required file input (`accept="image/jpeg,image/png,application/pdf"`, client-side `<= 2MB` check with inline error); required `payment_reference` for `bank_transfer` / `e_wallet`.
- `finance` mode: adds `Payroll / Salary Deduction`, optional proof file input, and client-encrypted password input (reusing the exact encryption helper from `DecisionConfirmationModal.vue`).

- [ ] **Step 3: Write & run `PenaltySettlementModal.test.js`**

Test:
- `employee` mode hides `payroll_deduction`, requires proof, validates `> available`, shows FIFO allocation preview.
- `finance` mode shows `payroll_deduction`, allows submit without proof, requires password, encrypts password before submitting.

Run (from `apps/web`):
```powershell
npx vitest run src/components/penalties/PenaltySettlementModal.test.js
```
Expected: PASS.

---

### Task 6: Employee & Finance Views Integration + Reimbursement Payout Warning

**Files:**
- Modify: `apps/web/src/views/PenaltiesView.vue` & `apps/web/src/views/PenaltiesView.test.js`
- Modify: `apps/web/src/views/admin/AdminPenaltiesView.vue` & `apps/web/src/views/admin/AdminPenaltiesView.test.js`
- Modify: `apps/web/src/components/penalties/EmployeePenaltyDetailsModal.vue`
- Modify: `apps/web/src/components/reimbursements/PenaltyDeductionSummaryCard.vue` & `apps/web/src/components/reimbursements/PenaltyDeductionSummaryCard.test.js`

**Interfaces:**
- Consumes: `PenaltySettlementModal.vue`, `usePenaltyStore`, `DecisionConfirmationModal`, `ImagePreviewModal`, `BaseButton`, `StatusBadge`, `BaseUtilityToolbar`, `BasePagination`, `ActionDropdownMenu`.

- [ ] **Step 1: Update `PenaltiesView.vue` + `PenaltiesView.test.js`**
  - Fetch `fetchMySettlements()` on mount alongside `fetchMyPenalties()`.
  - Render **Pay Monetary Penalty** `BaseButton` whenever `unpaid_penalty_total > 0` (explicitly NOT wrapped in `PenaltyHoldActionWrapper`, so active strike holds never block penalty payment).
  - Render **Direct Payment History** with `StatusBadge`, Medium Date Format (`Dec 8, 2026`), `PHP` amounts, `View Proof` (`ImagePreviewModal` or PDF open), rejection reason callout, and expandable FIFO allocations.
  - Add tests verifying CTA visibility under strike hold and history rendering.

- [ ] **Step 2: Update `AdminPenaltiesView.vue`, `EmployeePenaltyDetailsModal.vue` & `AdminPenaltiesView.test.js`**
  - Add **Direct Settlements** tab/section in `AdminPenaltiesView.vue` with `BaseUtilityToolbar` (search, `status`, `payment_method`), `BasePagination`, `StatusBadge`, and `ActionDropdownMenu` (`View Proof`, `Approve`, `Reject`).
  - Wire `Approve` and `Reject` to `DecisionConfirmationModal` (password re-verify + 10–255 char reason on reject).
  - Add **Record Direct Payment** action in both `AdminPenaltiesView.vue` and `EmployeePenaltyDetailsModal.vue` opening `PenaltySettlementModal` in `mode="finance"`.
  - Add Vitest coverage for queue filtering, approval, rejection, and direct recording.

- [ ] **Step 3: Update `PenaltyDeductionSummaryCard.vue` & `PenaltyDeductionSummaryCard.test.js`**
  - When `preview.pending_direct_settlement_total > 0`, render an accessible amber warning banner (`role="alert"`) displaying the pending PHP total and advising Finance to verify or reject pending direct payments before granting the reimbursement payout.
  - Add Vitest assertion for warning visibility when `> 0` and absence when `0`.

- [ ] **Step 4: Run all frontend penalty & reimbursement Vitest suites**

Run (from `apps/web`):
```powershell
npx vitest run src/components/penalties/ src/views/PenaltiesView.test.js src/views/admin/AdminPenaltiesView.test.js src/components/reimbursements/PenaltyDeductionSummaryCard.test.js
```
Expected: ALL PASS.

---

### Task 7: Canonical Documentation & Final End-to-End Verification

**Files:**
- Modify: `docs/SERMS.md`
- Modify: `docs/CHANGELOG.md`
- Modify: `docs/DOC_CHANGELOG.md`

- [ ] **Step 1: Update `docs/SERMS.md` (Canonical Source of Truth)**
  - Add the **Direct Monetary Penalty Settlement** bullet directly under `Automatic Overdue Monetary Penalty Deduction via Reimbursement` in Section 4.2, documenting `penalty_settlements`, both initiation paths, supported methods, FIFO allocation, race guards, and reimbursement payout pending-settlement warning.
- [ ] **Step 2: Record changelog entries in `docs/CHANGELOG.md` and `docs/DOC_CHANGELOG.md`** (using Medium Date Format `Dec 8, 2026`).
- [ ] **Step 3: Run full verification (PHPUnit + Vitest + frontend build)**
  - Backend: `php artisan test --filter="DirectPenaltySettlementTest|ReimbursementPenaltyDeductionTest|PenaltyModuleTest|PenaltyLogicTest|PenaltyCapTest"`
  - Frontend tests: `npx vitest run src/components/penalties/ src/views/PenaltiesView.test.js src/views/admin/AdminPenaltiesView.test.js src/components/reimbursements/PenaltyDeductionSummaryCard.test.js`
  - Frontend build: `npm run build` (from `apps/web`) to confirm zero bundling/import errors.
