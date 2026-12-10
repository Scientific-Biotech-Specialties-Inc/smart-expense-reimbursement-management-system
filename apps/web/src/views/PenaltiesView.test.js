// @vitest-environment happy-dom
import { describe, it, expect, beforeEach, vi } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import PenaltiesView from "@/views/PenaltiesView.vue";
import ActionDropdownMenu from "@/components/base/ActionDropdownMenu.vue";
import BaseFilterTabs from "@/components/base/BaseFilterTabs.vue";

const pushMock = vi.fn();
const replaceMock = vi.fn();
const routeState = { query: {} };
const apiFetchMock = vi.fn();

vi.mock("vue-router", () => ({
  useRouter: () => ({
    push: pushMock,
    replace: replaceMock,
  }),
  useRoute: () => routeState,
}));

vi.mock("@/utils/apiFetch", () => ({
  apiFetch: (...args) => apiFetchMock(...args),
}));

function makeMeResponse(overrides = {}) {
  return {
    ok: true,
    json: async () => ({
      data: {
        active_strikes_count: 2,
        standing: "penalized",
        is_penalized: true,
        current_cycle: 1,
        active_strikes: [
          {
            id: 21,
            user_id: 5,
            cycle_number: 1,
            source_module: "cash_advance",
            source_id: 44,
            source_reference: "CA-2026-044",
            trigger_type: "ca_unsigned_overdue",
            reason: "Cash Advance CA-2026-044 remained unsigned 5 days after disbursement.",
            status: "active",
            issued_by_name: "System",
            redirect_path: "/cash-advances?view=44",
            created_at: "2026-11-25T10:00:00Z",
          },
          {
            id: 31,
            user_id: 5,
            cycle_number: 1,
            source_module: "reimbursement",
            source_id: 88,
            source_reference: "RMB-2026-088",
            trigger_type: "rmb_unsigned_overdue",
            reason: "Reimbursement RMB-2026-088 payout remained unsigned 4 days after being granted.",
            status: "active",
            issued_by_name: "System",
            redirect_path: "/reimbursements?view=88",
            created_at: "2026-11-26T10:00:00Z",
          },
        ],
        history_strikes: [
          {
            id: 10,
            cycle_number: 1,
            source_module: "cash_advance",
            trigger_type: "ca_unsigned_overdue",
            reason: "Unsigned CA auto-cleared",
            status: "reset",
            resolution_note: "Automatically cleared after employee signed and acknowledged CA-2026-010.",
            resolved_at: "2026-10-14T09:00:00Z",
            created_at: "2026-10-10T09:00:00Z",
          },
        ],
        overdue_monetary_penalties: {
          total_amount: 1250,
          records: [
            {
              id: 1,
              cash_advance_id: 18,
              reference_no: "CA-2026-018",
              days_overdue: 25,
              penalty_amount: 1250,
              created_at: "2026-11-20T00:00:00Z",
            },
          ],
        },
        ...overrides,
      },
    }),
  };
}

async function clickTab(wrapper, label) {
  const tab = wrapper
    .findAll("button")
    .find((b) => b.text().trim() === label);
  expect(tab, `tab ${label}`).toBeTruthy();
  await tab.trigger("click");
  await flushPromises();
}

async function clickToolbarOption(wrapper, toolbarIndex, optionLabel) {
  const filterButtons = wrapper
    .findAll("button")
    .filter((b) => b.text().trim() === "Filters");
  expect(filterButtons[toolbarIndex], `filters button ${toolbarIndex}`).toBeTruthy();
  await filterButtons[toolbarIndex].trigger("click");
  await flushPromises();
  const option = wrapper
    .findAll("button")
    .find((b) => b.text().trim() === optionLabel);
  expect(option, `option ${optionLabel}`).toBeTruthy();
  await option.trigger("click");
  await flushPromises();
}

