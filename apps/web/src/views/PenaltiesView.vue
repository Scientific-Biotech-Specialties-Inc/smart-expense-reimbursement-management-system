<script setup>
import { ref, computed, onMounted, watch } from "vue";
import { useRouter, useRoute } from "vue-router";
import { usePenaltyStore } from "@/stores/penalty";
import BaseUtilityToolbar from "@/components/base/BaseUtilityToolbar.vue";
import BaseFilterTabs from "@/components/base/BaseFilterTabs.vue";
import BasePagination from "@/components/base/BasePagination.vue";
import ActionDropdownMenu from "@/components/base/ActionDropdownMenu.vue";
import PenaltySettlementModal from "@/components/penalties/PenaltySettlementModal.vue";
import PenaltyStrikeDetailsModal from "@/components/penalties/PenaltyStrikeDetailsModal.vue";
import BaseKpiGrid from "@/components/base/BaseKpiGrid.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";
import SkeletonLoader from "@/components/base/SkeletonLoader.vue";
import {
  formatPhpAmount,
  formatMediumDate,
  formatSourceModule,
  formatTriggerType,
} from "@/utils/penaltyFormatters";
import { ArrowRight, CheckCircle2, CreditCard, Eye, RotateCcw } from "lucide-vue-next";

const router = useRouter();
const route = useRoute();
const penaltyStore = usePenaltyStore();

const settlingItem = ref(null);
const settlementModalOpen = ref(false);
const viewingStrike = ref(null);

onMounted(async () => {
  await penaltyStore.fetchMyPenalties().catch(() => {});
  const settleAdvanceId = route.query.settle_cash_advance_id;
  if (
    settleAdvanceId === undefined ||
    settleAdvanceId === null ||
    settleAdvanceId === ""
  ) {
    return;
  }
  router.replace({ name: "Penalties", query: {} });
  const item = (
    penaltyStore.overdueMonetaryPenalties?.overdue_requests || []
  ).find(
    (request) => String(request.cash_advance_id) === String(settleAdvanceId),
  );
  if (
    item &&
    Number(item.unpaid_penalty) > 0 &&
    item.settlement_status !== "pending_verification"
  ) {
    await openSettleModal(item);
  }
});

const monetaryTotal = computed(
  () => penaltyStore.overdueMonetaryPenalties?.unpaid_total ?? penaltyStore.overdueMonetaryPenalties?.total_amount ?? 0,
);
const monetaryAccruedTotal = computed(
  () => penaltyStore.overdueMonetaryPenalties?.accrued_total ?? monetaryTotal.value,
);
const monetaryPaidTotal = computed(
  () => penaltyStore.overdueMonetaryPenalties?.paid_total ?? 0,
);
const overdueRequests = computed(
  () => penaltyStore.overdueMonetaryPenalties?.overdue_requests ?? [],
);
const monetaryRecords = computed(
  () => penaltyStore.overdueMonetaryPenalties?.records ?? [],
);
const monetaryPayments = computed(
  () => penaltyStore.overdueMonetaryPenalties?.payments ?? [],
);

// --- Table search / filter / sort / pagination (client-side, other-pages pattern) ---
const PAGE_SIZE = 10;

const CHARGE_STATUS_OPTIONS = ["All", "Unsettled", "Pending Verification", "Rejected", "Settled"];
const CHARGE_STATUS_FILTER = {
  All: null,
  Unsettled: "unsettled",
  "Pending Verification": "pending_verification",
  Rejected: "rejected",
  Settled: "settled",
};
const CHARGE_SORT_OPTIONS = [
  { value: "unsettled-desc", label: "Highest unsettled" },
  { value: "days-desc", label: "Most days overdue" },
  { value: "accrued-desc", label: "Highest accrued" },
];

const STRIKE_TABS = ["Active", "History"];
const STRIKE_SOURCE_OPTIONS = ["All", "Cash Advance", "Reimbursement"];
const STRIKE_SOURCE_FILTER = {
  All: null,
  "Cash Advance": "cash_advance",
  Reimbursement: "reimbursement",
};
const STRIKE_SORT_OPTIONS = [
  { value: "newest", label: "Newest issued" },
  { value: "oldest", label: "Oldest issued" },
];

