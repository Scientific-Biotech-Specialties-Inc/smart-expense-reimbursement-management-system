<script setup>
import { ref, computed, watch, nextTick, onBeforeUnmount, onMounted } from "vue";
import { getActivePinia } from "pinia";
import * as vueRouter from "vue-router";
import { usePolicyStore } from "@/stores/policy";
import { useReceiptStore } from "@/stores/receipts";
import { useReimbursementStore } from "@/stores/reimbursement";
import { useAuthStore } from "@/stores/auth";
import { usePenaltyHoldGuard } from "@/composables/usePenaltyHoldGuard";
import { usePenaltyStore } from "@/stores/penalty";
import PenaltyDeductionSummaryCard from "@/components/reimbursements/PenaltyDeductionSummaryCard.vue";
import { useToast } from "@/composables/useToast";
import { createDefaultTemplateData, validateTemplateData } from "@/utils/sbsiReportTemplateUtils";
import { Save, Send, Ticket } from "lucide-vue-next";

// Components
import BaseButton from "@/components/base/BaseButton.vue";
import PayoutMethodSelector from "@/components/base/PayoutMethodSelector.vue";
import ReceiptsManagementHeader from "@/components/reimbursements/ReceiptsManagementHeader.vue";
import ScannedReceiptsList from "@/components/reimbursements/ScannedReceiptsList.vue";
import MetaAndAttachments from "@/components/reimbursements/MetaAndAttachments.vue";
import ReimbursementSummaryPanel from "@/components/reimbursements/ReimbursementSummaryPanel.vue";
import ReimbursementFormHeader from "@/components/reimbursements/ReimbursementFormHeader.vue";
import ReceiptQualityRejectionModal from "@/components/reimbursements/ReceiptQualityRejectionModal.vue";
import SegmentedReceiptUpload from "@/components/reimbursements/SegmentedReceiptUpload.vue";
import ConfirmModal from "@/components/base/ConfirmModal.vue";

// Composables
import { useReceiptUploads } from "@/composables/reimbursements/useReceiptUploads";
import { useReimbursementSubmit } from "@/composables/reimbursements/useReimbursementSubmit";
import { useUnsavedChanges } from "@/composables/useUnsavedChanges";
import {
  useCurrencyRates,
  useReceiptCurrencyWatcher,
  extractReceiptFxSnapshot,
} from "@/composables/useCurrencyRates";
import {
  useRevisionGuard,
  isManualReportTemplate,
  isRevisionStatus,
  serializeFileAttachment,
  serializeReceiptList,
  serializeTemplateData,
} from "@/composables/useRevisionGuard";
import { isOcrOfflineFailure } from "@/utils/ocrErrors";

import {
  tinFor,
  cleanName,
  normalizeVatClassification,
  receiptFinancials,
  getItems,
  formatDateForInput,
} from "@/utils/receiptUtils";
import { truncateDecimal } from "@/utils/formatters";
import { getFileUrl } from "@/utils/fileUtils";

const props = defineProps({
  forwardedReceipts: {
    type: Array,
    default: () => [],
  },
  id: {
    type: [String, Number],
    default: null,
  },
});
const emit = defineEmits(["submitted", "close"]);

const policyStore = usePolicyStore();
const receiptsStore = useReceiptStore();
const reimbursementStore = useReimbursementStore();
const activePinia = getActivePinia();
let auth = null;
try {
  auth = activePinia ? useAuthStore(activePinia) : useAuthStore();
} catch {
  auth = null;
}
const { isPenalized: isPenaltyHoldActive, refreshPenaltyHold } = usePenaltyHoldGuard();
const penaltyStore = getActivePinia() ? usePenaltyStore() : null;
const { addToast } = useToast();
const router = typeof vueRouter.useRouter === "function" ? vueRouter.useRouter() : null;

