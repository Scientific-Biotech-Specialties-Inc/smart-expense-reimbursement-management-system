<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from "vue";
import * as vueRouter from "vue-router";
import { useEmployeeOverviewStore } from "@/stores/employeeOverview";
import { useToast } from "@/composables/useToast";
import BaseKpiGrid from "@/components/base/BaseKpiGrid.vue";
import BaseUtilityToolbar from "@/components/base/BaseUtilityToolbar.vue";
import BasePagination from "@/components/base/BasePagination.vue";
import ActionDropdownMenu from "@/components/base/ActionDropdownMenu.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";
import SkeletonLoader from "@/components/base/SkeletonLoader.vue";
import EmployeeOverviewDetailsModal from "@/components/employees/EmployeeOverviewDetailsModal.vue";
import {
  FINANCIAL_PERIOD_OPTIONS,
  formatFinancialPeriodLabel,
  formatPhpAmount,
  parsePositiveIntParam,
} from "@/utils/penaltyFormatters";
import {
  Eye,
  ShieldAlert,
  ChevronUp,
  ChevronDown,
  ChevronsUpDown,
} from "lucide-vue-next";

const overviewStore = useEmployeeOverviewStore();
const { addToast } = useToast();

let route = null;
let router = null;
try {
  route =
    typeof vueRouter.useRoute === "function" ? vueRouter.useRoute() : null;
} catch {
  route = null;
}
try {
  router =
    typeof vueRouter.useRouter === "function" ? vueRouter.useRouter() : null;
} catch {
  router = null;
}

const STANDING_STATUSES = [
  "All",
  "Clear",
  "Penalized",
];

const STATUS_TO_STANDING = {
  All: "all",
  Clear: "clear",
  Penalized: "penalized",
};

const activeStandingStatus = ref("All");
const selectedDepartment = ref("all");
const selectedPeriod = ref("all");
const customDateFrom = ref("");
const customDateTo = ref("");
const searchQuery = ref("");

const sortKey = ref("");
const sortDirection = ref("desc");
const pageSize = 10;
const currentPage = ref(1);

const columns = [
  { key: "name", label: "Employee" },
  {
    key: "reimbursements_approved_total",
    label: "Reimbursements",
    align: "right",
  },
  {
    key: "cash_advances_disbursed_total",
    label: "Cash Advances",
    align: "right",
  },
  { key: "live_outstanding_balance", label: "Outstanding", align: "right" },
  { key: "liquidations_approved_total", label: "Liquidations", align: "right" },
  { key: "standing", label: "Standing", align: "center" },
  { key: "actions", sortKey: "user_id", label: "Actions", align: "center" },
];

const detailModalOpen = ref(false);
const viewingUserId = ref(null);

const standingFilter = computed(
  () => STATUS_TO_STANDING[activeStandingStatus.value] || "all",
);

const departments = computed(() => overviewStore.directory?.departments || []);

const dateRangeError = computed(() => {
  if (
    selectedPeriod.value === "custom" &&
    customDateFrom.value &&
    customDateTo.value &&
    customDateFrom.value > customDateTo.value
  ) {
    return "Start date must be on or before end date.";
  }
  return "";
});

const hasCustomDates = computed(() =>
  Boolean(customDateFrom.value || customDateTo.value),
);

const activePeriodLabel = computed(() =>
  formatFinancialPeriodLabel(
    selectedPeriod.value,
    customDateFrom.value,
    customDateTo.value,
  ),
);

const employees = computed(() => overviewStore.directory?.employees || []);

const totalEmployeesCount = computed(() =>
  Number(overviewStore.pagination?.total ?? employees.value.length),
);

const paginationFrom = computed(() => {
  if (totalEmployeesCount.value === 0) return 0;
  return Number(
    overviewStore.pagination?.from ||
      (currentPage.value - 1) * pageSize + 1,
  );
});

const paginationTo = computed(() => {
  if (totalEmployeesCount.value === 0) return 0;
  return Number(
    overviewStore.pagination?.to ||
      Math.min(
        (currentPage.value - 1) * pageSize + employees.value.length,
        totalEmployeesCount.value,
      ),
  );
});

let searchDebounceTimer = null;

function cancelPendingSearch() {
  if (searchDebounceTimer) {
    clearTimeout(searchDebounceTimer);
    searchDebounceTimer = null;
  }
}

