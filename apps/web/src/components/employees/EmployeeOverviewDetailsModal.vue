<script setup>
import { computed, ref, watch } from "vue";
import BaseModal from "@/components/base/BaseModal.vue";
import NotebookDividerTabs from "@/components/base/NotebookDividerTabs.vue";
import BaseUtilityToolbar from "@/components/base/BaseUtilityToolbar.vue";
import BasePagination from "@/components/base/BasePagination.vue";
import BaseAuditTrail from "@/components/base/BaseAuditTrail.vue";
import BaseButton from "@/components/base/BaseButton.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";
import SkeletonLoader from "@/components/base/SkeletonLoader.vue";
import ImagePreviewModal from "@/components/base/ImagePreviewModal.vue";
import { formatMediumDate, formatPhpAmount } from "@/utils/penaltyFormatters";
import { getInitials } from "@/utils/formatters";
import {
  AlertCircle,
  ArrowRight,
  ChevronDown,
  ChevronsUpDown,
  ChevronUp,
  FilePieChart,
  History,
  Receipt,
  Wallet,
  X,
  ZoomIn,
} from "lucide-vue-next";

const RMB_APPROVED = new Set(["approved", "granted", "paid"]);
const RMB_PENDING = new Set(["pending", "revise", "submitted"]);
const RMB_REJECTED = new Set(["rejected", "automatic-rejected", "final-rejected"]);
const CA_RELEASED = new Set([
  "disbursed",
  "signed",
  "under-review",
  "incomplete",
  "overdue",
  "liquidated",
  "settled",
]);
const CA_PENDING = new Set(["pending", "revise", "approved"]);
const CA_REJECTED = new Set(["rejected", "automatic-rejected", "final-rejected"]);
const LIQ_APPROVED = new Set(["approved", "liquidated"]);
const LIQ_PENDING = new Set(["pending", "revise", "processing"]);
const LIQ_REJECTED = new Set(["rejected", "automatic-rejected", "final-rejected"]);

const PERIOD_LABELS = {
  all: "All Time",
  month: "This Month",
  quarter: "This Quarter",
  year: "This Year",
};

const TAB_CONFIGS = {
  reimbursements: {
    title: "Reimbursements",
    prefix: "rmb",
    searchPlaceholder: "Search reference, description, client, or status...",
    emptyMessage: "No reimbursements recorded for this selection.",
    statuses: ["All", "Approved / Paid", "Pending / Revise", "Rejected"],
    columns: [
      { key: "reference_no", label: "Reference" },
      { key: "description", label: "Description" },
      { key: "date", label: "Date" },
      { key: "status", label: "Status", align: "center" },
      { key: "amount", label: "Amount", align: "right" },
      { key: "actions", label: "Actions", align: "center", sortable: false },
    ],
  },
  cash_advances: {
    title: "Cash Advances",
    prefix: "ca",
    searchPlaceholder: "Search reference, purpose, client, or status...",
    emptyMessage: "No cash advances recorded for this selection.",
    statuses: ["All", "Disbursed / Active", "Pending / Revise", "Rejected"],
    columns: [
      { key: "reference_no", label: "Reference" },
      { key: "purpose", label: "Purpose" },
      { key: "expected_liquidation_date", label: "Due Date" },
      { key: "status", label: "Status", align: "center" },
      { key: "amount", label: "Amount", align: "right" },
      { key: "outstanding_balance", label: "Outstanding", align: "right" },
      { key: "actions", label: "Actions", align: "center", sortable: false },
    ],
  },
  liquidations: {
    title: "Liquidations",
    prefix: "liq",
    searchPlaceholder: "Search liquidation ref, cash advance, purpose, or status...",
    emptyMessage: "No liquidations recorded for this selection.",
    statuses: ["All", "Approved / Settled", "Pending / Revise", "Rejected"],
    columns: [
      { key: "reference_no", label: "Liquidation" },
      { key: "cash_advance_reference", label: "Cash Advance" },
      { key: "created_at", label: "Submitted" },
      { key: "status", label: "Status", align: "center" },
      { key: "total_expense_amount", label: "Expenses", align: "right" },
      { key: "outstanding_balance", label: "Remaining", align: "right" },
      { key: "actions", label: "Actions", align: "center", sortable: false },
    ],
  },
};

