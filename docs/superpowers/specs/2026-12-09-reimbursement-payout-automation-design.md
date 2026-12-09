# SERMS Reimbursement Payout Verification & Automation Design Spec

**Date:** Dec 9, 2026  
**Status:** Draft — Pending User Review  
**Approach:** Hybrid Laravel (Native PDF + Metadata) + Existing `ocr-pipeline` (Image OCR)  
**Canonical Governance:** Before implementation begins, requirements and schema additions must be synced into [`docs/SERMS.md`](../../SERMS.md) per the SERMS Canonical Source of Truth rule.

---

## 1. Problem Statement & Goals

The current SERMS reimbursement payout flow records disbursement metadata and requires employee acknowledgment, but lacks automated proof verification, redacted proof sharing, business-day reminder automation, and structured dispute resolution. This design solves three operational gaps:

1. **Unverifiable "never received" claims:** Finance uploads official disbursement proof that is automatically verified and preserved alongside a masked employee copy.
2. **Edited or misapplied proofs:** Every uploaded proof (Finance or Employee) passes automated metadata tamper scanning and content matching before acceptance.
3. **Indefinitely open claims:** A 3-business-day confirmation clock sends automated Day 1 and Day 3 reminders and escalates unanswered payouts into SERMS's existing `PenaltyStrikeService` hold (`rmb_unsigned_overdue`).

### Scope & Exemptions
- **In scope:** Reimbursement payouts via **Bank Transfer** or **E-wallet**.
- **Exempt from proof upload:**
  - `PHP 0.00` **Penalty Offset** payouts (where overdue cash-advance monetary penalties absorb 100% of the reimbursement).
  - **Cash** payouts (if still selected by Finance).
  - Both exempt flows bypass `pending_proof` / `verifying` and transition directly to `disbursed` for employee confirmation.
- **Transfer fee policy:** All bank and e-wallet transfer fees are borne by the employee.

---

## 2. Data Model & Schema Additions

All tables follow SERMS Modular Monolith boundaries (`Users` owns employee payout accounts; `Reimbursements` owns payouts, proofs, and disputes; `Penalties` owns strike enforcement; `Shared` owns `BusinessDayCalculator`).

### 2.1 `user_payout_accounts` (`Users` module)
Stores reusable employee bank/e-wallet destinations so employees do not re-type account details on every claim.

| Column | Type | Notes |
| --- | --- | --- |
| `id` | `bigint` PK | |
| `user_id` | `bigint` FK (`users.id`) | Indexed |
| `channel_type` | `enum('bank', 'ewallet')` | |
| `provider_name` | `varchar(80)` | e.g., `BPI`, `BDO`, `UnionBank`, `GCash`, `Maya` |
| `account_name` | `varchar(150)` | Recipient full name on account |
| `account_number_encrypted` | `text` | Laravel `encrypted` cast (AES-256-CBC at rest) |
| `account_last4` | `char(4)` | Plaintext last 4 digits for masked display (`****1234`) & content match |
| `is_default` | `boolean` | Default `false` |
| `created_at` / `updated_at` / `deleted_at` | `timestamp` | Soft deletes only so historical snapshots stay traceable |

### 2.2 `reimbursements` (`Reimbursements` module — extended columns)
Snapshots the selected payout destination at submission time so later profile edits never mutate an in-flight claim's verification target:
- `payout_account_id` (`bigint` nullable FK -> `user_payout_accounts.id`)
- `payout_channel_type` (`enum('bank', 'ewallet', 'cash', 'penalty_offset')` nullable)
- `payout_provider` (`varchar(80)` nullable)
- `payout_account_name` (`varchar(150)` nullable)
- `payout_account_last4` (`char(4)` nullable)

### 2.3 `payouts` (`Reimbursements` module — extended columns)
Extends existing `payouts` table (preserving `gross_amount`, `penalty_deduction_amount`, `amount` [net payout], `granted_by`, `acknowledged_at`):
- `status` (`enum('pending_proof', 'verifying', 'disbursed', 'confirmed', 'overdue', 'disputed')`, default `'pending_proof'`)
- `disbursed_at` (`timestamp` nullable)
- `response_due_at` (`timestamp` nullable — computed as `disbursed_at + 3 business days`)
- `timer_paused_at` (`timestamp` nullable)
- `remaining_business_seconds` (`unsignedInteger` nullable — frozen when disputed)
- `confirmed_at` (`timestamp` nullable)
- `day1_reminder_sent_at` (`timestamp` nullable)
- `day3_reminder_sent_at` (`timestamp` nullable)