describe("PenaltiesView", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    pushMock.mockReset();
    replaceMock.mockReset();
    routeState.query = {};
    apiFetchMock.mockReset();
  });

  it("renders standing counter, active strikes redirect, monetary charges, and cleared history without appeal forms", async () => {
    apiFetchMock.mockResolvedValueOnce(makeMeResponse());

    const wrapper = mount(PenaltiesView);
    await flushPromises();

    // Active Strike header card + hold banner removed from penalties page
    expect(wrapper.find("h1").exists()).toBe(false);
    expect(wrapper.find('[data-testid="standing-counter"]').exists()).toBe(false);
    expect(wrapper.text()).not.toContain("Penalties (Active Strikes) apply to unsigned requests");
    expect(wrapper.find('[data-testid="penalty-status-banner"]').exists()).toBe(false);
    expect(wrapper.text()).not.toContain("Account Submission Hold Active");
    expect(wrapper.text()).toContain("2 active");
    // Active/Cleared tabs sit at the right edge of the search/filter/sort toolbar row
    const tabs = wrapper.findComponent(BaseFilterTabs);
    expect(tabs.exists()).toBe(true);
    expect(tabs.element.parentElement.className).toContain("ml-auto");
    expect(
      wrapper.findAll(".kpi-card").some((card) => card.text().includes("Total Strike Count"))
    ).toBe(false);
    // Unpaid balance block removed from charges header — covered by the KPI card instead
    expect(wrapper.find('[data-testid="monetary-total"]').exists()).toBe(false);
    expect(wrapper.text()).not.toContain("Unpaid Monetary Balance");
    const unsettledCard = wrapper
      .findAll(".kpi-card")
      .find((card) => card.text().includes("Total Unsettled Amount"));
    expect(unsettledCard.text()).toContain("PHP 1,250.00");
    expect(wrapper.text()).toContain("CA-2026-044");
    expect(wrapper.text()).toContain("RMB-2026-088");
    expect(wrapper.text()).toContain("CA-2026-018");
    expect(wrapper.text()).toContain("Nov 25, 2026");
    expect(wrapper.text()).toContain("Unsigned Reimbursement Payout Overdue");

    // Cleared history lives behind the Cleared tab of the merged strikes table
    const strikesTable = wrapper.find('[data-testid="active-strikes-table"]');
    expect(strikesTable.exists()).toBe(true);
    expect(strikesTable.text()).not.toContain("CA-2026-010");
    await clickTab(wrapper, "History");
    expect(wrapper.text()).toContain("CA-2026-010");
    expect(wrapper.text()).toContain("Oct 10, 2026");
    expect(wrapper.text()).toContain(
      "Automatically cleared after employee signed and acknowledged CA-2026-010."
    );

    // Compliance Appeal Letter UI is completely removed
    expect(wrapper.find("form").exists()).toBe(false);
    expect(wrapper.text()).not.toContain("Compliance Appeal Letter");
    expect(wrapper.text()).not.toContain("Submit Appeal Letter");

    await clickTab(wrapper, "Active");
    // Strikes row action is an ellipsis dropdown (like ReimbursementsTable) with a Go to Record option
    const activeTable = wrapper.find('[data-testid="active-strikes-table"]');
    const menus = activeTable.findAllComponents(ActionDropdownMenu);
    expect(menus.length).toBe(2);
    expect(menus[0].find('button[aria-label="Actions"]').exists()).toBe(true);
    const actions = menus[0].props("actions");
    expect(actions.map((a) => a.label)).toEqual(["View", "Go to Record"]);
    actions[0].handler();
    await flushPromises();
    expect(wrapper.vm.viewingStrike?.id).toBe(21);
    actions[1].handler();
    expect(pushMock).toHaveBeenCalledWith("/cash-advances?view=44");
  });

  it("renders clear empty states when employee has 0 active and 0 cleared strikes", async () => {
    apiFetchMock.mockResolvedValueOnce(
      makeMeResponse({
        active_strikes_count: 0,
        standing: "clear",
        is_penalized: false,
        active_strikes: [],
        history_strikes: [],
        overdue_monetary_penalties: { total_amount: 0, records: [] },
      }),
    );

    const wrapper = mount(PenaltiesView);
    await flushPromises();

    expect(wrapper.find("h1").exists()).toBe(false);
    expect(wrapper.text()).not.toContain("Penalties (Active Strikes) apply to unsigned requests");
    expect(
      wrapper.findAll(".kpi-card").some((card) => card.text().includes("Total Strike Count"))
    ).toBe(false);
    expect(wrapper.find('[data-testid="penalty-status-banner"]').exists()).toBe(false);
    expect(wrapper.text()).toContain("No active strikes recorded. Your account is clear for submissions.");
    await clickTab(wrapper, "History");
    // Toolbar (search/filter/sort) stays visible even when History tab has no strikes
    expect(
      wrapper.find('input[placeholder="Search strikes by reference, reason, or trigger..."]').exists()
    ).toBe(true);
    expect(wrapper.text()).toContain("No cleared strikes on record yet.");
  });

  it("opens the settle modal for the advance named by settle_cash_advance_id and clears the query", async () => {
    routeState.query = { settle_cash_advance_id: "18" };
    apiFetchMock.mockResolvedValueOnce(
      makeMeResponse({
        overdue_monetary_penalties: {
          total_amount: 250,
          records: [],
          overdue_requests: [
            {
              cash_advance_id: 18,
              reference_no: "CA-2026-018",
              transfer_note_code: "PEN-2026-00018",
              days_overdue: 5,
              accrued_penalty: 250,
              paid_penalty: 0,
              unpaid_penalty: 250,
              settlement_status: "unsettled",
              latest_settlement: null,
            },
          ],
        },
      }),
    );

    const wrapper = mount(PenaltiesView);
    await flushPromises();

    expect(wrapper.vm.settlementModalOpen).toBe(true);
    expect(wrapper.vm.settlingItem?.cash_advance_id).toBe(18);
    expect(replaceMock).toHaveBeenCalledWith({ name: "Penalties", query: {} });
  });

  it("does not open the settle modal when the named advance is pending verification", async () => {
    routeState.query = { settle_cash_advance_id: "18" };
    apiFetchMock.mockResolvedValueOnce(
      makeMeResponse({
        overdue_monetary_penalties: {
          total_amount: 250,
          records: [],
          overdue_requests: [
            {
              cash_advance_id: 18,
              reference_no: "CA-2026-018",
              transfer_note_code: "PEN-2026-00018",
              days_overdue: 5,
              accrued_penalty: 250,
              paid_penalty: 0,
              unpaid_penalty: 250,
              settlement_status: "pending_verification",
              latest_settlement: null,
            },
          ],
        },
      }),
    );

    const wrapper = mount(PenaltiesView);
    await flushPromises();

    expect(wrapper.vm.settlementModalOpen).toBe(false);
    expect(wrapper.vm.settlingItem).toBeNull();
  });

  it("filters active strikes by search text and source module", async () => {
    apiFetchMock.mockResolvedValueOnce(makeMeResponse());

    const wrapper = mount(PenaltiesView);
    await flushPromises();

    const strikesTable = wrapper.find('[data-testid="active-strikes-table"]');
    expect(strikesTable.text()).toContain("CA-2026-044");
    expect(strikesTable.text()).toContain("RMB-2026-088");

    const searchInput = wrapper.find(
      'input[placeholder="Search strikes by reference, reason, or trigger..."]'
    );
    expect(searchInput.exists()).toBe(true);
    await searchInput.setValue("RMB-2026-088");
    await flushPromises();
    expect(strikesTable.text()).toContain("RMB-2026-088");
    expect(strikesTable.text()).not.toContain("CA-2026-044");

    await searchInput.setValue("");
    await flushPromises();
    await clickToolbarOption(wrapper, 0, "Reimbursement");
    expect(strikesTable.text()).toContain("RMB-2026-088");
    expect(strikesTable.text()).not.toContain("CA-2026-044");
  });

  it("filters overdue liquidation charges by search text and settlement status", async () => {
    apiFetchMock.mockResolvedValueOnce(
      makeMeResponse({
        overdue_monetary_penalties: {
          total_amount: 750,
          records: [],
          overdue_requests: [
            {
              cash_advance_id: 18,
              reference_no: "CA-2026-018",
              transfer_note_code: "PEN-2026-00018",
              days_overdue: 5,
              accrued_penalty: 250,
              paid_penalty: 0,
              unpaid_penalty: 250,
              settlement_status: "unsettled",
              latest_settlement: null,
            },
            {
              cash_advance_id: 19,
              reference_no: "CA-2026-019",
              transfer_note_code: "PEN-2026-00019",
              purpose: "Fuel advance for field work",
              days_overdue: 9,
              accrued_penalty: 500,
              paid_penalty: 0,
              unpaid_penalty: 500,
              settlement_status: "pending_verification",
              latest_settlement: null,
            },
          ],
        },
      })
    );

    const wrapper = mount(PenaltiesView);
    await flushPromises();

    const chargesTable = wrapper.find('[data-testid="overdue-requests-table"]');
    expect(chargesTable.exists()).toBe(true);
    expect(chargesTable.text()).toContain("CA-2026-018");
    expect(chargesTable.text()).toContain("CA-2026-019");

    // Settle is an ellipsis dropdown option (like Reimbursements); pending row has no menu
    const settleMenus = chargesTable.findAllComponents(ActionDropdownMenu);
    expect(settleMenus.length).toBe(1);
    expect(settleMenus[0].props("actions")[0].label).toBe("Settle");
    settleMenus[0].props("actions")[0].handler();
    await flushPromises();
    expect(wrapper.vm.settlementModalOpen).toBe(true);
    expect(wrapper.vm.settlingItem?.cash_advance_id).toBe(18);

    const searchInput = wrapper.find(
      'input[placeholder="Search charges by reference or purpose..."]'
    );
    expect(searchInput.exists()).toBe(true);
    await searchInput.setValue("Fuel advance");
    await flushPromises();
    expect(chargesTable.text()).toContain("CA-2026-019");
    expect(chargesTable.text()).not.toContain("CA-2026-018");

    await searchInput.setValue("");
    await flushPromises();
    await clickToolbarOption(wrapper, 0, "Pending Verification");
    expect(chargesTable.text()).toContain("CA-2026-019");
    expect(chargesTable.text()).not.toContain("CA-2026-018");
  });

  it("paginates the strikes table at 10 rows per page", async () => {
    const activeStrikes = Array.from({ length: 12 }, (_, i) => ({
      id: 100 + i,
      user_id: 5,
      cycle_number: 1,
      source_module: "cash_advance",
      source_id: 200 + i,
      source_reference: `CA-2026-${String(i + 1).padStart(3, "0")}`,
      trigger_type: "ca_unsigned_overdue",
      reason: `Unsigned strike ${i + 1}`,
      status: "active",
      issued_by_name: "System",
      redirect_path: `/cash-advances?view=${200 + i}`,
      created_at: "2026-11-25T10:00:00Z",
    }));
    apiFetchMock.mockResolvedValueOnce(
      makeMeResponse({
        active_strikes_count: 12,
        active_strikes: activeStrikes,
        history_strikes: [],
      })
    );

    const wrapper = mount(PenaltiesView);
    await flushPromises();

    const strikesTable = wrapper.find('[data-testid="active-strikes-table"]');
    expect(strikesTable.text()).toContain("CA-2026-001");
    expect(strikesTable.text()).not.toContain("CA-2026-012");
    expect(wrapper.text()).toContain("Showing 1-10 of 12 strikes");

    const nextButton = wrapper
      .findAll("button")
      .find((b) => b.text().trim() === "Next");
    expect(nextButton).toBeTruthy();
    await nextButton.trigger("click");
    await flushPromises();

    expect(strikesTable.text()).toContain("CA-2026-012");
    expect(strikesTable.text()).not.toContain("CA-2026-001");
  });
});
