// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach } from "vitest";
import { mount } from "@vue/test-utils";
import { ref } from "vue";
import LiquidationsView from "@/views/LiquidationsView.vue";

const {
  pushMock,
  mockItems,
  mockSettlements,
  mockOverdueMonetaryPenalties,
  mockAuth,
} = vi.hoisted(() => ({
  pushMock: vi.fn(),
  mockSettlements: [],
  mockOverdueMonetaryPenalties: {
    total_amount: 0,
    unpaid_total: 0,
    overdue_requests: [],
  },
  mockAuth: {
    isAdmin: false,
    user: { id: 1, name: "Employee" },
  },
  mockItems: [
    {
      id: "ca-1",
      amount: 10000,
      balance: 10250,
      status: "overdue",
      user_id: 1,
      acknowledgedAt: "2026-11-30",
      purpose: "Overdue with charges",
      date: "2026-11-01",
      dueDate: "2026-11-28",
    },
    {
      id: "ca-2",
      amount: 5000,
      balance: 5000,
      status: "signed",
      user_id: 1,
      acknowledgedAt: "2026-11-30",
      purpose: "On time advance",
      date: "2026-11-01",
      dueDate: "2026-12-20",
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
    deleteSettlement: vi.fn().mockResolvedValue(true),
    calculateAging: () => ({ isOverdue: true, daysSinceIssue: 0, penalty: 0 }),
  }),
}));

vi.mock("@/stores/receipts", () => ({
  useReceiptStore: () => ({
    categories: [],
    fetchCategories: vi.fn(),
  }),
}));

vi.mock("@/stores/penalty", () => ({
  usePenaltyStore: () => ({
    overdueMonetaryPenalties: mockOverdueMonetaryPenalties,
    paymentChannels: [],
    isLoading: false,
    hasLoaded: true,
    fetchMyPenalties: vi.fn().mockResolvedValue({}),
  }),
}));

vi.mock("@/stores/auth", () => ({
  useAuthStore: () => mockAuth,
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
    submitLiquidation: vi.fn().mockResolvedValue(true),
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
    openRevertModal: vi.fn(),
    cancelApprove: vi.fn(),
    cancelReject: vi.fn(),
    confirmApprove: vi.fn(),
    confirmReject: vi.fn(),
  }),
}));

vi.mock("vue-router", () => ({
  useRouter: () => ({
    push: pushMock,
    back: vi.fn(),
    replace: vi.fn(),
  }),
}));

function mountView() {
  return mount(LiquidationsView, {
    global: {
      stubs: {
        BaseKpiGrid: true,
        BaseUtilityToolbar: true,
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

function unsettledCharge() {
  return {
    cash_advance_id: "ca-1",
    reference_no: "CA-00001",
    days_overdue: 5,
    accrued_penalty: 250,
    paid_penalty: 0,
    unpaid_penalty: 250,
    settlement_status: "unsettled",
  };
}

describe("LiquidationsView — Settle Charges dropdown action", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mockSettlements.length = 0;
    mockOverdueMonetaryPenalties.overdue_requests = [];
    mockAuth.isAdmin = false;
  });

  it("shows Settle Charges for an owned advance with unpaid charges and redirects to Penalties with the advance id", () => {
    mockOverdueMonetaryPenalties.overdue_requests = [unsettledCharge()];
    const wrapper = mountView();

    const actions = wrapper.vm.employeeAdvanceActions(mockItems[0]);
    const settle = actions.find((a) => a.label === "Settle Charges");
    expect(settle).toBeTruthy();

    settle.handler();
    expect(pushMock).toHaveBeenCalledWith({
      name: "Penalties",
      query: { settle_cash_advance_id: "ca-1" },
    });
  });

  it("hides Settle Charges when the advance has no unpaid overdue charges", () => {
    const wrapper = mountView();

    const actions = wrapper.vm.employeeAdvanceActions(mockItems[1]);
    expect(actions.find((a) => a.label === "Settle Charges")).toBeUndefined();
  });

  it("hides Settle Charges while a settlement is pending verification", () => {
    mockOverdueMonetaryPenalties.overdue_requests = [
      { ...unsettledCharge(), settlement_status: "pending_verification" },
    ];
    const wrapper = mountView();

    const actions = wrapper.vm.employeeAdvanceActions(mockItems[0]);
    expect(actions.find((a) => a.label === "Settle Charges")).toBeUndefined();
  });

  it("shows Settle Charges in the admin liquidation actions for the admin's own overdue advance", () => {
    mockAuth.isAdmin = true;
    mockOverdueMonetaryPenalties.overdue_requests = [unsettledCharge()];
    const wrapper = mountView();

    const actions = wrapper.vm.getActions({
      rawStatus: "pending",
      status: "Pending",
      cashAdvanceId: "ca-1",
      cash_advance_id: "ca-1",
      requestorId: 1,
    });
    const settle = actions.find((a) => a.label === "Settle Charges");
    expect(settle).toBeTruthy();

    settle.handler();
    expect(pushMock).toHaveBeenCalledWith({
      name: "Penalties",
      query: { settle_cash_advance_id: "ca-1" },
    });
  });
});