const props = defineProps({
  isOpen: {
    type: Boolean,
    required: true,
  },
  detail: {
    type: Object,
    default: null,
  },
  isLoading: {
    type: Boolean,
    default: false,
  },
  error: {
    type: String,
    default: null,
  },
});

const emit = defineEmits(["close", "navigate-record"]);

const activeTab = ref("reimbursements");
const tableSearch = ref("");
const tableStatusFilter = ref("All");
const sortKey = ref("");
const sortDirection = ref("desc");
const currentPage = ref(1);
const pageSize = 10;
const avatarPreviewOpen = ref(false);
const avatarLoadError = ref(false);

watch(
  () => [props.isOpen, props.detail?.user?.id, props.detail?.user?.avatar_url],
  ([open], prev) => {
    avatarPreviewOpen.value = false;
    avatarLoadError.value = false;
    if (open && (!prev?.[0] || prev?.[1] !== props.detail?.user?.id)) {
      activeTab.value = "reimbursements";
      resetTableControls();
    }
  },
);

function openAvatarPreview() {
  if (!employee.value?.avatar_url || avatarLoadError.value) return;
  avatarPreviewOpen.value = true;
}

watch(activeTab, () => {
  resetTableControls();
});

watch([tableSearch, tableStatusFilter], () => {
  currentPage.value = 1;
});

function resetTableControls() {
  tableSearch.value = "";
  tableStatusFilter.value = "All";
  sortKey.value = "";
  sortDirection.value = "desc";
  currentPage.value = 1;
}

const employee = computed(() => props.detail?.user || null);
const financials = computed(() => props.detail?.financials || {});
const rmbStats = computed(() => financials.value.reimbursements || {});
const caStats = computed(() => financials.value.cash_advances || {});
const liqStats = computed(() => financials.value.liquidations || {});
const compliance = computed(() => props.detail?.compliance || {});
const periodLabel = computed(() => PERIOD_LABELS[props.detail?.period || "all"] || "All Time");

const reimbursements = computed(() =>
  Array.isArray(props.detail?.reimbursements) ? props.detail.reimbursements : [],
);
const cashAdvances = computed(() =>
  Array.isArray(props.detail?.cash_advances) ? props.detail.cash_advances : [],
);
const liquidations = computed(() =>
  Array.isArray(props.detail?.liquidations) ? props.detail.liquidations : [],
);
const activityTrail = computed(() =>
  Array.isArray(props.detail?.activity_trail) ? props.detail.activity_trail : [],
);

const activeTableConfig = computed(() => TAB_CONFIGS[activeTab.value] || null);

const rawTabRows = computed(() => {
  if (activeTab.value === "reimbursements") return reimbursements.value;
  if (activeTab.value === "cash_advances") return cashAdvances.value;
  if (activeTab.value === "liquidations") return liquidations.value;
  return [];
});

function matchesStatusFilter(row, tab, filterLabel) {
  if (!filterLabel || filterLabel === "All") return true;
  if (tab === "reimbursements") {
    if (filterLabel === "Approved / Paid") return RMB_APPROVED.has(row.status);
    if (filterLabel === "Pending / Revise") return RMB_PENDING.has(row.status);
    return RMB_REJECTED.has(row.status);
  }
  if (tab === "cash_advances") {
    if (filterLabel === "Disbursed / Active") return CA_RELEASED.has(row.status);
    if (filterLabel === "Pending / Revise") return CA_PENDING.has(row.status);
    return CA_REJECTED.has(row.status);
  }
  if (tab === "liquidations") {
    if (filterLabel === "Approved / Settled") return LIQ_APPROVED.has(row.status);
    if (filterLabel === "Pending / Revise") return LIQ_PENDING.has(row.status);
    return LIQ_REJECTED.has(row.status);
  }
  return true;
}

const filteredTabRows = computed(() => {
  const q = tableSearch.value.trim().toLowerCase();
  return rawTabRows.value.filter((row) => {
    if (!matchesStatusFilter(row, activeTab.value, tableStatusFilter.value)) {
      return false;
    }
    if (!q) return true;
    return [
      row.reference_no,
      row.description,
      row.purpose,
      row.client_name,
      row.cash_advance_reference,
      row.cash_advance_purpose,
      row.status,
      row.amount,
      row.total_expense_amount,
    ].some((val) => String(val ?? "").toLowerCase().includes(q));
  });
});

