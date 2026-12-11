// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import AuditView from "@/views/admin/AuditView.vue";

const { apiFetchMock } = vi.hoisted(() => ({ apiFetchMock: vi.fn() }));

vi.mock("@/utils/apiFetch", () => ({ apiFetch: apiFetchMock }));

const ROW = {
  id: "log-1",
  owner_id: 7,
  owner_name: "Juan Dela Cruz",
  actor_id: 9,
  actor_name: "Alex Reyes",
  actor_role: "Admin",
  action_type: "CLAIM_REVISED",
  label: "Revision Requested",
  tone: "warning",
  domain: "reimbursement",
  domain_label: "Reimbursement",
  entity_type: "reimbursement",
  entity_id: 42,
  ip_address: "192.168.1.10",
  comment: "Please attach itemized OR.",
  changes: [{ field: "Amount", before: "₱1,200.00", after: "₱1,500.00" }],
  created_at: "2026-10-20T09:30:00.000000Z",
};

function jsonResponse(body) {
  return { ok: true, status: 200, json: async () => body };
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

beforeEach(() => {
  apiFetchMock.mockReset();
  apiFetchMock.mockImplementation(async (url) => {
    if (String(url).includes("/employees")) {
      return jsonResponse({
        data: [{ id: 7, name: "Juan Dela Cruz" }],
        action_types: ["CLAIM_REVISED"],
      });
    }
    return jsonResponse({ data: [ROW], total: 1, current_page: 1, last_page: 1, per_page: 25 });
  });
});

describe("AuditView", () => {
  it("loads employees and audit logs from the API and renders owner + action", async () => {
    const wrapper = mount(AuditView, mountOptions);
    await flushPromises();

    expect(apiFetchMock).toHaveBeenCalledWith(expect.stringContaining("/serms/audit-logs/employees"));
    expect(apiFetchMock).toHaveBeenCalledWith(expect.stringContaining("/serms/audit-logs?"));
    expect(wrapper.text()).toContain("Juan Dela Cruz");
    expect(wrapper.text()).toContain("Revision Requested");
  });

  it("refetches with employee_id when the employee filter changes", async () => {
    const wrapper = mount(AuditView, mountOptions);
    await flushPromises();
    apiFetchMock.mockClear();

    const filtersBtn = wrapper.findAll("button").find((b) => b.text().includes("Filters"));
    await filtersBtn.trigger("click");
    await wrapper.find('[data-testid="audit-employee-filter"]').setValue("7");
    await flushPromises();

    expect(apiFetchMock).toHaveBeenCalledWith(expect.stringContaining("employee_id=7"));
  });

  it("opens a view modal with diff, comment, and IP when a row is clicked", async () => {
    const wrapper = mount(AuditView, mountOptions);
    await flushPromises();

    expect(wrapper.find('[data-testid="audit-log-detail"]').exists()).toBe(false);

    const row = wrapper.findAll("tbody tr").at(-1);
    expect(row).toBeTruthy();
    await row.trigger("click");
    await flushPromises();

    const detail = wrapper.find('[data-testid="audit-log-detail"]');
    expect(detail.exists()).toBe(true);
    expect(wrapper.find('[data-testid="base-modal-stub"]').exists()).toBe(true);
    expect(detail.text()).toContain("Employee");
    expect(detail.text()).toContain("IP Address");
    expect(detail.text()).toContain("Please attach itemized OR.");
    expect(detail.text()).toContain("Amount");
    expect(detail.text()).toContain("₱1,500.00");
    expect(detail.text()).toContain("192.168.1.10");

    const closeBtn = detail.findAll("button").find((b) => b.text().includes("Close"));
    await closeBtn.trigger("click");
    await flushPromises();
    expect(wrapper.find('[data-testid="audit-log-detail"]').exists()).toBe(false);
  });
});