// State
const reportFile = ref(null);
const reportTemplateData = ref(
  props.id ? null : createDefaultTemplateData("reimbursement", { user: auth?.user }),
);
const isManualMode = ref(false);
const userComment = ref("");
const contractId = ref(null);
const clientName = ref("");
const linkedTicketId = ref(null);
const linkedTicketNumber = ref("");
const payoutMethod = ref("");
const payoutMethodOther = ref("");
const payoutProvider = ref("");
const payoutAccountNumber = ref("");
const existingAccountLast4 = ref("");
const useProfileDefault = ref(false);
const selectedPayoutAccountId = ref(null);
const selectedPayoutChannelType = ref(null);
const hydratedPayoutSnapshot = ref(null);
const isPayoutValid = ref(false);
const attemptedSubmit = ref(false);
const legacyCashPayoutWarning = ref(false);
const fetching = ref(false);
const existingStatus = ref("");
const adminNotes = ref("");
const revisionCount = ref(0);
const isReviseMode = computed(() => isRevisionStatus(existingStatus.value));
const storedForwardedReceipts = ref([]);
const liquidationContext = ref(null);
const forwardedSource = ref("My Expense");
const FORWARDED_RECEIPTS_KEY = "serms_forwarded_reimbursement_receipts";
const LEGACY_LIQUIDATION_RECEIPTS_KEY = "serms_forwarded_liquidation_receipts";
const LIQUIDATION_CONTEXT_KEY = "serms_forwarded_liquidation_context";
const summaryCurrency = ref("PHP");
const { fetchRates, sumReceiptsPhpAmount } = useCurrencyRates();

// Form uploads and file management
const {
  localReceipts,
  receiptDrag,
  receiptInput,
  handleReceiptDrop,
  handleReceiptSelect,
  addReceiptFiles,
  removeReceipt,
  clearDraftReceipts,
  abortSessionReceipts,
  qualityRejection,
  clearQualityRejection,
  showSegmentedUpload,
  submitSegments,
} = useReceiptUploads();

const uploadMode = ref('single');

// Never open the quality modal for OCR-offline failures (e.g. OCR could not
// be started). Toast is enough — user stays on the reimbursement page.
const showQualityModal = computed(
  () =>
    !!qualityRejection.value &&
    !isOcrOfflineFailure({
      rejectionCode: qualityRejection.value?.rejectionCode,
      rejectionReason: qualityRejection.value?.rejectionReason,
    }),
);

function handleRetake() {
  if (qualityRejection.value?.receiptId) {
    removeReceipt({ id: qualityRejection.value.receiptId });
  }
  clearQualityRejection();
  setTimeout(() => {
    if (receiptInput.value) receiptInput.value.value = "";
    receiptInput.value?.click();
  }, 100);
}

function handleCloseQualityRejection() {
  clearQualityRejection();
  if (!isEditMode.value && receipts.value.length === 0) {
    router?.push("/reimbursements");
  }
}

function triggerUpload(mode = 'single') {
  uploadMode.value = mode;
  if (receiptInput.value) receiptInput.value.value = "";
  receiptInput.value?.click();
}

function onReceiptInputCancel() {
  uploadMode.value = "single";
  // User dismissed the native file chooser without picking a file (e.g. after
  // DuplicateReceiptModal "Upload New One"). Reset so the same file can be
  // re-picked next time. When no receipts remain in create mode, return to the
  // Reimbursements list instead of stranding the user on an empty
  // /reimbursements/new page.
  if (receiptInput.value) receiptInput.value.value = "";
  if (!isEditMode.value && receipts.value.length === 0) {
    router?.push("/reimbursements");
  }
}

function onReceiptSelect(e) {
  if (uploadMode.value === "multi") {
    const files = Array.from(e.target.files || []);
    if (files.length >= 2) {
      submitSegments(files.slice(0, 6));
    } else if (files.length === 1) {
      addReceiptFiles(files);
    }
    uploadMode.value = "single";
    if (e.target) e.target.value = "";
  } else {
    handleReceiptSelect(e);
  }
}

const receipts = computed(() => [
  ...props.forwardedReceipts,
  ...localReceipts.value,
]);

useReceiptCurrencyWatcher(receipts);

// Financials (reimbursement totals are always consolidated in PHP)
const grossAmount = computed(() => sumReceiptsPhpAmount(receipts.value));
const cashAdvanceDeduction = computed(() =>
  Math.max(0, Number(liquidationContext.value?.cashAdvanceAmount || 0)),
);
const totalAmount = computed(() =>
  Math.max(
    0,
    Math.round((grossAmount.value - cashAdvanceDeduction.value) * 100) / 100,
  ),
);

