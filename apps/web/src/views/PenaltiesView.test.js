// @vitest-environment happy-dom
import { describe, it, expect, beforeEach, vi } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import PenaltiesView from "@/views/PenaltiesView.vue";

const pushMock = vi.fn();
const apiFetchMock = vi.fn();

vi.mock("vue-router", () => ({
  useRouter: () => ({
    push: pushMock,
  }),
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

describe("PenaltiesView", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    pushMock.mockReset();
    apiFetchMock.mockReset();
  });

  it("renders standing counter, active strikes redirect, monetary charges, and cleared history without appeal forms", async () => {
    apiFetchMock.mockResolvedValueOnce(makeMeResponse());

    const wrapper = mount(PenaltiesView);
    await flushPromises();

    expect(wrapper.find('[data-testid="standing-counter"]').text()).toBe("2");
    const strikeCard = wrapper
      .findAll(".kpi-card")
      .find((card) => card.text().includes("Total Strike Count"));
    expect(strikeCard.text()).toContain("Total Strike Count");
    expect(strikeCard.text()).toContain("3");
    expect(wrapper.find('[data-testid="monetary-total"]').text()).toBe("PHP 1,250.00");
    expect(wrapper.text()).toContain("CA-2026-044");
    expect(wrapper.text()).toContain("RMB-2026-088");
    expect(wrapper.text()).toContain("CA-2026-018");
    expect(wrapper.text()).toContain("Nov 25, 2026");
    expect(wrapper.text()).toContain("Oct 14, 2026");
    expect(wrapper.text()).toContain("Unsigned Reimbursement Payout Overdue");

    // Compliance Appeal Letter UI is completely removed
    expect(wrapper.find("form").exists()).toBe(false);
    expect(wrapper.text()).not.toContain("Compliance Appeal Letter");
    expect(wrapper.text()).not.toContain("Submit Appeal Letter");

    const redirectButtons = wrapper
      .findAll("button")
      .filter((b) => b.text().includes("Go to Record"));
    expect(redirectButtons.length).toBeGreaterThan(0);
    await redirectButtons[0].trigger("click");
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

    expect(wrapper.find('[data-testid="standing-counter"]').text()).toBe("0");
    const strikeCard = wrapper
      .findAll(".kpi-card")
      .find((card) => card.text().includes("Total Strike Count"));
    expect(strikeCard.text()).toContain("0");
    expect(wrapper.find('[data-testid="penalty-status-banner"]').exists()).toBe(false);
    expect(wrapper.text()).toContain("No active strikes recorded. Your account is clear for submissions.");
    expect(wrapper.text()).toContain("No cleared strikes on record yet.");
  });
});