onBeforeUnmount(() => {
  cancelPendingSearch();
});

function getActivePeriodPayload() {
  if (selectedPeriod.value !== "custom") {
    return { period: selectedPeriod.value, dateFrom: "", dateTo: "" };
  }
  if (dateRangeError.value) {
    return {
      period: overviewStore.directory?.period || "all",
      dateFrom: overviewStore.directory?.date_from || "",
      dateTo: overviewStore.directory?.date_to || "",
    };
  }
  return {
    period: "custom",
    dateFrom: customDateFrom.value,
    dateTo: customDateTo.value,
  };
}

function clearCustomDates() {
  customDateFrom.value = "";
  customDateTo.value = "";
}

watch(
  [activeStandingStatus, selectedDepartment, selectedPeriod, customDateFrom, customDateTo],
  ([, , nextPeriod, nextFrom, nextTo], [, , prevPeriod]) => {
    if (dateRangeError.value) return;
    if (nextPeriod === "custom" && prevPeriod !== "custom" && !nextFrom && !nextTo) {
      return;
    }

    cancelPendingSearch();
    currentPage.value = 1;
    loadDirectory(1);
    if (detailModalOpen.value && viewingUserId.value) {
      overviewStore
        .fetchEmployeeDetail(viewingUserId.value, getActivePeriodPayload())
        .catch((err) => {
          if (err?.status === 404) {
            closeEmployeeDetailModal();
            addToast({ type: "error", message: "Employee record not found." });
            return;
          }
          addToast({
            type: "error",
            message: err?.message || "Failed to refresh employee details.",
          });
        });
    }
  },
);

watch(searchQuery, () => {
  cancelPendingSearch();
  searchDebounceTimer = setTimeout(() => {
    searchDebounceTimer = null;
    currentPage.value = 1;
    loadDirectory(1);
  }, 250);
});

function toggleSort(column) {
  cancelPendingSearch();
  const key = column.sortKey || column.key;
  if (sortKey.value === key) {
    sortDirection.value = sortDirection.value === "asc" ? "desc" : "asc";
    currentPage.value = 1;
    loadDirectory(1);
    return;
  }
  sortKey.value = key;
  sortDirection.value = [
    "reimbursements_approved_total",
    "cash_advances_disbursed_total",
    "live_outstanding_balance",
    "liquidations_approved_total",
    "user_id",
  ].includes(key)
    ? "desc"
    : "asc";
  currentPage.value = 1;
  loadDirectory(1);
}

function onPageChange(page) {
  cancelPendingSearch();
  currentPage.value = page;
  loadDirectory(page);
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
  await Promise.all([loadDirectory(), handleInitialQueryDeepLink()]);
});

if (route) {
  watch(
    () => route.query?.user,
    (nextUser) => {
      if (nextUser === undefined || nextUser === null || nextUser === "") {
        if (detailModalOpen.value) {
          closeEmployeeDetailModal();
        }
        return;
      }
      const parsed = parsePositiveIntParam(nextUser);
      if (!parsed) {
        syncQueryParam("user", null);
        if (detailModalOpen.value) {
          closeEmployeeDetailModal();
        }
        return;
      }
      if (!detailModalOpen.value || viewingUserId.value !== parsed) {
        openEmployeeDetailModal(parsed);
      }
    },
  );
}

async function handleInitialQueryDeepLink() {
  if (!route?.query || !("user" in route.query)) return;
  const parsedUserId = parsePositiveIntParam(route.query.user);
  if (!parsedUserId) {
    syncQueryParam("user", null);
    return;
  }
  await openEmployeeDetailModal(parsedUserId);
}

async function loadDirectory(page = currentPage.value) {
  currentPage.value = page;
  const periodPayload = getActivePeriodPayload();
  await overviewStore
    .fetchDirectory({
      search: searchQuery.value.trim(),
      standing: standingFilter.value,
      department: selectedDepartment.value,
      period: periodPayload.period,
      dateFrom: periodPayload.dateFrom,
      dateTo: periodPayload.dateTo,
      page,
      perPage: pageSize,
      sortBy: sortKey.value,
      sortDir: sortDirection.value,
    })
    .then(() => {
      if (overviewStore.pagination?.currentPage) {
        currentPage.value = overviewStore.pagination.currentPage;
      }
    })
    .catch((err) => {
      addToast({
        type: "error",
        message: err?.message || "Failed to load employee overview.",
      });
    });
}

