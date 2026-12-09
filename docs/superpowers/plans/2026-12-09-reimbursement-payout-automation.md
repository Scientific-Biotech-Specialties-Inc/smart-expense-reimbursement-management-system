# Reimbursement Payout Verification & Automation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use `subagent-driven-development` (recommended) or `executing-plans` to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Automate SERMS bank/e-wallet reimbursement payout verification (metadata tamper scan + content matching + masked employee proof), 3-business-day confirmation reminders with `PenaltyStrikeService` hold integration, and segregated side-by-side dispute resolution.

**Architecture:** Extends the existing `Users`, `Shared`, `Reimbursements`, `Notifications`, and `Penalties` modules inside the Laravel 13 Modular Monolith without violating cross-module boundaries. Synchronous metadata scanning and native PDF text parsing run in PHP on upload (`<300ms`), image/scanned PDFs fall back to the existing `ocr-pipeline` queue callback, masked proofs are generated asynchronously before transitioning payouts to `disbursed`, and a Mon–Fri 08:00 PHT scheduler drives Day 1/Day 3 reminders and Day 3+ holds.

**Tech Stack:** PHP `^8.3` (`ext-zlib`, `ext-gd`, `ext-exif`), Laravel `^13.7`, MySQL 8.0, Vue 3 (`^3.5`) + Pinia + Tailwind CSS (`^3.4`), PHPUnit 12, Vitest 4.

**Spec:** [`docs/superpowers/specs/2026-12-09-reimbursement-payout-automation-design.md`](../specs/2026-12-09-reimbursement-payout-automation-design.md)

## Global Constraints

- **Canonical Source of Truth:** Update `docs/SERMS.md` first (Task 1) before modifying downstream docs or application code.
- **Module Isolation:** Backend files live strictly under `apps/api/app/Modules/{ModuleName}` with no cross-module imports except `Shared` or module models/services via documented contracts.
- **Immutability:** `audit_logs`, `penalties`, `penalty_payments`, and `payout_proofs` are strictly append-only (no updates or deletes on evidence rows).
- **Security & Encryption:** `account_number` is pre-encrypted on the Vue client (AES-256-GCM + RSA wrapper via `PayloadDecryptionService`) and stored with Laravel `encrypted` cast; API responses expose `account_last4` (`****1234`) except to authorized Finance/Admin during disbursement; raw proofs live under `payout-proofs/raw/` (Finance/Admin signed URLs only) and employee copies under `payout-proofs/masked/`.
- **Error Handling & Audit:** Every financial/state mutation logs `AuditLogService::log()` inside the same `DB::transaction()`. Boundary operations (`Supabase`, `PdfTextExtractor`, `ocr-pipeline`, image masking) use explicit `try-catch` (log + rethrow/HTTP 4xx/5xx; never swallow inside `DB::transaction()`).
- **Human-Readable Dates & Currency:** Format all UI/notification dates in **Medium Date Format** (e.g., `Dec 9, 2026`) and currency as `PHP 1,250.00`.
- **UI/UX Skills:** Before modifying or creating Vue UI components (Tasks 10–11), read `C:\Users\mobar\.gemini\config\plugins\demolab\skills\gemini-frontend-design\SKILL.md` and `C:\Users\mobar\.gemini\config\skills\ux-motion\SKILL.md`.
- **VCS Gate (A-11):** Do **not** run `git commit` or `git push` unless the user explicitly authorizes the commit.
- **Sister Repo Boundary:** Do **not** modify `ocr-pipeline` unless the user grants explicit permission; SERMS ships complete native PDF + metadata + queued callback contracts ready for `ocr-pipeline` `mode: 'payout_proof'`.

---

### Task 1: Canonical Spec & Status Dictionary Sync (`docs/SERMS.md`, `docs/DSD.md`)

**Files:**
- Modify: `docs/SERMS.md` (Section 4.2 Functional Domain Workflows & Section 6 System Design)
- Modify: `docs/DSD.md` (Status badge dictionary for `pending_proof`, `verifying`, `confirmed`, `disputed`, `awaiting_official_pdf`)
- Modify: `docs/CHANGELOG.md` (under `[Unreleased]`)

**Interfaces:**
- Consumes: `docs/superpowers/specs/2026-12-09-reimbursement-payout-automation-design.md`
- Produces: Canonical status enums (`pending_proof`, `verifying`, `disbursed`, `confirmed`, `overdue`, `disputed`) and table contracts in `docs/SERMS.md`.

- [ ] **Step 1: Read target sections in `docs/SERMS.md` and `docs/DSD.md`**

Run: `Select-String -Path "docs/SERMS.md" -Pattern "Reimbursement|Payout|PenaltyStrike" -Context 1,2`

- [ ] **Step 2: Update `docs/SERMS.md` Section 4.2 and Section 6**

