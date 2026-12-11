# SERMS Master Specification (Canonical Single Source of Truth)

**Project:** Smart Expense & Reimbursement Management System (SERMS)  
**Client / Partner:** Science Biotech Specialties Inc. (SBSI) — [https://sbsi.com.ph/about-us/](https://sbsi.com.ph/about-us/)  
**Academic Context:** 3rd & 4th Year Capstone Project (Capstone 1: Completed July 2026 · Capstone 2: September–December 2026)  
**Date:** 2026-09-01  
**Version:** 1.5.1  
**Owner:** SERMS Engineering & Architecture Council (Capstone Team)  
**Status:** Canonical Source of Truth  
**Last reconciled:** 2026-09-01 (Documentation suite refactor & standardization of 'What this is' sections across all docs)  
**Canonical Spec:** [SERMS.md](SERMS.md) · **Related Docs:** [index.md](index.md) · [PRD.md](PRD.md) · [SAD.md](SAD.md) · [SDD.md](SDD.md) · [DSD.md](DSD.md) · [Build.md](Build.md) · [OPS.md](OPS.md) · [QAD.md](QAD.md) · [CHANGELOG.md](CHANGELOG.md) · [TS_INTEGRATION_HANDOFF.md](TS_INTEGRATION_HANDOFF.md) · [AGENTS.md](../AGENTS.md)

---

> **What this is:** The canonical, authoritative Master Single Source of Truth for the Smart Expense & Reimbursement Management System (SERMS). It unifies product requirements (PRD), software architecture (SAD), modular system design and crypto protocols (SDD), clinical design system (DSD), build operations and agent guardrails (Build/AGENTS), cloud infrastructure (OPS), QA testing datasets (QAD), and historical context (CHANGELOG) into a single overarching reference. All other documentation files and code implementations derive from and must align with this document.

---

> [!IMPORTANT]
> **CANONICAL GOVERNANCE DIRECTIVE:**  
> This file (`docs/SERMS.md`) is the **primary, authoritative single source of truth** for the entire SERMS ecosystem. All human developers, AI agents, subagents, and downstream documentation guides (`PRD.md`, `SAD.md`, `SDD.md`, `DSD.md`, `Build.md`, `OPS.md`, `QAD.md`, `index.md`, and `AGENTS.md`) **MUST cross-reference this file first** before initiating any design, implementation, refactoring, or testing task. If any modification, architectural change, or requirement evolution is required, **this file must be updated first** before applying changes elsewhere.

---

## Table of Contents

1. [Document Read Order & Governance](#1-document-read-order--governance)
2. [Project & Client Background (SBSI & Capstone Ecosystem)](#2-project--client-background-sbsi--capstone-ecosystem)
3. [Client Server Constraints, AI Limits & Tech Decisions](#3-client-server-constraints-ai-limits--tech-decisions)
4. [Product Vision, Business Rules & Compliance (PRD)](#4-product-vision-business-rules--compliance-prd)
5. [Software Architecture & System Topology (SAD)](#5-software-architecture--system-topology-sad)
6. [System Design, Modules & Cryptography (SDD)](#6-system-design-modules--cryptography-sdd)
7. [Design System & Frontend UX Standards (DSD)](#7-design-system--frontend-ux-standards-dsd)
8. [Development, Build & Guardrail Conventions (Build & AGENTS)](#8-development-build--guardrail-conventions-build--agents)
9. [Operations, Reliability, Cloud & Azure Infra (OPS)](#9-operations-reliability-cloud--azure-infra-ops)
10. [Quality Assurance & Receipt Testing Guide (QAD)](#10-quality-assurance--receipt-testing-guide-qad)
11. [Changelog & Historical Context (CHANGELOG)](#11-changelog--historical-context-changelog)

---

## 1. Document Read Order & Governance

Every session, developer, and AI agent must ingest documentation in this exact sequence:

1. **`docs/SERMS.md`** *(This file — The Canonical Master Source of Truth)*
2. **`docs/CHANGELOG.md`** *(Historical context, ADRs, and change evolutions)*
3. **`docs/PRD.md`** *(Product requirements, workflows, and business compliance rules)*
4. **`docs/SAD.md`** *(Software architecture and modular monolith layering)*
5. **`docs/SDD.md`** *(System design, database ER diagram, crypto, and OCR pipeline)*
6. **`docs/DSD.md`** *(Design system, typography, 22-status badge map, and border rules)*
7. **`docs/OPS.md`** *(Operations runbook, Azure student budget, SLOs, and incident response)*
8. **`docs/QAD.md`** *(QA test plan, sample receipt datasets, and validation gates)*
9. **`docs/Build.md`** *(Build setup, golden path implementation patterns, and development guardrails)*
10. **`AGENTS.md`** *(Materialized developer & agent operational guide)*

---

## 2. Project & Client Background (SBSI & Capstone Ecosystem)

### 2.1 The Client: Science Biotech Specialties Inc. (SBSI)
- **Company Profile:** Science Biotech Specialties Inc. (SBSI) is a prominent healthcare and biotechnology solutions provider in the Philippines, delivering clinical laboratory diagnostics, medical devices, reagents, and technical field services.
- **Official Website:** [https://sbsi.com.ph/about-us/](https://sbsi.com.ph/about-us/)
- **Operational Need:** SBSI field engineers, sales representatives, and laboratory technicians regularly incur field travel and emergency procurement expenses. Manual paper-and-spreadsheet expense workflows create delays, tax non-compliance risks under Philippine Bureau of Internal Revenue (BIR) regulations, and untracked cash advance liquidations.

### 2.2 Academic Context & Turnover Mandate
- **Capstone Curriculum:** SERMS is developed as a core requirement for 3rd and 4th-year Computer Science / IT Capstone. The project requires partnering with a real-world enterprise client (SBSI), developing an integrated multi-system suite, deploying it to production infrastructure, and formally turning over the completed system to SBSI.
- **Timeline & Milestones:**
  - **Capstone 1 (Concluded July 2026):** Domain modeling, core modular monolith architecture, initial UI design, prototype OCR integration, and academic defense.
  - **Capstone 2 (September – December 2026):** Full multi-system ecosystem integration, deployment to Azure via `capstone-azure-infra`, user acceptance testing (UAT) with SBSI stakeholders, compliance verification, and final client turnover.

### 2.3 The Multi-System Capstone Ecosystem
SERMS operates as one of four integrated enterprise sub-systems designed for SBSI:

```mermaid
graph TD
    User([SBSI Employees / Admins]) --> AuthModule[capstone-auth-module\nCentral Auth & Reverse Proxy :3001]
    
    subgraph "Integrated Capstone Ecosystem"
        AuthModule -->|SSO / Reverse Proxy| CMS[CMS\nCustomer Management System]
        AuthModule -->|SSO / Reverse Proxy| SERMS[SERMS\nSmart Expense Reimbursement Management System]
        AuthModule -->|SSO / Reverse Proxy| PRS[PRS\nProductivity Report System]
        AuthModule -->|SSO / Reverse Proxy| TS[TS\nTicketing System]
    end

    SERMS <-->|Contract & Vendor Sync| CMS
    SERMS <-->|Bi-directional Status Sync| PRS
    SERMS <-->|Ticket Reimbursement & Status Sync| TS
    SERMS -->|Async OCR Extraction| OCR[ocr-pipeline\nExternal AI OCR Service]
```

1. **CMS (Customer Management System):** Manages SBSI healthcare accounts, hospital/laboratory client profiles, contact points, and customer engagement histories.
2. **SERMS (Smart Expense Reimbursement Management System — This Project):** Automates reimbursement submissions, cash advance disbursements, OCR receipt parsing, BIR VAT classifications, advance liquidations, and overdue penalty assessments.
3. **PRS (Productivity Report System):** Tracks employee daily deliverables, field diagnostic schedules, and synchronizes reimbursement statuses for project cost accounting.
4. **TS (Ticketing System):** Manages customer service tickets, clinical diagnostic equipment maintenance requests, and technical escalation pipelines, forwarding field engineer ticket reimbursements into SERMS and synchronizing ticket/reimbursement statuses bi-directionally.
5. **Central Access Gateway (`capstone-auth-module`):** All sub-systems (CMS, SERMS, PRS, TS) can **only** be accessed through `capstone-auth-module`. It provides unified SSO, JWT token issuance, session validation, and reverse proxy routing.

---

## 3. Client Server Constraints, AI Limits & Tech Decisions

### 3.1 Client Server Permissions & Resource Constraints
SBSI granted permission for their on-premises / dedicated server to be used for hosting, with strict resource and architecture constraints:

| Constraint / Area | Client Specification / Permission | Status / SERMS Resolution |
|---|---|---|
| **AI Model Ceiling** | **Max 1.5B Parameters:** SBSI strictly capped local/embedded LLM execution to lightweight models (<= 1.5B parameters) to prevent GPU/CPU starvation on shared hardware. | **Enforced:** SERMS OCR extraction prompts and categorization models in `ocr-pipeline` strictly utilize lightweight <= 1.5B parameter models (e.g. Qwen 2.5 1.5B / SmolLM) paired with Tesseract OCR. |
| **Relational Database** | **MySQL Recommended:** SBSI recommended MySQL to match their existing internal systems. | **Approved / Aligned:** Core SERMS transactional database runs on MySQL 8.0 with pre-aggregated SQL queries. |
| **Frontend Framework** | **Vue Recommended:** SBSI standardizes internal frontend systems on Vue. | **Approved / Aligned:** SERMS client is built in Vue 3 (Composition API) with Pinia and Tailwind CSS. |
| **In-Memory Cache (Redis)** | **No Permission Granted:** SBSI did not grant official server permission for Redis. | **Overridden:** Containerized Redis is utilized in Docker for caching and queue acceleration. For strict client compliance upon turnover, SERMS maintains a transparent fallback to Laravel's MySQL Database cache/queue driver (`CACHE_STORE=database`, `QUEUE_CONNECTION=database`). |
| **NoSQL Database (MongoDB)** | **No Permission Granted:** SBSI did not grant official server permission for MongoDB. | **Overridden:** Utilized externally in the standalone `ocr-pipeline` AI service project for storing flexible JSON document schemas, raw OCR bounding boxes, and AI extraction logs. Core SERMS contains zero direct MongoDB dependencies. |

---

## 4. Product Vision, Business Rules & Compliance (PRD)

### 4.1 BIR VAT Rules & Financial Compliance
- **BIR VAT Validation:** Receipts must be strictly classified as **VAT** or **NON-VAT** based on Bureau of Internal Revenue (BIR) validation logic, never on unverified user input.
- **Immutable Auditing:** Append-only audit logs must be recorded for every financial mutation and retained for a minimum of 10 years. Updates and deletes on `audit_logs` and `penalties` tables are strictly forbidden, and `PenaltyStrike` blocks hard deletes via a `deleting()` model guard (resolutions transition active strikes to `reset` or `waived` rather than deleting rows).
- **Session Policies:** Standard user sessions timeout after 90 minutes; Admin/IT sessions timeout after 60 minutes. Concurrent sessions from distinct IP addresses are blocked.
- **No Hallucinations / No Fabrications:** Financial amounts, approval states, penalty calculations, and OCR outputs must never be guessed or fabricated. Missing fields require explicit clarification.

### 4.2 Functional Domain Workflows
- **Expense Reimbursement Submission:** User uploads receipts (JPEG, PNG, PDF <= 2MB). Files are uploaded to Supabase Bucket -> OCR Queue Job dispatches -> external AI processes receipt -> BIR VAT classification, 90-day duplicate check, and system-locked multi-currency FX snapshot conversion to `PHP` run -> user confirms and submits the reimbursement request (with `reimbursements.amount` computed authoritatively in `PHP`).
- **Multi-Receipt Auto-Split & Isolation:** Across all Multi Receipt upload entry points (Reimbursements, My Expense, and Liquidations, up to 6 files), `ocr-pipeline` automatically determines whether the uploaded files represent 1 long multi-segment receipt or multiple distinct receipts (including mixed batches). Single-receipt multi-segment uploads continue rendering as 1 stacked card (`StackedReceiptDeck`) when `split_receipts` is absent. When `split_receipts` is returned during OCR polling, SERMS expands the placeholder into separate individual receipt cards, surfaces an info toast (`Detected N separate receipts — split into individual receipt cards.`), assigns each card only its own `segment_indices` image(s) (preserving single-image vs multi-segment preview behavior), and isolates quality/duplicate/OCR rejections per card without discarding valid sibling cards. Selecting 1 file in Multi Receipt mode falls back cleanly to standard single-receipt upload.
- **Multi-Currency Receipt FX Conversion to PHP:** Foreign-currency receipts preserve their original ISO 4217 `currency` (`char(3)`, defaulting to `PHP`) and `total_amount` on `receipts`, while SERMS resolves and system-locks the conversion snapshot (`exchange_rate`, `converted_php_amount`, `exchange_rate_date`, `exchange_rate_source`) against `currency_rates`. Employees cannot edit or override exchange rates. Live FX rates are synchronized daily via the `currencies:sync` Laravel Scheduler job from ExchangeRate-API Open Access (`https://open.er-api.com/v6/latest/PHP`); when a cached rate is missing or `>24h` old, SERMS performs an on-demand refresh with graceful fallback to the latest cached rate if the external API is unreachable, returning `422` only for unrecognized currency codes. UI receipt modals/cards display a read-only PHP conversion caption while keeping Reimbursement (`reimbursements.amount`) and Liquidation (`liquidations.total_expense_amount`) summary totals strictly in `PHP`.
- **Cash Advance & Routing:** Employee submits purpose, amount, expected disbursement date, liquidation date, and preferred non-cash payout method (`Use Profile Default`, `Bank Transfer`, `E-wallet`, `Card`, `Visa`, or `Other` — `Cash` is disallowed because a reference is required; `use_profile_default` or a saved `payout_account_id` snapshots the employee's `UserPayoutAccount`, while manual methods require a destination account number plus optional bank/provider name encrypted in transit/at rest and revealed only to Finance in `GrantPayoutModal`) -> request routes through active `approval_thresholds` -> Finance/Admin disburses funds via the shared `GrantPayoutModal` (pre-filled from the requestor's preference with decrypted `Send To Account #`, recording `granted_by`, `payout_method` [`Bank Transfer`, `E-wallet`, `Card`, `Visa`, `Other`], optional `payout_method_other`, a verified pre-grant proof of payment for `Bank Transfer` / `E-wallet` (`POST /api/cash-advances/{id}/payout/pre-grant-proof`, strict automated verification, `cash_advance_disbursements.payout_proof_id` linked with the reference taken from the proof) or mandatory `reference` / `reference_number` for `Card` / `Visa` / `Other`, `granter_signature`, and password re-verification, while preserving legacy `{ channel, reference, password }` support) -> employee acknowledges receipt via signature in Cash Advances or the unified Payout module (`PayoutView.vue`, supporting both `Reimbursement` and `Cash Advance` payout types) -> status transitions to `signed` / `unliquidated`. Before signing, the employee may instead report **Funds Not Received** (`POST /api/cash-advances/{id}/payout/dispute`, mirroring the reimbursement dispute in §6.11), moving the advance to `disputed` with the signing clock / unsigned strike paused until Finance resolves it (re-disbursement updates the existing disbursement row; fee-only / confirmed / tampered returns it to `disbursed` awaiting signature).
- **Advance Liquidation & Variance:** Employee submits liquidation report with matching receipts whose server-computed PHP `total_expense_amount` (summed from attached receipts' `converted_php_amount`) is equal to or greater than the cash advance's **principal** outstanding balance (`outstanding_balance` minus the unpaid overdue penalty). Accrued overdue penalties are **excluded** from the liquidation computation — they are not part of any receipt and are never settled with receipts; they remain separately payable via direct penalty settlement / reimbursement penalty offset (`penalty_payments` FIFO), are shown in the Settlement Summary and admin Review modal as a separate informational line outside the totals, and survive liquidation approval untouched by overpayment. Submissions or updates with `total_expense_amount < principal outstanding` are strictly blocked at both the UI and API (`422` validation error) layers; excess expenses beyond the principal are tracked as overpayment for reimbursement forwarding -> accounting audits and approves -> status marked `liquidated` (with any unpaid penalty remaining in `outstanding_balance`).
- **Daily Overdue Penalties:** Nightly queued job scans unliquidated cash advances past their 7-day grace period -> applies configured daily penalty (`PHP 50.00/day`) capped at a maximum of **`PHP 500.00` (10 penalty days) per cash advance** -> writes immutable penalty records. Existing persisted penalty records remain immutable and never accrue further once the `PHP 500.00` / 10-day ceiling is reached.
- **Direct Overdue Liquidation Penalty Settlement & Cash Advance Hold:** Employees view accrued, paid, overdue request count, and unsettled monetary penalty balances in `/penalties` (`PenaltiesView.vue`) and settle individual overdue Cash Advances via digital payment channels (**Maya**, **GCash**, or **Bank Transfer — BDO / BPI**) configured in the Admin-managed `company_payment_accounts` table:
  - **Immediate Cash Advance Monetary Hold (`MONETARY_PENALTY_HOLD_ACTIVE`, `403 Forbidden`):** Whenever an employee has `unpaid_penalty_total > PHP 0.00`, new Cash Advance requests (`CashAdvanceService::createAdvance()`, `PrsCashAdvanceService`) are blocked until the unpaid penalty balance reaches `PHP 0.00` (while keeping Reimbursement submissions open for automatic penalty offset, and keeping Liquidations and Penalty Settlement open). Active unsigned-payout strikes (`PENALTY_HOLD_ACTIVE`) continue blocking both Cash Advances and Reimbursements.
  - **Full-Balance Settlement Submission & Transfer Note (`PEN-YYYY-NNNNN`):** Selecting a payment channel auto-displays SBSI's active receiving account details and required transfer note (`PEN-{YYYY}-{padded_ca_id}`). Employees submit full payment of that Cash Advance's unsettled penalty (`Amount Paid`, `Payment Date`, `Payment Method`, `Reference Number`, and `Proof of Payment` JPEG/PNG/PDF `<= 2MB`), transitioning the request to `pending_verification`.
  - **Automated Metadata & OCR Checks (Assistive Only — No Auto-Approval):** Synchronous `ProofMetadataScanner` (`<= 2MB`, MIME/magic bytes, editing software blocklist, ModDate/CreateDate drift) and SHA-256 `file_hash` / `reference_number` duplicate checks hard-reject tampered or reused proofs (`422` / `409`). Native PDF (`PdfTextExtractor`) or async `ocr-pipeline` (`mode: 'payout_proof'`) extraction runs `PenaltyProofContentMatcher` to compare `Amount`, `Reference Number`, `Payment Date`, and recipient account last 4 digits against the defined SBSI receiving account (recipient name is not checked — payers may pay from a different GCash/bank account) and flag `< 80%` confidence (`low_confidence`) for Finance review.
  - **Segregated Finance Verification & Append-Only Recording:** Finance reviews the uploaded proof alongside Metadata and Content Match results in `/admin/penalties` (`AdminPenaltiesView.vue`). Self-verification is blocked (`403 Forbidden`). `Verify & Record Payment` requires client-encrypted password re-verification (`PasswordVerificationService`), inserts an immutable `penalty_payments` row (`payment_method` = `maya` / `gcash` / `bank_transfer`), reduces `cash_advances.outstanding_balance`, writes `PENALTY_SETTLEMENT_VERIFIED`, and lifts the Cash Advance monetary hold once `unpaid_penalty_total == PHP 0.00`. `Reject` requires a reason (`min:10` chars), logs `PENALTY_SETTLEMENT_REJECTED`, and notifies the employee to re-upload proof.
- **Automatic Overdue Monetary Penalty Deduction via Reimbursement:** Employees with unpaid overdue liquidation monetary penalties across any cash advance (`overdue`, `under-review`, or `liquidated` — penalty portion only, never cash advance principal) automatically have those penalties deducted when a reimbursement payout is granted:
  - **Append-Only Settlement Ledger (`penalty_payments`):** Penalty payments are recorded in an immutable append-only `penalty_payments` table (`cash_advance_id`, `user_id`, `reimbursement_id`, `amount`, `payment_method = 'reimbursement_deduction'`, `recorded_by`, `notes`) while keeping `penalties` strictly append-only. Unpaid monetary penalty per cash advance is `max(0, SUM(penalties.penalty_amount) - SUM(penalty_payments.amount))`.
  - **Preview vs. Atomic Settlement at Grant:** Submission, details, and approval views preview the employee's live unpaid penalty and estimated net payout. Deduction is locked and settled atomically inside `DB::transaction()` (`lockForUpdate()`) during `ReimbursementService::grantReimbursement()`, allocating FIFO across overdue cash advances (`expected_liquidation_date ASC, id ASC`) and reducing each settled advance's `outstanding_balance` accordingly (and subtracting `penalty_payments` in `LiquidationController::revert()`).
  - **Gross vs. Net & Zero-Payout Offset:** `reimbursements.amount` remains the gross receipt total for BIR VAT, analytics, and CMS/PRS/TS spend tracking; `penalty_deduction_amount` and `net_payout_amount` are persisted separately on `reimbursements` and `payouts`, with `payouts.amount` storing the net payout (`max(0, gross - penalty_deduction_amount)`). Partial deductions carry remaining unpaid penalty forward; penalty deduction surfaces (`PenaltyDeductionSummaryCard.vue` in the submission form, grant modal, and reimbursement/payout details modals) show **Overdue left** = `max(0, unpaid_penalty_total − penalty_deduction_amount)` in preview and the live `remaining_penalty_after` on granted payloads (detail and list fetches via `PenaltyPaymentService::getUnpaidPenaltyTotalsByUser()`), displaying `PHP 0.00` when fully covered; `PHP 0.00` net payouts record `payout_method = 'Penalty Offset'` and still require employee signature acknowledgment. Every settlement writes `PENALTY_SETTLED_VIA_REIMBURSEMENT` alongside `CLAIM_GRANTED` audit logs.
- **Automatic Unsigned-Payout Strike & Self-Clearing Hold Workflow:**
  - **Automatic Strike Triggers:** `PenaltyStrikeService` synchronizes automatic strikes daily via `penalties:calculate` (`ComputeDailyPenalties`) and on-demand via `GET /api/penalties/me` (`syncUserStrikes()`) strictly for unsigned payouts past the 3-day grace period: (1) Cash Advances remaining `disbursed` with `acknowledged_at IS NULL` strictly `> 3 days` after disbursement date (`ca_unsigned_overdue`), and (2) granted Reimbursements (`status = 'granted'`) whose payout has `acknowledged_at IS NULL` strictly `> 3 days` after `payout.granted_at` (falling back to `payout.created_at`) (`rmb_unsigned_overdue`). Overdue liquidations do **not** generate compliance strikes and are governed solely by the daily `PHP 50.00` overdue monetary penalty. Manual admin strike issuance and Compliance Appeal Letters are disabled/removed.
  - **1+ Active Strike Hold (`penalized` vs. `clear`):** There is no strike cap (`3`-strike limit and `warning` tier removed). Any employee with `active_strikes_count >= 1` is immediately `penalized` (`PenaltyHoldException`, `403 Forbidden`, `code: 'PENALTY_HOLD_ACTIVE'`), blocking new Reimbursement and Cash Advance submissions (`ReimbursementService`, `CashAdvanceService`, and PRS/TS import paths) while permitting Cash Advance signing/acknowledgement, Reimbursement payout signing/acknowledgement, and Liquidation submissions so employees can clear their pending obligations without deadlock.
  - **Automatic Per-Item Strike Clearing:** Signing/acknowledging an overdue Cash Advance (`CashAdvanceService::acknowledgeAdvance()`) or Reimbursement payout (`ReimbursementService::acknowledgePayout()`) automatically transitions **only that item's** active strike to `status = 'reset'` inside the same database transaction (`PENALTY_STRIKE_AUTO_CLEARED`), and `syncUserStrikes()` reconciles any already-signed items. Once all active strikes are signed and `active_strikes_count` reaches `0`, the employee's standing automatically returns to `clear` and the submission hold is lifted without deleting `penalties` or `audit_logs`.
- **Admin Revert to Pending (Fallback Action):** Authorized Accounting admins (`serms.reimbursements.manage`, `serms.cash_advances.manage`, `serms.liquidations.manage`; excluding the request owner, which is blocked with `403 Forbidden`) may revert an eligible decided request back to `pending` via `POST /api/reimbursements/{id}/revert`, `POST /api/cash-advances/{id}/revert`, and `POST /api/liquidations/{id}/revert` (`throttle:serms-password`). The action requires a two-step confirmation (`DecisionConfirmationModal` `mode="revert"`) collecting a mandatory trimmed `reason` (`10–255` characters) and client-encrypted password re-verification (`PasswordVerificationService::verify()`).
  - **Eligible Source Statuses & `409` Guards:** Reimbursements allow `approved`, `revise`, and `rejected` (strictly blocking `granted` payouts and blocking `rejected` TS claims when a newer active claim exists for the same `ticket_id`); passwordless admin `status` mutations on `PATCH /api/reimbursements/{id}` are blocked with `403 Forbidden`. Cash Advances allow `approved`, `revise`, and `rejected` (strictly blocking `disbursed`, `signed`, `under-review`, `incomplete`, `overdue`, and `liquidated` advances). Liquidations allow `revise`, `rejected`, and `liquidated` (blocking `rejected` settlements if another active liquidation exists on the same `cash_advance_id`).
  - **Revision Counter, Balance Restoration & Sync:** Reverting from `revise` or `rejected` decrements `revision_count` by `1` (`max(0, revision_count - 1)`); reverting from `approved` or `liquidated` leaves `revision_count` unchanged. Reverting a `liquidated` settlement recomputes `restoredBalance = round(max(0, advance.amount + SUM(penalties.penalty_amount) - SUM(penalty_payments.amount) - otherSettledExpenses), 2)` without altering immutable `penalties` or `penalty_payments` rows, updates both `cash_advances.outstanding_balance` and `liquidations.outstanding_balance`, transitions the parent Cash Advance to `under-review`, and appends a `CashAdvanceStatusHistory` entry. All three reverts clear stale approval/rejection fields, reset attached `Receipt.status` rows to `pending`, write `CLAIM_REVERTED` / `CASH_ADVANCE_REVERTED` / `LIQUIDATION_REVERTED` audit logs (`after_state.comment = reason`), notify the employee with the revert reason, and dispatch `PRS`/`TS` status sync jobs inside `DB::afterCommit()`.
- **90-Day Duplicate Detection:** Receipts matching Vendor, Date, Total Amount, or Invoice Number within 90 days are flagged. Submitting an override requires a minimum 20-character justification and generates a dedicated audit log.
- **Reimbursement Payout Verification, Business-Day Confirmation & Dispute Workflow:** Automates proof verification, redacted proof delivery, business-day confirmation reminders, and segregated dispute resolution for **Bank Transfer** and **E-wallet** reimbursement payouts (all transfer fees are borne by the employee):
  - **Reusable Payout Accounts (`user_payout_accounts`) & Submission Snapshot:** Employees store reusable bank/e-wallet destinations (`channel_type` [`bank`, `ewallet`], `provider_name`, `account_name`, client-encrypted + Laravel `encrypted` cast `account_number_encrypted`, `account_last4`, `is_default`, soft-deletes) in `Users`. At reimbursement or cash advance submission, employees choose a preferred non-cash payout method via `PayoutMethodSelector.vue` (`Use Profile Default`, `Bank Transfer`, `E-wallet`, `Card`, `Visa`, or `Other`; `Cash` is rejected with `422` because every grant requires a reference). When choosing a manual destination (`Bank Transfer`/`E-wallet` without a saved profile account, or `Card`/`Visa`/`Other`), requestors must supply `payout_account_number` (plus optional `payout_provider`), which is client-encrypted in transit (`payout_account_encrypted_key`, `payout_account_iv`, `payout_account_ciphertext`) and stored in `payout_account_number_encrypted` (`$hidden` from `audit_logs` and employee responses). `PayoutPreferenceResolver` snapshots `use_profile_default`, `payout_method`, `payout_method_other`, `payout_account_id`, `payout_channel_type`, `payout_provider`, `payout_account_name`, `payout_account_last4`, and `payout_account_number_encrypted` onto `reimbursements` / `cash_advances`; API payloads expose `****last4` to employees and decrypted `payout_account_number` exclusively to authorized Finance (`serms.*.manage`) inside `GrantPayoutModal`.
  - **`PHP 0.00` Penalty Offset & Pre-Grant 3-Step Verification Gate:** `GrantPayoutModal.vue` enforces a 3-step workflow: (1) read-only requestor summary + `Granted by` (with decrypted `Send To Account #`), (2) proof upload & strict automated verification via `POST /api/reimbursements/{id}/payout/pre-grant-proof` for `Bank Transfer`/`E-wallet` reimbursements with `Net > PHP 0.00` (blocking advancement on soft flags/`failed_hard`, keeping reimbursement `approved` until granted) or `Reference Number` entry for `Card`/`Visa`/`Other` Reimbursements and Cash Advances alike, and (3) `Granter's Signature` + password re-verification to atomically grant, link `payout_proof_id` (`status = 'verifying'`), and dispatch `GenerateMaskedProofJob`. Cash Advances mirror this gate via `POST /api/cash-advances/{id}/payout/pre-grant-proof` (`payout_proofs.cash_advance_id`, strict pass required before `disburseAdvance()` links `cash_advance_disbursements.payout_proof_id`; no `Payout` row or masked-copy job). Cash Advance disputes mirror the §6.11 Funds Not Received flow on `payout_disputes.cash_advance_id` (nullable write-once `payout_id`, `cash_advances.status` gains `disputed`): employee screenshot + structured reason category, Finance side-by-side review with segregation of duties, Official PDF Gate before `resolved_redisbursed`, and re-disbursement updating the existing `cash_advance_disbursements` row instead of creating a `Payout`. `PHP 0.00` net payouts (full penalty offset or zero total) keep Step 2 Verify Proof but hide the proof file picker and reference input behind an OK-to-proceed banner (`zero-net-ok-banner`) with **Next: Sign & Grant** enabled, since no cash is handed over; the grant still records a `disbursed` Penalty Offset payout with no `payout_proof_id`/reference.
  - **Check #1 — Metadata & Tamper Gate (`ProofMetadataScanner`, Sync `<300ms`):** Runs synchronously on upload before storage or OCR dispatch. Accepts only JPEG, PNG, or PDF `<= 2MB` (MIME + magic bytes), computes SHA-256 `file_hash` (`409 Conflict` if already used on a verified disbursement proof), and inspects PDF Info/XMP/`/Sig`/`/ByteRange`/`%%EOF` counts or image EXIF/PNG `tEXt`/`iTXt`/XMP chunks against the editor blocklist (`Photoshop`, `Canva`, `ILovePDF`, `Smallpdf`, `Sejda`, `Foxit`, `Microsoft Word`, `LibreOffice`, `Figma`, `GIMP`) plus `ModDate > CreateDate + 60s` or unsigned multi-`%%EOF` revisions (`422` hard block). Missing EXIF alone is tagged `clean_no_exif` (accepted for disbursement and initial dispute screenshots); `dispute_official_pdf` uploads strictly require `application/pdf` AND `metadata_status = 'passed'`.
  - **Check #2 — Content Match (`PdfTextExtractor` + `ocr-pipeline` + `ProofContentMatcher`):** Native PDFs with an embedded text layer extract `amount`, `transfer_fee`, `transfer_date`, `reference_number`, `recipient_name`, and `account_last4` synchronously in PHP. Image/scanned PDFs persist the raw proof under `payout-proofs/raw/{payout_id}/`, set `payout.status = 'verifying'`, and dispatch `DispatchPayoutProofToAiService` to `ocr-pipeline` (`mode: 'payout_proof'`, within the `<= 1.5B` parameter cap) returning to `POST /api/serms/ai/payout-proof-callback` (`AuthenticateAiServiceApi`). Duplicate `reference_number` (`409 Conflict`), `amount` mismatch (`!= payout.amount` and `!= payout.amount - detected_fee` where `detected_fee <= PHP 50.00`), or invalid `transfer_date` (`< reimbursement.approved_at` or `> 1 day` in future) hard-block (`failed_hard`, no override). Recipient name is **not** checked (payers may use a different account/name, e.g. GCash, than the defined payout account holder; `recipient_name` is still extracted and stored for display) — only the recipient account number's last 4 digits must match the defined payout account: missing/mismatched `account_last4`, or OCR confidence `< 0.80` on non-amount fields, sets `needs_override`, allowing Finance to Re-upload or Override (`>= 20`-character justification, client-encrypted password re-verification via `PasswordVerificationService::verify()`, and `PAYOUT_PROOF_OVERRIDDEN` audit log).
  - **Masked Proof Isolation (`GenerateMaskedProofJob`):** Never modifies the raw proof in `payout-proofs/raw/{payout_id}/` (Finance/Admin-only short-lived signed URLs). Generates an employee-visible copy under `payout-proofs/masked/{payout_id}/` redacting company source account numbers/balances (or rendering a **SERMS Verified Disbursement Summary PDF** with reference number, Medium Date disbursement date, `PHP X,XXX.XX` net payout, and `****1234`), then atomically sets `payout.status = 'disbursed'`, `disbursed_at`, and `response_due_at`, writes `PAYOUT_DISBURSED`, and notifies the employee.
  - **3-Business-Day Clock, Reminders & `PenaltyStrikeService` Hold:** `BusinessDayCalculator` (`Shared`) counts Mon–Fri excluding `config/serms_holidays.php`. The Mon–Fri `08:00` PHT scheduler (`payouts:process-reminders`) sends `PAYOUT_CONFIRM_REMINDER_DAY1` (`day1_reminder_sent_at`), `PAYOUT_CONFIRM_REMINDER_DAY3` (`day3_reminder_sent_at`), and past `response_due_at` sets `payout.status = 'overdue'` and invokes `PenaltyStrikeService` (`rmb_unsigned_overdue`, blocking new Reimbursement/Cash Advance requests with `403 PENALTY_HOLD_ACTIVE` while keeping Confirm Receipt, Dispute, and Liquidation accessible). Employee 1-click **Confirm Receipt** (`POST /api/reimbursements/{id}/payout/confirm`) sets `status = 'confirmed'`, `confirmed_at`, and `acknowledged_at`, auto-clears `rmb_unsigned_overdue`, writes `PAYOUT_CONFIRMED`, and dispatches PRS/TS sync in `DB::afterCommit()`.
  - **Segregated Side-by-Side Dispute Resolution, Official PDF Gate & Admin Revert to Disbursed:** Reporting **Funds Not Received** (`POST /api/reimbursements/{id}/payout/dispute`, hidden for `PHP 0.00` Penalty Offset payouts) requires a structured `reason_category` (`not_credited` / `Not Credited`, `wrong_account` / `Wrong Account`, `wrong_amount` / `Wrong Amount`), a transaction-history screenshot or PDF (passing Check #1), optional `reason` details (`max:2000`), and—when `wrong_amount` is selected—a required `actual_amount_received` (`>= 0` and `< payout.amount`) so shortfall is computed automatically. It creates `payout_disputes` (`open`), transitions `payout.status = 'disputed'`, freezes `timer_paused_at` / `remaining_business_seconds`, and halts new escalation while preserving any pre-existing `overdue` strike until resolved (`overdue -> disputed` anti-bypass rule). Finance review enforces segregation of duties (`decided_by != payout.granted_by`, `403 Forbidden`, with Finance Manager L4+ or Super Admin fallback), displays Company raw proof vs. Employee screenshot + Official Statement PDF side by side alongside the reason category badge and reported shortfall (pre-filling `difference_amount`), and enforces an **Official PDF Gate** (`POST /api/payout-disputes/{id}/official-statement`, `application/pdf` + `metadata_status = 'passed'`, `awaiting_official_pdf` when requested) before any `resolved_redisbursed` ruling. All three resolutions (`resolved_redisbursed`, `resolved_fee_only`, `resolved_confirmed` / `resolved_tampered`) require client-encrypted password re-verification, `resolution_notes`, and `PAYOUT_DISPUTE_RESOLVED` audit logging. For payouts closed via dispute resolution (`confirmed` with latest dispute in `resolved_confirmed`, `resolved_fee_only`, or `resolved_tampered`), non-owner Finance/Admin (`throttle:serms-password`) can invoke **Revert to Disbursed** (`POST /api/reimbursements/{id}/payout/revert-to-disbursed`) with a `10–255` char reason and password re-verification to reset `status = 'disbursed'`, clear `confirmed_at` / `acknowledged_at`, start a fresh 3-business-day `response_due_at`, notify the employee, and log `PAYOUT_REVERTED_TO_DISBURSED` (unlocking Confirm Receipt or a new Funds Not Received dispute). Canonical payout statuses: `pending_proof`, `verifying`, `disbursed`, `confirmed`, `overdue`, `disputed`.

---

## 5. Software Architecture & System Topology (SAD)

SERMS follows a **Modular Monolith** architecture deployed within a containerized Docker network and integrated with cloud services.

```mermaid
graph TD
    subgraph Browser
        SPA[Vue 3 SPA\nVite / Tailwind CSS]
        Encrypt[Crypto Engine\nWeb Crypto API]
    end

    subgraph "shared-capstone-network (Docker)"
        AuthModule[capstone-auth-module\n:3001]
        PrsModule[PRS Service\nprs_api:8000]
        TsModule[TS Gateway / Ticket Service\nticketing-gateway:80 / ticket-service:8000]

        subgraph "SERMS Stack"
            Nginx[Nginx :8000]
            PHP[PHP-FPM :9000\nLaravel 13]
            Worker[Queue Worker\nphp artisan queue:work]
            MySQL[(MySQL :3306\nserms DB)]
            Redis[(Redis\nCache - Overridden)]
        end
    end

    subgraph "External Cloud & AI Services"
        Supabase[(Supabase Bucket\nS3-compatible Storage)]
        AiOcrService[ocr-pipeline AI Service\n1.5B LLM + Tesseract]
        MongoDb[(MongoDB - Overridden\nocr-pipeline store)]
        ExchangeRateApi[ExchangeRate-API Open Access\nopen.er-api.com/v6/latest/PHP]
    end

    SPA -->|Encrypts Payload| Encrypt
    Encrypt -->|REST API calls\nEncrypted Payload + Bearer JWT| Nginx
    SPA -->|Login redirect\nSSO flow| AuthModule
    Nginx -->|FastCGI| PHP
    PHP -->|Decrypts Payload| PHP
    PHP -->|Reads/Writes| MySQL
    PHP -->|Cache reads| Redis
    PHP -->|Dispatch jobs| MySQL
    PHP -->|File upload / URL generation| Supabase
    PHP -->|JWT token validation proxy| AuthModule
    PHP -->|Daily currencies:sync & >24h FX refresh| ExchangeRateApi
    Worker -->|Process Penalties & DB Queues| MySQL
    Worker -->|POST status update| PrsModule
    Worker -->|POST TS reimbursement status| TsModule
    PHP <-->|X-Internal-Secret / X-Internal-Token| TsModule
    Worker -->|1. Dispatch OCR Job\nPOST /api/ocr| AiOcrService
    AiOcrService -->|Persist raw AI docs| MongoDb
    AiOcrService -->|2. Async Webhook Callback\nPOST /api/serms/ai/ocr-callback| Nginx
```

---

## 6. System Design, Modules & Cryptography (SDD)

### 6.1 Module Roster (Canonical 10 Modules)

| Module | Route Prefix / Namespace | Key Controllers & Services | Key Jobs & Workers | Responsibility |
|---|---|---|---|---|
| **`CashAdvances`** | `/api/cash-advances`<br>`App\Modules\CashAdvances` | `CashAdvanceController`<br>`CashAdvanceService` | `CalculateOverdueCashAdvancesJob` | Lifecycle of cash advances: request, threshold verification, manager approval, revert to pending (`POST /{id}/revert` with reason & password), Grant Payout disbursement logging (`granted_by`, `payout_method`, `granter_signature`), unified `payout` hydration via `CashAdvanceEnrichmentService`, and employee acknowledgment. |
| **`Reimbursements`** | `/api/reimbursements`<br>`/api/payout-disputes`<br>`App\Modules\Reimbursements` | `ReimbursementController`<br>`ReceiptController`<br>`PayoutController`<br>`PayoutDisputeController`<br>`ExpenseCategoryController`<br>`PrsReimbursementRequestController`<br>`PrsWebhookController`<br>`OcrCallbackController`<br>`ReimbursementService`<br>`ReceiptService`<br>`ProofMetadataScanner`<br>`PdfTextExtractor`<br>`ProofContentMatcher`<br>`PayoutProofVerificationService`<br>`TsReimbursementImportService` | `UpdatePrsReimbursementStatusJob`<br>`UpdateTsReimbursementStatusJob`<br>`DispatchReceiptToAiService`<br>`DispatchPayoutProofToAiService`<br>`GenerateMaskedProofJob`<br>`payouts:process-reminders` | Reimbursement claim submission, multi-receipt uploading & OCR dispatch, 90-day duplicate checking, BIR VAT classification, system-locked multi-currency receipt FX snapshot persistence (`converted_php_amount`) and PHP-authoritative claim totals (`reimbursements.amount`), automated disbursement proof verification (Check #1 metadata tamper gate + Check #2 native PDF/OCR content match + masked copy isolation), 3-business-day confirmation reminders, segregated side-by-side payout dispute resolution, PRS/TS status sync, approval workflows, and admin revert to pending (`POST /{id}/revert`). |
| **`Expenses`** | `/api/expenses`<br>`App\Modules\Expenses` | `ExpenseController`<br>`ExpenseService` | — | Generic expense logging, line-item recording, receipt linkage, and expense category association. |
| **`Liquidations`** | `/api/liquidations`<br>`App\Modules\Liquidations` | `LiquidationController` | `CalculateDailyPenaltiesJob` | Cash advance liquidation reports, receipt item matching & scanning, PHP-normalized `total_expense_amount` aggregation from attached receipts' `converted_php_amount`, variance/shortfall computation, accounting audit verification, admin revert to pending (`POST /{id}/revert` with balance restoration), and daily penalty accruals. |
| **`Penalties`** | `/api/penalties`<br>`App\Modules\Penalties`<br>*(UI: `/penalties`, `/admin/penalties`)* | `PenaltyController`<br>`PenaltySettlementController`<br>`PenaltySettlementProofCallbackController`<br>`CompanyPaymentAccountController`<br>`PenaltyStrikeService`<br>`PenaltySettlementService`<br>`PenaltyProofContentMatcher`<br>`PenaltyStrike` (`PenaltyHoldException`)<br>`PenaltySettlement`<br>`CompanyPaymentAccount` | `penalties:calculate` (`ComputeDailyPenalties`)<br>`DispatchPenaltyProofToAiService` | Automatic unsigned-payout strike tracking (`ca_unsigned_overdue`, `rmb_unsigned_overdue`), per-item auto-clearing on payout acknowledgement, `1+` active strike submission hold enforcement (`403 PENALTY_HOLD_ACTIVE`), immediate Cash Advance hold on unpaid overdue monetary penalties (`403 MONETARY_PENALTY_HOLD_ACTIVE`), employee digital penalty settlement & proof upload (`Maya`, `GCash`, `Bank Transfer`), Admin-managed `company_payment_accounts`, automated metadata/OCR content matching, and Finance verification into append-only `penalty_payments`. |
| **`AuditLogs`** | `App\Modules\AuditLogs` | `AuditLogService` | — | Centralized append-only audit trail logging (`AuditLogService::log()`) and compliance export action tracking. |
| **`Notifications`** | `App\Modules\Notifications` | `NotificationDeliveryService` | — | Template-based in-app notification dispatching, failed attempt logging, and role-based hierarchy resolution. |
| **`Ai`** | `App\Modules\Ai` | `AiServiceOcrEngine`<br>`TesseractOcrEngine` | — | OCR contract bindings (`OcrEngineInterface`, `AsyncOcrEngineInterface`), external OCR service communication, payload signing, and webhook validation. |
| **`Users`** | `/api/profile`, `/api/payout-accounts`, `/api/admin/employees`<br>`App\Modules\Users`<br>*(UI: `/profile`, `/admin/employees`)* | `ProfileController`<br>`UserPayoutAccountController`<br>`AdminEmployeeController`<br>`ProfileService`<br>`User` Model & Providers | — | User identity mapping, profile management (personal/contact details Dual-Sync with `capstone-auth-module`), encrypted reusable bank/e-wallet `user_payout_accounts` management (`****1234` masked API responses), Supabase avatar and hybrid signature storage, client-encrypted password updates, user-scoped audit activity logs, and Admin Employee Overview endpoints. |
| **`Shared`** | `/api/crypto`<br>`/api/auth`<br>`/api/internal`<br>`/api/cms`<br>`App\Modules\Shared` | `CryptoController`<br>`AuthController`<br>`InternalCmsController`<br>`InternalTsController`<br>`CmsController`<br>`PayloadDecryptionService`<br>`PasswordVerificationService`<br>`BusinessDayCalculator`<br>`EmployeeOverviewService`<br>`CmsClientService`<br>`CmsContractExpenseService`<br>`CmsVendorVerificationService`<br>`CmsRecurringExpenseService` | `currencies:sync` (Daily Scheduler) | Cryptographic public key distribution (`GET /api/crypto/key`), client payload pre-encryption decryption middleware (`DecryptPayloadMiddleware`), external auth SSO proxying (`/api/auth/me`), password re-verification, holiday-aware `BusinessDayCalculator`, internal service-to-service endpoints (`X-Internal-Secret`), CMS integration proxies, cross-module SQL employee financial aggregation, and centralized multi-currency FX rate caching (`currency_rates`) & PHP conversion. |

### 6.2 Client-Side Pre-Encryption Architecture
To prevent shoulder theft, network snooping, and plaintext leakage of sensitive PII/financial mutations:
1. **Key Fetching:** Frontend fetches the RSA-OAEP public key from `GET /api/crypto/key`.
2. **Hybrid Encryption:** Client generates an ephemeral AES-256-GCM symmetric key, encrypts form inputs, and wraps the AES key with the RSA public key (`encrypted_payload` + `encrypted_key` + `iv`).
3. **Server-Side Decryption Middleware:** `DecryptPayloadMiddleware` intercepts incoming requests, decrypts payload fields transparently before reaching Form Requests, and binds plaintext data to `$request`.

### 6.3 Asynchronous OCR Pipeline Flow
```mermaid
sequenceDiagram
    participant Frontend
    participant Laravel API
    participant Supabase Bucket
    participant DB Queue
    participant Queue Worker
    participant ocr-pipeline (AI Service)

    Frontend->>Supabase Bucket: Upload file directly (SHA-256 hash computed client-side)
    Frontend->>Laravel API: POST /api/reimbursements/receipts (file_path, file_hash, file_type)
    Laravel API->>Laravel API: Validate file_hash uniqueness (90-day duplicate check)
    Laravel API->>DB Queue: dispatch(DispatchReceiptToAiService::class, $receipt)
    Laravel API->>Frontend: 201 Created {receipt: {status: "processing"}}
    Queue Worker->>ocr-pipeline (AI Service): POST /api/ocr (file_url, callback_url)
    Queue Worker->>DB Queue: Mark receipt as "processing"
    ocr-pipeline (AI Service)-->>Laravel API: Async POST /api/serms/ai/ocr-callback {ocr_data}
    Laravel API->>Laravel API: Verify AI Service API Key & signature
    Laravel API->>MySQL: Update receipt {ocr fields, status: "pending", ocr_flagged: score < 0.80}
```

#### Smart Multi-Receipt Split Contract
- **Callback & Child Persistence:** For multi-file batches containing multiple receipts, `ocr-pipeline` sends Group 0 (`segment_indices`) as the primary callback payload and Groups `1..G-1` in `split_receipts`. SERMS `OcrCallbackController` creates child `Receipt` rows (inheriting `uploaded_by` and `is_draft`, logging `RECEIPT_CREATED` + OCR outcomes in `AuditLogService`), checks duplicates per sliced `file_hash`, caches the parent-to-child mapping (`receipt_split_children:{id}`), and returns `split_receipt_ids` in the callback response.
- **Polling & Frontend Card Expansion:** `GET /api/serms/reimbursements/receipts/{id}` and `GET /api/serms/liquidations/receipts/{id}` attach `segment_indices` and `split_receipts`. Both `useReceiptUploads.js` (Reimbursements / My Expense) and `FileUpload.vue` (Liquidations) check `split_receipts` before early-returning on `rejected`/`failed`, partition local images/previews by `segment_indices` (falling back sequentially by `file_path` / `file_url` length), expand cards in-place, and evaluate rejections/duplicates per split card independently.

### 6.4 Request Audit Trail & Lifecycle Hydration Architecture
To ensure financial compliance, auditability, and transparent lifecycle tracking across Reimbursements, Cash Advances, and Liquidations:
1. **Zero-Overhead Batch Hydration:** Endpoints (`GET /api/reimbursements`, `GET /api/reimbursements/{id}`, `GET /api/cash-advances`, `GET /api/cash-advances/{id}`, `GET /api/liquidations`, `GET /api/liquidations/{id}`) batch-enrich models with an `audit_trail` array via `AuditLogService` (`enrichReimbursements`, `enrichCashAdvances`, `enrichLiquidations`), avoiding additional HTTP round-trips upon opening modals.
2. **Dual-Source Chronological Synthesis:** Merges canonical immutable records from `audit_logs` with baseline lifecycle event timestamps and workflow action tables (`approvalActions`, `disbursements`, `penalties`), guaranteeing an unbroken chronological timeline for both legacy records and new submissions. `CASH_ADVANCE_DISBURSED` logs `payout_method`, `payout_method_other`, `granted_by`, `channel`, and `reference` inside the atomic disbursement transaction.
3. **Role-Scoped Privacy Masking:** Client IP addresses (`ip_address`) recorded in `audit_logs` are exposed strictly to authorized Administrators (e.g. accounting department with `serms.reimbursements.manage`). Standard employee accounts receive `ip_address: null` at the service layer prior to JSON transmission.
4. **Field-Level Diff Sanitization:** Attribute diffs (`before_state` vs `after_state`) are cleaned using `computeSanitizedDiff()`, excluding internal metadata (`id`, `created_at`, `updated_at`, `password`, `token`) and formatting monetary values into standard currency strings.
5. **Universal View Modal Integration:** The reusable `<BaseAuditTrail />` component (`apps/web/src/components/base/BaseAuditTrail.vue`) is integrated across all 5 request and settlement modals (`ReimbursementDetailsModal.vue`, `PayoutDetailsModal.vue`, `CashAdvanceDetailsModal.vue`, `LiquidationReviewModal.vue`, `LiquidationSettlementForm.vue`). It renders a single unified card formatted as a clean, corporate table (`Time`, `User`, `Action`) with sort toggles (Latest / Oldest First), collapsible headers with badge counts, actor role indicators, Medium Date Format timestamps (`MMM D, YYYY · h:mm A`), inline comments, field change diffs, and a 4-event display cap with expand/collapse.
6. **Multi-Format Export Engine:** Integrated client-side export utility (`apps/web/src/utils/auditTrailExport.js`) supporting instant downloads of the complete audit log in `XLSX` (Excel XML Spreadsheet), `CSV` (RFC-4180 with UTF-8 BOM), `PDF` (pure PDF 1.4 corporate report), and `JSON` directly from the `<BaseAuditTrail />` header.
7. **Penalty Compliance Audit Actions (`AuditLogService::ACTION_META`):** All compliance strike mutations execute inside `DB::transaction()` and log `PENALTY_STRIKE_ISSUED` and `PENALTY_STRIKE_AUTO_CLEARED` (alongside `OVERDUE_PENALTY` and `OVERDUE_PENALTY_REVERTED` for daily monetary accruals; legacy `PENALTY_APPEAL_*`, `PENALTY_STRIKE_WAIVED`, and `PENALTY_CYCLE_RESET` labels remain mapped for historical audit logs). Admin fallback reverts log `CLAIM_REVERTED`, `CASH_ADVANCE_REVERTED`, and `LIQUIDATION_REVERTED` with `after_state.comment` storing the mandatory revert reason.
8. **Audit Log Pages (`/admin/audit` full access · `/my-audit-log` self-scoped):** Administrators and Finance/Accounting audiences (Accounting-department `is_admin` users, or holders of any `serms.*.manage` permission via the auth-module Redis cache) can inspect the entire immutable `audit_logs` history grouped by request owner at `/admin/audit`. All other authenticated employees reach the same `AuditView` design at `/my-audit-log`, hard-scoped server-side to rows where they are the record owner OR the actor (`employee_id` is ignored for them, `GET /api/audit-logs/employees` returns only themselves, and IP addresses are masked to `null`). `GET /api/audit-logs` resolves owners in SQL via a `UNION ALL` subquery over `reimbursements` / `cash_advances` / `liquidations` (`entity_type` + `entity_id` → `user_id`) and supports `employee_id` (full-access viewers only), `entity_type`, `action_type`, `from`/`to`, and `search` filters with server-side pagination; `GET /api/audit-logs/employees` supplies the employee picker plus the distinct action-type list. Rows are formatted by `AuditLogService::formatLogEntry()` (IP visible only to full-access viewers) and the row-click detail reuses `<BaseAuditTrail />`. `GET /api/audit-logs/export` streams a CSV of the filtered (and, for employees, self-scoped) view and writes a `REPORT_EXPORTED` audit row (`entity_type = 'audit_log'`) capturing the filters used.

### 6.5 CMS ↔ SERMS Bi-Directional Integration Architecture
To connect SERMS expenses, vendor compliance, and recurring vendor spend with the Contract Management System (CMS):
1. **Service-to-Service Auth (`auth.internal`):** `AuthenticateInternalService` verifies `X-Internal-Secret` using constant-time `hash_equals()` on all `/api/internal/*` routes, returning `401 Unauthorized` when missing, empty, or invalid.
2. **Inbound CMS Analytics & Vendor History Endpoints:**
   - `GET /api/internal/expenses/by-contract` aggregates `approved` + `granted` reimbursements grouped by `contract_id` with SQL-aggregated `travel`, `spare_parts`, `field_service`, and `other` breakdowns.
   - `GET /api/internal/reimbursements/by-vendor` matches normalized vendor TIN digits first, falls back to case-insensitive `vendor_name`, returns `422` when both are empty, and returns Title Case statuses ordered newest-first.
3. **Outbound CMS Client (`CmsClientService`) & Proxies (`CmsController`):**
   - `GET /api/cms/contracts/active` proxies `GET {CMS_CONTRACT_URL}/active` with graceful offline fallback so `<CmsContractSelect>` lets employees link optional `contract_id` + `client_name` on Reimbursements and Cash Advances.
   - `OcrCallbackService::handle()` and `ReceiptService` invoke `CmsVendorVerificationService::verifyAndTagReceipt()` against `GET {CMS_VENDOR_URL}/internal/vendors/lookup`, tagging `[Accredited Vendor]` (with default expense category pre-fill), `[Unverified Vendor — Secondary Accounting Audit Required]`, or failing safely (`[CMS Lookup Unavailable — Manual Verification Required]`) when CMS is offline. `Reimbursement` claims dynamically compute `fast_track_eligible`, `vendor_audit_required`, and `unverified_vendors`, prioritizing clean accredited claims in the approval queue and requiring explicit `secondary_audit_confirmed` (+ optional `secondary_audit_note`, persisted in `secondary_audit_*` columns and `CLAIM_APPROVED` audit logs) before unverified/flagged claims can be approved.
   - Accounting-scoped `POST /api/cms/vendors/suggest` (`201`/`200`/`409` handling) and `GET /api/cms/recurring-expenses` + `POST /api/cms/contract-requests` (`CmsRecurringExpenseService` detecting `>= 3` claims per vendor in 12 months and persisting `cms_contract_requests` + audit logs).

### 6.6 TS ↔ SERMS Bi-Directional Integration Architecture
To integrate field service ticket reimbursements and reimbursement status synchronization between the Ticketing System (TS) and SERMS (see full handoff spec in [TS_INTEGRATION_HANDOFF.md](TS_INTEGRATION_HANDOFF.md)):
1. **Service-to-Service Auth (`auth.internal` & Dual Headers):**
   - Inbound TS -> SERMS routes (`/api/internal/ts/*`) enforce `AuthenticateInternalService` (`X-Internal-Secret` validated via `hash_equals()`, checking `config('services.ts.internal_secret')` first then `config('services.cms.internal_secret')`, with `TS_INTERNAL_SECRET` / `INTERNAL_SERVICE_SECRET` env fallbacks; returning `401 Unauthorized` on missing or invalid headers). `EnsureIdempotency` also safely hashes `UploadedFile` metadata and scopes unauthenticated (`user_id = null`) idempotency keys for multipart S2S calls.
   - Outbound SERMS -> TS status webhook requests (`UpdateTsReimbursementStatusJob`) transmit **both** `X-Internal-Token` and `X-Internal-Secret` populated from `config('services.ts.internal_secret')` (`TS_INTERNAL_SECRET ?: INTERNAL_SERVICE_SECRET`), matching TS `ticket-service` (`VerifyInternalToken`) and `capstone-azure-infra/infra/modules/ticketing.bicep` (which provisions both `INTERNAL_TOKEN` and `INTERNAL_SERVICE_SECRET`).
2. **Inbound Ticket Reimbursement Submission (`POST /api/internal/ts/reimbursements`):**
   - Initiated exclusively by the TS backend on behalf of the ticket's assigned or delegated engineer when the TS ticket status is strictly **`Resolved`** (enforced on TS). Accepts `multipart/form-data` containing `ticket_id`, `ticket_number`, `employee_email` (or `employee[email]`), `employee_name` (or `employee[name]`), optional `employee_id`/`department`, `amount`, `expense_category` (ID or name) / `expense_category_id`, `description` (or `purpose`, max `255` chars), `expense_date` (or `date`), and `receipts[]` (or `attachments[]`: 1+ JPEG/JPG/PNG/PDF files, max 2MB each).
   - Reuses `ReceiptService` (`storeAndValidateUploadedFiles()`, `cleanupStoredFiles()`, `dispatchOcrJob()`) for Supabase S3 storage, SHA-256 `file_hash`, 90-day duplicate check, and asynchronous `DispatchReceiptToAiService` OCR queue dispatch (with Supabase cleanup if validation or transaction fails).
   - Persists `Receipt` (`is_draft: false`, `status: 'processing'`) and `Reimbursement` in `pending` status (`source_system: 'ts'`, `source_submission_id: (string) $ticketId`, `ticket_id`, `ticket_number`, `is_request: true`, computed `reference_no: 'RMB-YYYY-00000'`), dispatches user/admin notifications, and logs `TS_REIMBURSEMENT_RECEIVED` via `AuditLogService::log()` inside the same `DB::transaction()`.
   - **Cardinality & Idempotency Rule:** Enforces **1 active reimbursement per `ticket_id`**. Retries while a non-rejected reimbursement exists for `ticket_id` return `200 OK` with `{ reimbursement_id, reference_no, status, message, data }`. Migration `2026_11_21_000001_add_ticket_fields_to_reimbursements_table.php` replaced the prior unique constraint on `(source_system, source_submission_id)` with non-unique `reimbursements_source_submission_idx` so a new claim can be created when the prior claim reached terminal `rejected`.
3. **Inbound Ticket Reimbursement Status Pull (`GET /api/internal/ts/reimbursements/by-ticket/{ticketId}`):**
   - Protected by `auth.internal`. Returns latest reimbursement state (`reimbursement_id`, `reference_no`, `status`, `message`, `ticket_id`, `ticket_number`, `amount`, `rejection_comment`, `approved_at`, `updated_at`, `history`) or `404 Not Found` if none exists.
4. **SERMS Render-Only UI & Manual-Linking Lockdown:**
   - TS-submitted reimbursements render inside the **Reimbursement Requests** table (`ReimbursementsTable.vue`), detail modal (`ReimbursementDetailsModal.vue`), and search/filter composable (`useReimbursementFilters.js`) with `From TS` and `Ticket <ticket_number>` badges, following SERMS's standard approval, `revise`, `rejected`, and `granted` workflows (preserving `ticket_id` and `ticket_number` read-only on `revise` edits).
   - SERMS does not expose a `Tickets (TS)` browsing/creation tab, a manual ticket selector in `ReimbursementFormView.vue`/`MetaAndAttachments.vue`, or a `GET /api/ts/tickets` proxy; user-facing `POST /api/reimbursements` and `PATCH /api/reimbursements/{id}` reject `ticket_id` and `ticket_number` (`prohibited`, `422 Unprocessable Entity`).
5. **Optional Outbound Webhook Sync & PRS Guard Fix:**
   - `UpdateTsReimbursementStatusJob` (dispatched on `approve`, `revise`, `reject`, and `grant` when `$reimbursement->source_system === 'ts' || !empty($reimbursement->ticket_id)`) POSTs `{ ticket_id, ticket_number, reimbursement_id, reference_no, status, message, rejection_comment, updated_at }` to `TS_REIMBURSEMENT_STATUS_URL` with `X-Internal-Token` and `X-Internal-Secret` (skipping cleanly if unconfigured).
   - Fixed `ReimbursementService::approveReimbursement()` and `grantReimbursement()` so `UpdatePrsReimbursementStatusJob` is strictly guarded by `$reimbursement->source_system === 'prs'`, preventing TS or manual claims from firing PRS webhooks.
6. **Environment Configuration (`config/services.php` `services.ts`, `.env.example`, `docker-compose.yml`):**
   - `TS_REIMBURSEMENT_STATUS_URL`, `TS_INTERNAL_SECRET`, `TS_SERVICE_TIMEOUT` (default `10`), and `INTERNAL_SERVICE_SECRET` (local test defaults must be rotated to strong 32+ byte secrets in production).

### 6.7 Multi-Currency Receipt FX Conversion & Rate Synchronization
To support receipts denominated in foreign currencies while enforcing `PHP` financial normalization across claims, liquidations, audits, and payouts:

1. **`currency_rates` Table Schema:**

   | Column | Type / Constraints | Description |
   |---|---|---|
   | `id` | `bigint unsigned` PK | Auto-increment primary key |
   | `currency_code` | `char(3)` `unique` | Uppercase ISO 4217 3-letter currency code (e.g., `PHP`, `USD`, `SGD`, `JPY`) |
   | `rate_to_php` | `decimal(16, 6)` | Conversion multiplier to Philippine Peso (`1 {currency_code} = rate_to_php PHP`; `PHP` fixed at `1.000000`) |
   | `effective_date` | `date` | Calendar date the exchange rate applies to |
   | `source` | `string` (default `'open.er-api.com'`) | Provider/seed origin identifier (`open.er-api.com`, `baseline-seed`, `system`) |
   | `fetched_at` | `timestamp` `nullable` | Timestamp of last provider refresh; governs 24-hour cache freshness |
   | `created_at` / `updated_at` | `timestamps` | Standard Eloquent timestamps |

2. **`receipts` FX Snapshot Columns (System-Locked Conversion):**
   - Original extracted/verified receipt fields (`currency` `char(3)` defaulting to `PHP`, and `total_amount` `decimal(15, 2)`) are preserved unmodified on `receipts`.
   - Every receipt creation, manual edit, resubmission, OCR callback (`OcrCallbackService`), reimbursement inline update, and liquidation receipt sync writes a system-locked FX snapshot alongside the original fields:

     | Column | Type / Constraints | Description |
     |---|---|---|
     | `exchange_rate` | `decimal(16, 6)` (default `1.000000`) | System-resolved `rate_to_php` locked at receipt save/update time |
     | `converted_php_amount` | `decimal(15, 2)` `nullable` | Authoritative converted amount in `PHP` (`round(total_amount * exchange_rate, 2)`) |
     | `exchange_rate_date` | `date` `nullable` | Effective date of the locked exchange rate |
     | `exchange_rate_source` | `string` `nullable` | Source identifier of the locked exchange rate |

   - Employees cannot supply, edit, or override `exchange_rate` or `converted_php_amount`; updating a receipt's `currency` or `total_amount` automatically re-resolves and system-locks the FX snapshot on the server.
   - Frontend receipt forms, cards, and detail modals display a read-only PHP conversion breakdown (`≈ ... PHP (1 {CODE} = ...)`) for foreign-currency receipts.

3. **Scheduled Synchronization, On-Demand Refresh & Fallback Rules:**
   - **Daily Scheduler (`currencies:sync`):** Registered in `apps/api/routes/console.php` via `Schedule::command('currencies:sync')->daily()`. Fetches ExchangeRate-API Open Access (`https://open.er-api.com/v6/latest/PHP`) inside an explicit `try-catch` boundary (logging and failing explicitly without silent swallowing). Since the provider returns `1 PHP = X foreign`, positive rates are inverted (`round(1 / foreign_per_php, 6)`) and upserted into `currency_rates` while pinning `PHP` to `1.000000`.
   - **On-Demand >24h Refresh & Graceful Cached Fallback:** When resolving a non-`PHP` currency whose `currency_rates` row is missing or stale (`fetched_at` is `null` or `> 24` hours old), SERMS triggers an on-demand provider sync. If the external API is unreachable or returns an error, SERMS logs a warning and **gracefully falls back to the latest cached rate** in `currency_rates` so valid expense workflows remain operational offline.
   - **422 Rejection Rule:** HTTP `422 Unprocessable Entity` is raised **only** when a submitted currency code is unrecognized (present neither in the refreshed provider response nor in the `currency_rates` cache).

4. **Authoritative PHP Totals on Reimbursements & Liquidations:**
   - **Reimbursements (`reimbursements.amount`):** Computed server-side as the rounded `PHP` sum of all attached receipts' `converted_php_amount` (using `total_amount` when `PHP` and preserving legacy fallback only when attached receipts are `PHP` with null/zero amounts). Reimbursement summary views remain fixed in `PHP`.
   - **Liquidations (`liquidations.total_expense_amount`):** Computed server-side as the rounded `PHP` sum of attached liquidation receipts' `converted_php_amount` **before** enforcing `total_expense_amount >= principal outstanding` (`outstanding_balance − unpaid penalty`, `422` guard) and persisting the liquidation record. Liquidation expense summaries and settlement totals remain normalized in `PHP`.

### 6.8 PRS ↔ SERMS Bi-Directional Integration Architecture
To integrate field/sales activity reimbursements and planned activity cash advances between the Productivity Report System (PRS) and SERMS (see full handoff spec in [PRS_INTEGRATION_HANDOFF.md](PRS_INTEGRATION_HANDOFF.md)):
1. **Service-to-Service Auth (`auth.internal` & Webhook Signatures):**
   - Inbound PRS -> SERMS routes (`/api/internal/prs/*`) enforce `AuthenticateInternalService` (`X-Internal-Secret` or `Authorization: Bearer <secret>` fallback validated via `hash_equals()`, checking `config('services.prs.internal_secret')` first with `PRS_INTERNAL_SECRET` and `INTERNAL_SERVICE_SECRET` env fallbacks; returning `401 Unauthorized` on missing or invalid headers).
   - Outbound SERMS -> PRS webhook jobs (`UpdatePrsReimbursementStatusJob`, `UpdatePrsCashAdvanceStatusJob`) transmit `X-Internal-Secret`, `X-Internal-Token`, and HMAC-SHA256 `X-SERMS-Signature` (signed with `config('services.prs.webhook_secret')`).
2. **Schema & Models (`2026_11_24_000001_add_prs_integration_fields_to_reimbursements_and_cash_advances.php`):**
   - `reimbursements`: adds nullable indexed `prs_activity_id` (`unsignedBigInteger`), exposed in `Reimbursement::$fillable` and `$casts`.
   - `cash_advances`: adds nullable indexed `source_system` (`string(32)`) and `itinerary_id` (`unsignedBigInteger`), exposed in `CashAdvance::$fillable` and `$casts` with appended `reference_no` (`CA-YYYY-00000`).
3. **Flow 1 — Activity Reimbursement (`POST /api/internal/prs/reimbursements`, `GET /api/internal/prs/reimbursements/by-activity/{activityId}`):**
   - `PrsActivityReimbursementService::importFromRequest()` accepts `activity_id` (or `activity_submission_id`), `1..6` `receipts[]`/`files[]`/`attachments[]` (`jpeg,jpg,png,webp,gif,bmp,pdf`), employee details, and optional `amount` (default `0.00`), enforcing 1 active non-rejected reimbursement per `prs_activity_id` (`200 OK` idempotent return vs `201 Created`, allowing fresh submission after terminal `rejected`) and logging `PRS_REIMBURSEMENT_RECEIVED` via `AuditLogService::log()` inside `DB::transaction()`.
   - **Image Normalization & OCR Amount Auto-Update:** `ReceiptService::normalizeUploadedImageFile()` converts non-JPEG/PNG raster images (`WEBP`, `GIF`, `BMP`, `JFIF`) via PHP GD into PNG/JPEG (`<= 2 MB`) prior to Supabase S3 storage. Upon OCR completion, `OcrCallbackService` attaches any `split_receipts` via `syncWithoutDetaching()`, recalculates authoritative PHP `reimbursements.amount` via `CurrencyConversionService::resolveAuthoritativePhpTotal()` (plus `expense_category_id` if null), and dispatches `UpdatePrsReimbursementStatusJob` (also dispatched by `ReimbursementService` on `approve`, `reject`, and `grant` when `source_system === 'prs' || !empty($reimbursement->prs_activity_id)`).
4. **Flow 2 — Planned Activity Cash Advance (`POST /api/internal/prs/cash-advances`, `GET`/`DELETE /api/internal/prs/cash-advances/by-itinerary/{itineraryId}`):**
   - `PrsCashAdvanceService::createOrGetForItinerary()` enforces 1 active non-rejected `CashAdvance` per `itinerary_id` (`source_system = 'prs'`, `status = 'pending'`) and logs `PRS_CASH_ADVANCE_CREATED`.
   - **Proceed Gating & Pre-Disbursement Removal:** `formatGatingPayload()` computes `is_done` (`in_array($status, ['disbursed', 'signed', 'liquidated'], true)`), `can_proceed` (`is_done`), and `can_remove` (`!is_done`). `removeByItineraryId()` allows cancellation before disbursement (logging `PRS_CASH_ADVANCE_REMOVED` and deleting related records) while returning `422 Unprocessable Entity` once `disbursed`, `signed`, or `liquidated`.
   - `UpdatePrsCashAdvanceStatusJob` pushes `{ cash_advance_id, external_reference, reference_no, itinerary_id, status, amount, is_done, can_proceed, can_remove, rejection_comment, updated_at }` on `CashAdvanceService` transitions (`approveAdvance`, `rejectAdvance`, `disburseAdvance`, `acknowledgeAdvance`, `updateAdvance`) and `LiquidationController::audit()`.
5. **Frontend Badges & Search (`apps/web`):**
   - Displays `From PRS` and `Activity #<prs_activity_id>` / `Planned Activity #<itinerary_id>` badges across `ReimbursementsTable.vue`, `ReimbursementDetailsModal.vue`, `CashAdvanceTable.vue`, and `CashAdvanceDetailsModal.vue`, with search support in `useReimbursementFilters.js` and `CashAdvancesView.vue`.
6. **Environment Configuration (`config/services.php` `services.prs`, `.env.example`, Azure Container Apps):**
   - `PRS_API_URL`, `PRS_PORTAL_URL`, `PRS_INTERNAL_SECRET`, `PRS_WEBHOOK_SECRET`, `PRS_REIMBURSEMENT_STATUS_API_URL`, `PRS_CASH_ADVANCE_STATUS_API_URL`, `PRS_REIMBURSEMENT_API_KEY`, `PRS_REIMBURSEMENT_STATUS_API_KEY`, `PRS_REIMBURSEMENT_STATUS_API_TIMEOUT` (default `10`), and `INTERNAL_SERVICE_SECRET` (rotate to 32+ byte secret in production).

### 6.9 Automatic Unsigned-Payout Strike & Self-Clearing Hold Architecture
To enforce timely Cash Advance and Reimbursement payout acknowledgements without manual appeal workflows or breaking immutable financial ledgers:
1. **Database Tables & Immutability (`2026_11_25_000001_create_penalty_strikes_and_appeals_tables.php`, `2026_12_04_000001_restrict_penalty_strike_trigger_types.php`, `2026_12_08_000001_remove_penalty_appeals_and_liquidation_strike_trigger.php`):**
   - `penalty_strikes`: Tracks compliance strikes (`user_id`, `cycle_number`, `source_module` [`cash_advance`|`reimbursement`], `source_id`, `source_reference`, `trigger_type` [`ca_unsigned_overdue`|`rmb_unsigned_overdue`], `reason`, `status` [`active`|`waived`|`reset`], `issued_by_id`, `issued_by_name`, `resolved_by_id`, `resolved_at`, `resolution_note`) with unique composite index `penalty_strikes_unique_incident` on `(user_id, cycle_number, source_module, source_id, trigger_type)`, index `penalty_strikes_user_status_idx` on `(user_id, status)`, and a database `CHECK` constraint (PostgreSQL/MySQL) + `PenaltyStrike::saving` model guard restricting `trigger_type` strictly to unsigned payout triggers (`ca_unsigned_overdue`, `rmb_unsigned_overdue`).
   - Migration `2026_12_08_000001_remove_penalty_appeals_and_liquidation_strike_trigger.php` drops `penalty_strikes.appeal_id` and drops the `penalty_appeals` table, transitioning any legacy active `liquidation_overdue` strikes to `reset`.
   - `PenaltyStrike` throws an exception in `static::deleting(...)` to forbid hard deletes; existing `penalties` (`PenaltyRecord`) and `audit_logs` tables remain strictly untouched and append-only. Migration `2026_12_07_000001_add_entity_lookup_index_to_audit_logs_table.php` adds composite index `audit_logs_entity_action_idx` on `audit_logs(entity_type, entity_id, action_type)` to avoid full-table scans during penalty and lifecycle audit trail queries.
2. **Automatic Triggers, Per-Item Auto-Clearing & Submission Hold Guard:**
   - `PenaltyStrikeService::syncUserStrikes()` (called on `GET /api/penalties/me` and daily via `penalties:calculate` -> `ComputeDailyPenalties`) issues one-time automatic strikes per incident for `ca_unsigned_overdue` (Cash Advance `status = 'disbursed'`, `acknowledged_at IS NULL`, disbursement date strictly `> 3 days` old) and `rmb_unsigned_overdue` (Reimbursement `status = 'granted'` with `payout.acknowledged_at IS NULL` and `payout.granted_at ?? payout.created_at` strictly `> 3 days` old, uniformly across manual, PRS, and TS claims), and also auto-clears any `active` strike whose underlying Cash Advance or Reimbursement payout already has `acknowledged_at IS NOT NULL`.
   - Signing a Cash Advance (`CashAdvanceService::acknowledgeAdvance()`) or Reimbursement payout (`ReimbursementService::acknowledgePayout()`) calls `PenaltyStrikeService::autoResolveStrikeForSource()` inside the same `DB::transaction()`, transitioning **only that signed item's** active strike to `status = 'reset'`, logging `PENALTY_STRIKE_AUTO_CLEARED`, and notifying the employee (and lifting the hold automatically once `active_strikes_count` reaches `0`).
   - `PenaltyStrikeService::assertUserNotPenalized($userId)` (and email-keyed wrapper `assertEmailNotPenalized($email)`) throws `PenaltyHoldException` (`403 Forbidden`, `{ message, code: 'PENALTY_HOLD_ACTIVE', active_strikes_count }`) whenever `active_strikes_count >= 1` across all Cash Advance and Reimbursement creation paths—direct SERMS (`ReimbursementService::storeReimbursement()`, `CashAdvanceService::createAdvance()`), PRS (`PrsCashAdvanceService::createOrGetForItinerary()`, `PrsActivityReimbursementService::importFromRequest()`, `PrsReimbursementImportService::import()`), and TS (`TsReimbursementImportService::importFromRequest()`), rendered as `403` by `InternalPrsController` and `InternalTsController`—never blocking Cash Advance signing/acknowledgement, Reimbursement payout signing/acknowledgement, or Liquidation submission.
3. **API Endpoints (`/api/penalties`, middleware `['api', 'auth.external', 'throttle:serms-api']`):**
   - **Employee:** `GET /api/penalties/me` (returns `active_strikes_count`, `standing` [`clear`|`penalized`], `is_penalized`, `current_cycle`, `active_strikes`, `history_strikes`, and read-only `overdue_monetary_penalties`). Appeal submission routes are removed.
   - **Admin (`$user->hasAdminPrivileges()`, `403` otherwise):** `GET /api/penalties/admin/overview` (SQL-aggregated KPIs `penalized_count`, `active_strikes_total`, `auto_cleared_count` and searchable/filterable standings supporting `standing=all|penalized|clear`, sorted `active_strikes_count DESC, name ASC`, including employees with strikes or overdue `penalties` records via `cash_advances`, returning `total_strikes_count`, `overdue_monetary_total`, and `overdue_monetary_count` with `search` `max:100` and escaped SQL `LIKE` wildcards), `GET /api/penalties/admin/strikes`, and `GET /api/penalties/admin/users/{userId}` (`404` if missing; returns per-employee profile, standing, totals, active/historical strikes, overdue monetary PHP charges, and deduplicated chronological `audit_trail` assembled via `AuditLogService::buildUserPenaltyTrail()` including `PENALTY_STRIKE_AUTO_CLEARED`, `OVERDUE_PENALTY`, and `OVERDUE_PENALTY_REVERTED`). Appeal review, waive-strike, and manual reset-strikes routes are removed.
4. **Frontend Integration (`apps/web`):**
   - Routes `/penalties` (`PenaltiesView.vue`) and `/admin/penalties` (`AdminPenaltiesView.vue`, `meta: { requiresAdmin: true }`) wired in `router/index.js` and `useNavLinks.js` (`Penalties` and `Penalty Management`).
   - `AdminPenaltiesView.vue` displays compliance KPIs above a single unified `Employee Standings` table (`Employee`, `Active Strikes`, `Standing`, `Total Strikes`, `Overdue Charges`, `Actions`) with `BaseFilterTabs` (`All`, `Penalized`, `Clear`), and `ActionDropdownMenu` launching the reusable `EmployeePenaltyDetailsModal.vue` (`BaseModal` `z-50` + `BaseModalTabs` + `BaseAuditTrail` across `Strikes`, 10-row capped `Overdue Charges`, and `Audit Trail`), synced with validated `?user=<id>` query params.
   - `PenaltyStatusBanner.vue` renders on `PenaltiesView.vue` (`/penalties`) whenever `activeStrikesCount >= 1`, displaying a hold alert with deep-link `Go to Record` buttons (`strike.redirect_path`) so employees can sign overdue payouts to auto-clear each strike, backed by `usePenaltyStore` (`stores/penalty.js`) and `penaltyFormatters.js` (`PHP 1,250.00`, Medium Date `MMM D, YYYY`, `tabular-nums`).
   - `PenaltiesView.vue` (`/penalties`) presents Overdue Liquidation Charges and Penalty Strikes as separate tables using the standard list-page design (`BaseUtilityToolbar` search/filter/sort, `BasePagination` at 10 rows/page, all client-side over `GET /api/penalties/me` data): Overdue Charges filter by settlement status (`Unsettled` / `Pending Verification` / `Rejected` / `Settled`) and sort by unsettled amount, days overdue, or accrued amount, keeping the Settle / Re-upload Proof actions and the Verified Overdue Settlements ledger; the merged strikes table switches via `BaseFilterTabs` (`Active` / `Cleared`), filters by source module (`Cash Advance` / `Reimbursement`), sorts by issued date, and shows Strike, Reference, Reason (with resolution note), Status, Issued, Cleared, Issued By, and `Go to Record` actions.
   - Each strikes row `⋯` menu (`ActionDropdownMenu`) also offers **View** (all rows, both tabs; `Go to Record` only when `redirect_path` exists), opening `PenaltyStrikeDetailsModal.vue` (`BaseModal` + `BaseModalTabs`): an always-visible Summary panel above the tabs (same `rounded-2xl border bg-slate-50/60` styling as `ReimbursementDetailsModal`) shows trigger label, status, reference, source module, and issued/cleared Medium Dates, the *Details* tab below shows reason, resolution note, issued by, and cycle, and the *Audit Trail* tab renders `BaseAuditTrail` fed by `GET /api/serms/penalties/me/strikes/{id}/audit-trail` (same `auth.external` group as `GET /me`; own strike only, otherwise `404`), which reuses `AuditLogService::buildUserPenaltyTrail()` for the single strike filtered to `PENALTY_STRIKE_*` entries (real audit logs plus synthesized Issued/Cleared fallback). The modal footer mirrors the row action with Close + `Go to Record`.
   - `PenaltyHoldActionWrapper.vue` + `usePenaltyHoldGuard.js` disable the `New Request` / `To Reimbursement` buttons on `ReimbursementsView.vue`, `CashAdvancesView.vue`, and `MyExpenseView.vue` when `isPenalized` is `true`, displaying a top-right red dot (`bg-red-500`) and hover/focus/tap tooltip, while `ReimbursementFormView.vue` and `CashAdvanceFormView.vue` enforce a direct-route redirect guard on create routes.

### 6.10 Admin Employee Overview & Cross-Module Financial Profile
To provide Accounting Administrators with a read-only, 360° per-employee financial and compliance directory decoupled from compliance-only triage (`AdminPenaltiesView.vue`) and user/role CRUD (`capstone-auth-module`):
1. **Architecture & Boundary Compliance (`Users` + `Shared` + `AuditLogs`):**
   - `AdminEmployeeController` (`App\Modules\Users\Http\Controllers\AdminEmployeeController`) exposes `GET /api/admin/employees` (supporting SQL pagination and sorting via `page`, `per_page`, `sort_by`, `sort_dir`, returning `data.pagination` and top-level `meta`) and `GET /api/admin/employees/{userId}` behind `['api', 'auth.external', 'throttle:serms-api']` and `$user->hasAdminPrivileges()` (`403 Forbidden` otherwise).
   - `EmployeeOverviewService` (`App\Modules\Shared\Services\EmployeeOverviewService`) aggregates across `users`, `reimbursements`, `cash_advances`, `liquidations`, `penalties`, and `penalty_strikes` inside `Shared` using SQL `leftJoinSub` / `SUM` / `COUNT` queries (zero in-memory collection math across tables), after syncing live overdue advances and strikes (`PenaltySyncService::syncPendingOverdueAdvances()`, `PenaltyStrikeService::syncAllEligibleStrikes()`).
2. **Financial Status Buckets & Period Scoping:**
   - **Period Presets & Custom Date / Range (`period=all|month|quarter|year|custom`, `date_from`, `date_to`):** Filter `reimbursements`, `cash_advances`, and `liquidations` totals and detail lists by `created_at` (`>= period_start` for presets; inclusive `YYYY-MM-DD` `00:00:00` to `23:59:59` bounds via `date_from`/`date_to` when `period=custom`, supporting single-day queries when equal and returning `422` when `date_from > date_to`; `all` includes all history). **Live Outstanding CA Balance** (`cash_advances.status IN ('disbursed', 'signed', 'under-review', 'incomplete', 'overdue')` with `outstanding_balance > 0`) and **Penalty Standing** (`active_strikes_count`, `overdue_monetary_total`) always reflect current live risk regardless of period filter.
   - **Headline PHP Totals vs. Sub-Counts:** Headline PHP sums count approved/released records only (`Reimbursements`: `approved|granted|paid`; `Cash Advances`: `disbursed|signed|under-review|incomplete|overdue|liquidated|settled`; `Liquidations`: `approved|liquidated`), while `pending` (`pending|revise|submitted|approved` for CA pre-disbursement|`processing` for Liq) and `rejected` (`rejected|automatic-rejected|final-rejected`) are tracked separately in sub-counts/totals and inside the detail modal.
3. **Cross-Module Indexed Activity Trail (`AuditLogService::buildUserOverviewTrail()`):**
   - Queries `audit_logs` strictly via `(entity_type, entity_id)` branches hitting `audit_logs_entity_action_idx` (with empty-array guards), reuses `AuditLogService::buildUserPenaltyTrail()` for compliance/penalty events, and synthesizes fallback lifecycle entries for seeded financial records lacking raw `audit_logs` rows.
4. **Frontend Integration (`apps/web`):**
   - Route `/admin/employees` (`AdminEmployeesView.vue`, `meta: { requiresAdmin: true }`) wired in `router/index.js` and `useNavLinks.js` (`Employee Overview` under `Administration`), backed by `useEmployeeOverviewStore` (`stores/employeeOverview.js`).
   - Renders 4 SQL-backed KPI cards (`Total Employees`, `Approved Reimbursements`, `Disbursed Cash Advances`, `Approved Liquidations`), `BaseUtilityToolbar` (backend-filtered search by name/email/department/`EMP-XXXX`, `Standing`, `Department`, and `#extra-filters` `Financial Period` presets plus `Custom` `From`/`To` date inputs with auto-apply and inline `From > To` validation), backend-sorted and backend-paginated 10-row directory table (`BasePagination`, `page`/`per_page`/`sort_by`/`sort_dir`) covering **all SERMS users** (including 0-activity/0-strike employees), and `EmployeeOverviewDetailsModal.vue` (`?user=<id>` deep-link) featuring a clean name/avatar header (with `ImagePreviewModal` lightbox zoom when `avatar_url` is present), an always-visible `Employee Summary` section (`Employee ID`, `Email Address`, `Department`, `Role`, `Grade`, `Last Login`, `Compliance Standing`, `Active Strikes`, `Overdue Charges`), and 4 tabs (`Reimbursements`, `Cash Advances`, `Liquidations`, and `Activity Log` via `<BaseAuditTrail />`) with 1-click `Open` deep-links (`/reimbursements?view=<id>`, `/cash-advances?view=<id>`, `/liquidations?view=<id>`).
   - `AdminPenaltiesView.vue` and `EmployeePenaltyDetailsModal.vue` provide reciprocal `"View Financial Overview"` / `"Financial Overview"` links to `/admin/employees?user=<id>`.

### 6.11 Reimbursement Payout Verification, Business-Day Clock & Dispute Architecture
To close the reimbursement disbursement verification loop without violating Modular Monolith boundaries (`Users` owns employee payout accounts; `Reimbursements` owns payouts, proofs, and disputes; `Penalties` owns strike holds; `Shared` owns `BusinessDayCalculator`):

1. **Table Contracts & Extended Schema:**
   - **`user_payout_accounts` (`Users` module):** Stores reusable employee bank/e-wallet destinations with columns `id`, `user_id` (FK -> `users.id`, indexed), `channel_type` (`enum('bank', 'ewallet')`), `provider_name` (`varchar(80)`), `account_name` (`varchar(150)`), `account_number_encrypted` (`text`, client AES-256-GCM + RSA pre-encrypted and stored with Laravel `encrypted` cast), `account_last4` (`char(4)`), `is_default` (`boolean`, default `false`), and `created_at` / `updated_at` / `deleted_at` (soft deletes so historical snapshots remain traceable). API payloads expose only `account_last4` (`****1234`), except to authorized Finance/Admin during disbursement.
   - **`reimbursements` & `cash_advances` (extended snapshot columns):** Snapshots destination at submission time: `use_profile_default`, `payout_method`, `payout_method_other`, `payout_account_id` (nullable FK -> `user_payout_accounts.id`), `payout_channel_type`, `payout_provider`, `payout_account_name`, `payout_account_last4`, and `payout_account_number_encrypted` (`$hidden` `text` encrypted at rest via Laravel cast; exposed as decrypted `payout_account_number` only to authorized Finance/Admin during grant disbursement, while employee views display `****last4`; `Cash` rejected on new submissions).
   - **`payouts` (extended lifecycle, reference & clock columns):** Preserves `gross_amount`, `penalty_deduction_amount`, `amount` (net payout), `granted_by`, and `acknowledged_at`, adding `reference_number` (required for `Card`/`Visa`/`Other` grants), `status` (`enum('pending_proof', 'verifying', 'disbursed', 'confirmed', 'overdue', 'disputed')`, default `'pending_proof'`), `disbursed_at`, `response_due_at` (`disbursed_at + 3 business days`), `timer_paused_at`, `remaining_business_seconds` (`unsignedInteger` nullable), `confirmed_at`, `day1_reminder_sent_at`, and `day3_reminder_sent_at`. `PHP 0.00` Penalty Offset and `Card`/`Visa`/`Other` payouts bypass `pending_proof`/`verifying` directly to `disbursed`.
   - **`payout_proofs` (`Reimbursements` module — strictly append-only):** Preserves full forensic evidence (no updates or hard deletes). Columns: `id`, `reimbursement_id` (nullable FK -> `reimbursements.id`, indexed — populated during Step-2 pre-grant upload), `payout_id` (nullable write-once FK -> `payouts.id`, indexed — linked atomically when Step-3 Grant runs), `uploaded_by` (FK -> `users.id`), `uploader_role` (`enum('finance', 'employee')`), `proof_stage` (`enum('disbursement', 'dispute_initial', 'dispute_official_pdf', 'redisbursement')`), `file_path` (`varchar(255)`, `payout-proofs/pre-grant/{reimbursement_id}/...` or `payout-proofs/raw/{payout_id}/...`), `masked_file_path` (`varchar(255)` nullable, `payout-proofs/masked/{payout_id}/...`), `mime_type` (`varchar(64)`), `file_hash` (`char(64)` SHA-256, unique across verified disbursement proofs), `reference_number` (`varchar(120)` nullable, globally unique across verified disbursement/re-disbursement proofs), `metadata_status` (`enum('passed', 'clean_no_exif', 'failed_tamper')`), `metadata_flags_json` (`json` nullable), `content_match_status` (`enum('pending', 'passed', 'needs_override', 'failed_hard', 'overridden', 'verification_error')`), `extracted_fields_json` (`json` nullable), `override_by` (nullable FK -> `users.id`), `override_reason` (`text` nullable, min 20 chars), and `created_at`.
   - **`payout_disputes` (`Reimbursements` module):** Columns: `id`, `payout_id` (FK -> `payouts.id`, indexed), `opened_by` (FK -> `users.id`), `initial_proof_id` (FK -> `payout_proofs.id`), `official_pdf_proof_id` (nullable FK -> `payout_proofs.id`), `reason_category` (`enum('not_credited', 'wrong_account', 'wrong_amount')` nullable for legacy rows, required on new disputes), `actual_amount_received` (`decimal(12,2)` nullable, required when `reason_category = 'wrong_amount'` and strictly `< payout.amount`), `reason` (`text`), `status` (`enum('open', 'awaiting_official_pdf', 'resolved_redisbursed', 'resolved_fee_only', 'resolved_confirmed', 'resolved_tampered')`), `decided_by` (nullable FK -> `users.id`, must `!= payout.granted_by` unless Finance Manager L4+ / Super Admin fallback), `resolution_notes` (`text` nullable), `difference_amount` (`decimal(12,2)` nullable), `decided_at` (`timestamp` nullable), and `created_at` / `updated_at`.

2. **Payout State Machine & Anti-Bypass Rule:**
   - Transitions: `[*] -> pending_proof` (Bank/E-wallet) or `[*] -> disbursed` (`Card`/`Visa`/`Other` with reference / `PHP 0.00` Penalty Offset); `pending_proof -> verifying` (proof upload); `verifying -> pending_proof` (hard check `422`/`409` or OCR error); `verifying -> disbursed` (checks pass or audited override + masked proof generated); `disbursed -> confirmed` (1-click Confirm Receipt); `disbursed -> overdue` (`> 3 business days` via `payouts:process-reminders` + `PenaltyStrikeService`); `overdue -> confirmed` (Confirm Receipt auto-clears strike); `disbursed -> disputed` (timer frozen, no strike); `overdue -> disputed` (pauses further escalation while preserving any active `rmb_unsigned_overdue` hold until Finance resolves the dispute); `disputed -> verifying` (re-disbursement proof uploaded under `resolved_redisbursed`); `disputed -> confirmed` (`resolved_fee_only`, `resolved_confirmed`, or `resolved_tampered`); `confirmed -> disbursed` (Admin `Revert to Disbursed` fallback on dispute-closed payouts with `10–255` char reason + password re-verification, granting a fresh 3-business-day timer).

3. **Verification Pipeline, Masked Storage & Boundary Error Handling:**
   - **Check #1 (`ProofMetadataScanner`):** Synchronous PHP scan (`<300ms`) validating JPEG/PNG/PDF `<= 2MB`, magic bytes, duplicate SHA-256 (`409`), PDF Info/XMP/`/Sig`/`/ByteRange`/`%%EOF`, and image EXIF/PNG chunks against editor blocklist (`422` on tamper).
   - **Check #2 (`PdfTextExtractor` + `DispatchPayoutProofToAiService` + `ProofContentMatcher`):** Native text-layer PDFs parse synchronously in PHP; image/scanned PDFs dispatch to `ocr-pipeline` (`mode: 'payout_proof'`) with callback to `POST /api/serms/ai/payout-proof-callback` (`AuthenticateAiServiceApi`).
   - **Masked Storage (`GenerateMaskedProofJob`):** Writes employee-safe redacted proof or SERMS Verified Disbursement Summary PDF to `payout-proofs/masked/{payout_id}/` while restricting `payout-proofs/raw/{payout_id}/` to Finance/Admin short-lived signed URLs.
   - **Boundary Error Handling:** Explicit `try-catch` at Supabase, PDF parsing, `ocr-pipeline`, and image-masking boundaries (no silent swallowing inside `DB::transaction()`). Supabase unavailability fails immediately with `503 Service Unavailable`; queued job retry exhaustion (3 exponential attempts) marks proof `verification_error`, reverts `payout.status` to `pending_proof`, and alerts Finance/Admins.

4. **Scheduler, Endpoints, Rate Limits & Immutable Audit Events:**
   - **`Shared\Services\BusinessDayCalculator` + `payouts:process-reminders`:** Mon–Fri `08:00` PHT command excludes weekends and `config/serms_holidays.php`, sending `PAYOUT_CONFIRM_REMINDER_DAY1` / `PAYOUT_CONFIRM_REMINDER_DAY3` and triggering `PenaltyStrikeService` `rmb_unsigned_overdue` past `response_due_at`.
   - **Dispute & Confirmation APIs:** `POST /api/reimbursements/{id}/payout/confirm`, `POST /api/reimbursements/{id}/payout/dispute`, `POST /api/reimbursements/{id}/payout/revert-to-disbursed`, `POST /api/payout-disputes/{id}/official-statement`, and Finance resolution (`throttle:serms-password` on overrides, reverts to disbursed, and dispute rulings, `403` segregation-of-duties enforcement).
   - **Audit Events (inside `DB::transaction()` with `before_state` / `after_state`):** `PAYOUT_ACCOUNT_SAVED`, `PAYOUT_ACCOUNT_DELETED`, `PAYOUT_PROOF_UPLOADED`, `PAYOUT_PROOF_REJECTED`, `PAYOUT_PROOF_OVERRIDDEN`, `PAYOUT_DISBURSED`, `PAYOUT_CONFIRMED`, `PAYOUT_OVERDUE_HOLD`, `PAYOUT_DISPUTE_OPENED`, `PAYOUT_DISPUTE_PDF_UPLOADED`, `PAYOUT_DISPUTE_RESOLVED`, `PAYOUT_REVERTED_TO_DISBURSED`, `CASH_ADVANCE_DISPUTE_OPENED`, `CASH_ADVANCE_DISPUTE_PDF_REQUESTED`, `CASH_ADVANCE_DISPUTE_PDF_UPLOADED`, `CASH_ADVANCE_DISPUTE_RESOLVED`, `CASH_ADVANCE_DISPUTE_REOPENED`.

---

## 7. Design System & Frontend UX Standards (DSD)

### 7.1 Cleanliness & Border Constraints
- **NO Colored Top Borders (`border-t-*`):** Colored top border accents, top accent lines, and bright border trims on cards, panels, or modals are **strictly prohibited** unless explicitly requested by the user.
- **Neutral, Clean Surfaces:** Cards and containers must maintain a clean, clinical, and subdued aesthetic using neutral backgrounds (`bg-white`, `dark:bg-slate-900`) and subtle gray borders (`border-slate-200`, `dark:border-slate-800`).

### 7.2 Typography System
- **Font Stack:** Primary font is Poppins / Montserrat (`var(--font-primary)`). Monospace is JetBrains Mono (`var(--font-mono)`).
- **Centralized Text Classes:**
  - Page Titles: `.text-page-title` (`text-xl sm:text-2xl font-bold font-heading text-slate-900 dark:text-white tracking-tight`)
  - Section Titles: `.text-section-title` (`text-sm font-semibold text-slate-900 dark:text-slate-100 uppercase tracking-wider font-heading`)
  - Field & Table Labels: `.text-field-label` (`text-[11px] font-medium text-slate-500 dark:text-slate-400 uppercase tracking-[0.02em]`)
  - Body Text: `.text-body` (`text-sm text-slate-600 dark:text-slate-300 font-sans leading-relaxed`)
  - Numerical Values: `.text-value` (`font-mono text-sm font-medium tabular-nums`)

### 7.3 Complete Status Badge Map

| Status Key | Background Class | Display Label | Context |
|---|---|---|---|
| `approved` | `bg-emerald-500` | Approved | Approved advance, expense, or reimbursement |
| `granted` | `bg-emerald-600` | Granted | Cash advance granted |
| `paid` | `bg-emerald-700` | Paid | Reimbursement paid |
| `liquidated` | `bg-emerald-600` | Liquidated | Advance fully liquidated |
| `settled` | `bg-teal-600` | Settled | Account fully settled |
| `disbursed` | `bg-blue-600` | Disbursed | Funds disbursed by finance (awaiting confirmation / liquidation) |
| `pending_proof` | `bg-amber-500` | Pending Proof | Approved bank/e-wallet reimbursement awaiting Finance disbursement proof upload |
| `verifying` | `bg-blue-600` | Verifying | Uploaded disbursement proof undergoing Check #2 content matching or masked copy generation |
| `confirmed` | `bg-emerald-600` | Confirmed | Employee confirmed payout receipt or dispute resolved as confirmed / fee-only |
| `disputed` | `bg-red-600` | Disputed | Employee reported funds not received; confirmation timer paused pending Finance review |
| `awaiting_official_pdf` | `bg-amber-600` | Awaiting Official PDF | Finance requested an official bank/e-wallet statement PDF from the employee for dispute review |
| `signed` | `bg-cyan-600` | Signed | Document / report signed |
| `processing` | `bg-sky-500` | Processing | In process / async queue handling |
| `processed` | `bg-sky-600` | Processed | Processing complete |
| `under-review` | `bg-violet-600` | Under Review | Review underway |
| `pending` | `bg-amber-500` | Pending | Awaiting action |
| `incomplete` | `bg-amber-600` | Incomplete | Additional info needed |
| `unliquidated` | `bg-amber-700` | Unliquidated | Disbursed but not liquidated |
| `overpayment` | `bg-rose-500` | Overpayment | Variance indicates overpayment |
| `overdue` | `bg-rose-600` | Overdue | Past 7-day grace period |
| `revise` | `bg-orange-500` | Needs Revision | Admin returned request for employee revision (counts toward 3-strike limit) |
| `rejected` | `bg-rose-600` | Rejected | Terminal rejection after >3 revise/reject cycles or final admin action |
| `reject` | `bg-rose-600` | Rejected | Direct reject (alias, increments revision counter) |
| `automatic-rejected` | `bg-rose-700` | Automatic Rejected | Policy engine automatic rejection |
| `final-rejected` | `bg-rose-800` | Final Rejected | Irreversible rejection |
| `pending-admin-re-review`| `bg-purple-600` | Pending Admin Re-Review | Re-submitted claim awaiting admin review |
| `draft` | `bg-slate-400` | Draft | Work in progress |
| `flagged` | `bg-orange-500` | Flagged | Flagged for OCR score `< 0.80` or duplicate check |
| `clear` | `bg-emerald-600` | Clear | Employee compliance standing with `0` active strikes |
| `penalized` | `bg-red-600` | Penalized | Employee compliance standing with `1+` active strikes (submission hold active) |
| `waived` | `bg-slate-600` | Waived | Legacy waived compliance strike |
| `reset` | `bg-blue-600` | Reset | Compliance strike automatically cleared after signing/acknowledging the overdue payout |
| `active` | `bg-amber-600` | Active | Currently active compliance strike awaiting payout signature |

---

## 8. Development, Build & Guardrail Conventions (Build & AGENTS)

### 8.1 Pinned Tech Stack

| Layer | Technology | Version | Location / Config |
|---|---|---|---|
| Backend Runtime | PHP | `^8.3` | `apps/api/composer.json` |
| Backend Framework | Laravel | `^13.7` | `apps/api/` Monolith Core |
| Frontend Runtime | Node / Vue 3 | `^3.4.0` | `apps/web/package.json` |
| Frontend Styling | Tailwind CSS | `^3.4.3` | `apps/web/tailwind.config.js` |
| Icons | Lucide Vue Next | `^0.373.0` | Sourced dynamically in layouts |

### 8.2 Non-Negotiable Development Guardrails

1. **A-09 Fullstack Reusability & Anti-Duplication Rule:**
   - **Frontend:** Always scan `src/components/base/`, `src/composables/`, and utility files before writing new code. Reuse or extend existing abstractions. Create reusable modular components before writing inline one-off UI.
   - **Backend:** Check existing module controllers, actions, services, and queries before creating new routes. Reuse or extend existing endpoints rather than writing redundant routes or queries.
2. **Immutable Audit Logging:** Every database mutation (`create`, `update`, `delete`) and compliance export action must include an `AuditLogService::log()` call inside the same database transaction.
3. **Robust Boundary Error Handling:**
   - Explicit `try-catch` blocks must be placed at all system integration boundaries (Supabase S3 storage, OCR queue tasks, external HTTP APIs, filesystem I/O, background jobs).
   - Zero silent error swallowing: Always log actionable context and rethrow, map to structured domain exceptions, or return formatted HTTP 4xx/5xx responses.
   - Never swallow exceptions inside `DB::transaction()` blocks so rollbacks execute atomically.
   - Centralized exception delegation: Unhandled runtime errors bubble up to Laravel's Exception Handler (`bootstrap/app.php`) or Vue's global error handler.
4. **Client-Side Payload Encryption:** Pre-encrypt sensitive PII and financial mutations using Web Crypto API (`AES-256-GCM` + `RSA-OAEP`) before network submission.
5. **Database-Driven Analytics:** Dashboard analytics and reports must leverage raw SQL aggregation queries (`SUM`, `COUNT`, `GROUP BY`) rather than memory-heavy collection loops.
6. **Read-Only Git Inspection Rule:** AI agents are encouraged to inspect Git history (`git status`, `git log`, `git diff`) in read-only mode to gather context, but must NEVER write, commit, alter Git history, or push without explicit user permission.
7. **Context Gathering Before Action:** If a user's prompt or task lacks sufficient clarity or context, AI agents and developers must interview the user or ask clarifying questions via the `/grill-me` interface before proceeding.
8. **Cross-Project Access Rule for Sister Repositories:** AI agents and subagents are permitted to access, inspect, and search sister repositories (`capstone-auth-module`, `capstone-azure-infra`, `ocr-pipeline`, `CMS`, `PRS`, `TS`) in **read and search mode only** (`view_file`, `grep_search`, `list_dir`) for additional architecture or integration context. Agents must **NEVER modify, write, delete, or push code to any other repository** without explicit user permission.
9. **Documentation Change Log Rule:** Every documentation change in `docs/` or `documentations/` must be recorded in `docs/CHANGELOG.md`.
10. **Proactive Skill & Workflow Ingestion (`.agents/skills/`):** AI agents and subagents must actively check and leverage applicable skills from `.agents/skills/` (and built-in skills) before executing specialized tasks. When authoring features or bug fixes, utilize `test-driven-development`; for investigating errors or unexpected behavior, invoke `systematic-debugging`; for exploring requirements or creative design, use `brainstorming`; for multi-step implementation tasks, follow `writing-plans` and `executing-plans`; and before claiming completion, always invoke `verification-before-completion`. Agents must read the relevant `SKILL.md` before proceeding.
11. **Judicious Browser Testing (`browser_subagent`):** AI agents must use `browser_subagent` and browser-driven testing judiciously and **only when strictly applicable** (e.g., complex multi-step interactive workflows, visual regression, or interactive modal flows that cannot be verified faster via automated component/unit tests). Avoid launching slow browser subagents for simple UI tweaks, logic edits, or non-visual tasks where faster local verification suffices.
12. **Medium Date Formatting Standard (AI & Subagent Rule):** Whenever creating, displaying, or formatting human-readable dates across UI components, templates, notifications, documentation, or subagent conversational responses, AI subagents and developers must always use the **Medium Date Format** (e.g., `Sept 1, 2026`, `Oct 14, 2026`, `Jan 15, 2026`) instead of numerical or raw ISO formats (such as `2026-09-01` or `09/01/2026`). Internal database storage retains standard ISO `YYYY-MM-DD`, while all human-facing presentation layers strictly employ the medium date format.
13. **Constructive Pushback & Logical Rigor Rule (Anti-Sycophancy):** AI agents and subagents must never practice sycophancy or blindly agree with user prompts, opinions, or instructions. If a user request, proposed design, architectural direction, or implementation approach is flawed, suboptimal, violates project axioms (e.g., A-09 reusability, BIR compliance, audit immutability), or introduces technical debt, the agent MUST actively push back, articulate the exact logical reasoning and architectural risks, and propose an evidence-backed alternative. Every pushback, critique, or technical recommendation must have a clear, verifiable logical basis and cite relevant code, system constraints, or industry standards—never baseless disagreement or performative objection.

---

## 9. Operations, Reliability, Cloud & Azure Infra (OPS)

### 9.1 Cloud Deployment & `capstone-azure-infra`
Deployment of SERMS and its sister projects is managed via the **`capstone-azure-infra`** repository:
- **Cloud Provider:** Microsoft Azure.
- **Subscription Tier:** **Azure for Students** with a dedicated **$100 USD/year** credit envelope.
- **Deployed Services via `capstone-azure-infra`:**
  1. `SERMS` (Laravel 13 Monolith + Vue 3 Client + MySQL + Redis worker)
  2. `capstone-auth-module` (Central Authentication Service & Reverse Proxy)
  3. `ocr-pipeline` (Asynchronous OCR processing engine with Tesseract + 1.5B LLM)
- **Cost Optimization Strategies:** Containerized workloads use lightweight Alpine base images; idle compute is scaled down; background jobs are batch-processed via queue workers.

### 9.2 Service Level Objectives (SLOs)
- **Availability:** **99.5%** monthly uptime for API and web clients.
- **Latency (p95):** **< 300ms** for standard API endpoints.
- **OCR Processing Speed:** **< 10 seconds** for 90% of receipt uploads (upload to webhook callback).
- **Error Rate:** **< 0.1%** overall 5xx request error rate.

### 9.3 Incident Severity Ladder
- **P0 — Critical (< 15 min response):** Core API outage, authentication service unreachable, audit verification failure.
- **P1 — High (< 1 hr response):** OCR queue halted, Supabase storage unreachable, encryption key decryption failures.
- **P2 — Medium (< 4 hr response):** Non-critical service issues (notification delays, chart rendering glitch).
- **P3 — Low (Next business day):** Minor cosmetic alignment or reporting export formatting discrepancies.

---

## 10. Quality Assurance & Receipt Testing Guide (QAD)

### 10.1 Coverage Targets
- Backend Unit Tests: **80% overall**, **95%+** on critical compliance math (penalties, VAT validation, duplicate checks, audit logs).
- Frontend Unit Tests: Vitest + Vue Test Utils for component rendering and Pinia store mutations.
- Integration & E2E: PHPUnit API endpoint tests and Cypress/Playwright critical path user flows.

### 10.2 Sample Receipts Fixture Dataset Catalog
A curated set of real-world receipt image fixtures is located in **[`docs/receipts/`](receipts/)** for manual and automated upload validation:

| Fixture File | Location | Format / Size | Test Focus / Use Case |
|---|---|---|---|
| **Receipt 1** | [`docs/receipts/receipt 1.jpg`](receipts/receipt%201.jpg) | JPEG (~104 KB) | Standard commercial VAT official receipt (vendor name, TIN, date, VAT breakdown). |
| **Receipt 2** | [`docs/receipts/receipt 2.jpg`](receipts/receipt%202.jpg) | JPEG (~65 KB) | Thermal paper receipt / slanted angle (tests OCR noise tolerance & preprocessing filters). |
| **Receipt 3** | [`docs/receipts/receipt 3.jpg`](receipts/receipt%203.jpg) | JPEG (~204 KB) | High-resolution itemized expense slip (tests multi-line extraction and confidence scoring). |

### 10.3 Assertion Gates for AI Subagents & QA
1. **Storage & Hashing:** Uploaded receipt stored in Supabase Bucket; SHA-256 `file_hash` computed and persisted.
2. **Job Queuing:** `ProcessReceiptOcrJob` dispatched; vendor, date, amount, VAT, TIN, and invoice numbers extracted.
3. **Confidence Scoring:** `ocr_confidence_score` stored. If `< 0.80`, `ocr_flagged = true` is set and UI shows `[Low Confidence — Please Verify]`.
4. **Duplicate Detection:** Re-uploading within 90 days triggers duplicate warning and requires a 20+ character override justification.
5. **Multi-Currency FX Snapshot & PHP Totals:** Non-`PHP` receipts preserve original `currency` and `total_amount` while locking `exchange_rate`, `converted_php_amount`, `exchange_rate_date`, and `exchange_rate_source` server-side; stale (`>24h`) rates trigger on-demand refresh with fallback to the latest cached rate when the API is unreachable (`422` only for unrecognized currency codes); and `reimbursements.amount` / `liquidations.total_expense_amount` match the sum of attached receipts' `converted_php_amount` in `PHP`.

---

## 11. Changelog & Historical Context (CHANGELOG)

All architectural decision records (ADRs), deprecations, additions, and modifications are documented chronologically in **[`docs/CHANGELOG.md`](CHANGELOG.md)**. Always review the Changelog when historical context or rationale for prior decisions is needed.

---

_SERMS Master Specification v1.3 — Governed by the SERMS Engineering & Architecture Council._