### 2.4 `payout_proofs` (`Reimbursements` module — strictly append-only)
No hard deletes or overwrites. Re-uploads and re-disbursements append new rows so full forensic evidence is preserved.

| Column | Type | Notes |
| --- | --- | --- |
| `id` | `bigint` PK | |
| `payout_id` | `bigint` FK (`payouts.id`) | Indexed |
| `uploaded_by` | `bigint` FK (`users.id`) | |
| `uploader_role` | `enum('finance', 'employee')` | |
| `proof_stage` | `enum('disbursement', 'dispute_initial', 'dispute_official_pdf', 'redisbursement')` | |
| `file_path` | `varchar(255)` | Private Supabase path `payout-proofs/raw/{payout_id}/...` |
| `masked_file_path` | `varchar(255)` nullable | Employee-visible Supabase path `payout-proofs/masked/{payout_id}/...` |
| `mime_type` | `varchar(64)` | `application/pdf`, `image/png`, `image/jpeg` |
| `file_hash` | `char(64)` | SHA-256 hash; unique across verified disbursement proofs |
| `reference_number` | `varchar(120)` nullable | Globally unique across verified disbursement/re-disbursement proofs |
| `metadata_status` | `enum('passed', 'clean_no_exif', 'failed_tamper')` | |
| `metadata_flags_json` | `json` nullable | Detected software, dates, `%%EOF` count, signature status |
| `content_match_status` | `enum('pending', 'passed', 'needs_override', 'failed_hard', 'overridden', 'verification_error')` | |
| `extracted_fields_json` | `json` nullable | Amount, fee, date, ref #, recipient name, account last 4, confidence |
| `override_by` | `bigint` nullable FK (`users.id`) | |
| `override_reason` | `text` nullable | Minimum 20 characters when overridden |
| `created_at` | `timestamp` | Append-only |

### 2.5 `payout_disputes` (`Reimbursements` module)
| Column | Type | Notes |
| --- | --- | --- |
| `id` | `bigint` PK | |
| `payout_id` | `bigint` FK (`payouts.id`) | Indexed |
| `opened_by` | `bigint` FK (`users.id`) | Employee who opened dispute |
| `initial_proof_id` | `bigint` FK (`payout_proofs.id`) | Employee screenshot / transaction history |
| `official_pdf_proof_id` | `bigint` nullable FK (`payout_proofs.id`) | Required official PDF before ruling in employee's favor |
| `reason` | `text` | Employee explanation |
| `status` | `enum('open', 'awaiting_official_pdf', 'resolved_redisbursed', 'resolved_fee_only', 'resolved_confirmed', 'resolved_tampered')` | |
| `decided_by` | `bigint` nullable FK (`users.id`) | Must `!= payout.granted_by` unless Finance Manager (L4+) / Super Admin fallback |
| `resolution_notes` | `text` nullable | Mandatory on resolution |
| `difference_amount` | `decimal(12,2)` nullable | Populated for full or partial re-disbursement |
| `decided_at` | `timestamp` nullable | |
| `created_at` / `updated_at` | `timestamp` | |

---

## 3. Payout State Machine

```mermaid
stateDiagram-v2
    [*] --> pending_proof: Approved (Bank / E-wallet)
    [*] --> disbursed: Approved (Cash / PHP 0.00 Penalty Offset)
    pending_proof --> verifying: Finance uploads proof
    verifying --> pending_proof: Hard check failed (422/409) or OCR error
    verifying --> disbursed: Checks pass or audited override + masked copy stored
    disbursed --> confirmed: Employee 1-click Confirm Receipt
    disbursed --> overdue: Past 3 business days without response (PenaltyStrike active)
    overdue --> confirmed: Employee Confirms Receipt (auto-clears strike)
    disbursed --> disputed: Employee reports Funds Not Received (timer pauses, no block)
    overdue --> disputed: Employee opens dispute (pauses escalation; existing hold stays until resolved)
    disputed --> verifying: Finance rules company mistake / underpaid & uploads re-disbursement proof
    disputed --> confirmed: Finance rules fee-only shortfall / arrived in full / edited proof
```

