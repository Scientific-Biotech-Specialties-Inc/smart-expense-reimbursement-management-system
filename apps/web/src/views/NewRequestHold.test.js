// @vitest-environment happy-dom
import { describe, it, expect, beforeEach, vi } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import ReimbursementsView from "@/views/ReimbursementsView.vue";
import CashAdvancesView from "@/views/CashAdvancesView.vue";
import { useAuthStore } from "@/stores/auth";

const pushMock = vi.fn();
const addToastMock = vi.fn();
const apiFetchMock = vi.fn();

vi.mock("vue-router", () => ({
  useRoute: () => ({ query: {} }),
  useRouter: () => ({ push: pushMock, replace: vi.fn() }),
}));

vi.mock("@/composables/useToast", () => ({
  useToast: () => ({ addToast: addToastMock }),
}));

vi.mock("@/utils/apiFetch", () => ({
  apiFetch: (...args) => apiFetchMock(...args),
}));

function mockApi({ isPenalized }) {
  apiFetchMock.mockImplementation(async (url) => {
    if (url === "/api/serms/penalties/me") {
      return {
        ok: true,
        json: async () => ({
          data: {
            active_strikes_count: isPenalized ? 2 : 0,
            standing: isPenalized ? "penalized" : "clear",
            is_penalized: isPenalized,
            active_strikes: [],
            history_strikes: [],
            overdue_monetary_penalties: { total_amount: 0, records: [] },
          },
        }),
      };
    }
    if (url === "/api/serms/reimbursements") {
      return {
        ok: true,
        json: async () => [],
      };
    }
    return {
      ok: true,
      json: async () => ({ data: [] }),
    };
  });
}

const commonStubs = {
  BaseKpiGrid: true,
  ReimbursementsTable: true,
  CashAdvanceTable: true,
  ReimbursementDetailsModal: true,
  ReceiptDetailsModal: true,
  DecisionConfirmationModal: true,
  GrantPayoutModal: true,
  PayoutDetailsModal: true,
  DeleteConfirmModal: true,
  CashAdvanceDetailsModal: true,
  CmsRecurringExpensesPanel: true,
};

describe("New Request hold enforcement on Reimbursements & Cash Advances", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    pushMock.mockReset();
    addToastMock.mockReset();
    apiFetchMock.mockReset();

    const auth = useAuthStore();
    auth.user = { id: 36, name: "Employee", email: "employee@example.com", is_admin: false };
  });

  it("disables New Request with red dot and tooltip on ReimbursementsView when penalized", async () => {
    mockApi({ isPenalized: true });

    const wrapper = mount(ReimbursementsView, { global: { stubs: commonStubs } });
    await flushPromises();

    const btn = wrapper.find("#new-reimbursement-btn");
    expect(btn.attributes("disabled")).toBeDefined();
    expect(wrapper.find('[data-testid="penalty-hold-indicator"]').exists()).toBe(true);

    await btn.trigger("click");
    expect(wrapper.find("#new-request-single-btn").exists()).toBe(false);
  });

  it("enables New Request without red dot on ReimbursementsView when clear", async () => {
    mockApi({ isPenalized: false });

    const wrapper = mount(ReimbursementsView, { global: { stubs: commonStubs } });
    await flushPromises();

    const btn = wrapper.find("#new-reimbursement-btn");
    expect(btn.attributes("disabled")).toBeUndefined();
    expect(wrapper.find('[data-testid="penalty-hold-indicator"]').exists()).toBe(false);
  });

  it("disables New Request with red dot and blocks navigation on CashAdvancesView when penalized", async () => {
    mockApi({ isPenalized: true });

    const wrapper = mount(CashAdvancesView, { global: { stubs: commonStubs } });
    await flushPromises();

    const btn = wrapper.find("#request-advance-btn");
    expect(btn.attributes("disabled")).toBeDefined();
    expect(wrapper.find('[data-testid="penalty-hold-indicator"]').exists()).toBe(true);

    await btn.trigger("click");
    expect(pushMock).not.toHaveBeenCalledWith("/cash-advances/new");
  });

  it("allows New Request navigation on CashAdvancesView when clear", async () => {
    mockApi({ isPenalized: false });

    const wrapper = mount(CashAdvancesView, { global: { stubs: commonStubs } });
    await flushPromises();

    const btn = wrapper.find("#request-advance-btn");
    expect(btn.attributes("disabled")).toBeUndefined();
    expect(wrapper.find('[data-testid="penalty-hold-indicator"]').exists()).toBe(false);

    await btn.trigger("click");
    expect(pushMock).toHaveBeenCalledWith("/cash-advances/new");
  });
});
