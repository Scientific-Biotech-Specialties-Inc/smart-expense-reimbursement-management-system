<script setup>
import { ref, computed, watch, onMounted } from "vue";
import * as vueRouter from "vue-router";
import { usePenaltyStore } from "@/stores/penalty";
import { useToast } from "@/composables/useToast";
import BaseKpiGrid from "@/components/base/BaseKpiGrid.vue";
import BaseUtilityToolbar from "@/components/base/BaseUtilityToolbar.vue";
import BasePagination from "@/components/base/BasePagination.vue";
import ActionDropdownMenu from "@/components/base/ActionDropdownMenu.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";
import SkeletonLoader from "@/components/base/SkeletonLoader.vue";
import EmployeePenaltyDetailsModal from "@/components/penalties/EmployeePenaltyDetailsModal.vue";
import { formatPhpAmount, parsePositiveIntParam } from "@/utils/penaltyFormatters";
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

const STANDING_STATUSES = ["All", "Penalized", "Clear"];

const STATUS_TO_STANDING = {
  All: "all",
  Penalized: "penalized",
  Clear: "clear",
};

const activeStandingStatus = ref("All");
const overviewSearch = ref("");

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

watch(overviewSearch, () => {
  currentPage.value = 1;
});

watch(totalPages, (pages) => {
  if (currentPage.value > pages) currentPage.value = pages;
});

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

async function applyOverviewFilters() {
  await penaltyStore
    .fetchAdminOverview({
      standing: standingFilter.value,
    })
    .catch((err) => {
      addToast({ type: "error", message: err?.message || "Failed to filter standings." });
    });
}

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
      sub: "Daily PHP 50.00 ledger",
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
          Monitor employee unsigned-payout standings, auto-cleared strike history, and overdue monetary charges.
        </p>
      </div>
    </section>

    <!-- KPI Grid -->
    <BaseKpiGrid
      :kpis="kpis"
      grid-classes="grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4"
      :is-loading="penaltyStore.isAdminLoading && !penaltyStore.adminOverview.standings.length"
      :skeleton-count="4"
    />

    <!-- Standard Search & Filters Toolbar -->
    <BaseUtilityToolbar
      v-model:search="overviewSearch"
      v-model:status-value="activeStandingStatus"
      :statuses="STANDING_STATUSES"
      search-placeholder="Search employee, email, department, or standing..."
    />

    <!-- Standard Table Card -->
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

    <!-- EMPLOYEE PENALTY BREAKDOWN MODAL (z-50) -->
    <EmployeePenaltyDetailsModal
      :is-open="employeeModalOpen"
      :detail="penaltyStore.selectedEmployeeDetail"
      :is-loading="penaltyStore.isEmployeeDetailLoading"
      :error="penaltyStore.employeeDetailError"
      @close="closeEmployeeDetailModal"
      @navigate-record="navigateToRecord"
    />
  </div>
</template>