**Anti-bypass rule for `overdue → disputed`:** If an employee already missed the 3-business-day window and incurred an active `rmb_unsigned_overdue` hold, opening a dispute pauses further escalation but does **not** lift the hold until Finance resolves the dispute (preventing bogus disputes from bypassing the hold).

---

## 4. Automated Verification Pipeline

### 4.1 Check #1 — Metadata & Tamper Gate (`ProofMetadataScanner`, Sync `<300ms`)
Runs synchronously on upload before persisting or dispatching async OCR:
1. **Format & Integrity:** Allows only JPEG, PNG, PDF `<= 2MB`; validates both MIME type and magic bytes. Computes SHA-256 `file_hash`; rejects reuse of an existing disbursement proof file with `409 Conflict`.
2. **PDF Tamper Inspection:** Parses PDF Info dictionary, XMP metadata, `/Sig` / `/ByteRange` digital signature markers, and `%%EOF` revision count:
   - **Hard-block (`422`):** `Producer` or `Creator` matches editor blocklist (`Photoshop`, `Canva`, `ILovePDF`, `Smallpdf`, `Sejda`, `Foxit`, `Microsoft Word`, `LibreOffice`, `Figma`, `GIMP`), OR `ModDate > CreateDate + 60 seconds`, OR multiple `%%EOF` incremental saves without a valid bank signature.
3. **Image Tamper Inspection (PNG/JPEG):** Scans EXIF (`Software`, `DateTimeOriginal` vs `DateTime`) and PNG `tEXt`/`iTXt`/XMP chunks against the same editor blocklist.
   - Missing EXIF alone is tagged `clean_no_exif` (accepted for disbursement and initial dispute screenshots because PH bank/e-wallet "Save Receipt" exports routinely strip EXIF).
4. **Dispute Official PDF Rule:** Uploads with `proof_stage = 'dispute_official_pdf'` strictly require `mime_type = 'application/pdf'` AND `metadata_status = 'passed'`.

