// @vitest-environment happy-dom
import { describe, it, expect } from "vitest";
import { mount } from "@vue/test-utils";
import EmployeeOverviewDetailsModal from "@/components/employees/EmployeeOverviewDetailsModal.vue";

function makeOverviewDetail(overrides = {}) {
  return {
    period: "all",
    user: {
      id: 10,
      employee_id: "EMP-0010",
      name: "Juan Dela Cruz",
      email: "juan@example.com",
      department: "Sales",
      role: "employee",
      grade: "L2",
      avatar_url: null,
      last_login_at: "2026-12-07T10:15:00Z",
    },
    financials: {
      reimbursements: {
        accrued_total: 2900.5,
        accrued_count: 3,
        approved_total: 2500.5,
        approved_count: 2,
        pending_total: 400,
        pending_count: 1,
        rejected_total: 100,
        rejected_count: 1,
      },
      cash_advances: {
        disbursed_total: 8000,
        disbursed_count: 2,
        approved_total: 1000,
        approved_count: 1,
        pending_review_total: 500,
        pending_review_count: 1,
        pending_total: 1500,
        pending_count: 2,
        rejected_total: 0,
        rejected_count: 0,
        live_outstanding_balance: 3000,
        active_unliquidated_count: 1,
      },
      liquidations: {
        approved_total: 5000,
        approved_count: 1,
        pending_total: 1000,
        pending_count: 1,
        rejected_total: 0,
        rejected_count: 0,
      },
    },
    compliance: {
      active_strikes_count: 2,
      strike_limit: 3,
      total_strikes_count: 4,
      standing: "warning",
      is_penalized: false,
      pending_appeals_count: 0,
      overdue_monetary_total: 250,
      overdue_monetary_count: 5,
      penalty_redirect_path: "/admin/penalties?user=10",
    },
    reimbursements: [
      {
        id: 101,
        reference_no: "RMB-2026-00101",
        description: "Client travel fare",
        client_name: "Acme Corp",
        amount: 2500.5,
        date: "2026-12-02",
        status: "approved",
        redirect_path: "/reimbursements?view=101",
      },
      {
        id: 102,
        reference_no: "RMB-2026-00102",
        description: "Pending hotel",
        client_name: null,
        amount: 400,
        date: "2026-12-04",
        status: "pending",
        redirect_path: "/reimbursements?view=102",
      },
    ],
    cash_advances: [
      {
        id: 55,
        reference_no: "CA-2026-00055",
        purpose: "Regional site visit",
        client_name: "BioLab",
        amount: 5000,
        outstanding_balance: 3000,
        expected_disbursement_date: "2026-11-20",
        expected_liquidation_date: "2026-12-15",
        status: "disbursed",
        redirect_path: "/cash-advances?view=55",
      },
    ],
    liquidations: [
      {
        id: 77,
        reference_no: "LIQ-00077",
        cash_advance_id: 55,
        cash_advance_reference: "CA-2026-00055",
        cash_advance_purpose: "Regional site visit",
        total_expense_amount: 5000,
        outstanding_balance: 0,
        status: "liquidated",
        created_at: "2026-12-01T09:00:00Z",
        redirect_path: "/liquidations?view=77",
      },
    ],
    activity_trail: [
      {
        id: "log-1",
        domain: "reimbursement",
        domain_label: "Reimbursement · RMB-2026-00101",
        action_type: "CLAIM_APPROVED",
        label: "Approved",
        tone: "success",
        actor_name: "Elena Admin",
        actor_role: "Admin",
        comment: "Verified receipt.",
        changes: [],
        created_at: "2026-12-03T10:00:00Z",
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
      ImagePreviewModal: {
        props: ["modelValue", "src", "alt", "title", "zIndexClass"],
        template:
          '<div v-if="modelValue" data-testid="image-preview-modal-stub" :data-src="src" :data-title="title" :data-z="zIndexClass" />',
      },
    },
  },
};

describe("EmployeeOverviewDetailsModal", () => {
  it("renders summary totals, 4 tabs, status filters, and record deep-links without the live compliance bar", async () => {
    const detail = makeOverviewDetail();
    const wrapper = mount(EmployeeOverviewDetailsModal, {
      ...mountOptions,
      props: {
        isOpen: true,
        detail,
        isLoading: false,
        error: null,
      },
    });

    const header = wrapper.find('[data-testid="modal-header"]');
    expect(header.text()).toContain("Juan Dela Cruz");
    expect(header.text()).not.toContain("EMP-0010");
    expect(header.text()).not.toContain("juan@example.com");
    expect(header.text()).not.toContain("Warning");

    const summarySection = wrapper.find('[data-testid="modal-summary-section"]');
    expect(summarySection.exists()).toBe(true);
    expect(summarySection.text()).toContain("Employee Summary");
    expect(summarySection.text()).toContain("EMP-0010");
    expect(summarySection.text()).toContain("juan@example.com");
    expect(summarySection.text()).toContain("Sales");
    expect(summarySection.text()).toContain("Employee");
    expect(summarySection.text()).toContain("L2");
    expect(summarySection.text()).toContain("Dec 7, 2026");
    expect(summarySection.text()).toContain("Warning");
    expect(summarySection.text()).toContain("2/3");
    expect(summarySection.text()).toContain("PHP 250.00");

    expect(wrapper.findAll('[data-testid="employee-summary-card"]')).toHaveLength(4);
    expect(wrapper.html().indexOf('data-testid="employee-summary-card"')).toBeLessThan(
      wrapper.html().indexOf('data-testid="modal-summary-section"'),
    );
    expect(wrapper.text()).toContain("Total Accrued");
    expect(wrapper.text()).toContain("PHP 2,900.50");
    expect(wrapper.text()).toContain("PHP 2,500.50");
    expect(wrapper.text()).toContain("PHP 400.00");
    expect(wrapper.text()).toContain("PHP 100.00");
    expect(wrapper.text()).not.toContain("Live Compliance:");
    expect(wrapper.text()).not.toContain("Open in Penalty Management");
    expect(wrapper.find('[data-testid="open-penalty-management-btn"]').exists()).toBe(false);

    // Tab 1 (Reimbursements): standard Filters popover + search + Open deep-link
    expect(wrapper.text()).toContain("Showing 2 of 2 records");
    const modalSearch = wrapper.find('[data-testid="modal-records-toolbar"] input');
    await modalSearch.setValue("Jollibee");
    expect(wrapper.text()).toContain("No reimbursements recorded");
    await modalSearch.setValue("Client travel");
    expect(wrapper.text()).toContain("RMB-2026-00101");
    await modalSearch.setValue("");

    const filtersBtn = wrapper
      .find('[data-testid="modal-records-toolbar"]')
      .findAll("button")
      .find((b) => b.text().trim() === "Filters");
    expect(filtersBtn).toBeDefined();
    await filtersBtn.trigger("click");
    const approvedOpt = wrapper
      .find('[data-testid="modal-records-toolbar"]')
      .findAll("button")
      .find((b) => b.text().trim() === "Approved / Paid");
    expect(approvedOpt).toBeDefined();
    await approvedOpt.trigger("click");

    expect(wrapper.text()).toContain("RMB-2026-00101");
    expect(wrapper.text()).not.toContain("RMB-2026-00102");

    await wrapper.find('[data-testid="rmb-open-101"]').trigger("click");
    expect(wrapper.emitted("navigate-record")?.[0]).toEqual(["/reimbursements?view=101"]);

    // Tab 2 (Cash Advances): tab-specific cards + click Open
    await wrapper.find('[data-testid="modal-tab-cash_advances"]').trigger("click");
    expect(wrapper.findAll('[data-testid="employee-summary-card"]')).toHaveLength(4);
    expect(wrapper.html().indexOf('data-testid="employee-summary-card"')).toBeLessThan(
      wrapper.html().indexOf('data-testid="modal-summary-section"'),
    );
    expect(wrapper.text()).toContain("Total Disbursed");
    expect(wrapper.text()).toContain("PHP 8,000.00");
    expect(wrapper.text()).toContain("PHP 1,000.00");
    expect(wrapper.text()).toContain("PHP 500.00");
    expect(wrapper.text()).toContain("CA-2026-00055");
    await wrapper.find('[data-testid="ca-open-55"]').trigger("click");
    expect(wrapper.emitted("navigate-record")?.[1]).toEqual(["/cash-advances?view=55"]);

    // Tab 3 (Liquidations): tab-specific cards + click Open
    await wrapper.find('[data-testid="modal-tab-liquidations"]').trigger("click");
    expect(wrapper.findAll('[data-testid="employee-summary-card"]')).toHaveLength(4);
    expect(wrapper.html().indexOf('data-testid="employee-summary-card"')).toBeLessThan(
      wrapper.html().indexOf('data-testid="modal-summary-section"'),
    );
    expect(wrapper.text()).toContain("Total Liquidated");
    expect(wrapper.text()).toContain("PHP 5,000.00");
    expect(wrapper.text()).toContain("PHP 3,000.00");
    expect(wrapper.text()).toContain("LIQ-00077");
    await wrapper.find('[data-testid="liq-open-77"]').trigger("click");
    expect(wrapper.emitted("navigate-record")?.[2]).toEqual(["/liquidations?view=77"]);

    // Tab 4 (Activity Log): tab-specific cards + BaseAuditTrail
    await wrapper.find('[data-testid="modal-tab-audit"]').trigger("click");
    expect(wrapper.findAll('[data-testid="employee-summary-card"]')).toHaveLength(4);
    expect(wrapper.html().indexOf('data-testid="employee-summary-card"')).toBeLessThan(
      wrapper.html().indexOf('data-testid="modal-summary-section"'),
    );
    expect(wrapper.text()).toContain("Total Logged Events");
    expect(wrapper.text()).toContain("Verified receipt.");
  });

  it("renders clean empty states across all 4 tabs for a zero-activity employee", async () => {
    const emptyDetail = makeOverviewDetail({
      financials: {
        reimbursements: { approved_total: 0, approved_count: 0, pending_total: 0, pending_count: 0, rejected_total: 0, rejected_count: 0 },
        cash_advances: { disbursed_total: 0, disbursed_count: 0, pending_total: 0, pending_count: 0, rejected_total: 0, rejected_count: 0, live_outstanding_balance: 0, active_unliquidated_count: 0 },
        liquidations: { approved_total: 0, approved_count: 0, pending_total: 0, pending_count: 0, rejected_total: 0, rejected_count: 0 },
      },
      compliance: {
        active_strikes_count: 0,
        strike_limit: 3,
        total_strikes_count: 0,
        standing: "clear",
        is_penalized: false,
        pending_appeals_count: 0,
        overdue_monetary_total: 0,
        overdue_monetary_count: 0,
        penalty_redirect_path: "/admin/penalties?user=10",
      },
      reimbursements: [],
      cash_advances: [],
      liquidations: [],
      activity_trail: [],
    });

    const wrapper = mount(EmployeeOverviewDetailsModal, {
      ...mountOptions,
      props: {
        isOpen: true,
        detail: emptyDetail,
        isLoading: false,
        error: null,
      },
    });

    expect(wrapper.text()).toContain("No reimbursements recorded");
    await wrapper.find('[data-testid="modal-tab-cash_advances"]').trigger("click");
    expect(wrapper.text()).toContain("No cash advances recorded");
    await wrapper.find('[data-testid="modal-tab-liquidations"]').trigger("click");
    expect(wrapper.text()).toContain("No liquidations recorded");
    await wrapper.find('[data-testid="modal-tab-audit"]').trigger("click");
    expect(wrapper.text()).toContain("No audit trail records found");
    expect(wrapper.find('[data-testid="avatar-preview-trigger"]').exists()).toBe(false);
  });

  it("opens ImagePreviewModal when clicking the employee profile avatar", async () => {
    const detail = makeOverviewDetail();
    detail.user.avatar_url = "https://cdn.example.com/avatars/juan.png";

    const wrapper = mount(EmployeeOverviewDetailsModal, {
      ...mountOptions,
      props: {
        isOpen: true,
        detail,
        isLoading: false,
        error: null,
      },
    });

    const trigger = wrapper.find('[data-testid="avatar-preview-trigger"]');
    expect(trigger.exists()).toBe(true);
    expect(wrapper.find('[data-testid="image-preview-modal-stub"]').exists()).toBe(false);

    await trigger.trigger("click");

    const preview = wrapper.find('[data-testid="image-preview-modal-stub"]');
    expect(preview.exists()).toBe(true);
    expect(preview.attributes("data-src")).toBe("https://cdn.example.com/avatars/juan.png");
    expect(preview.attributes("data-title")).toBe("Juan Dela Cruz - Profile Photo");
    expect(preview.attributes("data-z")).toBe("z-[110]");
  });

  it("renders BasePagination on populated tables and paginates at 10 rows per page", async () => {
    const manyReimbursements = Array.from({ length: 12 }, (_, idx) => ({
      id: idx + 1,
      reference_no: `RMB-2026-${String(idx + 1).padStart(5, "0")}`,
      description: `Expense item ${idx + 1}`,
      client_name: null,
      amount: 100 + idx,
      date: "2026-12-01",
      status: "approved",
      redirect_path: `/reimbursements?view=${idx + 1}`,
    }));

    const detail = makeOverviewDetail({ reimbursements: manyReimbursements });
    const wrapper = mount(EmployeeOverviewDetailsModal, {
      ...mountOptions,
      props: {
        isOpen: true,
        detail,
        isLoading: false,
        error: null,
      },
    });

    expect(wrapper.text()).toContain("Showing 1-10 of 12 records");
    expect(wrapper.text()).toContain("1 / 2");
    expect(wrapper.findAll("tbody tr")).toHaveLength(10);
    expect(wrapper.text()).toContain("RMB-2026-00001");
    expect(wrapper.text()).not.toContain("RMB-2026-00011");

    const nextBtn = wrapper.findAll("button").find((b) => b.text().trim() === "Next");
    expect(nextBtn).toBeDefined();
    await nextBtn.trigger("click");

    expect(wrapper.text()).toContain("Showing 11-12 of 12 records");
    expect(wrapper.text()).toContain("2 / 2");
    expect(wrapper.findAll("tbody tr")).toHaveLength(2);
    expect(wrapper.text()).toContain("RMB-2026-00011");
    expect(wrapper.text()).not.toContain("RMB-2026-00001");

    // Switching to Cash Advances (1 record) still renders standard pagination footer
    await wrapper.find('[data-testid="modal-tab-cash_advances"]').trigger("click");
    expect(wrapper.text()).toContain("Showing 1-1 of 1 records");
    expect(wrapper.text()).toContain("1 / 1");
  });

  it("handles avatar load error fallback, explicit rejected status matching, tabpanel aria linkage, and stale-error visibility", async () => {
    const detail = makeOverviewDetail({
      reimbursements: [
        ...makeOverviewDetail().reimbursements,
        {
          id: 103,
          reference_no: "RMB-2026-00103",
          description: "Rejected receipt",
          client_name: null,
          amount: 100,
          date: "2026-12-05",
          status: "rejected",
          redirect_path: "/reimbursements?view=103",
        },
        {
          id: 104,
          reference_no: "RMB-2026-00104",
          description: "Draft future status",
          client_name: null,
          amount: 50,
          date: "2026-12-05",
          status: "draft",
          redirect_path: "/reimbursements?view=104",
        },
      ],
    });
    detail.user.avatar_url = "https://cdn.example.com/avatars/broken.png";

    const wrapper = mount(EmployeeOverviewDetailsModal, {
      ...mountOptions,
      props: {
        isOpen: true,
        detail,
        isLoading: false,
        error: null,
      },
    });

    // Tabpanel ARIA linkage
    const panel = wrapper.find('[role="tabpanel"]');
    expect(panel.exists()).toBe(true);
    expect(panel.attributes("id")).toBe("overview-panel-reimbursements");
    expect(panel.attributes("aria-labelledby")).toBe("overview-tab-reimbursements");

    // Broken avatar image falls back to initials and hides lightbox trigger
    const avatarImg = wrapper.find('[data-testid="avatar-preview-trigger"] img');
    expect(avatarImg.exists()).toBe(true);
    await avatarImg.trigger("error");
    expect(wrapper.find('[data-testid="avatar-preview-trigger"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="modal-header"]').text()).toContain("JD");

    // Rejected filter only matches explicit rejected statuses (excludes unknown 'draft')
    const filtersBtn = wrapper
      .find('[data-testid="modal-records-toolbar"]')
      .findAll("button")
      .find((b) => b.text().trim() === "Filters");
    await filtersBtn.trigger("click");
    const rejectedOpt = wrapper
      .find('[data-testid="modal-records-toolbar"]')
      .findAll("button")
      .find((b) => b.text().trim() === "Rejected");
    await rejectedOpt.trigger("click");
    expect(wrapper.text()).toContain("RMB-2026-00103");
    expect(wrapper.text()).not.toContain("RMB-2026-00104");

    // Non-404 error overrides stale detail instead of hiding the alert
    await wrapper.setProps({ error: "Server error loading employee." });
    expect(wrapper.find('[role="alert"]').text()).toContain("Server error loading employee.");
    expect(wrapper.text()).not.toContain("RMB-2026-00103");
  });

  it("displays formatted Medium Date single-day and range labels when period is custom", async () => {
    const wrapper = mount(EmployeeOverviewDetailsModal, {
      ...mountOptions,
      props: {
        isOpen: true,
        detail: makeOverviewDetail({
          period: "custom",
          date_from: "2026-11-20",
          date_to: "2026-11-20",
        }),
        isLoading: false,
        error: null,
      },
    });

    expect(wrapper.text()).toContain("Period: Nov 20, 2026");

    await wrapper.setProps({
      detail: makeOverviewDetail({
        period: "custom",
        date_from: "2026-11-10",
        date_to: "2026-11-20",
      }),
    });

    expect(wrapper.text()).toContain("Period: Nov 10, 2026 to Nov 20, 2026");
  });
});
