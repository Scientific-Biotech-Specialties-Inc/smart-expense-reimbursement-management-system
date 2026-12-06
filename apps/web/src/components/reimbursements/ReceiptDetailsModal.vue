<script setup>
import { computed } from "vue";
import { useAuthStore } from "@/stores/auth";
import { formatDate } from "@/utils/formatters";
import {
  normalizeDiscountType,
  normalizeVatClassification,
  receiptDiscountAmount,
  receiptFinancials,
} from "@/utils/receiptUtils";
import BaseButton from "@/components/base/BaseButton.vue";
import BaseReceiptDetailModal from "@/components/base/BaseReceiptDetailModal.vue";
import CmsSuggestVendorAction from "@/components/base/CmsSuggestVendorAction.vue";
import DecisionConfirmationModal from "@/components/base/DecisionConfirmationModal.vue";
import { CheckCircle, XCircle } from "lucide-vue-next";

const props = defineProps({
  isOpen: { type: Boolean, default: false },
  receipt: { type: Object, default: null },
  reimbursementStatus: { type: String, default: "" },
  reviewerNotes: { type: String, default: "" },
  pendingDecisionAction: { type: String, default: null },
  isSubmitting: { type: Boolean, default: false },
});

const emit = defineEmits([
  "close", "update:reviewerNotes",
  "request-decision", "cancel-decision", "confirm-decision",
]);

const auth = useAuthStore();

const isProcessing = computed(() => props.receipt?.status === "processing");
const isOwnSubmission = computed(() => {
  const currentUserId = auth.user?.id;
  const ownerId = props.receipt?.reimbursement_user_id ?? props.receipt?.user_id ?? props.receipt?.userId ?? props.receipt?.user?.id;
  return currentUserId != null && ownerId != null && String(currentUserId) === String(ownerId);
});
const isParentReimbursementReviewable = computed(() => {
  const status = String(props.reimbursementStatus || "").toLowerCase();
  if (!status) return true;
  return ["pending", "submitted", "review", "processing"].includes(status);
});
const isReviewableReceipt = computed(
  () =>
    isParentReimbursementReviewable.value &&
    ["processing", "pending", "submitted"].includes(props.receipt?.status),
);
const selectedVatClassification = computed(() =>
  normalizeVatClassification(props.receipt?.vat_classification),
);
const hasVatClassification = computed(() => !!selectedVatClassification.value);
const isApproveDisabled = computed(() => isProcessing.value || props.isSubmitting || isOwnSubmission.value || !hasVatClassification.value);
const isConfirmDecisionDisabled = computed(() => isProcessing.value || props.isSubmitting || isOwnSubmission.value || (props.pendingDecisionAction === "Approve" && !hasVatClassification.value));
const isConfirmationModalOpen = computed(
  () => Boolean(props.isOpen && props.receipt && props.pendingDecisionAction),
);
const confirmationMode = computed(() =>
  props.pendingDecisionAction === "Approve" ? "approve" : "reject",
);

function handleConfirmDecision() {
  if (isConfirmDecisionDisabled.value) return;
  emit("confirm-decision", {
    vat_classification: selectedVatClassification.value,
    vat_amount: receiptVatAmount.value,
    total_amount: receiptGrossSalesAmount.value,
    discount_amount: effectiveDiscountAmount.value,
    discount_type: selectedDiscountType.value,
  });
}

const effectiveDiscountAmount = computed(() => receiptDiscountAmount(props.receipt));
const selectedDiscountType = computed(() =>
  normalizeDiscountType(props.receipt?.discount_type, effectiveDiscountAmount.value),
);

const receiptAmounts = computed(() =>
  receiptFinancials(
    {
      ...props.receipt,
      discount_amount: effectiveDiscountAmount.value,
      discount_type: selectedDiscountType.value,
    },
    selectedVatClassification.value,
  ),
);
const receiptGrossSalesAmount = computed(() => receiptAmounts.value.gross);
const receiptVatAmount = computed(() => receiptAmounts.value.vat);

const localReviewerNotes = computed({
  get: () => props.reviewerNotes,
  set: (val) => emit("update:reviewerNotes", val),
});

