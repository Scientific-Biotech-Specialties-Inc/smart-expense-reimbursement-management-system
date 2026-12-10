// @vitest-environment happy-dom
import { describe, it, expect, beforeEach, vi } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import PenaltySettlementModal from "./PenaltySettlementModal.vue";
import { usePenaltyStore } from "@/stores/penalty";

vi.mock("@/composables/useToast", () => ({
  useToast: () => ({ addToast: vi.fn() }),
}));

describe("PenaltySettlementModal", () => {
  const channels = [
    {
      id: 1,
      channel_type: "maya",
      provider_name: "Maya",
      account_name: "Science Biotech Specialties Inc.",
      account_number: "09171234501",
      instructions: "Place transfer note in Maya remarks.",
      is_active: true,
    },
    {
      id: 2,
      channel_type: "gcash",
      provider_name: "GCash",
      account_name: "Science Biotech Specialties Inc.",
      account_number: "09171234502",
      instructions: "Place transfer note in GCash message.",
      is_active: true,
    },
    {
      id: 3,
      channel_type: "bank_transfer",
      provider_name: "BDO",
      account_name: "Science Biotech Specialties Inc.",
      account_number: "001234567890",
      instructions: "Transfer via BDO Online.",
      is_active: true,
    },
  ];

  const overdueItem = {
    cash_advance_id: 7,
    reference_no: "CA-2026-00007",
    transfer_note_code: "PEN-2026-00007",
    days_overdue: 3,
    accrued_penalty: 150,
    paid_penalty: 0,
    unpaid_penalty: 150,
    settlement_status: "unsettled",
  };

  beforeEach(() => {
    setActivePinia(createPinia());
  });

  it("auto-extracts reference number on proof upload and submits 3-step overdue settlement", async () => {
    const store = usePenaltyStore();
    const extractSpy = vi.spyOn(store, "extractPenaltyProof").mockResolvedValue({
      id: 88,
      status: "draft",
      content_match_status: "extracted",
      reference_number: "GCASH-AUTO-9988",
      extracted_fields_json: {
        reference_number: "GCASH-AUTO-9988",
        transfer_date: "2026-12-08",
      },
    });
    const submitDraftSpy = vi.spyOn(store, "submitDraftPenaltySettlement").mockResolvedValue({
      id: 88,
      status: "pending_verification",
    });

    const wrapper = mount(PenaltySettlementModal, {
      props: {
        isOpen: true,
        overdueItem,
        channels,
      },
    });

    expect(wrapper.text()).toContain("Settle Overdue Charge");
    expect(wrapper.text()).toContain("09171234501");
    expect(wrapper.text()).toContain("PEN-2026-00007");
    expect(wrapper.text()).toContain("PHP 150.00");

    // Switch to GCash -> updates SBSI account details immediately
    await wrapper.find('[data-testid="method-option-gcash"]').trigger("click");
    expect(wrapper.text()).toContain("09171234502");

    // Step 1 -> Step 2
    await wrapper.find('[data-testid="settlement-step1-next-btn"]').trigger("click");
    await flushPromises();

    expect(wrapper.find('[data-testid="settlement-amount-input"]').element.value).toBe("150.00");

    // Upload proof -> automatically triggers extractPenaltyProof and populates reference_number & date
    const fileInput = wrapper.find('[data-testid="settlement-proof-file-input"]');
    const validFile = new File(["%PDF-1.4"], "receipt.pdf", { type: "application/pdf" });
    Object.defineProperty(fileInput.element, "files", { value: [validFile], configurable: true });
    await fileInput.trigger("change");
    await flushPromises();

    expect(extractSpy).toHaveBeenCalledTimes(1);
    expect(wrapper.find('[data-testid="settlement-extracted-badge"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="settlement-reference-input"]').element.value).toBe("GCASH-AUTO-9988");
    expect(wrapper.find('[data-testid="settlement-date-input"]').element.value).toBe("2026-12-08");

    // Step 2 -> Step 3
    await wrapper.find('[data-testid="settlement-step2-next-btn"]').trigger("click");
    await flushPromises();

    expect(wrapper.text()).toContain("GCASH-AUTO-9988");
    expect(wrapper.text()).toContain("Dec 8, 2026");

    await wrapper.find('[data-testid="settlement-submit-btn"]').trigger("click");
    await flushPromises();

    expect(submitDraftSpy).toHaveBeenCalledWith(88, {
      amount_paid: 150,
      payment_date: "2026-12-08",
      reference_number: "GCASH-AUTO-9988",
    });
  });

  it("offers keep-waiting or manual entry when OCR poll window expires, and resumes polling on Keep waiting", async () => {
    vi.useFakeTimers();
    try {
      const store = usePenaltyStore();
      vi.spyOn(store, "extractPenaltyProof").mockResolvedValue({
        id: 88,
        status: "draft",
        content_match_status: "pending",
      });
      let fetchCalls = 0;
      vi.spyOn(store, "fetchPenaltySettlement").mockImplementation(async () => {
        fetchCalls += 1;
        // Stay pending through the whole first poll window, then complete.
        return fetchCalls > 30
          ? {
              id: 88,
              status: "draft",
              content_match_status: "extracted",
              reference_number: "GCASH-LATE-1234",
              extracted_fields_json: {
                reference_number: "GCASH-LATE-1234",
                transfer_date: "2026-12-08",
              },
            }
          : { id: 88, status: "draft", content_match_status: "pending" };
      });

      const wrapper = mount(PenaltySettlementModal, {
        props: { isOpen: true, overdueItem, channels },
      });

      await wrapper.find('[data-testid="settlement-step1-next-btn"]').trigger("click");
      const fileInput = wrapper.find('[data-testid="settlement-proof-file-input"]');
      const validFile = new File(["%PDF-1.4"], "receipt.pdf", { type: "application/pdf" });
      Object.defineProperty(fileInput.element, "files", { value: [validFile], configurable: true });
      await fileInput.trigger("change");
      await flushPromises();

      // Exhaust the first poll window (30 attempts x 2s) with OCR still pending.
      await vi.advanceTimersByTimeAsync(60_000);
      await flushPromises();

      expect(wrapper.text()).toContain("still taking longer than expected");
      expect(wrapper.find('[data-testid="settlement-keep-waiting-btn"]').exists()).toBe(true);
      // Manual fallback is available immediately: reference input is editable.
      expect(wrapper.find('[data-testid="settlement-reference-input"]').element.disabled).toBe(false);

      // Keep waiting resumes polling and applies the late OCR result.
      await wrapper.find('[data-testid="settlement-keep-waiting-btn"]').trigger("click");
      await flushPromises();
      expect(wrapper.find('[data-testid="settlement-extracting-status"]').exists()).toBe(true);

      await vi.advanceTimersByTimeAsync(2_000);
      await flushPromises();

      expect(wrapper.find('[data-testid="settlement-extracted-badge"]').exists()).toBe(true);
      expect(wrapper.find('[data-testid="settlement-reference-input"]').element.value).toBe("GCASH-LATE-1234");
      wrapper.unmount();
    } finally {
      vi.useRealTimers();
    }
  });
});
