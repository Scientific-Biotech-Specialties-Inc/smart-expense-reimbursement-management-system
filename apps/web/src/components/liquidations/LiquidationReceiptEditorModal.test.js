// @vitest-environment happy-dom
import { describe, it, expect, beforeEach } from "vitest";
import { mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import LiquidationReceiptEditorModal from "./LiquidationReceiptEditorModal.vue";
import ReceiptsManagementHeader from "@/components/reimbursements/ReceiptsManagementHeader.vue";
import ScannedReceiptsList from "@/components/reimbursements/ScannedReceiptsList.vue";

describe("LiquidationReceiptEditorModal", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  const sampleReceipt = {
    id: 10,
    name: "lunch.jpg",
    merchantName: "Jollibee",
    date: "2026-10-12",
    tin: "123-456-789-000",
    invoiceNumber: "INV-010",
    location: "Makati",
    categoryId: 1,
    eventType: "Meal",
    amount: 500,
    subtotal: "446.43",
    tax: "53.57",
    ocrStatus: "done",
  };

  function mountModal(props = {}) {
    return mount(LiquidationReceiptEditorModal, {
      props: {
        isOpen: true,
        mode: "add",
        receipts: [sampleReceipt],
        categories: [{ id: 1, name: "Meals" }],
        ...props,
      },
      global: {
        stubs: {
          BaseModal: {
            props: ["isOpen", "title"],
            template: `<div v-if="isOpen" data-testid="base-modal-stub"><slot /></div>`,
          },
          ScannedReceiptsList: {
            name: "ScannedReceiptsList",
            props: ["receipts", "categories", "allowRemove", "disabled"],
            template: `<div data-testid="scanned-receipts-list-stub" :data-count="receipts.length"></div>`,
          },
        },
      },
    });
  }

  it("renders ReceiptsManagementHeader and ScannedReceiptsList in add mode and emits add-receipts", async () => {
    const wrapper = mountModal({ mode: "add" });

    expect(wrapper.findComponent(ReceiptsManagementHeader).exists()).toBe(true);
    expect(wrapper.findComponent(ScannedReceiptsList).exists()).toBe(true);
    expect(wrapper.text()).toContain("Add Receipt");
    expect(wrapper.text()).toContain("1 receipt ready.");

    wrapper.findComponent(ReceiptsManagementHeader).vm.$emit("add-receipts");
    wrapper.findComponent(ReceiptsManagementHeader).vm.$emit("open-segmented-upload");

    const addEvents = wrapper.emitted("add-receipts");
    expect(addEvents).toEqual([["single"], ["multi"]]);

    await wrapper.find('[data-testid="receipt-editor-done-btn"]').trigger("click");
    expect(wrapper.emitted("close")).toHaveLength(1);
  });

  it("hides ReceiptsManagementHeader in edit mode and shows retry button when OCR failed", async () => {
    const failedReceipt = {
      ...sampleReceipt,
      ocrStatus: "failed",
      rejectionReason: "OCR service unavailable",
    };
    const wrapper = mountModal({
      mode: "edit",
      receipts: [failedReceipt],
    });

    expect(wrapper.findComponent(ReceiptsManagementHeader).exists()).toBe(false);
    expect(wrapper.text()).toContain("Edit Receipt");
    expect(wrapper.text()).toContain("OCR service unavailable");

    const retryBtn = wrapper
      .findAll("button")
      .find((b) => b.text().includes("Retry OCR"));
    expect(retryBtn).toBeDefined();
    await retryBtn.trigger("click");
    expect(wrapper.emitted("retry-ocr")?.[0]?.[0]).toEqual(failedReceipt);
  });

  it("shows processing status while OCR is running and still allows closing via Done", async () => {
    const processingReceipt = {
      ...sampleReceipt,
      ocrStatus: "processing",
    };
    const wrapper = mountModal({
      mode: "add",
      receipts: [processingReceipt],
    });

    expect(wrapper.text()).toContain("Scanning receipt");
    const doneBtn = wrapper.find('[data-testid="receipt-editor-done-btn"]');
    expect(doneBtn.attributes("disabled")).toBeUndefined();
    await doneBtn.trigger("click");
    expect(wrapper.emitted("close")).toHaveLength(1);
  });

  it("does not render modal when no receipts are in the editor session", () => {
    const wrapper = mountModal({
      isOpen: true,
      mode: "add",
      receipts: [],
    });

    expect(wrapper.find('[data-testid="base-modal-stub"]').exists()).toBe(false);
  });

  it("shows missing-fields warning instead of ready status when eventType is empty", () => {
    const missingEventTypeReceipt = {
      ...sampleReceipt,
      eventType: "",
    };
    const wrapper = mountModal({
      mode: "edit",
      receipts: [missingEventTypeReceipt],
    });

    expect(wrapper.text()).toContain("Some required receipt fields are missing");
    expect(wrapper.text()).not.toContain("1 receipt ready.");
  });
});
