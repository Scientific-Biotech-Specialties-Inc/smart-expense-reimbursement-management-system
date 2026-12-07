// @vitest-environment happy-dom
import { describe, it, expect, beforeEach, vi } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import AdminPenaltiesView from "@/views/admin/AdminPenaltiesView.vue";
import { useAuthStore } from "@/stores/auth";

const addToastMock = vi.fn();
const apiFetchMock = vi.fn();
const routerReplaceMock = vi.fn(() => Promise.resolve());
const routerPushMock = vi.fn();
const mockRoute = { query: {} };

vi.mock("vue-router", () => ({
  useRoute: () => mockRoute,
  useRouter: () => ({
    replace: routerReplaceMock,
    push: routerPushMock,
  }),
}));

vi.mock("@/composables/useToast", () => ({
  useToast: () => ({
    addToast: addToastMock,
  }),
}));

vi.mock("@/utils/apiFetch", () => ({
  apiFetch: (...args) => apiFetchMock(...args),
}));

function makeOverviewPayload() {
  return {
    data: {
      kpis: {
        penalized_count: 2,
        pending_appeals_count: 1,
        warning_count: 3,
        resolved_cycles_count: 4,
      },
      pending_appeals: [
        {
          id: 77,
          user_id: 10,
          cycle_number: 1,
          explanation: "Delayed due to field travel connectivity.",
          letter_file_name: "signed-letter.pdf",
          letter_mime_type: "application/pdf",
          letter_url: "https://example.test/signed-letter.pdf",
          status: "pending",
          created_at: "2026-11-25T09:00:00Z",
          user: { id: 10, name: "Juan Dela Cruz", email: "juan@example.com" },
        },
      ],
      standings: [
        {
          id: 10,
          user_id: 10,
          name: "Juan Dela Cruz",
          email: "juan@example.com",
          active_strikes_count: 3,
          total_strikes_count: 5,
          overdue_monetary_total: 250,
          overdue_monetary_count: 5,
          standing: "penalized",
          current_cycle: 1,
          pending_appeal: {
            id: 77,
            user_id: 10,
            cycle_number: 1,
            explanation: "Delayed due to field travel connectivity.",
            letter_file_name: "signed-letter.pdf",
            letter_mime_type: "application/pdf",
            letter_url: "https://example.test/signed-letter.pdf",
            status: "pending",
            created_at: "2026-11-25T09:00:00Z",
          },
        },
        {
          id: 22,
          user_id: 22,
          name: "Maria ZeroStrike",
          email: "maria@example.com",
          active_strikes_count: 0,
          total_strikes_count: 0,
          overdue_monetary_total: 100,
          overdue_monetary_count: 2,
          standing: "clear",
          current_cycle: 1,
          pending_appeal: null,
        },
      ],
    },
  };
}

function makeEmployeeDetailPayload() {
  return {
    data: {
      user: {
        id: 10,
        employee_id: "EMP-0010",
        name: "Juan Dela Cruz",
        email: "juan@example.com",
        department: "Sales",
        role: "employee",
      },
      active_strikes_count: 3,
      strike_limit: 3,
      standing: "penalized",
      is_penalized: true,
      current_cycle: 1,
      totals: {
        active_strikes_count: 3,
        total_strikes_count: 5,
        overdue_monetary_total: 250,
        overdue_monetary_count: 5,
      },
      active_strikes: [
        {
          id: 301,
          cycle_number: 1,
          source_module: "cash_advance",
          source_id: 55,
          source_reference: "CA-2026-055",
          redirect_path: "/cash-advances?view=55",
          trigger_type: "ca_unsigned_overdue",
          reason: "Unsigned after 3 days",
          status: "active",
          created_at: "2026-11-24T08:00:00Z",
        },
      ],
      history_strikes: [],
      all_strikes: [
        {
          id: 301,
          cycle_number: 1,
          source_module: "cash_advance",
          source_id: 55,
          source_reference: "CA-2026-055",
          redirect_path: "/cash-advances?view=55",
          trigger_type: "ca_unsigned_overdue",
          reason: "Unsigned after 3 days",
          status: "active",
          created_at: "2026-11-24T08:00:00Z",
        },
      ],
      appeals: makeOverviewPayload().data.pending_appeals,
      pending_appeal: makeOverviewPayload().data.pending_appeals[0],
      overdue_monetary_penalties: {
        total_amount: 250,
        count: 1,
        records: [
          {
            id: 1,
            cash_advance_id: 55,
            reference_no: "CA-2026-00055",
            redirect_path: "/cash-advances?view=55",
            days_overdue: 5,
            penalty_amount: 250,
            created_at: "2026-11-24T08:00:00Z",
          },
        ],
      },
      audit_trail: [],
    },
  };
}

