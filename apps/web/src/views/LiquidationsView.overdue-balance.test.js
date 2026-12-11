// @vitest-environment happy-dom
import { describe, it, expect, beforeEach, vi } from "vitest";
import { mount } from "@vue/test-utils";
import { ref } from "vue";
import LiquidationsView from "@/views/LiquidationsView.vue";

const { mockItems, mockSettlements } = vi.hoisted(() => ({
  mockItems: [
    {
      id: 19,
      userId: "user-1",
      amount: 10000,
      balance: 10250,
      outstanding_balance: 10250,
      status: "overdue",
      acknowledgedAt: "2026-11-01",
      purpose: "Overdue Onsite",
      date: "2026-11-01",
      dueDate: "2026-11-08",
      penalties: [
        { days_overdue: 1, penalty_amount: 50 },
        { days_overdue: 2, penalty_amount: 50 },
        { days_overdue: 3, penalty_amount: 50 },
        { days_overdue: 4, penalty_amount: 50 },
        { days_overdue: 5, penalty_amount: 50 },
      ],
    },
  ],
  mockSettlements: [
    {
      id: 7,
      cash_advance_id: 19,
      user_id: "user-1",
      status: "pending",
      total_expense_amount: 10000,
      outstanding_balance: 10250,
      cash_advance: {
        id: 19,
        amount: 10000,
        outstanding_balance: 10250,
        status: "overdue",
        expected_liquidation_date: "2026-11-08",
        penalties: [
          { days_overdue: 1, penalty_amount: 50 },
          { days_overdue: 2, penalty_amount: 50 },
          { days_overdue: 3, penalty_amount: 50 },
          { days_overdue: 4, penalty_amount: 50 },
          { days_overdue: 5, penalty_amount: 50 },
        ],
      },
      audit_trail: [
        {
          id: "liq-audit-7",
          action_type: "LIQUIDATION_SUBMITTED",
          label: "Submitted",
          actor_name: "Employee",
          created_at: "2026-11-05T10:00:00Z",
        },
      ],
      receipts: [
        {
          id: 101,
          vendor_name: "Jollibee",
          total_amount: 10000,
          vat_amount: 1071.43,
          transaction_date: "2026-11-05",
          status: "approved",
        },
      ],
      user: { id: "user-1", name: "Employee" },
    },
  ],
}));

vi.mock("@/stores/cashAdvance", () => ({
  useCashAdvanceStore: () => ({
    items: mockItems,
    isLoading: false,
    fetchAll: vi.fn(),
  }),
}));

vi.mock("@/stores/liquidation", () => ({
  useLiquidationStore: () => ({
    settlements: mockSettlements,
    isLoading: false,
    fetchSettlements: vi.fn(),
    deleteSettlement: vi.fn(),
    calculateAging: () => ({ isOverdue: true, daysOverdue: 5, penalty: 250 }),
  }),
}));

vi.mock("@/stores/receipts", () => ({
  useReceiptStore: () => ({ categories: [], fetchCategories: vi.fn() }),
}));

vi.mock("@/stores/penalty", () => ({
  usePenaltyStore: () => ({
    overdueMonetaryPenalties: { total_amount: 0, records: [] },
    isLoading: false,
    hasLoaded: true,
    fetchMyPenalties: vi.fn().mockResolvedValue({}),
  }),
}));

vi.mock("@/stores/auth", () => ({
  useAuthStore: () => ({
    isAdmin: true,
    user: { id: "admin-1", name: "Admin" },
  }),
}));

vi.mock("@/composables/useToast", () => ({
  useToast: () => ({ addToast: vi.fn() }),
}));

vi.mock("@/composables/useUnsavedChanges", () => ({
  useUnsavedChanges: () => ({
    showConfirmModal: ref(false),
    handleConfirmLeave: vi.fn(),
    handleCancelLeave: vi.fn(),
    dismissWithConfirm: (cb) => cb(),
  }),
}));

vi.mock("@/composables/liquidations/useLiquidationSubmit", () => ({
  useLiquidationSubmit: () => ({
    submitting: ref(false),
    submitLiquidation: vi.fn(),
  }),
}));

vi.mock("@/composables/liquidations/useLiquidationForwarding", () => ({
  useLiquidationForwarding: () => ({
    forwardOverpaymentToReimbursement: vi.fn(),
  }),
}));

vi.mock("@/composables/liquidations/useLiquidationDecisions", () => ({
  useLiquidationDecisions: () => ({
    approvingId: ref(null),
    rejectingId: ref(null),
    revisionAction: ref(null),
    confirmPassword: ref(""),
    rejectionComment: ref(""),
    isReviewSubmitting: ref(false),
    openApproveModal: vi.fn(),
    openRejectModal: vi.fn(),
    cancelApprove: vi.fn(),
    cancelReject: vi.fn(),
    confirmApprove: vi.fn(),
    confirmReject: vi.fn(),
  }),
}));