function getSortValue(row, key) {
  if (["amount", "outstanding_balance", "total_expense_amount"].includes(key)) {
    return Number(row[key] ?? 0);
  }
  if (key === "date") {
    return String(row.date || row.created_at || "");
  }
  return String(row[key] ?? "").toLowerCase();
}

const sortedTabRows = computed(() => {
  const rows = [...filteredTabRows.value];
  if (!sortKey.value) return rows;

  return rows.sort((a, b) => {
    const aVal = getSortValue(a, sortKey.value);
    const bVal = getSortValue(b, sortKey.value);
    if (aVal === bVal) return Number(b.id ?? 0) - Number(a.id ?? 0);
    const cmp = aVal > bVal ? 1 : -1;
    return sortDirection.value === "asc" ? cmp : -cmp;
  });
});

const totalPages = computed(() =>
  Math.max(1, Math.ceil(sortedTabRows.value.length / pageSize)),
);

const paginatedTabRows = computed(() => {
  const start = (currentPage.value - 1) * pageSize;
  return sortedTabRows.value.slice(start, start + pageSize);
});

watch(totalPages, (pages) => {
  if (currentPage.value > pages) currentPage.value = pages;
});

function toggleSort(column) {
  if (column.sortable === false) return;
  const key = column.sortKey || column.key;
  if (sortKey.value === key) {
    sortDirection.value = sortDirection.value === "asc" ? "desc" : "asc";
    currentPage.value = 1;
    return;
  }
  sortKey.value = key;
  sortDirection.value = ["amount", "outstanding_balance", "total_expense_amount", "date", "created_at", "expected_liquidation_date"].includes(key)
    ? "desc"
    : "asc";
  currentPage.value = 1;
}

function isSorted(column) {
  return sortKey.value === (column.sortKey || column.key);
}

const modalTabs = computed(() => [
  {
    key: "reimbursements",
    label: "Reimbursements",
    count: reimbursements.value.length,
    icon: Receipt,
    color: "sky",
  },
  {
    key: "cash_advances",
    label: "Cash Advances",
    count: cashAdvances.value.length,
    icon: Wallet,
    color: "violet",
  },
  {
    key: "liquidations",
    label: "Liquidations",
    count: liquidations.value.length,
    icon: FilePieChart,
    color: "emerald",
  },
  {
    key: "audit",
    label: "Activity Log",
    count: activityTrail.value.length,
    icon: History,
    color: "amber",
  },
]);