Add the **Reimbursement Payout Verification, Business-Day Confirmation & Dispute Workflow** subsection under Section 4.2 (covering `user_payout_accounts`, Check #1 metadata tamper gate, Check #2 native PDF + async `ocr-pipeline` content match, `PHP 0.00` Penalty Offset & Cash exemptions, masked proof isolation, 3-business-day clock + Day 1/Day 3 reminders + `PenaltyStrikeService` hold, and segregated side-by-side dispute resolution with Official PDF gate). Document new tables (`user_payout_accounts`, `payout_proofs`, `payout_disputes`) in Section 6.

- [ ] **Step 3: Update `docs/DSD.md` Status Badge Map**

Add styling definitions for `pending_proof`, `verifying`, `confirmed`, `disputed`, and `awaiting_official_pdf` matching `StatusBadge.vue` semantic tokens.

- [ ] **Step 4: Append documentation update note to `docs/CHANGELOG.md`**

Verify markdown links and Medium Date formatting (`Dec 9, 2026`).

---

### Task 2: Shared `BusinessDayCalculator` & PH Holidays Config

**Files:**
- Create: `apps/api/config/serms_holidays.php`
- Create: `apps/api/app/Modules/Shared/Services/BusinessDayCalculator.php`
- Test: `apps/api/tests/Unit/BusinessDayCalculatorTest.php`

**Interfaces:**
- Consumes: `config('serms_holidays.dates', [])`
- Produces:
  - `BusinessDayCalculator::isBusinessDay(Carbon $date): bool`
  - `BusinessDayCalculator::addBusinessDays(Carbon $start, int $days): Carbon`
  - `BusinessDayCalculator::countElapsedBusinessDays(Carbon $start, Carbon $end): int`
  - `BusinessDayCalculator::remainingBusinessSeconds(Carbon $now, Carbon $dueAt): int`
  - `BusinessDayCalculator::resumeDueDate(Carbon $now, int $remainingSeconds): Carbon`

- [ ] **Step 1: Write the failing unit tests**

Create `apps/api/tests/Unit/BusinessDayCalculatorTest.php`:

```php
<?php

namespace Tests\Unit;

use App\Modules\Shared\Services\BusinessDayCalculator;
use Carbon\Carbon;
use Tests\TestCase;

class BusinessDayCalculatorTest extends TestCase
{
    public function test_add_business_days_skips_weekends_and_configured_holidays(): void
    {
        config(['serms_holidays.dates' => ['2026-12-25']]);
        $calculator = new BusinessDayCalculator();

        // Thursday Dec 24, 2026 10:00 -> +3 business days skips Dec 25 (holiday), Dec 26 (Sat), Dec 27 (Sun)
        $start = Carbon::parse('2026-12-24 10:00:00', 'Asia/Manila');
        $due = $calculator->addBusinessDays($start, 3);

        $this->assertSame('2026-12-30 10:00:00', $due->format('Y-m-d H:i:s'));
    }

    public function test_count_elapsed_business_days_excludes_weekends_and_holidays(): void
    {
        config(['serms_holidays.dates' => ['2026-12-25']]);
        $calculator = new BusinessDayCalculator();

        $start = Carbon::parse('2026-12-24 09:00:00', 'Asia/Manila');
        $end = Carbon::parse('2026-12-29 09:00:00', 'Asia/Manila');

        // Dec 28 (Mon) and Dec 29 (Tue) = 2 business days
        $this->assertSame(2, $calculator->countElapsedBusinessDays($start, $end));
    }

    public function test_pause_and_resume_preserves_remaining_business_seconds(): void
    {
        config(['serms_holidays.dates' => []]);
        $calculator = new BusinessDayCalculator();

        $disbursed = Carbon::parse('2026-12-07 09:00:00', 'Asia/Manila'); // Mon
        $due = $calculator->addBusinessDays($disbursed, 3); // Thu Dec 10 09:00
        $pausedAt = Carbon::parse('2026-12-08 09:00:00', 'Asia/Manila'); // Tue (2 business days left)

        $remaining = $calculator->remainingBusinessSeconds($pausedAt, $due);
        $this->assertSame(2 * 86400, $remaining);

        $resumedAt = Carbon::parse('2026-12-11 09:00:00', 'Asia/Manila'); // Fri -> +2 business days skips Sat/Sun -> Tue Dec 15
        $newDue = $calculator->resumeDueDate($resumedAt, $remaining);
        $this->assertSame('2026-12-15 09:00:00', $newDue->format('Y-m-d H:i:s'));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Unit/BusinessDayCalculatorTest.php` (inside `apps/api`)
Expected: FAIL with `Class "App\Modules\Shared\Services\BusinessDayCalculator" not found`.

- [ ] **Step 3: Create `apps/api/config/serms_holidays.php` and `BusinessDayCalculator.php`**

`apps/api/config/serms_holidays.php`:

```php
<?php

return [
    'timezone' => 'Asia/Manila',
    'dates' => [
        '2026-01-01',
        '2026-04-02',
        '2026-04-03',
        '2026-04-09',
        '2026-05-01',
        '2026-06-12',
        '2026-08-21',
        '2026-08-31',
        '2026-11-01',
        '2026-11-30',
        '2026-12-08',
        '2026-12-25',
        '2026-12-30',
    ],
];
```

`apps/api/app/Modules/Shared/Services/BusinessDayCalculator.php`:

```php
<?php

namespace App\Modules\Shared\Services;

use Carbon\Carbon;

class BusinessDayCalculator
{
    public function isBusinessDay(Carbon $date): bool
    {
        $tz = config('serms_holidays.timezone', 'Asia/Manila');
        $local = $date->copy()->setTimezone($tz);

        if ($local->isWeekend()) {
            return false;
        }

        $holidays = config('serms_holidays.dates', []);

        return !in_array($local->format('Y-m-d'), $holidays, true);
    }

    public function addBusinessDays(Carbon $start, int $days): Carbon
    {
        $cursor = $start->copy();
        $added = 0;

        while ($added < $days) {
            $cursor->addDay();
            if ($this->isBusinessDay($cursor)) {
                $added++;
            }
        }

        return $cursor;
    }

    public function countElapsedBusinessDays(Carbon $start, Carbon $end): int
    {
        if ($end->lte($start)) {
            return 0;
        }

        $tz = config('serms_holidays.timezone', 'Asia/Manila');
        $cursor = $start->copy()->setTimezone($tz)->startOfDay();
        $endDay = $end->copy()->setTimezone($tz)->startOfDay();
        $elapsed = 0;

        while ($cursor->lt($endDay)) {
            $cursor->addDay();
            if ($this->isBusinessDay($cursor)) {
                $elapsed++;
            }
        }

        return $elapsed;
    }

    public function remainingBusinessSeconds(Carbon $now, Carbon $dueAt): int
    {
        if ($now->gte($dueAt)) {
            return 0;
        }

        $cursor = $now->copy();
        $seconds = 0;

        while ($cursor->lt($dueAt)) {
            $nextDay = $cursor->copy()->addDay()->startOfDay();
            $sliceEnd = $nextDay->lt($dueAt) ? $nextDay : $dueAt->copy();

            if ($this->isBusinessDay($cursor)) {
                $seconds += (int) $cursor->diffInSeconds($sliceEnd);
            }

            $cursor = $sliceEnd;
        }

        return $seconds;
    }

    public function resumeDueDate(Carbon $now, int $remainingSeconds): Carbon
    {
        if ($remainingSeconds <= 0) {
            return $now->copy();
        }

        $cursor = $now->copy();
        $left = $remainingSeconds;

        while ($left > 0) {
            $nextDay = $cursor->copy()->addDay()->startOfDay();
            $availableToday = (int) $cursor->diffInSeconds($nextDay);

            if ($this->isBusinessDay($cursor)) {
                if ($left <= $availableToday) {
                    return $cursor->copy()->addSeconds($left);
                }
                $left -= $availableToday;
            }

            $cursor = $nextDay;
        }

        return $cursor;
    }
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Unit/BusinessDayCalculatorTest.php`
Expected: PASS (3 tests).

---

### Task 3: Saved Employee Payout Accounts (`Users` Module)

**Files:**
- Create: `apps/api/app/Modules/Users/Database/Migrations/2026_12_09_000001_create_user_payout_accounts_table.php`
- Create: `apps/api/app/Modules/Users/Models/UserPayoutAccount.php`
- Create: `apps/api/app/Modules/Users/Services/PayoutAccountService.php`
- Create: `apps/api/app/Modules/Users/Http/Controllers/PayoutAccountController.php`
- Create: `apps/api/app/Modules/Users/Http/Requests/StorePayoutAccountRequest.php`
- Modify: `apps/api/app/Modules/Users/Models/User.php` (add `payoutAccounts()` relation)
- Modify: `apps/api/app/Modules/Users/routes/api.php`
- Test: `apps/api/tests/Feature/PayoutAccountTest.php`

**Interfaces:**
- Consumes: `PayloadDecryptionService::decryptPayload()`, `AuditLogService::log()`
- Produces:
  - `GET /api/profile/payout-accounts`
  - `POST /api/profile/payout-accounts`
  - `PATCH /api/profile/payout-accounts/{id}/default`
  - `DELETE /api/profile/payout-accounts/{id}`
  - `UserPayoutAccount` model (`masked_account_number` accessor `****{account_last4}`, `account_number_encrypted` encrypted cast)

- [ ] **Step 1: Write the failing feature test**

Create `apps/api/tests/Feature/PayoutAccountTest.php` testing:
- Creating bank and e-wallet accounts stores `account_number_encrypted` (ciphertext in raw DB, never plaintext) and `account_last4`.
- API list response omits raw `account_number_encrypted` and returns `masked_account_number` (`****5678`).
- Setting a second account as `is_default = true` clears `is_default` on the previous account.
- Deleting another user's payout account returns `403 Forbidden`.
- Deleting an account writes `PAYOUT_ACCOUNT_DELETED` audit log and soft-deletes.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/PayoutAccountTest.php`
Expected: FAIL (`404` route not found / missing migration).

- [ ] **Step 3: Create migration, model, request, service, controller, and routes**

1. Migration creates `user_payout_accounts` (`id`, `user_id` FK, `channel_type` enum `bank|ewallet`, `provider_name`, `account_name`, `account_number_encrypted` text, `account_last4` char(4), `is_default` boolean, `timestamps`, `softDeletes`).
2. `UserPayoutAccount` uses `SoftDeletes`, `casts: ['account_number_encrypted' => 'encrypted', 'is_default' => 'boolean']`, `$hidden = ['account_number_encrypted']`, `$appends = ['masked_account_number']`.
3. `PayoutAccountService`:
   - `listForUser(User $user): Collection`
   - `createForUser(User $user, array $validated, ?string $ipAddress): UserPayoutAccount` (computes `account_last4 = substr(preg_replace('/\D+/', '', $accountNumber), -4)` or last 4 chars; wraps in `DB::transaction()`, clears existing default if `is_default`, logs `PAYOUT_ACCOUNT_SAVED` with redacted `account_last4`).
   - `setDefault(User $user, int $id, ?string $ipAddress): UserPayoutAccount` (ownership check -> `403`, logs `PAYOUT_ACCOUNT_SAVED`).
   - `deleteForUser(User $user, int $id, ?string $ipAddress): void` (ownership check -> `403`, soft-delete, logs `PAYOUT_ACCOUNT_DELETED`).
4. `PayoutAccountController`:
   - `store()` accepts either client-encrypted payload (`PayloadDecryptionService::decryptPayload` when `encryptedKey`, `iv`, `ciphertext` present) or direct validated fields in tests, validates via `StorePayoutAccountRequest`.
   - Routes under `Route::prefix('profile/payout-accounts')` inside `auth.external` + `throttle:serms-api` in `Users/routes/api.php`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Feature/PayoutAccountTest.php`
Expected: PASS.

---

### Task 4: Payout Proofs & Disputes Schema and Models (`Reimbursements` Module)

**Files:**
- Create: `apps/api/app/Modules/Reimbursements/Database/Migrations/2026_12_09_000001_add_payout_destination_and_verification_columns.php`
- Create: `apps/api/app/Modules/Reimbursements/Database/Migrations/2026_12_09_000002_create_payout_proofs_and_disputes_tables.php`
- Create: `apps/api/app/Modules/Reimbursements/Models/PayoutProof.php`
- Create: `apps/api/app/Modules/Reimbursements/Models/PayoutDispute.php`
- Modify: `apps/api/app/Modules/Reimbursements/Models/Payout.php`
- Modify: `apps/api/app/Modules/Reimbursements/Models/Reimbursement.php`
- Test: `apps/api/tests/Feature/PayoutSchemaTest.php`

**Interfaces:**
- Consumes: `UserPayoutAccount` (`Users` module)
- Produces:
  - `PayoutProof` model (append-only `deleting` / `updating` guard except controlled `content_match_status` / `masked_file_path` transition on pending async callback)
  - `PayoutDispute` model (`payout`, `opener`, `initialProof`, `officialPdfProof`, `decider` relations)
  - Extended `Payout` (`proofs`, `disputes`, `activeDispute`, `latestDisbursementProof`, `status` constants)
  - Extended `Reimbursement` (`payoutAccount`, `payout_channel_type`, `payout_provider`, `payout_account_name`, `payout_account_last4`)

- [ ] **Step 1: Write the failing schema & model guard test**

Create `apps/api/tests/Feature/PayoutSchemaTest.php` verifying:
- `payout_proofs` rejects `delete()` via model `deleting()` guard (`RuntimeException`).
- `reimbursements` persists payout snapshot columns (`payout_account_id`, `payout_channel_type`, `payout_provider`, `payout_account_name`, `payout_account_last4`).
- `payouts` persists `status`, `disbursed_at`, `response_due_at`, `timer_paused_at`, `remaining_business_seconds`, `confirmed_at`, `day1_reminder_sent_at`, `day3_reminder_sent_at`.
- `payout_disputes` links `payout_id`, `initial_proof_id`, and optional `official_pdf_proof_id`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/PayoutSchemaTest.php`
Expected: FAIL (`Class PayoutProof not found` / missing columns).

- [ ] **Step 3: Create migrations and models**

1. Migration 1 adds nullable snapshot columns to `reimbursements` and verification/timer columns to `payouts` (`status` defaulting to `'pending_proof'` for new rows; existing historical rows backfilled to `'confirmed'` if `acknowledged_at IS NOT NULL`, else `'disbursed'`).
2. Migration 2 creates `payout_proofs` and `payout_disputes` tables per spec Section 2.4 & 2.5.
3. `PayoutProof` defines `booted()` with `static::deleting(fn () => throw new \RuntimeException('PayoutProof records are immutable and cannot be deleted.'))` and casts `metadata_flags_json` and `extracted_fields_json` as `array`.
4. Update `$fillable` and `$casts` on `Payout.php` and `Reimbursement.php`, plus relationships (`proofs()`, `disputes()`, `activeDispute()`, `payoutAccount()`).

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Feature/PayoutSchemaTest.php`
Expected: PASS.

---

### Task 5: Automated Checks #1 (`ProofMetadataScanner`) & #2 (`PdfTextExtractor` + `ProofContentMatcher`)

**Files:**
- Create: `apps/api/app/Modules/Reimbursements/Services/ProofMetadataScanner.php`
- Create: `apps/api/app/Modules/Reimbursements/Services/PdfTextExtractor.php`
- Create: `apps/api/app/Modules/Reimbursements/Services/ProofContentMatcher.php`
- Test: `apps/api/tests/Unit/ProofMetadataScannerTest.php`
- Test: `apps/api/tests/Unit/ProofContentMatcherTest.php`

**Interfaces:**
- Consumes: `UploadedFile` / raw file bytes, `Payout`, `Reimbursement`
- Produces:
  - `ProofMetadataScanner::scan(string $binaryContent, string $mimeType, string $proofStage): array{status: string, flags: array, file_hash: string, reason: ?string}`
  - `PdfTextExtractor::extractText(string $pdfBinary): ?string`
  - `PdfTextExtractor::parseFields(string $text): array{amount: ?float, transfer_fee: ?float, transfer_date: ?string, reference_number: ?string, recipient_name: ?string, account_last4: ?string, confidence: float}`
  - `ProofContentMatcher::match(array $extracted, Payout $payout, Reimbursement $reimbursement, bool $referenceExists): array{status: string, hard_errors: array, soft_flags: array}`

- [ ] **Step 1: Write failing unit tests for Check #1 and Check #2**

1. `ProofMetadataScannerTest`:
   - Clean PDF (no editor signature, `CreateDate == ModDate`, single `%%EOF`) -> `status: 'passed'`.
   - PDF with `/Producer (Canva)` or `/Creator (Adobe Photoshop)` -> `status: 'failed_tamper'`.
   - PDF with `ModDate` > `CreateDate + 120s` -> `status: 'failed_tamper'`.
   - PDF with 2+ `%%EOF` markers and no `/Sig` -> `status: 'failed_tamper'`.
   - PNG without EXIF -> `status: 'clean_no_exif'` for `disbursement`, rejected for `dispute_official_pdf`.
   - PNG containing `tEXt` chunk `"Software\0Adobe Photoshop"` -> `status: 'failed_tamper'`.
2. `ProofContentMatcherTest`:
   - Exact net payout amount + unique ref + valid date + matching name/last4 -> `status: 'passed'`.
   - Net payout minus parsed fee (`<= PHP 50.00`, e.g., `PHP 15.00` InstaPay fee) -> `status: 'passed'`.
   - Wrong amount (neither net nor net - fee) -> `status: 'failed_hard'`.
   - Duplicate `reference_number` (`$referenceExists = true`) -> `status: 'failed_hard'`.
   - Transfer date before `reimbursement.approved_at` -> `status: 'failed_hard'`.
   - Masked recipient name (`J*** D***` vs `Juan Dela Cruz`) or missing `account_last4` -> `status: 'needs_override'` with clear `soft_flags`.

- [ ] **Step 3: Run tests to verify they fail**

Run: `php artisan test tests/Unit/ProofMetadataScannerTest.php tests/Unit/ProofContentMatcherTest.php`
Expected: FAIL (classes not found).

- [ ] **Step 4: Implement `ProofMetadataScanner`, `PdfTextExtractor`, and `ProofContentMatcher`**

- `ProofMetadataScanner`:
  - `EDITOR_BLOCKLIST = ['photoshop', 'canva', 'ilovepdf', 'smallpdf', 'sejda', 'foxit', 'microsoft word', 'libreoffice', 'figma', 'gimp', 'acrobat pro']`.
  - PDF checks: regex parse `/Producer`, `/Creator`, `/CreationDate`, `/ModDate` (PDF date `D:YYYYMMDDHHmmSS`), XMP `<xmp:CreatorTool>` / `<pdf:Producer>`, `substr_count($binary, '%%EOF')`, `/Sig` / `/ByteRange` presence.
  - JPEG/PNG checks: `@exif_read_data` on temp stream (`Software`, `DateTimeOriginal`, `DateTime`), PNG chunk scan (`tEXt`, `iTXt`, `zTXt`, `eXIf`) for blocklist tokens.
- `PdfTextExtractor`:
  - Decompresses `stream ... endstream` blocks with `@gzuncompress`, extracts `(...) Tj` and `[...] TJ` PDF text operators, returns `null` if text length `< 20` (signals scanned PDF -> async `ocr-pipeline`).
  - Parses PH bank/e-wallet patterns (`Amount` / `PHP` / `₱`, `Fee` / `Convenience Fee`, `Ref` / `Reference No.`, `Date`, `To` / `Recipient`, `****1234` last 4 digits).
- `ProofContentMatcher`:
  - Compares parsed `amount` against `(float) $payout->amount` (tolerance `0.01`) and `round((float) $payout->amount - $fee, 2)` when `0 < $fee <= 50.00`.
  - Normalizes and fuzzy-matches masked names (`J*** D***` matches initials/tokens of `payout_account_name`).

- [ ] **Step 5: Run tests to verify they pass**

Run: `php artisan test tests/Unit/ProofMetadataScannerTest.php tests/Unit/ProofContentMatcherTest.php`
Expected: PASS.

---

### Task 6: Proof Storage, Async `ocr-pipeline` Callback & `GenerateMaskedProofJob`

**Files:**
- Create: `apps/api/app/Modules/Reimbursements/Services/PayoutProofService.php`
- Create: `apps/api/app/Modules/Reimbursements/Jobs/DispatchPayoutProofToAiService.php`
- Create: `apps/api/app/Modules/Reimbursements/Jobs/GenerateMaskedProofJob.php`
- Create: `apps/api/app/Modules/Reimbursements/Http/Controllers/PayoutProofCallbackController.php`
- Create: `apps/api/app/Modules/Reimbursements/Http/Requests/PayoutProofCallbackRequest.php`
- Modify: `apps/api/app/Modules/Ai/Contracts/AsyncOcrEngineInterface.php` & `AiServiceOcrEngine.php` (add optional `$mode = 'receipt'` or `sendPayoutProofForProcessing()` method)
- Modify: `apps/api/app/Modules/Reimbursements/routes/api.php` (add callback route with `auth.ai-service-api`)
- Test: `apps/api/tests/Feature/PayoutProofVerificationFlowTest.php`

**Interfaces:**
- Consumes: `ProofMetadataScanner`, `PdfTextExtractor`, `ProofContentMatcher`, `BusinessDayCalculator`, `AsyncOcrEngineInterface`, `Storage::disk('supabase')`
- Produces:
  - `PayoutProofService::submitDisbursementProof(User $actor, Payout $payout, UploadedFile $file, string $ipAddress): array{payout: Payout, proof: PayoutProof}`
  - `PayoutProofService::handleAiCallback(int $proofId, array $payload): PayoutProof`
  - `PayoutProofService::getSignedProofUrl(PayoutProof $proof, User $viewer, bool $canManage): string`
  - `POST /api/reimbursements/payout-proofs/{id}/ocr-callback`

- [ ] **Step 1: Write the failing feature test**

Create `apps/api/tests/Feature/PayoutProofVerificationFlowTest.php` testing:
- Uploading a clean native PDF proof runs Check #1 + Check #2 synchronously, dispatches `GenerateMaskedProofJob`, creates a masked file at `payout-proofs/masked/...`, sets `payout.status = 'disbursed'`, sets `response_due_at` (+3 business days), and writes `PAYOUT_DISBURSED` audit log.
- Uploading an image proof sets `payout.status = 'verifying'` and dispatches `DispatchPayoutProofToAiService`; calling `/api/reimbursements/payout-proofs/{id}/ocr-callback` with valid AI bearer token completes Check #2 and transitions to `disbursed` (or `needs_override` + `pending_proof` on masked name).
- Employee requesting proof URL gets **only** `masked_file_path` (never `file_path`), while Finance gets `file_path`.
- Duplicate `file_hash` or duplicate `reference_number` returns `409 Conflict`.
- `Storage::disk('supabase')` exception returns `503` without corrupting payout status.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/PayoutProofVerificationFlowTest.php`
Expected: FAIL.

- [ ] **Step 3: Implement `PayoutProofService`, jobs, and callback endpoint**

- `PayoutProofService`:
  - `try-catch` around `Storage::disk('supabase')->put(...)` (log context + throw `ServiceUnavailableHttpException` / HTTP 503).
  - Native PDF text extraction runs first; if text missing or image upload, saves `content_match_status = 'pending'`, sets `payout.status = 'verifying'`, and dispatches `DispatchPayoutProofToAiService`.
  - On Check #2 `passed`, dispatches `GenerateMaskedProofJob`.
- `GenerateMaskedProofJob`:
  - `$tries = 3`, `$backoff = [30, 60, 120]`.
  - If proof is PNG/JPEG and bounding boxes for `source_account` / `source_balance` exist, draws solid black redaction boxes via `ext-gd` and uploads to `payout-proofs/masked/{payout_id}/`.
  - Otherwise generates a clean **SERMS Verified Disbursement Summary PDF** (reusing pure-PHP PDF stream generation pattern from `ReportGeneratorService`) containing claim reference, payout ref #, Medium Date disbursement date, net payout (`PHP X,XXX.XX`), and masked account (`****1234`), and uploads to `payout-proofs/masked/{payout_id}/`.
  - Inside `DB::transaction()`: transitions `payout.status = 'disbursed'`, sets `disbursed_at = now()`, `response_due_at = $businessDayCalculator->addBusinessDays(now(), 3)`, notifies employee with Medium Date deadline, logs `PAYOUT_DISBURSED`.
  - On job failure exhaustion (`failed(\Throwable $e)`): marks proof `content_match_status = 'verification_error'`, reverts `payout.status = 'pending_proof'`, and notifies Admins.

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Feature/PayoutProofVerificationFlowTest.php`
Expected: PASS.

---

### Task 7: Core Reimbursement Payout Workflow (`ReimbursementService` + `PayoutController`)

**Files:**
- Create: `apps/api/app/Modules/Reimbursements/Http/Controllers/PayoutController.php`
- Create: `apps/api/app/Modules/Reimbursements/Http/Requests/UploadPayoutProofRequest.php`
- Create: `apps/api/app/Modules/Reimbursements/Http/Requests/OverridePayoutProofRequest.php`
- Modify: `apps/api/app/Modules/Reimbursements/Http/Requests/StoreReimbursementRequest.php` (accept `payout_account_id` / `payout_channel_type`)
- Modify: `apps/api/app/Modules/Reimbursements/Services/ReimbursementService.php` (`storeReimbursement`, `grantReimbursement`, `confirmPayoutReceipt`)
- Modify: `apps/api/app/Modules/Reimbursements/routes/api.php`
- Test: `apps/api/tests/Feature/PayoutWorkflowTest.php`

**Interfaces:**
- Consumes: `PayoutProofService`, `PenaltyPaymentService`, `PenaltyStrikeService`, `PasswordVerificationService`, `UserPayoutAccount`
- Produces:
  - `POST /api/reimbursements/{id}/payout/proof` (`throttle:serms-api`, `serms.reimbursements.manage`)
  - `POST /api/reimbursements/{id}/payout/override` (`throttle:serms-password`, `serms.reimbursements.manage`)
  - `POST /api/reimbursements/{id}/payout/confirm` (employee 1-click receipt confirmation)
  - `GET /api/reimbursements/{id}/payout/proof-url` (role-scoped signed URL)

- [ ] **Step 1: Write the failing feature test**

Create `apps/api/tests/Feature/PayoutWorkflowTest.php` verifying:
- Employee submits reimbursement choosing a saved `payout_account_id` -> `reimbursements` snapshots `payout_channel_type`, `payout_provider`, `payout_account_name`, `payout_account_last4`; later editing/deleting the profile account does not alter the claim's snapshot.
- Finance grants an approved Bank/E-wallet reimbursement -> creates `payout` with `status = 'pending_proof'` (does **not** start 3-day clock yet until proof is verified).
- Finance grants a `PHP 0.00` `Penalty Offset` reimbursement OR `Cash` payout -> sets `payout.status = 'disbursed'` immediately with no proof required.
- Finance overrides a `needs_override` proof with `< 20` char reason -> `422`; with `>= 20` char reason + encrypted password -> `PAYOUT_PROOF_OVERRIDDEN` audit log + generates masked copy + `disbursed`.
- Employee clicks 1-click Confirm Receipt (`POST /api/reimbursements/{id}/payout/confirm`) -> sets `payout.status = 'confirmed'`, `confirmed_at`, `acknowledged_at`, auto-clears any `rmb_unsigned_overdue` strike, logs `PAYOUT_CONFIRMED`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/PayoutWorkflowTest.php`
Expected: FAIL.

- [ ] **Step 3: Implement `ReimbursementService` extensions, `PayoutController`, requests, and routes**

Ensure `grantReimbursement()` preserves existing penalty deduction (`PenaltyPaymentService::settleViaReimbursement()`), sets `payout.status = 'pending_proof'` for Bank/E-wallet when `netPayoutAmount > 0`, and preserves backward compatibility for existing `Cash`/`Penalty Offset` tests. Add explicit `confirmPayoutReceipt()` alongside legacy `acknowledgePayout()`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Feature/PayoutWorkflowTest.php`
Expected: PASS.

---

### Task 8: Automated Business-Day Reminders & `PenaltyStrikeService` Integration

**Files:**
- Create: `apps/api/app/Modules/Reimbursements/Console/Commands/ProcessPayoutRemindersCommand.php`
- Modify: `apps/api/app/Modules/Penalties/Services/PenaltyStrikeService.php` (business-day overdue checks for `payouts.status IN ('disbursed', 'overdue')`, skip `disputed`, reconcile `confirmed`)
- Modify: `apps/api/app/Modules/Notifications/Services/NotificationService.php` (add Day 1, Day 3, Disbursed, Dispute templates)
- Modify: `apps/api/app/Modules/Reimbursements/Providers/ReimbursementsServiceProvider.php` (register command)
- Modify: `apps/api/routes/console.php` (schedule `payouts:process-reminders` weekdays at `08:00` `Asia/Manila`)
- Test: `apps/api/tests/Feature/PayoutReminderAndHoldTest.php`

**Interfaces:**
- Consumes: `BusinessDayCalculator`, `PenaltyStrikeService`, `NotificationService`
- Produces:
  - `php artisan payouts:process-reminders`
  - `PenaltyStrikeService::syncUserStrikes()` respecting `payout.response_due_at` and `payout.status !== 'disputed'`

- [ ] **Step 1: Write the failing feature test**

Create `apps/api/tests/Feature/PayoutReminderAndHoldTest.php` testing:
- Running `payouts:process-reminders` on Business Day 1 sends `PAYOUT_CONFIRM_REMINDER_DAY1` once (`day1_reminder_sent_at` prevents duplicates on re-run).
- Running on Business Day 3 sends `PAYOUT_CONFIRM_REMINDER_DAY3` once (`day3_reminder_sent_at` prevents duplicates).
- Running after `response_due_at` sets `payout.status = 'overdue'`, issues `rmb_unsigned_overdue` via `PenaltyStrikeService`, and blocks new Reimbursement & Cash Advance requests with `403 PENALTY_HOLD_ACTIVE`.
- Disputed payouts (`status = 'disputed'`) do **not** receive reminders or overdue strikes.
- Confirming an overdue payout clears the strike automatically so new requests work again.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/PayoutReminderAndHoldTest.php`
Expected: FAIL.

- [ ] **Step 3: Implement command, schedule, notification templates, and `PenaltyStrikeService` updates**

Note: In `PenaltyStrikeService::syncUserStrikes()`, check `payout.status` when present: skip `disputed` / `pending_proof` / `verifying`, use `payout.response_due_at` (when set) instead of raw calendar `subDays(3)`, and treat `payout.status === 'confirmed'` as signed in `reconcileSignedActiveStrikes()`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Feature/PayoutReminderAndHoldTest.php`
Expected: PASS.

---

### Task 9: Payout Dispute Workflow (`PayoutDisputeService` + `PayoutDisputeController`)

**Files:**
- Create: `apps/api/app/Modules/Reimbursements/Services/PayoutDisputeService.php`
- Create: `apps/api/app/Modules/Reimbursements/Http/Controllers/PayoutDisputeController.php`
- Create: `apps/api/app/Modules/Reimbursements/Http/Requests/OpenPayoutDisputeRequest.php`
- Create: `apps/api/app/Modules/Reimbursements/Http/Requests/UploadOfficialStatementRequest.php`
- Create: `apps/api/app/Modules/Reimbursements/Http/Requests/ResolvePayoutDisputeRequest.php`
- Modify: `apps/api/app/Modules/Reimbursements/routes/api.php`
- Test: `apps/api/tests/Feature/PayoutDisputeTest.php`

**Interfaces:**
- Consumes: `ProofMetadataScanner`, `PayoutProofService`, `BusinessDayCalculator`, `PasswordVerificationService`, `PenaltyStrikeService`, `AuditLogService`
- Produces:
  - `POST /api/reimbursements/{id}/payout/dispute`
  - `GET /api/payout-disputes/{id}` (side-by-side Finance/Admin comparison payload)
  - `POST /api/payout-disputes/{id}/request-official-pdf`
  - `POST /api/payout-disputes/{id}/official-statement`
  - `POST /api/payout-disputes/{id}/resolve` (`throttle:serms-password`)

- [ ] **Step 1: Write the failing feature test**

Create `apps/api/tests/Feature/PayoutDisputeTest.php` testing:
- Opening a dispute with clean screenshot pauses timer (`timer_paused_at`, `remaining_business_seconds`) and sets `payout.status = 'disputed'`.
- Tampered screenshot (Photoshop/Canva metadata) is rejected `422`.
- Opening a dispute from `overdue` status pauses further escalation but keeps existing `PenaltyStrike` hold active until Finance resolves.
- Original disburser (`payout.granted_by`) receives `403` attempting to rule when not Finance Manager (L4+) / Super Admin.
- Ruling `resolved_redisbursed` **without** an employee-uploaded official PDF (`metadata_status = 'passed'`, `application/pdf`) returns `422`.
- Official PDF upload rejects JPEG/PNG or edited PDF (`422`), accepts clean PDF (`awaiting_official_pdf` -> `open`).
- Resolving as `resolved_redisbursed` (full or partial `difference_amount` + new proof) runs Checks #1 & #2, creates masked proof, resets `payout.status` to `disbursed` with fresh 3-business-day timer, and clears any prior hold.
- Resolving as `resolved_fee_only`, `resolved_confirmed`, or `resolved_tampered` closes payout as `confirmed` and logs `PAYOUT_DISPUTE_RESOLVED`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/PayoutDisputeTest.php`
Expected: FAIL.

- [ ] **Step 3: Implement `PayoutDisputeService`, controller, form requests, and routes**

Ensure static `route` ordering in `Reimbursements/routes/api.php` places `/payout-disputes/...` **before** dynamic `/{id}` routes!

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Feature/PayoutDisputeTest.php`
Expected: PASS.

---

### Task 10: Frontend — Saved Payout Accounts, Claim Selector & `StatusBadge`

**Pre-step:** Read `C:\Users\mobar\.gemini\config\plugins\demolab\skills\gemini-frontend-design\SKILL.md` and `C:\Users\mobar\.gemini\config\skills\ux-motion\SKILL.md`.

**Files:**
- Create: `apps/web/src/stores/payoutAccount.js`
- Create: `apps/web/src/components/profile/PayoutAccountsCard.vue`
- Modify: `apps/web/src/components/base/StatusBadge.vue` (add `pending_proof`, `verifying`, `confirmed`, `disputed`, `awaiting_official_pdf`)
- Modify: `apps/web/src/views/ProfileView.vue` (mount `PayoutAccountsCard`)
- Modify: `apps/web/src/views/ReimbursementFormView.vue` & `apps/web/src/composables/reimbursements/useReimbursementSubmit.js` (select saved payout account)
- Test: `apps/web/src/components/profile/PayoutAccountsCard.test.js`
- Test: `apps/web/src/views/ReimbursementFormView.payout-account.test.js`

**Interfaces:**
- Consumes: `GET/POST/DELETE /api/profile/payout-accounts`, existing `encryptPayload()` Web Crypto helper, `BaseButton.vue`, `StatusBadge.vue`
- Produces: Reusable `PayoutAccountsCard.vue` and `usePayoutAccountStore`.

- [ ] **Step 1: Write failing Vitest component tests**

`PayoutAccountsCard.test.js`: renders `****1234` masked accounts, encrypts `account_number` via Web Crypto helper before calling store `createAccount`, allows setting default and deleting.
`ReimbursementFormView.payout-account.test.js`: renders saved payout account dropdown and includes `payout_account_id` in submission payload.

- [ ] **Step 2: Run tests to verify they fail**

Run: `npm test -- src/components/profile/PayoutAccountsCard.test.js src/views/ReimbursementFormView.payout-account.test.js` (inside `apps/web`)
Expected: FAIL.

- [ ] **Step 3: Implement store, `StatusBadge` tokens, `PayoutAccountsCard`, and form selector**

Follow SERMS design rules (`BaseButton.vue`, `StatusBadge.vue`, Medium Date format, responsive desktop + `390x844` mobile layout).

- [ ] **Step 4: Run tests to verify they pass**

Run: `npm test -- src/components/profile/PayoutAccountsCard.test.js src/views/ReimbursementFormView.payout-account.test.js`
Expected: PASS.

---

### Task 11: Frontend — Finance Proof Verification, Employee 1-Click Confirm & Side-by-Side Dispute Reviewer

**Pre-step:** Apply `gemini-frontend-design` and `ux-motion` checklists (non-color status indicators, inline validation errors with ARIA attributes, loading state during async `verifying` polling, responsive desktop + `390x844` mobile layout).

**Files:**
- Create: `apps/web/src/components/payouts/DisputePayoutModal.vue`
- Create: `apps/web/src/components/payouts/PayoutDisputeReviewModal.vue`
- Modify: `apps/web/src/stores/reimbursement.js` (add `uploadPayoutProof`, `overridePayoutProof`, `confirmPayoutReceipt`, `openPayoutDispute`, `uploadOfficialDisputePdf`, `resolvePayoutDispute`, `fetchDisputeDetails`)
- Modify: `apps/web/src/components/reimbursements/GrantPayoutModal.vue` (upload proof for Bank/E-wallet, `verifying` polling state, soft-flag `needs_override` side-by-side comparison + `>=20`-char override reason + password)
- Modify: `apps/web/src/views/PayoutView.vue` & `apps/web/src/components/payouts/PayoutDetailsModal.vue` (masked proof viewer, Medium Date deadline countdown, 1-click Confirm Receipt modal, Funds Not Received / Official PDF upload buttons, Finance Open Dispute Review button)
- Test: `apps/web/src/components/reimbursements/GrantPayoutModal.proof.test.js`
- Test: `apps/web/src/components/payouts/PayoutDetailsModal.dispute.test.js`
- Test: `apps/web/src/components/payouts/PayoutDisputeReviewModal.test.js`

**Interfaces:**
- Consumes: Task 6, 7, 9 backend endpoints
- Produces: Complete Finance & Employee UI for proof upload, soft-flag override, 1-click confirmation, dispute filing, Official PDF upload, and side-by-side dispute resolution.

- [ ] **Step 1: Write failing Vitest tests**

1. `GrantPayoutModal.proof.test.js`: Bank/E-wallet requires proof upload; `PHP 0.00` Penalty Offset & Cash bypass proof upload; `needs_override` shows extracted vs. expected values and enforces 20-char justification + password.
2. `PayoutDetailsModal.dispute.test.js`: Shows masked proof link + Medium Date deadline; 1-click Confirm Receipt triggers confirmation dialog and calls `confirmPayoutReceipt`; Funds Not Received opens `DisputePayoutModal`; `awaiting_official_pdf` shows PDF-only upload control.
3. `PayoutDisputeReviewModal.test.js`: Renders Company proof vs. Employee screenshot + Official PDF side by side; disables `resolved_redisbursed` until Official PDF exists; handles `difference_amount` and password re-verify.

- [ ] **Step 2: Run tests to verify they fail**

Run: `npm test -- src/components/reimbursements/GrantPayoutModal.proof.test.js src/components/payouts/PayoutDetailsModal.dispute.test.js src/components/payouts/PayoutDisputeReviewModal.test.js`
Expected: FAIL.

- [ ] **Step 3: Implement store actions, modals, and view integrations**

- [ ] **Step 4: Run full frontend & backend test suites**

Run inside `apps/api`: `php artisan test`
Run inside `apps/web`: `npm test` and `npm run build`
Expected: All existing + new PHPUnit and Vitest suites pass with zero build errors.

---

## Self-Review

1. **Spec coverage:**
   - Scope & `PHP 0.00` Penalty Offset / Cash exemptions → Tasks 1, 7, 11.
   - `user_payout_accounts` encrypted at rest + `reimbursements` snapshot → Tasks 3, 4, 7, 10.
   - Check #1 Metadata/Tamper Gate + Check #2 Native PDF / `ocr-pipeline` + Masked Copy (`GenerateMaskedProofJob`) → Tasks 5, 6.
   - Business-day clock, Day 1/Day 3 idempotent reminders, `PenaltyStrikeService` hold & auto-clear → Tasks 2, 8.
   - Dispute workflow, Official PDF gate, Segregation of duties, 3 outcomes → Tasks 9, 11.
2. **Placeholder scan:** No `TBD`/`TODO` or unverified symbols; all new classes, routes, and methods are explicitly declared across `Interfaces` blocks.
3. **Type & naming consistency:** Enum values (`pending_proof`, `verifying`, `disbursed`, `confirmed`, `overdue`, `disputed`), proof stages (`disbursement`, `dispute_initial`, `dispute_official_pdf`, `redisbursement`), and dispute statuses (`open`, `awaiting_official_pdf`, `resolved_redisbursed`, `resolved_fee_only`, `resolved_confirmed`, `resolved_tampered`) match 1:1 between the spec, migrations, services, and Vue components.