const kpis = computed(() => {
  const k = overviewStore.directory?.kpis || {};
  return [
    {
      key: "total-employees",
      label: "Total Employees",
      value: k.total_employees ?? 0,
      sub: `${k.penalized_count ?? 0} penalized`,
    },
    {
      key: "reimbursements",
      label: "Approved Reimbursements",
      value: formatPhpAmount(k.reimbursements_approved_total ?? 0),
      sub: `${k.reimbursements_approved_count ?? 0} approved · ${k.reimbursements_pending_count ?? 0} pending`,
      alternate: {
        label: "Total Requested Reimbursements",
        value: formatPhpAmount(k.reimbursements_pending_total ?? 0),
      },
    },
    {
      key: "cash-advances",
      label: "Disbursed Cash Advances",
      value: formatPhpAmount(k.cash_advances_disbursed_total ?? 0),
      sub: `${formatPhpAmount(k.live_outstanding_balance ?? 0)} live outstanding`,
      alternate: {
        label: "Total Requested Cash Advances",
        value: formatPhpAmount(k.cash_advances_pending_total ?? 0),
      },
    },
    {
      key: "liquidations",
      label: "Approved Liquidations",
      value: formatPhpAmount(k.liquidations_approved_total ?? 0),
      sub: `${k.liquidations_approved_count ?? 0} settled · ${formatPhpAmount(k.overdue_monetary_total ?? 0)} charges`,
      alternate: {
        label: "Total Unliquidated Liquidation Requests",
        value: formatPhpAmount(k.liquidations_pending_total ?? 0),
      },
    },
  ];
});

async function openEmployeeDetailModal(userId) {
  const parsedId = parsePositiveIntParam(userId);
  if (!parsedId) return;

  if (viewingUserId.value !== parsedId) {
    overviewStore.clearSelectedEmployeeDetail();
  }
  viewingUserId.value = parsedId;
  detailModalOpen.value = true;
  syncQueryParam("user", parsedId);

  try {
    await overviewStore.fetchEmployeeDetail(parsedId, getActivePeriodPayload());
  } catch (err) {
    if (err?.status === 404) {
      closeEmployeeDetailModal();
      addToast({ type: "error", message: "Employee record not found." });
      return;
    }
    addToast({
      type: "error",
      message: err?.message || "Failed to load employee details.",
    });
  }
}

function closeEmployeeDetailModal() {
  detailModalOpen.value = false;
  viewingUserId.value = null;
  overviewStore.clearSelectedEmployeeDetail();
  syncQueryParam("user", null);
}

function navigateToRecord(redirectPath) {
  if (!redirectPath) return;
  closeEmployeeDetailModal();
  if (router?.push) {
    router.push(redirectPath);
  }
}

function getEmployeeActions(row) {
  const userId = row.user_id ?? row.id;
  return [
    {
      label: "View",
      icon: Eye,
      handler: () => openEmployeeDetailModal(userId),
    },
    {
      label: "Open Penalty Breakdown",
      icon: ShieldAlert,
      handler: () => navigateToRecord(`/admin/penalties?user=${userId}`),
    },
  ];
}
</script>