vi.mock("vue-router", () => ({
  useRouter: () => ({ push: vi.fn(), back: vi.fn(), replace: vi.fn() }),
}));

describe("LiquidationsView — Principal-only balance & status (penalty excluded)", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  function mountView() {
    return mount(LiquidationsView, {
      global: {
        stubs: {
          BaseKpiGrid: true,
          BaseUtilityToolbar: true,
          LiquidationTable: true,
          LiquidationReviewModal: true,
          LiquidationReceiptModal: true,
          DecisionConfirmationModal: true,
          DeleteConfirmModal: true,
          BaseModal: true,
          LiquidationSettlementForm: true,
        },
      },
    });
  }

  it("treats receipts equal to requested amount (10,000) as Liquidated; penalty-inclusive 10,250 is overpayment", () => {
    const wrapper = mountView();
    const row = wrapper.vm.sourceCases[0];

    expect(row.cashAdvanceAmount).toBe(10000);
    // Principal-only: 10,250 mixed − 250 unpaid penalty. Penalty settles separately.
    expect(row.outstandingBalance).toBe(10000);
    expect(row.penaltiesTotal).toBe(250);
    expect(row.penaltiesUnpaidTotal).toBe(250);
    expect(wrapper.vm.calculateLiquidationStatus(row, 9999)).toBe("Overdue");
    expect(wrapper.vm.calculateLiquidationStatus(row, 10000)).toBe("Liquidated");
    expect(wrapper.vm.calculateLiquidationStatus(row, 10250)).toBe("Overpayment");
    expect(wrapper.vm.calculateLiquidationStatus(row, 12500)).toBe("Overpayment");
  });

  it("computes variance and overpaymentAmount in composer using principal-only balance", () => {
    const wrapper = mountView();
    wrapper.vm.selectAdvance(mockItems[0]);

    // 10,000 principal - 10,000 receipts = 0; the 250 penalty is not owed via receipts
    expect(wrapper.vm.variance).toBe(0);
    expect(wrapper.vm.liquidationOutstandingBalance).toBe(0);
    expect(wrapper.vm.overpaymentAmount).toBe(0);
    expect(wrapper.vm.liquidationStatus).toBe("Liquidated");
  });

  it("recomputes overpayment from the submission-time principal when reopening a liquidated liquidation (balance already 0)", () => {
    const advance = {
      id: 20,
      userId: "user-1",
      amount: 5500,
      balance: 0,
      outstanding_balance: 0,
      status: "liquidated",
      acknowledgedAt: "2026-12-04",
      purpose: "[Prod Seed] Unsigned Overdue Cash Advance #1",
      date: "2026-12-04",
      dueDate: "2026-12-22",
      penalties: [],
    };
    const settlement = {
      id: 21,
      cash_advance_id: 20,
      user_id: "user-1",
      status: "liquidated",
      total_expense_amount: 6000,
      outstanding_balance: 0,
      overpayment_amount: 500,
      cash_advance: {
        id: 20,
        amount: 5500,
        outstanding_balance: 0,
        status: "liquidated",
        expected_liquidation_date: "2026-12-22",
        penalties: [],
      },
      receipts: [
        {
          id: 102,
          vendor_name: "Store",
          total_amount: 6000,
          vat_amount: 0,
          transaction_date: "2026-12-10",
          status: "approved",
        },
      ],
      user: { id: "user-1", name: "Employee" },
    };
    mockItems.push(advance);
    mockSettlements.push(settlement);
    try {
      const wrapper = mountView();
      wrapper.vm.selectAdvance(advance);

      // Live balance is 0 post-audit; snapshot principal is the ₱5,500 advance,
      // so the ₱6,000 receipt yields a ₱500 overpayment — not ₱6,000.
      expect(wrapper.vm.currentAdvanceBalance).toBe(5500);
      expect(wrapper.vm.variance).toBe(-500);
      expect(wrapper.vm.overpaymentAmount).toBe(500);
      expect(wrapper.vm.liquidationOutstandingBalance).toBe(0);
    } finally {
      mockItems.splice(mockItems.indexOf(advance), 1);
      mockSettlements.splice(mockSettlements.indexOf(settlement), 1);
    }
  });

  it("preserves audit_trail on mapped sourceCases rows for LiquidationReviewModal", () => {
    const wrapper = mountView();
    const row = wrapper.vm.sourceCases[0];
    expect(row.audit_trail).toHaveLength(1);
    expect(row.audit_trail[0].id).toBe("liq-audit-7");
  });
});
