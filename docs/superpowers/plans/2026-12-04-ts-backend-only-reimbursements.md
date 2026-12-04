# TS Backend-Only Reimbursements & SERMS Render-Only UI Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Remove ticket browsing and manual ticket-reimbursement creation/linking from SERMS (`Tickets (TS)` tab, `TsTicketSelect`, `GET /api/ts/tickets`), lock user-facing reimbursement endpoints against manually setting `ticket_id`/`ticket_number`, and update canonical/handoff docs so TS submits reimbursements backend-only on `Resolved` tickets assigned/delegated to the submitting engineer while SERMS renders and reviews them.

**Architecture:** Preserve the internal S2S TS ↔ SERMS backend contracts (`POST /api/internal/ts/reimbursements`, `GET /api/internal/ts/reimbursements/by-ticket/{ticketId}`, and outbound `UpdateTsReimbursementStatusJob` webhook via `TS_REIMBURSEMENT_STATUS_URL`), keep `From TS` and `Ticket #...` rendering + standard approval/`revise`/`reject`/`grant` workflows in `ReimbursementsTable.vue` and `ReimbursementDetailsModal.vue`, and eliminate all SERMS UI/API ticket-pull and manual ticket-linking paths.

**Tech Stack:** Laravel 13 (PHP 8.3), PHPUnit, Vue 3 (Composition API), Pinia, Vitest.

**Spec:** `docs/SERMS.md` (§6.6) and `docs/TS_INTEGRATION_HANDOFF.md`

## Global Constraints

- Update `docs/SERMS.md` first before downstream docs or code.
- Preserve `POST /api/internal/ts/reimbursements`, `GET /api/internal/ts/reimbursements/by-ticket/{ticketId}`, `UpdateTsReimbursementStatusJob`, and `From TS` / `Ticket` rendering intact.
- Preserve existing `ticket_id`/`ticket_number` read-only on `revise` edits in SERMS; block supplying/mutating `ticket_id` or `ticket_number` via `POST /api/reimbursements` and `PATCH /api/reimbursements/{id}` (`prohibited`, HTTP `422`).
- Follow TDD: write/update failing tests first, verify failure, then implement minimal changes, then run full PHPUnit and Vitest suites.

---

### Task 1: Canonical & Downstream Documentation Updates
- [x] Update `docs/SERMS.md` (§6.1 and §6.6).
- [x] Update `docs/TS_INTEGRATION_HANDOFF.md` (`Resolved`-only status gate, assigned/delegated engineer only, drop `GET /internal/tickets` & `TS_API_URL`, update §6 prompt).
- [x] Record entries in `docs/CHANGELOG.md` and `docs/DOC_CHANGELOG.md`.

### Task 2: Backend Tests (TDD Red) & Implementation (`apps/api`, `docker-compose.yml`)

**Files:**
- Modify: `apps/api/tests/Feature/TsOutboundIntegrationTest.php`
- Modify: `apps/api/app/Modules/Shared/routes/api.php`
- Delete: `apps/api/app/Modules/Shared/Http/Controllers/TsController.php`
- Delete: `apps/api/app/Modules/Shared/Services/TsClientService.php`
- Modify: `apps/api/app/Modules/Reimbursements/Http/Requests/StoreReimbursementRequest.php`
- Modify: `apps/api/app/Modules/Reimbursements/Http/Requests/UpdateReimbursementRequest.php`
- Modify: `apps/api/app/Modules/Reimbursements/Services/ReimbursementService.php`
- Modify: `apps/api/config/services.php`, `apps/api/.env.example`, `docker-compose.yml`

- [ ] **Step 1:** Replace the `GET /api/ts/tickets` and manual `ticket_id` create/update tests in `TsOutboundIntegrationTest.php` with tests asserting:
  1. `GET /api/ts/tickets` returns `404`.
  2. `POST /api/reimbursements` with `ticket_id` / `ticket_number` fails with `422` validation errors on `ticket_id` and `ticket_number`.
  3. `PATCH /api/reimbursements/{id}` with `ticket_id` / `ticket_number` fails with `422`, and a normal `revise` edit without `ticket_id`/`ticket_number` preserves the existing TS `ticket_id`/`ticket_number` read-only.
- [ ] **Step 2:** Run `php artisan test tests/Feature/TsOutboundIntegrationTest.php` and verify the new assertions fail (`RED`).
- [ ] **Step 3:** Remove `GET /ts/tickets` route, `TsController.php`, `TsClientService.php`, `TS_API_URL`/`services.ts.api_url`; mark `ticket_id` and `ticket_number` `prohibited` in `StoreReimbursementRequest` and `UpdateReimbursementRequest`; remove `ticket_id`/`ticket_number` assignment in `ReimbursementService::storeReimbursement()` and `updateReimbursement()`.
- [ ] **Step 4:** Re-run `TsInternalReimbursementTest.php` and `TsOutboundIntegrationTest.php` (`GREEN`).

### Task 3: Frontend Tests (TDD Red) & Implementation (`apps/web`)

**Files:**
- Modify: `apps/web/src/views/ReimbursementsView.ts-tab.test.js`
- Modify: `apps/web/src/views/ReimbursementFormView.ts-ticket.test.js`
- Modify: `apps/web/src/components/reimbursements/MetaAndAttachments.test.js`
- Modify: `apps/web/src/composables/reimbursements/useReimbursementSubmit.test.js`
- Delete: `apps/web/src/components/reimbursements/TsTicketsPanel.vue`, `TsTicketsPanel.test.js`
- Delete: `apps/web/src/components/base/TsTicketSelect.vue`, `TsTicketSelect.test.js`
- Delete: `apps/web/src/stores/ts.js`, `ts.test.js`
- Modify: `apps/web/src/views/ReimbursementsView.vue`
- Modify: `apps/web/src/components/reimbursements/MetaAndAttachments.vue`
- Modify: `apps/web/src/views/ReimbursementFormView.vue`
- Modify: `apps/web/src/composables/reimbursements/useReimbursementSubmit.js`

- [ ] **Step 1:** Update Vitest tests (`ReimbursementsView.ts-tab.test.js`, `ReimbursementFormView.ts-ticket.test.js`, `MetaAndAttachments.test.js`, `useReimbursementSubmit.test.js`) to assert:
  1. `ReimbursementsView` does not render `Tickets (TS)` tab or `TsTicketsPanel` (and hides tablist for non-admins, showing `Reimbursement Requests` + `Recurring Expenses (CMS)` for admins).
  2. `MetaAndAttachments` does not render `TsTicketSelect`.
  3. `ReimbursementFormView` ignores `?ticket_id=&ticket_number=` create query params and does not pass `ticketId`/`ticketNumber` on submit/update, while rendering a read-only linked ticket notice when editing/revising an existing TS claim.
  4. `useReimbursementSubmit` does not append `ticket_id` or `ticket_number` to `FormData`.
- [ ] **Step 2:** Run those Vitest test files and verify expected failures (`RED`).
- [ ] **Step 3:** Implement the UI removals and delete `TsTicketsPanel.vue`, `TsTicketSelect.vue`, `stores/ts.js`, and their unit test files.
- [ ] **Step 4:** Re-run the Vitest suite and verify `GREEN`.

### Task 4: Final Full Verification
- [ ] Run full PHPUnit test suite (`php artisan test`) and full Vitest suite + production build (`npx vitest run` & `npm run build`).
