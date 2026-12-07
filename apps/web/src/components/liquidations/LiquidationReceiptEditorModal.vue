<script setup>
import { computed } from "vue";
import { X, RefreshCw, AlertTriangle, CheckCircle2 } from "lucide-vue-next";
import BaseModal from "@/components/base/BaseModal.vue";
import BaseButton from "@/components/base/BaseButton.vue";
import ReceiptsManagementHeader from "@/components/reimbursements/ReceiptsManagementHeader.vue";
import ScannedReceiptsList from "@/components/reimbursements/ScannedReceiptsList.vue";
import { getMissingReceiptFields } from "@/utils/receiptUtils";

const props = defineProps({
  isOpen: {
    type: Boolean,
    required: true,
  },
  mode: {
    type: String,
    default: "add", // 'add' | 'edit'
  },
  receipts: {
    type: Array,
    default: () => [],
  },
  categories: {
    type: Array,
    default: () => [],
  },
});

const emit = defineEmits([
  "close",
  "add-receipts",
  "remove-receipt",
  "retry-ocr",
]);

const isProcessing = computed(() =>
  props.receipts.some((r) => r?.ocrStatus === "processing"),
);

const failedReceipts = computed(() =>
  props.receipts.filter((r) => r?.ocrStatus === "failed"),
);

const hasIncomplete = computed(() =>
  props.receipts.some((r) => {
    if (!r || r.ocrStatus === "processing") return false;
    return getMissingReceiptFields(r, { requireEventType: true }).length > 0;
  }),
);

const modalTitle = computed(() =>
  props.mode === "edit" ? "Edit Receipt" : "Add Receipt",
);

const statusSummary = computed(() => {
  if (props.receipts.length === 0) {
    return {
      tone: "muted",
      text: "No receipts in this session.",
    };
  }
  if (isProcessing.value) {
    return {
      tone: "processing",
      text: "Scanning receipt. You can wait here or close to continue in the background.",
    };
  }
  if (failedReceipts.value.length > 0) {
    return {
      tone: "danger",
      text: "OCR failed on one or more receipts. Retry OCR or fill in details manually.",
    };
  }
  if (hasIncomplete.value) {
    return {
      tone: "warning",
      text: "Some required receipt fields are missing. You can complete them now or edit later.",
    };
  }
  return {
    tone: "ready",
    text: `${props.receipts.length} receipt${props.receipts.length === 1 ? "" : "s"} ready.`,
  };
});
</script>

<template>
  <BaseModal
    :is-open="isOpen && receipts.length > 0"
    max-width-class="max-w-5xl w-[95vw]"
    z-index-class="z-[60]"
    :title="modalTitle"
    description="Review and edit scanned receipt details for this liquidation request."
    @close="$emit('close')"
  >
    <div class="flex flex-col max-h-[90vh] bg-white">
      <!-- Modal Header -->
      <header
        class="flex items-center justify-between gap-4 px-5 sm:px-6 py-4 border-b border-slate-100 bg-white shrink-0"
      >
        <div class="min-w-0">
          <h2 class="font-heading text-base font-bold text-slate-900 truncate">
            {{ modalTitle }}
          </h2>
          <p class="text-xs text-slate-500 mt-0.5">
            Verify extracted receipt details or update fields before saving to your liquidation.
          </p>
        </div>
        <button
          type="button"
          aria-label="Close receipt editor"
          class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700 transition-colors duration-150 ease-out"
          @click="$emit('close')"
        >
          <X class="w-4 h-4" aria-hidden="true" />
        </button>
      </header>

      <!-- Scrollable Body (Reimbursement Request Form layout) -->
      <div
        class="flex-1 overflow-y-auto px-5 sm:px-6 py-5 space-y-5 bg-slate-50/50"
      >
        <ReceiptsManagementHeader
          v-if="mode === 'add'"
          :receipt-count="receipts.length"
          @add-receipts="$emit('add-receipts', 'single')"
          @open-segmented-upload="$emit('add-receipts', 'multi')"
        />

        <!-- Failed OCR Retry Notice -->
        <div
          v-for="failed in failedReceipts"
          :key="failed.localId || failed.id || failed.name"
          class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-800"
        >
          <div class="flex items-center gap-2 min-w-0">
            <AlertTriangle class="w-4 h-4 shrink-0 text-amber-600" aria-hidden="true" />
            <span class="truncate">
              <strong>{{ failed.name || "Receipt" }}:</strong>
              {{ failed.rejectionReason || "OCR processing failed. You can retry OCR." }}
            </span>
          </div>
          <button
            v-if="failed.id && !String(failed.id).startsWith('temp-')"
            type="button"
            class="inline-flex h-8 items-center gap-1.5 rounded-lg border border-amber-300 bg-white px-3 text-xs font-semibold text-amber-800 hover:bg-amber-100 transition-colors duration-150 ease-out"
            @click="$emit('retry-ocr', failed)"
          >
            <RefreshCw class="w-3.5 h-3.5" aria-hidden="true" />
            Retry OCR
          </button>
        </div>

        <ScannedReceiptsList
          v-if="receipts.length > 0"
          :receipts="receipts"
          :categories="categories"
          :allow-remove="true"
          :disabled="false"
          @remove-receipt="$emit('remove-receipt', $event)"
        />
      </div>

      <!-- Sticky Footer -->
      <footer
        class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between px-5 sm:px-6 py-4 bg-white border-t border-slate-100 shrink-0"
      >
        <div
          aria-live="polite"
          class="flex items-center gap-2 text-xs font-medium"
          :class="{
            'text-slate-500': statusSummary.tone === 'muted' || statusSummary.tone === 'processing',
            'text-amber-700': statusSummary.tone === 'warning',
            'text-red-600': statusSummary.tone === 'danger',
            'text-emerald-700': statusSummary.tone === 'ready',
          }"
        >
          <span
            v-if="statusSummary.tone === 'processing'"
            class="h-3 w-3 shrink-0 rounded-full border-2 border-current border-t-transparent animate-spin"
            aria-hidden="true"
          />
          <CheckCircle2
            v-else-if="statusSummary.tone === 'ready'"
            class="w-4 h-4 shrink-0 text-emerald-600"
            aria-hidden="true"
          />
          <AlertTriangle
            v-else-if="statusSummary.tone === 'warning' || statusSummary.tone === 'danger'"
            class="w-4 h-4 shrink-0"
            aria-hidden="true"
          />
          <span>{{ statusSummary.text }}</span>
        </div>

        <BaseButton
          data-testid="receipt-editor-done-btn"
          variant="primary"
          type="button"
          class="h-[40px] w-full sm:w-auto sm:min-w-[110px]"
          @click="$emit('close')"
        >
          Done
        </BaseButton>
      </footer>
    </div>
  </BaseModal>
</template>
