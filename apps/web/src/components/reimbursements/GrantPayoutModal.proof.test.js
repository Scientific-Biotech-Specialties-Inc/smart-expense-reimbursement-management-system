// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach } from "vitest";
import { mount } from "@vue/test-utils";
import { nextTick } from "vue";
import { createPinia, setActivePinia } from "pinia";
import GrantPayoutModal from "./GrantPayoutModal.vue";
import { useReimbursementStore } from "@/stores/reimbursement";
import { useCashAdvanceStore } from "@/stores/cashAdvance";

describe("GrantPayoutModal — Proof Upload, Verifying & Override Flow", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  const baseRecord = {
    id: 101,
    amount: "2500.00",
    currency: "PHP",
    description: "Client Travel",
    date: "2026-12-01",
    approved_at: "2026-12-03T10:00:00Z",
    approved_by: "Approver Jane",
    payout_channel_type: "bank",
    payout_provider: "BDO",
    payout_account_last4: "4321",
    status: "approved",
  };

  it("gates Step 2 -> Step 3 strictly until pre-grant proof is verified, blocking soft-flags/failures", async () => {
    const store = useReimbursementStore();
    const uploadPreGrantSpy = vi.spyOn(store, "uploadPreGrantProof");

    // 1. Soft-flagged / failed_hard result blocks advancement with no override button
    uploadPreGrantSpy.mockResolvedValueOnce({
      proof: {
        id: 201,
        payout_id: null,
        content_match_status: "failed_hard",
        extracted_fields_json: {
          hard_errors: ["Extraction confidence (0.65) is below 0.80; Finance review required."],
          soft_flags: [],
        },
      },
    });

    const wrapper = mount(GrantPayoutModal, {
      props: {
        isOpen: true,
        record: baseRecord,
        defaultGrantedBy: "Finance Staff",
      },
    });

    expect(wrapper.find("select#payout-method-select").exists()).toBe(false);
    expect(wrapper.find('[data-testid="proof-required-notice"]').exists()).toBe(false);

    // Step 1 -> Step 2 (Upload & Verify Proof)
    await wrapper.find('[data-testid="grant-step1-next-btn"]').trigger("click");
    await nextTick();

    const nextToSignBtn = () => wrapper.find('[data-testid="grant-step2-next-btn"]');
    expect(nextToSignBtn().attributes("disabled")).toBeDefined();

    const fileInput = wrapper.find('[data-testid="payout-proof-file-input"]');
    const badFile = new File(["%PDF-1.4"], "bad-proof.pdf", { type: "application/pdf" });
    Object.defineProperty(fileInput.element, "files", { value: [badFile], configurable: true });
    await fileInput.trigger("change");
    await nextTick();
    await nextTick();

    // Selection auto-uploads for verification — no Upload & Verify button in Step 2.
    expect(wrapper.find('[data-testid="upload-payout-proof-btn"]').exists()).toBe(false);
    expect(wrapper.text()).toContain("Browse");
    expect(uploadPreGrantSpy).toHaveBeenCalledWith(101, badFile);
    expect(wrapper.find('[data-testid="pregrant-rejected-alert"]').text()).toContain("0.65");
    expect(wrapper.find('[data-testid="submit-override-btn"]').exists()).toBe(false);
    expect(nextToSignBtn().attributes("disabled")).toBeDefined();

    // 2. Clean matching proof passes -> unlocks Step 3 Sign & Grant -> emits payout_proof_id
    uploadPreGrantSpy.mockResolvedValueOnce({
      proof: {
        id: 202,
        payout_id: null,
        content_match_status: "passed",
        reference_number: "BDO-REF-202",
        extracted_fields_json: {
          amount: 2500,
          reference_number: "BDO-REF-202",
          transfer_date: "Dec 9, 2026",
          account_last4: "4321",
        },
      },
    });

    const goodInput = wrapper.find('[data-testid="payout-proof-file-input"]');
    const goodFile = new File(["%PDF-1.4"], "good-proof.pdf", { type: "application/pdf" });
    Object.defineProperty(goodInput.element, "files", { value: [goodFile], configurable: true });
    await goodInput.trigger("change");
    await nextTick();
    await nextTick();

    expect(wrapper.find('[data-testid="pregrant-verified-card"]').text()).toContain("BDO-REF-202");
    expect(nextToSignBtn().attributes("disabled")).toBeUndefined();

    await nextToSignBtn().trigger("click");
    await nextTick();

    await wrapper.findComponent({ name: "BaseSignaturePad" }).vm.$emit("update:modelValue", "data:image/png;base64,sig202");
    await wrapper.find('[data-testid="grant-confirm-password-input"]').setValue("secret123");
    await nextTick();

    await wrapper.find('[data-testid="final-grant-proceed-btn"]').trigger("click");
    const emitted = wrapper.emitted("confirm");
    expect(emitted).toBeTruthy();
    expect(emitted[0][0]).toMatchObject({
      granted_by: "Finance Staff",
      payout_method: "Bank Transfer",
      payout_proof_id: 202,
      granter_signature: "data:image/png;base64,sig202",
      password: "secret123",
    });
  });

  it("displays accessible verifying state when pending pre-grant proof is awaiting AI callback", async () => {
    const wrapper = mount(GrantPayoutModal, {
      props: {
        isOpen: true,
        record: {
          ...baseRecord,
          latest_pre_grant_proof: {
            id: 203,
            payout_id: null,
            content_match_status: "pending",
          },
        },
        defaultGrantedBy: "Finance Staff",
      },
    });

    await wrapper.find('[data-testid="grant-step1-next-btn"]').trigger("click");
    await nextTick();

    const verifyingBox = wrapper.find('[data-testid="pregrant-verifying-status"]');
    expect(verifyingBox.exists()).toBe(true);
    expect(verifyingBox.attributes("aria-busy")).toBe("true");
    expect(wrapper.find('[data-testid="grant-step2-next-btn"]').attributes("disabled")).toBeDefined();
  });

  it("renders proof upload step when payout status is pending_proof and uploads via store", async () => {
    const store = useReimbursementStore();
    const uploadSpy = vi.spyOn(store, "uploadPayoutProof").mockResolvedValue({
      payout: { id: 10, status: "disbursed" },
      proof: { id: 55, content_match_status: "passed" },
    });

    const pendingProofRecord = {
      ...baseRecord,
      status: "granted",
      payout: {
        id: 10,
        status: "pending_proof",
        payout_method: "Bank Transfer",
        amount: "2500.00",
      },
    };

    const wrapper = mount(GrantPayoutModal, {
      props: {
        isOpen: true,
        record: pendingProofRecord,
        defaultGrantedBy: "Finance Staff",
      },
    });

    const fileInput = wrapper.find('[data-testid="payout-proof-file-input"]');
    expect(fileInput.exists()).toBe(true);

    const file = new File(["%PDF-1.4"], "receipt.pdf", { type: "application/pdf" });
    Object.defineProperty(fileInput.element, "files", { value: [file] });
    await fileInput.trigger("change");
    await nextTick();
    // Legacy post-grant picker shows the chosen filename before its manual upload.
    expect(wrapper.text()).toContain("receipt.pdf");

    const uploadBtn = wrapper.find('[data-testid="upload-payout-proof-btn"]');
    expect(uploadBtn.attributes("disabled")).toBeUndefined();
    await uploadBtn.trigger("click");
    await nextTick();

    expect(uploadSpy).toHaveBeenCalledWith(101, file);
  });

  it("displays accessible loading/polling state when payout status is verifying", () => {
    const verifyingRecord = {
      ...baseRecord,
      status: "granted",
      payout: {
        id: 10,
        status: "verifying",
        payout_method: "E-wallet",
        amount: "2500.00",
      },
    };

    const wrapper = mount(GrantPayoutModal, {
      props: {
        isOpen: true,
        record: verifyingRecord,
        defaultGrantedBy: "Finance Staff",
      },
    });

    const statusRegion = wrapper.find('[data-testid="payout-verifying-status"]');
    expect(statusRegion.exists()).toBe(true);
    expect(statusRegion.attributes("role")).toBe("status");
    expect(statusRegion.attributes("aria-busy")).toBe("true");
  });

  it("renders extracted vs expected comparison on needs_override and enforces >=20-char reason + password", async () => {
    const store = useReimbursementStore();
    const overrideSpy = vi.spyOn(store, "overridePayoutProof").mockResolvedValue({
      payout: { id: 10, status: "verifying" },
      proof: { id: 77, content_match_status: "overridden" },
    });

    const overrideRecord = {
      ...baseRecord,
      status: "granted",
      payout: {
        id: 10,
        status: "pending_proof",
        payout_method: "Bank Transfer",
        amount: "2500.00",
        latest_disbursement_proof: {
          id: 77,
          content_match_status: "needs_override",
          extracted_fields_json: {
            amount: "2485.00",
            reference_number: "BDO-998877",
            account_last4: "4321",
            soft_flags: ["Amount differs by PHP 15.00 transfer fee"],
          },
        },
      },
    };

    const wrapper = mount(GrantPayoutModal, {
      props: {
        isOpen: true,
        record: overrideRecord,
        defaultGrantedBy: "Finance Staff",
      },
    });

    const comparison = wrapper.find('[data-testid="override-comparison-panel"]');
    expect(comparison.exists()).toBe(true);
    expect(comparison.text()).toContain("2,485.00");
    expect(comparison.text()).toContain("2,500.00");
    expect(comparison.text()).toContain("BDO-998877");
    expect(comparison.text()).toContain("Amount differs by PHP 15.00 transfer fee");

    const reasonInput = wrapper.find('[data-testid="override-reason-input"]');
    const passwordInput = wrapper.find('[data-testid="override-password-input"]');
    const overrideBtn = wrapper.find('[data-testid="submit-override-btn"]');

    await reasonInput.setValue("Too short");
    await reasonInput.trigger("blur");
    await nextTick();
    expect(wrapper.find('[data-testid="override-reason-error"]').exists()).toBe(true);
    expect(overrideBtn.attributes("disabled")).toBeDefined();

    await reasonInput.setValue("Bank deducted PHP 15.00 InstaPay transfer fee on disbursement.");
    await passwordInput.setValue("secret123");
    await nextTick();
    expect(overrideBtn.attributes("disabled")).toBeUndefined();

    await overrideBtn.trigger("click");
    await nextTick();

    expect(overrideSpy).toHaveBeenCalledWith(101, {
      proof_id: 77,
      reason: "Bank deducted PHP 15.00 InstaPay transfer fee on disbursement.",
      password: "secret123",
    });
  });

  it("requires verified proof for E-wallet cash advances instead of a typed reference (parity)", async () => {
    const caStore = useCashAdvanceStore();
    // uploadPreGrantProof does not exist on the store yet (RED); spy falls back to a stub fn.
    caStore.uploadPreGrantProof = vi.fn().mockResolvedValue({
      proof: {
        id: 303,
        payout_id: null,
        cash_advance_id: 61,
        content_match_status: "passed",
        reference_number: "CA-REF-303",
        extracted_fields_json: {
          amount: 7500,
          reference_number: "CA-REF-303",
          account_last4: "4321",
        },
      },
    });

    const wrapper = mount(GrantPayoutModal, {
      props: {
        isOpen: true,
        isCashAdvance: true,
        title: "Disburse Cash Advance",
        record: {
          id: 61,
          amount: "7500.00",
          currency: "PHP",
          date: "2026-10-10",
          approved_at: "2026-10-12T09:00:00Z",
          approved_by: "Approver Jane",
          payout_method: "E-wallet",
          payout_provider: "GCash",
          payout_account_last4: "4321",
          payout_account_name: "Juan Dela Cruz",
          status: "approved",
          expected_liquidation_date: "2026-10-25",
        },
        defaultGrantedBy: "Finance Staff",
      },
    });

    await wrapper.find('[data-testid="grant-step1-next-btn"]').trigger("click");
    await nextTick();

    // Step 2 is proof upload, not the reference-number input
    expect(wrapper.find('[data-testid="payout-proof-file-input"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="payout-reference-input"]').exists()).toBe(false);

    const fileInput = wrapper.find('[data-testid="payout-proof-file-input"]');
    const file = new File(["%PDF-1.4"], "ca-proof.pdf", { type: "application/pdf" });
    Object.defineProperty(fileInput.element, "files", { value: [file], configurable: true });
    await fileInput.trigger("change");
    await nextTick();
    await nextTick();

    expect(caStore.uploadPreGrantProof).toHaveBeenCalledWith(61, file);
    expect(wrapper.find('[data-testid="pregrant-verified-card"]').text()).toContain("CA-REF-303");

    await wrapper.find('[data-testid="grant-step2-next-btn"]').trigger("click");
    await nextTick();

    await wrapper.findComponent({ name: "BaseSignaturePad" }).vm.$emit("update:modelValue", "data:image/png;base64,sig303");
    await wrapper.find('[data-testid="grant-confirm-password-input"]').setValue("secret123");
    await nextTick();

    await wrapper.find('[data-testid="final-grant-proceed-btn"]').trigger("click");
    const emitted = wrapper.emitted("confirm");
    expect(emitted).toBeTruthy();
    expect(emitted[0][0]).toMatchObject({
      payout_method: "E-wallet",
      payout_proof_id: 303,
      granter_signature: "data:image/png;base64,sig303",
    });
    expect(emitted[0][0].reference_number).toBeUndefined();
    expect(emitted[0][0].reference).toBeUndefined();
  });

  it("skips Step 2 proof to Step 3 and emits proof_skipped without payout_proof_id", async () => {
    const wrapper = mount(GrantPayoutModal, {
      props: { isOpen: true, record: baseRecord, defaultGrantedBy: "Finance Staff" },
    });
    await wrapper.find('[data-testid="grant-step1-next-btn"]').trigger("click");
    await nextTick();
    const skipBtn = wrapper.find('[data-testid="grant-step2-skip-btn"]');
    expect(skipBtn.exists()).toBe(true);
    await skipBtn.trigger("click");
    await nextTick();
    await wrapper.findComponent({ name: "BaseSignaturePad" }).vm.$emit("update:modelValue", "data:image/png;base64,sigskip");
    await wrapper.find('[data-testid="grant-confirm-password-input"]').setValue("secret123");
    await nextTick();
    await wrapper.find('[data-testid="final-grant-proceed-btn"]').trigger("click");
    const emitted = wrapper.emitted("confirm");
    expect(emitted).toBeTruthy();
    expect(emitted[0][0].proof_skipped).toBe(true);
    expect(emitted[0][0].payout_proof_id).toBeUndefined();
  });

  it("skips Step 2 reference branch to Step 3 and emits proof_skipped without reference", async () => {
    const wrapper = mount(GrantPayoutModal, {
      props: {
        isOpen: true,
        record: { ...baseRecord, payout_method: "Card", payout_channel_type: null },
        defaultGrantedBy: "Finance Staff",
      },
    });
    await wrapper.find('[data-testid="grant-step1-next-btn"]').trigger("click");
    await nextTick();
    expect(wrapper.find('[data-testid="payout-reference-input"]').exists()).toBe(true);
    await wrapper.find('[data-testid="grant-step2-skip-btn"]').trigger("click");
    await nextTick();
    await wrapper.findComponent({ name: "BaseSignaturePad" }).vm.$emit("update:modelValue", "data:image/png;base64,sigskip2");
    await wrapper.find('[data-testid="grant-confirm-password-input"]').setValue("secret123");
    await nextTick();
    await wrapper.find('[data-testid="final-grant-proceed-btn"]').trigger("click");
    const emitted = wrapper.emitted("confirm");
    expect(emitted).toBeTruthy();
    expect(emitted[0][0].proof_skipped).toBe(true);
    expect(emitted[0][0].reference_number).toBeUndefined();
  });
});
