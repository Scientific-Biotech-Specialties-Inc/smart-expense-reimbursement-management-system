// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach, afterEach } from "vitest";
import { mount } from "@vue/test-utils";
import ReimbursementDetailsModal from "./ReimbursementDetailsModal.vue";
import ActionDropdownMenu from "@/components/base/ActionDropdownMenu.vue";
import DaysLeftBadge from "@/components/base/DaysLeftBadge.vue";
import SbsiReportPreviewModal from "@/components/base/SbsiReportPreviewModal.vue";
import ImagePreviewModal from "@/components/base/ImagePreviewModal.vue";
import * as pdfGen from "@/utils/sbsiPdfGenerator";
import { createPinia, setActivePinia } from "pinia";

const mockFetchPayoutProofUrl = vi.fn();
vi.mock("@/stores/reimbursement", () => ({
  useReimbursementStore: () => ({
    fetchPayoutProofUrl: mockFetchPayoutProofUrl,
  }),
}));

const authState = {
  isAdmin: true,
  user: { id: "admin-1", name: "Admin User" },
};

vi.mock("@/stores/auth", () => ({
  useAuthStore: () => authState,
}));

describe("ReimbursementDetailsModal — Notes & Explanation Section", () => {
  it("displays the custom user comment on admin side when present", () => {
    const wrapper = mount(ReimbursementDetailsModal, {
      props: {
        viewingRecord: {
          id: 1,
          status: "pending",
          description: "Client Lunch",
          user_comment: "Lunch meeting with clients from Acme Corp.",
          user: { name: "John Doe" },
          amount: 1500,
          receipts: [],
        },
        modalLoading: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseReceiptImage: true,
        },
      },
    });

    const notesSection = wrapper.find('[data-testid="modal-notes-section"]');
    expect(notesSection.exists()).toBe(true);
    expect(notesSection.text()).toContain("User Comment");
    expect(notesSection.text()).toContain("Lunch meeting with clients from Acme Corp.");
  });

  it("displays Reviewer / Admin Note when admin_notes or rejection_comment is present", () => {
    const wrapper = mount(ReimbursementDetailsModal, {
      props: {
        viewingRecord: {
          id: 12,
          status: "revise",
          description: "Site visit",
          user_comment: null,
          rejection_comment: "Attach clearer VAT TIN photo.",
          user: { name: "Jane Smith" },
          amount: 950,
          receipts: [],
        },
        modalLoading: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseReceiptImage: true,
        },
      },
    });

    const notesSection = wrapper.find('[data-testid="modal-notes-section"]');
    expect(notesSection.exists()).toBe(true);
    expect(notesSection.text()).toContain("Attach clearer VAT TIN photo.");
  });

  it("displays 'No notes provided' fallback when neither user_comment nor reviewer note is present", () => {
    const wrapper = mount(ReimbursementDetailsModal, {
      props: {
        viewingRecord: {
          id: 2,
          status: "pending",
          description: "Office Supplies",
          user_comment: null,
          admin_notes: null,
          rejection_comment: null,
          user: { name: "Jane Smith" },
          amount: 500,
          receipts: [],
        },
        modalLoading: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseReceiptImage: true,
        },
      },
    });

    const notesSection = wrapper.find('[data-testid="modal-notes-section"]');
    expect(notesSection.exists()).toBe(true);
    expect(notesSection.text()).toContain("No notes provided");
  });

  it("renders Export Report button beside Receipts header in default Receipts tab (G2-055, G2-058)", () => {
    const wrapper = mount(ReimbursementDetailsModal, {
      props: {
        viewingRecord: {
          id: 42,
          status: "approved",
          description: "Client Dinner",
          user_comment: "Team dinner",
          user: { name: "John Doe" },
          amount: 2400,
          receipts: [],
        },
        modalLoading: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseReceiptImage: true,
        },
      },
    });

    const exportBtn = wrapper.find('[data-testid="export-reimbursement-report-btn"]');
    expect(exportBtn.exists()).toBe(true);
    expect(exportBtn.text()).toContain("Export Report");
    expect(wrapper.text()).toContain("No receipts attached.");
  });
});

