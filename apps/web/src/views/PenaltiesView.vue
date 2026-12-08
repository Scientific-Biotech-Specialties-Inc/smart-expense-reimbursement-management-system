<script setup>
import { computed, onMounted } from "vue";
import { useRouter } from "vue-router";
import { usePenaltyStore } from "@/stores/penalty";
import PenaltyStatusBanner from "@/components/penalties/PenaltyStatusBanner.vue";
import BaseButton from "@/components/base/BaseButton.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";
import SkeletonLoader from "@/components/base/SkeletonLoader.vue";
import {
  formatPhpAmount,
  formatMediumDate,
  formatSourceModule,
  formatTriggerType,
} from "@/utils/penaltyFormatters";
import { ArrowRight, CheckCircle2 } from "lucide-vue-next";

const router = useRouter();
const penaltyStore = usePenaltyStore();

onMounted(() => {
  penaltyStore.fetchMyPenalties().catch(() => {});
});

const activeStrikesCount = computed(() => Number(penaltyStore.activeStrikesCount ?? 0));
const standing = computed(
  () => penaltyStore.standing || (activeStrikesCount.value >= 1 ? "penalized" : "clear"),
);
const monetaryTotal = computed(
  () => penaltyStore.overdueMonetaryPenalties?.unpaid_total ?? penaltyStore.overdueMonetaryPenalties?.total_amount ?? 0,
);
const monetaryAccruedTotal = computed(
  () => penaltyStore.overdueMonetaryPenalties?.accrued_total ?? monetaryTotal.value,
);
const monetaryPaidTotal = computed(
  () => penaltyStore.overdueMonetaryPenalties?.paid_total ?? 0,
);
const monetaryRecords = computed(
  () => penaltyStore.overdueMonetaryPenalties?.records ?? [],
);
const monetaryPayments = computed(
  () => penaltyStore.overdueMonetaryPenalties?.payments ?? [],
);

function goToRecord(path) {
  if (!path) return;
  router.push(path);
}
</script>