const penaltyDeductionPreview = computed(() => {
  const unpaidTotal = Math.max(
    0,
    Number(penaltyStore?.overdueMonetaryPenalties?.unpaid_total ?? penaltyStore?.overdueMonetaryPenalties?.total_amount ?? 0),
  );
  if (unpaidTotal <= 0) return null;

  const gross = Math.max(0, Number(totalAmount.value) || 0);
  const advances = Array.isArray(penaltyStore?.overdueMonetaryPenalties?.unpaid_advances)
    ? penaltyStore.overdueMonetaryPenalties.unpaid_advances
    : [];

  let remaining = gross;
  let deducted = 0;
  const allocations = [];

  for (const adv of advances) {
    if (remaining <= 0) break;
    const unpaid = Math.max(0, Number(adv.unpaid_penalty) || 0);
    const allocated = Math.round(Math.min(remaining, unpaid) * 100) / 100;
    if (allocated <= 0) continue;
    deducted = Math.round((deducted + allocated) * 100) / 100;
    remaining = Math.round(Math.max(0, remaining - allocated) * 100) / 100;
    allocations.push({
      cash_advance_id: adv.cash_advance_id,
      reference_no: adv.reference_no,
      purpose: adv.purpose,
      allocated_amount: allocated,
    });
  }

  if (advances.length === 0) {
    deducted = Math.round(Math.min(gross, unpaidTotal) * 100) / 100;
  }

  const net = Math.round(Math.max(0, gross - deducted) * 100) / 100;
  const remainingAfter = Math.round(Math.max(0, unpaidTotal - deducted) * 100) / 100;

  return {
    gross,
    unpaidTotal,
    deducted,
    net,
    remainingAfter,
    allocations,
  };
});
const totalVat = computed(() =>
  receipts.value.reduce((sum, r) => sum + (Number(r.tax) || 0), 0),
);

const effectiveManualMode = computed(
  () =>
    isManualMode.value ||
    isManualReportTemplate(reportTemplateData.value) ||
    (Boolean(reportFile.value) && !reportTemplateData.value),
);

const hasValidReport = computed(() => {
  if (effectiveManualMode.value) {
    return Boolean(reportFile.value);
  }
  if (reportTemplateData.value) {
    return validateTemplateData(reportTemplateData.value).valid || Boolean(reportFile.value);
  }
  return Boolean(reportFile.value);
});

const canProceed = computed(
  () =>
    receipts.value.length >= 1 &&
    hasValidReport.value &&
    isPayoutValid.value &&
    receipts.value.every(
      (r) =>
        !r.isUploading &&
        !r.isProcessing &&
        !r.isRejected &&
        !String(r.id || "").startsWith("temp-") &&
        r.date &&
        (isEditMode.value || r.categoryId) &&
        (isEditMode.value || r.eventType),
    ),
);

const {
  isRevisionUnchanged,
  captureBaseline: captureRevisionBaseline,
} = useRevisionGuard({
  isRevise: isReviseMode,
  getSnapshot: () => ({
    receipts: serializeReceiptList(receipts.value),
    reportFile: serializeFileAttachment(reportFile.value),
    reportTemplateData: serializeTemplateData(reportTemplateData.value),
    userComment: userComment.value,
    isManualMode: effectiveManualMode.value,
    contractId: contractId.value,
    clientName: clientName.value,
    payoutMethod: payoutMethod.value,
    payoutMethodOther: payoutMethodOther.value,
    payoutProvider: payoutProvider.value,
    payoutAccountNumber: payoutAccountNumber.value,
    useProfileDefault: useProfileDefault.value,
    payoutAccountId: selectedPayoutAccountId.value ?? null,
    payoutChannelType: selectedPayoutChannelType.value ?? null,
  }),
});

const isDirty = computed(() => {
  const hasTemplatePurpose = Boolean(reportTemplateData.value?.purpose?.trim());
  return receipts.value.length > 0 || reportFile.value !== null || userComment.value !== "" || hasTemplatePurpose;
});

const isSubmitted = ref(false);

const {
  showConfirmModal,
  handleConfirmLeave,
  handleCancelLeave,
  dismissWithConfirm
} = useUnsavedChanges(isDirty, isSubmitted);

function onConfirmLeave() {
  if (!isEditMode.value) {
    abortSessionReceipts();
  }
  handleConfirmLeave();
}

const isEditMode = computed(() => !!props.id);
const forwardedReceiptCount = computed(
  () => props.forwardedReceipts.length || storedForwardedReceipts.value.length,
);
const isForwardedMode = computed(() => forwardedReceiptCount.value > 0);
const isEmbeddedForwardedMode = computed(() => props.forwardedReceipts.length > 0);

// Form submission
const { submitting, submitReimbursement, updateReimbursement } = useReimbursementSubmit(
  emit,
  router,
);

const showSubmitConfirmModal = ref(false);

