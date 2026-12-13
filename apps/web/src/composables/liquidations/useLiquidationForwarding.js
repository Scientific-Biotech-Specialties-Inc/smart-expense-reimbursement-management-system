import { toValue } from "vue";
import { useRouter } from "vue-router";
import { canForwardLiquidationOverpayment } from "@/utils/reimbursementForwarding";

export const LIQUIDATION_FORWARDED_RECEIPTS_KEY = "serms_forwarded_liquidation_receipts";
export const LIQUIDATION_FORWARDED_CONTEXT_KEY = "serms_forwarded_liquidation_context";

function firstValue(value) {
  return Array.isArray(value) ? (value[0] ?? "") : (value ?? "");
}

function normalizeDateOnly(value) {
  if (!value) return new Date().toISOString().slice(0, 10);
  const str = String(value).trim();
  const isoMatch = str.match(/^\d{4}-\d{2}-\d{2}/);
  return isoMatch ? isoMatch[0] : str;
}

export function useLiquidationForwarding(
  selectedAdvance,
  overpaymentAmount,
  receipts,
  defaultReceiptCategoryId,
  existingLiquidation = null,
) {
  const router = useRouter();

  function forwardOverpaymentToReimbursement() {
    const liquidation = toValue(existingLiquidation);
    if (
      !selectedAdvance.value ||
      !canForwardLiquidationOverpayment(liquidation, overpaymentAmount.value)
    ) {
      return;
    }

    const advanceId = selectedAdvance.value.id;
    const forwardedReceipts = (receipts.value || []).map((receipt, index) => {
      const dbId = receipt.id ?? receipt.ocrData?.id ?? null;
      const rawCurrency =
        receipt.currency ||
        receipt.exchangeRateCurrency ||
        receipt.ocrData?.currency ||
        "PHP";
      const amount = Number(receipt.ocrData?.amount ?? receipt.amount ?? 0);
      const vatAmount = receipt.tax ?? receipt.ocrData?.vat ?? null;

      return {
        id: dbId ?? `LIQ-${advanceId}-${index + 1}`,
        dbId,
        fileName:
          receipt.fileName ||
          receipt.name ||
          receipt.file?.name ||
          `Liquidation Receipt ${index + 1}`,
        fileType:
          firstValue(receipt.fileType) ||
          receipt.file?.type ||
          "image/png",
        thumbnail: receipt.thumbnail || receipt.preview || "",
        merchantName:
          receipt.merchantName ||
          receipt.ocrData?.vendor ||
          receipt.name ||
          "",
        amount,
        subtotal: receipt.subtotal ?? null,
        tax: vatAmount,
        vatClassification: receipt.vatClassification || "vat",
        currency: rawCurrency,
        exchangeRate: receipt.exchangeRate ?? receipt.exchange_rate ?? null,
        exchangeRateCurrency:
          receipt.exchangeRateCurrency ??
          receipt.exchange_rate_currency ??
          rawCurrency,
        convertedPhpAmount:
          receipt.convertedPhpAmount ?? receipt.converted_php_amount ?? null,
        exchangeRateDate:
          receipt.exchangeRateDate ?? receipt.exchange_rate_date ?? null,
        exchangeRateSource:
          receipt.exchangeRateSource ?? receipt.exchange_rate_source ?? null,
        date: normalizeDateOnly(receipt.date || receipt.ocrData?.date),
        tin: receipt.tin || receipt.ocrData?.tin || "",
        invoiceNumber:
          receipt.invoiceNumber || receipt.ocrData?.invoiceNumber || "",
        eventType: receipt.eventType || receipt.event_type || "",
        location: receipt.location || receipt.ocrData?.location || "",
        notes: receipt.notes || "",
        category: receipt.category || "Other",
        categoryId: receipt.categoryId ?? toValue(defaultReceiptCategoryId) ?? null,
        items: Array.isArray(receipt.items)
          ? receipt.items.map((item) => ({
              name: item.name || "",
              qty: Number(item.qty ?? item.quantity ?? 1),
              price: Number(item.price ?? 0),
            }))
          : [],
        source: "liquidation-receipt",
        cashAdvanceId: advanceId,
      };
    });

    const cashAdvanceAmount = Number(selectedAdvance.value.amount || 0);
    const context = {
      liquidationId: liquidation?.id ?? null,
      cashAdvanceId: advanceId,
      cashAdvanceReferenceNo:
        selectedAdvance.value.reference_no ||
        selectedAdvance.value.referenceNumber ||
        `CA-${advanceId}`,
      cashAdvanceAmount: Number.isFinite(cashAdvanceAmount)
        ? cashAdvanceAmount
        : 0,
    };

    sessionStorage.setItem(
      LIQUIDATION_FORWARDED_RECEIPTS_KEY,
      JSON.stringify(forwardedReceipts),
    );
    sessionStorage.setItem(
      LIQUIDATION_FORWARDED_CONTEXT_KEY,
      JSON.stringify(context),
    );
    router.push("/reimbursements/new");
  }

  return {
    forwardOverpaymentToReimbursement,
  };
}
