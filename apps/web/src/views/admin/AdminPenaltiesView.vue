<script setup>
import { ref, computed, watch, onMounted } from "vue";
import * as vueRouter from "vue-router";
import { useAuthStore } from "@/stores/auth";
import { usePenaltyStore } from "@/stores/penalty";
import { useToast } from "@/composables/useToast";
import BaseKpiGrid from "@/components/base/BaseKpiGrid.vue";
import BaseUtilityToolbar from "@/components/base/BaseUtilityToolbar.vue";
import BasePagination from "@/components/base/BasePagination.vue";
import BaseButton from "@/components/base/BaseButton.vue";
import BaseModal from "@/components/base/BaseModal.vue";
import ActionDropdownMenu from "@/components/base/ActionDropdownMenu.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";
import SkeletonLoader from "@/components/base/SkeletonLoader.vue";
import EmployeePenaltyDetailsModal from "@/components/penalties/EmployeePenaltyDetailsModal.vue";
import {
  formatPhpAmount,
  formatMediumDate,
  sanitizeAttachmentUrl,
  isPdfAttachment,
  isSelfPenaltyRecord,
  parsePositiveIntParam,
} from "@/utils/penaltyFormatters";
import {
  Eye,
  ExternalLink,
  AlertCircle,
  X,
  FileCheck,
  Users,
  ChevronUp,
  ChevronDown,
  ChevronsUpDown,
} from "lucide-vue-next";

const auth = useAuthStore();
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

const STANDING_STATUSES = [
  "All",
  "Pending Appeals",
  "Penalized",
  "Warning",
  "Clear",
];

const STATUS_TO_STANDING = {
  All: "all",
  "Pending Appeals": "pending_appeal",
  Penalized: "penalized",
  Warning: "warning",
  Clear: "clear",
};

const activeStandingStatus = ref("All");
const overviewSearch = ref("");

// Table sorting & pagination (matching CashAdvanceTable / LiquidationTable)
const sortKey = ref("");
const sortDirection = ref("desc");
const pageSize = 10;
const currentPage = ref(1);

const columns = [
  { key: "name", label: "Employee" },
  { key: "active_strikes_count", label: "Active Strikes", align: "center" },
  { key: "standing", label: "Standing", align: "center" },
  { key: "appeal", label: "Appeal", align: "center" },
  { key: "current_cycle", label: "Cycle", align: "center" },
  { key: "total_strikes_count", label: "Total Strikes", align: "center" },
  { key: "overdue_monetary_total", label: "Overdue Charges", align: "right" },
  { key: "actions", sortKey: "user_id", label: "Actions", align: "center" },
];

// Review Appeal Modal (z-[60] so it layers cleanly over EmployeePenaltyDetailsModal)
const reviewModalOpen = ref(false);
const selectedAppeal = ref(null);
const reviewComment = ref("");
const reviewCommentError = ref("");

// Employee Penalty Details Modal (z-50)
const employeeModalOpen = ref(false);
const viewingUserId = ref(null);

const standingFilter = computed(() => STATUS_TO_STANDING[activeStandingStatus.value] || "all");

const searchedStandings = computed(() => {
  const rows = penaltyStore.adminOverview?.standings || [];
  const q = overviewSearch.value.trim().toLowerCase();
  if (!q) return rows;
  return rows.filter((row) =>
    [
      row.name,
      row.user_name,
      row.email,
      row.department,
      row.standing,
      row.pending_appeal ? "pending" : "",
    ].some((value) => String(value || "").toLowerCase().includes(q)),
  );
});

function getSortValue(row, key) {
  if (key === "name") return String(row.name || row.user_name || "").toLowerCase();
  if (key === "standing") return String(row.standing || "clear").toLowerCase();
  if (key === "appeal") return row.pending_appeal ? 1 : 0;
  if (key === "active_strikes_count") return Number(row.active_strikes_count ?? 0);
  if (key === "current_cycle") return Number(row.current_cycle ?? 1);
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
    "appeal",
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

  if ("appeal" in route.query) {
    const parsedAppealId = parsePositiveIntParam(route.query.appeal);
    if (!parsedAppealId) {
      syncQueryParam("appeal", null);
      return;
    }
    const found = (penaltyStore.adminOverview.pending_appeals || []).find(
      (a) => Number(a.id) === parsedAppealId,
    );
    syncQueryParam("appeal", null);
    if (found) {
      openReviewModal(found);
    } else {
      addToast({
        type: "info",
        message: "This appeal has already been reviewed or could not be found.",
      });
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
      sub: "Submission hold active",
    },
    {
      label: "Pending Appeals",
      value: k.pending_appeals_count ?? 0,
      sub: "Awaiting admin review",
    },
    {
      label: "Employees in Warning",
      value: k.warning_count ?? 0,
      sub: "1 to 2 active strikes",
    },
    {
      label: "Resolved Cycles",
      value: k.resolved_cycles_count ?? 0,
      sub: "Approved or reset",
    },
  ];
});