describe("ReimbursementDetailsModal — Unified Vertical Layout, Tabs & Summary", () => {
  it("enforces vertical order: Alert Banner -> Roadmap -> Summary -> Notes -> BaseModalTabs", () => {
    authState.isAdmin = false;
    authState.user = { id: 10, name: "Employee User" };

    const wrapper = mount(ReimbursementDetailsModal, {
      props: {
        viewingRecord: {
          id: 77,
          status: "revise",
          user_id: 10,
          user: { id: 10, name: "Employee User" },
          amount: 3200,
          admin_notes: "Please attach itemized OR.",
          vendor_audit_required: true,
          unverified_vendors: ["Corner Store"],
          secondary_audit_confirmed_at: "2026-11-14T10:00:00Z",
          receipts: [],
          audit_trail: [],
        },
        modalLoading: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseReceiptImage: true,
        },
      },
    });

    const html = wrapper.html();
    const bannerIdx = html.indexOf("Needs Revision");
    const auditChipIdx = html.indexOf('data-testid="verified-vendor-chip"');
    const roadmapIdx = html.indexOf('aria-label="Reimbursement Timeline"');
    const tabsIdx = html.indexOf('data-testid="modal-tab-receipts"');
    const notesIdx = html.indexOf('data-testid="modal-notes-section"');
    const summaryIdx = html.indexOf('data-testid="modal-summary-section"');

    expect(bannerIdx).toBeGreaterThan(-1);
    expect(auditChipIdx).toBeGreaterThan(-1);
    expect(roadmapIdx).toBeGreaterThan(bannerIdx);
    expect(roadmapIdx).toBeGreaterThan(auditChipIdx);
    expect(summaryIdx).toBeGreaterThan(roadmapIdx);
    expect(notesIdx).toBeGreaterThan(summaryIdx);
    expect(tabsIdx).toBeGreaterThan(notesIdx);
  });

  it("switches between Receipts, Report Attachment, and Audit Trail tabs and resets to Receipts when viewingRecord changes", async () => {
    authState.isAdmin = true;
    authState.user = { id: "admin-1", name: "Admin User" };

    const wrapper = mount(ReimbursementDetailsModal, {
      props: {
        viewingRecord: {
          id: 88,
          status: "pending",
          user: { name: "Alex Cruz" },
          amount: 1200,
          receipts: [
            {
              id: "r-1",
              vendor_name: "Jollibee",
              invoice_number: "INV-001",
              total_amount: 1200,
              currency: "PHP",
              status: "verified",
            },
          ],
          audit_trail: [
            {
              id: "t-1",
              action_type: "CLAIM_SUBMITTED",
              label: "Claim Submitted via Portal",
              actor_name: "Alex Cruz",
              created_at: "2026-10-20T08:00:00Z",
            },
          ],
        },
        modalLoading: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseReceiptImage: true,
        },
      },
    });

    const receiptsTab = wrapper.find('[data-testid="modal-tab-receipts"]');
    const reportTab = wrapper.find('[data-testid="modal-tab-report"]');
    const auditTab = wrapper.find('[data-testid="modal-tab-audit"]');

    expect(receiptsTab.exists()).toBe(true);
    expect(receiptsTab.text()).toContain("Receipts");
    expect(receiptsTab.text()).toContain("1");
    expect(reportTab.text()).toContain("Report Attachment");
    expect(auditTab.text()).toContain("Audit Trail");
    expect(auditTab.text()).toContain("1");

    // Default tab is receipts
    expect(wrapper.text()).toContain("Jollibee");
    expect(wrapper.text()).not.toContain("No report attachment uploaded.");
    expect(wrapper.text()).not.toContain("Claim Submitted via Portal");

    // Switch to report tab (empty state)
    await reportTab.trigger("click");
    expect(wrapper.text()).toContain("No report attachment uploaded.");
    expect(wrapper.find('[data-testid="modal-notes-section"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="modal-summary-section"]').exists()).toBe(true);

    // Switch to audit tab
    await auditTab.trigger("click");
    expect(wrapper.text()).toContain("Claim Submitted via Portal");
    expect(wrapper.find('[data-testid="modal-notes-section"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="modal-summary-section"]').exists()).toBe(true);

    // Changing viewingRecord resets activeTab back to 'receipts'
    await wrapper.setProps({
      viewingRecord: {
        id: 89,
        status: "pending",
        user: { name: "Bea Lim" },
        amount: 450,
        receipts: [],
        audit_trail: [],
      },
    });
    expect(receiptsTab.attributes("aria-selected")).toBe("true");
    expect(wrapper.text()).toContain("No receipts attached.");
  });

  it("renders consolidated metadata and financial breakdown in Summary section with Medium Date format", () => {
    const wrapper = mount(ReimbursementDetailsModal, {
      props: {
        viewingRecord: {
          id: 90,
          status: "approved",
          user: { name: "Carlos Reyes" },
          event_type: "Client Presentation",
          contract_id: 501,
          client_name: "Globe Business",
          ticket_id: 77,
          ticket_number: "TKT-0077",
          approved_by: "Maria Santos",
          approved_at: "2026-10-20T09:15:00Z",
          amount: 4500,
          currency: "PHP",
          receipts: [{ id: 1, total_amount: 2000 }, { id: 2, total_amount: 2500 }],
        },
        modalLoading: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseReceiptImage: true,
        },
      },
    });

    const summary = wrapper.find('[data-testid="modal-summary-section"]');
    expect(summary.exists()).toBe(true);
    expect(summary.text()).toContain("Carlos Reyes");
    expect(summary.text()).toContain("Client Presentation");
    expect(summary.text()).toContain("Globe Business (Contract #501)");
    expect(summary.text()).toContain("Linked Support Ticket (TS)");
    expect(summary.text()).toContain("Ticket TKT-0077");
    expect(summary.text()).toContain("Maria Santos");
    expect(summary.text()).toContain("Oct 20, 2026");
    expect(summary.text()).toContain("Total Claim Amount");
    expect(summary.text()).toContain("4,500.00");

    const totalClaimRow = summary.find('[data-testid="summary-total-claim-row"]');
    expect(totalClaimRow.exists()).toBe(true);
    expect(totalClaimRow.classes()).toContain("justify-end");
  });
});

