<script setup>
import { computed } from "vue";
import { useRouter } from "vue-router";
import { usePenaltyStore } from "@/stores/penalty";
import BaseButton from "@/components/base/BaseButton.vue";
import { formatMediumDate, formatSourceModule, formatPhpAmount } from "@/utils/penaltyFormatters";
import { ShieldAlert, ArrowRight } from "lucide-vue-next";

const router = useRouter();
const penaltyStore = usePenaltyStore();

const strikesCount = computed(() => Number(penaltyStore.activeStrikesCount ?? 0));
const isPenalized = computed(() => Boolean(penaltyStore.isPenalized) || strikesCount.value >= 1);
const unpaidMonetaryTotal = computed(() =>
  Number(penaltyStore.overdueMonetaryPenalties?.unpaid_total ?? penaltyStore.overdueMonetaryPenalties?.total_amount ?? 0),
);
const hasMonetaryHold = computed(
  () => Boolean(penaltyStore.hasMonetaryHold) || unpaidMonetaryTotal.value > 0,
);
const showBanner = computed(() => isPenalized.value || hasMonetaryHold.value);
const activeStrikes = computed(() => penaltyStore.activeStrikes || []);

function goToRecord(redirectPath) {
  if (!redirectPath) return;
  router.push(redirectPath);
}
</script>

<template>
  <section
    v-if="showBanner"
    data-testid="penalty-status-banner"
    role="alert"
    class="rounded-xl border border-red-300 bg-red-50 p-5 text-red-950"
  >
    <div class="flex items-start gap-3.5 min-w-0">
      <div
        class="mt-0.5 flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-lg border border-red-200 bg-red-100 text-red-700"
      >
        <ShieldAlert class="h-5 w-5" aria-hidden="true" />
      </div>

      <div class="min-w-0 flex-1">
        <div class="flex flex-wrap items-center gap-3">
          <h2 class="text-base font-bold leading-snug text-red-950">
            Account Submission Hold Active
          </h2>
          <span
            v-if="isPenalized"
            data-testid="banner-strike-counter"
            class="text-sm font-bold tabular-nums text-red-800"
          >
            {{ strikesCount }} {{ strikesCount === 1 ? "active strike" : "active strikes" }}
          </span>
          <span
            v-if="hasMonetaryHold"
            data-testid="banner-monetary-hold-amount"
            class="text-sm font-bold tabular-nums text-red-800"
          >
            {{ formatPhpAmount(unpaidMonetaryTotal) }} unsettled overdue charge
          </span>
        </div>

        <p v-if="isPenalized" class="mt-1 text-sm leading-relaxed max-w-[65ch] text-red-900">
          New Cash Advance and Reimbursement requests are paused while you have unsigned overdue payouts (Penalty Strikes).
          Sign each overdue payout below to automatically clear its strike and lift the hold once all strikes are cleared.
        </p>
        <p v-if="hasMonetaryHold" class="mt-1 text-sm leading-relaxed max-w-[65ch] text-red-900">
          New Cash Advance requests are paused until your overdue liquidation balance reaches PHP 0.00.
          Settle each overdue charge below via Maya, GCash, or Bank Transfer (Reimbursements remain open for automatic offset).
        </p>
      </div>
    </div>

    <!-- Active Strike Quick Redirects -->
    <div
      v-if="activeStrikes.length > 0"
      class="mt-4 border-t border-red-200 pt-3.5 space-y-2.5"
    >
      <div
        v-for="strike in activeStrikes"
        :key="strike.id"
        class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between"
      >
        <div class="min-w-0 text-sm">
          <span class="font-semibold">
            {{ formatSourceModule(strike.source_module) }}
            <span v-if="strike.source_reference" class="tabular-nums">
              ({{ strike.source_reference }})
            </span>
          </span>
          <span class="mx-1.5 text-xs opacity-70">|</span>
          <span>{{ strike.reason }}</span>
          <span class="ml-2 text-xs opacity-80">
            Issued {{ formatMediumDate(strike.created_at) }}
          </span>
        </div>

        <BaseButton
          v-if="strike.redirect_path"
          :data-testid="`go-to-record-${strike.id}`"
          variant="secondary"
          size="sm"
          class="flex-shrink-0"
          @click="goToRecord(strike.redirect_path)"
        >
          <span>Go to Record</span>
          <ArrowRight class="h-3.5 w-3.5" aria-hidden="true" />
        </BaseButton>
      </div>
    </div>
  </section>
</template>
