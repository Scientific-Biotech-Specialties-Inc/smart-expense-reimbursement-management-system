// @vitest-environment happy-dom
import { describe, it, expect, beforeEach, afterEach, vi } from "vitest";
import { reactive } from "vue";
import { mount, flushPromises } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import AdminEmployeesView from "@/views/admin/AdminEmployeesView.vue";
import { useAuthStore } from "@/stores/auth";

const addToastMock = vi.fn();
const apiFetchMock = vi.fn();
const routerReplaceMock = vi.fn(() => Promise.resolve());
const routerPushMock = vi.fn();
const mockRoute = reactive({ query: {} });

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

function makeDirectoryPayload() {
  return {
    data: {
      period: "all",
      departments: ["Accounting", "Engineering", "Sales"],
      kpis: {
        total_employees: 2,
        penalized_count: 1,
        reimbursements_approved_total: 2500.5,
        reimbursements_approved_count: 2,
        reimbursements_pending_count: 1,
        reimbursements_pending_total: 400,
        cash_advances_disbursed_total: 8000,
        cash_advances_disbursed_count: 2,
        cash_advances_pending_total: 1500,
        cash_advances_pending_count: 1,
        live_outstanding_balance: 3000,
        liquidations_approved_total: 5000,
        liquidations_approved_count: 1,
        liquidations_pending_total: 1000,
        liquidations_pending_count: 1,
        overdue_monetary_total: 250,
      },
      employees: [
        {
          id: 10,
          user_id: 10,
          employee_id: "EMP-0010",
          name: "Juan Dela Cruz",
          email: "juan@example.com",
          department: "Sales",
          role: "employee",
          grade: "L2",
          reimbursements_approved_total: 2500.5,
          reimbursements_approved_count: 2,
          reimbursements_pending_count: 1,
          reimbursements_pending_total: 400,
          reimbursements_rejected_count: 1,
          cash_advances_disbursed_total: 8000,
          cash_advances_disbursed_count: 2,
          cash_advances_pending_count: 0,
          cash_advances_pending_total: 0,
          cash_advances_rejected_count: 0,
          live_outstanding_balance: 3000,
          active_unliquidated_count: 1,
          liquidations_approved_total: 5000,
          liquidations_approved_count: 1,
          liquidations_pending_count: 0,
          liquidations_rejected_count: 0,
          active_strikes_count: 2,
          total_strikes_count: 2,
          standing: "penalized",
          is_penalized: true,
          overdue_monetary_total: 250,
          overdue_monetary_count: 5,
        },
        {
          id: 22,
          user_id: 22,
          employee_id: "EMP-0022",
          name: "Noel Quiet",
          email: "noel@example.com",
          department: "Engineering",
          role: "employee",
          grade: "L1",
          reimbursements_approved_total: 0,
          reimbursements_approved_count: 0,
          reimbursements_pending_count: 0,
          reimbursements_pending_total: 0,
          reimbursements_rejected_count: 0,
          cash_advances_disbursed_total: 0,
          cash_advances_disbursed_count: 0,
          cash_advances_pending_count: 0,
          cash_advances_pending_total: 0,
          cash_advances_rejected_count: 0,
          live_outstanding_balance: 0,
          active_unliquidated_count: 0,
          liquidations_approved_total: 0,
          liquidations_approved_count: 0,
          liquidations_pending_count: 0,
          liquidations_rejected_count: 0,
          active_strikes_count: 0,
          total_strikes_count: 0,
          standing: "clear",
          is_penalized: false,
          overdue_monetary_total: 0,
          overdue_monetary_count: 0,
        },
      ],
    },
  };
}

