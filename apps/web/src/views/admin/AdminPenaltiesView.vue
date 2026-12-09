<script setup>
import { ref, computed, watch, onMounted } from "vue";
import * as vueRouter from "vue-router";
import { usePenaltyStore } from "@/stores/penalty";
import { useToast } from "@/composables/useToast";
import BaseKpiGrid from "@/components/base/BaseKpiGrid.vue";
import BaseUtilityToolbar from "@/components/base/BaseUtilityToolbar.vue";
import BasePagination from "@/components/base/BasePagination.vue";
import BaseButton from "@/components/base/BaseButton.vue";
import ActionDropdownMenu from "@/components/base/ActionDropdownMenu.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";
import SkeletonLoader from "@/components/base/SkeletonLoader.vue";
import EmployeePenaltyDetailsModal from "@/components/penalties/EmployeePenaltyDetailsModal.vue";
import PenaltySettlementReviewModal from "@/components/penalties/PenaltySettlementReviewModal.vue";
import CompanyPaymentChannelsPanel from "@/components/penalties/CompanyPaymentChannelsPanel.vue";
import { formatPhpAmount, formatMediumDate, parsePositiveIntParam } from "@/utils/penaltyFormatters";
import {
  Eye,
  Users,
  ChevronUp,
  ChevronDown,
  ChevronsUpDown,
} from "lucide-vue-next";

const penaltyStore = usePenaltyStore();
const { addToast } = useToast();

let route = null;
let router = null;
try {
  route = typeof vueRouter.useRoute === "function" ? vueRouter.useRoute() : null;
} catch {
  route = null;
}
try {
  router = typeof vueRouter.useRouter === "function" ? vueRouter.useRouter() : null;
} catch {
  router = null;
}

const activeAdminTab = ref("standings"); // standings | settlements | channels
const STANDING_STATUSES = ["All", "Penalized", "Clear"];
const SETTLEMENT_STATUSES = ["All", "Pending Verification", "Verified", "Rejected"];

const STATUS_TO_STANDING = {
  All: "all",
  Penalized: "penalized",
  Clear: "clear",
};

const SETTLEMENT_STATUS_TO_API = {
  All: "all",
  "Pending Verification": "pending_verification",
  Verified: "verified",
  Rejected: "rejected",
};

const activeStandingStatus = ref("All");
const overviewSearch = ref("");

const activeSettlementStatus = ref("All");
const settlementSearch = ref("");
const reviewingSettlement = ref(null);
const reviewModalOpen = ref(false);

// Table sorting & pagination
const sortKey = ref("");
const sortDirection = ref("desc");
const pageSize = 10;
const currentPage = ref(1);

const columns = [
  { key: "name", label: "Employee" },
  { key: "active_strikes_count", label: "Active Strikes", align: "center" },
  { key: "standing", label: "Standing", align: "center" },
  { key: "total_strikes_count", label: "Total Strikes", align: "center" },
  { key: "overdue_monetary_total", label: "Overdue Charges", align: "right" },
  { key: "actions", sortKey: "user_id", label: "Actions", align: "center" },
];

// Employee Penalty Details Modal (z-50)
const employeeModalOpen = ref(false);
const viewingUserId = ref(null);

const standingFilter = computed(() => STATUS_TO_STANDING[activeStandingStatus.value] || "all");
const settlementApiFilter = computed(
  () => SETTLEMENT_STATUS_TO_API[activeSettlementStatus.value] || "all",
);

const searchedStandings = computed(() => {
  const rows = penaltyStore.adminOverview?.standings || [];
  const q = overviewSearch.value.trim().toLowerCase();
  if (!q) return rows;
  return rows.filter((row) =>
    [row.name, row.user_name, row.email, row.department, row.standing].some((value) =>
      String(value || "").toLowerCase().includes(q),
    ),
  );
});

