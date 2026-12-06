// @vitest-environment happy-dom
import { describe, it, expect, beforeEach } from "vitest";
import { mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { useAuthStore } from "@/stores/auth";
import DecisionConfirmationModal from "./DecisionConfirmationModal.vue";
import ReceiptDetailsModal from "@/components/reimbursements/ReceiptDetailsModal.vue";
import LiquidationReceiptModal from "@/components/liquidations/LiquidationReceiptModal.vue";

const BaseModalStub = {
  props: ["isOpen", "zIndexClass", "title", "description"],
  emits: ["close"],
  template: `<div v-if="isOpen" class="base-modal-stub" :data-z="zIndexClass"><slot /></div>`,
};

const BaseReceiptDetailModalStub = {
  props: ["isOpen", "receipt"],
  emits: ["close"],
  template: `<div v-if="isOpen" class="receipt-detail-stub"><slot name="actions" /></div>`,
};

describe("Receipt decision modal confirmations (passwordless)", () => {
  beforeEach(() => {
    const pinia = createPinia();
    setActivePinia(pinia);
    const auth = useAuthStore();
    auth.user = { id: 99, role: "admin", email: "admin@example.com" };
  });

  it("DecisionConfirmationModal approve mode skips password when requirePassword is false", async () => {
    const wrapper = mount(DecisionConfirmationModal, {
      props: {
        isOpen: true,
        mode: "approve",
        requirePassword: false,
        title: "Approve Receipt",
        confirmLabel: "Approve Receipt",
      },
      global: {
        stubs: { BaseModal: BaseModalStub },
      },
    });

    expect(wrapper.find('input[type="password"]').exists()).toBe(false);
    const confirmBtn = wrapper
      .findAll("button")
      .find((b) => b.text().includes("Approve Receipt"));
    expect(confirmBtn).toBeTruthy();
    expect(confirmBtn.attributes("disabled")).toBeUndefined();

    await confirmBtn.trigger("click");
    expect(wrapper.emitted("confirm")).toHaveLength(1);
  });

  it("DecisionConfirmationModal reject mode prompts for reason without password and validates length", async () => {
    const wrapper = mount(DecisionConfirmationModal, {
      props: {
        isOpen: true,
        mode: "reject",
        requirePassword: false,
        title: "Reject Receipt",
        confirmLabel: "Reject Receipt",
        comment: "",
      },
      global: {
        stubs: { BaseModal: BaseModalStub },
      },
    });

    expect(wrapper.find('input[type="password"]').exists()).toBe(false);
    const textarea = wrapper.find("textarea");
    expect(textarea.exists()).toBe(true);

    const rejectBtn = wrapper
      .findAll("button")
      .find((b) => b.text().includes("Reject Receipt"));
    expect(rejectBtn.attributes("disabled")).toBeDefined();

    await textarea.trigger("blur");
    expect(wrapper.text()).toContain("Please enter at least 10 characters.");

    await wrapper.setProps({ comment: "Receipt is blurred and missing TIN." });
    expect(rejectBtn.attributes("disabled")).toBeUndefined();

    await rejectBtn.trigger("click");
    expect(wrapper.emitted("confirm")).toHaveLength(1);
  });

  it("ReceiptDetailsModal opens modal confirmation without password and captures rejection reason", async () => {
    const receipt = {
      id: 10,
      user_id: 2,
      status: "pending",
      vendor_name: "Sample Store",
      vat_classification: "vat",
      total_amount: 1120,
      vat_amount: 120,
    };

    const wrapper = mount(ReceiptDetailsModal, {
      props: {
        isOpen: true,
        receipt,
        reimbursementStatus: "pending",
        pendingDecisionAction: "Reject",
        reviewerNotes: "Blurry receipt image without visible TIN.",
      },
      global: {
        stubs: {
          BaseModal: BaseModalStub,
          BaseReceiptDetailModal: BaseReceiptDetailModalStub,
          CmsSuggestVendorAction: true,
        },
      },
    });

    // Old inline bar and inline optional notes box should no longer appear
    expect(wrapper.text()).not.toContain("Reject this receipt?");
    expect(wrapper.find(".receipt-detail-stub textarea").exists()).toBe(false);

    // Modal confirmation renders above BaseReceiptDetailModal without password input
    const modal = wrapper.find(".base-modal-stub");
    expect(modal.exists()).toBe(true);
    expect(modal.attributes("data-z")).toBe("z-[70]");
    expect(modal.find('input[type="password"]').exists()).toBe(false);
    expect(modal.find("textarea").exists()).toBe(true);

    const confirmBtn = modal
      .findAll("button")
      .find((b) => b.text().includes("Reject Receipt"));
    await confirmBtn.trigger("click");

    expect(wrapper.emitted("confirm-decision")).toHaveLength(1);
  });

  it("LiquidationReceiptModal opens modal confirmation without password and emits rejection reason", async () => {
    const receipt = {
      id: 42,
      merchantName: "Coffee Shop",
      amount: 500,
      decision: "pending",
    };

    const wrapper = mount(LiquidationReceiptModal, {
      props: {
        isOpen: true,
        receipt,
        pendingDecision: "rejected",
        isReviewingOwnLiquidation: false,
        getFileUrl: () => null,
      },
      global: {
        stubs: {
          BaseModal: BaseModalStub,
          BaseReceiptDetailModal: BaseReceiptDetailModalStub,
        },
      },
    });

    expect(wrapper.text()).not.toContain("rejected this receipt?");

    const modal = wrapper.find(".base-modal-stub");
    expect(modal.exists()).toBe(true);
    expect(modal.attributes("data-z")).toBe("z-[70]");
    expect(modal.find('input[type="password"]').exists()).toBe(false);

    const textarea = modal.find("textarea");
    await textarea.setValue("Receipt date does not match trip dates.");

    const rejectBtn = modal
      .findAll("button")
      .find((b) => b.text().includes("Reject Receipt"));
    await rejectBtn.trigger("click");

    expect(wrapper.emitted("confirm-decision")).toHaveLength(1);
    expect(wrapper.emitted("confirm-decision")[0][0]).toEqual({
      reason: "Receipt date does not match trip dates.",
    });
  });
});
