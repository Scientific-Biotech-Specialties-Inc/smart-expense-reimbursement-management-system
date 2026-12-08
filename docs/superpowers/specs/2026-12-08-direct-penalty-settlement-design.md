# Direct Liquidation Monetary Penalty Settlement — Design Specification

**Date:** Dec 8, 2026
**System:** Smart Expense & Reimbursement Management System (SERMS)
**Status:** Draft for Review
**Scope:** Backend (`Penalties`, `Shared`, `Reimbursements`, `AuditLogs`, `Notifications`), Frontend (`apps/web`), Canonical Docs (`docs/SERMS.md`, `docs/CHANGELOG.md`)

---

## 1. Problem & Goal

Currently, employees can only settle overdue liquidation monetary penalties (`PHP 50.00/day`, capped at `PHP 500.00` per cash advance) via automatic deduction from a granted reimbursement payout (`ReimbursementService::grantReimbursement()`). Employees who have no pending reimbursement requests have no way to pay off their monetary penalties.

**Goal:** Support non-reimbursement direct monetary penalty settlements through two paths that share one unified settlement header and feed the existing immutable `penalty_payments` FIFO ledger:
1. **Employee Submission → Finance Verification:** Employee pays offline (Cash, Bank Transfer, E-wallet) and submits proof of payment in SERMS. Finance/Admin verifies and approves or rejects it.
2. **Finance/Admin Direct Recording:** Finance/Admin directly records an offline or payroll penalty payment (Cash, Bank Transfer, E-wallet, or Payroll/Salary Deduction) with optional proof, settling the ledger immediately.

---

## 2. Architectural Decision

**Chosen Architecture:** Unified `penalty_settlements` parent header table + existing immutable `penalty_payments` FIFO child ledger.

- Every direct payment event (whether `employee_submission` or `finance_direct`) creates one `penalty_settlements` row holding payment metadata, proof of payment, and review status (`pending`, `approved`, `rejected`).
- `penalty_payments` remains strictly append-only and immutable (`updating()` and `deleting()` continue to throw `RuntimeException`).
- `penalty_payments` receives one nullable foreign key `penalty_settlement_id` referencing `penalty_settlements.id`.
- FIFO allocation rows are written to `penalty_payments` **only** when a settlement is approved (or directly recorded by Finance/Admin), preserving all existing SQL `SUM(penalty_payments.amount)` queries across `PenaltyPaymentService`, `LiquidationController::revert()`, and `EmployeeOverviewService` with zero breaking changes.

---

## 3. Data Model & Migrations

### 3.1 New Table: `penalty_settlements`
Migration: `apps/api/app/Modules/Penalties/Database/Migrations/2026_12_08_000003_create_penalty_settlements_table.php`

| Column | Type | Constraints / Notes |
| --- | --- | --- |
| `id` | `bigint unsigned` | Primary key |
| `reference_code` | `varchar(40)` | Nullable + Unique (`PS-YYYYMMDD-{id}` set immediately after insert inside the same transaction) |
| `user_id` | `bigint unsigned` | FK -> `users.id` (employee whose penalties are settled) |
| `submitted_by` | `bigint unsigned` | FK -> `users.id` (employee or Finance/Admin actor) |
| `source` | `varchar(30)` | `employee_submission` or `finance_direct` |
| `amount` | `decimal(15,2)` | Strictly `> 0.00`, max 2 decimal places |
| `payment_method` | `varchar(30)` | `cash`, `bank_transfer`, `e_wallet`, `payroll_deduction` |
| `payment_reference` | `varchar(120)` | Nullable; required for `bank_transfer` and `e_wallet` |
| `payment_date` | `date` | Cannot be in the future (app timezone `Asia/Manila`) |
| `proof_path` | `varchar(500)` | Nullable; Supabase Storage object path (required for `employee_submission`, optional for `finance_direct`) |
| `proof_file_hash` | `char(64)` | Nullable; SHA-256 hash of uploaded proof file |
| `notes` | `text` | Nullable; max 500 chars |
| `status` | `varchar(20)` | `pending`, `approved`, `rejected` |
| `reviewed_by` | `bigint unsigned` | Nullable; FK -> `users.id` |
| `reviewed_at` | `timestamp` | Nullable |
| `rejection_reason` | `text` | Nullable; required (10–255 trimmed chars) when `status = 'rejected'` |
| `created_at` / `updated_at` | `timestamp` | Standard Laravel timestamps |