const searchedSettlements = computed(() => {
  const rows = penaltyStore.adminSettlements || [];
  const q = settlementSearch.value.trim().toLowerCase();
  if (!q) return rows;
  return rows.filter((row) =>
    [
      row.settlement_reference,
      row.transfer_note_code,
      row.reference_number,
      row.payment_provider,
      row.user?.name,
      row.user?.email,
      row.cash_advance?.reference_no,
    ].some((value) => String(value || "").toLowerCase().includes(q)),
  );
});

function getSortValue(row, key) {
  if (key === "name") return String(row.name || row.user_name || "").toLowerCase();
  if (key === "standing") return String(row.standing || "clear").toLowerCase();
  if (key === "active_strikes_count") return Number(row.active_strikes_count ?? 0);
  if (key === "total_strikes_count") return Number(row.total_strikes_count ?? row.active_strikes_count ?? 0);
  if (key === "overdue_monetary_total") return Number(row.overdue_monetary_total ?? 0);
  if (key === "user_id" || key === "actions") return Number(row.user_id ?? row.id ?? 0);
  return String(row[key] ?? "").toLowerCase();
}

const sortedStandings = computed(() => {
  const rows = [...searchedStandings.value];
  if (!sortKey.value) return rows;

  return rows.sort((a, b) => {
    const aVal = getSortValue(a, sortKey.value);
    const bVal = getSortValue(b, sortKey.value);
    if (aVal === bVal) {
      return Number(a.user_id ?? a.id ?? 0) - Number(b.user_id ?? b.id ?? 0);
    }
    const cmp = aVal > bVal ? 1 : -1;
    return sortDirection.value === "asc" ? cmp : -cmp;
  });
});

const totalPages = computed(() =>
  Math.max(1, Math.ceil(sortedStandings.value.length / pageSize)),
);

const paginatedStandings = computed(() => {
  const start = (currentPage.value - 1) * pageSize;
  return sortedStandings.value.slice(start, start + pageSize);
});

watch(activeStandingStatus, () => {
  currentPage.value = 1;
  applyOverviewFilters();
});

watch(activeSettlementStatus, () => {
  if (activeAdminTab.value === "settlements") {
    loadSettlements();
  }
});

watch(overviewSearch, () => {
  currentPage.value = 1;
});

watch(totalPages, (pages) => {
  if (currentPage.value > pages) currentPage.value = pages;
});

function switchAdminTab(tab) {
  activeAdminTab.value = tab;
  if (tab === "settlements") {
    loadSettlements();
  }
}

function toggleSort(column) {
  const key = column.sortKey || column.key;
  if (sortKey.value === key) {
    sortDirection.value = sortDirection.value === "asc" ? "desc" : "asc";
    currentPage.value = 1;
    return;
  }
  sortKey.value = key;
  sortDirection.value = [
    "active_strikes_count",
    "total_strikes_count",
    "overdue_monetary_total",
    "user_id",
  ].includes(key)
    ? "desc"
    : "asc";
  currentPage.value = 1;
}

function isSorted(column) {
  return sortKey.value === (column.sortKey || column.key);
}

function syncQueryParam(key, value) {
  if (!router?.replace) return;
  const currentQuery = route?.query ? { ...route.query } : {};
  if (value === null || value === undefined || value === "") {
    if (!(key in currentQuery)) return;
    delete currentQuery[key];
  } else {
    if (String(currentQuery[key] ?? "") === String(value)) return;
    currentQuery[key] = String(value);
  }
  router.replace({ query: currentQuery }).catch?.(() => {});
}

onMounted(async () => {
  await loadAdminData();
  await handleInitialQueryDeepLinks();
});

async function handleInitialQueryDeepLinks() {
  if (!route?.query) return;

  if (route.query.tab === "settlements") {
    switchAdminTab("settlements");
  } else if (route.query.tab === "channels") {
    switchAdminTab("channels");
  }

  if ("user" in route.query) {
    const parsedUserId = parsePositiveIntParam(route.query.user);
    if (!parsedUserId) {
      syncQueryParam("user", null);
    } else {
      await openEmployeeDetailModal(parsedUserId);
    }
  }
}

async function loadAdminData() {
  await penaltyStore
    .fetchAdminOverview({
      standing: standingFilter.value,
    })
    .catch(() => {});
}