### 4.2 Check #2 — Content Match (`PdfTextExtractor` + `ocr-pipeline` + `ProofContentMatcher`)
1. **Native PDF Fast Path:** If the proof is a PDF with an embedded text layer, `PdfTextExtractor` parses fields (`amount`, `transfer_fee`, `transfer_date`, `reference_number`, `recipient_name`, `account_last4`) directly in PHP with zero OCR latency.
2. **Async Image / Scanned PDF Path:** Uploads raw file to Supabase `payout-proofs/raw/{payout_id}/`, sets `payout.status = 'verifying'`, and dispatches `DispatchPayoutProofToAiService` to the existing `ocr-pipeline` (`mode: 'payout_proof'`, staying within SBSI's `<= 1.5B` parameter limit). Results return to `POST /api/serms/ai/payout-proof-callback` (authenticated via existing `AuthenticateAiServiceApi`).
3. **Deterministic Matching Rules (`ProofContentMatcher`):**
   - **Hard-block (`failed_hard`, no override):**
     - `reference_number` already exists on another verified disbursement/re-disbursement proof (`409 Conflict`).
     - `amount` does not equal `payout.amount` (net payout after any penalty deduction) AND does not equal `payout.amount - detected_fee` (where `detected_fee` is explicitly parsed and `<= PHP 50.00`).
     - `transfer_date` is earlier than `reimbursement.approved_at` or more than 1 day in the future.
   - **Soft-flag (`needs_override`, Finance review):**
     - Bank-masked or abbreviated recipient name (e.g., `J*** D***`), missing `account_last4`, or OCR confidence `< 0.80` on non-amount fields.
     - Finance sees extracted vs. expected values side by side and may either **Re-upload** or **Override** (requires `>= 20`-character justification, client-encrypted password re-verification via `PasswordVerificationService::verify()`, and `PAYOUT_PROOF_OVERRIDDEN` audit log).

### 4.3 Masked Copy Generation (`GenerateMaskedProofJob`)
- Runs automatically on verification pass (or audited override) before the payout enters `disbursed`.
- **Never modifies the raw file.** Keeps raw file in Finance/Admin-only prefix `payout-proofs/raw/{payout_id}/`.
- Writes an employee-visible sanitized proof to `payout-proofs/masked/{payout_id}/`:
  - Redacts company source account numbers and balances using OCR/PDF bounding boxes.
  - Fallback when bounding boxes are unavailable: renders a clean **SERMS Verified Disbursement Summary PDF** displaying reference number, disbursement date (Medium Date format), net payout (`PHP X,XXX.XX`), and masked recipient account (`****1234`).
- Atomically transitions `payout.status` to `disbursed`, sets `disbursed_at` and `response_due_at`, writes `PAYOUT_DISBURSED` audit log, and dispatches `PAYOUT_DISBURSED` notification.

---

## 5. Scheduled Reminders, Overdue Hold & Dispute Workflow

### 5.1 Business-Day Clock & Scheduler
- **`BusinessDayCalculator` (`Shared` module):** Counts Mon–Fri excluding configurable Philippine public holidays (`config/serms_holidays.php`).
- **Scheduled Command (`payouts:process-reminders`, daily at 08:00 PHT, Mon–Fri):**
  1. **Day 1 elapsed** (`status = 'disbursed'`, `day1_reminder_sent_at IS NULL`): sends `PAYOUT_CONFIRM_REMINDER_DAY1` template and stamps `day1_reminder_sent_at`.
  2. **Day 3 (due today)** (`status = 'disbursed'`, `day3_reminder_sent_at IS NULL`): sends `PAYOUT_CONFIRM_REMINDER_DAY3` ("Final day before new request hold") and stamps `day3_reminder_sent_at`.
  3. **Past `response_due_at`:** transitions `payout.status = 'overdue'` and invokes `PenaltyStrikeService` to issue `rmb_unsigned_overdue` (blocking new Reimbursement and Cash Advance submissions with `403 PENALTY_HOLD_ACTIVE`, while keeping Confirm Receipt, Dispute, and Liquidation accessible).

### 5.2 Employee Actions
- **Confirm Receipt (`POST /api/reimbursements/{id}/payout/confirm`):** 1-click action with explicit confirmation modal (no upload). Sets `status = 'confirmed'`, `confirmed_at = now()`, `acknowledged_at = now()`, auto-clears any `rmb_unsigned_overdue` strike on this payout in the same `DB::transaction()`, writes `PAYOUT_CONFIRMED` audit log, and dispatches PRS/TS status sync in `DB::afterCommit()`.
- **Report Funds Not Received (`POST /api/reimbursements/{id}/payout/dispute`):** Requires transaction-history screenshot (passes Check #1 tamper scan) + explanation. Creates `payout_disputes` row (`status = 'open'`), sets `payout.status = 'disputed'`, freezes timer (`timer_paused_at`, `remaining_business_seconds`), prevents strike creation while open, and notifies Finance.

### 5.3 Side-by-Side Dispute Resolution (Finance/Admin)
- **Segregation of Duties:** `decided_by` must not equal `payout.granted_by` (`403 Forbidden`), with fallback allowing Finance Manager (L4+) or Super Admin when no alternate Finance officer is available.
- **Official PDF Gate:** Before ruling `resolved_redisbursed`, the employee must upload an official bank/e-wallet statement PDF (`POST /api/payout-disputes/{id}/official-statement`) that passes Check #1 (`metadata_status = 'passed'`, strict PDF) and covers `disbursed_at`. Finance can trigger **Request Official Statement PDF** (`status = 'awaiting_official_pdf'`).
- **Side-by-Side Reviewer UI:** Displays Company's unmasked disbursement proof on the left and Employee's initial screenshot + official statement PDF on the right, alongside Check #1/#2 badges.
- **Three Resolution Outcomes** *(all require client-encrypted password re-verification, `resolution_notes`, and `PAYOUT_DISPUTE_RESOLVED` audit log)*:
  1. **Company mistake / underpaid (`resolved_redisbursed`):** Finance enters full net payout or `difference_amount` and uploads new proof -> runs Checks #1 & #2 -> generates new masked copy -> transitions `payout.status` back to `disbursed` with a fresh 3-business-day timer (clearing any prior `overdue` strike).
  2. **Shortfall is transfer fee only (`resolved_fee_only`):** Closes payout as `confirmed`, clears any prior strike, and notifies employee with the transfer fee policy breakdown.
  3. **Arrived in full / edited proof (`resolved_confirmed` or `resolved_tampered`):** Closes payout as `confirmed` and permanently records the finding on the dispute and audit log.

---

## 6. Security, Audit Trail & Error Handling

### 6.1 Security & Privacy
- **Client + At-Rest Encryption:** `account_number` is pre-encrypted on the Vue client using SERMS's existing AES-256-GCM + RSA wrapper and stored via Laravel `encrypted` cast. API payloads expose only `account_last4` (`****1234`), except to authorized Finance/Admin during disbursement.
- **Supabase Access Control:** Raw proofs (`payout-proofs/raw/`) use short-lived Finance/Admin-only signed URLs; employees receive signed URLs exclusively for `payout-proofs/masked/`.
- **Rate Limiting:** `throttle:serms-password` on proof overrides and dispute rulings; standard auth/RBAC `401`/`403` guards on all routes.

### 6.2 Immutable Audit Events
All mutations call `AuditLogService::log()` inside the same `DB::transaction()` with `before_state` and `after_state`:
- `PAYOUT_ACCOUNT_SAVED`, `PAYOUT_ACCOUNT_DELETED`
- `PAYOUT_PROOF_UPLOADED`, `PAYOUT_PROOF_REJECTED`, `PAYOUT_PROOF_OVERRIDDEN`
- `PAYOUT_DISBURSED`, `PAYOUT_CONFIRMED`, `PAYOUT_OVERDUE_HOLD`
- `PAYOUT_DISPUTE_OPENED`, `PAYOUT_DISPUTE_PDF_UPLOADED`, `PAYOUT_DISPUTE_RESOLVED`

### 6.3 Boundary Error Handling
- Explicit `try-catch` (log structured context + rethrow or map to 4xx/5xx; never swallow inside `DB::transaction()`) at Supabase, PDF parsing, `ocr-pipeline`, and image-masking boundaries.
- **Supabase unavailable:** Upload fails immediately (`503 Service Unavailable`); payout remains `pending_proof`.
- **`ocr-pipeline` / `GenerateMaskedProofJob` failure:** Queued jobs retry 3 times with exponential backoff; on exhaustion, mark proof `verification_error`, revert payout to `pending_proof` (unlocking re-upload/retry), and alert Finance/Admins via `Notifications`.

---

## 7. Automated Testing Plan

### 7.1 Backend (PHPUnit)
- **`ProofMetadataScannerTest`:** Clean bank PDF passes; Canva/Photoshop/ILovePDF/`ModDate > CreateDate`/multi-`%%EOF` PDFs fail `422`; clean app PNG without EXIF passes as `clean_no_exif`; Photoshop PNG fails `422`; duplicate SHA-256 hash fails `409`; `dispute_official_pdf` rejects non-PDF or `clean_no_exif`.
- **`ProofContentMatcherTest`:** Exact net payout match passes; net minus transfer fee (`<= PHP 50.00`) passes; wrong amount hard-blocks; reused reference number fails `409`; transfer date before approval hard-blocks; masked name triggers `needs_override` and succeeds with `>= 20`-char reason + password re-verify.
- **`BusinessDayCalculatorTest`:** Skips weekends and configured PH holidays; accurately freezes and resumes `remaining_business_seconds`.
- **`PayoutWorkflowTest`:** Full 4-step happy path; `PHP 0.00` Penalty Offset & Cash bypass; idempotent Day 1 & Day 3 reminders; Day 3+ `PenaltyStrikeService` block (`403 PENALTY_HOLD_ACTIVE`) and auto-clear on Confirm Receipt; dispute timer pause; `overdue → disputed` hold preservation; official PDF gate before `resolved_redisbursed`; segregation of duties (`403` for original disburser); all 3 dispute resolutions including partial `difference_amount` re-disbursement.

### 7.2 Frontend (Vitest)
- Saved payout account selector + encrypted submission + `****1234` masked rendering.
- Finance disbursement proof upload, async `verifying` status polling, and soft-flag override modal.
- Employee masked proof preview, 1-click Confirm Receipt modal, and Funds Not Received dispute modal (including Official Statement PDF upload).
- Finance side-by-side dispute comparison view and 3-outcome resolution modal.

---

## 8. Cross-Repo Dependency Note
- `ocr-pipeline` is a sister repository (read-only unless explicitly authorized). Phase 1 of implementation can ship full native PDF verification + metadata scanning + reminders + disputes inside SERMS immediately, while adding the `mode: 'payout_proof'` extraction prompt in `ocr-pipeline` requires explicit user authorization to edit that repo.