**Indexes:**
- `penalty_settlements_user_status_idx` on `(user_id, status)`
- `penalty_settlements_status_created_idx` on `(status, created_at)`
- `penalty_settlements_proof_hash_idx` on `(proof_file_hash)`
- `penalty_settlements_method_ref_idx` on `(payment_method, payment_reference)`

**Model Guard (`PenaltySettlement`):**
- `deleting()` throws `RuntimeException` to enforce auditability (hard deletes are prohibited).

### 3.2 Alter Table: `penalty_payments`
Migration: `apps/api/app/Modules/Penalties/Database/Migrations/2026_12_08_000004_add_penalty_settlement_id_to_penalty_payments_table.php`

- Add nullable `penalty_settlement_id` (`foreignId()->nullable()->after('reimbursement_id')->constrained('penalty_settlements')->nullOnDelete()`).
- Add index `penalty_payments_settlement_idx` on `penalty_settlement_id`.
- Add constants on `PenaltyPayment`:
  - `METHOD_REIMBURSEMENT_DEDUCTION = 'reimbursement_deduction'` (existing)
  - `METHOD_CASH = 'cash'`
  - `METHOD_BANK_TRANSFER = 'bank_transfer'`
  - `METHOD_E_WALLET = 'e_wallet'`
  - `METHOD_PAYROLL_DEDUCTION = 'payroll_deduction'`

---

## 4. Service Layer & Edge-Case Safeguards

### 4.1 `PenaltyPaymentService` (`App\Modules\Shared\Services\PenaltyPaymentService`)
Refactor shared FIFO allocation logic so both `settleViaReimbursement()` and new `settleDirectPayment()` use the same atomic core:

1. **Pre-Sync Daily Penalties:** Before computing `unpaid_total` on settlement preview, employee submission, Finance direct recording, or Finance approval, call `PenaltySyncService::syncAdvance()` for the user's eligible overdue cash advances so today's accrued `PHP 50.00` daily penalty is never omitted.
2. **Atomic FIFO Allocation (`settleDirectPayment(PenaltySettlement $settlement, User $actor, string $ipAddress)`):**
   - Must execute inside an active `DB::transaction()`.
   - Locks the user's overdue `cash_advances` rows (`lockForUpdate()`) in FIFO order (`expected_liquidation_date ASC, id ASC`).
   - Validates `live_unpaid_total >= settlement.amount`; if `live_unpaid_total < settlement.amount` (e.g., a reimbursement payout settled part or all of the penalty while the submission was pending), throws a domain conflict exception mapped to `409 Conflict` with the live remaining balance so Finance rejects/handles it instead of silently over-applying.
   - Allocates `settlement.amount` FIFO across unpaid cash advances (partial payments supported), writing immutable `PenaltyPayment` rows with `penalty_settlement_id`, `payment_method`, `recorded_by = $actor->id`, and `notes`.
   - Decrements each affected `cash_advances.outstanding_balance = round(max(0.0, current - allocated), 2)` (which also propagates to active liquidations via `CashAdvance::booted()`).
   - Writes per-CA `PENALTY_SETTLED_DIRECT` audit logs in the same transaction.
3. **Pending Settlement Totals:** Expose `getPendingSettlementTotalForUser(int $userId): float` and batch `getPendingSettlementTotalsByUser(?array $userIds = null): array` (SQL `SUM` where `status = 'pending'`) so both Employee UI and Reimbursement Payout previews know when direct payments are awaiting review.

### 4.2 `PenaltySettlementService` (`App\Modules\Penalties\Services\PenaltySettlementService`)
Owns submission, direct recording, approval, rejection, and Supabase proof lifecycle:

