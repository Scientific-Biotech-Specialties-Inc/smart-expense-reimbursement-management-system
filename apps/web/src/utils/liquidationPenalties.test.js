import { describe, it, expect } from "vitest";
import {
  CA_SIGNING_GRACE_DAYS,
  MAX_PENALTY_DAYS,
  MAX_PENALTY_PHP,
  computeCappedPenalty,
  computeSigningDeadline,
  resolveAdvanceBalance,
  resolveUnpaidPenalty,
  resolvePrincipalBalance,
  resolveLiquidationPrincipalBalance,
  isExpenseBelowBalance,
  isLiquidationOverdue,
} from "./liquidationPenalties";

describe("liquidationPenalties balance helpers", () => {
  it("resolves balance -> outstanding_balance -> amount in precedence order", () => {
    expect(resolveAdvanceBalance(null)).toBe(0);
    expect(resolveAdvanceBalance({ balance: 5150, outstanding_balance: 5100, amount: 5000 })).toBe(5150);
    expect(resolveAdvanceBalance({ outstanding_balance: 5100, amount: 5000 })).toBe(5100);
    expect(resolveAdvanceBalance({ amount: 5000 })).toBe(5000);
    expect(resolveAdvanceBalance({ balance: "invalid" })).toBe(0);
  });

  it("excludes unpaid overdue penalties from the principal balance receipts must cover", () => {
    const penalties = Array.from({ length: 10 }, (_, i) => ({
      days_overdue: i + 1,
      penalty_amount: 50,
    }));

    // Screenshot case: 9,500 principal + 500 penalty folded into outstanding 10,000
    expect(resolveUnpaidPenalty({ outstanding_balance: 10000, penalties })).toBe(500);
    expect(resolvePrincipalBalance({ outstanding_balance: 10000, penalties })).toBe(9500);

    // Backend aggregate fields win over records
    expect(
      resolveUnpaidPenalty({
        outstanding_balance: 9800,
        penalties_total: 500,
        penalties_paid_total: 200,
        penalties_unpaid_total: 300,
      }),
    ).toBe(300);
    expect(
      resolvePrincipalBalance({
        outstanding_balance: 9800,
        penalties_total: 500,
        penalties_paid_total: 200,
        penalties_unpaid_total: 300,
      }),
    ).toBe(9500);

    // Fully paid penalty leaves the principal untouched
    expect(
      resolvePrincipalBalance({
        outstanding_balance: 9500,
        penalties_total: 500,
        penalties_paid_total: 500,
      }),
    ).toBe(9500);

    expect(resolveUnpaidPenalty(null)).toBe(0);
    expect(resolvePrincipalBalance({ amount: 5000 })).toBe(5000);
  });

  it("resolves submission-time principal for a liquidated liquidation whose live balance is already 0", () => {
    const advance = { id: 5, amount: 5500, balance: 0, outstanding_balance: 0 };
    const liquidation = { id: 21, cash_advance_id: 5, status: "liquidated", total_expense_amount: 6000 };

    // Prod screenshot case: live balance zeroed by audit approval must not
    // collapse the snapshot principal (overpayment would become the full 6,000).
    expect(resolveLiquidationPrincipalBalance(advance, liquidation, [liquidation])).toBe(5500);

    // Other liquidations already settled against the same advance reduce the snapshot.
    const other = { id: 20, cash_advance_id: 5, status: "liquidated", total_expense_amount: 2000 };
    expect(resolveLiquidationPrincipalBalance(advance, liquidation, [liquidation, other])).toBe(3500);

    // Unrelated advances and non-liquidated settlements do not reduce it.
    const unrelated = { id: 22, cash_advance_id: 99, status: "liquidated", total_expense_amount: 9999 };
    const pending = { id: 23, cash_advance_id: 5, status: "pending", total_expense_amount: 9999 };
    expect(resolveLiquidationPrincipalBalance(advance, liquidation, [liquidation, unrelated, pending])).toBe(5500);
  });

  it("delegates to the live principal balance for non-liquidated liquidations", () => {
    const penalties = Array.from({ length: 5 }, (_, i) => ({ days_overdue: i + 1, penalty_amount: 50 }));
    const advance = { id: 19, amount: 10000, balance: 10250, outstanding_balance: 10250, penalties };
    const pending = { id: 7, cash_advance_id: 19, status: "pending", total_expense_amount: 10000 };

    expect(resolveLiquidationPrincipalBalance(advance, pending, [pending])).toBe(10000);
    expect(resolveLiquidationPrincipalBalance(advance, null, [])).toBe(10000);
    expect(resolveLiquidationPrincipalBalance(null, null, [])).toBe(0);
  });

  it("compares total expenses against balance at cent precision", () => {
    expect(isExpenseBelowBalance(4999.99, 5000)).toBe(true);
    expect(isExpenseBelowBalance(5000, 5000)).toBe(false);
    expect(isExpenseBelowBalance(5250, 5000)).toBe(false);
    expect(isExpenseBelowBalance(100.1 + 200.2, 300.3)).toBe(false);
    expect(isExpenseBelowBalance(5000, 5150)).toBe(true);
  });

  it("evaluates overdue status past the 7-day grace period while respecting terminal and paused statuses", () => {
    const refDate = new Date("2026-10-21T00:00:00Z");

    expect(isLiquidationOverdue({ status: "overdue", dueDate: "2026-10-25" }, refDate)).toBe(true);
    expect(isLiquidationOverdue({ status: "liquidated", penalties: [{ penalty_amount: 50 }], dueDate: "2026-10-25" }, refDate)).toBe(true);
    expect(isLiquidationOverdue({ status: "disbursed", aging: { isOverdue: true }, dueDate: "2026-10-25" }, refDate)).toBe(true);

    // Grace period (7 days past due) vs penalty day (8 days past due)
    expect(isLiquidationOverdue({ status: "disbursed", dueDate: "2026-10-14" }, refDate)).toBe(false);
    expect(isLiquidationOverdue({ status: "disbursed", dueDate: "2026-10-13" }, refDate)).toBe(true);

    // Terminal & paused statuses without explicit overdue/penalties never trigger overdue
    for (const status of ["liquidated", "settled", "rejected", "pending", "under-review", "approved"]) {
      expect(isLiquidationOverdue({ status, dueDate: "2026-10-01" }, refDate)).toBe(false);
    }
  });

  it("computes 3-day cash advance signing deadline from granted date and returns null for invalid input", () => {
    expect(CA_SIGNING_GRACE_DAYS).toBe(3);
    expect(computeSigningDeadline(null)).toBeNull();
    expect(computeSigningDeadline("not-a-date")).toBeNull();

    const deadline = computeSigningDeadline("2026-11-23T08:00:00Z");
    expect(deadline).toBeInstanceOf(Date);
    expect(deadline.getUTCFullYear()).toBe(2026);
    expect(deadline.getUTCMonth()).toBe(10); // November
    expect(deadline.getUTCDate()).toBe(26);
  });

  it("caps daily overdue penalty at PHP 500 (10 days) for prolonged overdue advances", () => {
    expect(MAX_PENALTY_DAYS).toBe(10);
    expect(MAX_PENALTY_PHP).toBe(500);
    expect(computeCappedPenalty(0)).toBe(0);
    expect(computeCappedPenalty(-3)).toBe(0);
    expect(computeCappedPenalty(4)).toBe(200);
    expect(computeCappedPenalty(10)).toBe(500);
    expect(computeCappedPenalty(35)).toBe(500);
  });
});