const chargesSearch = ref("");
const chargesStatus = ref("All");
const chargesSort = ref("");
const chargesPage = ref(1);

const strikesTab = ref("Active");
const strikesSearch = ref("");
const strikesSource = ref("All");
const strikesSort = ref("");
const strikesPage = ref(1);

watch([chargesSearch, chargesStatus, chargesSort], () => {
  chargesPage.value = 1;
});
watch([strikesTab, strikesSearch, strikesSource, strikesSort], () => {
  strikesPage.value = 1;
});

function matchesSearch(values, query) {
  const q = String(query ?? "").trim().toLowerCase();
  if (!q) return true;
  return values.some((v) => String(v ?? "").toLowerCase().includes(q));
}

function pageSlice(rows, page) {
  return rows.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);
}

const filteredCharges = computed(() => {
  const rawStatus = CHARGE_STATUS_FILTER[chargesStatus.value] ?? null;
  const rows = overdueRequests.value.filter((item) => {
    if (rawStatus && item.settlement_status !== rawStatus) return false;
    return matchesSearch(
      [item.reference_no, item.purpose, item.settlement_status],
      chargesSearch.value,
    );
  });
  if (chargesSort.value === "unsettled-desc") {
    return [...rows].sort((a, b) => Number(b.unpaid_penalty || 0) - Number(a.unpaid_penalty || 0));
  }
  if (chargesSort.value === "days-desc") {
    return [...rows].sort((a, b) => Number(b.days_overdue || 0) - Number(a.days_overdue || 0));
  }
  if (chargesSort.value === "accrued-desc") {
    return [...rows].sort((a, b) => Number(b.accrued_penalty || 0) - Number(a.accrued_penalty || 0));
  }
  return rows;
});
const paginatedCharges = computed(() => pageSlice(filteredCharges.value, chargesPage.value));

const tabStrikes = computed(() =>
  strikesTab.value === "History"
    ? (penaltyStore.historyStrikes ?? [])
    : (penaltyStore.activeStrikes ?? []),
);
const filteredStrikes = computed(() => {
  const rawModule = STRIKE_SOURCE_FILTER[strikesSource.value] ?? null;
  const rows = tabStrikes.value.filter((strike) => {
    if (rawModule && strike.source_module !== rawModule) return false;
    return matchesSearch(
      [
        strike.source_reference,
        strike.reason,
        formatTriggerType(strike.trigger_type),
        formatSourceModule(strike.source_module),
        strike.issued_by_name,
        strike.resolution_note,
      ],
      strikesSearch.value,
    );
  });
  if (strikesSort.value === "newest") {
    return [...rows].sort((a, b) => new Date(b.created_at) - new Date(a.created_at));
  }
  if (strikesSort.value === "oldest") {
    return [...rows].sort((a, b) => new Date(a.created_at) - new Date(b.created_at));
  }
  return rows;
});
const paginatedStrikes = computed(() => pageSlice(filteredStrikes.value, strikesPage.value));

const summaryKpis = computed(() => [
  {
    label: "Total Overdue Amount",
    value: formatPhpAmount(monetaryAccruedTotal.value),
    sub: "Accrued PHP 50.00/day charges",
  },
  {
    label: "Paid Amount",
    value: formatPhpAmount(monetaryPaidTotal.value),
    sub: "Verified & offset settlements",
  },
  {
    label: "Total Unsettled Amount",
    value: formatPhpAmount(monetaryTotal.value),
    sub: monetaryTotal.value > 0 ? "Cash Advance hold active" : "Balance cleared",
  },
]);

function goToRecord(path) {
  if (!path) return;
  router.push(path);
}