- **Employee Submission (`submitByEmployee`):**
  - Ignores any client-supplied `user_id`, `status`, `source`, or `reviewed_by` (mass-assignment safe).
  - Allowed even when the employee has an active strike hold (`PenaltyHoldException` is **not** applied).
  - Validates:
    - `amount`: `numeric|gt:0|max:9999999999.99|regex:/^\d+(\.\d{1,2})?$/` (rejects `0`, negatives, `NaN`, and sub-centavo values like `0.001`).
    - `payment_method`: `in:cash,bank_transfer,e_wallet` (`payroll_deduction` returns `422`).
    - `payment_reference`: trimmed; required (`max:120`) when `payment_method` is `bank_transfer` or `e_wallet`.
    - `payment_date`: `date|before_or_equal:today` evaluated in `config('app.timezone')`.
    - `proof`: `required|file|mimes:jpeg,jpg,png,pdf|max:2048` (magic-byte MIME validation).
    - `notes`: trimmed; `nullable|string|max:500`.
  - Computes SHA-256 `proof_file_hash`. Rejects with `409 Conflict` if an identical `proof_file_hash` exists on any `pending` or `approved` settlement, or if `(payment_method, LOWER(TRIM(payment_reference)))` already exists on a `pending` or `approved` `bank_transfer`/`e_wallet` settlement.
  - Uploads proof to Supabase Storage inside `try-catch` (fails fast with `503`/`500` if storage is unavailable).
  - Inside `DB::transaction()`: locks the user's overdue `cash_advances` (`lockForUpdate()`), syncs daily penalties, computes `available_payable = max(0, live_unpaid - pending_sum)`, and rejects with `422` if `amount > available_payable`. Creates `PenaltySettlement` (`status = 'pending'`, `source = 'employee_submission'`), generates `reference_code`, and logs `PENALTY_SETTLEMENT_SUBMITTED`.
  - If `DB::transaction()` throws for any reason after upload, cleans up the uploaded Supabase object in `catch` before rethrowing.
  - Dispatches Finance/Admin notification inside `DB::afterCommit()`.

- **Finance Direct Recording (`recordByFinance`):**
  - Requires `$actor->hasAdminPrivileges()` (`403` otherwise) and blocks self-recording (`$actor->id === $employee->id` → `403 Forbidden`).
  - Verifies client-encrypted password via `PasswordVerificationService::verify()`.
  - Allows `payment_method` in `cash,bank_transfer,e_wallet,payroll_deduction`; `proof` is optional (if provided, enforces same JPEG/PNG/PDF `<= 2MB`, SHA-256 duplicate check, and rollback cleanup).
  - Inside `DB::transaction()`: locks overdue `cash_advances`, validates `amount <= live_unpaid`, creates `PenaltySettlement` (`status = 'approved'`, `source = 'finance_direct'`, `reviewed_by = $actor->id`, `reviewed_at = now()`), calls `PenaltyPaymentService::settleDirectPayment()`, and logs `PENALTY_SETTLEMENT_APPROVED`.
  - Dispatches Employee notification inside `DB::afterCommit()`.

- **Finance Approval (`approve`):**
  - Requires `$actor->hasAdminPrivileges()` (`403`) and blocks self-approval (`$actor->id === $settlement->user_id` → `403`).
  - Verifies client-encrypted password via `PasswordVerificationService::verify()`.
  - Inside `DB::transaction()`: locks `PenaltySettlement` row (`lockForUpdate()`). If `$settlement->status !== 'pending'`, throws `409 Conflict` (prevents concurrent double-approval).
  - Calls `PenaltyPaymentService::settleDirectPayment()` (which syncs daily penalties, locks overdue `cash_advances`, and throws `409 Conflict` if `live_unpaid < settlement.amount`).
  - Updates `status = 'approved'`, `reviewed_by = $actor->id`, `reviewed_at = now()`, logs `PENALTY_SETTLEMENT_APPROVED`, and notifies the employee inside `DB::afterCommit()`.

- **Finance Rejection (`reject`):**
  - Requires `$actor->hasAdminPrivileges()` (`403`) and blocks self-rejection (`$actor->id === $settlement->user_id` → `403`).
  - Verifies client-encrypted password via `PasswordVerificationService::verify()`.
  - Validates trimmed `rejection_reason` (`required|string|min:10|max:255`).
  - Inside `DB::transaction()`: locks `PenaltySettlement` (`lockForUpdate()`). If `status !== 'pending'`, throws `409 Conflict`.
  - Updates `status = 'rejected'`, `reviewed_by = $actor->id`, `reviewed_at = now()`, `rejection_reason`, logs `PENALTY_SETTLEMENT_REJECTED` (`after_state.comment = rejection_reason`), and notifies the employee inside `DB::afterCommit()`.

