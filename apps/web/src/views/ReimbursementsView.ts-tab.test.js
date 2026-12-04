// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import ReimbursementsView from "@/views/ReimbursementsView.vue";

const { authState } = vi.hoisted(() => ({
  authState: {
    isAdmin: false,
    user: { id: 10, name: "Employee User" },
  },
}));

vi.mock("vue-router", () => ({
  useRouter: () => ({
    push: vi.fn(),
  }),
}));

vi.mock("@/stores/reimbursement", () => ({
  useReimbursementStore: () => ({
    items: [],
    totalAmount: 0,
    isLoading: false,
    fetchAll: vi.fn(),
    deleteRequest: vi.fn(),
  }),
}));

vi.mock("@/stores/auth", () => ({
  useAuthStore: () => authState,
}));

vi.mock("@/composables/useToast", () => ({
  useToast: () => ({ addToast: vi.fn() }),
}));

vi.mock("@/composables/useNotificationDeepLink", () => ({
  useNotificationDeepLink: () => ({ checkDeepLink: vi.fn() }),
}));

describe("ReimbursementsView — Render-Only TS Tabs Visibility", () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  function mountView() {
    return mount(ReimbursementsView, {
      global: {
        stubs: {
          BaseKpiGrid: true,
          BaseUtilityToolbar: true,
          ReimbursementsTable: true,
          ReimbursementDetailsModal: true,
          ReceiptDetailsModal: true,
          DecisionConfirmationModal: true,
          GrantPayoutModal: true,
          DeleteConfirmModal: true,
          CmsRecurringExpensesPanel: { template: "<div data-testid='cms-panel-stub' />" },
        },
      },
    });
  }

  it("hides Tickets (TS) and Recurring Expenses (CMS) tabs for non-admin users", async () => {
    authState.isAdmin = false;
    const wrapper = mountView();
    await flushPromises();

    expect(wrapper.find('[role="tablist"]').exists()).toBe(false);
    expect(wrapper.text()).not.toContain("Tickets (TS)");
  });

  it("shows only Reimbursement Requests and Recurring Expenses (CMS) tabs for admins", async () => {
    authState.isAdmin = true;
    const wrapper = mountView();
    await flushPromises();

    const tabs = wrapper.findAll('[role="tab"]');
    const tabTexts = tabs.map((t) => t.text().trim());
    expect(tabTexts).toEqual([
      "Reimbursement Requests",
      "Recurring Expenses (CMS)",
    ]);
    expect(wrapper.text()).not.toContain("Tickets (TS)");
  });
});