describe("ReimbursementDetailsModal — Edit & Resubmit button for revised reimbursements", () => {
  it("renders Edit & Resubmit button and Needs Revision banner when employee views revised reimbursement", async () => {
    authState.isAdmin = false;
    authState.user = { id: 10, name: "Employee User" };

    const record = {
      id: 99,
      status: "revise",
      user_id: 10,
      description: "Travel expenses",
      amount: 1200,
      admin_notes: "Please upload official receipts.",
      receipts: [],
    };

    const wrapper = mount(ReimbursementDetailsModal, {
      props: {
        viewingRecord: record,
        modalLoading: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseReceiptImage: true,
        },
      },
    });

    expect(wrapper.text()).toContain("Needs Revision");
    expect(wrapper.text()).toContain("Please upload official receipts.");
    const editBtn = wrapper.find('[data-testid="edit-resubmit-btn"]');
    expect(editBtn.exists()).toBe(true);
    expect(editBtn.text()).toContain("Edit & Resubmit");

    await editBtn.trigger("click");
    expect(wrapper.emitted("edit")).toBeTruthy();
    expect(wrapper.emitted("edit")[0][0]).toEqual(expect.objectContaining({ id: 99 }));
  });

  it("does not render Edit & Resubmit button when status is pending", () => {
    authState.isAdmin = false;
    authState.user = { id: 10, name: "Employee User" };

    const wrapper = mount(ReimbursementDetailsModal, {
      props: {
        viewingRecord: {
          id: 100,
          status: "pending",
          user_id: 10,
          description: "Pending claim",
          amount: 500,
          receipts: [],
        },
        modalLoading: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseReceiptImage: true,
        },
      },
    });

    expect(wrapper.text()).not.toContain("Edit & Resubmit");
  });

  it("does not render Edit & Resubmit button when admin views someone else's revised claim", () => {
    authState.isAdmin = true;
    authState.user = { id: 1, name: "Admin User" };

    const wrapper = mount(ReimbursementDetailsModal, {
      props: {
        viewingRecord: {
          id: 101,
          status: "revise",
          user_id: 10,
          description: "Employee claim",
          amount: 800,
          admin_notes: "Fix receipt",
          receipts: [],
        },
        modalLoading: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseReceiptImage: true,
        },
      },
    });

    expect(wrapper.text()).not.toContain("Edit & Resubmit");
  });

  it("renders Edit & Resubmit button when admin views their OWN revised claim", async () => {
    authState.isAdmin = true;
    authState.user = { id: 1, name: "Admin User" };

    const record = {
      id: 102,
      status: "revise",
      user_id: 1,
      user: { id: 1, name: "Admin User" },
      description: "Admin's own claim",
      amount: 1500,
      admin_notes: "Please re-attach summary",
      receipts: [],
    };

    const wrapper = mount(ReimbursementDetailsModal, {
      props: {
        viewingRecord: record,
        modalLoading: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseReceiptImage: true,
        },
      },
    });

    const editBtn = wrapper.find('[data-testid="edit-resubmit-btn"]');
    expect(editBtn.exists()).toBe(true);
    expect(editBtn.text()).toContain("Edit & Resubmit");

    await editBtn.trigger("click");
    expect(wrapper.emitted("edit")).toBeTruthy();
    expect(wrapper.emitted("edit")[0][0]).toEqual(expect.objectContaining({ id: 102 }));
  });

  it("renders BaseAuditTrail section with audit events inside Audit Trail tab", async () => {
    const wrapper = mount(ReimbursementDetailsModal, {
      props: {
        viewingRecord: {
          id: 5,
          status: "pending",
          description: "Office Supplies",
          user: { name: "Jane Doe" },
          amount: 500,
          receipts: [],
          audit_trail: [
            {
              id: "trail-1",
              action_type: "CLAIM_SUBMITTED",
              label: "Submitted for Finance Review",
              actor_name: "Jane Doe",
              created_at: "2026-10-20T08:00:00Z",
            },
          ],
        },
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseReceiptImage: true,
        },
      },
    });

    expect(wrapper.text()).not.toContain("Submitted for Finance Review");
    await wrapper.find('[data-testid="modal-tab-audit"]').trigger("click");
    expect(wrapper.text()).toContain("Audit Trail");
    expect(wrapper.text()).toContain("Jane Doe");
    expect(wrapper.text()).toContain("Submitted for Finance Review");
  });

  describe("Admin Modal Button Sizing Guardrails", () => {
    it("renders ActionDropdownMenu (same as Cash Advance) and Approve Claim button intrinsically with sm:justify-end", () => {
      authState.isAdmin = true;
      authState.user = { id: "admin-1", name: "Admin User" };

      const wrapper = mount(ReimbursementDetailsModal, {
        props: {
          viewingRecord: {
            id: 201,
            status: "pending",
            user: { id: "user-2", name: "Employee" },
            amount: 1000,
            receipts: [],
          },
        },
        global: {
          stubs: {
            StatusBadge: true,
            BaseReceiptImage: true,
          },
        },
      });

      const footer = wrapper.find("footer");
      expect(footer.exists()).toBe(true);
      expect(footer.classes()).toContain("sm:justify-end");

      const approveBtn = wrapper.findAll("button").find((b) => b.text().includes("Approve Claim"));
      expect(approveBtn).toBeDefined();
      expect(approveBtn.classes()).not.toContain("flex-1");
      expect(approveBtn.classes()).toContain("px-5");

      const actionsMenu = wrapper.findComponent(ActionDropdownMenu);
      expect(actionsMenu.exists()).toBe(true);
      expect(actionsMenu.props("label")).toBe("Actions");
      expect(actionsMenu.props("side")).toBe("top");
      expect(actionsMenu.props("align")).toBe("end");
      expect(wrapper.find("select").exists()).toBe(false);

      const actionsTrigger = actionsMenu.find('button[title="Actions"]');
      expect(actionsTrigger.exists()).toBe(true);
      expect(actionsTrigger.text()).toContain("Actions");
      expect(actionsTrigger.element.parentElement.classList.contains("flex-1")).toBe(false);
    });

    it("wires Request Revision, Reject, and conditional Revert to Pending through ActionDropdownMenu", () => {
      authState.isAdmin = true;
      authState.user = { id: "admin-1", name: "Admin User" };

      const mountWithStatus = (status) =>
        mount(ReimbursementDetailsModal, {
          props: {
            viewingRecord: {
              id: 205,
              status,
              user: { id: "user-2", name: "Employee" },
              amount: 1000,
              receipts: [],
            },
          },
          global: {
            stubs: {
              StatusBadge: true,
              BaseReceiptImage: true,
            },
          },
        });

      const pendingWrapper = mountWithStatus("pending");
      const pendingVisible = pendingWrapper
        .findComponent(ActionDropdownMenu)
        .props("actions")
        .filter((a) => a.visible !== false);
      expect(pendingVisible.map((a) => a.label)).toEqual(["Request Revision", "Reject"]);
      expect(pendingVisible.find((a) => a.label === "Reject").variant).toBe("danger");

      pendingVisible.find((a) => a.label === "Request Revision").handler();
      expect(pendingWrapper.emitted("reject")?.[0]).toEqual([205, "revise"]);

      pendingVisible.find((a) => a.label === "Reject").handler();
      expect(pendingWrapper.emitted("reject")?.[1]).toEqual([205, "reject"]);

      const reviseWrapper = mountWithStatus("revise");
      const reviseVisible = reviseWrapper
        .findComponent(ActionDropdownMenu)
        .props("actions")
        .filter((a) => a.visible !== false);
      expect(reviseVisible.map((a) => a.label)).toEqual([
        "Request Revision",
        "Reject",
        "Revert to Pending",
      ]);

      reviseVisible.find((a) => a.label === "Revert to Pending").handler();
      expect(reviseWrapper.emitted("revert")?.[0]).toEqual([205]);
    });

    it("sizes Grant Claim button intrinsically with sm:w-auto and px-5 in approved state", () => {
      authState.isAdmin = true;
      authState.user = { id: "admin-1", name: "Admin User" };

      const wrapper = mount(ReimbursementDetailsModal, {
        props: {
          viewingRecord: {
            id: 202,
            status: "approved",
            user: { id: "user-2", name: "Employee" },
            amount: 2500,
            receipts: [],
          },
        },
        global: {
          stubs: {
            StatusBadge: true,
            BaseReceiptImage: true,
          },
        },
      });

      const grantBtn = wrapper.findAll("button").find((b) => b.text().includes("Grant Claim"));
      expect(grantBtn).toBeDefined();
      expect(grantBtn.classes()).toContain("px-5");
      expect(grantBtn.classes()).toContain("sm:w-auto");
    });
  });

  describe("Report Preview & Template PDF Download (Report Attachment Tab)", () => {
    it("opens SbsiReportPreviewModal when Preview Report button is clicked in Report tab", async () => {
      const templateData = { type: "reimbursement", purpose: "Field work" };
      const wrapper = mount(ReimbursementDetailsModal, {
        props: {
          viewingRecord: {
            id: 301,
            status: "pending",
            amount: 1250,
            report_url: "https://example.com/report.pdf",
            report_template_data: templateData,
            receipts: [],
          },
        },
        global: {
          stubs: {
            StatusBadge: true,
            BaseReceiptImage: true,
            SbsiReportPreviewModal: true,
          },
        },
      });

      await wrapper.find('[data-testid="modal-tab-report"]').trigger("click");

      const previewBtn = wrapper.find('[data-testid="preview-report-btn"]');
      expect(previewBtn.exists()).toBe(true);
      expect(previewBtn.text()).toContain("Preview Report");

      const downloadLink = wrapper.find('a[href="https://example.com/report.pdf"]');
      expect(downloadLink.exists()).toBe(true);

      await previewBtn.trigger("click");
      const previewModal = wrapper.findComponent(SbsiReportPreviewModal);
      expect(previewModal.exists()).toBe(true);
      expect(previewModal.props("isOpen")).toBe(true);
      expect(previewModal.props("templateData")).toEqual(templateData);
      expect(previewModal.props("fallbackType")).toBe("reimbursement");
      expect(previewModal.props("fileUrl")).toBe("https://example.com/report.pdf");
    });

    it("allows downloading generated PDF directly when report_template_data exists without report_url", async () => {
      const downloadSpy = vi.spyOn(pdfGen, "downloadSbsiReportPdf").mockImplementation(() => {});
      const templateData = { type: "reimbursement", purpose: "Client visit" };
      const wrapper = mount(ReimbursementDetailsModal, {
        props: {
          viewingRecord: {
            id: 302,
            status: "pending",
            amount: 500,
            report_url: null,
            report_template_data: templateData,
            receipts: [],
          },
        },
        global: {
          stubs: {
            StatusBadge: true,
            BaseReceiptImage: true,
            SbsiReportPreviewModal: true,
          },
        },
      });

      await wrapper.find('[data-testid="modal-tab-report"]').trigger("click");

      const downloadBtn = wrapper.find('[data-testid="download-template-report-btn"]');
      expect(downloadBtn.exists()).toBe(true);
      await downloadBtn.trigger("click");
      expect(downloadSpy).toHaveBeenCalledWith(templateData, "SBSI-reimbursement-302.pdf");
      downloadSpy.mockRestore();
    });
  });

  describe("Fast-Track & Secondary Accounting Audit Badges", () => {
    it("displays Accredited Vendor badge when fast_track_eligible is true", () => {
      const wrapper = mount(ReimbursementDetailsModal, {
        props: {
          viewingRecord: {
            id: 401,
            status: "pending",
            amount: 1500,
            fast_track_eligible: true,
            vendor_audit_required: false,
            receipts: [],
          },
        },
        global: {
          stubs: {
            StatusBadge: true,
            BaseReceiptImage: true,
          },
        },
      });

      expect(wrapper.text()).toContain("Accredited Vendor");
    });

    it("displays Unverified Vendor chip before audit confirmation and Verified Vendor chip in header after", () => {
      const pendingAudit = mount(ReimbursementDetailsModal, {
        props: {
          viewingRecord: {
            id: 402,
            status: "pending",
            amount: 2500,
            fast_track_eligible: false,
            vendor_audit_required: true,
            unverified_vendors: ["New Corner Hardware (TIN: 999-888-777-000)"],
            receipts: [],
          },
        },
        global: {
          stubs: {
            StatusBadge: true,
            BaseReceiptImage: true,
          },
        },
      });

      expect(pendingAudit.text()).toContain("Unverified Vendor");
      expect(pendingAudit.text()).not.toContain("[Unverified Vendor — Secondary Accounting Audit Required]");

      const confirmedAudit = mount(ReimbursementDetailsModal, {
        props: {
          viewingRecord: {
            id: 403,
            status: "approved",
            amount: 2500,
            vendor_audit_required: true,
            secondary_audit_confirmed_at: "2026-11-14T10:00:00Z",
            secondary_audit_by: "Maria Santos",
            secondary_audit_note: "Verified physical BIR receipt.",
            receipts: [],
          },
        },
        global: {
          stubs: {
            StatusBadge: true,
            BaseReceiptImage: true,
          },
        },
      });

      expect(confirmedAudit.text()).not.toContain("Unverified Vendor");
      expect(
        confirmedAudit.find('[data-testid="verified-vendor-chip"]').exists(),
      ).toBe(true);
      expect(confirmedAudit.find('[data-testid="verified-vendor-chip"]').text()).toContain(
        "Verified Vendor",
      );
      expect(confirmedAudit.text()).not.toContain("Maria Santos");
      expect(confirmedAudit.text()).not.toContain("Verified by");
      expect(confirmedAudit.text()).toContain("Verified physical BIR receipt.");
    });
  });

  describe("Ticketing System (TS) source tag & linked ticket metadata", () => {
    it("displays From TS tag, Ticket badge, and reference_no when source_system is ts or ticket_id is set", () => {
      const wrapper = mount(ReimbursementDetailsModal, {
        props: {
          viewingRecord: {
            id: 42,
            reference_no: "RMB-2026-00042",
            source_system: "ts",
            ticket_id: 77,
            ticket_number: "TKT-0077",
            status: "pending",
            amount: 1850,
            receipts: [],
          },
          modalLoading: false,
        },
        global: {
          stubs: {
            StatusBadge: true,
            BaseReceiptImage: true,
          },
        },
      });

      expect(wrapper.find('[data-testid="reimbursement-ref-number"]').text()).toBe(
        "Reimbursement Ref #RMB-2026-00042",
      );
      expect(wrapper.text()).toContain("From TS");
      expect(wrapper.text()).toContain("Ticket TKT-0077");
      expect(wrapper.text()).toContain("Linked Support Ticket (TS)");
    });
  });

  describe("Payout Acknowledgement & Signatures Tab (Cash Advance Parity)", () => {
    const grantedUnacknowledgedRecord = {
      id: 99,
      user_id: 10,
      user: { id: 10, name: "Juan Dela Cruz" },
      status: "granted",
      amount: 1250,
      currency: "PHP",
      receipts: [],
      payout: {
        payout_method: "Cash",
        granted_by: "Cashier Jane",
        granted_at: "2026-11-21T09:00:00Z",
        granter_signature: "data:image/png;base64,granterSig",
        employee_signature: null,
        acknowledged_at: null,
      },
    };

    it("shows MustSignBadge, auto-selects Signatures tab, and emits open-payout when owner clicks Acknowledge", async () => {
      authState.isAdmin = false;
      authState.user = { id: 10, name: "Juan Dela Cruz" };

      const wrapper = mount(ReimbursementDetailsModal, {
        props: {
          viewingRecord: grantedUnacknowledgedRecord,
          modalLoading: false,
        },
        global: {
          stubs: {
            StatusBadge: true,
            BaseReceiptImage: true,
          },
        },
      });

      expect(wrapper.find('[data-testid="reimbursement-must-sign-badge"]').exists()).toBe(true);
      expect(wrapper.find('[data-testid="modal-panel-signatures"]').exists()).toBe(true);
      expect(wrapper.find('[data-testid="reimbursement-acknowledge-footer"]').text()).toContain(
        "Payout granted. Sign to acknowledge receipt.",
      );

      const ackBtn = wrapper.find('[data-testid="open-payout-acknowledge-btn"]');
      expect(ackBtn.exists()).toBe(true);
      await ackBtn.trigger("click");

      expect(wrapper.emitted("open-payout")).toBeTruthy();
      expect(wrapper.emitted("open-payout")[0][0]).toEqual(grantedUnacknowledgedRecord);
    });

    it("also shows Acknowledge button when an admin views their own granted unacknowledged claim", () => {
      authState.isAdmin = true;
      authState.user = { id: 10, name: "Admin Owner" };

      const wrapper = mount(ReimbursementDetailsModal, {
        props: {
          viewingRecord: grantedUnacknowledgedRecord,
          modalLoading: false,
        },
        global: {
          stubs: {
            StatusBadge: true,
            BaseReceiptImage: true,
          },
        },
      });

      expect(wrapper.find('[data-testid="reimbursement-must-sign-badge"]').exists()).toBe(true);
      expect(wrapper.find('[data-testid="open-payout-acknowledge-btn"]').exists()).toBe(true);
      expect(wrapper.find('[data-testid="modal-panel-signatures"]').exists()).toBe(true);
    });

    it("hides MustSignBadge and Acknowledge button when an admin views another employee's granted claim", () => {
      authState.isAdmin = true;
      authState.user = { id: "admin-1", name: "Admin User" };

      const wrapper = mount(ReimbursementDetailsModal, {
        props: {
          viewingRecord: grantedUnacknowledgedRecord,
          modalLoading: false,
        },
        global: {
          stubs: {
            StatusBadge: true,
            BaseReceiptImage: true,
          },
        },
      });

      expect(wrapper.find('[data-testid="reimbursement-must-sign-badge"]').exists()).toBe(false);
      expect(wrapper.find('[data-testid="open-payout-acknowledge-btn"]').exists()).toBe(false);
      expect(wrapper.find('[data-testid="modal-panel-signatures"]').exists()).toBe(false);
    });

    it("hides MustSignBadge and Acknowledge button once the reimbursement payout is already acknowledged", () => {
      authState.isAdmin = false;
      authState.user = { id: 10, name: "Juan Dela Cruz" };

      const wrapper = mount(ReimbursementDetailsModal, {
        props: {
          viewingRecord: {
            ...grantedUnacknowledgedRecord,
            payout: {
              ...grantedUnacknowledgedRecord.payout,
              employee_signature: "data:image/png;base64,empSig",
              acknowledged_at: "2026-11-22T10:00:00Z",
            },
          },
          modalLoading: false,
        },
        global: {
          stubs: {
            StatusBadge: true,
            BaseReceiptImage: true,
          },
        },
      });

      expect(wrapper.find('[data-testid="reimbursement-must-sign-badge"]').exists()).toBe(false);
      expect(wrapper.find('[data-testid="open-payout-acknowledge-btn"]').exists()).toBe(false);
      expect(wrapper.find('[data-testid="modal-panel-signatures"]').exists()).toBe(false);
    });
  });

  describe("header 3-day signing countdown / PENALTY badge", () => {
    beforeEach(() => {
      vi.useFakeTimers();
      vi.setSystemTime(new Date("2026-11-26T00:00:00Z"));
    });

    afterEach(() => {
      vi.useRealTimers();
    });

    const mountModal = (viewingRecord) =>
      mount(ReimbursementDetailsModal, {
        props: { viewingRecord, modalLoading: false },
        global: {
          stubs: {
            StatusBadge: { template: '<span data-testid="status-badge-stub" />' },
            BaseReceiptImage: true,
          },
        },
      });

    it("renders Must Sign -> DaysLeftBadge -> StatusBadge across 3-day thresholds and PENALTY for unacknowledged granted reimbursement", async () => {
      authState.isAdmin = false;
      authState.user = { id: 10, name: "Juan Dela Cruz" };

      const baseRecord = {
        id: 210,
        user_id: 10,
        status: "granted",
        amount: 1950,
        receipts: [],
        payout: {
          payout_method: "Cash",
          granted_by: "Finance Officer",
          granted_at: "2026-11-26T00:00:00Z", // Day 0 -> 3 days left (green)
          granter_signature: "data:image/png;base64,granterSig",
          employee_signature: null,
          acknowledged_at: null,
        },
      };

      const wrapper = mountModal(baseRecord);

      const mustSign = wrapper.find('[data-testid="reimbursement-must-sign-badge"]');
      const daysLeft = wrapper.findComponent(DaysLeftBadge);
      expect(mustSign.exists()).toBe(true);
      expect(daysLeft.exists()).toBe(true);
      expect(daysLeft.text()).toContain("3 days left");
      expect(daysLeft.classes()).toContain("bg-emerald-50");

      const html = wrapper.html();
      const mustSignIdx = html.indexOf('data-testid="reimbursement-must-sign-badge"');
      const daysLeftIdx = html.indexOf('data-testid="days-left-badge"');
      const statusIdx = html.indexOf('data-testid="status-badge-stub"');
      expect(daysLeftIdx).toBeGreaterThan(mustSignIdx);
      expect(statusIdx).toBeGreaterThan(daysLeftIdx);

      // Day 1 -> 2 days left (amber)
      await wrapper.setProps({
        viewingRecord: {
          ...baseRecord,
          payout: { ...baseRecord.payout, granted_at: "2026-11-25T00:00:00Z" },
        },
      });
      expect(wrapper.findComponent(DaysLeftBadge).text()).toContain("2 days left");
      expect(wrapper.findComponent(DaysLeftBadge).classes()).toContain("bg-amber-50");

      // Day 2 -> 1 day left (red)
      await wrapper.setProps({
        viewingRecord: {
          ...baseRecord,
          payout: { ...baseRecord.payout, granted_at: "2026-11-24T00:00:00Z" },
        },
      });
      expect(wrapper.findComponent(DaysLeftBadge).text()).toContain("1 day left");
      expect(wrapper.findComponent(DaysLeftBadge).classes()).toContain("bg-red-50");

      // Day 3 -> Due today (red)
      await wrapper.setProps({
        viewingRecord: {
          ...baseRecord,
          payout: { ...baseRecord.payout, granted_at: "2026-11-23T00:00:00Z" },
        },
      });
      expect(wrapper.findComponent(DaysLeftBadge).text()).toContain("Due today");
      expect(wrapper.findComponent(DaysLeftBadge).classes()).toContain("bg-red-50");

      // Day 4+ -> PENALTY (red)
      await wrapper.setProps({
        viewingRecord: {
          ...baseRecord,
          payout: { ...baseRecord.payout, granted_at: "2026-11-21T00:00:00Z" },
        },
      });
      expect(wrapper.findComponent(DaysLeftBadge).text()).toBe("PENALTY");
      expect(wrapper.findComponent(DaysLeftBadge).classes()).toContain("bg-red-50");
    });

    it("renders PENALTY without Must Sign when an admin views another employee's overdue unsigned reimbursement", () => {
      authState.isAdmin = true;
      authState.user = { id: "admin-1", name: "Admin User" };

      const wrapper = mountModal({
        id: 211,
        user_id: 10,
        status: "granted",
        amount: 1950,
        receipts: [],
        payout: {
          payout_method: "Cash",
          granted_at: "2026-11-20T00:00:00Z",
          employee_signature: null,
          acknowledged_at: null,
        },
      });

      expect(wrapper.find('[data-testid="reimbursement-must-sign-badge"]').exists()).toBe(false);
      expect(wrapper.findComponent(DaysLeftBadge).exists()).toBe(true);
      expect(wrapper.findComponent(DaysLeftBadge).text()).toBe("PENALTY");
    });

    it("hides DaysLeftBadge once acknowledged or when reimbursement is not granted", () => {
      authState.isAdmin = false;
      authState.user = { id: 10, name: "Juan Dela Cruz" };

      const acknowledged = mountModal({
        id: 212,
        user_id: 10,
        status: "granted",
        amount: 1950,
        receipts: [],
        payout: {
          payout_method: "Cash",
          granted_at: "2026-11-20T00:00:00Z",
          employee_signature: "data:image/png;base64,empSig",
          acknowledged_at: "2026-11-21T09:00:00Z",
        },
      });
      expect(acknowledged.findComponent(DaysLeftBadge).exists()).toBe(false);

      const pending = mountModal({
        id: 213,
        user_id: 10,
        status: "pending",
        amount: 1950,
        receipts: [],
      });
      expect(pending.findComponent(DaysLeftBadge).exists()).toBe(false);
    });
  });
});