const activeSummaryCards = computed(() => {
  if (activeTab.value === "reimbursements") {
    const accruedTotal =
      rmbStats.value.accrued_total ??
      Number(rmbStats.value.approved_total ?? 0) + Number(rmbStats.value.pending_total ?? 0);
    const accruedCount =
      rmbStats.value.accrued_count ??
      Number(rmbStats.value.approved_count ?? 0) + Number(rmbStats.value.pending_count ?? 0);

    return [
      {
        key: "rmb-accrued",
        label: `Total Accrued (${periodLabel.value})`,
        value: formatPhpAmount(accruedTotal),
        subtext: `${accruedCount} non-rejected claims`,
      },
      {
        key: "rmb-approved",
        label: "Current Approved",
        value: formatPhpAmount(rmbStats.value.approved_total ?? 0),
        subtext: `${rmbStats.value.approved_count ?? 0} approved / paid`,
      },
      {
        key: "rmb-pending",
        label: "Current Pending",
        value: formatPhpAmount(rmbStats.value.pending_total ?? 0),
        subtext: `${rmbStats.value.pending_count ?? 0} pending / revise`,
      },
      {
        key: "rmb-rejected",
        label: "Current Rejected",
        value: formatPhpAmount(rmbStats.value.rejected_total ?? 0),
        subtext: `${rmbStats.value.rejected_count ?? 0} rejected`,
      },
    ];
  }

  if (activeTab.value === "cash_advances") {
    const pendingTotal =
      caStats.value.pending_review_total ?? caStats.value.pending_total ?? 0;
    const pendingCount =
      caStats.value.pending_review_count ?? caStats.value.pending_count ?? 0;

    return [
      {
        key: "ca-disbursed",
        label: `Total Disbursed (${periodLabel.value})`,
        value: formatPhpAmount(caStats.value.disbursed_total ?? 0),
        subtext: `Live outstanding: ${formatPhpAmount(caStats.value.live_outstanding_balance ?? 0)}`,
      },
      {
        key: "ca-approved",
        label: "Current Approved",
        value: formatPhpAmount(caStats.value.approved_total ?? 0),
        subtext: `${caStats.value.approved_count ?? 0} awaiting payout`,
      },
      {
        key: "ca-pending",
        label: "Current Pending",
        value: formatPhpAmount(pendingTotal),
        subtext: `${pendingCount} pending / revise`,
      },
      {
        key: "ca-rejected",
        label: "Current Rejected",
        value: formatPhpAmount(caStats.value.rejected_total ?? 0),
        subtext: `${caStats.value.rejected_count ?? 0} rejected`,
      },
    ];
  }

  if (activeTab.value === "liquidations") {
    return [
      {
        key: "liq-approved",
        label: `Total Liquidated (${periodLabel.value})`,
        value: formatPhpAmount(liqStats.value.approved_total ?? 0),
        subtext: `${liqStats.value.approved_count ?? 0} settled reports`,
      },
      {
        key: "liq-outstanding",
        label: "Live Outstanding CA",
        value: formatPhpAmount(caStats.value.live_outstanding_balance ?? 0),
        subtext: `${caStats.value.active_unliquidated_count ?? 0} open advances`,
      },
      {
        key: "liq-pending",
        label: "Current Pending",
        value: formatPhpAmount(liqStats.value.pending_total ?? 0),
        subtext: `${liqStats.value.pending_count ?? 0} pending / revise`,
      },
      {
        key: "liq-rejected",
        label: "Current Rejected",
        value: formatPhpAmount(liqStats.value.rejected_total ?? 0),
        subtext: `${liqStats.value.rejected_count ?? 0} rejected`,
      },
    ];
  }

  return [
    {
      key: "audit-events",
      label: "Total Logged Events",
      value: String(activityTrail.value.length),
      subtext: "Cross-module audit entries",
    },
    {
      key: "audit-strikes",
      label: "Active Strikes",
      value: `${compliance.value.active_strikes_count ?? 0}/${compliance.value.strike_limit ?? 3}`,
      subtext: `Total lifetime strikes: ${compliance.value.total_strikes_count ?? 0}`,
    },
    {
      key: "audit-charges",
      label: "Overdue Charges",
      value: formatPhpAmount(compliance.value.overdue_monetary_total ?? 0),
      subtext: `${compliance.value.overdue_monetary_count ?? 0} penalty entries`,
    },
    {
      key: "audit-appeals",
      label: "Pending Appeals",
      value: String(compliance.value.pending_appeals_count ?? 0),
      subtext: `Period: ${periodLabel.value}`,
    },
  ];
});

const employeeInitials = computed(() => getInitials(employee.value?.name) || "EM");

const formattedRole = computed(() => {
  const raw = employee.value?.role;
  if (!raw) return "--";
  return String(raw)
    .replace(/[-_]+/g, " ")
    .replace(/\b\w/g, (ch) => ch.toUpperCase());
});

function openCanonicalRecord(path) {
  if (!path) return;
  emit("navigate-record", path);
}
</script>