function isSelfAppeal(appeal) {
  return isSelfPenaltyRecord(appeal, auth.user?.id);
}

const safeSelectedAppealUrl = computed(() =>
  sanitizeAttachmentUrl(selectedAppeal.value?.letter_url),
);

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

function openReviewModal(appeal) {
  selectedAppeal.value = appeal;
  reviewComment.value = "";
  reviewCommentError.value = "";
  reviewModalOpen.value = true;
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
    {
      label: "Review Pending Appeal",
      icon: FileCheck,
      visible: Boolean(row.pending_appeal),
      handler: () =>
        openReviewModal({
          ...row.pending_appeal,
          user: row.pending_appeal?.user || {
            id: userId,
            name: row.name || row.user_name,
            email: row.email,
          },
        }),
    },
  ];
}

async function submitReview(decision) {
  if (!selectedAppeal.value || penaltyStore.isSubmitting) return;
  reviewCommentError.value = "";

  const trimmed = reviewComment.value.trim();
  if (decision === "reject" && !trimmed) {
    reviewCommentError.value = "A rejection comment is required before returning this appeal.";
    return;
  }

  try {
    await penaltyStore.reviewAppeal(selectedAppeal.value.id, {
      decision,
      comment: trimmed,
    });
    reviewModalOpen.value = false;
    addToast({
      type: "success",
      message:
        decision === "approve"
          ? "Appeal approved and employee strikes reset to 0/3."
          : "Appeal rejected with feedback sent to the employee.",
    });
    await loadAdminData();
    if (employeeModalOpen.value && viewingUserId.value) {
      await penaltyStore.fetchAdminEmployeeDetail(viewingUserId.value).catch(() => {});
    }
  } catch (err) {
    const msg = err?.message || "Unable to submit appeal review.";
    if (err?.status === 409) {
      reviewModalOpen.value = false;
      addToast({ type: "warning", message: msg });
      await loadAdminData();
      if (employeeModalOpen.value && viewingUserId.value) {
        await penaltyStore.fetchAdminEmployeeDetail(viewingUserId.value).catch(() => {});
      }
      return;
    }
    reviewCommentError.value = msg;
    addToast({ type: "error", message: reviewCommentError.value });
  }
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
          Monitor employee compliance standings, review pending appeal letters, and inspect full penalty breakdowns.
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

    <!-- Standard Table Card (matching Reimbursement, Cash Advance & Liquidation tables) -->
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
            Administrative compliance and penalty queue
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
        <table class="w-full text-left border-collapse min-w-[960px]">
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
                  {{ row.active_strikes_count ?? 0 }}/3
                </td>
                <td class="px-5 py-5 text-center">
                  <StatusBadge :status="row.standing || 'clear'" tier="medium" />
                </td>
                <td class="px-5 py-5 text-center">
                  <StatusBadge
                    v-if="row.pending_appeal"
                    status="pending"
                    tier="medium"
                  />
                  <span v-else class="text-sm text-slate-400">—</span>
                </td>
                <td class="px-5 py-5 text-center text-sm text-slate-500 tabular-nums">
                  {{ row.current_cycle ?? 1 }}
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
                    :show-indicator="Boolean(row.pending_appeal) && !isSelfAppeal(row.pending_appeal)"
                    indicator-label="Pending appeal awaiting review"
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

    <!-- MODAL 1: EMPLOYEE PENALTY BREAKDOWN (z-50) -->
    <EmployeePenaltyDetailsModal
      :is-open="employeeModalOpen"
      :detail="penaltyStore.selectedEmployeeDetail"
      :is-loading="penaltyStore.isEmployeeDetailLoading"
      :error="penaltyStore.employeeDetailError"
      :current-admin-id="auth.user?.id"
      @close="closeEmployeeDetailModal"
      @review-appeal="openReviewModal"
      @navigate-record="navigateToRecord"
    />

    <!-- MODAL 2: REVIEW APPEAL LETTER (z-[60] stacked above breakdown modal) -->
    <BaseModal
      :is-open="reviewModalOpen"
      max-width-class="max-w-2xl"
      content-class="w-[calc(100vw-1.5rem)] sm:w-full"
      z-index-class="z-[60]"
      title="Review Compliance Appeal Letter"
      description="Inspect the submitted letter and approve or reject the employee appeal."
      @close="reviewModalOpen = false"
    >
      <div v-if="selectedAppeal" class="flex max-h-[88vh] flex-col font-sans">
        <!-- Pinned Header -->
        <div class="flex items-start justify-between gap-3 border-b border-slate-200 px-5 py-4 sm:px-6 shrink-0">
          <div class="min-w-0">
            <h3 class="text-base sm:text-lg font-bold leading-tight text-slate-800">
              Compliance Appeal Letter Review
            </h3>
            <p class="mt-0.5 flex flex-wrap items-center gap-x-1.5 gap-y-0.5 text-xs sm:text-sm text-slate-500">
              <span class="truncate">{{ selectedAppeal.user?.name || selectedAppeal.user_name || `User #${selectedAppeal.user_id}` }}</span>
              <span aria-hidden="true">|</span>
              <span>Submitted {{ formatMediumDate(selectedAppeal.created_at) }}</span>
              <span aria-hidden="true">|</span>
              <span class="tabular-nums">Cycle {{ selectedAppeal.cycle_number }}</span>
            </p>
          </div>
          <button
            type="button"
            aria-label="Close modal"
            class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-slate-500 transition-colors duration-150 ease-out hover:bg-slate-100 hover:text-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
            @click="reviewModalOpen = false"
          >
            <X class="h-4 w-4" />
          </button>
        </div>

        <!-- Scrollable Body -->
        <div class="flex-1 overflow-y-auto px-5 py-4 sm:px-6 sm:py-5 space-y-4 sm:space-y-5">
          <div class="rounded-lg bg-slate-50 p-3.5 sm:p-4 text-sm text-slate-700 leading-relaxed break-words [overflow-wrap:anywhere]">
            {{ selectedAppeal.explanation }}
          </div>

          <!-- Inline Letter Preview -->
          <div v-if="safeSelectedAppealUrl" class="space-y-2">
            <div class="flex items-center justify-between gap-2 text-xs font-semibold text-slate-600">
              <span class="min-w-0 truncate">Attached Document: {{ selectedAppeal.letter_file_name || "Letter Attachment" }}</span>
              <a
                :href="safeSelectedAppealUrl"
                target="_blank"
                rel="noopener noreferrer"
                class="inline-flex shrink-0 items-center gap-1 text-primary underline"
              >
                <span>Open File</span>
                <ExternalLink class="h-3.5 w-3.5" aria-hidden="true" />
              </a>
            </div>
            <iframe
              v-if="isPdfAttachment(selectedAppeal)"
              data-testid="appeal-pdf-preview"
              :src="safeSelectedAppealUrl"
              title="Submitted appeal PDF preview"
              class="h-48 sm:h-64 w-full rounded-md border border-slate-200 bg-white"
            />
            <img
              v-else
              data-testid="appeal-image-preview"
              :src="safeSelectedAppealUrl"
              :alt="selectedAppeal.letter_file_name || 'Submitted appeal letter'"
              class="max-h-48 sm:max-h-64 w-full rounded-md border border-slate-200 bg-slate-50 object-contain"
            />
          </div>

          <div
            v-if="isSelfAppeal(selectedAppeal)"
            role="alert"
            class="rounded-md border border-red-200 bg-red-50 p-3 text-xs font-semibold text-red-800"
          >
            Self-approval is prohibited. Another administrator must review this appeal.
          </div>

          <div>
            <label for="review-comment" class="block text-sm font-semibold text-slate-700 mb-1.5">
              Reviewer Comment (required if rejecting)
            </label>
            <textarea
              id="review-comment"
              v-model="reviewComment"
              rows="3"
              class="input"
              :class="{ 'input-error': reviewCommentError }"
              placeholder="Enter approval remarks or specific reasons for rejection..."
            />
            <p
              v-if="reviewCommentError"
              role="alert"
              class="mt-1.5 flex items-center gap-1.5 text-xs font-medium text-red-700"
            >
              <AlertCircle class="h-3.5 w-3.5 flex-shrink-0" aria-hidden="true" />
              <span>{{ reviewCommentError }}</span>
            </p>
          </div>
        </div>

        <!-- Pinned Responsive Footer -->
        <div class="flex flex-col-reverse gap-2.5 border-t border-slate-200 px-5 py-4 sm:flex-row sm:items-center sm:justify-end sm:gap-3 sm:px-6 shrink-0">
          <BaseButton variant="secondary" class="w-full sm:w-auto" @click="reviewModalOpen = false">
            Cancel
          </BaseButton>
          <BaseButton
            data-testid="reject-appeal-btn"
            variant="danger"
            class="w-full sm:w-auto"
            :loading="penaltyStore.isSubmitting"
            :disabled="isSelfAppeal(selectedAppeal)"
            @click="submitReview('reject')"
          >
            Reject Appeal
          </BaseButton>
          <BaseButton
            data-testid="approve-appeal-btn"
            variant="primary"
            class="w-full sm:w-auto"
            :loading="penaltyStore.isSubmitting"
            :disabled="isSelfAppeal(selectedAppeal)"
            @click="submitReview('approve')"
          >
            Approve &amp; Reset to 0
          </BaseButton>
        </div>
      </div>
    </BaseModal>
  </div>
</template>
