// @vitest-environment happy-dom
import { describe, it, expect, beforeEach, vi } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import PenaltyStrikeDetailsModal from "@/components/penalties/PenaltyStrikeDetailsModal.vue";

const apiFetchMock = vi.fn();

vi.mock("@/utils/apiFetch", () => ({
  apiFetch: (...args) => apiFetchMock(...args),
}));

const strike = {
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
  resolved_at: null,
  resolution_note: null,
};

const mountOptions = {
  global: {
    stubs: {
      BaseModal: {
        props: ["isOpen"],
        template: '<div v-if="isOpen" data-testid="base-modal-stub"><slot /></div>',
      },
    },
  },
};

describe("PenaltyStrikeDetailsModal", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    apiFetchMock.mockReset();
    apiFetchMock.mockResolvedValue({
      ok: true,
      json: async () => ({
        data: [
          {
            id: "log-1",
            domain: "penalty",
            domain_label: "Penalties & Strikes",
            action_type: "PENALTY_STRIKE_ISSUED",
            label: "Compliance Strike Issued",
            tone: "danger",
            actor_name: "System",
            actor_role: "System",
            comment: "Cash Advance CA-2026-044 remained unsigned 5 days after disbursement.",
            changes: [],
            created_at: "2026-11-25T10:00:00Z",
          },
        ],
      }),
    });
  });

  it("renders strike details, switches to audit trail tab, and emits go-to-record", async () => {
    const wrapper = mount(PenaltyStrikeDetailsModal, {
      ...mountOptions,
      props: { isOpen: true, strike },
    });
    await flushPromises();

    expect(apiFetchMock).toHaveBeenCalledWith("/api/serms/penalties/me/strikes/21/audit-trail");

    // Summary panel sits above the tab switch (like ReimbursementDetailsModal)
    const summary = wrapper.find('[data-testid="strike-summary-section"]');
    expect(summary.exists()).toBe(true);
    expect(summary.text()).toContain("Summary");
    const tabsEl = wrapper.find('[data-testid="modal-tab-details"]').element;
    const followingFlag = globalThis.Node?.DOCUMENT_POSITION_FOLLOWING ?? 4;
    expect(summary.element.compareDocumentPosition(tabsEl) & followingFlag).toBeTruthy();

    // Details tab (default): fields from the strike row, audit entries not yet shown
    expect(wrapper.text()).toContain("Unsigned Cash Advance Overdue");
    expect(wrapper.text()).toContain("CA-2026-044");
    expect(wrapper.text()).toContain("Cash Advance");
    expect(wrapper.text()).toContain("remained unsigned 5 days");
    expect(wrapper.text()).toContain("Nov 25, 2026");
    expect(wrapper.text()).toContain("System");
    expect(wrapper.text()).not.toContain("Compliance Strike Issued");

    // Audit Trail tab: fetched entries render via BaseAuditTrail
    const auditTab = wrapper.find('[data-testid="modal-tab-audit"]');
    expect(auditTab.exists()).toBe(true);
    await auditTab.trigger("click");
    await flushPromises();
    expect(wrapper.text()).toContain("Compliance Strike Issued");
    expect(wrapper.text()).toContain("System");

    // Footer Go to Record emits the redirect path and closes
    const goToBtn = wrapper
      .findAll("button")
      .find((b) => b.text().includes("Go to Record"));
    expect(goToBtn).toBeTruthy();
    await goToBtn.trigger("click");
    expect(wrapper.emitted("go-to-record")?.[0]).toEqual(["/cash-advances?view=44"]);
    expect(wrapper.emitted("close")?.length).toBeGreaterThan(0);
  });

  it("renders cleared strike resolution details from history rows", async () => {
    const wrapper = mount(PenaltyStrikeDetailsModal, {
      ...mountOptions,
      props: {
        isOpen: true,
        strike: {
          ...strike,
          id: 10,
          status: "reset",
          trigger_type: "rmb_unsigned_overdue",
          source_module: "reimbursement",
          source_reference: "RMB-2026-010",
          resolved_at: "2026-10-14T09:00:00Z",
          resolution_note:
            "Automatically cleared after employee signed and acknowledged RMB-2026-010.",
          redirect_path: "/reimbursements?view=10",
        },
      },
    });
    await flushPromises();

    expect(wrapper.text()).toContain("Unsigned Reimbursement Payout Overdue");
    expect(wrapper.text()).toContain("RMB-2026-010");
    expect(wrapper.text()).toContain("Oct 14, 2026");
    expect(wrapper.text()).toContain(
      "Automatically cleared after employee signed and acknowledged RMB-2026-010."
    );
  });
});
