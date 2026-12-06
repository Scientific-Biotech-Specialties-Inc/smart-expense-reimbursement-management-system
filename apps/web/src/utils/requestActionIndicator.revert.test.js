// @vitest-environment happy-dom
import { describe, it, expect } from "vitest";
import { canAdminRevertRequest } from "./requestActionIndicator";

describe("canAdminRevertRequest", () => {
  it("allows non-owner admins to revert eligible reimbursement statuses without payout", () => {
    const ctx = { isAdmin: true, currentUserId: 99 };

    expect(canAdminRevertRequest({ id: 1, user_id: 10, displayStatus: "approved" }, "reimbursement", ctx)).toBe(true);
    expect(canAdminRevertRequest({ id: 2, user_id: 10, displayStatus: "revise" }, "reimbursement", ctx)).toBe(true);
    expect(canAdminRevertRequest({ id: 3, user_id: 10, displayStatus: "rejected" }, "reimbursement", ctx)).toBe(true);

    expect(canAdminRevertRequest({ id: 4, user_id: 10, displayStatus: "pending" }, "reimbursement", ctx)).toBe(false);
    expect(canAdminRevertRequest({ id: 5, user_id: 10, displayStatus: "granted", payout: { id: 1 } }, "reimbursement", ctx)).toBe(false);
    expect(canAdminRevertRequest({ id: 6, user_id: 10, displayStatus: "approved", payout: { id: 2 } }, "reimbursement", ctx)).toBe(false);
    expect(canAdminRevertRequest({ id: 7, user_id: 99, displayStatus: "rejected" }, "reimbursement", ctx)).toBe(false);
    expect(canAdminRevertRequest({ id: 8, user_id: 10, displayStatus: "approved" }, "reimbursement", { isAdmin: false, currentUserId: 10 })).toBe(false);
  });

  it("allows non-owner admins to revert eligible cash advance statuses prior to disbursement", () => {
    const ctx = { isAdmin: true, currentUserId: 99 };

    expect(canAdminRevertRequest({ id: 1, userId: 10, status: "approved" }, "cash_advance", ctx)).toBe(true);
    expect(canAdminRevertRequest({ id: 2, userId: 10, status: "revise" }, "cash_advance", ctx)).toBe(true);
    expect(canAdminRevertRequest({ id: 3, userId: 10, status: "rejected" }, "cash_advance", ctx)).toBe(true);

    expect(canAdminRevertRequest({ id: 4, userId: 10, status: "disbursed" }, "cash_advance", ctx)).toBe(false);
    expect(canAdminRevertRequest({ id: 5, userId: 10, status: "approved", disbursement: { id: 1 } }, "cash_advance", ctx)).toBe(false);
    expect(canAdminRevertRequest({ id: 6, userId: 99, status: "approved" }, "cash_advance", ctx)).toBe(false);
  });

  it("allows non-owner admins to revert revise, rejected, and liquidated liquidations using rawStatus", () => {
    const ctx = { isAdmin: true, currentUserId: 99 };

    expect(canAdminRevertRequest({ id: "LIQ-001", requestorId: 10, rawStatus: "revise", status: "Overdue" }, "liquidation", ctx)).toBe(true);
    expect(canAdminRevertRequest({ id: "LIQ-002", requestorId: 10, rawStatus: "rejected", status: "Rejected" }, "liquidation", ctx)).toBe(true);
    expect(canAdminRevertRequest({ id: "LIQ-003", requestorId: 10, rawStatus: "liquidated", status: "Liquidated" }, "liquidation", ctx)).toBe(true);

    expect(canAdminRevertRequest({ id: "LIQ-004", requestorId: 10, rawStatus: "pending", status: "Pending" }, "liquidation", ctx)).toBe(false);
    expect(canAdminRevertRequest({ id: "LIQ-005", requestorId: 99, rawStatus: "liquidated", status: "Liquidated" }, "liquidation", ctx)).toBe(false);
  });
});