function promptSubmit() {
  if (submitting.value || isRevisionUnchanged.value) return;
  attemptedSubmit.value = true;
  if (!canProceed.value) {
    const missing = [];
    if (!receipts.value.length) missing.push("Receipts");
    if (
      receipts.value.some(
        (r) => !r.date || (!isEditMode.value && !r.categoryId) || (!isEditMode.value && !r.eventType),
      )
    ) {
      missing.push("Receipt Details");
    }
    if (!hasValidReport.value) missing.push("Report Document");
    if (!isPayoutValid.value) missing.push("Payout Details");
    addToast({
      message: missing.length
        ? `Please fill in the required fields: ${missing.join(", ")}.`
        : "Please complete all required fields before submitting.",
      type: "error",
    });
    return;
  }
  showSubmitConfirmModal.value = true;
}

function handleConfirmSubmit() {
  if (!canProceed.value || submitting.value || isRevisionUnchanged.value) {
    showSubmitConfirmModal.value = false;
    return;
  }
  showSubmitConfirmModal.value = false;
  handleSubmit();
}

function handleCancelSubmit() {
  showSubmitConfirmModal.value = false;
}

async function handleSubmit() {
  isSubmitted.value = true;
  try {
    let success = false;
    if (isEditMode.value) {
      success = await updateReimbursement(props.id, {
        receipts: receipts.value,
        reportFile: reportFile.value,
        reportTemplateData: reportTemplateData.value,
        totalAmount: totalAmount.value,
        userComment: userComment.value,
        contractId: contractId.value,
        clientName: clientName.value,
        payoutAccountId: selectedPayoutAccountId.value,
        payoutChannelType: selectedPayoutChannelType.value,
        payoutMethod: payoutMethod.value,
        payoutMethodOther: payoutMethodOther.value,
        payoutProvider: payoutProvider.value,
        payoutAccountNumber: payoutAccountNumber.value,
        useProfileDefault: useProfileDefault.value,
      });
    } else {
      success = await submitReimbursement({
        receipts: receipts.value,
        reportFile: reportFile.value,
        reportTemplateData: reportTemplateData.value,
        totalAmount: totalAmount.value,
        userComment: userComment.value,
        contractId: contractId.value,
        clientName: clientName.value,
        liquidationId: liquidationContext.value?.liquidationId ?? null,
        payoutAccountId: selectedPayoutAccountId.value,
        payoutChannelType: selectedPayoutChannelType.value,
        payoutMethod: payoutMethod.value,
        payoutMethodOther: payoutMethodOther.value,
        payoutProvider: payoutProvider.value,
        payoutAccountNumber: payoutAccountNumber.value,
        useProfileDefault: useProfileDefault.value,
      });
    }
    if (!success) {
      isSubmitted.value = false;
    } else {
      clearDraftReceipts();
    }
  } catch (error) {
    isSubmitted.value = false;
    throw error;
  }
}

// Lifecycle
const handleOpenReceiptUpload = () => {
  if (receiptInput.value) receiptInput.value.value = "";
  receiptInput.value?.click();
};

