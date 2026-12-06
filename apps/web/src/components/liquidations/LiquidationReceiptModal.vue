<script setup>
import { computed, ref, watch } from "vue";
import { formatDate } from "@/utils/formatters";
import { extractReceiptFxSnapshot } from "@/composables/useCurrencyRates";
import BaseButton from "@/components/base/BaseButton.vue";
import BaseReceiptDetailModal from "@/components/base/BaseReceiptDetailModal.vue";
import DecisionConfirmationModal from "@/components/base/DecisionConfirmationModal.vue";
import { CheckCircle, XCircle } from "lucide-vue-next";

const props = defineProps({
  isOpen: { type: Boolean, required: true },
  receipt: { type: Object, default: null },
  pendingDecision: { type: String, default: "" },
  isReviewingOwnLiquidation: { type: Boolean, default: false },
  getFileUrl: { type: Function, required: true },
});

const emit = defineEmits(["close", "request-decision", "cancel-decision", "confirm-decision"]);

const rejectionReason = ref("");

watch(
  () => [props.pendingDecision, props.receipt?.id],
  ([decision]) => {
    if (decision === "rejected") {
      rejectionReason.value = props.receipt?.notes || "";
    } else {
      rejectionReason.value = "";
    }
  },
);

const isConfirmationModalOpen = computed(
  () => Boolean(props.isOpen && props.receipt && props.pendingDecision),
);

const confirmationMode = computed(() =>
  props.pendingDecision === "accepted" ? "approve" : "reject",
);

function handleConfirmDecision() {
  if (props.pendingDecision === "rejected") {
    emit("confirm-decision", { reason: rejectionReason.value.trim() });
    return;
  }
  emit("confirm-decision", {});
}

/** Normalize to shared shape */
const normalizedReceipt = computed(() => {
  if (!props.receipt) return null;
  return {
    imageUrl: props.getFileUrl(props.receipt.filePath) || null,
    invoiceNumber: props.receipt.invoiceNumber || "--",
    date: formatDate(props.receipt.transactionDate || props.receipt.transaction_date || props.receipt.date),
    vendor: props.receipt.merchantName || "Unknown Vendor",
    category: props.receipt.category || "—",
    tin: props.receipt.tinNumber || "—",
    vatClassification: props.receipt.vatClassification ?? props.receipt.vat_classification ?? "VAT",
    currency: props.receipt.currency || "PHP",
    ...extractReceiptFxSnapshot(props.receipt, props.receipt.currency || "PHP"),
    items: props.receipt.items || [],
    amount: props.receipt.amount || 0,
    vat: props.receipt.vat || 0,
    discountAmount: props.receipt.discountAmount ?? props.receipt.discount_amount ?? 0,
    discountType: props.receipt.discountType ?? props.receipt.discount_type ?? "none",
    status: props.receipt.decision === "accepted" ? "approved" : props.receipt.decision || "pending",
  };
});
</script>

<template>
  <BaseReceiptDetailModal
    :is-open="isOpen && !!receipt"
    :receipt="normalizedReceipt"
    @close="emit('close')"
  >
    <template #actions>
      <div v-if="!isReviewingOwnLiquidation">
        <div v-if="receipt?.notes" class="mb-3">
          <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-1">Reviewer Notes</p>
          <p class="text-sm text-slate-700">{{ receipt.notes }}</p>
        </div>

        <!-- Decision Buttons -->
        <div class="flex items-center justify-end gap-2">
          <BaseButton
            variant="secondary"
            size="sm"
            class="border-red-200 text-red-600 hover:bg-red-50 hover:text-red-700 px-4 min-h-9"
            @click="emit('request-decision', 'rejected')"
          >
            <XCircle class="w-3.5 h-3.5" /> Reject
          </BaseButton>
          <BaseButton
            variant="primary"
            size="sm"
            class="px-5 min-h-9 shadow-sm"
            @click="emit('request-decision', 'accepted')"
          >
            <CheckCircle class="w-3.5 h-3.5" /> Accept
          </BaseButton>
        </div>
      </div>
      <p v-else class="text-xs text-danger">You cannot process your own liquidation.</p>
    </template>
  </BaseReceiptDetailModal>

  <DecisionConfirmationModal
    :is-open="isConfirmationModalOpen"
    :mode="confirmationMode"
    :require-password="false"
    z-index-class="z-[70]"
    :title="confirmationMode === 'approve' ? 'Accept Receipt' : 'Reject Receipt'"
    :description="
      confirmationMode === 'approve'
        ? 'Confirm accepting this receipt for this liquidation settlement?'
        : 'Provide a reason for rejecting this receipt. Rejecting a receipt also rejects the liquidation settlement.'
    "
    :confirm-label="
      confirmationMode === 'approve' ? 'Accept Receipt' : 'Reject Receipt'
    "
    comment-placeholder="Explain why this receipt is being rejected (min. 10 characters)..."
    v-model:comment="rejectionReason"
    @close="emit('cancel-decision')"
    @confirm="handleConfirmDecision"
  />
</template>