<template>
  <div class="flex flex-col gap-6 font-sans">
    <!-- Compliance Standing Header -->
    <div class="card p-6">
      <div class="flex flex-col gap-5 md:flex-row md:items-center md:justify-between">
        <div class="min-w-0">
          <div class="flex flex-wrap items-center gap-3">
            <h1 class="text-2xl font-bold leading-tight text-slate-800">
              Compliance Standing
            </h1>
            <StatusBadge :status="standing" tier="medium" />
          </div>
          <p class="mt-1 text-sm text-slate-500 max-w-[65ch]">
            Unsigned payouts older than 3 days issue an active strike. Sign each overdue payout to clear its strike automatically.
          </p>
        </div>

        <div class="flex items-center gap-6">
          <div class="text-right">
            <p class="text-xs font-semibold text-slate-500">Active Strikes</p>
            <p
              data-testid="standing-counter"
              class="text-3xl font-bold text-slate-800 tabular-nums"
            >
              {{ activeStrikesCount }}
            </p>
          </div>
        </div>
      </div>
    </div>

    <!-- Loading Skeleton -->
    <div v-if="penaltyStore.isLoading && !penaltyStore.hasLoaded" class="card p-6">
      <SkeletonLoader variant="list" :rows="3" />
    </div>

    <template v-else>
      <!-- Hold Banner when 1+ active strikes -->
      <PenaltyStatusBanner />

      <!-- Active Strikes Section -->
      <section class="card p-6" aria-labelledby="active-strikes-heading">
        <div class="flex items-center justify-between border-b border-slate-200 pb-3">
          <h2 id="active-strikes-heading" class="text-lg font-bold text-slate-800">
            Active Strikes
          </h2>
          <span class="text-sm font-semibold text-slate-600 tabular-nums">
            {{ penaltyStore.activeStrikes.length }} active
          </span>
        </div>

        <div
          v-if="penaltyStore.activeStrikes.length === 0"
          class="flex items-center gap-3 py-6 text-sm text-slate-600"
        >
          <CheckCircle2 class="h-5 w-5 text-emerald-600 flex-shrink-0" aria-hidden="true" />
          <span>No active strikes recorded. Your account is clear for submissions.</span>
        </div>

        <ul v-else class="divide-y divide-slate-200">
          <li
            v-for="strike in penaltyStore.activeStrikes"
            :key="strike.id"
            class="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between"
          >
            <div class="min-w-0 space-y-1">
              <div class="flex flex-wrap items-center gap-2.5">
                <span class="text-sm font-bold text-slate-800">
                  {{ formatTriggerType(strike.trigger_type) }}
                </span>
                <StatusBadge :status="strike.status" tier="low" />
              </div>
              <p class="text-sm text-slate-700">{{ strike.reason }}</p>
              <p class="text-xs text-slate-500">
                <span>{{ formatSourceModule(strike.source_module) }}</span>
                <span v-if="strike.source_reference" class="tabular-nums">
                  ({{ strike.source_reference }})
                </span>
                <span class="mx-1.5">|</span>
                <span>Issued {{ formatMediumDate(strike.created_at) }}</span>
                <span v-if="strike.issued_by_name">
                  by {{ strike.issued_by_name }}
                </span>
              </p>
            </div>

            <div v-if="strike.redirect_path" class="flex-shrink-0">
              <BaseButton
                variant="secondary"
                size="sm"
                @click="goToRecord(strike.redirect_path)"
              >
                <span>Go to Record</span>
                <ArrowRight class="h-3.5 w-3.5" aria-hidden="true" />
              </BaseButton>
            </div>
          </li>
        </ul>
      </section>

      <!-- Overdue Monetary Penalties (Read-Only) -->
      <section class="card p-6" aria-labelledby="monetary-penalties-heading">
        <div class="flex flex-col gap-2 border-b border-slate-200 pb-3 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <h2 id="monetary-penalties-heading" class="text-lg font-bold text-slate-800">
              Overdue Monetary Charges
            </h2>
            <p class="text-xs text-slate-500">
              Read-only daily penalty ledger computed from overdue liquidations.
            </p>
          </div>
          <div class="text-right">
            <span class="block text-xs font-medium text-slate-500">Unpaid Monetary Balance</span>
            <span
              data-testid="monetary-total"
              class="text-lg font-bold text-slate-800 tabular-nums"
            >
              {{ formatPhpAmount(monetaryTotal) }}
            </span>
            <span
              v-if="monetaryPaidTotal > 0"
              data-testid="monetary-paid-breakdown"
              class="block text-xs text-emerald-700 tabular-nums mt-0.5"
            >
              {{ formatPhpAmount(monetaryPaidTotal) }} settled via reimbursement (of {{ formatPhpAmount(monetaryAccruedTotal) }} accrued)
            </span>
          </div>
        </div>

        <p v-if="monetaryRecords.length === 0" class="py-5 text-sm text-slate-600">
          No overdue monetary penalty charges recorded.
        </p>

        <div v-else class="mt-4 overflow-x-auto">
          <table class="table-base">
            <thead>
              <tr>
                <th>Cash Advance Ref</th>
                <th class="text-right">Days Overdue</th>
                <th class="text-right">Penalty Amount</th>
                <th>Recorded Date</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="record in monetaryRecords" :key="record.id">
                <td class="font-semibold text-slate-800 tabular-nums">
                  {{ record.reference_no || `CA-${record.cash_advance_id}` }}
                </td>
                <td class="text-right tabular-nums">{{ record.days_overdue }}</td>
                <td class="text-right font-semibold text-slate-800 tabular-nums">
                  {{ formatPhpAmount(record.penalty_amount) }}
                </td>
                <td>{{ formatMediumDate(record.created_at) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div
          v-if="monetaryPayments.length > 0"
          data-testid="penalty-payments-section"
          class="mt-6 pt-5 border-t border-slate-200"
        >
          <h3 class="text-sm font-bold text-slate-800">
            Penalty Settlements via Reimbursement
          </h3>
          <p class="text-xs text-slate-500 mt-0.5">
            Append-only log of overdue liquidation penalties automatically deducted from granted reimbursements.
          </p>
          <div class="mt-3 overflow-x-auto">
            <table class="table-base">
              <thead>
                <tr>
                  <th>Cash Advance Ref</th>
                  <th>Reimbursement Ref</th>
                  <th class="text-right">Amount Deducted</th>
                  <th>Settled Date</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="payment in monetaryPayments" :key="`pay-${payment.id}`">
                  <td class="font-semibold text-slate-800 tabular-nums">
                    {{ payment.cash_advance_reference_no || `CA-${payment.cash_advance_id}` }}
                  </td>
                  <td>
                    <button
                      v-if="payment.reimbursement_redirect_path"
                      type="button"
                      class="font-semibold text-primary hover:underline tabular-nums"
                      @click="goToRecord(payment.reimbursement_redirect_path)"
                    >
                      {{ payment.reimbursement_reference_no || `RMB-${payment.reimbursement_id}` }}
                    </button>
                    <span v-else class="text-slate-500">—</span>
                  </td>
                  <td class="text-right font-semibold text-emerald-700 tabular-nums">
                    {{ formatPhpAmount(payment.amount) }}
                  </td>
                  <td>{{ formatMediumDate(payment.created_at) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- Cleared & Historical Strikes -->
      <section class="card p-6" aria-labelledby="resolved-history-heading">
        <div class="border-b border-slate-200 pb-3">
          <h2 id="resolved-history-heading" class="text-lg font-bold text-slate-800">
            Cleared Strike History
          </h2>
          <p class="text-xs text-slate-500">
            Append-only archive of strikes automatically cleared upon payout signature.
          </p>
        </div>

        <div
          v-if="penaltyStore.historyStrikes.length === 0"
          class="py-5 text-sm text-slate-600"
        >
          No cleared strikes on record yet.
        </div>

        <div v-else class="divide-y divide-slate-200">
          <div
            v-for="strike in penaltyStore.historyStrikes"
            :key="`hist-strike-${strike.id}`"
            class="py-4 flex flex-col gap-1.5 sm:flex-row sm:items-center sm:justify-between"
          >
            <div class="min-w-0">
              <div class="flex flex-wrap items-center gap-2">
                <span class="text-sm font-semibold text-slate-800">
                  {{ formatTriggerType(strike.trigger_type) }}
                </span>
                <StatusBadge :status="strike.status" tier="medium" />
              </div>
              <p class="text-sm text-slate-600 mt-0.5">{{ strike.reason }}</p>
              <p v-if="strike.resolution_note" class="text-xs text-slate-500 mt-0.5">
                Resolution note: {{ strike.resolution_note }}
              </p>
            </div>
            <div class="text-xs text-slate-500 sm:text-right flex-shrink-0">
              <div>Cleared {{ formatMediumDate(strike.resolved_at || strike.created_at) }}</div>
            </div>
          </div>
        </div>
      </section>
    </template>
  </div>
</template>