onMounted(async () => {
  if (!isEditMode.value) {
    await refreshPenaltyHold();
    if (isPenaltyHoldActive.value) {
      addToast({
        message: "Submissions are paused due to active unsigned payout strikes. Sign overdue payouts in Penalties first.",
        type: "error",
      });
      if (!isEmbeddedForwardedMode.value && router?.replace) {
        router.replace("/reimbursements");
        return;
      }
      emit("close");
      return;
    }
  }
  policyStore.fetchAll();
  receiptsStore.fetchCategories();
  fetchRates();
  
  window.addEventListener('open-receipt-upload', handleOpenReceiptUpload);

  // Pick up files passed from the Reimbursements page via global
  const pendingUpload = window.__serms_pending_upload;
  const pendingFiles = window.__serms_pending_files;
  delete window.__serms_pending_upload;
  delete window.__serms_pending_files;

  if (!props.id && !props.forwardedReceipts.length) {
    if (pendingUpload?.mode === "multi" && pendingUpload.files?.length >= 2) {
      nextTick(() => {
        submitSegments(pendingUpload.files);
      });
    } else if (pendingUpload?.files?.length) {
      nextTick(() => {
        addReceiptFiles(pendingUpload.files);
      });
    } else if (pendingFiles?.length) {
      nextTick(() => {
        addReceiptFiles(pendingFiles);
      });
    }
  }

  if (isEditMode.value) {
    fetching.value = true;
    let hydrated = false;
    try {
      const data = await reimbursementStore.fetchOne(props.id);
      if (
        data.report_template_data &&
        !isManualReportTemplate(data.report_template_data)
      ) {
        reportTemplateData.value = {
          ...data.report_template_data,
          mode: data.report_template_data.mode || "template",
        };
        reportFile.value = null;
        isManualMode.value = false;
      } else {
        reportFile.value = data.report_file_path || null;
        reportTemplateData.value = null;
        isManualMode.value = Boolean(
          data.report_file_path || isManualReportTemplate(data.report_template_data),
        );
      }
      userComment.value = data.user_comment || "";
      contractId.value = data.contract_id ?? null;
      clientName.value = data.client_name || "";
      linkedTicketId.value = data.ticket_id ?? null;
      linkedTicketNumber.value = data.ticket_number || "";
      if (data.liquidation?.id && data.liquidation?.cash_advance) {
        liquidationContext.value = {
          liquidationId: data.liquidation.id,
          cashAdvanceId: data.liquidation.cash_advance.id,
          cashAdvanceReferenceNo:
            data.liquidation.cash_advance.reference_no ||
            `CA-${data.liquidation.cash_advance.id}`,
          cashAdvanceAmount: Number(data.liquidation.cash_advance.amount || 0),
        };
      } else {
        liquidationContext.value = null;
      }
      const isLegacyCash =
        String(data.payout_channel_type || "").toLowerCase() === "cash" ||
        String(data.payout_method || "").toLowerCase() === "cash";
      if (isLegacyCash) {
        legacyCashPayoutWarning.value = true;
        useProfileDefault.value = false;
        payoutMethod.value = "";
        payoutMethodOther.value = "";
        payoutProvider.value = "";
        payoutAccountNumber.value = "";
        existingAccountLast4.value = "";
        selectedPayoutAccountId.value = null;
        selectedPayoutChannelType.value = null;
        hydratedPayoutSnapshot.value = null;
      } else {
        legacyCashPayoutWarning.value = false;
        useProfileDefault.value = Boolean(data.use_profile_default);
        selectedPayoutAccountId.value = data.payout_account_id ?? null;
        selectedPayoutChannelType.value = data.payout_channel_type ?? null;
        payoutMethod.value =
          data.payout_method ||
          (data.payout_channel_type === "ewallet"
            ? "E-wallet"
            : data.payout_channel_type === "bank"
              ? "Bank Transfer"
              : "");
        payoutMethodOther.value = data.payout_method_other || "";
        payoutProvider.value = data.payout_account_id ? "" : (data.payout_provider || "");
        payoutAccountNumber.value = "";
        existingAccountLast4.value = data.payout_account_id ? "" : (data.payout_account_last4 || "");
        hydratedPayoutSnapshot.value = data.payout_account_id
          ? {
              id: Number(data.payout_account_id),
              channel_type: data.payout_channel_type || "bank",
              provider_name: data.payout_provider || "Saved Account",
              account_name: data.payout_account_name || "",
              account_last4: data.payout_account_last4 || "",
              masked_account_number: data.payout_account_last4
                ? `****${data.payout_account_last4}`
                : "",
            }
          : null;
      }
      existingStatus.value = data.status || "";
      adminNotes.value = data.admin_notes || data.rejection_comment || "";
      revisionCount.value = data.revision_count || 1;
      
      if (data.receipts && Array.isArray(data.receipts)) {
        localReceipts.value = data.receipts.map((r) => {
          const amount = Number(r.total_amount) || 0;
          const vatClassification = normalizeVatClassification(
            r.vat_classification,
          );
          const items = (r.items || []).map((item) => ({
            name: item.name,
            qty: item.quantity,
            price: Number(item.price),
          }));
          const amounts = receiptFinancials(
            { amount, items },
            vatClassification,
          );

          let resolvedSubtotal = "";
          if (r.subtotal != null && r.subtotal !== "") {
            resolvedSubtotal = Number(r.subtotal).toFixed(2);
          } else if (amount > 0) {
            resolvedSubtotal = amounts.subtotal.toFixed(2);
          }

          const resolvedTax =
            r.vat_amount != null && r.vat_amount !== ""
              ? Number(r.vat_amount).toFixed(2)
              : (vatClassification === "non-vat" ? "0.00" : amounts.vat.toFixed(2));

          const rawFiles = Array.isArray(r.file_url)
            ? r.file_url
            : Array.isArray(r.file_path)
              ? r.file_path
              : null;
          const multiImages =
            rawFiles && rawFiles.length > 1
              ? rawFiles.map((f, i) => ({
                  id: `seg-${r.id}-${i}`,
                  url: getFileUrl(f),
                  name: `Segment ${i + 1}`,
                }))
              : null;

          return {
            id: r.id,
            fileName: r.vendor_name || `Receipt-${r.id}`,
            fileType: r.file_type,
            merchantName: r.vendor_name,
            date: formatDateForInput(r.transaction_date),
            amount: amounts.gross > 0 ? Number(truncateDecimal(amounts.gross, 2)) : "",
            subtotal: resolvedSubtotal,
            tax: resolvedTax,
            vatClassification: amounts.vatClassification,
            currency: r.currency || "",
            ...extractReceiptFxSnapshot(r, r.currency || ""),
            tin: r.tin,
            invoiceNumber: r.invoice_number,
            notes: r.notes || "",
            location: r.location || "",
            category: r.category?.name || data.expense_category?.name || "",
            categoryId: r.expense_category_id || data.expense_category_id || null,
            eventType: r.event_type || data.event_type || "",
            thumbnail: getFileUrl(r.file_url || r.file_path) || null,
            images: multiImages,
            isMultiReceipt: Boolean(multiImages),
            items,
            isUploading: false,
          };
        });
      }
      hydrated = true;
    } catch (error) {
      addToast({
        message: "Failed to load reimbursement details.",
        type: "error",
      });
      router.push("/reimbursements");
    } finally {
      fetching.value = false;
    }
    if (hydrated) {
      await nextTick();
      await nextTick();
      captureRevisionBaseline();
    }
  }

  const forwarded =
    sessionStorage.getItem(FORWARDED_RECEIPTS_KEY) ||
    sessionStorage.getItem(LEGACY_LIQUIDATION_RECEIPTS_KEY);
  const rawLiquidationContext = sessionStorage.getItem(LIQUIDATION_CONTEXT_KEY);

  if (!isEditMode.value && forwarded) {
    try {
      const parsed = JSON.parse(forwarded);
      const filtered = Array.isArray(parsed)
        ? parsed.filter((r) => r?.source !== "liquidation-deduction")
        : [];
      if (rawLiquidationContext) {
        try {
          liquidationContext.value = JSON.parse(rawLiquidationContext);
        } catch {
          liquidationContext.value = null;
        }
      }
      storedForwardedReceipts.value = filtered;
      forwardedSource.value = sessionStorage.getItem(FORWARDED_RECEIPTS_KEY)
        ? "My Expense"
        : "Liquidation";
      localReceipts.value = filtered.map((r) => ({
        ...r,
        ...extractReceiptFxSnapshot(r, r.currency || ""),
        ...(() => {
          const amounts = receiptFinancials(r, r.vatClassification);
          let sub = "";
          if (r.subtotal != null && r.subtotal !== "") {
            sub = Number(r.subtotal).toFixed(2);
          } else if (amounts.gross > 0) {
            sub = amounts.subtotal.toFixed(2);
          }

          return {
            amount: amounts.gross > 0 ? Number(truncateDecimal(amounts.gross, 2)) : "",
            subtotal: sub,
            tax: r.tax != null && r.tax !== "" ? Number(r.tax).toFixed(2) : (amounts.vatClassification === "non-vat" ? "0.00" : amounts.vat.toFixed(2)),
            vatClassification: amounts.vatClassification,
          };
        })(),
        invoiceNumber: r.invoiceNumber || r.id,
        tin: r.tin || tinFor(r),
        merchantName: r.merchantName || cleanName(r.fileName),
        location: r.location || "",
        items:
          Array.isArray(r.items) && r.items.length > 0
            ? r.items
            : /transport/i.test(r.category || "")
              ? []
              : getItems(r.category || "Expense").map((name) => ({
                  name,
                  qty: 1,
                  price: 0,
                })),
      }));
    } catch {
      localReceipts.value = [];
    } finally {
      sessionStorage.removeItem(FORWARDED_RECEIPTS_KEY);
      sessionStorage.removeItem(LEGACY_LIQUIDATION_RECEIPTS_KEY);
      sessionStorage.removeItem(LIQUIDATION_CONTEXT_KEY);
    }
  }
});