const mountOptions = {
  global: {
    stubs: {
      BaseModal: {
        props: ["isOpen", "zIndexClass"],
        template: '<div v-if="isOpen" :data-z="zIndexClass"><slot /></div>',
      },
      ActionDropdownMenu: {
        props: ["actions", "showIndicator", "indicatorLabel"],
        template: `
          <div class="action-menu-stub">
            <button
              v-for="(action, i) in actions.filter((a) => a.visible !== false)"
              :key="i"
              type="button"
              :data-action-label="action.label"
              @click="action.handler()"
            >
              {{ action.label }}
            </button>
          </div>
        `,
      },
    },
  },
};

describe("AdminPenaltiesView", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    addToastMock.mockReset();
    apiFetchMock.mockReset();
    routerReplaceMock.mockClear();
    routerPushMock.mockClear();
    mockRoute.query = {};

    const auth = useAuthStore();
    auth.user = { id: 1, name: "Admin User", is_admin: true };
  });

  it("renders a single unified Employee Standings table with Appeal column, filter tabs, and appeal review workflow", async () => {
    apiFetchMock.mockImplementation(async (url) => {
      if (url.startsWith("/api/serms/penalties/admin/overview")) {
        return { ok: true, json: async () => makeOverviewPayload() };
      }
      if (url === "/api/serms/penalties/admin/appeals/77/review") {
        return { ok: true, json: async () => ({ data: { status: "approved" } }) };
      }
      return { ok: true, json: async () => ({ data: {} }) };
    });

    const wrapper = mount(AdminPenaltiesView, mountOptions);
    await flushPromises();

    // Only Employee Standings table exists; Strike History section tab is removed
    expect(wrapper.text()).toContain("Employee Compliance Standings");
    expect(wrapper.text()).not.toContain("Strike Ledger");
    expect(wrapper.text()).toContain("Total Strikes");
    expect(wrapper.text()).toContain("Overdue Charges");
    expect(wrapper.text()).toContain("PHP 250.00");
    expect(wrapper.text()).toContain("PHP 100.00");
    expect(wrapper.findAll("tbody tr")).toHaveLength(2);

    // Clicking Filters popover -> "Pending Appeals" queries standing=pending_appeal
    const filtersBtn = wrapper
      .findAll("button")
      .find((b) => b.text().trim() === "Filters");
    expect(filtersBtn).toBeDefined();
    await filtersBtn.trigger("click");

    const pendingOption = wrapper
      .findAll("button")
      .find((b) => b.text().trim() === "Pending Appeals");
    expect(pendingOption).toBeDefined();
    await pendingOption.trigger("click");
    await flushPromises();
    expect(apiFetchMock).toHaveBeenCalledWith(
      "/api/serms/penalties/admin/overview?standing=pending_appeal",
    );

    // Live search input filters displayed standings rows
    const searchInput = wrapper.find('input[placeholder*="Search employee"]');
    await searchInput.setValue("Maria");
    expect(wrapper.findAll("tbody tr")).toHaveLength(1);
    expect(wrapper.text()).toContain("Maria ZeroStrike");
    await searchInput.setValue("");
    expect(wrapper.findAll("tbody tr")).toHaveLength(2);

    // Review Pending Appeal from Employee Standings action menu
    await wrapper
      .find('[data-testid="standing-actions-10"] [data-action-label="Review Pending Appeal"]')
      .trigger("click");
    expect(wrapper.find('[data-testid="appeal-pdf-preview"]').exists()).toBe(true);

    // Reject without comment is blocked client-side
    await wrapper.find('[data-testid="reject-appeal-btn"]').trigger("click");
    expect(wrapper.text()).toContain("rejection comment is required");

    // Approve & Reset to 0 posts decision: 'approve'
    await wrapper.find("#review-comment").setValue("Verified signed letter.");
    await wrapper.find('[data-testid="approve-appeal-btn"]').trigger("click");
    await flushPromises();

    expect(apiFetchMock).toHaveBeenCalledWith(
      "/api/serms/penalties/admin/appeals/77/review",
      expect.objectContaining({
        method: "POST",
        body: JSON.stringify({ decision: "approve", comment: "Verified signed letter." }),
      }),
    );
  });

  it("opens EmployeePenaltyDetailsModal from View Details and navigates to source record", async () => {
    apiFetchMock.mockImplementation(async (url) => {
      if (url.startsWith("/api/serms/penalties/admin/overview")) {
        return { ok: true, json: async () => makeOverviewPayload() };
      }
      if (url === "/api/serms/penalties/admin/users/10") {
        return { ok: true, json: async () => makeEmployeeDetailPayload() };
      }
      return { ok: true, json: async () => ({ data: {} }) };
    });

    const wrapper = mount(AdminPenaltiesView, mountOptions);
    await flushPromises();

    await wrapper
      .find('[data-testid="standing-actions-10"] [data-action-label="View Details"]')
      .trigger("click");
    await flushPromises();

    expect(apiFetchMock).toHaveBeenCalledWith("/api/serms/penalties/admin/users/10");
    expect(wrapper.text()).toContain("Compliance Standing Meter");

    await wrapper.find('[data-testid="strike-go-to-301"]').trigger("click");
    expect(routerPushMock).toHaveBeenCalledWith("/cash-advances?view=55");

    await wrapper
      .find('[data-testid="standing-actions-10"] [data-action-label="View Financial Overview"]')
      .trigger("click");
    expect(routerPushMock).toHaveBeenCalledWith("/admin/employees?user=10");
  });

  it("handles 409 Conflict during appeal review and cleans malformed ?user= / stale ?appeal= query params", async () => {
    mockRoute.query = { user: "abc", appeal: "999" };

    apiFetchMock.mockImplementation(async (url) => {
      if (url.startsWith("/api/serms/penalties/admin/overview")) {
        return { ok: true, json: async () => makeOverviewPayload() };
      }
      if (url === "/api/serms/penalties/admin/appeals/77/review") {
        return {
          ok: false,
          status: 409,
          json: async () => ({ message: "This appeal has already been reviewed." }),
        };
      }
      return { ok: true, json: async () => ({ data: {} }) };
    });

    const wrapper = mount(AdminPenaltiesView, mountOptions);
    await flushPromises();

    expect(apiFetchMock).not.toHaveBeenCalledWith("/api/serms/penalties/admin/users/abc");
    expect(addToastMock).toHaveBeenCalledWith(
      expect.objectContaining({
        message: "This appeal has already been reviewed or could not be found.",
      }),
    );

    await wrapper
      .find('[data-testid="standing-actions-10"] [data-action-label="Review Pending Appeal"]')
      .trigger("click");
    await wrapper.find("#review-comment").setValue("Approving now.");
    await wrapper.find('[data-testid="approve-appeal-btn"]').trigger("click");
    await flushPromises();

    expect(addToastMock).toHaveBeenCalledWith(
      expect.objectContaining({
        type: "warning",
        message: "This appeal has already been reviewed.",
      }),
    );
    expect(wrapper.find('[data-testid="approve-appeal-btn"]').exists()).toBe(false);
  });
});