---

## 5. Backend API Contract (`/api/penalties`)

All routes use `['api', 'auth.external', 'throttle:serms-api']`; password-verified Finance mutations additionally apply `throttle:serms-password`.

| Method & Path | Access | Purpose |
| --- | --- | --- |
| `GET /api/penalties/settlements/me` | Authenticated Employee | Returns employee's `unpaid_penalty_total`, `pending_settlement_total`, `available_payable_amount`, overdue CA breakdown, and paginated `settlements` with FIFO `allocations`. |
| `POST /api/penalties/settlements` | Authenticated Employee | Multipart form submission for direct penalty payment (`cash`, `bank_transfer`, `e_wallet`, required proof). |
| `GET /api/penalties/settlements/{id}/proof` | Owner or Finance/Admin (`403` otherwise) | Streams or returns signed URL for proof image/PDF. |
| `GET /api/penalties/admin/settlements` | Finance/Admin (`403` otherwise) | Paginated (`per_page <= 100`, default `10`) queue & history with filters (`status`, `source`, `payment_method`, `search`). |
| `POST /api/penalties/admin/settlements` | Finance/Admin + Password | Directly records an offline/payroll penalty payment and settles FIFO immediately. |
| `POST /api/penalties/admin/settlements/{id}/approve` | Finance/Admin + Password | Approves a `pending` employee submission and settles FIFO atomically. |
| `POST /api/penalties/admin/settlements/{id}/reject` | Finance/Admin + Password | Rejects a `pending` employee submission with mandatory 10–255 char reason. |

**Reimbursement Preview Addition:** `PenaltyPaymentService::previewDeduction()` and `ReimbursementService` deduction previews include `pending_direct_settlement_total` so Finance sees an explicit warning before granting a reimbursement when an employee has an unreviewed direct payment.

---

## 6. Frontend UI/UX Architecture (`apps/web`)

Reuses existing base components (`BaseButton`, `StatusBadge`, `BaseModal`, `DecisionConfirmationModal`, `ImagePreviewModal`, `BaseUtilityToolbar`, `BasePagination`, `ActionDropdownMenu`, `SkeletonLoader`) and follows `gemini-frontend-design` + `ux-motion` + Medium Date Format (`Dec 8, 2026`) + `PHP 1,250.00` currency formatting.

1. **Pinia Store (`stores/penalty.js`):**
   - Extend `usePenaltyStore` with `mySettlements`, `adminSettlements`, `fetchMySettlements()`, `submitPenaltySettlement()`, `fetchAdminSettlements()`, `recordDirectSettlement()`, `approveSettlement()`, `rejectSettlement()`.
2. **Reusable `PenaltySettlementModal.vue` (`components/penalties/`):**
   - `mode: 'employee' | 'finance'`.
   - Displays live unpaid penalty balance, pending amount, and real-time FIFO allocation preview as the user enters `amount`.
   - `employee` mode: `Cash`, `Bank Transfer`, `E-wallet`; mandatory proof dropzone (JPEG/PNG/PDF `<= 2MB`); required reference for Bank Transfer / E-wallet.
   - `finance` mode: adds `Payroll / Salary Deduction`, optional proof, and client-encrypted password confirmation field.
3. **Employee View (`views/PenaltiesView.vue`):**
   - Adds **Pay Monetary Penalty** button (using `BaseButton`) whenever `unpaid_penalty_total > 0` (never blocked by strike hold).
   - Adds **Direct Payment History** table/cards with `StatusBadge`, Medium Date Format, proof lightbox (`ImagePreviewModal`), rejection reason callout, and expandable FIFO allocations.
4. **Admin View (`views/admin/AdminPenaltiesView.vue` & `EmployeePenaltyDetailsModal.vue`):**
   - Adds **Direct Settlements** tab/section in `AdminPenaltiesView.vue` with `BaseUtilityToolbar` (search, status, method), `BasePagination`, `StatusBadge`, and `ActionDropdownMenu` (`View Proof`, `Approve`, `Reject`).
   - Adds **Record Direct Payment** action in both `AdminPenaltiesView.vue` and `EmployeePenaltyDetailsModal.vue`.
   - Approve/Reject reuse `DecisionConfirmationModal` (password re-verify + 10–255 char reason on reject).
