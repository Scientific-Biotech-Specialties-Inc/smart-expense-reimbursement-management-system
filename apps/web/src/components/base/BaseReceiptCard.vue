<script setup>
/**
 * Unified receipt preview card used across Reimbursement and Cash Advance Liquidation views
 * for both Employee and Admin roles.
 */
import { Eye } from "lucide-vue-next";
import { formatAmount } from "@/utils/formatters";
import BaseReceiptImage from "@/components/base/BaseReceiptImage.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";

defineProps({
  src: {
    type: String,
    default: null,
  },
  alt: {
    type: String,
    default: "",
  },
  fileType: {
    type: String,
    default: "",
  },
  vendorName: {
    type: String,
    default: "Receipt",
  },
  invoiceNumber: {
    type: String,
    default: "",
  },
  status: {
    type: String,
    default: "pending",
  },
  category: {
    type: String,
    default: "General",
  },
  eventType: {
    type: String,
    default: "",
  },
  amount: {
    type: [Number, String],
    default: 0,
  },
  currency: {
    type: String,
    default: "PHP",
  },
  phpConversionLabel: {
    type: String,
    default: "",
  },
  phpConversionTestId: {
    type: String,
    default: "receipt-card-php-conversion",
  },
  isProcessing: {
    type: Boolean,
    default: false,
  },
});

defineEmits(["details"]);
</script>

<template>
  <article
    class="rounded-xl overflow-hidden border border-slate-200 bg-white flex flex-col"
  >
    <BaseReceiptImage
      :src="src"
      :alt="alt || vendorName || 'Receipt'"
      :file-type="fileType"
      img-class="h-full w-full object-cover object-top"
      container-class="bg-slate-50 aspect-[4/3] flex items-center justify-center border-b border-slate-100 overflow-hidden"
    />

    <div class="p-3 space-y-2.5 flex-1 flex flex-col">
      <div class="flex justify-between items-start gap-2">
        <div class="min-w-0">
          <p
            class="text-sm font-medium text-slate-800 truncate"
            :title="vendorName || 'Receipt'"
          >
            {{ vendorName || "Receipt" }}
          </p>
          <p class="text-xs text-slate-400 mt-0.5 truncate">
            Invoice: {{ invoiceNumber || "--" }}
          </p>
        </div>
        <StatusBadge :status="status || 'pending'" />
      </div>

      <div class="flex justify-between items-center gap-2">
        <div class="flex flex-wrap items-center gap-1.5 min-w-0">
          <span
            class="text-[10px] font-medium uppercase tracking-wide text-primary bg-primary/5 px-2 py-0.5 rounded"
          >
            {{ category || "General" }}
          </span>
          <span
            v-if="eventType"
            class="text-[10px] font-medium uppercase tracking-wide text-slate-600 bg-slate-100 px-2 py-0.5 rounded"
          >
            {{ eventType }}
          </span>
        </div>
        <span class="text-sm font-semibold text-slate-800 shrink-0 tabular-nums">
          {{ formatAmount(amount || 0, currency || "PHP") }}
        </span>
      </div>

      <p
        v-if="phpConversionLabel"
        :data-testid="phpConversionTestId"
        class="text-[11px] font-medium text-slate-500 text-right tabular-nums"
      >
        {{ phpConversionLabel }}
      </p>

      <button
        type="button"
        class="mt-auto w-full py-2 bg-slate-50 text-slate-600 text-xs font-medium rounded-lg hover:bg-slate-100 transition-colors duration-150 ease-out flex items-center justify-center gap-1.5"
        :class="isProcessing ? 'opacity-50 cursor-not-allowed' : ''"
        :disabled="isProcessing"
        @click="$emit('details')"
      >
        <Eye v-if="!isProcessing" class="w-3.5 h-3.5" aria-hidden="true" />
        {{ isProcessing ? "Processing..." : "Details" }}
      </button>
    </div>
  </article>
</template>
