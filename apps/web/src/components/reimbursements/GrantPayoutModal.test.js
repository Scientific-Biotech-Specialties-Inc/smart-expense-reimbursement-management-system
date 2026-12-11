// @vitest-environment happy-dom
import { describe, it, expect } from "vitest";
import { mount } from "@vue/test-utils";
import { nextTick } from "vue";
import GrantPayoutModal from "./GrantPayoutModal.vue";

describe("GrantPayoutModal — 3-Step Payout Flow (G2-043 to G2-046)", () => {
  const sampleApprovedRecord = {
    id: 42,
    amount: "4500.00",
    currency: "PHP",
    description: "Regional Conference Expenses",
    date: "2026-10-01",
    approved_at: "2026-10-05T10:00:00Z",
    approved_by: "Approver Jane",
    status: "approved",
  };

  it("renders Step 1 summary (dates, amount, approver, destination) and Granted by without a method selector", () => {
    const wrapper = mount(GrantPayoutModal, {
      props: {
        isOpen: true,
        record: sampleApprovedRecord,
        defaultGrantedBy: "Admin John",
      },
    });

    const text = wrapper.text();
    expect(text).toContain("4,500.00");
    expect(text).toContain("Approver Jane");
    expect(text).toContain("Oct 1, 2026");
    expect(text).toContain("Oct 5, 2026");
    expect(wrapper.find('[data-testid="grant-payout-stepper"]').exists()).toBe(true);
    // Granted by is read-only next to Approved by (authenticated granter), never an editable input.
    expect(wrapper.find('[data-testid="grant-granted-by-input"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="grant-granted-by-value"]').text()).toContain("Admin John");
    expect(wrapper.find("select#payout-method-select").exists()).toBe(false);
    expect(wrapper.find("input#payout-method-other-input").exists()).toBe(false);
    expect(wrapper.find('[data-testid="grant-step1-next-btn"]').attributes("disabled")).toBeUndefined();
  });

  it("walks 3 steps (Summary -> Reference -> Sign & Grant) for Card/Other methods and requires signature + password in Step 3", async () => {
    const wrapper = mount(GrantPayoutModal, {
      props: {
        isOpen: true,
        record: {
          ...sampleApprovedRecord,
          payout_method: "Other",
          payout_method_other: "Direct Bank Wire",
          payout_provider: "UnionBank",
          payout_account_last4: "4455",
        },
        defaultGrantedBy: "Admin John",
      },
    });

    expect(wrapper.find('[data-testid="requested-payout-summary"]').text()).toContain("Other (Direct Bank Wire)");
    // No redundant ****last4 on the summary line: Finance sees the full number in the copy box below.
    expect(wrapper.find('[data-testid="requested-payout-summary"]').text()).not.toContain("UnionBank · ****4455");

    // Step 1 -> Step 2
    await wrapper.find('[data-testid="grant-step1-next-btn"]').trigger("click");
    await nextTick();

    const refInput = wrapper.find('[data-testid="payout-reference-input"]');
    expect(refInput.exists()).toBe(true);
    const step2Next = wrapper.find('[data-testid="grant-step2-next-btn"]');
    expect(step2Next.attributes("disabled")).toBeDefined();

    await refInput.setValue("WIRE-REF-001");
    await nextTick();
    expect(step2Next.attributes("disabled")).toBeUndefined();

    // Step 2 -> Step 3 (Signature + Password combined)
    await step2Next.trigger("click");
    await nextTick();

    const finalBtn = wrapper.find('[data-testid="final-grant-proceed-btn"]');
    expect(finalBtn.attributes("disabled")).toBeDefined();

    const sigPad = wrapper.findComponent({ name: "BaseSignaturePad" });
    expect(sigPad.props("required")).toBe(true);
    await sigPad.vm.$emit("update:modelValue", "data:image/png;base64,granterSig");
    await wrapper.find('[data-testid="grant-confirm-password-input"]').setValue("secret123");
    await nextTick();

    expect(finalBtn.attributes("disabled")).toBeUndefined();
    await finalBtn.trigger("click");

    const emitted = wrapper.emitted("confirm");
    expect(emitted).toBeTruthy();
    expect(emitted[0][0]).toMatchObject({
      granted_by: "Admin John",
      payout_method: "Other",
      payout_method_other: "Direct Bank Wire",
      reference_number: "WIRE-REF-001",
      granter_signature: "data:image/png;base64,granterSig",
      password: "secret123",
    });
  });

  it("supports custom Cash Advance 3-step labels and hides Step 1 financial summary in Step 3", async () => {
    const cashAdvanceRecord = {
      id: 77,
      amount: "12500.00",
      currency: "PHP",
      requested: "2026-10-10",
      approvedAt: "2026-10-12T14:30:00Z",
      approvedBy: "Manager Maria",
      payout_method: "Card",
      payout_provider: "BPI Card",
      payout_account_last4: "4242",
      status: "approved",
    };

    const wrapper = mount(GrantPayoutModal, {
      props: {
        isOpen: true,
        record: cashAdvanceRecord,
        defaultGrantedBy: "Finance Admin",
        title: "Disburse Cash Advance",
        confirmTitle: "Confirm Cash Advance Handover",
        submitLabel: "Submit Disbursement",
        confirmLabel: "Confirm & Disburse",
      },
    });

    const text = wrapper.text();
    expect(text).toContain("Disburse Cash Advance");
    expect(text).toContain("12,500.00");
    expect(text).toContain("Oct 10, 2026");
    expect(text).toContain("Oct 12, 2026");
    expect(text).toContain("Manager Maria");

    await wrapper.find('[data-testid="grant-step1-next-btn"]').trigger("click");
    await nextTick();
    await wrapper.find('[data-testid="payout-reference-input"]').setValue("CA-REF-77");
    await wrapper.find('[data-testid="grant-step2-next-btn"]').trigger("click");
    await nextTick();

    expect(wrapper.text()).toContain("Confirm Cash Advance Handover");
    expect(wrapper.text()).not.toContain("Ref #77");
    expect(wrapper.text()).not.toContain("12,500.00");
    expect(wrapper.find('[data-testid="payout-header-meta"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="final-grant-proceed-btn"]').text()).toBe("Confirm & Disburse");
  });

  it("displays full decrypted Send To Account # in Step 1 for Finance and hides it in Step 3", async () => {
    const wrapper = mount(GrantPayoutModal, {
      props: {
        isOpen: true,
        record: {
          id: 91,
          amount: "5200.00",
          currency: "PHP",
          date: "2026-12-01",
          approved_at: "2026-12-02T09:00:00Z",
          approved_by: "Finance Approver",
          payout_method: "Visa",
          payout_provider: "BPI Visa",
          payout_account_last4: "8899",
          payout_account_number: "4532-0011-2233-8899",
          status: "approved",
        },
        defaultGrantedBy: "Finance Officer",
      },
    });

    const accountBox = wrapper.find('[data-testid="grant-payout-account-number"]');
    expect(accountBox.exists()).toBe(true);
    expect(accountBox.text()).toContain("4532-0011-2233-8899");
    expect(wrapper.find('[data-testid="copy-payout-account-btn"]').exists()).toBe(true);

    await wrapper.find('[data-testid="grant-step1-next-btn"]').trigger("click");
    await nextTick();
    await wrapper.find('[data-testid="payout-reference-input"]').setValue("VISA-REF-91");
    await wrapper.find('[data-testid="grant-step2-next-btn"]').trigger("click");
    await nextTick();

    expect(wrapper.text()).not.toContain("4532-0011-2233-8899");
  });

  it("shows OK-to-proceed banner instead of proof upload in Step 2 for PHP 0.00 Penalty Offset", async () => {
    const wrapper = mount(GrantPayoutModal, {
      props: {
        isOpen: true,
        record: {
          ...sampleApprovedRecord,
          penalty_deduction_preview: {
            estimated_deduction: 4500,
            estimated_net_payout: 0,
            unpaid_penalty_total: 5000,
            remaining_penalty_after: 500,
            allocations: [],
          },
        },
        defaultGrantedBy: "Finance Admin",
      },
    });

    expect(wrapper.find('[data-testid="penalty-offset-notice"]').text()).toContain("Penalty Offset");
    expect(wrapper.findAll('[data-testid^="grant-step-pill-"]')).toHaveLength(3);

    await wrapper.find('[data-testid="grant-step1-next-btn"]').trigger("click");
    await nextTick();

    const banner = wrapper.find('[data-testid="zero-net-ok-banner"]');
    expect(banner.exists()).toBe(true);
    expect(banner.text()).toContain("OK to proceed");
    expect(wrapper.find('[data-testid="payout-proof-file-input"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="payout-reference-input"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="grant-step2-next-btn"]').attributes("disabled")).toBeUndefined();

    await wrapper.find('[data-testid="grant-step2-next-btn"]').trigger("click");
    await nextTick();

    expect(wrapper.findComponent({ name: "BaseSignaturePad" }).exists()).toBe(true);
    expect(wrapper.find('[data-testid="grant-confirm-password-input"]').exists()).toBe(true);
  });

  it("shows OK-to-proceed banner in Step 2 when persisted net payout is PHP 0.00 without a preview", async () => {
    const wrapper = mount(GrantPayoutModal, {
      props: {
        isOpen: true,
        record: {
          ...sampleApprovedRecord,
          payout_method: "Bank Transfer",
          net_payout_amount: "0.00",
          penalty_deduction_amount: "4500.00",
        },
        defaultGrantedBy: "Finance Admin",
      },
    });

    await wrapper.find('[data-testid="grant-step1-next-btn"]').trigger("click");
    await nextTick();

    const banner = wrapper.find('[data-testid="zero-net-ok-banner"]');
    expect(banner.exists()).toBe(true);
    expect(banner.text()).toContain("OK to proceed");
    expect(wrapper.find('[data-testid="payout-proof-file-input"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="payout-reference-input"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="grant-step2-next-btn"]').attributes("disabled")).toBeUndefined();

    await wrapper.find('[data-testid="grant-step2-next-btn"]').trigger("click");
    await nextTick();

    await wrapper.findComponent({ name: "BaseSignaturePad" }).vm.$emit("update:modelValue", "data:image/png;base64,granterSig");
    await wrapper.find('[data-testid="grant-confirm-password-input"]').setValue("secret123");
    await nextTick();
    await wrapper.find('[data-testid="final-grant-proceed-btn"]').trigger("click");

    const emitted = wrapper.emitted("confirm");
    expect(emitted).toBeTruthy();
    expect(emitted[0][0]).toMatchObject({
      payout_method: "Bank Transfer",
      granter_signature: "data:image/png;base64,granterSig",
      password: "secret123",
    });
    expect(emitted[0][0].payout_proof_id).toBeUndefined();
    expect(emitted[0][0].reference_number).toBeUndefined();
  });
});
