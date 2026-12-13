// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import { ref } from "vue";
import { createPinia, setActivePinia } from "pinia";
import ReimbursementFormView from "@/views/ReimbursementFormView.vue";

const { submitReimbursementMock } = vi.hoisted(() => ({
  submitReimbursementMock: vi.fn().mockResolvedValue(true),
}));

vi.mock("vue-router", () => ({
  useRouter: () => ({ push: vi.fn(), back: vi.fn(), replace: vi.fn() }),
  useRoute: () => ({ query: {}, params: {} }),
  onBeforeRouteLeave: vi.fn(),
}));

vi.mock("@/stores/policy", () => ({
  usePolicyStore: () => ({ fetchAll: vi.fn() }),
}));

vi.mock("@/stores/receipts", () => ({
  useReceiptStore: () => ({ fetchCategories: vi.fn(), categories: [{ id: 1, name: "Meals" }] }),
}));

vi.mock("@/stores/reimbursement", () => ({
  useReimbursementStore: () => ({ fetchOne: vi.fn() }),
}));

vi.mock("@/stores/auth", () => ({
  useAuthStore: () => ({
    user: { id: 36, name: "Jane Doe", department: "Operations" },
  }),
}));

vi.mock("@/composables/useToast", () => ({
  useToast: () => ({ addToast: vi.fn() }),
}));

vi.mock("@/composables/useUnsavedChanges", () => ({
  useUnsavedChanges: () => ({
    showConfirmModal: ref(false),
    handleConfirmLeave: vi.fn(),
    handleCancelLeave: vi.fn(),
    dismissWithConfirm: (cb) => cb(),
  }),
}));

vi.mock("@/utils/ocrErrors", () => ({
  isOcrOfflineFailure: () => false,
}));

vi.mock("@/composables/reimbursements/useReimbursementSubmit", () => ({
  useReimbursementSubmit: () => ({
    submitting: ref(false),
    submitReimbursement: submitReimbursementMock,
    updateReimbursement: vi.fn(),
  }),
}));

vi.mock("@/composables/reimbursements/useReceiptUploads", async () => {
  const { ref: vueRef } = await import("vue");
  const localReceipts = vueRef([]);
  return {
    useReceiptUploads: () => ({
      localReceipts,
      receiptDrag: vueRef(false),
      receiptInput: vueRef(null),
      handleReceiptDrop: vi.fn(),
      handleReceiptSelect: vi.fn(),
      addReceiptFiles: vi.fn(),
      removeReceipt: vi.fn(),
      clearDraftReceipts: vi.fn(),
      abortSessionReceipts: vi.fn(),
      qualityRejection: vueRef(null),
      clearQualityRejection: vi.fn(),
      showSegmentedUpload: vueRef(false),
      submitSegments: vi.fn(),
    }),
  };
});

vi.mock("@/composables/usePenaltyHoldGuard", () => ({
  usePenaltyHoldGuard: () => ({
    isPenalized: ref(false),
    refreshPenaltyHold: vi.fn().mockResolvedValue(false),
  }),
}));

vi.mock("@/stores/penalty", () => ({
  usePenaltyStore: () => ({ overdueMonetaryPenalties: null }),
}));

vi.mock("@/composables/useCurrencyRates", () => ({
  useCurrencyRates: () => ({
    fetchRates: vi.fn(),
    sumReceiptsPhpAmount: (list) =>
      list.reduce((sum, r) => sum + Number(r.convertedPhpAmount ?? r.amount ?? 0), 0),
  }),
  useReceiptCurrencyWatcher: vi.fn(),
  extractReceiptFxSnapshot: (raw) => ({
    exchangeRate: raw.exchangeRate ?? null,
    exchangeRateCurrency: raw.currency ?? null,
    convertedPhpAmount: raw.convertedPhpAmount ?? null,
    exchangeRateDate: null,
    exchangeRateSource: null,
  }),
}));

describe("ReimbursementFormView liquidation forwarding", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    sessionStorage.clear();
  });

  it("renders only one receipt and deducts the cash advance in summary even if a legacy deduction row is present", async () => {
    sessionStorage.setItem(
      "serms_forwarded_liquidation_receipts",
      JSON.stringify([
        {
          id: 147,
          fileName: "Albertsons",
          merchantName: "Albertsons",
          amount: 44.04,
          subtotal: "41.16",
          tax: "2.88",
          vatClassification: "vat",
          currency: "USD",
          exchangeRate: 64.094347,
          convertedPhpAmount: 2822.72,
          date: "2024-11-15",
          tin: "284-704-782-300",
          invoiceNumber: "2847-047823",
          eventType: "Client Meeting",
          category: "Meals",
          categoryId: 1,
          items: [{ name: "Organic Bananas", qty: 2, price: 3.18 }],
          source: "liquidation-receipt",
        },
        {
          id: "LIQ-177-deduction",
          fileName: "Cash Advance Deduction (CA-177)",
          amount: -2000,
          source: "liquidation-deduction",
        },
      ]),
    );
    sessionStorage.setItem(
      "serms_forwarded_liquidation_context",
      JSON.stringify({
        liquidationId: 77,
        cashAdvanceId: 177,
        cashAdvanceReferenceNo: "CA-2026-00177",
        cashAdvanceAmount: 2000,
      }),
    );

    const wrapper = mount(ReimbursementFormView, {
      global: {
        plugins: [createPinia()],
        stubs: {
          ReimbursementFormHeader: true,
          ReceiptsManagementHeader: true,
          SegmentedReceiptUpload: true,
          ScannedReceiptsList: {
            props: ["receipts"],
            template: "<div data-testid='receipt-count'>{{ receipts.length }}</div>",
          },
          MetaAndAttachments: true,
          PayoutMethodSelector: true,
          PenaltyDeductionSummaryCard: true,
          ConfirmModal: true,
          ReceiptQualityRejectionModal: true,
        },
      },
    });

    await flushPromises();

    expect(wrapper.get("[data-testid='receipt-count']").text()).toBe("1");
    expect(wrapper.text()).toContain("1 receipt forwarded from Liquidation");
    expect(wrapper.text()).toContain("Less Cash Advance (CA-2026-00177)");
    expect(wrapper.text()).toContain("Reimbursable Overpayment");
    expect(wrapper.text()).toContain("822.72");
  });
});