function getStrikeActions(strike) {
  return [
    {
      label: "View",
      icon: Eye,
      handler: () => {
        viewingStrike.value = strike;
      },
    },
    {
      label: "Go to Record",
      icon: ArrowRight,
      visible: Boolean(strike.redirect_path),
      handler: () => goToRecord(strike.redirect_path),
    },
  ];
}

function handleStrikeGoToRecord(path) {
  viewingStrike.value = null;
  goToRecord(path);
}

async function openSettleModal(item) {
  settlingItem.value = item;
  if (!penaltyStore.paymentChannels?.length) {
    await penaltyStore.fetchPaymentChannels().catch(() => {});
  }
  settlementModalOpen.value = true;
}

function closeSettleModal() {
  settlementModalOpen.value = false;
  settlingItem.value = null;
}

function formatPaymentMethod(payment) {
  if (payment.payment_method === "reimbursement_deduction") return "Reimbursement Offset";
  if (payment.payment_provider) return payment.payment_provider;
  if (payment.payment_method === "maya") return "Maya";
  if (payment.payment_method === "gcash") return "GCash";
  if (payment.payment_method === "bank_transfer") return "Bank Transfer";
  return payment.payment_method || "Digital Payment";
}
</script>

<template>
  <div class="flex flex-col gap-6 font-sans">
    <!-- Loading Skeleton -->
    <div v-if="penaltyStore.isLoading && !penaltyStore.hasLoaded" class="card p-6">
      <SkeletonLoader variant="list" :rows="3" />
    </div>

    <template v-else>
      <!-- 3-Metric Overdue Liquidation Summary Card -->
      <BaseKpiGrid
        data-testid="overdue-summary-kpis"
        :kpis="summaryKpis"
        grid-classes="grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4"
        :is-loading="false"
      />

      <!-- Overdue Liquidation Charges (Settleable Requests + Daily Breakdown) -->
      <section class="card p-6" aria-labelledby="monetary-penalties-heading">
        <div class="flex flex-col gap-2 border-b border-slate-200 pb-3 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <h2 id="monetary-penalties-heading" class="text-lg font-bold text-slate-800">
              Overdue Liquidation Charges
            </h2>
            <p class="text-xs text-slate-500">
              Settle overdue cash advance penalty balances via Maya, GCash, or Bank Transfer (BDO / BPI).
            </p>
          </div>
        </div>

        <!-- Per-Cash-Advance Overdue Requests Table -->
        <div v-if="overdueRequests.length > 0" class="mt-4 flex flex-col gap-4">
          <BaseUtilityToolbar
            v-model:search="chargesSearch"
            v-model:status-value="chargesStatus"
            v-model:sort-value="chargesSort"
            :statuses="CHARGE_STATUS_OPTIONS"
            :sort-options="CHARGE_SORT_OPTIONS"
            search-placeholder="Search charges by reference or purpose..."
          />
          <div class="overflow-x-auto rounded-xl border border-slate-200">
          <table data-testid="overdue-requests-table" class="w-full min-w-[820px] text-left border-collapse">
            <thead>
              <tr class="border-b border-slate-200 bg-slate-50">
                <th class="px-5 py-4 text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Cash Advance Ref</th>
                <th class="px-5 py-4 text-right text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Days Overdue</th>
                <th class="px-5 py-4 text-right text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Accrued</th>
                <th class="px-5 py-4 text-right text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Paid</th>
                <th class="px-5 py-4 text-right text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Unsettled</th>
                <th class="px-5 py-4 text-center text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Status</th>
                <th class="px-5 py-4 text-center text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Action</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-if="paginatedCharges.length === 0">
                <td colspan="7" class="px-5 py-8 text-center text-sm text-slate-500">
                  No overdue charges match your search or filters.
                </td>
              </tr>
              <tr
                v-for="item in paginatedCharges"
                :key="`ca-req-${item.cash_advance_id}`"
                class="transition-colors duration-200 ease-out hover:bg-slate-50/80"
              >
                <td class="px-5 py-5">
                  <button
                    type="button"
                    class="font-semibold text-slate-800 hover:text-primary hover:underline tabular-nums"
                    @click="goToRecord(item.redirect_path)"
                  >
                    {{ item.reference_no }}
                  </button>
                  <p v-if="item.purpose" class="mt-0.5 text-xs text-slate-500 truncate max-w-[220px]" :title="item.purpose">
                    {{ item.purpose }}
                  </p>
                </td>
                <td class="px-5 py-5 text-right text-sm tabular-nums text-slate-600">{{ item.days_overdue }}</td>
                <td class="px-5 py-5 text-right text-sm tabular-nums text-slate-600">{{ formatPhpAmount(item.accrued_penalty) }}</td>
                <td class="px-5 py-5 text-right text-sm tabular-nums text-emerald-700">{{ formatPhpAmount(item.paid_penalty) }}</td>
                <td class="px-5 py-5 text-right text-sm font-bold tabular-nums text-slate-900">
                  {{ formatPhpAmount(item.unpaid_penalty) }}
                </td>
                <td class="px-5 py-5 text-center">
                  <StatusBadge :status="item.settlement_status || 'unsettled'" tier="medium" />
                </td>
                <td class="px-5 py-5 text-center">
                  <ActionDropdownMenu
                    v-if="item.unpaid_penalty > 0 && item.settlement_status !== 'pending_verification'"
                    :actions="[
                      {
                        label: item.settlement_status === 'rejected' ? 'Re-upload Proof' : 'Settle',
                        icon: item.settlement_status === 'rejected' ? RotateCcw : CreditCard,
                        handler: () => openSettleModal(item),
                      },
                    ]"
                    align="end"
                  />
                  <span
                    v-else-if="item.settlement_status === 'pending_verification'"
                    class="text-xs font-medium text-amber-700"
                  >
                    Awaiting Finance Review
                  </span>
                  <span v-else class="text-xs font-medium text-emerald-700">Cleared</span>
                </td>
              </tr>
            </tbody>
          </table>
          </div>
          <BasePagination
            v-if="filteredCharges.length > PAGE_SIZE"
            v-model:page="chargesPage"
            :page-size="PAGE_SIZE"
            :total="filteredCharges.length"
            label="charges"
            class="overflow-hidden rounded-xl border border-slate-200"
          />
        </div>

        <!-- Fallback/Daily Ledger Records when present -->
        <p v-else-if="monetaryRecords.length === 0" class="py-5 text-sm text-slate-600">
          No overdue monetary penalty charges recorded.
        </p>

        <div v-else class="mt-4 overflow-x-auto rounded-xl border border-slate-200">
          <table class="w-full min-w-[640px] text-left border-collapse">
            <thead>
              <tr class="border-b border-slate-200 bg-slate-50">
                <th class="px-5 py-4 text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Cash Advance Ref</th>
                <th class="px-5 py-4 text-right text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Days Overdue</th>
                <th class="px-5 py-4 text-right text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Penalty Amount</th>
                <th class="px-5 py-4 text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Recorded Date</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr
                v-for="record in monetaryRecords"
                :key="record.id"
                class="transition-colors duration-200 ease-out hover:bg-slate-50/80"
              >
                <td class="px-5 py-5 text-sm font-semibold text-slate-800 tabular-nums">
                  {{ record.reference_no || `CA-${record.cash_advance_id}` }}
                </td>
                <td class="px-5 py-5 text-right text-sm tabular-nums text-slate-600">{{ record.days_overdue }}</td>
                <td class="px-5 py-5 text-right text-sm font-semibold tabular-nums text-slate-800">
                  {{ formatPhpAmount(record.penalty_amount) }}
                </td>
                <td class="px-5 py-5 text-sm text-slate-600">{{ formatMediumDate(record.created_at) }}</td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Append-only Penalty Settlements History -->
        <div
          v-if="monetaryPayments.length > 0"
          data-testid="penalty-payments-section"
          class="mt-6 pt-5 border-t border-slate-200"
        >
          <h3 class="text-sm font-bold text-slate-800">
            Verified Overdue Settlements
          </h3>
          <p class="text-xs text-slate-500 mt-0.5">
            Append-only ledger of verified overdue payments and automatic reimbursement offsets.
          </p>
          <div class="mt-3 overflow-x-auto rounded-xl border border-slate-200">
            <table class="w-full min-w-[720px] text-left border-collapse">
              <thead>
                <tr class="border-b border-slate-200 bg-slate-50">
                  <th class="px-5 py-4 text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Cash Advance Ref</th>
                  <th class="px-5 py-4 text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Channel / Source</th>
                  <th class="px-5 py-4 text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Reference</th>
                  <th class="px-5 py-4 text-right text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Amount Settled</th>
                  <th class="px-5 py-4 text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Settled Date</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <tr
                  v-for="payment in monetaryPayments"
                  :key="`pay-${payment.id}`"
                  class="transition-colors duration-200 ease-out hover:bg-slate-50/80"
                >
                  <td class="px-5 py-5 text-sm font-semibold text-slate-800 tabular-nums">
                    {{ payment.cash_advance_reference_no || `CA-${payment.cash_advance_id}` }}
                  </td>
                  <td class="px-5 py-5 text-sm font-medium text-slate-700">
                    {{ formatPaymentMethod(payment) }}
                  </td>
                  <td class="px-5 py-5 text-sm">
                    <button
                      v-if="payment.reimbursement_redirect_path"
                      type="button"
                      class="font-semibold text-primary hover:underline tabular-nums"
                      @click="goToRecord(payment.reimbursement_redirect_path)"
                    >
                      {{ payment.reimbursement_reference_no || `RMB-${payment.reimbursement_id}` }}
                    </button>
                    <span v-else-if="payment.reference_number" class="font-medium text-slate-700 tabular-nums">
                      {{ payment.reference_number }}
                    </span>
                    <span v-else class="text-slate-500">—</span>
                  </td>
                  <td class="px-5 py-5 text-right text-sm font-semibold text-emerald-700 tabular-nums">
                    {{ formatPhpAmount(payment.amount) }}
                  </td>
                  <td class="px-5 py-5 text-sm text-slate-600">{{ formatMediumDate(payment.payment_date || payment.created_at) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <!-- Penalty Strikes (Active / History tabs) -->
      <section class="card p-6" aria-labelledby="penalty-strikes-heading">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 pb-3">
          <div>
            <h2 id="penalty-strikes-heading" class="text-lg font-bold text-slate-800">
              Penalty Strikes
            </h2>
            <p class="text-xs text-slate-500">
              Unsigned payout strikes, automatically cleared upon payout signature.
            </p>
          </div>
          <span class="text-sm font-semibold text-slate-600 tabular-nums">
            {{ penaltyStore.activeStrikes.length }} active · {{ penaltyStore.historyStrikes?.length ?? 0 }} cleared
          </span>
        </div>

          <BaseUtilityToolbar
            class="mt-4"
            v-model:search="strikesSearch"
            v-model:sort-value="strikesSort"
            :sort-options="STRIKE_SORT_OPTIONS"
            search-placeholder="Search strikes by reference, reason, or trigger..."
          >
            <template #extra-filters>
              <p class="text-[11px] font-bold uppercase tracking-wider text-slate-400">
                Source module
              </p>
              <div class="mt-2 flex flex-wrap gap-1.5">
                <button
                  v-for="option in STRIKE_SOURCE_OPTIONS"
                  :key="option"
                  type="button"
                  class="btn btn-secondary btn-sm"
                  :class="strikesSource === option ? 'bg-primary text-white border-primary' : ''"
                  @click="strikesSource = option"
                >
                  {{ option }}
                </button>
              </div>
            </template>
            <template #actions>
              <BaseFilterTabs v-model="strikesTab" :tabs="STRIKE_TABS" />
            </template>
          </BaseUtilityToolbar>

          <div
            v-if="tabStrikes.length === 0"
            class="flex items-center gap-3 py-6 text-sm text-slate-600"
          >
            <CheckCircle2
              v-if="strikesTab === 'Active'"
              class="h-5 w-5 text-emerald-600 flex-shrink-0"
              aria-hidden="true"
            />
            <span v-if="strikesTab === 'Active'">No active strikes recorded. Your account is clear for submissions.</span>
            <span v-else>No cleared strikes on record yet.</span>
          </div>

          <div v-else class="mt-4 overflow-x-auto rounded-xl border border-slate-200">
            <table data-testid="active-strikes-table" class="w-full min-w-[620px] text-left border-collapse">
              <thead>
                <tr class="border-b border-slate-200 bg-slate-50">
                  <th class="w-[18%] px-5 py-4 text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Strike</th>
                  <th class="w-[15%] px-5 py-4 text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Reference</th>
                  <th class="w-[30%] px-5 py-4 text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Reason</th>
                  <th class="w-[12%] px-5 py-4 text-center text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Status</th>
                  <th class="w-[13%] px-5 py-4 text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Issued</th>
                  <th class="w-[12%] px-5 py-4 text-center text-[11px] font-bold uppercase tracking-[0.08em] text-slate-500">Action</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <tr v-if="paginatedStrikes.length === 0">
                  <td colspan="6" class="px-5 py-8 text-center text-sm text-slate-500">
                    No strikes match your search or filters.
                  </td>
                </tr>
                <tr
                  v-for="strike in paginatedStrikes"
                  :key="`${strikesTab}-${strike.id}`"
                  class="transition-colors duration-200 ease-out hover:bg-slate-50/80"
                >
                  <td class="px-5 py-5 max-w-0">
                    <span
                      class="block truncate text-sm font-bold text-slate-800"
                      :title="formatTriggerType(strike.trigger_type)"
                    >
                      {{ formatTriggerType(strike.trigger_type) }}
                    </span>
                  </td>
                  <td class="px-5 py-5 max-w-[150px] sm:max-w-[180px]">
                    <span
                      class="block truncate text-sm font-semibold text-slate-800 tabular-nums"
                      :title="strike.source_reference || undefined"
                    >
                      {{ strike.source_reference || "—" }}
                    </span>
                    <span
                      class="mt-0.5 block truncate text-xs text-slate-500"
                      :title="formatSourceModule(strike.source_module)"
                    >
                      {{ formatSourceModule(strike.source_module) }}
                    </span>
                  </td>
                  <td class="px-5 py-5 max-w-0">
                    <p class="block truncate text-sm text-slate-700" :title="strike.reason">{{ strike.reason }}</p>
                    <p
                      v-if="strike.resolution_note"
                      class="mt-0.5 block truncate text-xs text-slate-500"
                      :title="strike.resolution_note"
                    >
                      Resolution note: {{ strike.resolution_note }}
                    </p>
                  </td>
                  <td class="px-5 py-5 text-center">
                    <StatusBadge :status="strike.status" tier="low" />
                  </td>
                  <td class="px-5 py-5 text-sm whitespace-nowrap text-slate-600">
                    {{ formatMediumDate(strike.created_at) }}
                  </td>
                  <td class="px-5 py-5 text-center">
                    <ActionDropdownMenu
                      :actions="getStrikeActions(strike)"
                      align="end"
                    />
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <BasePagination
            v-if="filteredStrikes.length > PAGE_SIZE"
            v-model:page="strikesPage"
            :page-size="PAGE_SIZE"
            :total="filteredStrikes.length"
            label="strikes"
            class="mt-4 overflow-hidden rounded-xl border border-slate-200"
          />
      </section>
    </template>

    <!-- Penalty Settlement Modal (Reusing BasePaymentProofWizardModal) -->
    <PenaltySettlementModal
      :is-open="settlementModalOpen"
      :overdue-item="settlingItem"
      :channels="penaltyStore.paymentChannels"
      @close="closeSettleModal"
    />

    <PenaltyStrikeDetailsModal
      :is-open="!!viewingStrike"
      :strike="viewingStrike"
      @close="viewingStrike = null"
      @go-to-record="handleStrikeGoToRecord"
    />
  </div>
</template>
