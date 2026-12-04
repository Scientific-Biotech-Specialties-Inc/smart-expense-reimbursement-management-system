// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach } from "vitest";
import { nextTick } from "vue";
import { mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import CashAdvancesView from "./CashAdvancesView.vue";
import { useCashAdvanceStore } from "@/stores/cashAdvance";
import { useAuthStore } from "@/stores/auth";

vi.mock("vue-router", () => ({
  useRouter: () => ({ push: vi.fn() }),
  useRoute: () => ({ query: {} }),
}));

vi.mock("@/composables/useNotificationDeepLink", () => ({
  useNotificationDeepLink: () => ({ checkDeepLink: vi.fn() }),
}));

describe("CashAdvancesView — In-place PayoutDetailsModal signing flow", () => {
  let pinia;

  beforeEach(() => {
    pinia = createPinia();
    setActivePinia(pinia);
    vi.clearAllMocks();
  });

  it("closes CashAdvanceDetailsModal, opens PayoutDetailsModal, and keeps PayoutDetailsModal open in acknowledged state after signing", async () => {
    const auth = useAuthStore();
    auth.user = { id: 10, name: "Juan Dela Cruz", role: "employee" };

    const store = useCashAdvanceStore();
    store.items = [
      {
        id: 42,
        userId: 10,
        user_id: 10,
        user: "Juan Dela Cruz",
        purpose: "Field Audit Travel",
        amount: 5000,
        outstanding: 5000,
        status: "disbursed",
        requested: "2026-11-20",
        dueDate: "2026-11-30",
        acknowledgedAt: null,
        signatureImage: null,
        payout: {
          payout_method: "Cash",
          granted_by: "Cashier Jane",
          granted_at: "2026-11-21T09:00:00Z",
          granter_signature: "data:image/png;base64,granterSig",
        },
      },
    ];

    vi.spyOn(store, "fetchAll").mockImplementation(async () => {});
    const ackSpy = vi
      .spyOn(store, "acknowledgeRequest")
      .mockImplementation(async (id, sig) => {
        store.items = store.items.map((item) =>
          item.id === id
            ? {
                ...item,
                status: "signed",
                acknowledgedAt: "2026-11-22T10:00:00Z",
                signatureImage: sig,
                payout: {
                  ...item.payout,
                  acknowledged_at: "2026-11-22T10:00:00Z",
                  employee_signature: sig,
                },
              }
            : item,
        );
      });

    const wrapper = mount(CashAdvancesView, {
      global: {
        plugins: [pinia],
        stubs: {
          BaseKpiGrid: true,
          BaseUtilityToolbar: true,
          DeleteConfirmModal: true,
          CashAdvanceTable: {
            name: "CashAdvanceTable",
            props: ["rows"],
            template:
              '<button data-testid="trigger-view" @click="$emit(\'view\', rows[0])">View</button>',
          },
          CashAdvanceDetailsModal: {
            name: "CashAdvanceDetailsModal",
            props: ["isOpen", "record"],
            emits: ["close", "open-payout"],
            template:
              '<div v-if="isOpen" data-testid="ca-details-stub"><button data-testid="trigger-open-payout" @click="$emit(\'open-payout\', record)">Acknowledge</button></div>',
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

    // 1. Open CashAdvanceDetailsModal from table
    await wrapper.find('[data-testid="trigger-view"]').trigger("click");
    expect(wrapper.find('[data-testid="ca-details-stub"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="payout-modal-stub"]').exists()).toBe(false);

    // 2. Click Acknowledge -> closes CashAdvanceDetailsModal, opens PayoutDetailsModal
    await wrapper.find('[data-testid="trigger-open-payout"]').trigger("click");
    expect(wrapper.find('[data-testid="ca-details-stub"]').exists()).toBe(false);

    const payoutModal = wrapper.findComponent({ name: "PayoutDetailsModal" });
    expect(payoutModal.exists()).toBe(true);
    expect(payoutModal.props("record")).toMatchObject({
      id: 42,
      type: "cash_advance",
      typeLabel: "Cash Advance",
      acknowledged: false,
      payoutMethod: "Cash",
      grantedBy: "Cashier Jane",
    });

    // 3. Sign inside PayoutDetailsModal -> calls acknowledgeRequest + fetchAll, keeps PayoutDetailsModal open in acknowledged state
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
