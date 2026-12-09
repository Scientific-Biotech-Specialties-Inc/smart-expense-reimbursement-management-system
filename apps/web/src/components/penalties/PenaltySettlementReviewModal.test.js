// @vitest-environment happy-dom
import { describe, it, expect, beforeEach, vi } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import PenaltySettlementReviewModal from "./PenaltySettlementReviewModal.vue";
import { usePenaltyStore } from "@/stores/penalty";

vi.mock("@/composables/useToast", () => ({
  useToast: () => ({ addToast: vi.fn() }),
}));

describe("PenaltySettlementReviewModal", () => {
  const sampleSettlement = {
    id: 12,
    settlement_reference: "PSET-2026-00012",
    transfer_note_code: "PEN-2026-00007",
    cash_advance_id: 7,
    cash_advance: { reference_no: "CA-2026-00007" },
    user: { id: 5, name: "Juan Employee", email: "juan@sbsi.com" },
    payment_provider: "GCash",
    recipient_account_number: "09171234502",
    amount_paid: 150,
    payment_date: "2026-12-09",
    reference_number: "GCASH-112233",
    proof_mime_type: "image/png",
    proof_file_hash: "abc123def456",
    metadata_status: "clean_no_exif",
    content_match_status: "flagged",
    status: "pending_verification",
    extracted_fields_json: {
      confidence: 0.71,
      low_confidence: true,
      flags: ["OCR confidence (71%) is below 80% — manual review required."],
      comparisons: [
        {
          field: "amount",
          label: "Amount Paid",
          expected: "PHP 150.00",
          extracted: "PHP 150.00",
          matched: true,
          note: "Exact match",
        },
      ],
    },
    created_at: "2026-12-09T09:00:00Z",
  };

  beforeEach(() => {
    setActivePinia(createPinia());
  });

  it("displays metadata & OCR comparison with <80% warning and supports verify with password", async () => {
    const store = usePenaltyStore();
    vi.spyOn(store, "fetchSettlementProofUrl").mockResolvedValue({
      url: "https://example.test/proof.png",
      mime_type: "image/png",
    });
    const verifySpy = vi.spyOn(store, "verifyAdminSettlement").mockResolvedValue({
      ...sampleSettlement,
      status: "verified",
    });

    const wrapper = mount(PenaltySettlementReviewModal, {
      props: {
        isOpen: true,
        settlement: sampleSettlement,
      },
      global: {
        stubs: {
          BaseModal: {
            props: ["isOpen"],
            template: '<div v-if="isOpen"><slot /></div>',
          },
        },
      },
    });

    await flushPromises();

    expect(wrapper.find('[data-testid="ocr-confidence-badge"]').text()).toContain("71%");
    expect(wrapper.find('[data-testid="low-confidence-warning"]').exists()).toBe(true);
    expect(wrapper.text()).toContain("Exact match");

    await wrapper.find('[data-testid="open-verify-settlement-btn"]').trigger("click");
    await wrapper.find('[data-testid="verify-settlement-password-input"]').setValue("secret123");
    await wrapper.find('[data-testid="confirm-verify-settlement-btn"]').trigger("click");
    await flushPromises();

    expect(verifySpy).toHaveBeenCalledWith(12, "secret123");
  });

  it("requires 10+ char reason when rejecting a settlement", async () => {
    const store = usePenaltyStore();
    vi.spyOn(store, "fetchSettlementProofUrl").mockResolvedValue({
      url: "https://example.test/proof.png",
      mime_type: "image/png",
    });
    const rejectSpy = vi.spyOn(store, "rejectAdminSettlement").mockResolvedValue({
      ...sampleSettlement,
      status: "rejected",
    });

    const wrapper = mount(PenaltySettlementReviewModal, {
      props: {
        isOpen: true,
        settlement: sampleSettlement,
      },
      global: {
        stubs: {
          BaseModal: {
            props: ["isOpen"],
            template: '<div v-if="isOpen"><slot /></div>',
          },
        },
      },
    });

    await flushPromises();

    await wrapper.find('[data-testid="open-reject-settlement-btn"]').trigger("click");
    const confirmReject = wrapper.find('[data-testid="confirm-reject-settlement-btn"]');
    expect(confirmReject.attributes("disabled")).toBeDefined();

    await wrapper.find('[data-testid="reject-settlement-reason-input"]').setValue("Reference number does not match bank logs.");
    expect(confirmReject.attributes("disabled")).toBeUndefined();

    await confirmReject.trigger("click");
    await flushPromises();

    expect(rejectSpy).toHaveBeenCalledWith(12, "Reference number does not match bank logs.");
  });
});
