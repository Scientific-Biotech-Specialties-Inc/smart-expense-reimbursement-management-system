/**
 * Shared grace-period and daily overdue penalty helpers for cash advance liquidations.
 */

export const GRACE_PERIOD_DAYS = 7;
export const CA_SIGNING_GRACE_DAYS = 3;
export const DAILY_PENALTY_PHP = 50;
export const MAX_PENALTY_DAYS = 10;
export const MAX_PENALTY_PHP = 500;
export const TERMINAL_LIQUIDATION_STATUSES = [
  "liquidated",
  "settled",
  "rejected",
  "automatic-rejected",
  "final-rejected",
];
export const PAUSED_LIQUIDATION_STATUSES = ["pending", "under-review", "approved"];

/**
 * Sum persisted penalty amounts from an array of penalty records.
 *
 * @param {Array<{ penalty_amount?: number|string, amount?: number|string, penaltyAmount?: number|string }>} penalties
 * @returns {number}
 */
export function sumPenaltyRecords(penalties) {
  if (!Array.isArray(penalties) || penalties.length === 0) return 0;
  return penalties.reduce((sum, entry) => {
    const val = Number(entry?.penalty_amount ?? entry?.amount ?? entry?.penaltyAmount ?? 0);
    return sum + (Number.isFinite(val) ? val : 0);
  }, 0);
}

/**
 * Resolve persisted overdue penalty total for a cash advance from records or backend aggregate fields.
 *
 * @param {{ penalties?: Array, penalties_total?: number|string|null, penalties_sum?: number|string|null }|null|undefined} advance
 * @returns {number}
 */
export function resolvePersistedPenalties(advance) {
  if (!advance) return 0;
  const fromRecords = sumPenaltyRecords(advance.penalties);
  if (fromRecords > 0) return fromRecords;

  const rawTotal = advance.penalties_total ?? advance.penalties_sum;
  if (rawTotal !== undefined && rawTotal !== null) {
    const explicitTotal = Number(rawTotal);
    if (Number.isFinite(explicitTotal) && explicitTotal > 0) {
      return explicitTotal;
    }
  }
  return 0;
}

/**
 * Check whether an advance/liquidation status is terminal (settled, liquidated, or rejected).
 *
 * @param {string|null|undefined} status
 * @returns {boolean}
 */
export function isTerminalLiquidationStatus(status) {
  return TERMINAL_LIQUIDATION_STATUSES.includes(String(status || "").toLowerCase().trim());
}

/**
 * Compute overdue days past the 7-day grace period after expected_liquidation_date.
 *
 * @param {string|Date|number|null|undefined} dueDateValue
 * @param {Date} [referenceDate]
 * @returns {number}
 */
export function computePenaltyDaysPastGrace(dueDateValue, referenceDate = new Date()) {
  if (!dueDateValue) return 0;
  const due = new Date(dueDateValue);
  if (Number.isNaN(due.getTime())) return 0;

  const today = new Date(referenceDate);
  today.setHours(0, 0, 0, 0);
  due.setHours(0, 0, 0, 0);

  const daysPastDue = Math.floor((today.getTime() - due.getTime()) / (1000 * 60 * 60 * 24));
  return Math.max(0, daysPastDue - GRACE_PERIOD_DAYS);
}

/**
 * Compute overdue monetary penalty capped at PHP 500 (10 penalty days).
 *
 * @param {number} penaltyDays
 * @returns {number}
 */
export function computeCappedPenalty(penaltyDays) {
  const days = Number(penaltyDays);
  if (!Number.isFinite(days) || days <= 0) return 0;
  const billableDays = Math.min(Math.floor(days), MAX_PENALTY_DAYS);
  return Math.min(billableDays * DAILY_PENALTY_PHP, MAX_PENALTY_PHP);
}

/**
 * Resolve the authoritative outstanding balance for a cash advance (balance -> outstanding_balance -> amount).
 *
 * @param {{ balance?: number|string|null, outstanding_balance?: number|string|null, amount?: number|string|null }|null|undefined} advance
 * @returns {number}
 */
export function resolveAdvanceBalance(advance) {
  if (!advance) return 0;
  const val = Number(advance.balance ?? advance.outstanding_balance ?? advance.amount ?? 0);
  return Number.isFinite(val) ? val : 0;
}

/**
 * Unpaid overdue penalty for an advance: backend unpaid aggregate first,
 * then accrued total minus paid total, then accrued records/total.
 * Penalties settle separately and are never paid with liquidation receipts.
 */