async function loadSettlements() {
  await penaltyStore
    .fetchAdminSettlements({
      status: settlementApiFilter.value,
    })
    .catch((err) => {
      addToast({ type: "error", message: err?.message || "Failed to load penalty settlements." });
    });
}

async function applyOverviewFilters() {
  await penaltyStore
    .fetchAdminOverview({
      standing: standingFilter.value,
    })
    .catch((err) => {
      addToast({ type: "error", message: err?.message || "Failed to filter standings." });
    });
}

const pendingSettlementsCount = computed(() =>
  Number(penaltyStore.adminOverview?.kpis?.pending_settlements_count ?? 0),
);

const kpis = computed(() => {
  const k = penaltyStore.adminOverview?.kpis || {};
  return [
    {
      label: "Penalized Employees",
      value: k.penalized_count ?? 0,
      sub: "1+ active strike hold",
    },
    {
      label: "Active Strikes",
      value: k.active_strikes_total ?? 0,
      sub: "Unsigned payouts > 3 days",
    },
    {
      label: "Auto-Cleared Strikes",
      value: k.auto_cleared_count ?? 0,
      sub: "Cleared upon signature",
    },
    {
      label: "Overdue Charges",
      value: formatPhpAmount(k.overdue_monetary_total ?? 0),
      sub: "Unsettled PHP 50.00/day ledger",
    },
  ];
});

async function openEmployeeDetailModal(userId) {
  const parsedId = parsePositiveIntParam(userId);
  if (!parsedId) return;

  viewingUserId.value = parsedId;
  employeeModalOpen.value = true;
  syncQueryParam("user", parsedId);

  try {
    await penaltyStore.fetchAdminEmployeeDetail(parsedId);
  } catch (err) {
    if (err?.status === 404) {
      closeEmployeeDetailModal();
      addToast({ type: "error", message: "Employee record not found." });
      return;
    }
    addToast({
      type: "error",
      message: err?.message || "Failed to load employee penalty breakdown.",
    });
  }
}

function closeEmployeeDetailModal() {
  employeeModalOpen.value = false;
  viewingUserId.value = null;
  penaltyStore.clearSelectedEmployeeDetail();
  syncQueryParam("user", null);
}

function openSettlementReviewModal(settlement) {
  reviewingSettlement.value = settlement;
  reviewModalOpen.value = true;
}

function closeSettlementReviewModal() {
  reviewModalOpen.value = false;
  reviewingSettlement.value = null;
}

async function handleSettlementUpdated() {
  await Promise.all([loadAdminData(), loadSettlements()]);
}

function navigateToRecord(redirectPath) {
  if (!redirectPath) return;
  closeEmployeeDetailModal();
  if (router?.push) {
    router.push(redirectPath);
  }
}

function getStandingActions(row) {
  const userId = row.user_id ?? row.id;
  return [
    {
      label: "View Details",
      icon: Eye,
      handler: () => openEmployeeDetailModal(userId),
    },
    {
      label: "View Financial Overview",
      icon: Users,
      handler: () => navigateToRecord(`/admin/employees?user=${userId}`),
    },
  ];
}
</script>

