// @vitest-environment happy-dom
import { describe, it, expect } from "vitest";
import { mount } from "@vue/test-utils";
import EmployeePenaltyDetailsModal from "@/components/penalties/EmployeePenaltyDetailsModal.vue";

function makeDetail(overrides = {}) {
  return {
    user: {
      id: 10,
      employee_id: "EMP-0010",
      name: "Juan Dela Cruz",
      email: "juan@example.com",
      department: "Sales",
      role: "employee",
      grade: "L2",
      avatar_url: null,
    },
    active_strikes_count: 1,
    standing: "penalized",
    is_penalized: true,
    totals: {
      active_strikes_count: 1,
      waived_strikes_count: 0,
      reset_strikes_count: 1,
      total_strikes_count: 2,
      overdue_monetary_total: 750,
      overdue_monetary_count: 15,
    },
    active_strikes: [
      {
        id: 501,
        cycle_number: 1,
        source_module: "cash_advance",
        source_id: 55,
        source_reference: "CA-2026-00055",
        redirect_path: "/cash-advances?view=55",
        trigger_type: "ca_unsigned_overdue",
        reason: "Cash Advance remained unsigned past grace period.",
        status: "active",
        issued_by_name: "System",
        created_at: "2026-11-24T08:00:00Z",
      },
    ],
    history_strikes: [
      {
        id: 401,
        cycle_number: 1,
        source_module: "reimbursement",
        source_id: 88,
        source_reference: "RMB-2026-00088",
        redirect_path: "/reimbursements?view=88",
        trigger_type: "rmb_unsigned_overdue",
        reason: "Reimbursement payout remained unsigned.",
        status: "reset",
        resolved_at: "2026-11-10T10:00:00Z",
        resolution_note: "Automatically cleared after employee signed and acknowledged RMB-2026-00088.",
        created_at: "2026-11-01T08:00:00Z",
      },
    ],
    all_strikes: [
      {
        id: 501,
        cycle_number: 1,
        source_module: "cash_advance",
        source_id: 55,
        source_reference: "CA-2026-00055",
        redirect_path: "/cash-advances?view=55",
        trigger_type: "ca_unsigned_overdue",
        reason: "Cash Advance remained unsigned past grace period.",
        status: "active",
        issued_by_name: "System",
        created_at: "2026-11-24T08:00:00Z",
      },
      {
        id: 401,
        cycle_number: 1,
        source_module: "reimbursement",
        source_id: 88,
        source_reference: "RMB-2026-00088",
        redirect_path: "/reimbursements?view=88",
        trigger_type: "rmb_unsigned_overdue",
        reason: "Reimbursement payout remained unsigned.",
        status: "reset",
        resolved_at: "2026-11-10T10:00:00Z",
        resolution_note: "Automatically cleared after employee signed and acknowledged RMB-2026-00088.",
        created_at: "2026-11-01T08:00:00Z",
      },
    ],
    overdue_monetary_penalties: {
      total_amount: 750,
      count: 15,
      records: Array.from({ length: 15 }, (_, idx) => ({
        id: idx + 1,
        cash_advance_id: 55,
        reference_no: "CA-2026-00055",
        redirect_path: "/cash-advances?view=55",
        days_overdue: idx + 1,
        penalty_amount: 50,
        created_at: "2026-11-20T00:00:00Z",
      })),
    },
    audit_trail: [
      {
        id: "log-1",
        domain: "penalty",
        domain_label: "Penalties & Strikes",
        action_type: "PENALTY_STRIKE_ISSUED",
        label: "Compliance Strike Issued",
        tone: "danger",
        actor_name: "System",
        actor_role: "System",
        comment: "Cash Advance remained unsigned past grace period.",
        changes: [],
        created_at: "2026-11-24T08:00:00Z",
      },
    ],
    ...overrides,
  };
}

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

describe("EmployeePenaltyDetailsModal", () => {
  it("renders summary metrics, strike filter, Go to Record emit, 10-row charges cap, and audit trail without Appeals tab", async () => {
    const detail = makeDetail();
    const wrapper = mount(EmployeePenaltyDetailsModal, {
      ...mountOptions,
      props: {
        isOpen: true,
        detail,
        isLoading: false,
        error: null,
      },
    });

    expect(wrapper.text()).toContain("Juan Dela Cruz");
    expect(wrapper.text()).toContain("Cleared Strikes");
    expect(wrapper.text()).toContain("PHP 750.00");
    expect(wrapper.find('[data-testid="modal-tab-appeals"]').exists()).toBe(false);

    // Strikes tab: Go to Record emits redirect_path
    const goToBtn = wrapper.find('[data-testid="strike-go-to-501"]');
    expect(goToBtn.exists()).toBe(true);
    await goToBtn.trigger("click");
    expect(wrapper.emitted("navigate-record")?.[0]).toEqual(["/cash-advances?view=55"]);

    // Filter strikes to active only
    await wrapper.find('[data-testid="modal-strike-status-filter"]').setValue("active");
    expect(wrapper.text()).toContain("CA-2026-00055");
    expect(wrapper.text()).not.toContain("RMB-2026-00088");

    // Overdue Charges tab: caps at 10 rows then expands to 15
    await wrapper.find('[data-testid="modal-tab-charges"]').trigger("click");
    expect(wrapper.findAll('[data-testid="charge-row"]')).toHaveLength(10);
    await wrapper.find('[data-testid="charges-expand-btn"]').trigger("click");
    expect(wrapper.findAll('[data-testid="charge-row"]')).toHaveLength(15);

    // Audit Trail tab renders BaseAuditTrail
    await wrapper.find('[data-testid="modal-tab-audit"]').trigger("click");
    expect(wrapper.text()).toContain("Compliance Strike Issued");

    // Footer Financial Overview button deep-links to /admin/employees?user=10
    await wrapper.find('[data-testid="modal-footer-financial-overview-btn"]').trigger("click");
    expect(wrapper.emitted("navigate-record")?.[1]).toEqual(["/admin/employees?user=10"]);
  });

  it("renders clean empty states across all 3 tabs for a spotless employee", async () => {
    const spotless = makeDetail({
      active_strikes_count: 0,
      standing: "clear",
      is_penalized: false,
      totals: {
        active_strikes_count: 0,
        waived_strikes_count: 0,
        reset_strikes_count: 0,
        total_strikes_count: 0,
        overdue_monetary_total: 0,
        overdue_monetary_count: 0,
      },
      active_strikes: [],
      history_strikes: [],
      all_strikes: [],
      overdue_monetary_penalties: { total_amount: 0, count: 0, records: [] },
      audit_trail: [],
    });

    const wrapper = mount(EmployeePenaltyDetailsModal, {
      ...mountOptions,
      props: {
        isOpen: true,
        detail: spotless,
        isLoading: false,
        error: null,
      },
    });

    expect(wrapper.text()).toContain("No compliance strikes recorded for this employee.");
    await wrapper.find('[data-testid="modal-tab-charges"]').trigger("click");
    expect(wrapper.text()).toContain("No overdue monetary penalty charges recorded.");
    await wrapper.find('[data-testid="modal-tab-audit"]').trigger("click");
    expect(wrapper.text()).toContain("No audit trail records found");
  });
});
