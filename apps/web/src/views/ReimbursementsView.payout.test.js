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

  it("closes ReimbursementDetailsModal, opens PayoutDetailsModal, and keeps PayoutDetailsModal open in acknowledged state after signing", async () => {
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

    // 2. Click Acknowledge -> closes ReimbursementDetailsModal, opens PayoutDetailsModal
    await wrapper.find('[data-testid="trigger-open-payout"]').trigger("click");
    await nextTick();
    expect(wrapper.find('[data-testid="reimb-details-stub"]').exists()).toBe(false);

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
  });
});
