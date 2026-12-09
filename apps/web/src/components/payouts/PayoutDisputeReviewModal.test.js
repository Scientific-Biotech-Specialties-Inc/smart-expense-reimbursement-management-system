// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach } from "vitest";
import { mount } from "@vue/test-utils";
import { nextTick } from "vue";
import { createPinia, setActivePinia } from "pinia";
import PayoutDisputeReviewModal from "./PayoutDisputeReviewModal.vue";
import { useReimbursementStore } from "@/stores/reimbursement";

describe("PayoutDisputeReviewModal — Side-by-Side Dispute Reviewer", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  const sampleDisputeOpen = {
    id: 33,
    payout_id: 12,
    status: "open",
    reason: "Transfer did not arrive in my BDO savings account.",
    created_at: "2026-12-06T09:00:00Z",
    opener: { id: 9, name: "Juan Dela Cruz", email: "juan@example.com" },
    payout: {
      id: 12,
      reimbursement_id: 50,
      status: "disputed",
      payout_method: "Bank Transfer",
      amount: "3200.00",
      disbursed_at: "2026-12-05T10:00:00Z",
    },
    reimbursement: {
      id: 50,
      reference_no: "REIMB-50",
      description: "Hotel Accommodation",
      amount: "3200.00",
      net_payout_amount: "3200.00",
      payout_provider: "BDO",
      payout_account_last4: "4321",
      employee_name: "Juan Dela Cruz",
    },
    company_proof: {
      id: 88,
      url: "https://storage.test/raw-88.png",
      mime_type: "image/png",
      visibility: "raw",
      reference_number: "BDO-REF-001",
      metadata_status: "passed",
    },
    initial_proof: {
      id: 91,
      url: "https://storage.test/emp-91.png",
      mime_type: "image/png",
      visibility: "employee",
      metadata_status: "clean_no_exif",
    },
    official_pdf_proof: null,
    can_resolve: true,
    segregation_blocked_reason: null,
  };

  it("renders Company proof vs Employee screenshot + Official PDF slot side-by-side and disables resolved_redisbursed until Official PDF exists", () => {
    const wrapper = mount(PayoutDisputeReviewModal, {
      props: {
        isOpen: true,
        disputeId: 33,
        initialDispute: sampleDisputeOpen,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseModal: {
            template: '<div v-if="isOpen"><slot /></div>',
            props: ["isOpen", "maxWidthClass"],
          },
        },
      },
    });

    expect(wrapper.find('[data-testid="company-proof-panel"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="employee-proof-panel"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="official-pdf-panel"]').exists()).toBe(true);
    expect(wrapper.text()).toContain("BDO-REF-001");
    expect(wrapper.text()).toContain("Dec 5, 2026");

    const redisburseOption = wrapper.find('option[value="resolved_redisbursed"]');
    expect(redisburseOption.exists()).toBe(true);
    expect(redisburseOption.attributes("disabled")).toBeDefined();
    expect(wrapper.find('[data-testid="request-official-pdf-btn"]').exists()).toBe(true);
  });

  it("enables resolved_redisbursed when official_pdf_proof exists and submits difference_amount + proof + encrypted password", async () => {
    const store = useReimbursementStore();
    const resolveSpy = vi.spyOn(store, "resolvePayoutDispute").mockResolvedValue({
      id: 33,
      status: "resolved_redisbursed",
    });

    const disputeWithOfficialPdf = {
      ...sampleDisputeOpen,
      status: "awaiting_official_pdf",
      official_pdf_proof: {
        id: 95,
        url: "https://storage.test/official-95.pdf",
        mime_type: "application/pdf",
        visibility: "employee",
        metadata_status: "passed",
      },
    };

    const wrapper = mount(PayoutDisputeReviewModal, {
      props: {
        isOpen: true,
        disputeId: 33,
        initialDispute: disputeWithOfficialPdf,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseModal: {
            template: '<div v-if="isOpen"><slot /></div>',
            props: ["isOpen", "maxWidthClass"],
          },
        },
      },
    });

    const redisburseOption = wrapper.find('option[value="resolved_redisbursed"]');
    expect(redisburseOption.attributes("disabled")).toBeUndefined();

    await wrapper.find('[data-testid="dispute-outcome-select"]').setValue("resolved_redisbursed");
    await wrapper.find('[data-testid="dispute-difference-amount-input"]').setValue("1500.00");
    await wrapper.find('[data-testid="dispute-resolution-notes-input"]').setValue("Verified official bank PDF; re-disbursing shortfall.");

    const fileInput = wrapper.find('[data-testid="dispute-redisburse-proof-input"]');
    const file = new File(["%PDF-1.4"], "redisburse.pdf", { type: "application/pdf" });
    Object.defineProperty(fileInput.element, "files", { value: [file] });
    await fileInput.trigger("change");

    await wrapper.find('[data-testid="dispute-resolve-password-input"]').setValue("secret123");
    await nextTick();

    const resolveBtn = wrapper.find('[data-testid="submit-dispute-resolution-btn"]');
    expect(resolveBtn.attributes("disabled")).toBeUndefined();
    await resolveBtn.trigger("click");
    await nextTick();

    expect(resolveSpy).toHaveBeenCalledWith(33, {
      outcome: "resolved_redisbursed",
      resolution_notes: "Verified official bank PDF; re-disbursing shortfall.",
      difference_amount: 1500,
      file,
      password: "secret123",
    });
  });

  it("displays segregation warning and blocks resolution when segregation_blocked_reason is set", () => {
    const wrapper = mount(PayoutDisputeReviewModal, {
      props: {
        isOpen: true,
        disputeId: 33,
        initialDispute: {
          ...sampleDisputeOpen,
          can_resolve: false,
          segregation_blocked_reason:
            "Segregation of duties prevents the original disburser from resolving this dispute unless holding Finance Manager (L4+) or Super Admin authority.",
        },
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseModal: {
            template: '<div v-if="isOpen"><slot /></div>',
            props: ["isOpen", "maxWidthClass"],
          },
        },
      },
    });

    const banner = wrapper.find('[data-testid="segregation-blocked-banner"]');
    expect(banner.exists()).toBe(true);
    expect(banner.text()).toContain("Segregation of duties");
    expect(wrapper.find('[data-testid="submit-dispute-resolution-btn"]').exists()).toBe(false);
  });

  it("displays reason category badge, reported actual amount & shortfall, and pre-fills difference_amount on resolved_redisbursed", async () => {
    const wrongAmountDispute = {
      ...sampleDisputeOpen,
      reason_category: "wrong_amount",
      reason_category_label: "Wrong Amount",
      actual_amount_received: "2500.00",
      shortfall_amount: "700.00",
      reason: "Only 2500 arrived in BDO",
      official_pdf_proof: {
        id: 95,
        url: "https://storage.test/official-95.pdf",
        mime_type: "application/pdf",
        visibility: "employee",
        metadata_status: "passed",
      },
    };

    const wrapper = mount(PayoutDisputeReviewModal, {
      props: {
        isOpen: true,
        disputeId: 33,
        initialDispute: wrongAmountDispute,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseModal: {
            template: '<div v-if="isOpen"><slot /></div>',
            props: ["isOpen", "maxWidthClass"],
          },
        },
      },
    });

    const badge = wrapper.find('[data-testid="dispute-reason-category-badge"]');
    expect(badge.exists()).toBe(true);
    expect(badge.text()).toContain("Wrong Amount");
    expect(wrapper.text()).toContain("2,500.00");
    expect(wrapper.text()).toContain("700.00");

    await wrapper
      .find('[data-testid="dispute-outcome-select"]')
      .setValue("resolved_redisbursed");
    await nextTick();

    const diffInput = wrapper.find('[data-testid="dispute-difference-amount-input"]');
    expect(diffInput.element.value).toBe("700.00");
  });
});