describe("ReimbursementDetailsModal — Review Dispute footer button", () => {
  const mountDetails = (viewingRecord) =>
    mount(ReimbursementDetailsModal, {
      props: { viewingRecord, modalLoading: false },
      global: {
        stubs: {
          StatusBadge: true,
          BaseReceiptImage: true,
        },
      },
    });

  const disputedRecord = {
    id: 220,
    user_id: 10,
    status: "granted",
    description: "Disputed travel claim",
    amount: 1800,
    receipts: [],
    payout: {
      id: 21,
      status: "disputed",
      payout_method: "E-wallet",
      granted_at: "2026-11-20T00:00:00Z",
      employee_signature: null,
      acknowledged_at: null,
      active_dispute: { id: 33, status: "awaiting_official_pdf" },
    },
  };

  it("shows Review Dispute in the footer for admins while a dispute is active and emits review-dispute with the dispute id", async () => {
    authState.isAdmin = true;
    authState.user = { id: "admin-1", name: "Admin User" };

    const wrapper = mountDetails(disputedRecord);
    const btn = wrapper.find('[data-testid="review-dispute-btn"]');
    expect(btn.exists()).toBe(true);
    expect(btn.text()).toContain("Review Dispute");

    await btn.trigger("click");
    expect(wrapper.emitted("review-dispute")?.[0]).toEqual([33]);
  });

  it("hides Review Dispute for employees and for admins when no dispute is active", () => {
    authState.isAdmin = false;
    authState.user = { id: 10, name: "Juan Dela Cruz" };
    const employeeWrapper = mountDetails(disputedRecord);
    expect(
      employeeWrapper.find('[data-testid="review-dispute-btn"]').exists(),
    ).toBe(false);

    authState.isAdmin = true;
    authState.user = { id: "admin-1", name: "Admin User" };
    const noDisputeWrapper = mountDetails({
      ...disputedRecord,
      payout: { ...disputedRecord.payout, status: "disbursed", active_dispute: undefined },
    });
    expect(
      noDisputeWrapper.find('[data-testid="review-dispute-btn"]').exists(),
    ).toBe(false);
  });

  it("hides the Acknowledge footer while the payout is disputed", () => {
    authState.isAdmin = false;
    authState.user = { id: 10, name: "Juan Dela Cruz" };

    const wrapper = mountDetails(disputedRecord);
    expect(
      wrapper.find('[data-testid="open-payout-acknowledge-btn"]').exists(),
    ).toBe(false);
  });
});

