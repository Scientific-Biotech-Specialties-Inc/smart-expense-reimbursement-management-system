// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach } from "vitest";
import { mount } from "@vue/test-utils";
import { nextTick } from "vue";
import { createPinia, setActivePinia } from "pinia";
import DisputePayoutModal from "./DisputePayoutModal.vue";
import { useReimbursementStore } from "@/stores/reimbursement";
import { useCashAdvanceStore } from "@/stores/cashAdvance";
import { useToast } from "@/composables/useToast";

describe("DisputePayoutModal — Structured Reason Dropdown, Conditional Context & Proof Preview", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    const { toasts, removeToast } = useToast();
    toasts.value.forEach((t) => removeToast(t.id));
  });

  const baseRecord = {
    id: 50,
    rawId: 50,
    type: "reimbursement",
    amount: 1500,
    currency: "PHP",
    payoutMethod: "Bank Transfer",
    payout_provider: "BPI",
    payout_account_name: "Juan Dela Cruz",
    payout_account_last4: "1234",
    payout: {
      id: 12,
      status: "disbursed",
      payout_method: "Bank Transfer",
      amount: "1500.00",
    },
  };

  const baseModalStub = {
    template:
      '<div v-if="isOpen" :data-z-index="zIndexClass"><slot /></div>',
    props: ["isOpen", "maxWidthClass", "zIndexClass"],
  };

  it("renders Reason dropdown with Not Credited, Wrong Account, and Wrong Amount and stacks with z-[60]", () => {
    const wrapper = mount(DisputePayoutModal, {
      props: { isOpen: true, record: baseRecord },
      global: { stubs: { BaseModal: baseModalStub } },
    });

    expect(wrapper.find("[data-z-index]").attributes("data-z-index")).toBe("z-[60]");

    const select = wrapper.find('[data-testid="dispute-reason-category-select"]');
    expect(select.exists()).toBe(true);

    const options = select.findAll("option").map((opt) => ({
      value: opt.attributes("value"),
      text: opt.text(),
    }));
    expect(options).toEqual([
      { value: "", text: "Select a reason..." },
      { value: "not_credited", text: "Not Credited" },
      { value: "wrong_account", text: "Wrong Account" },
      { value: "wrong_amount", text: "Wrong Amount" },
    ]);
  });

  it("submits Not Credited without requiring Details text and shows PDF preview pill", async () => {
    const store = useReimbursementStore();
    const openSpy = vi
      .spyOn(store, "openPayoutDispute")
      .mockResolvedValue({ id: 91, status: "open", reason_category: "not_credited" });

    const wrapper = mount(DisputePayoutModal, {
      props: { isOpen: true, record: baseRecord },
      global: { stubs: { BaseModal: baseModalStub } },
    });

    await wrapper
      .find('[data-testid="dispute-reason-category-select"]')
      .setValue("not_credited");

    const fileInput = wrapper.find('[data-testid="dispute-proof-file-input"]');
    const pdfFile = new File(["%PDF-1.4"], "history.pdf", {
      type: "application/pdf",
    });
    Object.defineProperty(fileInput.element, "files", { value: [pdfFile] });
    await fileInput.trigger("change");
    await nextTick();

    const preview = wrapper.find('[data-testid="dispute-proof-preview"]');
    expect(preview.exists()).toBe(true);
    expect(preview.text()).toContain("history.pdf");

    const submitBtn = wrapper.find('[data-testid="submit-dispute-btn"]');
    expect(submitBtn.attributes("disabled")).toBeUndefined();
    await submitBtn.trigger("click");
    await nextTick();

    expect(openSpy).toHaveBeenCalledWith(50, {
      file: pdfFile,
      reasonCategory: "not_credited",
      actualAmountReceived: null,
      reason: "",
    });
    expect(wrapper.emitted("submitted")).toBeTruthy();
    expect(wrapper.emitted("close")).toBeTruthy();
  });

  it("shows disbursed destination summary when Wrong Account is selected", async () => {
    const wrapper = mount(DisputePayoutModal, {
      props: { isOpen: true, record: baseRecord },
      global: { stubs: { BaseModal: baseModalStub } },
    });

    expect(
      wrapper.find('[data-testid="dispute-wrong-account-summary"]').exists(),
    ).toBe(false);

    await wrapper
      .find('[data-testid="dispute-reason-category-select"]')
      .setValue("wrong_account");
    await nextTick();

    const summary = wrapper.find('[data-testid="dispute-wrong-account-summary"]');
    expect(summary.exists()).toBe(true);
    expect(summary.text()).toContain("Bank Transfer");
    expect(summary.text()).toContain("BPI");
    expect(summary.text()).toContain("****1234");
    expect(summary.text()).toContain("Juan Dela Cruz");
  });

  it("requires Actual Amount Received (< expected net payout) and displays shortfall when Wrong Amount is selected", async () => {
    const store = useReimbursementStore();
    const openSpy = vi
      .spyOn(store, "openPayoutDispute")
      .mockResolvedValue({ id: 92, status: "open", reason_category: "wrong_amount" });

    const wrapper = mount(DisputePayoutModal, {
      props: { isOpen: true, record: baseRecord },
      global: { stubs: { BaseModal: baseModalStub } },
    });

    await wrapper
      .find('[data-testid="dispute-reason-category-select"]')
      .setValue("wrong_amount");

    const fileInput = wrapper.find('[data-testid="dispute-proof-file-input"]');
    const imgFile = new File(["pngbytes"], "shot.png", { type: "image/png" });
    Object.defineProperty(fileInput.element, "files", { value: [imgFile] });
    await fileInput.trigger("change");
    await nextTick();

    const amountInput = wrapper.find('[data-testid="dispute-actual-amount-input"]');
    expect(amountInput.exists()).toBe(true);

    // Invalid: >= expected payout (1500)
    await amountInput.setValue("1500");
    await amountInput.trigger("blur");
    await nextTick();

    expect(wrapper.find('[data-testid="dispute-actual-amount-error"]').text()).toContain(
      "less than",
    );
    expect(
      wrapper.find('[data-testid="submit-dispute-btn"]').attributes("disabled"),
    ).toBeDefined();

    // Valid: 1200 -> Shortfall 300.00
    await amountInput.setValue("1200");
    await nextTick();

    const shortfall = wrapper.find('[data-testid="dispute-shortfall-readout"]');
    expect(shortfall.exists()).toBe(true);
    expect(shortfall.text()).toContain("300.00");

    await wrapper
      .find('[data-testid="dispute-reason-input"]')
      .setValue("Only received 1200 in BPI");

    const submitBtn = wrapper.find('[data-testid="submit-dispute-btn"]');
    expect(submitBtn.attributes("disabled")).toBeUndefined();
    await submitBtn.trigger("click");
    await nextTick();

    expect(openSpy).toHaveBeenCalledWith(50, {
      file: imgFile,
      reasonCategory: "wrong_amount",
      actualAmountReceived: "1200",
      reason: "Only received 1200 in BPI",
    });
  });

  it("shows an error toast when API validation fails (e.g. tampered/multi-%%EOF PDF)", async () => {
    const store = useReimbursementStore();
    const { toasts } = useToast();
    const backendErrorMsg =
      "PDF contains 2 incremental saves (%%EOF) without a digital signature.";
    vi.spyOn(store, "openPayoutDispute").mockRejectedValue(
      new Error(backendErrorMsg),
    );

    const wrapper = mount(DisputePayoutModal, {
      props: { isOpen: true, record: baseRecord },
      global: { stubs: { BaseModal: baseModalStub } },
    });

    await wrapper
      .find('[data-testid="dispute-reason-category-select"]')
      .setValue("not_credited");

    const fileInput = wrapper.find('[data-testid="dispute-proof-file-input"]');
    const pdfFile = new File(["%PDF-1.4"], "edited.pdf", {
      type: "application/pdf",
    });
    Object.defineProperty(fileInput.element, "files", { value: [pdfFile] });
    await fileInput.trigger("change");
    await nextTick();

    await wrapper.find('[data-testid="submit-dispute-btn"]').trigger("click");
    await nextTick();
    await nextTick();

    expect(toasts.value.some((t) => t.type === "error" && t.message === backendErrorMsg)).toBe(
      true,
    );
  });

  it("submits via the cash advance store when isCashAdvance context is set", async () => {
    const caStore = useCashAdvanceStore();
    const openSpy = vi
      .spyOn(caStore, "openCashAdvanceDispute")
      .mockResolvedValue({ id: 9, status: "open", reason_category: "not_credited" });

    const wrapper = mount(DisputePayoutModal, {
      props: {
        isOpen: true,
        isCashAdvance: true,
        record: {
          id: 61,
          amount: 7500,
          currency: "PHP",
          payoutMethod: "Bank Transfer",
          payout_account_last4: "3304",
          payout: { id: 61, status: "disbursed", amount: "7500.00" },
        },
      },
      global: { stubs: { BaseModal: baseModalStub } },
    });

    await wrapper
      .find('[data-testid="dispute-reason-category-select"]')
      .setValue("not_credited");

    const fileInput = wrapper.find('[data-testid="dispute-proof-file-input"]');
    const pdfFile = new File(["%PDF-1.4"], "ca-history.pdf", { type: "application/pdf" });
    Object.defineProperty(fileInput.element, "files", { value: [pdfFile] });
    await fileInput.trigger("change");
    await nextTick();

    await wrapper.find('[data-testid="submit-dispute-btn"]').trigger("click");
    await nextTick();

    expect(openSpy).toHaveBeenCalledWith(61, {
      file: pdfFile,
      reasonCategory: "not_credited",
      actualAmountReceived: null,
      reason: "",
    });
    expect(wrapper.emitted("submitted")).toBeTruthy();
  });
});