function makeEmployeeDetailPayload() {
  return {
    data: {
      period: "all",
      user: {
        id: 10,
        employee_id: "EMP-0010",
        name: "Juan Dela Cruz",
        email: "juan@example.com",
        department: "Sales",
        role: "employee",
        grade: "L2",
      },
      financials: {
        reimbursements: { approved_total: 2500.5, approved_count: 2, pending_total: 400, pending_count: 1, rejected_total: 100, rejected_count: 1 },
        cash_advances: { disbursed_total: 8000, disbursed_count: 2, pending_total: 0, pending_count: 0, rejected_total: 0, rejected_count: 0, live_outstanding_balance: 3000, active_unliquidated_count: 1 },
        liquidations: { approved_total: 5000, approved_count: 1, pending_total: 0, pending_count: 0, rejected_total: 0, rejected_count: 0 },
      },
      compliance: {
        active_strikes_count: 2,
        total_strikes_count: 2,
        standing: "penalized",
        is_penalized: true,
        overdue_monetary_total: 250,
        overdue_monetary_count: 5,
        penalty_redirect_path: "/admin/penalties?user=10",
      },
      reimbursements: [
        {
          id: 101,
          reference_no: "RMB-2026-00101",
          description: "Client travel",
          amount: 2500.5,
          date: "2026-12-02",
          status: "approved",
          redirect_path: "/reimbursements?view=101",
        },
      ],
      cash_advances: [],
      liquidations: [],
      activity_trail: [],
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

describe("AdminEmployeesView", () => {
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

  afterEach(() => {
    vi.useRealTimers();
  });

  it("renders KPIs, directory table, filters by standing/department/period, and opens detail modal", async () => {
    const fullPayload = makeDirectoryPayload();
    apiFetchMock.mockImplementation(async (url) => {
      if (url.startsWith("/api/serms/admin/employees/10")) {
        return { ok: true, json: async () => makeEmployeeDetailPayload() };
      }
      if (url.startsWith("/api/serms/admin/employees")) {
        const query = url.includes("?") ? new URLSearchParams(url.split("?")[1]) : new URLSearchParams();
        const search = (query.get("search") || "").trim().toLowerCase();
        const filtered = search
          ? fullPayload.data.employees.filter((e) =>
              [e.name, e.email, e.department, e.employee_id].some((v) =>
                String(v || "").toLowerCase().includes(search),
              ),
            )
          : fullPayload.data.employees;

        return {
          ok: true,
          json: async () => ({
            data: {
              ...fullPayload.data,
              employees: filtered,
              pagination: {
                current_page: 1,
                last_page: 1,
                per_page: 10,
                total: filtered.length,
                from: filtered.length ? 1 : 0,
                to: filtered.length,
              },
            },
            meta: {
              current_page: 1,
              last_page: 1,
              per_page: 10,
              total: filtered.length,
              from: filtered.length ? 1 : 0,
              to: filtered.length,
            },
          }),
        };
      }
      return { ok: true, json: async () => ({ data: {} }) };
    });

    const wrapper = mount(AdminEmployeesView, mountOptions);
    await flushPromises();

    expect(wrapper.text()).toContain("Employee Overview");
    expect(wrapper.text()).toContain("Approved Reimbursements");
    expect(wrapper.text()).not.toContain("(All Time)");
    expect(wrapper.text()).toContain("PHP 2,500.50");
    expect(wrapper.text()).toContain("PHP 8,000.00");
    expect(wrapper.text()).toContain("PHP 3,000.00");
    expect(wrapper.text()).toContain("PHP 5,000.00");
    expect(wrapper.findAll("tbody tr")).toHaveLength(2);
    expect(wrapper.text()).toContain("Showing 1-2 of 2 employees");
    const tbodyText = wrapper.find("tbody").text();
    expect(tbodyText).not.toContain("open CA");
    expect(tbodyText).not.toContain("strikes");
    expect(tbodyText).not.toContain("EMP-0010");
    expect(wrapper.find("tbody").html()).not.toContain("font-bold");

    // Search triggers backend query with page=1&per_page=10
    const searchInput = wrapper.find('input[placeholder*="Search employees"]');
    await searchInput.setValue("Noel");
    await new Promise((r) => setTimeout(r, 280));
    await flushPromises();
    expect(apiFetchMock).toHaveBeenCalledWith(
      expect.stringContaining("search=Noel"),
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    );
    expect(wrapper.findAll("tbody tr")).toHaveLength(1);
    expect(wrapper.text()).toContain("Noel Quiet");

    await searchInput.setValue("");
    await new Promise((r) => setTimeout(r, 280));
    await flushPromises();
    expect(wrapper.findAll("tbody tr")).toHaveLength(2);

    // Open Filters popover -> select Period "This Month"
    const filtersBtn = wrapper.findAll("button").find((b) => b.text().trim() === "Filters");
    await filtersBtn.trigger("click");
    await wrapper.find('[data-testid="period-filter-month"]').trigger("click");
    await flushPromises();

    expect(apiFetchMock).toHaveBeenCalledWith(
      expect.stringContaining("period=month"),
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    );

    // View opens detail modal and navigates to record
    await wrapper
      .find('[data-testid="employee-actions-10"] [data-action-label="View"]')
      .trigger("click");
    await flushPromises();

    expect(apiFetchMock).toHaveBeenCalledWith(
      "/api/serms/admin/employees/10?period=month",
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    );
    expect(wrapper.text()).toContain("RMB-2026-00101");

    await wrapper.find('[data-testid="rmb-open-101"]').trigger("click");
    expect(routerPushMock).toHaveBeenCalledWith("/reimbursements?view=101");
  });

  it("deep-links ?user=<id>, cleans malformed query params, and navigates to Penalty Breakdown", async () => {
    mockRoute.query = { user: "abc" };

    apiFetchMock.mockImplementation(async (url) => {
      if (url.startsWith("/api/serms/admin/employees")) {
        return { ok: true, json: async () => makeDirectoryPayload() };
      }
      return { ok: true, json: async () => ({ data: {} }) };
    });

    const wrapper = mount(AdminEmployeesView, mountOptions);
    await flushPromises();

    expect(apiFetchMock).not.toHaveBeenCalledWith(expect.stringContaining("/api/serms/admin/employees/abc"));
    expect(routerReplaceMock).toHaveBeenCalled();

    await wrapper
      .find('[data-testid="employee-actions-10"] [data-action-label="Open Penalty Breakdown"]')
      .trigger("click");
    expect(routerPushMock).toHaveBeenCalledWith("/admin/penalties?user=10");
  });

  it("paginates and sorts via backend query parameters", async () => {
    const basePayload = makeDirectoryPayload();
    const page1Rows = Array.from({ length: 10 }, (_, idx) => ({
      ...basePayload.data.employees[0],
      id: idx + 1,
      user_id: idx + 1,
      employee_id: `EMP-${String(idx + 1).padStart(4, "0")}`,
      name: `Employee ${idx + 1}`,
    }));
    const page2Rows = [
      {
        ...basePayload.data.employees[1],
        id: 11,
        user_id: 11,
        employee_id: "EMP-0011",
        name: "Employee 11",
      },
      {
        ...basePayload.data.employees[1],
        id: 12,
        user_id: 12,
        employee_id: "EMP-0012",
        name: "Employee 12",
      },
    ];

    apiFetchMock.mockImplementation(async (url) => {
      const query = url.includes("?") ? new URLSearchParams(url.split("?")[1]) : new URLSearchParams();
      const page = Number(query.get("page") || 1);
      const rows = page === 2 ? page2Rows : page1Rows;
      return {
        ok: true,
        json: async () => ({
          data: {
            ...basePayload.data,
            employees: rows,
            pagination: {
              current_page: page,
              last_page: 2,
              per_page: 10,
              total: 12,
              from: page === 2 ? 11 : 1,
              to: page === 2 ? 12 : 10,
            },
          },
          meta: {
            current_page: page,
            last_page: 2,
            per_page: 10,
            total: 12,
            from: page === 2 ? 11 : 1,
            to: page === 2 ? 12 : 10,
          },
        }),
      };
    });

    const wrapper = mount(AdminEmployeesView, mountOptions);
    await flushPromises();

    expect(apiFetchMock).toHaveBeenCalledWith(
      "/api/serms/admin/employees?page=1&per_page=10&period=all",
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    );
    expect(wrapper.text()).toContain("Showing 1-10 of 12 employees");
    expect(wrapper.text()).toContain("1 / 2");
    expect(wrapper.findAll("tbody tr")).toHaveLength(10);

    const nextBtn = wrapper.findAll("button").find((b) => b.text().trim() === "Next");
    await nextBtn.trigger("click");
    await flushPromises();

    expect(apiFetchMock).toHaveBeenCalledWith(
      "/api/serms/admin/employees?page=2&per_page=10&period=all",
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    );
    expect(wrapper.text()).toContain("Showing 11-12 of 12 employees");
    expect(wrapper.text()).toContain("2 / 2");
    expect(wrapper.findAll("tbody tr")).toHaveLength(2);
    expect(wrapper.text()).toContain("Employee 11");

    // Sorting resets to page 1 and passes sort_by/sort_dir
    const rmbHeaderBtn = wrapper.findAll("thead button").find((b) => b.text().includes("Reimbursements"));
    await rmbHeaderBtn.trigger("click");
    await flushPromises();

    expect(apiFetchMock).toHaveBeenCalledWith(
      expect.stringContaining("page=1&per_page=10&period=all&sort_by=reimbursements_approved_total&sort_dir=desc"),
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    );
  });

  it("clears stale detail on user switch failure and syncs modal with reactive ?user= query changes", async () => {
    const basePayload = makeDirectoryPayload();
    const detail10 = makeEmployeeDetailPayload();

    apiFetchMock.mockImplementation(async (url) => {
      if (String(url).startsWith("/api/serms/admin/employees/10")) {
        return { ok: true, json: async () => detail10 };
      }
      if (String(url).startsWith("/api/serms/admin/employees/22")) {
        return {
          ok: false,
          status: 500,
          json: async () => ({ message: "Internal failure for user 22." }),
        };
      }
      return {
        ok: true,
        json: async () => ({
          data: {
            ...basePayload.data,
            pagination: {
              current_page: 1,
              last_page: 1,
              per_page: 10,
              total: 2,
              from: 1,
              to: 2,
            },
          },
          meta: {
            current_page: 1,
            last_page: 1,
            per_page: 10,
            total: 2,
            from: 1,
            to: 2,
          },
        }),
      };
    });

    const wrapper = mount(AdminEmployeesView, mountOptions);
    await flushPromises();

    // Reactive ?user=10 opens modal
    mockRoute.query.user = "10";
    await flushPromises();
    expect(wrapper.text()).toContain("RMB-2026-00101");

    // Switching to ?user=22 when API returns 500 clears stale user 10 data and surfaces error alert
    mockRoute.query.user = "22";
    await flushPromises();
    expect(wrapper.text()).not.toContain("RMB-2026-00101");
    expect(wrapper.find('[role="alert"]').text()).toContain("Internal failure for user 22.");

    // Clearing ?user= (browser Back) closes modal
    delete mockRoute.query.user;
    await flushPromises();
    expect(wrapper.find('[role="alert"]').exists()).toBe(false);
  });

  it("debounces rapid search typing into a single API call", async () => {
    vi.useFakeTimers();
    const basePayload = makeDirectoryPayload();
    apiFetchMock.mockResolvedValue({
      ok: true,
      json: async () => ({
        data: {
          ...basePayload.data,
          pagination: {
            current_page: 1,
            last_page: 1,
            per_page: 10,
            total: 2,
            from: 1,
            to: 2,
          },
        },
        meta: {
          current_page: 1,
          last_page: 1,
          per_page: 10,
          total: 2,
          from: 1,
          to: 2,
        },
      }),
    });

    const wrapper = mount(AdminEmployeesView, mountOptions);
    await flushPromises();

    const searchInput = wrapper.find('input[placeholder*="Search employees"]');
    await searchInput.setValue("J");
    await searchInput.setValue("Ju");
    await searchInput.setValue("Jua");
    await searchInput.setValue("Juan");

    expect(
      apiFetchMock.mock.calls.filter(([url]) => String(url).includes("search=")),
    ).toHaveLength(0);

    await vi.advanceTimersByTimeAsync(260);
    await flushPromises();

    const searchCalls = apiFetchMock.mock.calls.filter(([url]) =>
      String(url).includes("search="),
    );
    expect(searchCalls).toHaveLength(1);
    expect(searchCalls[0][0]).toContain("search=Juan");
  });

  it("supports custom specific date and date range filtering with inline validation", async () => {
    const basePayload = makeDirectoryPayload();
    const detailPayload = makeEmployeeDetailPayload();

    apiFetchMock.mockImplementation(async (url) => {
      if (String(url).startsWith("/api/serms/admin/employees/10")) {
        return {
          ok: true,
          json: async () => ({
            data: {
              ...detailPayload.data,
              period: "custom",
              date_from: "2026-11-10",
              date_to: "2026-11-20",
            },
          }),
        };
      }
      return {
        ok: true,
        json: async () => ({
          data: {
            ...basePayload.data,
            pagination: {
              current_page: 1,
              last_page: 1,
              per_page: 10,
              total: 2,
              from: 1,
              to: 2,
            },
          },
          meta: {
            current_page: 1,
            last_page: 1,
            per_page: 10,
            total: 2,
            from: 1,
            to: 2,
          },
        }),
      };
    });

    const wrapper = mount(AdminEmployeesView, mountOptions);
    await flushPromises();
    const initialCalls = apiFetchMock.mock.calls.length;

    // Open Filters popover and switch to Custom
    const filtersBtn = wrapper.findAll("button").find((b) => b.text().trim() === "Filters");
    await filtersBtn.trigger("click");
    await wrapper.find('[data-testid="period-filter-custom"]').trigger("click");
    await flushPromises();

    // Selecting Custom with no dates yet should reveal inputs without firing a premature request
    const fromInput = wrapper.find('[data-testid="period-date-from"]');
    const toInput = wrapper.find('[data-testid="period-date-to"]');
    expect(fromInput.exists()).toBe(true);
    expect(toInput.exists()).toBe(true);
    expect(apiFetchMock.mock.calls.length).toBe(initialCalls);

    // Same date in From and To shows Medium Date single-day label and auto-applies
    await fromInput.setValue("2026-11-20");
    await toInput.setValue("2026-11-20");
    await flushPromises();

    expect(apiFetchMock).toHaveBeenLastCalledWith(
      expect.stringContaining("period=custom&date_from=2026-11-20&date_to=2026-11-20"),
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    );
    expect(wrapper.text()).toContain("Period: Nov 20, 2026 ·");

    // Date range updates Medium Date range label and passes bounds to modal detail fetch
    await fromInput.setValue("2026-11-10");
    await flushPromises();
    expect(apiFetchMock).toHaveBeenLastCalledWith(
      expect.stringContaining("period=custom&date_from=2026-11-10&date_to=2026-11-20"),
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    );
    expect(wrapper.text()).toContain("Period: Nov 10, 2026 to Nov 20, 2026 ·");

    await wrapper
      .find('[data-testid="employee-actions-10"] [data-action-label="View"]')
      .trigger("click");
    await flushPromises();
    expect(apiFetchMock).toHaveBeenCalledWith(
      "/api/serms/admin/employees/10?period=custom&date_from=2026-11-10&date_to=2026-11-20",
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    );

    // Invalid range (From > To) shows inline alert and does not trigger API request
    const callsBeforeInvalid = apiFetchMock.mock.calls.length;
    await fromInput.setValue("2026-12-05");
    await flushPromises();

    expect(wrapper.find('[data-testid="period-date-range-error"]').text()).toContain(
      "Start date must be on or before end date.",
    );
    expect(apiFetchMock.mock.calls.length).toBe(callsBeforeInvalid);

    // Clear resets custom dates
    await wrapper.find('[data-testid="period-date-clear"]').trigger("click");
    await flushPromises();
    expect(fromInput.element.value).toBe("");
    expect(toInput.element.value).toBe("");
  });

  it("toggles summary cards between approved/disbursed and requested/unliquidated metrics via top-right switch icon", async () => {
    const payload = makeDirectoryPayload();
    apiFetchMock.mockResolvedValue({
      ok: true,
      json: async () => ({
        data: {
          ...payload.data,
          pagination: { current_page: 1, last_page: 1, per_page: 10, total: 2, from: 1, to: 2 },
        },
        meta: { current_page: 1, last_page: 1, per_page: 10, total: 2, from: 1, to: 2 },
      }),
    });

    const wrapper = mount(AdminEmployeesView, mountOptions);
    await flushPromises();

    expect(wrapper.find('[data-testid="kpi-switch-total-employees"]').exists()).toBe(false);

    const rmbSwitch = wrapper.find('[data-testid="kpi-switch-reimbursements"]');
    const caSwitch = wrapper.find('[data-testid="kpi-switch-cash-advances"]');
    const liqSwitch = wrapper.find('[data-testid="kpi-switch-liquidations"]');

    expect(rmbSwitch.exists()).toBe(true);
    expect(caSwitch.exists()).toBe(true);
    expect(liqSwitch.exists()).toBe(true);

    // Toggle Reimbursements independently
    await rmbSwitch.trigger("click");
    expect(wrapper.text()).toContain("Total Requested Reimbursements");
    expect(wrapper.text()).toContain("PHP 400.00");
    expect(wrapper.text()).toContain("Disbursed Cash Advances");
    expect(wrapper.text()).toContain("Approved Liquidations");

    // Toggle Cash Advances
    await caSwitch.trigger("click");
    expect(wrapper.text()).toContain("Total Requested Cash Advances");
    expect(wrapper.text()).toContain("PHP 1,500.00");

    // Toggle Liquidations
    await liqSwitch.trigger("click");
    expect(wrapper.text()).toContain("Total Unliquidated Liquidation Requests");
    expect(wrapper.text()).toContain("PHP 1,000.00");

    // Toggle Reimbursements back
    await rmbSwitch.trigger("click");
    expect(wrapper.text()).toContain("Approved Reimbursements");
    expect(wrapper.text()).toContain("PHP 2,500.50");
  });
});