<template>
  <div class="flex flex-col w-full gap-6 mx-auto font-sans max-w-7xl">
    <!-- Page Header -->
    <section
      class="flex flex-col gap-4 md:flex-row md:items-end md:justify-between"
    >
      <div class="min-w-0">
        <h1
          class="text-2xl font-bold leading-tight font-heading text-slate-800"
        >
          Employee Overview
        </h1>
        <p class="mt-1 text-sm text-slate-400">
          Inspect organization-wide employee reimbursements, cash advances,
          liquidations, live exposure, and compliance standings.
        </p>
      </div>
    </section>

    <!-- KPI Grid -->
    <BaseKpiGrid
      :kpis="kpis"
      grid-classes="grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4"
      :is-loading="
        overviewStore.isLoading && !overviewStore.directory.employees.length
      "
      :skeleton-count="4"
    />

    <!-- Standard Search & Filters Toolbar -->
    <BaseUtilityToolbar
      v-model:search="searchQuery"
      v-model:status-value="activeStandingStatus"
      :statuses="STANDING_STATUSES"
      search-placeholder="Search employees by name, email, department, or ID..."
    >
      <template #extra-filters>
        <div class="space-y-3">
          <div class="space-y-1.5">
            <label for="employee-dept-filter" class="input-label"
              >Department</label
            >
            <select
              id="employee-dept-filter"
              v-model="selectedDepartment"
              data-testid="department-filter-select"
              class="input py-2 text-xs"
            >
              <option value="all">All Departments</option>
              <option v-for="dept in departments" :key="dept" :value="dept">
                {{ dept }}
              </option>
            </select>
          </div>

          <div class="space-y-2">
            <div class="flex items-center justify-between gap-2">
              <p class="input-label !mb-0">Financial Period</p>
              <button
                v-if="selectedPeriod === 'custom'"
                type="button"
                data-testid="period-date-clear"
                :disabled="!hasCustomDates"
                class="text-[11px] font-semibold text-primary transition-colors duration-150 ease-out hover:text-primary/80 disabled:cursor-not-allowed disabled:text-slate-300"
                @click="clearCustomDates"
              >
                Clear
              </button>
            </div>
            <div
              role="radiogroup"
              aria-label="Financial period"
              class="grid grid-cols-2 gap-1 rounded-lg bg-slate-100 p-1"
            >
              <button
                v-for="opt in FINANCIAL_PERIOD_OPTIONS"
                :key="opt.value"
                type="button"
                role="radio"
                :aria-checked="selectedPeriod === opt.value"
                :data-testid="`period-filter-${opt.value}`"
                class="rounded-md px-2.5 py-1.5 text-xs font-semibold transition-colors duration-150 ease-out"
                :class="[
                  opt.value === 'custom' ? 'col-span-2' : '',
                  selectedPeriod === opt.value
                    ? 'bg-white text-primary shadow-xs'
                    : 'text-slate-600 hover:text-slate-800',
                ]"
                @click="selectedPeriod = opt.value"
              >
                {{ opt.label }}
              </button>
            </div>

            <Transition
              enter-active-class="transition-[opacity,transform] duration-150 ease-out motion-reduce:transition-none"
              enter-from-class="opacity-0 -translate-y-1"
              enter-to-class="opacity-100 translate-y-0"
              leave-active-class="transition-[opacity,transform] duration-100 ease-in motion-reduce:transition-none"
              leave-from-class="opacity-100 translate-y-0"
              leave-to-class="opacity-0 -translate-y-1"
            >
              <div
                v-if="selectedPeriod === 'custom'"
                class="space-y-1.5 rounded-lg bg-slate-50/80 p-2.5"
              >
                <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                  <div>
                    <label
                      for="employee-period-date-from"
                      class="mb-1 block text-[11px] font-semibold text-slate-500"
                    >
                      From
                    </label>
                    <input
                      id="employee-period-date-from"
                      v-model="customDateFrom"
                      type="date"
                      data-testid="period-date-from"
                      :aria-invalid="Boolean(dateRangeError)"
                      :aria-describedby="dateRangeError ? 'employee-period-range-error' : undefined"
                      class="input py-2 text-xs tabular-nums"
                      :class="dateRangeError ? 'border-rose-400 focus:border-rose-500 focus:ring-rose-200' : ''"
                    />
                  </div>
                  <div>
                    <label
                      for="employee-period-date-to"
                      class="mb-1 block text-[11px] font-semibold text-slate-500"
                    >
                      To
                    </label>
                    <input
                      id="employee-period-date-to"
                      v-model="customDateTo"
                      type="date"
                      data-testid="period-date-to"
                      :aria-invalid="Boolean(dateRangeError)"
                      :aria-describedby="dateRangeError ? 'employee-period-range-error' : undefined"
                      class="input py-2 text-xs tabular-nums"
                      :class="dateRangeError ? 'border-rose-400 focus:border-rose-500 focus:ring-rose-200' : ''"
                    />
                  </div>
                </div>
                <p class="min-h-[1rem] text-[11px] leading-tight">
                  <span
                    v-if="dateRangeError"
                    id="employee-period-range-error"
                    data-testid="period-date-range-error"
                    role="alert"
                    class="font-medium text-rose-600"
                  >
                    {{ dateRangeError }}
                  </span>
                  <span v-else class="text-slate-400">
                    Set the same date in both fields for a single day.
                  </span>
                </p>
              </div>
            </Transition>
          </div>
        </div>
      </template>
    </BaseUtilityToolbar>

    <!-- Employee Directory Table Card -->
    <section
      class="overflow-hidden bg-white border shadow-sm rounded-xl border-slate-200"
      aria-label="Employee Directory"
    >
      <div
        class="flex flex-col gap-1 px-5 py-4 bg-white border-b border-slate-200 sm:flex-row sm:items-center sm:justify-between"
      >
        <div>
          <h2
            class="text-base font-bold leading-tight font-heading text-slate-800"
          >
            Employee Financial & Compliance Directory
          </h2>
          <p class="mt-0.5 text-xs text-slate-400">
            Period: {{ activePeriodLabel }} · Live cash advance exposure and
            compliance standings
          </p>
        </div>
        <span class="kpi-label text-slate-400 tabular-nums">
          <template
            v-if="
              overviewStore.isLoading &&
              !overviewStore.directory.employees.length
            "
          >
            Loading...
          </template>
          <template v-else-if="totalEmployeesCount === 0">
            Showing 0 employees
          </template>
          <template v-else>
            Showing {{ paginationFrom }}-{{ paginationTo }} of {{ totalEmployeesCount }} employees
          </template>
        </span>
      </div>

      <div class="overflow-x-auto">
        <table class="w-full text-left border-collapse min-w-[980px]">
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
            <template
              v-if="
                overviewStore.isLoading &&
                !overviewStore.directory.employees.length
              "
            >
              <tr>
                <td :colspan="columns.length" class="p-5">
                  <SkeletonLoader variant="list" :rows="5" />
                </td>
              </tr>
            </template>

            <template v-else-if="employees.length === 0">
              <tr>
                <td
                  :colspan="columns.length"
                  class="px-5 py-8 text-sm text-center text-slate-500"
                >
                  No employees match the selected filters.
                </td>
              </tr>
            </template>

            <template v-else>
              <tr
                v-for="row in employees"
                :key="row.user_id ?? row.id"
                class="transition-colors duration-150 ease-out group whitespace-nowrap hover:bg-slate-50/80 cursor-pointer"
                @click="openEmployeeDetailModal(row.user_id ?? row.id)"
              >
                <td class="px-5 py-5 text-sm font-medium text-slate-800">
                  {{ row.name }}
                </td>

                <td class="px-5 py-5 text-right text-sm tabular-nums text-slate-700">
                  {{ formatPhpAmount(row.reimbursements_approved_total) }}
                </td>

                <td class="px-5 py-5 text-right text-sm tabular-nums text-slate-700">
                  {{ formatPhpAmount(row.cash_advances_disbursed_total) }}
                </td>

                <td class="px-5 py-5 text-right text-sm tabular-nums text-primary">
                  {{ formatPhpAmount(row.live_outstanding_balance) }}
                </td>

                <td class="px-5 py-5 text-right text-sm tabular-nums text-slate-700">
                  {{ formatPhpAmount(row.liquidations_approved_total) }}
                </td>

                <td class="px-5 py-5 text-center">
                  <StatusBadge
                    :status="row.standing || 'clear'"
                    tier="medium"
                  />
                </td>

                <td class="px-5 py-5 text-center" @click.stop>
                  <ActionDropdownMenu
                    :data-testid="`employee-actions-${row.user_id ?? row.id}`"
                    :actions="getEmployeeActions(row)"
                  />
                </td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>

      <BasePagination
        v-if="!overviewStore.isLoading && totalEmployeesCount > 0"
        :page="currentPage"
        :page-size="pageSize"
        :total="totalEmployeesCount"
        label="employees"
        @update:page="onPageChange"
      />
    </section>

    <!-- Employee Detail Modal (z-50) -->
    <EmployeeOverviewDetailsModal
      :is-open="detailModalOpen"
      :detail="overviewStore.selectedEmployeeDetail"
      :is-loading="overviewStore.isDetailLoading"
      :error="overviewStore.detailError"
      @close="closeEmployeeDetailModal"
      @navigate-record="navigateToRecord"
    />
  </div>
</template>