export function resolveUnpaidPenalty(advance) {
  if (!advance) return 0;

  const unpaidRaw = advance.penalties_unpaid_total ?? advance.unpaid_penalty_total;
  if (unpaidRaw !== undefined && unpaidRaw !== null) {
    const unpaid = Number(unpaidRaw);
    return Number.isFinite(unpaid) ? Math.max(0, Math.round(unpaid * 100) / 100) : 0;
  }

  const accrued = resolvePersistedPenalties(advance);
  const paidRaw = advance.penalties_paid_total ?? advance.paid_penalty_total;
  if (paidRaw !== undefined && paidRaw !== null) {
    const paid = Number(paidRaw);
    return Number.isFinite(paid)
      ? Math.max(0, Math.round((accrued - paid) * 100) / 100)
      : accrued;
  }

  return accrued;
}

/**
 * Principal-only balance that liquidation receipts must cover:
 * penalty-inclusive outstanding balance minus the unpaid penalty.
 */
export function resolvePrincipalBalance(advance) {
  if (!advance) return 0;
  const mixedCents = Math.round(resolveAdvanceBalance(advance) * 100);
  const unpaidCents = Math.round(resolveUnpaidPenalty(advance) * 100);
  return Math.max(0, mixedCents - unpaidCents) / 100;
}

/**
 * Submission-time principal a liquidation must be measured against.
 * Once a liquidation is approved, the advance's live balance is already
 * settled down to any unpaid-penalty residue, so recomputing from it
 * would report the full receipt total as overpayment. Mirror the
 * backend hydrate: advance amount less other liquidated settlements.
 */
export function resolveLiquidationPrincipalBalance(advance, liquidation, settlements = []) {
  if (!advance) return 0;
  if (String(liquidation?.status || "").toLowerCase().trim() !== "liquidated") {
    return resolvePrincipalBalance(advance);
  }
  const amountCents = Math.round((Number(advance.amount) || 0) * 100);
  const advanceId = String(advance.id ?? liquidation?.cash_advance_id ?? "");
  const liquidationId = String(liquidation?.id ?? "");
  const otherSettledCents = (Array.isArray(settlements) ? settlements : []).reduce(
    (sum, settlement) => {
      if (!settlement || String(settlement.id ?? "") === liquidationId) return sum;
      if (String(settlement.status || "").toLowerCase().trim() !== "liquidated") return sum;
      if (String(settlement.cash_advance_id ?? settlement.cashAdvanceId ?? "") !== advanceId) return sum;
      return sum + Math.round((Number(settlement.total_expense_amount ?? settlement.totalExpenseAmount) || 0) * 100);
    },
    0,
  );
  return Math.max(0, amountCents - otherSettledCents) / 100;
}

/**
 * Check at cent precision whether total expenses are strictly below the required advance balance.
 *
 * @param {number|string|null|undefined} expenseAmount
 * @param {number|string|null|undefined} balanceAmount
 * @returns {boolean}
 */
export function isExpenseBelowBalance(expenseAmount, balanceAmount) {
  const expense = Number(expenseAmount);
  const balance = Number(balanceAmount);
  const expenseCents = Math.round((Number.isFinite(expense) ? expense : 0) * 100);
  const balanceCents = Math.round((Number.isFinite(balance) ? balance : 0) * 100);
  return expenseCents < balanceCents;
}

/**
 * Determine whether a liquidation/cash advance is overdue past the 7-day grace period,
 * respecting explicit overdue/penalty records and terminal or paused review statuses.
 *
 * @param {{ status?: string, aging?: { isOverdue?: boolean }|null, penalties?: Array|null, dueDate?: string|Date|number|null }} [params]
 * @param {Date} [referenceDate]
 * @returns {boolean}
 */
export function isLiquidationOverdue(
  { status = "", aging = null, penalties = null, dueDate = null } = {},
  referenceDate = new Date(),
) {
  const normalizedStatus = String(status || "").toLowerCase().trim();
  if (normalizedStatus === "overdue") return true;
  if (Array.isArray(penalties) && penalties.length > 0) return true;
  if (
    TERMINAL_LIQUIDATION_STATUSES.includes(normalizedStatus) ||
    PAUSED_LIQUIDATION_STATUSES.includes(normalizedStatus)
  ) {
    return false;
  }
  if (aging?.isOverdue) return true;
  return computePenaltyDaysPastGrace(dueDate, referenceDate) > 0;
}

/**
 * Compute the 3-day employee signing deadline from a cash advance disbursement timestamp.
 *
 * @param {string|Date|number|null|undefined} grantedDateValue
 * @returns {Date|null}
 */
export function computeSigningDeadline(grantedDateValue) {
  if (!grantedDateValue) return null;
  const granted = new Date(grantedDateValue);
  if (Number.isNaN(granted.getTime())) return null;
  const due = new Date(granted);
  due.setDate(due.getDate() + CA_SIGNING_GRACE_DAYS);
  return due;
}
