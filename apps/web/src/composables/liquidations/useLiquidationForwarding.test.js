// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach } from "vitest";
import { ref } from "vue";
import {
  useLiquidationForwarding,
  LIQUIDATION_FORWARDED_RECEIPTS_KEY,
  LIQUIDATION_FORWARDED_CONTEXT_KEY,
} from "@/composables/liquidations/useLiquidationForwarding";

const pushMock = vi.fn();

vi.mock("vue-router", () => ({
  useRouter: () => ({
    push: pushMock,
  }),
}));

describe("useLiquidationForwarding", () => {
  beforeEach(() => {
    pushMock.mockReset();
    sessionStorage.clear();
  });

  it("forwards only the real liquidation receipts without adding a duplicate deduction receipt", () => {
    const selectedAdvance = ref({
      id: 177,
      reference_no: "CA-2026-00177",
      amount: 2000,
    });
    const existingLiquidation = ref({
      id: 77,
      status: "liquidated",
    });
    const overpaymentAmount = ref(822.72);
    const receipts = ref([
      {
        id: 147,
        name: "Albertsons",
        fileName: "Albertsons",
        fileType: ["png"],
        thumbnail: "https://example.supabase.co/storage/v1/object/public/cash_advances/receipts/seed-albertsons-receipt-19.png",
        merchantName: "Albertsons",
        date: "2024-11-15",
        amount: 44.04,
        subtotal: "41.16",
        tax: "2.88",
        vatClassification: "vat",
        currency: "USD",
        exchangeRate: 64.094347,
        exchangeRateCurrency: "USD",
        convertedPhpAmount: 2822.72,
        tin: "284-704-782-300",
        invoiceNumber: "2847-047823",
        eventType: "Client Meeting",
        location: "2847 N Main Street, Santa Ana, CA 92705",
        category: "Meals",
        categoryId: 1,
        items: [{ name: "Organic Bananas", qty: 2, price: 3.18 }],
      },
    ]);

    const { forwardOverpaymentToReimbursement } = useLiquidationForwarding(
      selectedAdvance,
      overpaymentAmount,
      receipts,
      ref(1),
      existingLiquidation,
    );

    forwardOverpaymentToReimbursement();

    const storedReceipts = JSON.parse(
      sessionStorage.getItem(LIQUIDATION_FORWARDED_RECEIPTS_KEY),
    );
    const storedContext = JSON.parse(
      sessionStorage.getItem(LIQUIDATION_FORWARDED_CONTEXT_KEY),
    );

    expect(storedReceipts).toHaveLength(1);
    expect(storedReceipts[0].id).toBe(147);
    expect(storedReceipts[0].source).toBe("liquidation-receipt");
    expect(storedReceipts[0].currency).toBe("USD");
    expect(storedReceipts[0].convertedPhpAmount).toBe(2822.72);
    expect(storedReceipts[0].invoiceNumber).toBe("2847-047823");
    expect(storedReceipts[0].items).toEqual([
      { name: "Organic Bananas", qty: 2, price: 3.18 },
    ]);

    expect(storedContext).toEqual({
      liquidationId: 77,
      cashAdvanceId: 177,
      cashAdvanceReferenceNo: "CA-2026-00177",
      cashAdvanceAmount: 2000,
    });
    expect(pushMock).toHaveBeenCalledWith("/reimbursements/new");
  });
});