describe("ReimbursementDetailsModal — Proof of Payment tab", () => {
  const mountDetails = (viewingRecord) =>
    mount(ReimbursementDetailsModal, {
      props: { viewingRecord, modalLoading: false },
      global: {
        stubs: {
          StatusBadge: true,
          BaseReceiptImage: true,
        },
      },
    });

  const grantedWithProof = {
    id: 230,
    user_id: 10,
    status: "granted",
    description: "Disbursed claim",
    amount: 5000,
    currency: "PHP",
    receipts: [],
    payout: {
      id: 31,
      status: "disbursed",
      payout_method: "E-wallet",
      amount: 5000,
      granted_at: "2026-11-20T00:00:00Z",
      employee_signature: null,
      acknowledged_at: null,
      latest_disbursement_proof: {
        id: 77,
        proof_stage: "disbursement",
        reference_number: "REF-2026-001",
        mime_type: "application/pdf",
        created_at: "2026-11-20T09:00:00Z",
      },
    },
  };

  beforeEach(() => {
    setActivePinia(createPinia());
    mockFetchPayoutProofUrl.mockReset();
  });

  it("shows the Proof of Payment tab for admins when a disbursement proof exists and opens the PDF via View Proof", async () => {
    authState.isAdmin = true;
    authState.user = { id: "admin-1", name: "Admin User" };
    mockFetchPayoutProofUrl.mockResolvedValue({
      url: "https://example.test/proof.pdf",
      mime_type: "application/pdf",
    });
    const openSpy = vi.spyOn(window, "open").mockImplementation(() => null);

    try {
      const wrapper = mountDetails(grantedWithProof);
      const tab = wrapper.find('[data-testid="modal-tab-proof"]');
      expect(tab.exists()).toBe(true);
      expect(tab.text()).toContain("Proof of Payment");

      await tab.trigger("click");
      const panel = wrapper.find('[data-testid="proof-of-payment-panel"]');
      expect(panel.exists()).toBe(true);
      expect(panel.text()).toContain("REF-2026-001");
      expect(panel.text()).toContain("Raw");

      await wrapper
        .find('[data-testid="view-proof-of-payment-btn"]')
        .trigger("click");
      expect(mockFetchPayoutProofUrl).toHaveBeenCalledWith(230);
      expect(openSpy).toHaveBeenCalledWith(
        "https://example.test/proof.pdf",
        "_blank",
        "noopener,noreferrer",
      );
    } finally {
      openSpy.mockRestore();
    }
  });

  it("shows the Proof of Payment tab to the employee owner as Masked Copy and previews image proofs", async () => {
    authState.isAdmin = false;
    authState.user = { id: 10, name: "Juan Dela Cruz" };
    mockFetchPayoutProofUrl.mockResolvedValue({
      url: "https://example.test/proof.png",
      mime_type: "image/png",
    });

    const wrapper = mountDetails({
      ...grantedWithProof,
      payout: {
        ...grantedWithProof.payout,
        latest_disbursement_proof: {
          ...grantedWithProof.payout.latest_disbursement_proof,
          mime_type: "image/png",
        },
      },
    });

    await wrapper.find('[data-testid="modal-tab-proof"]').trigger("click");
    const panel = wrapper.find('[data-testid="proof-of-payment-panel"]');
    expect(panel.text()).toContain("Masked Copy");

    await wrapper
      .find('[data-testid="view-proof-of-payment-btn"]')
      .trigger("click");
    expect(mockFetchPayoutProofUrl).toHaveBeenCalledWith(230);
    expect(
      wrapper.findComponent(ImagePreviewModal).props("src"),
    ).toBe("https://example.test/proof.png");
  });

  it("hides the Proof of Payment tab when no disbursement proof exists", () => {
    authState.isAdmin = true;
    authState.user = { id: "admin-1", name: "Admin User" };

    const wrapper = mountDetails({
      ...grantedWithProof,
      payout: { ...grantedWithProof.payout, latest_disbursement_proof: undefined },
    });
    expect(wrapper.find('[data-testid="modal-tab-proof"]').exists()).toBe(false);
  });
});