const categoryName = computed(() => {
  const cat = props.receipt?.expense_category ?? props.receipt?.category;
  if (typeof cat === "string") return cat || "Expense";
  if (cat && typeof cat === "object" && cat.name) return cat.name;
  return "Expense";
});

/** Normalize to shared shape */
const normalizedReceipt = computed(() => {
  if (!props.receipt) return null;
  return {
    imageUrl: props.receipt.file_url || null,
    invoiceNumber: props.receipt.invoice_number || "--",
    date: formatDate(props.receipt.transaction_date || props.receipt.transactionDate || props.receipt.date),
    vendor: props.receipt.vendor_name || "Unknown Vendor",
    category: categoryName.value,
    eventType: props.receipt?.event_type || props.receipt?.eventType || "",
    tin: props.receipt.tin || "—",
    vatClassification: selectedVatClassification.value,
    currency: props.receipt.currency || "PHP",
    items: props.receipt.items || [],
    amount: receiptGrossSalesAmount.value || Number(props.receipt.total_amount) || 0,
    vat: receiptVatAmount.value || Number(props.receipt.vat_amount) || 0,
    discountAmount: effectiveDiscountAmount.value,
    discountType: selectedDiscountType.value,
    status: props.receipt.status || "pending",
    vendorStatusTag: props.receipt.vendor_status_tag || null,
    vendorAccredited: Boolean(props.receipt.vendor_accredited),
    vendorAuditRequired: Boolean(props.receipt.vendor_audit_required),
    vendorFlagged: Boolean(props.receipt.vendor_flagged),
  };
});
</script>

<template>
  <BaseReceiptDetailModal
    :is-open="isOpen"
    :receipt="normalizedReceipt"
    @close="emit('close')"
  >
    <template #actions>
      <!-- Admin Review Actions -->
      <div v-if="auth.isAdmin && receipt && isReviewableReceipt">
        <p v-if="isOwnSubmission" class="text-xs text-danger mb-2">You cannot process your own receipt.</p>

        <!-- Decision Buttons -->
        <div class="flex items-center justify-end gap-2">
          <BaseButton
            variant="secondary"
            size="sm"
            class="border-red-200 text-red-600 hover:bg-red-50 hover:text-red-700 px-4 min-h-9"
            :disabled="isProcessing || isSubmitting || isOwnSubmission"
            @click="emit('request-decision', 'Reject')"
          >
            <XCircle class="w-3.5 h-3.5" /> Reject
          </BaseButton>
          <BaseButton
            variant="primary"
            size="sm"
            class="px-5 min-h-9 shadow-sm"
            :disabled="isApproveDisabled"
            @click="emit('request-decision', 'Approve')"
          >
            <CheckCircle class="w-3.5 h-3.5" /> Approve
          </BaseButton>
        </div>
      </div>

      <!-- Read-only admin notes -->
      <div v-else-if="receipt?.admin_notes">
        <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-1">Reviewer Notes</p>
        <p class="text-sm text-slate-700">{{ receipt.admin_notes }}</p>
      </div>

      <CmsSuggestVendorAction v-if="auth.isAdmin && receipt" :receipt="receipt" />
    </template>
  </BaseReceiptDetailModal>

  <DecisionConfirmationModal
    :is-open="isConfirmationModalOpen"
    :mode="confirmationMode"
    :require-password="false"
    z-index-class="z-[70]"
    :is-submitting="isSubmitting"
    :title="confirmationMode === 'approve' ? 'Approve Receipt' : 'Reject Receipt'"
    :description="
      confirmationMode === 'approve'
        ? 'Confirm approval of this receipt. Its status will be updated to approved.'
        : 'Provide a reason for rejecting this receipt.'
    "
    :confirm-label="
      confirmationMode === 'approve' ? 'Approve Receipt' : 'Reject Receipt'
    "
    comment-placeholder="Explain why this receipt is being rejected (min. 10 characters)..."
    v-model:comment="localReviewerNotes"
    @close="emit('cancel-decision')"
    @confirm="handleConfirmDecision"
  />
</template>