<template>
  <div class="flex flex-col w-full gap-6 mx-auto font-sans max-w-7xl">
    <!-- Page Header -->
    <section class="flex flex-col gap-4 md:flex-row md:items-end md:justify-between">
      <div class="min-w-0">
        <h1 class="text-2xl font-bold leading-tight font-heading text-slate-800">
          Penalty Management
        </h1>
        <p class="mt-1 text-sm text-slate-400">
          Monitor employee standings, verify penalty payment proofs, and configure SBSI receiving channels.
        </p>
      </div>

      <!-- View Switcher Tabs -->
      <div
        role="tablist"
        aria-label="Penalty management sections"
        class="inline-flex rounded-xl border border-slate-200 bg-white p-1 self-start"
      >
        <button
          type="button"
          role="tab"
          data-testid="admin-tab-standings"
          :aria-selected="activeAdminTab === 'standings'"
          class="px-3.5 py-2 text-xs font-semibold rounded-lg transition-colors duration-150 ease-out min-h-[38px]"
          :class="
            activeAdminTab === 'standings'
              ? 'bg-primary text-white'
              : 'text-slate-600 hover:text-slate-900'
          "
          @click="switchAdminTab('standings')"
        >
          Employee Standings
        </button>
        <button
          type="button"
          role="tab"
          data-testid="admin-tab-settlements"
          :aria-selected="activeAdminTab === 'settlements'"
          class="px-3.5 py-2 text-xs font-semibold rounded-lg transition-colors duration-150 ease-out inline-flex items-center gap-1.5 min-h-[38px]"
          :class="
            activeAdminTab === 'settlements'
              ? 'bg-primary text-white'
              : 'text-slate-600 hover:text-slate-900'
          "
          @click="switchAdminTab('settlements')"
        >
          <span>Overdue Settlements</span>
          <span
            v-if="pendingSettlementsCount > 0"
            class="px-1.5 py-0.5 text-[11px] font-bold rounded-full tabular-nums"
            :class="activeAdminTab === 'settlements' ? 'bg-white/20 text-white' : 'bg-amber-100 text-amber-800'"
          >
            {{ pendingSettlementsCount }}
          </span>
        </button>
        <button
          type="button"
          role="tab"
          data-testid="admin-tab-channels"
          :aria-selected="activeAdminTab === 'channels'"
          class="px-3.5 py-2 text-xs font-semibold rounded-lg transition-colors duration-150 ease-out min-h-[38px]"
          :class="
            activeAdminTab === 'channels'
              ? 'bg-primary text-white'
              : 'text-slate-600 hover:text-slate-900'
          "
          @click="switchAdminTab('channels')"
        >
          Payment Channels
        </button>
      </div>
    </section>

    <!-- KPI Grid -->
    <BaseKpiGrid
      :kpis="kpis"
      grid-classes="grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4"
      :is-loading="penaltyStore.isAdminLoading && !penaltyStore.adminOverview.standings.length"
      :skeleton-count="4"
    />

    <!-- TAB 1: Employee Standings -->
    <template v-if="activeAdminTab === 'standings'">
      <BaseUtilityToolbar
        v-model:search="overviewSearch"
        v-model:status-value="activeStandingStatus"
        :statuses="STANDING_STATUSES"
        search-placeholder="Search employee, email, department, or standing..."
      />

      <section
        class="overflow-hidden bg-white border shadow-sm rounded-xl border-slate-200"
        aria-label="Employee Standings"
      >
        <div
          class="flex flex-col gap-1 px-5 py-4 bg-white border-b border-slate-200 sm:flex-row sm:items-center sm:justify-between"
        >
          <div>
            <h2 class="text-base font-bold leading-tight font-heading text-slate-800">
              Employee Compliance Standings
            </h2>
            <p class="mt-0.5 text-xs text-slate-400">
              Strikes clear automatically when overdue payouts are signed
            </p>
          </div>
          <span class="kpi-label text-slate-400">
            <template v-if="penaltyStore.isAdminLoading && !penaltyStore.adminOverview.standings.length">
              Loading...
            </template>
            <template v-else>
              Showing {{ sortedStandings.length }} records
            </template>
          </span>
        </div>

        <div class="overflow-x-auto">
          <table class="w-full text-left border-collapse min-w-[820px]">
            <thead>
              <tr class="border-b border-slate-200 bg-slate-50">
                <th
                  v-for="column in columns"
                  :key="column.key"
                  class="px-5 py-4 text-[11px] font-bold uppercase tracking-[0.08em] leading-tight"
                  :class="[
                    column.align === 'right'
                      ? 'text-right'
                      : column.align === 'center'
                        ? 'text-center'
                        : 'text-left',
                    isSorted(column) ? 'text-accent' : 'text-slate-500',
                  ]"
                >
                  <button
                    type="button"
                    class="inline-flex items-center gap-1.5 transition-colors hover:text-accent"
                    :class="
                      column.align === 'right'
                        ? 'justify-end text-right'
                        : column.align === 'center'
                          ? 'justify-center text-center'
                          : 'justify-start text-left'
                    "
                    @click="toggleSort(column)"
                  >
                    <span class="leading-tight">{{ column.label }}</span>
                    <ChevronUp
                      v-if="isSorted(column) && sortDirection === 'asc'"
                      class="h-3.5 w-3.5 shrink-0"
                    />
                    <ChevronDown
                      v-else-if="isSorted(column)"
                      class="h-3.5 w-3.5 shrink-0"
                    />
                    <ChevronsUpDown
                      v-else
                      class="h-3.5 w-3.5 shrink-0 text-slate-300"
                    />
                  </button>
                </th>
              </tr>
            </thead>

            <tbody class="divide-y divide-slate-100">
              <template v-if="penaltyStore.isAdminLoading && !penaltyStore.adminOverview.standings.length">
                <tr>
                  <td :colspan="columns.length" class="p-5">
                    <SkeletonLoader variant="list" :rows="4" />
                  </td>
                </tr>
              </template>

              <template v-else-if="sortedStandings.length === 0">
                <tr>
                  <td
                    :colspan="columns.length"
                    class="px-5 py-8 text-sm text-center text-slate-500"
                  >
                    No employee standing records match the selected filters.
                  </td>
                </tr>
              </template>

              <template v-else>
                <tr
                  v-for="row in paginatedStandings"
                  :key="row.user_id ?? row.id"
                  class="transition-colors duration-200 ease-out group whitespace-nowrap hover:bg-slate-50/80"
                >
                  <td class="px-5 py-5">
                    <div class="text-sm font-medium text-slate-800">
                      {{ row.name || row.user_name || `User #${row.user_id ?? row.id}` }}
                    </div>
                    <div v-if="row.email" class="text-xs text-slate-400">
                      {{ row.email }}
                    </div>
                  </td>
                  <td class="px-5 py-5 text-center text-sm font-bold tabular-nums text-slate-800">
                    {{ row.active_strikes_count ?? 0 }}
                  </td>
                  <td class="px-5 py-5 text-center">
                    <StatusBadge :status="row.standing || 'clear'" tier="medium" />
                  </td>
                  <td class="px-5 py-5 text-center text-sm font-semibold text-slate-700 tabular-nums">
                    {{ row.total_strikes_count ?? row.active_strikes_count ?? 0 }}
                  </td>
                  <td class="px-5 py-5 text-right text-sm font-bold tabular-nums text-primary">
                    {{ formatPhpAmount(row.overdue_monetary_total ?? 0) }}
                  </td>
                  <td class="px-5 py-5 text-center">
                    <ActionDropdownMenu
                      :data-testid="`standing-actions-${row.user_id ?? row.id}`"
                      :actions="getStandingActions(row)"
                    />
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>

        <BasePagination
          v-if="!penaltyStore.isAdminLoading && sortedStandings.length > pageSize"
          v-model:page="currentPage"
          :page-size="pageSize"
          :total="sortedStandings.length"
          label="records"
        />
      </section>
    </template>

    <!-- TAB 2: Penalty Settlements Verification Queue -->
    <template v-else-if="activeAdminTab === 'settlements'">
      <BaseUtilityToolbar
        v-model:search="settlementSearch"
        v-model:status-value="activeSettlementStatus"
        :statuses="SETTLEMENT_STATUSES"
        search-placeholder="Search settlement ref, employee, reference #, or channel..."
      />

      <section class="overflow-hidden bg-white border shadow-sm rounded-xl border-slate-200">
        <div class="flex items-center justify-between px-5 py-4 border-b border-slate-200">
          <div>
            <h2 class="text-base font-bold text-slate-800">Overdue Settlement Verification Queue</h2>
            <p class="text-xs text-slate-500 mt-0.5">
              Inspect employee overdue payment proofs, metadata checks, and OCR matches before recording.
            </p>
          </div>
          <span class="text-xs text-slate-500 tabular-nums">
            {{ searchedSettlements.length }} records
          </span>
        </div>

        <div class="overflow-x-auto">
          <table data-testid="admin-settlements-table" class="w-full text-left border-collapse min-w-[880px]">
            <thead>
              <tr class="border-b border-slate-200 bg-slate-50 text-xs font-bold text-slate-500">
                <th class="px-5 py-3.5">Settlement Ref</th>
                <th class="px-5 py-3.5">Employee</th>
                <th class="px-5 py-3.5">Cash Advance</th>
                <th class="px-5 py-3.5">Channel / Ref #</th>
                <th class="px-5 py-3.5 text-right">Amount</th>
                <th class="px-5 py-3.5 text-center">OCR Match</th>
                <th class="px-5 py-3.5 text-center">Status</th>
                <th class="px-5 py-3.5 text-right">Action</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 text-sm">
              <tr v-if="penaltyStore.isAdminLoading && !searchedSettlements.length">
                <td colspan="8" class="p-5"><SkeletonLoader variant="list" :rows="4" /></td>
              </tr>
              <tr v-else-if="searchedSettlements.length === 0">
                <td colspan="8" class="px-5 py-8 text-center text-slate-500">
                  No penalty settlement submissions found.
                </td>
              </tr>
              <tr
                v-for="item in searchedSettlements"
                :key="item.id"
                class="hover:bg-slate-50/80 transition-colors"
              >
                <td class="px-5 py-4 font-semibold text-slate-800 tabular-nums">
                  <div>{{ item.settlement_reference }}</div>
                  <div class="text-xs font-normal text-slate-500">{{ formatMediumDate(item.created_at) }}</div>
                </td>
                <td class="px-5 py-4">
                  <div class="font-medium text-slate-800">{{ item.user?.name || `User #${item.user_id}` }}</div>
                  <div class="text-xs text-slate-400">{{ item.user?.email }}</div>
                </td>
                <td class="px-5 py-4 tabular-nums">
                  <div class="font-medium text-slate-800">{{ item.cash_advance?.reference_no || `CA-${item.cash_advance_id}` }}</div>
                  <div class="text-xs text-slate-500">{{ item.transfer_note_code }}</div>
                </td>
                <td class="px-5 py-4">
                  <div class="font-medium text-slate-800">{{ item.payment_provider }}</div>
                  <div class="text-xs text-slate-500 tabular-nums">{{ item.reference_number }}</div>
                </td>
                <td class="px-5 py-4 text-right font-bold text-primary tabular-nums">
                  {{ formatPhpAmount(item.amount_paid) }}
                </td>
                <td class="px-5 py-4 text-center">
                  <StatusBadge :status="item.content_match_status || 'pending'" tier="low" />
                </td>
                <td class="px-5 py-4 text-center">
                  <StatusBadge :status="item.status" tier="medium" />
                </td>
                <td class="px-5 py-4 text-right">
                  <BaseButton
                    :data-testid="`review-settlement-btn-${item.id}`"
                    variant="secondary"
                    size="sm"
                    @click="openSettlementReviewModal(item)"
                  >
                    <Eye class="w-3.5 h-3.5" aria-hidden="true" />
                    <span>Review</span>
                  </BaseButton>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
    </template>

    <!-- TAB 3: Company Payment Channels -->
    <template v-else>
      <CompanyPaymentChannelsPanel />
    </template>

    <!-- EMPLOYEE PENALTY BREAKDOWN MODAL (z-50) -->
    <EmployeePenaltyDetailsModal
      :is-open="employeeModalOpen"
      :detail="penaltyStore.selectedEmployeeDetail"
      :is-loading="penaltyStore.isEmployeeDetailLoading"
      :error="penaltyStore.employeeDetailError"
      @close="closeEmployeeDetailModal"
      @navigate-record="navigateToRecord"
    />

    <!-- FINANCE SETTLEMENT REVIEW MODAL (z-50) -->
    <PenaltySettlementReviewModal
      :is-open="reviewModalOpen"
      :settlement="reviewingSettlement"
      @close="closeSettlementReviewModal"
      @updated="handleSettlementUpdated"
    />
  </div>
</template>
