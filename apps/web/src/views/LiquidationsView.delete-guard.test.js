// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import { ref, nextTick } from "vue";
import LiquidationsView from "@/views/LiquidationsView.vue";
import DeleteConfirmModal from "@/components/base/DeleteConfirmModal.vue";

const { deleteSettlementMock, fetchSettlementsMock, addToastMock } = vi.hoisted(() => ({
  deleteSettlementMock: vi.fn(),
  fetchSettlementsMock: vi.fn().mockResolvedValue(undefined),
  addToastMock: vi.fn(),
}));

vi.mock("@/stores/cashAdvance", () => ({
  useCashAdvanceStore: () => ({
    items: [],
    isLoading: false,
    fetchAll: vi.fn().mockResolvedValue(undefined),
  }),
}));

vi.mock("@/stores/liquidation", () => ({
  useLiquidationStore: () => ({
    settlements: [
      {
        id: 8,
        cash_advance_id: "ca-1",
        user_id: "user-1",
        status: "pending",
        total_expense_amount: 321,
      },
    ],
    isLoading: false,
    fetchSettlements: fetchSettlementsMock,
    deleteSettlement: deleteSettlementMock,
    calculateAging: () => ({ isOverdue: false }),
  }),
}));

vi.mock("@/stores/receipts", () => ({
  useReceiptStore: () => ({
    categories: [],
    fetchCategories: vi.fn().mockResolvedValue(undefined),
  }),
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
    isAdmin: false,
    user: { id: "user-1", name: "Employee", email: "employee@example.com" },
  }),
}));

vi.mock("@/composables/useToast", () => ({
  useToast: () => ({
    addToast: addToastMock,
  }),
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

vi.mock("@/composables/useCurrencyRates", () => ({
  useCurrencyRates: () => ({
    rates: ref({ PHP: 1 }),
    fetchRates: vi.fn().mockResolvedValue(undefined),
    convertToPhp: (amount) => Number(amount) || 0,
  }),
  useReceiptCurrencyWatcher: vi.fn(),
}));

vi.mock("vue-router", () => ({
  useRouter: () => ({
    push: vi.fn(),
    back: vi.fn(),
    replace: vi.fn(),
  }),
}));

describe("LiquidationsView — Delete Concurrency Guard", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  function mountView() {
    return mount(LiquidationsView, {
      global: {
        stubs: {
          BaseKpiGrid: true,
          BaseUtilityToolbar: true,
          BaseToggleSwitch: true,
          BasePagination: true,
          LiquidationTable: true,
          LiquidationReviewModal: true,
          LiquidationReceiptModal: true,
          LiquidationSettlementForm: true,
          DecisionConfirmationModal: true,
          ConfirmModal: true,
          BaseModal: {
            name: "BaseModal",
            props: ["isOpen"],
            template: "<div v-if='isOpen'><slot /></div>",
          },
        },
      },
    });
  }

  it("binds loading state to DeleteConfirmModal and ignores rapid repeated delete confirmations", async () => {
    let resolveDelete;
    deleteSettlementMock.mockImplementation(
      () => new Promise((resolve) => { resolveDelete = resolve; }),
    );

    const wrapper = mountView();
    await flushPromises();

    // Open delete modal for liquidation #8
    wrapper.vm.handleDeleteLiquidationForRow({ id: 8 });
    await nextTick();

    const modal = wrapper.findComponent(DeleteConfirmModal);
    expect(modal.exists()).toBe(true);
    expect(modal.props("modelValue")).toBe(true);
    expect(modal.props("loading")).toBe(false);

    // Emit confirm twice rapidly while the first delete is still in flight
    modal.vm.$emit("confirm", "password");
    await nextTick();

    expect(modal.props("loading")).toBe(true);

    modal.vm.$emit("confirm", "password");
    await nextTick();

    expect(deleteSettlementMock).toHaveBeenCalledTimes(1);
    expect(deleteSettlementMock).toHaveBeenCalledWith(8, "password");

    // Resolve the in-flight delete
    resolveDelete(true);
    await flushPromises();

    expect(modal.props("loading")).toBe(false);
    expect(modal.props("modelValue")).toBe(false);
  });
});
