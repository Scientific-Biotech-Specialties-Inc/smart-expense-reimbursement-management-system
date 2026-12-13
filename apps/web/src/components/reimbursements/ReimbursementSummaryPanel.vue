<script setup>
import { formatAmount, formatPeso } from "@/utils/formatters";

const props = defineProps({
  receiptCount: {
    type: Number,
    required: true,
  },
  reportFile: {
    type: File,
    default: null,
  },
  totalAmount: {
    type: Number,
    required: true,
  },
  grossAmount: {
    type: Number,
    default: null,
  },
  cashAdvanceDeduction: {
    type: Number,
    default: 0,
  },
  cashAdvanceReferenceNo: {
    type: String,
    default: "",
  },
  currency: {
    type: String,
    default: "PHP",
  },
});
</script>

<template>
  <section
    class="bg-accent-50 border border-accent/15 rounded-xl p-6 space-y-4"
  >
    <div class="flex justify-between items-center">
      <h3
        class="text-base font-bold text-primary font-heading"
      >
        Summary
      </h3>
    </div>
    <div class="space-y-3">
      <div class="flex justify-between items-center text-sm">
        <span class="text-slate-500">Uploaded Receipts</span>
        <span class="font-bold text-accent tabular-nums">
          {{ receiptCount }} - ready
        </span>
      </div>
      <div
        class="flex justify-between items-center text-sm pb-4 border-b border-accent/20"
      >
        <span class="text-slate-500">Report Attached</span>
        <span class="text-slate-400">{{
          reportFile ? reportFile.name : "None"
        }}</span>
      </div>
      <template v-if="cashAdvanceDeduction > 0">
        <div class="flex justify-between items-center text-sm">
          <span class="text-slate-500">Receipts Total</span>
          <span class="font-semibold text-slate-700 tabular-nums">
            {{ formatAmount(grossAmount ?? totalAmount, currency || "PHP") }}
          </span>
        </div>
        <div class="flex justify-between items-center text-sm pb-3 border-b border-accent/20">
          <span class="text-slate-500">
            Less Cash Advance{{ cashAdvanceReferenceNo ? ` (${cashAdvanceReferenceNo})` : "" }}
          </span>
          <span class="font-semibold text-slate-700 tabular-nums">
            -{{ formatPeso(cashAdvanceDeduction) }}
          </span>
        </div>
      </template>
      <div class="flex justify-between items-center pt-2">
        <span
          class="text-base font-bold text-primary"
          style="font-family: 'Poppins', sans-serif"
          >{{ cashAdvanceDeduction > 0 ? "Reimbursable Overpayment" : "Total Amount" }}</span
        >
        <span class="text-2xl font-bold text-accent tabular-nums">{{
          formatAmount(totalAmount, currency || "PHP")
        }}</span>
      </div>
    </div>
  </section>
</template>
