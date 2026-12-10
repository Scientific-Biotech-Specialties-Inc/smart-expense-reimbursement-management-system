<script setup>
import { computed } from "vue";
import { formatAmount } from "@/utils/formatters";

/**
 * Ledger-style Gross - Penalty Deduction = Net Payout summary card.
 * Reused across ReimbursementFormView, ReimbursementDetailsModal, GrantPayoutModal, and PayoutDetailsModal.
 */
const props = defineProps({
  grossAmount: {
    type: Number,
    default: 0,
  },
  deductionAmount: {
    type: Number,
    default: 0,
  },
  netPayoutAmount: {
    type: Number,
    default: 0,
  },
  unpaidPenaltyTotal: {
    type: Number,
    default: 0,
  },
  remainingPenaltyAfter: {
    type: Number,
    default: null,
  },
  allocations: {
    type: Array,
    default: () => [],
  },
  currency: {
    type: String,
    default: "PHP",
  },
  isLocked: {
    type: Boolean,
    default: false,
  },
});

const safeGross = computed(() => Math.max(0, Number(props.grossAmount) || 0));
const safeDeduction = computed(() => Math.max(0, Number(props.deductionAmount) || 0));
const safeNet = computed(() => Math.max(0, Number(props.netPayoutAmount) || 0));
const safeUnpaid = computed(() => Math.max(0, Number(props.unpaidPenaltyTotal) || 0));
const safeRemainingAfter = computed(() =>
  props.remainingPenaltyAfter === null || props.remainingPenaltyAfter === undefined
    ? null
    : Math.max(0, Number(props.remainingPenaltyAfter) || 0),
);

// Overdue left = unpaid overdue charges minus what this reimbursement deducts (never below 0).
const overdueLeft = computed(() => {
  if (safeUnpaid.value > 0) {
    return Math.round(Math.max(0, safeUnpaid.value - safeDeduction.value) * 100) / 100;
  }
  return safeRemainingAfter.value;
});

const shouldRender = computed(
  () => safeDeduction.value > 0 || (!props.isLocked && safeUnpaid.value > 0),
);

const isFullOffset = computed(
  () => safeDeduction.value > 0 && safeNet.value <= 0,
);
</script>

<template>
  <section
    v-if="shouldRender"
    data-testid="penalty-deduction-summary"
    :aria-label="isLocked ? 'Applied penalty deduction' : 'Estimated penalty deduction'"
    class="rounded-xl border border-slate-200 bg-white p-5 text-left space-y-4"
  >
    <!-- Header -->
    <div class="flex items-center justify-between gap-4">
      <div class="flex items-center gap-2 min-w-0">
        <span
          class="h-2 w-2 rounded-full shrink-0"
          :class="isLocked ? 'bg-emerald-600' : 'bg-amber-500'"
          aria-hidden="true"
        />
        <h3 class="text-sm font-semibold text-slate-900 truncate">
          {{ isLocked ? "Penalty deducted" : "Penalty deduction" }}
        </h3>
      </div>

      <span
        v-if="isFullOffset"
        data-testid="penalty-offset-badge"
        class="text-xs font-medium text-slate-500 shrink-0"
      >
        Penalty offset
      </span>
      <span
        v-else
        class="text-xs text-slate-500 shrink-0"
      >
        {{ isLocked ? "Settled" : "Applied on grant" }}
      </span>
    </div>

    <!-- Ledger Breakdown -->
    <dl class="space-y-2 text-sm tabular-nums">
      <div class="flex items-baseline justify-between gap-4">
        <dt class="text-slate-600">Reimbursement total</dt>
        <dd class="font-medium text-slate-900" data-testid="penalty-gross-amount">
          {{ formatAmount(safeGross, currency) }}
        </dd>
      </div>

      <div class="flex items-baseline justify-between gap-4">
        <dt class="text-slate-600">Overdue penalty</dt>
        <dd class="font-medium text-rose-700" data-testid="penalty-deducted-amount">
          &minus;{{ formatAmount(safeDeduction, currency) }}
        </dd>
      </div>

      <div class="flex items-baseline justify-between gap-4 pt-3 border-t border-slate-200">
        <dt class="font-semibold text-slate-900">
          {{ isLocked ? "Net payout" : "Estimated net payout" }}
        </dt>
        <dd class="text-lg font-semibold text-slate-900" data-testid="penalty-net-amount">
          {{ formatAmount(safeNet, currency) }}
        </dd>
      </div>

      <div
        v-if="overdueLeft !== null"
        class="flex items-baseline justify-between gap-4"
        data-testid="penalty-overdue-left"
      >
        <dt class="text-slate-600">Overdue left</dt>
        <dd
          class="font-medium"
          :class="overdueLeft > 0 ? 'text-rose-700' : 'text-emerald-700'"
          data-testid="penalty-overdue-left-amount"
        >
          {{ formatAmount(overdueLeft, currency) }}
        </dd>
      </div>
    </dl>

    <!-- Applied Cash Advances -->
    <div
      v-if="allocations.length > 0"
      class="rounded-lg bg-slate-50 px-4 py-3 space-y-2 text-xs tabular-nums"
    >
      <div
        v-if="allocations.length > 0"
        data-testid="penalty-allocations-list"
        class="space-y-1.5"
      >
        <p class="font-medium text-slate-500">Applied to</p>
        <div
          v-for="alloc in allocations"
          :key="`${alloc.cash_advance_id}-${alloc.id || alloc.reference_no}`"
          class="flex items-baseline justify-between gap-4 text-slate-700"
        >
          <span class="truncate">
            <span class="font-medium text-slate-900">{{ alloc.reference_no }}</span>
            <span v-if="alloc.purpose" class="text-slate-500"> &middot; {{ alloc.purpose }}</span>
          </span>
          <span class="font-medium text-slate-900 shrink-0">
            {{ formatAmount(alloc.allocated_amount ?? alloc.amount ?? 0, currency) }}
          </span>
        </div>
      </div>

    </div>
  </section>
</template>
