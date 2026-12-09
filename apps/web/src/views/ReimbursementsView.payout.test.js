// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach } from "vitest";
import { nextTick } from "vue";
import { mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import ReimbursementsView from "./ReimbursementsView.vue";
import { useReimbursementStore } from "@/stores/reimbursement";
import { useAuthStore } from "@/stores/auth";

vi.mock("vue-router", () => ({
  useRouter: () => ({ push: vi.fn() }),
  useRoute: () => ({ query: {} }),
}));

vi.mock("@/composables/useNotificationDeepLink", () => ({
  useNotificationDeepLink: () => ({ checkDeepLink: vi.fn() }),
}));

vi.mock("@/utils/apiFetch", () => ({
  apiFetch: vi.fn(async () => ({
    ok: true,
    json: async () => ({
      id: 42,
      user_id: 10,
      user: { id: 10, name: "Juan Dela Cruz" },
      description: "Client Travel",
      amount: 1250,
      currency: "PHP",
      status: "granted",
      submitted_at: "2026-11-20T08:00:00Z",
      receipts: [],
      payout: {
        payout_method: "Cash",
        granted_by: "Cashier Jane",
        granted_at: "2026-11-21T09:00:00Z",
        granter_signature: "data:image/png;base64,granterSig",
        employee_signature: null,
        acknowledged_at: null,
      },
    }),
  })),
}));

describe("ReimbursementsView — In-place PayoutDetailsModal signing flow", () => {
  let pinia;

  beforeEach(() => {
    pinia = createPinia();
    setActivePinia(pinia);
    vi.clearAllMocks();
  });

  it("keeps ReimbursementDetailsModal open under PayoutDetailsModal, and keeps PayoutDetailsModal open in acknowledged state after signing", async () => {
    const auth = useAuthStore();
    auth.user = { id: 10, name: "Juan Dela Cruz", role: "employee" };

    const store = useReimbursementStore();
    store.items = [
      {
        id: 42,
        user_id: 10,
        user: { id: 10, name: "Juan Dela Cruz" },
        description: "Client Travel",
        amount: 1250,
        currency: "PHP",
        status: "granted",
        submitted_at: "2026-11-20T08:00:00Z",
        receipts: [],
        payout: {
          payout_method: "Cash",
          granted_by: "Cashier Jane",
          granted_at: "2026-11-21T09:00:00Z",
          granter_signature: "data:image/png;base64,granterSig",
          employee_signature: null,
          acknowledged_at: null,
        },
      },
    ];

    vi.spyOn(store, "fetchAll").mockImplementation(async () => {});
    const ackSpy = vi
      .spyOn(store, "acknowledgePayout")
      .mockImplementation(async (id, sig) => {
        store.items = store.items.map((item) =>
          item.id === id
            ? {
                ...item,
                payout: {
                  ...item.payout,
                  acknowledged_at: "2026-11-22T10:00:00Z",
                  employee_signature: sig,
                },
              }
            : item,
        );
      });

    const wrapper = mount(ReimbursementsView, {
      global: {
        plugins: [pinia],
        stubs: {
          BaseKpiGrid: true,
          BaseUtilityToolbar: true,
          ReceiptDetailsModal: true,
          DecisionConfirmationModal: true,
          GrantPayoutModal: true,
          DeleteConfirmModal: true,
          CmsRecurringExpensesPanel: true,
          ReimbursementsTable: {
            name: "ReimbursementsTable",
            props: ["rows"],
            template:
              '<button data-testid="trigger-view" @click="$emit(\'view-details\', rows[0])">View</button>',
          },
          ReimbursementDetailsModal: {
            name: "ReimbursementDetailsModal",
            props: ["viewingRecord", "modalLoading"],
            emits: ["close", "open-payout"],
            template:
              '<div v-if="viewingRecord" data-testid="reimb-details-stub"><button data-testid="trigger-open-payout" @click="$emit(\'open-payout\', viewingRecord)">Acknowledge</button></div>',
          },
          PayoutDetailsModal: {
            name: "PayoutDetailsModal",
            props: ["record", "isAdmin", "isSubmitting"],
            emits: ["close", "acknowledge"],
            template:
              '<div v-if="record" data-testid="payout-modal-stub" :data-acknowledged="String(record.acknowledged)"><button data-testid="trigger-sign" @click="$emit(\'acknowledge\', \'data:image/png;base64,signedByEmp\')">Sign</button></div>',
          },
        },
      },
    });

    await nextTick();

    // 1. Open ReimbursementDetailsModal from table
    await wrapper.find('[data-testid="trigger-view"]').trigger("click");
    await nextTick();
    expect(wrapper.find('[data-testid="reimb-details-stub"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="payout-modal-stub"]').exists()).toBe(false);

    // 2. Click Acknowledge -> PayoutDetailsModal opens over it; details modal stays open underneath
    await wrapper.find('[data-testid="trigger-open-payout"]').trigger("click");
    await nextTick();
    expect(wrapper.find('[data-testid="reimb-details-stub"]').exists()).toBe(true);

    const payoutModal = wrapper.findComponent({ name: "PayoutDetailsModal" });
    expect(payoutModal.exists()).toBe(true);
    expect(payoutModal.props("record")).toMatchObject({
      id: 42,
      type: "reimbursement",
      typeLabel: "Reimbursement",
      acknowledged: false,
      payoutMethod: "Cash",
      grantedBy: "Cashier Jane",
    });

    // 3. Sign inside PayoutDetailsModal -> calls acknowledgePayout + fetchAll, keeps PayoutDetailsModal open in acknowledged state
    await wrapper.find('[data-testid="trigger-sign"]').trigger("click");
    await nextTick();
    await nextTick();

    expect(ackSpy).toHaveBeenCalledWith(42, "data:image/png;base64,signedByEmp");
    expect(store.fetchAll).toHaveBeenCalledTimes(2); // initial mount + post-acknowledge refresh

    const updatedPayoutModal = wrapper.find('[data-testid="payout-modal-stub"]');
    expect(updatedPayoutModal.exists()).toBe(true);
    expect(updatedPayoutModal.attributes("data-acknowledged")).toBe("true");

    // Details modal underneath reflects the acknowledged payout when the user returns to it.
    const detailsModal = wrapper.findComponent({ name: "ReimbursementDetailsModal" });
    expect(detailsModal.props("viewingRecord")?.payout?.acknowledged_at).toBe("2026-11-22T10:00:00Z");
  });

  it("opens DisputePayoutModal when Funds Not Received is emitted from PayoutDetailsModal in ReimbursementsView", async () => {
    const auth = useAuthStore();
    auth.user = { id: 10, name: "Juan Dela Cruz", role: "employee" };

    const store = useReimbursementStore();
    store.items = [
      {
        id: 42,
        user_id: 10,
        user: { id: 10, name: "Juan Dela Cruz" },
        description: "Client Travel",
        amount: 1250,
        currency: "PHP",
        status: "granted",
        submitted_at: "2026-11-20T08:00:00Z",
        receipts: [],
        payout: {
          id: 88,
          status: "disbursed",
          payout_method: "Bank Transfer",
          amount: "1250.00",
          granted_by: "Cashier Jane",
          granted_at: "2026-11-21T09:00:00Z",
          granter_signature: "data:image/png;base64,granterSig",
          employee_signature: null,
          acknowledged_at: null,
        },
      },
    ];
    vi.spyOn(store, "fetchAll").mockImplementation(async () => {});

    const wrapper = mount(ReimbursementsView, {
      global: {
        plugins: [pinia],
        stubs: {
          BaseKpiGrid: true,
          BaseUtilityToolbar: true,
          ReceiptDetailsModal: true,
          DecisionConfirmationModal: true,
          GrantPayoutModal: true,
          DeleteConfirmModal: true,
          CmsRecurringExpensesPanel: true,
          PayoutDisputeReviewModal: true,
          ReimbursementsTable: {
            name: "ReimbursementsTable",
            props: ["rows"],
            template:
              '<button data-testid="trigger-view" @click="$emit(\'view-details\', rows[0])">View</button>',
          },
          ReimbursementDetailsModal: {
            name: "ReimbursementDetailsModal",
            props: ["viewingRecord", "modalLoading"],
            emits: ["close", "open-payout"],
            template:
              '<div v-if="viewingRecord"><button data-testid="trigger-open-payout" @click="$emit(\'open-payout\', viewingRecord)">View Payout</button></div>',
          },
          PayoutDetailsModal: {
            name: "PayoutDetailsModal",
            props: ["record", "isAdmin", "isSubmitting"],
            emits: ["close", "open-dispute"],
            template:
              '<div v-if="record"><button data-testid="trigger-open-dispute" @click="$emit(\'open-dispute\', record)">Funds Not Received</button></div>',
          },
          DisputePayoutModal: {
            name: "DisputePayoutModal",
            props: ["isOpen", "record"],
            template:
              '<div v-if="isOpen" data-testid="dispute-modal-stub">{{ record?.id }}</div>',
          },
        },
      },
    });

    await nextTick();
    await wrapper.find('[data-testid="trigger-view"]').trigger("click");
    await nextTick();
    await wrapper.find('[data-testid="trigger-open-payout"]').trigger("click");
    await nextTick();
    await wrapper.find('[data-testid="trigger-open-dispute"]').trigger("click");
    await nextTick();

    const disputeModal = wrapper.find('[data-testid="dispute-modal-stub"]');
    expect(disputeModal.exists()).toBe(true);
    expect(disputeModal.text()).toContain("42");
  });

  it("opens DecisionConfirmationModal and calls store.revertPayoutToDisbursed when revert-to-disbursed is emitted", async () => {
    const auth = useAuthStore();
    auth.user = { id: 1, name: "Finance Admin", role: "admin", is_admin: true };

    const store = useReimbursementStore();
    store.items = [
      {
        id: 42,
        user_id: 10,
        user: { id: 10, name: "Juan Dela Cruz" },
        description: "Client Travel",
        amount: 1250,
        currency: "PHP",
        status: "granted",
        submitted_at: "2026-11-20T08:00:00Z",
        receipts: [],
        payout: {
          id: 88,
          status: "confirmed",
          payout_method: "Bank Transfer",
          amount: "1250.00",
          granted_by: "Cashier Jane",
          granted_at: "2026-11-21T09:00:00Z",
          confirmed_at: "2026-11-22T09:00:00Z",
          acknowledged_at: "2026-11-22T09:00:00Z",
          latest_resolved_dispute: { id: 5, status: "resolved_confirmed" },
        },
      },
    ];
    vi.spyOn(store, "fetchAll").mockImplementation(async () => {});
    const revertSpy = vi
      .spyOn(store, "revertPayoutToDisbursed")
      .mockResolvedValue({ id: 88, status: "disbursed" });

    const wrapper = mount(ReimbursementsView, {
      global: {
        plugins: [pinia],
        stubs: {
          BaseKpiGrid: true,
          BaseUtilityToolbar: true,
          ReceiptDetailsModal: true,
          GrantPayoutModal: true,
          DeleteConfirmModal: true,
          CmsRecurringExpensesPanel: true,
          DisputePayoutModal: true,
          PayoutDisputeReviewModal: true,
          ReimbursementsTable: {
            name: "ReimbursementsTable",
            props: ["rows"],
            template:
              '<button data-testid="trigger-view" @click="$emit(\'view-details\', rows[0])">View</button>',
          },
          ReimbursementDetailsModal: {
            name: "ReimbursementDetailsModal",
            props: ["viewingRecord", "modalLoading"],
            emits: ["close", "open-payout"],
            template:
              '<div v-if="viewingRecord"><button data-testid="trigger-open-payout" @click="$emit(\'open-payout\', viewingRecord)">View Payout</button></div>',
          },
          PayoutDetailsModal: {
            name: "PayoutDetailsModal",
            props: ["record", "isAdmin", "isSubmitting"],
            emits: ["close", "revert-to-disbursed"],
            template:
              '<div v-if="record"><button data-testid="trigger-revert-payout" @click="$emit(\'revert-to-disbursed\', record)">Revert to Disbursed</button></div>',
          },
          DecisionConfirmationModal: {
            name: "DecisionConfirmationModal",
            props: ["isOpen", "mode", "zIndexClass", "comment", "password"],
            emits: ["update:comment", "update:password", "confirm", "close"],
            template:
              '<div v-if="isOpen" data-testid="revert-payout-decision-stub" :data-mode="mode" :data-z="zIndexClass"><button data-testid="confirm-revert-payout-btn" @click="$emit(\'update:comment\', \'Bank returned transfer after dispute closed.\'); $emit(\'update:password\', \'secret123\'); $emit(\'confirm\')">Confirm</button></div>',
          },
        },
      },
    });

    await nextTick();
    await wrapper.find('[data-testid="trigger-view"]').trigger("click");
    await nextTick();
    await wrapper.find('[data-testid="trigger-open-payout"]').trigger("click");
    await nextTick();
    await wrapper.find('[data-testid="trigger-revert-payout"]').trigger("click");
    await nextTick();

    const confirmModal = wrapper.find('[data-testid="revert-payout-decision-stub"]');
    expect(confirmModal.exists()).toBe(true);
    expect(confirmModal.attributes("data-mode")).toBe("revert");
    expect(confirmModal.attributes("data-z")).toBe("z-[60]");

    await wrapper.find('[data-testid="confirm-revert-payout-btn"]').trigger("click");
    await nextTick();
    await nextTick();

    expect(revertSpy).toHaveBeenCalledWith(42, {
      reason: "Bank returned transfer after dispute closed.",
      password: "secret123",
    });
  });
});