<template>
  <BaseModal
    :is-open="isOpen"
    max-width-class="max-w-5xl"
    content-class="w-[calc(100vw-1.5rem)] sm:w-full"
    z-index-class="z-50"
    title="Employee Financial Overview"
    description="Inspect employee reimbursements, cash advances, liquidations, compliance standing, and activity trail."
    @close="emit('close')"
  >
    <div class="flex max-h-[88vh] flex-col font-sans text-slate-800">
      <!-- Header -->
      <div
        data-testid="modal-header"
        class="flex items-center justify-between gap-4 border-b border-slate-200 px-6 py-4 shrink-0"
      >
        <div class="flex min-w-0 items-center gap-3.5">
          <button
            v-if="employee?.avatar_url && !avatarLoadError"
            type="button"
            data-testid="avatar-preview-trigger"
            :aria-label="`View profile photo for ${employee.name || 'employee'}`"
            title="View profile photo"
            class="group relative h-11 w-11 shrink-0 overflow-hidden rounded-full border border-slate-200 transition-shadow duration-150 ease-out hover:ring-2 hover:ring-primary/30 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 cursor-pointer"
            @click="openAvatarPreview"
          >
            <img
              :src="employee.avatar_url"
              :alt="employee.name"
              class="h-full w-full object-cover"
              @error="avatarLoadError = true"
            />
            <span
              class="pointer-events-none absolute inset-0 flex items-center justify-center bg-slate-950/35 text-white opacity-0 transition-opacity duration-150 ease-out group-hover:opacity-100"
              aria-hidden="true"
            >
              <ZoomIn class="h-4 w-4" />
            </span>
          </button>
          <div
            v-else
            class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-slate-100 text-sm font-bold text-slate-700"
            aria-hidden="true"
          >
            {{ employeeInitials }}
          </div>
          <div class="min-w-0">
            <h2 class="truncate text-lg font-bold leading-tight text-slate-900">
              {{ employee?.name || "Employee Overview" }}
            </h2>
          </div>
        </div>

        <button
          type="button"
          aria-label="Close modal"
          class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-slate-500 transition-colors duration-150 ease-out hover:bg-slate-100 hover:text-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
          @click="emit('close')"
        >
          <X class="h-4 w-4" aria-hidden="true" />
        </button>
      </div>

      <!-- Top-Right Horizontal Divider Tabs (pinned directly below header border) -->
      <div
        v-if="detail && !isLoading && !error"
        class="relative z-30 -mt-px flex shrink-0 justify-end px-6"
      >
        <div class="min-w-0 max-w-full">
          <NotebookDividerTabs v-model="activeTab" :tabs="modalTabs" id-prefix="overview" />
        </div>
      </div>

      <!-- Scrollable Body -->
      <div class="flex-1 overflow-y-auto px-6 py-5 space-y-5 min-h-[340px]">
        <!-- Loading State -->
        <div v-if="isLoading" class="space-y-4">
          <SkeletonLoader variant="list" :rows="5" />
        </div>

        <!-- Error State -->
        <div
          v-else-if="error"
          role="alert"
          class="flex items-start gap-2.5 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800"
        >
          <AlertCircle class="mt-0.5 h-4 w-4 shrink-0 text-red-600" aria-hidden="true" />
          <span>{{ error }}</span>
        </div>

        <!-- Loaded Detail -->
        <template v-else-if="detail">
          <!-- Per-Tab Summary / KPI Cards -->
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div
              v-for="card in activeSummaryCards"
              :key="card.key"
              data-testid="employee-summary-card"
              class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs"
            >
              <p class="text-xs font-medium text-slate-500">
                {{ card.label }}
              </p>
              <p class="mt-1 text-xl font-bold tabular-nums text-slate-900">
                {{ card.value }}
              </p>
              <p class="mt-1.5 text-xs text-slate-500 tabular-nums">
                {{ card.subtext }}
              </p>
            </div>
          </div>

          <!-- Summary Section (Always Visible) -->
          <section
            data-testid="modal-summary-section"
            class="rounded-2xl border border-slate-200 bg-slate-50/60 p-4 sm:p-5 space-y-4"
          >
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">
              Employee Summary
            </h3>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3">
              <div>
                <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">
                  Employee ID
                </p>
                <p class="text-sm font-medium text-slate-700 tabular-nums">
                  {{ employee?.employee_id || "--" }}
                </p>
              </div>

              <div>
                <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">
                  Email Address
                </p>
                <p class="text-sm text-slate-700 break-all">
                  {{ employee?.email || "--" }}
                </p>
              </div>

              <div>
                <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">
                  Department
                </p>
                <p class="text-sm text-slate-700">
                  {{ employee?.department || "--" }}
                </p>
              </div>

              <div>
                <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">
                  Role
                </p>
                <p class="text-sm text-slate-700">
                  {{ formattedRole }}
                </p>
              </div>

              <div>
                <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">
                  Grade
                </p>
                <p class="text-sm text-slate-700">
                  {{ employee?.grade || "--" }}
                </p>
              </div>

              <div>
                <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">
                  Last Login
                </p>
                <p class="text-sm text-slate-700 tabular-nums">
                  {{ employee?.last_login_at ? formatMediumDate(employee.last_login_at) : "Never" }}
                </p>
              </div>
            </div>

            <div class="border-t border-slate-200/80 pt-3.5 space-y-2">
              <div class="flex items-center justify-between text-sm">
                <span class="text-slate-500">Compliance Standing</span>
                <StatusBadge :status="compliance.standing || 'clear'" tier="medium" />
              </div>
              <div class="flex items-center justify-between text-sm">
                <span class="text-slate-500">Active Strikes</span>
                <span class="font-medium text-slate-800 tabular-nums">
                  {{ compliance.active_strikes_count ?? 0 }}/{{ compliance.strike_limit ?? 3 }}
                  <span
                    v-if="(compliance.pending_appeals_count ?? 0) > 0"
                    class="ml-1.5 text-xs font-semibold text-amber-700"
                  >
                    (Pending appeal)
                  </span>
                </span>
              </div>
              <div class="flex items-center justify-between text-sm pt-1 border-t border-slate-200/60">
                <span class="font-semibold text-slate-700">Overdue Charges</span>
                <span
                  class="font-bold tabular-nums"
                  :class="(compliance.overdue_monetary_total ?? 0) > 0 ? 'text-rose-600' : 'text-slate-900'"
                >
                  {{ formatPhpAmount(compliance.overdue_monetary_total ?? 0) }}
                </span>
              </div>
            </div>
          </section>

          <div
            role="tabpanel"
            :id="`overview-panel-${activeTab}`"
            :aria-labelledby="`overview-tab-${activeTab}`"
          >
          <!-- TABS 1–3: STANDARD SERMS SEARCH, FILTER TOOLBAR & TABLE CARD -->
          <div v-if="activeTableConfig" class="space-y-3 pt-1">
            <div data-testid="modal-records-toolbar">
              <BaseUtilityToolbar
                v-model:search="tableSearch"
                v-model:status-value="tableStatusFilter"
                :statuses="activeTableConfig.statuses"
                :search-placeholder="activeTableConfig.searchPlaceholder"
              />
            </div>

            <section
              class="overflow-hidden bg-white border shadow-sm rounded-xl border-slate-200"
              :aria-label="activeTableConfig.title"
            >
              <div
                class="flex flex-col gap-1 px-5 py-4 bg-white border-b border-slate-200 sm:flex-row sm:items-center sm:justify-between"
              >
                <div>
                  <h3 class="text-base font-bold leading-tight font-heading text-slate-800">
                    {{ activeTableConfig.title }}
                  </h3>
                  <p class="mt-0.5 text-xs text-slate-400">
                    Period: {{ periodLabel }}
                  </p>
                </div>
                <span class="kpi-label text-slate-400 tabular-nums">
                  Showing {{ sortedTabRows.length }} of {{ rawTabRows.length }} records
                </span>
              </div>

              <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse min-w-[700px]">
                  <thead>
                    <tr class="border-b border-slate-200 bg-slate-50">
                      <th
                        v-for="column in activeTableConfig.columns"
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
                          v-if="column.sortable !== false"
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
                        <span v-else class="leading-tight">{{ column.label }}</span>
                      </th>
                    </tr>
                  </thead>

                  <tbody class="divide-y divide-slate-100">
                    <tr v-if="paginatedTabRows.length === 0">
                      <td
                        :colspan="activeTableConfig.columns.length"
                        class="px-5 py-10 text-sm font-semibold text-center text-slate-400"
                      >
                        {{ activeTableConfig.emptyMessage }}
                      </td>
                    </tr>

                    <template v-else>
                      <tr
                        v-for="item in paginatedTabRows"
                        :key="item.id"
                        class="transition-colors duration-150 ease-out whitespace-nowrap hover:bg-slate-50/80"
                      >
                        <!-- Col 1: Reference -->
                        <td class="px-5 py-4 text-sm font-semibold text-slate-800 tabular-nums">
                          {{ item.reference_no }}
                        </td>

                        <!-- Col 2: Description / Purpose / Cash Advance -->
                        <td class="px-5 py-4 text-sm text-slate-700 max-w-[230px] truncate">
                          <template v-if="activeTab === 'reimbursements'">
                            <span>{{ item.description || "Reimbursement claim" }}</span>
                            <span v-if="item.client_name" class="block text-xs text-slate-400 truncate">
                              {{ item.client_name }}
                            </span>
                          </template>
                          <template v-else-if="activeTab === 'cash_advances'">
                            <span>{{ item.purpose || "Cash Advance" }}</span>
                            <span v-if="item.client_name" class="block text-xs text-slate-400 truncate">
                              {{ item.client_name }}
                            </span>
                          </template>
                          <template v-else>
                            <span class="font-medium tabular-nums">{{ item.cash_advance_reference }}</span>
                            <span v-if="item.cash_advance_purpose" class="block text-xs text-slate-400 truncate">
                              {{ item.cash_advance_purpose }}
                            </span>
                          </template>
                        </td>

                        <!-- Col 3: Date / Due Date / Submitted -->
                        <td class="px-5 py-4 text-sm text-slate-600 tabular-nums">
                          <template v-if="activeTab === 'reimbursements'">
                            {{ formatMediumDate(item.date || item.created_at) }}
                          </template>
                          <template v-else-if="activeTab === 'cash_advances'">
                            {{ formatMediumDate(item.expected_liquidation_date) }}
                          </template>
                          <template v-else>
                            {{ formatMediumDate(item.created_at) }}
                          </template>
                        </td>

                        <!-- Col 4: Status -->
                        <td class="px-5 py-4 text-center">
                          <StatusBadge :status="item.status" tier="medium" />
                        </td>

                        <!-- Col 5: Amount / Expenses -->
                        <td class="px-5 py-4 text-right text-sm font-bold text-slate-900 tabular-nums">
                          {{
                            formatPhpAmount(
                              activeTab === "liquidations"
                                ? item.total_expense_amount
                                : item.amount,
                            )
                          }}
                        </td>

                        <!-- Col 6 (CA & Liquidations only): Outstanding / Remaining -->
                        <td
                          v-if="activeTab !== 'reimbursements'"
                          class="px-5 py-4 text-right text-sm font-bold text-primary tabular-nums"
                        >
                          {{ formatPhpAmount(item.outstanding_balance) }}
                        </td>

                        <!-- Final Col: Actions -->
                        <td class="px-5 py-4 text-center">
                          <BaseButton
                            :data-testid="`${activeTableConfig.prefix}-open-${item.id}`"
                            size="sm"
                            variant="secondary"
                            @click="openCanonicalRecord(item.redirect_path)"
                          >
                            <span>Open</span>
                            <ArrowRight class="h-3.5 w-3.5" aria-hidden="true" />
                          </BaseButton>
                        </td>
                      </tr>
                    </template>
                  </tbody>
                </table>
              </div>

              <BasePagination
                v-if="sortedTabRows.length > 0"
                v-model:page="currentPage"
                :page-size="pageSize"
                :total="sortedTabRows.length"
                label="records"
              />
            </section>
          </div>

          <!-- TAB 4: ACTIVITY LOG -->
          <div v-else-if="activeTab === 'audit'">
            <BaseAuditTrail
              :trail="activityTrail"
              :entity-title="`${employee?.name || 'Employee'} - Employee Overview`"
              :show-domain-badge="true"
              :cap="6"
            />
          </div>
          </div>
        </template>
      </div>

      <!-- Footer -->
      <div class="flex flex-wrap items-center justify-end gap-3 border-t border-slate-200 px-6 py-4 shrink-0">
        <BaseButton variant="secondary" @click="emit('close')">
          Close
        </BaseButton>
      </div>
    </div>
  </BaseModal>

  <ImagePreviewModal
    v-if="employee?.avatar_url && !avatarLoadError"
    v-model="avatarPreviewOpen"
    :src="employee.avatar_url"
    :alt="employee.name ? `${employee.name} profile photo` : 'Employee profile photo'"
    :title="employee.name ? `${employee.name} - Profile Photo` : 'Profile Photo'"
    z-index-class="z-[110]"
  />
</template>