5. **Reimbursement Payout Guard (`PenaltyDeductionSummaryCard.vue` & `GrantPayoutModal.vue`):**
   - Displays an amber warning callout when `pending_direct_settlement_total > 0`: *"This employee has PHP X.XX in pending direct penalty payment(s) awaiting review. Verify or reject them before granting this payout to avoid double-collection."*

---

## 7. Audit Trail, Notifications & Documentation

- **Audit Logs (`AuditLogService`):**
  - `PENALTY_SETTLEMENT_SUBMITTED` (`entity_type = 'penalty_settlement'`)
  - `PENALTY_SETTLEMENT_APPROVED` (`entity_type = 'penalty_settlement'`)
  - `PENALTY_SETTLED_DIRECT` (`entity_type = 'cash_advance'`, per FIFO-allocated CA)
  - `PENALTY_SETTLEMENT_REJECTED` (`entity_type = 'penalty_settlement'`, `after_state.comment = rejection_reason`)
  - Surface these events in `AuditLogService::buildUserPenaltyTrail()`.
- **Notifications (`DB::afterCommit()`):**
  - Submission received → Finance/Admin notification.
  - Approved / Direct recorded → Employee notification (amount, method, remaining balance).
  - Rejected → Employee notification (with `rejection_reason`).
- **Canonical Docs:**
  - Update `docs/SERMS.md` first (Section 4.2 Penalty Workflows + Section 7/API), then add a changelog entry to `docs/CHANGELOG.md` and `docs/DOC_CHANGELOG.md`.

---

## 8. Verification & Test Plan

### Backend PHPUnit (`apps/api/tests/Feature/Penalties/DirectPenaltySettlementTest.php`)
1. Employee submits partial & full direct payments (`cash`, `bank_transfer`, `e_wallet`) with valid proof → `201 Created`, `status = pending`, `PENALTY_SETTLEMENT_SUBMITTED` logged.
2. Finance approves pending settlement → atomic multi-CA FIFO allocation in `penalty_payments`, `cash_advances.outstanding_balance` decremented, `PENALTY_SETTLEMENT_APPROVED` + `PENALTY_SETTLED_DIRECT` logged.
3. Finance directly records `payroll_deduction` / `cash` settlement (with and without proof) → immediate `approved` + FIFO `penalty_payments`.
4. Finance rejects pending settlement with valid reason → `status = rejected`, zero `penalty_payments` written, `PENALTY_SETTLEMENT_REJECTED` logged; whitespace-only or `< 10` char reason → `422`.
5. Repeated/concurrent approval on same settlement → second call returns `409 Conflict`, `penalty_payments` written once.
6. Reimbursement payout settles penalty while direct submission is `pending` → subsequent approval returns `409 Conflict` with live remaining balance.
7. Validation boundaries: `amount = 0`, `-10`, `0.001`, `amount > (unpaid - pending)`, `payroll_deduction` by employee, missing `payment_reference` for `e_wallet`/`bank_transfer`, future `payment_date` → `422`.
8. Duplicate `proof_file_hash` or duplicate `(payment_method, payment_reference)` in `pending`/`approved` → `409 Conflict`.
9. RBAC & IDOR: Finance self-approval/self-recording → `403`; non-admin calling admin endpoints → `403`; Employee B accessing Employee A's proof → `403`; mass-assigned `user_id`/`status` ignored.
10. Active strike hold does **not** block `POST /api/penalties/settlements` (`201 Created`).
11. Storage failure during upload → `503`/`500` with zero DB rows created; DB failure after upload → uploaded proof deleted from storage.
12. `LiquidationController::revert()` correctly accounts for direct `penalty_payments` alongside reimbursement deductions.

### Frontend Vitest
- `PenaltySettlementModal.test.js` (employee & finance modes, FIFO preview, inline validation, file size/type checks, password encryption on finance submit).
- `PenaltiesView.test.js` (Pay Monetary Penalty CTA enabled under strike hold, Direct Payment History rendering).
- `AdminPenaltiesView.test.js` (Direct Settlements queue, approve/reject/record flows).
- `PenaltyDeductionSummaryCard.test.js` (pending direct settlement warning banner).
