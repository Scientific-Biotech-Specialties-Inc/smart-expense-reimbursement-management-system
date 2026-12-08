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
        penalized_count: 1,
        active_strikes_total: 2,
        auto_cleared_count: 4,
        overdue_monetary_total: 350,
      },
      standings: [
        {
          id: 10,
          user_id: 10,
          name: "Juan Dela Cruz",
          email: "juan@example.com",
          active_strikes_count: 2,
          total_strikes_count: 5,
          overdue_monetary_total: 250,
          overdue_monetary_count: 5,
          standing: "penalized",
          current_cycle: 1,
        },
        {
          id: 22,
          user_id: 22,
          name: "Maria ZeroStrike",
          email: "maria@example.com",
          active_strikes_count: 0,
          total_strikes_count: 1,
          overdue_monetary_total: 100,
          overdue_monetary_count: 2,
          standing: "clear",
          current_cycle: 1,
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
      active_strikes_count: 2,
      standing: "penalized",
      is_penalized: true,
      current_cycle: 1,
      totals: {
        active_strikes_count: 2,
        reset_strikes_count: 3,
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
        props: ["actions"],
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

  it("renders unified Employee Standings table, Penalized/Clear filters, and zero Appeals UI", async () => {
    apiFetchMock.mockImplementation(async (url) => {
      if (url.startsWith("/api/serms/penalties/admin/overview")) {
        return { ok: true, json: async () => makeOverviewPayload() };
      }
      return { ok: true, json: async () => ({ data: {} }) };
    });

    const wrapper = mount(AdminPenaltiesView, mountOptions);
    await flushPromises();

    expect(wrapper.text()).toContain("Employee Compliance Standings");
    expect(wrapper.text()).toContain("Auto-Cleared Strikes");
    expect(wrapper.text()).not.toContain("Pending Appeals");
    expect(wrapper.text()).not.toContain("Review Pending Appeal");
    expect(wrapper.text()).toContain("Total Strikes");
    expect(wrapper.text()).toContain("Overdue Charges");
    expect(wrapper.text()).toContain("PHP 250.00");
    expect(wrapper.text()).toContain("PHP 100.00");
    expect(wrapper.findAll("tbody tr")).toHaveLength(2);

    // Filter popover -> "Penalized" queries standing=penalized
    const filtersBtn = wrapper
      .findAll("button")
      .find((b) => b.text().trim() === "Filters");
    expect(filtersBtn).toBeDefined();
    await filtersBtn.trigger("click");

    const penalizedOption = wrapper
      .findAll("button")
      .find((b) => b.text().trim() === "Penalized");
    expect(penalizedOption).toBeDefined();
    await penalizedOption.trigger("click");
    await flushPromises();
    expect(apiFetchMock).toHaveBeenCalledWith(
      "/api/serms/penalties/admin/overview?standing=penalized",
    );

    // Live search input filters displayed standings rows
    const searchInput = wrapper.find('input[placeholder*="Search employee"]');
    await searchInput.setValue("Maria");
    expect(wrapper.findAll("tbody tr")).toHaveLength(1);
    expect(wrapper.text()).toContain("Maria ZeroStrike");
    await searchInput.setValue("");
    expect(wrapper.findAll("tbody tr")).toHaveLength(2);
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
    expect(wrapper.text()).toContain("Cleared Strikes");

    await wrapper.find('[data-testid="strike-go-to-301"]').trigger("click");
    expect(routerPushMock).toHaveBeenCalledWith("/cash-advances?view=55");

    await wrapper
      .find('[data-testid="standing-actions-10"] [data-action-label="View Financial Overview"]')
      .trigger("click");
    expect(routerPushMock).toHaveBeenCalledWith("/admin/employees?user=10");
  });

  it("cleans malformed ?user= query params without fetching", async () => {
    mockRoute.query = { user: "abc" };

    apiFetchMock.mockResolvedValue({
      ok: true,
      json: async () => makeOverviewPayload(),
    });

    mount(AdminPenaltiesView, mountOptions);
    await flushPromises();

    expect(apiFetchMock).not.toHaveBeenCalledWith("/api/serms/penalties/admin/users/abc");
    expect(routerReplaceMock).toHaveBeenCalled();
  });
});
