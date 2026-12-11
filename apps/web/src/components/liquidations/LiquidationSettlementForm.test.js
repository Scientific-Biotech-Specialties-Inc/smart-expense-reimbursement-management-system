// @vitest-environment happy-dom
import { describe, it, expect, beforeEach } from "vitest";
import { mount } from "@vue/test-utils";
import { nextTick } from "vue";
import { createPinia, setActivePinia } from "pinia";
import LiquidationSettlementForm from "./LiquidationSettlementForm.vue";
import LiquidationReceiptEditorModal from "./LiquidationReceiptEditorModal.vue";
import ScannedReceiptsList from "@/components/reimbursements/ScannedReceiptsList.vue";
import BaseReceiptDetailModal from "@/components/base/BaseReceiptDetailModal.vue";
import BaseReceiptCard from "@/components/base/BaseReceiptCard.vue";
import BaseReceiptImage from "@/components/base/BaseReceiptImage.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";

describe("LiquidationSettlementForm — Receipt Grid vs Form List", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  const sampleAdvance = {
    id: 101,
    purpose: "Client Conference",
    balance: 5000,
    amount: 5000,
    status: "signed",
    acknowledgedAt: "2026-10-10",
  };

  const sampleReceipts = [
    {
      id: 1,
      fileName: "jollibee_receipt.jpg",
      merchantName: "Jollibee Las Vegas",
      location: "Las Vegas NV",
      amount: 1250,
      vat: 150,
      invoiceNumber: "INV-101",
      category: "Meals",
      status: "pending",
    },
    {
      id: 2,
      fileName: "taxi_fare.jpg",
      merchantName: "Grab Express",
      location: "Makati City",
      amount: 450,
      vat: 0,
      invoiceNumber: "INV-102",
      category: "Transportation",
      status: "pending",
    },
  ];

  it("renders unified BaseReceiptCard with vendor, invoice, status, category, amount, and Details button in view mode", () => {
    const wrapper = mount(LiquidationSettlementForm, {
      props: {
        selectedAdvance: sampleAdvance,
        disabled: true,
        receipts: sampleReceipts,
        existingLiquidation: {
          id: 5,
          status: "pending",
          receipts: sampleReceipts,
        },
      },
      global: {
        stubs: {
          UnifiedRoadmapStepper: true,
          FileUpload: true,
          BaseReceiptDetailModal: true,
          BaseReceiptImage: true,
          ImagePreviewModal: true,
          SbsiReportDocumentEditor: true,
        },
      },
    });

    // ScannedReceiptsList should NOT be rendered when disabled / in view mode
    expect(wrapper.findComponent(ScannedReceiptsList).exists()).toBe(false);

    // Unified BaseReceiptCard components should be rendered
    const cards = wrapper.findAllComponents(BaseReceiptCard);
    expect(cards).toHaveLength(2);

    const articles = wrapper.findAll("article");
    expect(articles).toHaveLength(2);
    expect(articles[0].classes()).toContain("rounded-xl");
    expect(articles[0].classes()).toContain("border-slate-200");
    expect(articles[0].classes()).toContain("bg-white");

    const images = wrapper.findAllComponents(BaseReceiptImage);
    expect(images).toHaveLength(2);
    expect(images[0].props("containerClass")).toContain("aspect-[4/3]");

    // Unified card displays vendor, invoice, status, category, amount, and Details button
    const cardText = articles[0].text();
    expect(cardText).toContain("Jollibee Las Vegas");
    expect(cardText).toContain("Invoice: INV-101");
    expect(cardText).toContain("Pending");
    expect(cardText).toContain("Meals");
    expect(cardText).toContain("1,250.00");
    expect(cardText).toContain("Details");

    expect(articles[1].text()).toContain("Grab Express");
    expect(articles[1].text()).toContain("Invoice: INV-102");
    expect(articles[1].text()).toContain("Transportation");
    expect(articles[1].text()).toContain("450.00");

    const detailsBtn = articles[0].find("button");
    expect(detailsBtn.text()).toContain("Details");

    expect(wrapper.findAllComponents(StatusBadge).length).toBeGreaterThanOrEqual(2);
  });

  it("opens BaseReceiptDetailModal via BaseModal portal on top of liquidation details instead of trapping it inline", async () => {
    const wrapper = mount(LiquidationSettlementForm, {
      props: {
        selectedAdvance: sampleAdvance,
        disabled: true,
        receipts: sampleReceipts,
        existingLiquidation: {
          id: 5,
          status: "pending",
          receipts: sampleReceipts,
        },
      },
      global: {
        stubs: {
          UnifiedRoadmapStepper: true,
          FileUpload: true,
          BaseReceiptImage: true,
          ImagePreviewModal: true,
          StatusBadge: true,
        },
      },
    });

    const detailsButtons = wrapper
      .findAll("article button")
      .filter((b) => b.text().includes("Details"));
    expect(detailsButtons).toHaveLength(2);

    await detailsButtons[0].trigger("click");

    const modal = wrapper.findComponent(BaseReceiptDetailModal);
    expect(modal.exists()).toBe(true);
    expect(modal.props("isOpen")).toBe(true);
    expect(modal.props("receipt")?.vendor).toBe("Jollibee Las Vegas");

    // Must portal out to document.body centered with fixed positioning at z-[60]
    expect(document.body.textContent).toContain("Jollibee Las Vegas");
    expect(document.body.textContent).toContain("INV-101");
    const dialogEl = document.body.querySelector('[role="dialog"]');
    expect(dialogEl).not.toBeNull();
    expect(dialogEl.classList.contains("fixed")).toBe(true);
    expect(dialogEl.classList.contains("relative")).toBe(false);
    expect(dialogEl.classList.contains("z-[60]")).toBe(true);

    const closeBtn = document.body.querySelector('button[aria-label="Close receipt details"]');
    expect(closeBtn).not.toBeNull();
    closeBtn.click();
    await wrapper.vm.$nextTick();

    expect(modal.props("isOpen")).toBe(false);
    wrapper.unmount();
  });

  it("renders BaseReceiptCard grid with Edit and remove actions when composing / editing, and opens LiquidationReceiptEditorModal on Edit click", async () => {
    const wrapper = mount(LiquidationSettlementForm, {
      props: {
        selectedAdvance: sampleAdvance,
        disabled: false,
        receipts: sampleReceipts,
        existingLiquidation: null,
      },
      global: {
        stubs: {
          UnifiedRoadmapStepper: true,
          BaseReceiptImage: true,
          BaseReceiptDetailModal: true,
          ReceiptQualityRejectionModal: true,
          SbsiReportDocumentEditor: true,
          LiquidationReceiptEditorModal: {
            name: "LiquidationReceiptEditorModal",
            props: ["isOpen", "mode", "receipts", "categories"],
            template: `<div data-testid="receipt-editor-modal-stub" :data-open="isOpen" :data-mode="mode" :data-count="receipts.length"></div>`,
          },
        },
      },
    });

    // Inline ScannedReceiptsList should NOT be stacked on the Receipts tab
    expect(wrapper.findComponent(ScannedReceiptsList).exists()).toBe(false);

    // Header Add Receipt button is present
    expect(wrapper.find('[data-testid="add-receipt-header-btn"]').exists()).toBe(true);

    // Unified BaseReceiptCard grid renders with Edit + Remove controls
    const cards = wrapper.findAllComponents(BaseReceiptCard);
    expect(cards).toHaveLength(2);
    expect(cards[0].props("actionLabel")).toBe("Edit");
    expect(cards[0].props("allowRemove")).toBe(true);
    // sampleReceipts are missing date/tin/categoryId -> flagged as incomplete
    expect(cards[0].props("status")).toBe("incomplete");

    // Clicking Edit opens LiquidationReceiptEditorModal scoped to that receipt
    const editBtn = cards[0].find("button");
    expect(editBtn.text()).toContain("Edit");
    await editBtn.trigger("click");
    await nextTick();

    const editorModal = wrapper.find('[data-testid="receipt-editor-modal-stub"]');
    expect(editorModal.attributes("data-open")).toBe("true");
    expect(editorModal.attributes("data-mode")).toBe("edit");
    expect(editorModal.attributes("data-count")).toBe("1");

    // Clicking quick-remove button emits update:receipts without that receipt
    const removeBtn = cards[0].find('[data-testid="receipt-card-remove-btn"]');
    expect(removeBtn.exists()).toBe(true);
    await removeBtn.trigger("click");
    const emitted = wrapper.emitted("update:receipts");
    expect(emitted).toBeTruthy();
    expect(emitted[0][0]).toHaveLength(1);
    expect(emitted[0][0][0].id).toBe(2);
  });

  it("keeps header Add Receipt button and image-only file input without rendering an empty-state box when no receipts exist in create mode", async () => {
    const wrapper = mount(LiquidationSettlementForm, {
      props: {
        selectedAdvance: sampleAdvance,
        disabled: false,
        receipts: [],
        existingLiquidation: null,
      },
      global: {
        stubs: {
          UnifiedRoadmapStepper: true,
          BaseReceiptDetailModal: true,
          LiquidationReceiptEditorModal: true,
          ReceiptQualityRejectionModal: true,
          SbsiReportDocumentEditor: true,
        },
      },
    });

    expect(wrapper.find('[data-testid="liquidation-receipts-empty-state"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="add-receipt-header-btn"]').exists()).toBe(true);

    const fileInput = wrapper.find('[data-testid="liquidation-receipt-file-input"]');
    expect(fileInput.attributes("accept")).toBe("image/jpeg,image/png");

    // Opening header dropdown shows Single Receipt and Multi Receipt
    await wrapper.find('[data-testid="add-receipt-header-btn"]').trigger("click");
    expect(wrapper.find('[data-testid="add-single-receipt-option"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="add-multi-receipt-option"]').exists()).toBe(true);
  });

  it("renders Delete and Update buttons with matching sizing classes for pending liquidations in view mode", () => {
    const wrapper = mount(LiquidationSettlementForm, {
      props: {
        selectedAdvance: sampleAdvance,
        disabled: true,
        receipts: sampleReceipts,
        existingLiquidation: {
          id: 5,
          status: "pending",
          receipts: sampleReceipts,
        },
      },
      global: {
        stubs: {
          UnifiedRoadmapStepper: true,
          FileUpload: true,
          ReceiptImagePreview: true,
          StatusBadge: true,
          BaseReceiptDetailModal: true,
        },
      },
    });

    const deleteBtn = wrapper.find("#delete-liquidation-btn");
    const submitBtn = wrapper.find("#submit-liquidation-btn");
    expect(deleteBtn.exists()).toBe(true);
    expect(submitBtn.exists()).toBe(true);

    for (const cls of ["h-[42px]", "w-full", "sm:w-auto", "sm:min-w-[120px]"]) {
      expect(deleteBtn.classes()).toContain(cls);
      expect(submitBtn.classes()).toContain(cls);
    }
    expect(deleteBtn.classes()).not.toContain("h-9");
    expect(submitBtn.classes()).not.toContain("h-9");
  });

  it("disables submit and renders inline alert in template mode when totalExpenseAmount < balance even with shortfallExplanation", () => {
    const validTemplate = {
      type: "liquidation",
      date: "2026-10-12",
      recipientName: "Lourdes C. Roxas",
      salutation: "Dear Ms. Roxas,",
      subject: "LIQUIDATION REPORT FOR CASH ADVANCE",
      purpose: "Client Conference",
      disbursementDate: "2026-10-10",
      allocatedAmount: 5000,
      utilizedAmount: 1700,
      variance: 3300,
      breakdownItems: [{ description: "Jollibee", amount: 1700 }],
      signatoryName: "Juan Dela Cruz",
    };

    const wrapper = mount(LiquidationSettlementForm, {
      props: {
        selectedAdvance: sampleAdvance,
        disabled: false,
        receipts: sampleReceipts,
        totalExpenseAmount: 1700,
        variance: 3300,
        shortfallExplanation: "Unused funds returned.",
        reportTemplateData: validTemplate,
        isManualMode: false,
      },
      global: {
        stubs: {
          UnifiedRoadmapStepper: true,
          FileUpload: true,
          ReceiptImagePreview: true,
          StatusBadge: true,
          BaseReceiptDetailModal: true,
          SbsiReportPreviewModal: true,
        },
      },
    });

    const card = wrapper.find('[data-testid="liquidation-report-attachment-card"]');
    expect(card.exists()).toBe(true);
    expect(wrapper.find('[data-testid="sbsi-report-editor"]').exists()).toBe(true);

    const balanceError = wrapper.find('[data-testid="liquidation-balance-error"]');
    expect(balanceError.exists()).toBe(true);
    expect(balanceError.attributes("role")).toBe("alert");
    expect(balanceError.text()).toContain("5,000.00");

    const submitBtn = wrapper.find("#submit-liquidation-btn");
    expect(submitBtn.attributes("disabled")).toBeDefined();
  });

  it("disables submit in manual mode when totalExpenseAmount < balance and allows submit when totalExpenseAmount >= balance without shortfallExplanation", async () => {
    const wrapper = mount(LiquidationSettlementForm, {
      props: {
        selectedAdvance: sampleAdvance,
        disabled: false,
        receipts: sampleReceipts,
        totalExpenseAmount: 1700,
        variance: 3300,
        shortfallExplanation: "Unused funds returned.",
        reportAttachment: new File(["pdf"], "report.pdf", { type: "application/pdf" }),
        isManualMode: true,
      },
      global: {
        stubs: {
          UnifiedRoadmapStepper: true,
          FileUpload: true,
          ReceiptImagePreview: true,
          StatusBadge: true,
          BaseReceiptDetailModal: true,
          SbsiReportDocumentEditor: true,
        },
      },
    });

    const submitBtn = wrapper.find("#submit-liquidation-btn");
    expect(submitBtn.attributes("disabled")).toBeDefined();
    expect(wrapper.find('[data-testid="liquidation-balance-error"]').exists()).toBe(true);

    await wrapper.setProps({
      totalExpenseAmount: 5000,
      variance: 0,
      shortfallExplanation: "",
    });
    expect(wrapper.find('[data-testid="liquidation-balance-error"]').exists()).toBe(false);
    expect(submitBtn.attributes("disabled")).toBeUndefined();
  });

  it("does not clear template attachment on initial mount and guards standalone revise template/manual transitions", async () => {
    const validTemplate = {
      type: "liquidation",
      date: "2026-10-12",
      recipientName: "Lourdes C. Roxas",
      salutation: "Dear Ms. Roxas,",
      subject: "LIQUIDATION REPORT FOR CASH ADVANCE",
      purpose: "Client Conference",
      disbursementDate: "2026-10-10",
      allocatedAmount: 5000,
      utilizedAmount: 5000,
      variance: 0,
      breakdownItems: [{ description: "Venue", amount: 5000 }],
      signatoryName: "Juan Dela Cruz",
    };

    const wrapper = mount(LiquidationSettlementForm, {
      props: {
        selectedAdvance: sampleAdvance,
        disabled: false,
        receipts: sampleReceipts,
        totalExpenseAmount: 5000,
        variance: 0,
        existingLiquidation: {
          id: 9,
          status: "revise",
          receipts: sampleReceipts,
          report_template_data: validTemplate,
          report_file_path: "liquidations/generated.pdf",
          shortfall_explanation: "",
        },
        reportTemplateData: validTemplate,
        reportAttachment: { name: "generated.pdf", path: "liquidations/generated.pdf" },
        isManualMode: false,
      },
      global: {
        stubs: {
          UnifiedRoadmapStepper: true,
          FileUpload: true,
          ReceiptImagePreview: true,
          StatusBadge: true,
          BaseReceiptDetailModal: true,
          ImagePreviewModal: true,
          BaseSignaturePad: true,
        },
      },
    });
    await nextTick();
    await nextTick();

    // Must not fire file-cleared on initial template mount
    expect(wrapper.emitted("file-cleared")).toBeUndefined();
    expect(wrapper.emitted("update:reportAttachment")).toBeUndefined();

    const submitBtn = wrapper.find("#submit-liquidation-btn");
    expect(submitBtn.attributes("disabled")).toBeDefined();

    // Switching Template -> Manual without a newly uploaded file must keep submit disabled
    await wrapper.find('[data-testid="mode-manual"]').trigger("click");
    await nextTick();
    expect(submitBtn.attributes("disabled")).toBeDefined();

    // Uploading a manual File enables submit
    const file = new File(["manual pdf"], "manual-liq.pdf", { type: "application/pdf" });
    await wrapper.setProps({ reportAttachment: file, isManualMode: true });
    await nextTick();
    expect(submitBtn.attributes("disabled")).toBeUndefined();

    // Switching Manual -> Template clears attachment and re-disables submit
    await wrapper.find('[data-testid="mode-template"]').trigger("click");
    await wrapper.setProps({ reportAttachment: null, isManualMode: false });
    await nextTick();
    expect(wrapper.emitted("update:reportAttachment")).toContainEqual([null]);
    expect(wrapper.emitted("file-cleared")).toBeTruthy();
    expect(submitBtn.attributes("disabled")).toBeDefined();
  });

  it("emits update:reportAttachment(null) and file-cleared when stubbed editor switches from manual to template", async () => {
    const StubEditor = {
      name: "SbsiReportDocumentEditor",
      props: ["modelValue", "reportFile"],
      emits: ["update:modelValue", "update:reportFile", "update:mode"],
      template: `<div><button data-testid="emit-template" @click="$emit('update:mode', 'template')">T</button></div>`,
    };

    const wrapper = mount(LiquidationSettlementForm, {
      props: {
        selectedAdvance: sampleAdvance,
        receipts: sampleReceipts,
        totalExpenseAmount: 1700,
        variance: 3300,
        existingLiquidation: {
          id: 9,
          status: "revise",
          receipts: sampleReceipts,
          report_template_data: { mode: "manual" },
          report_file_path: "liquidations/manual.pdf",
          shortfall_explanation: "Returning balance",
        },
        reportTemplateData: { mode: "manual" },
        reportAttachment: { name: "manual.pdf", path: "liquidations/manual.pdf" },
        isManualMode: true,
      },
      global: {
        stubs: {
          UnifiedRoadmapStepper: true,
          FileUpload: true,
          ReceiptImagePreview: true,
          StatusBadge: true,
          BaseReceiptDetailModal: true,
          ImagePreviewModal: true,
          SbsiReportDocumentEditor: StubEditor,
        },
      },
    });
    await nextTick();
    await wrapper.find('[data-testid="emit-template"]').trigger("click");
    await nextTick();

    expect(wrapper.emitted("update:isManualMode")).toContainEqual([false]);
    expect(wrapper.emitted("update:reportAttachment")).toContainEqual([null]);
    expect(wrapper.emitted("file-cleared")).toBeTruthy();
  });

  it("excludes Overdue Penalty from Total Balance in Settlement Summary and shows it as paid separately", () => {
    const wrapper = mount(LiquidationSettlementForm, {
      props: {
        selectedAdvance: {
          id: 19,
          purpose: "Regional Client Onsite",
          amount: 10000,
          balance: 10250,
          outstanding_balance: 10250,
          status: "overdue",
          acknowledgedAt: "2026-11-01",
          penalties: [
            { days_overdue: 1, penalty_amount: 50 },
            { days_overdue: 2, penalty_amount: 50 },
            { days_overdue: 3, penalty_amount: 50 },
            { days_overdue: 4, penalty_amount: 50 },
            { days_overdue: 5, penalty_amount: 50 },
          ],
        },
        receipts: [],
        totalExpenseAmount: 10000,
        variance: 0,
        liquidationStatus: "Liquidated",
        liquidationOutstandingBalance: 0,
        overpaymentAmount: 0,
      },
      global: {
        stubs: {
          UnifiedRoadmapStepper: true,
          FileUpload: true,
          ScannedReceiptsList: true,
          SbsiReportDocumentEditor: true,
          BaseReceiptDetailModal: true,
        },
      },
    });

    const summary = wrapper.find('[data-testid="liquidation-settlement-summary"]');
    expect(summary.exists()).toBe(true);
    expect(summary.text()).toContain("Requested Amount");
    expect(summary.text()).toContain("10,000.00");
    expect(summary.text()).toContain("Overdue Penalty");
    expect(summary.text()).toContain("paid separately");
    expect(summary.text()).toContain("250.00");
    expect(summary.text()).toContain("Total Balance");
    // Penalty-inclusive 10,250 must never appear as (or inside) the total
    expect(summary.text()).not.toContain("10,250.00");
    expect(summary.text()).toContain("Outstanding Balance");
  });

  it("shows submission-time principal as Total Balance when reopening a liquidated liquidation (live balance 0)", () => {
    const wrapper = mount(LiquidationSettlementForm, {
      props: {
        selectedAdvance: {
          id: 5,
          purpose: "[Prod Seed] Unsigned Overdue Cash Advance #1 (User #5)",
          amount: 5500,
          balance: 0,
          outstanding_balance: 0,
          status: "liquidated",
          acknowledgedAt: "2026-12-04",
        },
        existingLiquidation: {
          id: 21,
          status: "liquidated",
          total_expense_amount: 6000,
        },
        receipts: [],
        totalExpenseAmount: 6000,
        variance: -500,
        liquidationStatus: "Liquidated",
        liquidationOutstandingBalance: 0,
        overpaymentAmount: 500,
        disabled: true,
      },
      global: {
        stubs: {
          UnifiedRoadmapStepper: true,
          FileUpload: true,
          ScannedReceiptsList: true,
          SbsiReportDocumentEditor: true,
          BaseReceiptDetailModal: true,
        },
      },
    });

    const summary = wrapper.find('[data-testid="liquidation-settlement-summary"]');
    const totalBalanceRow = summary
      .findAll("div")
      .map((d) => d.text())
      .find((t) => t.startsWith("Total Balance"));
    expect(totalBalanceRow).toContain("5,500.00");
    expect(totalBalanceRow).not.toContain("₱0.00");
    const overpaymentRow = summary
      .findAll("div")
      .map((d) => d.text())
      .find((t) => t.startsWith("Overpayment"));
    expect(overpaymentRow).toContain("500.00");
  });

  it("disables Step 9 File Reimbursement while drafting, under revision, or rejected, with submit-first helper text", async () => {
    const mountWith = (existingLiquidation) =>
      mount(LiquidationSettlementForm, {
        props: {
          selectedAdvance: sampleAdvance,
          receipts: sampleReceipts,
          existingLiquidation,
          totalExpenseAmount: 6500,
          overpaymentAmount: 1500,
        },
        global: {
          stubs: {
            UnifiedRoadmapStepper: true,
            FileUpload: true,
            ScannedReceiptsList: true,
            SbsiReportDocumentEditor: true,
            BaseReceiptDetailModal: true,
          },
        },
      });

    for (const existingLiquidation of [
      null,
      { id: 10, status: "revise" },
      { id: 11, status: "rejected" },
    ]) {
      const wrapper = mountWith(existingLiquidation);
      const btn = wrapper.find('[data-testid="file-overpayment-reimbursement-btn"]');
      expect(btn.exists()).toBe(true);
      expect(btn.attributes("disabled")).toBeDefined();
      expect(wrapper.text()).toContain(
        "Submit this liquidation first to file a reimbursement for the excess amount.",
      );
      await btn.trigger("click");
      expect(wrapper.emitted("forward-overpayment")).toBeFalsy();
    }
  });

  it("does not render the Submitted success screen when submitted is true", () => {
    const wrapper = mount(LiquidationSettlementForm, {
      props: {
        selectedAdvance: sampleAdvance,
        submitted: true,
        receipts: sampleReceipts,
      },
      global: {
        stubs: {
          UnifiedRoadmapStepper: true,
          FileUpload: true,
          BaseReceiptDetailModal: true,
          SbsiReportDocumentEditor: true,
        },
      },
    });

    expect(wrapper.text()).not.toContain(
      "Your liquidation has been submitted for review.",
    );
    expect(wrapper.text()).not.toContain("Back to Liquidations");
  });

  it("enables Step 9 File Reimbursement and emits forward-overpayment once the liquidation is submitted (even in view mode)", async () => {
    for (const status of [
      "pending",
      "under-review",
      "pending-under-review",
      "approved",
      "liquidated",
    ]) {
      const wrapper = mount(LiquidationSettlementForm, {
        props: {
          selectedAdvance: sampleAdvance,
          disabled: true,
          receipts: sampleReceipts,
          existingLiquidation: { id: 20, status },
          totalExpenseAmount: 6500,
          overpaymentAmount: 1500,
        },
        global: {
          stubs: {
            UnifiedRoadmapStepper: true,
            FileUpload: true,
            ScannedReceiptsList: true,
            SbsiReportDocumentEditor: true,
            BaseReceiptDetailModal: true,
          },
        },
      });

      const btn = wrapper.find('[data-testid="file-overpayment-reimbursement-btn"]');
      expect(btn.exists()).toBe(true);
      expect(btn.attributes("disabled")).toBeUndefined();
      expect(wrapper.text()).toContain(
        "Click below to create a reimbursement linked to this advance.",
      );
      await btn.trigger("click");
      expect(wrapper.emitted("forward-overpayment")).toHaveLength(1);
    }
  });
});