onBeforeUnmount(() => {
  localReceipts.value.forEach((receipt) => {
    if (receipt.thumbnail?.startsWith("blob:")) {
      URL.revokeObjectURL(receipt.thumbnail);
    }
  });
  
  if (!isEditMode.value) {
    clearDraftReceipts();
  }

  window.removeEventListener('open-receipt-upload', handleOpenReceiptUpload);
});

//  Dismiss ─
function dismiss() {
  dismissWithConfirm(
    () => {
      emit("close");
      // If opened standalone (via route), go back
      router.back();
    },
    { navigates: true },
  );
}
</script>

<template>
  <div class="max-w-5xl mx-auto flex flex-col gap-6 pb-12 animate-fade-up">
    <input
      ref="receiptInput"
      type="file"
      class="hidden"
      accept=".jpg,.jpeg,.png,.pdf"
      multiple
      @change="onReceiptSelect"
      @cancel="onReceiptInputCancel"
    />

    <!--  Page Header (standalone route mode only)  -->
    <ReimbursementFormHeader
      v-if="!isEmbeddedForwardedMode"
      :is-edit="isEditMode"
      :is-revise="isReviseMode"
      @dismiss="dismiss"
    />

    <!--  Loading State  -->
    <div
      v-if="fetching"
      class="border border-slate-200 bg-white rounded-xl flex min-h-[400px] flex-col items-center justify-center gap-4 p-16 text-center"
    >
      <p class="text-xs font-bold uppercase tracking-[0.2em] text-slate-400">
        Loading request details...
      </p>
    </div>

    <template v-else>
      <!-- Revision Feedback Banner (when revising per admin request) -->
      <div
        v-if="isReviseMode && adminNotes"
        class="p-4 rounded-xl border border-orange-200 bg-orange-50 text-orange-800 flex flex-col gap-1 shadow-sm"
      >
        <p class="text-[11px] text-orange-600 uppercase tracking-wide font-bold">
          Needs Revision — Attempt {{ revisionCount || 1 }}/3 <span v-if="(revisionCount || 1) >= 3" class="text-red-600">(final attempt)</span>
        </p>
        <p class="text-sm text-orange-900 font-medium">
          Admin Feedback: "{{ adminNotes }}"
        </p>
        <p class="text-xs text-orange-700/80 mt-1">
          Please make the requested adjustments below and update your reimbursement to resubmit.
        </p>
      </div>

      <!--  Success State  -->
      <!--  Alert Banner (forwarded mode)  -->
      <div
        v-if="isForwardedMode"
        class="flex items-center gap-3 px-4 py-3 bg-accent-50 border border-accent/15 rounded-xl"
      >
        <Send class="w-4 h-4 text-accent flex-shrink-0" />
        <p class="text-sm font-semibold text-accent">
          {{ forwardedReceiptCount }} receipt{{
            forwardedReceiptCount !== 1 ? "s" : ""
          }}
          forwarded from {{ forwardedSource }} and pre-filled below.
        </p>
      </div>

      <section
        v-if="isEditMode && (linkedTicketId || linkedTicketNumber)"
        class="card p-4 flex items-center gap-3 border border-indigo-200 bg-indigo-50/40"
      >
        <div class="p-2 rounded-lg bg-indigo-100 text-indigo-700 shrink-0">
          <Ticket class="w-4 h-4" aria-hidden="true" />
        </div>
        <div class="min-w-0">
          <p class="text-sm font-bold text-slate-800">
            Linked Support Ticket (TS): {{ linkedTicketNumber || `#${linkedTicketId}` }}
            <span class="ml-1.5 inline-flex items-center rounded-full border border-slate-200 bg-white px-2 py-0.5 text-[10px] font-semibold text-slate-600">
              Read-Only
            </span>
          </p>
          <p class="text-xs text-slate-500 mt-0.5">
            Submitted via Ticketing System backend. Ticket linkage cannot be modified in SERMS.
          </p>
        </div>
      </section>

      <template v-if="receipts.length > 0 || isEditMode">
        <!--  CARD 1: Upload Receipt Management  -->
        <ReceiptsManagementHeader
          v-if="!isForwardedMode"
          :receipt-count="receipts.length"
          @add-receipts="triggerUpload('single')"
          @open-segmented-upload="triggerUpload('multi')"
        />

        <!-- Segmented Upload Panel -->
        <SegmentedReceiptUpload
          v-if="showSegmentedUpload"
          @submit-segments="
            (files) => {
              submitSegments(files);
              showSegmentedUpload = false;
            }
          "
          @cancel="showSegmentedUpload = false"
        />

        <!--  CARD 2: One Scanned Receipt Block Per Receipt  -->
        <ScannedReceiptsList
          :receipts="receipts"
          :categories="receiptsStore.categories"
          :allow-remove="!isForwardedMode"
          :show-errors="attemptedSubmit"
          @remove-receipt="removeReceipt"
        />

        <!--  CARD 3: Meta & Attachments  -->
        <MetaAndAttachments
          v-model:report-file="reportFile"
          v-model:report-template-data="reportTemplateData"
          v-model:user-comment="userComment"
          v-model:contract-id="contractId"
          v-model:client-name="clientName"
          :receipts="receipts"
          :total-amount="totalAmount"
          :show-errors="attemptedSubmit"
          :record-id="props.id"
          @update:is-manual-mode="isManualMode = $event"
        />

        <!--  CARD 4: Preferred Payout Method  -->
        <PayoutMethodSelector
          v-model:payout-method="payoutMethod"
          v-model:payout-method-other="payoutMethodOther"
          v-model:use-profile-default="useProfileDefault"
          v-model:payout-account-id="selectedPayoutAccountId"
          v-model:payout-channel-type="selectedPayoutChannelType"
          v-model:payout-provider="payoutProvider"
          v-model:payout-account-number="payoutAccountNumber"
          :existing-account-last4="existingAccountLast4"
          :hydrated-snapshot="hydratedPayoutSnapshot"
          :is-edit-mode="isEditMode"
          :disabled="submitting"
          :legacy-cash-warning="legacyCashPayoutWarning"
          :show-errors="attemptedSubmit"
          variant="card"
          id-prefix="reimbursement"
          @validity-change="isPayoutValid = $event"
        />

        <ReimbursementSummaryPanel
          :receipt-count="receipts.length"
          :report-file="reportFile"
          :total-amount="totalAmount"
          :gross-amount="grossAmount"
          :cash-advance-deduction="cashAdvanceDeduction"
          :cash-advance-reference-no="liquidationContext?.cashAdvanceReferenceNo || ''"
          :currency="summaryCurrency"
        />

        <PenaltyDeductionSummaryCard
          v-if="penaltyDeductionPreview"
          :gross-amount="penaltyDeductionPreview.gross"
          :deduction-amount="penaltyDeductionPreview.deducted"
          :net-payout-amount="penaltyDeductionPreview.net"
          :unpaid-penalty-total="penaltyDeductionPreview.unpaidTotal"
          :remaining-penalty-after="penaltyDeductionPreview.remainingAfter"
          :allocations="penaltyDeductionPreview.allocations"
          :currency="summaryCurrency"
          :is-locked="false"
        />

        <!--  Footer Actions  -->
        <div class="flex justify-end gap-4 pb-4">
          <button
            class="btn btn-primary btn-cta min-h-[42px] w-full sm:w-fit disabled:cursor-not-allowed disabled:opacity-60"
            :disabled="submitting || isRevisionUnchanged"
            @click="promptSubmit"
          >
            <span
              v-if="submitting"
              class="h-3.5 w-3.5 rounded-full border-2 border-current border-t-transparent animate-spin"
              aria-hidden="true"
            />
            <Save v-else class="w-4 h-4" />
            {{ submitting ? (isEditMode ? (isReviseMode ? "Resubmitting..." : "Updating...") : "Submitting...") : (isEditMode ? (isReviseMode ? "Update & Resubmit" : "Update Reimbursement") : "Submit Reimbursement") }}
          </button>
        </div>
      </template>
    </template>

    <ConfirmModal
      :is-open="showSubmitConfirmModal"
      title="Submit Request"
      message="Are you sure do you want to submit this request?"
      confirm-text="Done"
      cancel-text="Cancel"
      :danger="false"
      :loading="submitting"
      @confirm="handleConfirmSubmit"
      @close="handleCancelSubmit"
    />

    <ConfirmModal
      :is-open="showConfirmModal"
      title="Unsaved Changes"
      message="You have unsaved changes. Are you sure you want to leave? All progress will be lost."
      confirm-text="Leave Page"
      cancel-text="Stay"
      :danger="true"
      @confirm="onConfirmLeave"
      @close="handleCancelLeave"
    />

    <ReceiptQualityRejectionModal
      :is-open="showQualityModal"
      :rejected-file="qualityRejection?.file ?? null"
      :rejection-code="qualityRejection?.rejectionCode ?? ''"
      :rejection-reason="qualityRejection?.rejectionReason ?? ''"
      :show-segmented-option="qualityRejection?.rejectionCode === 'too_small'"
      @retake="handleRetake"
      @upload-segmented="
        showSegmentedUpload = true;
        clearQualityRejection();
      "
      @close="handleCloseQualityRejection"
    />
  </div>
</template>

<style scoped>
.fade-enter-active,
.fade-leave-active {
  transition: opacity 0.15s linear;
}
.fade-enter-from,
.fade-leave-to {
  opacity: 0;
}
</style>
