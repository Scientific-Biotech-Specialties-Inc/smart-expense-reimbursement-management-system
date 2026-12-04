// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import CmsRecurringExpensesPanel from "./CmsRecurringExpensesPanel.vue";

const mockApiFetch = vi.fn();
vi.mock("@/utils/apiFetch", () => ({
  apiFetch: (...args) => mockApiFetch(...args),
}));

const BaseModalStub = {
  props: ["isOpen", "title"],
  template: `<div v-if="isOpen" data-testid="base-modal"><slot /></div>`,
};

const ActionDropdownMenuStub = {
  props: ["actions"],
  template: `
    <div data-testid="row-actions">
      <button
        v-for="action in actions.filter((a) => a.visible !== false)"
        :key="action.label"
        type="button"
        @click="action.handler()"
      >
        {{ action.label }}
      </button>
    </div>
  `,
};

describe("CmsRecurringExpensesPanel", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  it("renders minimal table without raw JSON, opens View modal with details, and forwards to CMS", async () => {
    mockApiFetch.mockResolvedValueOnce({
      ok: true,
      json: async () => ({
        data: [
          {
            source_reference_id: "SERMS-REC-42",
            vendor_name: "Metro Calibration Services",
            tin_number: "111-222-333-000",
            default_category: "Field Service",
            occurrence_count: 4,
            total_spend: 80000,
            period_start: "2026-01-01",
            period_end: "2026-10-31",
            expense_items: [
              { date: "2026-02-10", amount: 20000, reference: "RMB-101" },
            ],
            forwarded_request: null,
          },
          {
            source_reference_id: "SERMS-REC-99",
            vendor_name: "Apex Lab Supplies",
            tin_number: "999-888-777-000",
            default_category: "Supplies",
            occurrence_count: 3,
            total_spend: 45000,
            period_start: "2026-03-01",
            period_end: "2026-09-15",
            expense_items: [],
            forwarded_request: {
              id: 88,
              contract_code: "CTR-APEX99",
              status: "Pending",
              supporting_expense_summary: JSON.stringify({
                vendor_name: "Apex Lab Supplies",
                expense_items: [{ date: "2026-03-01", amount: 15000, reference: "RMB-201" }],
              }),
            },
          },
        ],
      }),
    });

    const wrapper = mount(CmsRecurringExpensesPanel, {
      global: {
        stubs: {
          StatusBadge: true,
          BaseModal: BaseModalStub,
          ActionDropdownMenu: ActionDropdownMenuStub,
        },
      },
    });
    await flushPromises();

    // Minimal table shows vendor, occurrences, total spend, and contract code — never raw JSON
    expect(wrapper.text()).toContain("Metro Calibration Services");
    expect(wrapper.text()).toContain("4x");
    expect(wrapper.text()).toContain("CTR-APEX99");
    expect(wrapper.text()).not.toContain('"expense_items"');
    expect(wrapper.text()).not.toContain("111-222-333-000");

    // Search filters the table
    const searchInput = wrapper.find('input[placeholder*="Search vendor"]');
    await searchInput.setValue("Metro");
    expect(wrapper.text()).toContain("Metro Calibration Services");
    expect(wrapper.text()).not.toContain("Apex Lab Supplies");

    await searchInput.setValue("");
    expect(wrapper.text()).toContain("Apex Lab Supplies");

    // Open View modal via row action menu
    const viewButtons = wrapper.findAll('[data-testid="row-actions"] button').filter((b) => b.text() === "View");
    await viewButtons[0].trigger("click");

    const modal = wrapper.find('[data-testid="base-modal"]');
    expect(modal.exists()).toBe(true);
    expect(modal.text()).toContain("111-222-333-000");
    expect(modal.text()).toContain("Jan 1, 2026");
    expect(modal.text()).toContain("RMB-101");
    expect(modal.text()).toContain("Feb 10, 2026");

    // Forward to CMS from the View modal footer
    const forwardBtn = modal.findAll("button").find((b) => b.text().includes("Forward to CMS"));
    await forwardBtn.trigger("click");

    mockApiFetch.mockResolvedValueOnce({
      ok: true,
      json: async () => ({
        data: {
          id: 77,
          source_reference_id: "SERMS-REC-42",
          contract_code: "CRQ-2026-077",
          status: "Pending",
          supporting_expense_summary: JSON.stringify({
            vendor_name: "Metro Calibration Services",
            occurrence_count: 4,
          }),
          forwarded_at: "2026-11-14T10:00:00Z",
        },
      }),
    });

    const confirmBtn = wrapper.findAll("button").find((b) => b.text().includes("Confirm & Forward"));
    await confirmBtn.trigger("click");
    await flushPromises();

    expect(wrapper.text()).toContain("CRQ-2026-077");
    expect(wrapper.text()).not.toContain('"occurrence_count"');
  });
});
