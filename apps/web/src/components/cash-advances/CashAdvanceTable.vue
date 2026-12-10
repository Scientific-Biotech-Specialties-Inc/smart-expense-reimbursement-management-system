<script setup>
import { computed, ref, watch } from "vue";
import {
  ChevronDown,
  ChevronUp,
  ChevronsUpDown,
  Eye,
  Pencil,
  Trash2,
  RotateCcw,
} from "lucide-vue-next";
import { formatPeso, formatDate } from "@/utils/formatters";
import { Badge } from "@/components/ui/badge";
import StatusBadge from "@/components/base/StatusBadge.vue";
import BasePagination from "@/components/base/BasePagination.vue";
import CashAdvanceTableSkeleton from "./CashAdvanceTableSkeleton.vue";
import ActionDropdownMenu from "@/components/base/ActionDropdownMenu.vue";
import {
  getRequiredActionLabel,
  canAdminRevertRequest,
} from "@/utils/requestActionIndicator";

const props = defineProps({
  rows: {
    type: Array,
    required: true,
  },
  isAdmin: {
    type: Boolean,
    default: false,
  },
  currentUserId: {
    type: [String, Number],
    default: null,
  },
  isLoading: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits(["view", "edit", "delete", "revert"]);

function getActions(row) {
  const status = String(row.status || "").toLowerCase();
  const isRevise = status === "revise";
  return [
    {
      label: "Edit",
      icon: Pencil,
      visible: !props.isAdmin && (status === "pending" || isRevise),
      handler: () => emit("edit", row),
    },
    {
      label: "View",
      icon: Eye,
      visible: true,
      handler: () => emit("view", row),
    },
    {
      label: "Revert to Pending",
      icon: RotateCcw,
      visible: canAdminRevertRequest(row, "cash_advance", {
        isAdmin: props.isAdmin,
        currentUserId: props.currentUserId,
      }),
      handler: () => emit("revert", row),
    },
    {
      label: "Delete",
      icon: Trash2,
      visible: !props.isAdmin && status === "pending",
      variant: "danger",
      handler: () => emit("delete", row),
    },
  ];
}

function getRequiredAction(row) {
  return getRequiredActionLabel(row, "cash_advance", {
    isAdmin: props.isAdmin,
    currentUserId: props.currentUserId,
  });
}

const DISBURSED_STATUSES = new Set([
  "disbursed",
  "disputed",
  "signed",
  "unliquidated",
  "under-review",
  "incomplete",
  "overdue",
  "liquidated",
  "settled",
]);

function parseCalendarDate(value) {
  if (!value) return null;
  if (typeof value === "string") {
    const match = value.match(/^(\d{4})-(\d{2})-(\d{2})(?:$|[T\s]00:00:00)/);
    if (match) {
      return new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]));
    }
  }
  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) return null;
  parsed.setHours(0, 0, 0, 0);
  return parsed;
}

function getDisbursementBadge(row) {
  const status = String(row.status || "").toLowerCase().trim();
  if (DISBURSED_STATUSES.has(status)) {
    const disbursedRaw =
      row.disbursedAt ||
      row.payout?.granted_at ||
      row.disbursement?.disbursement_date ||
      row.disbursement?.created_at;
    const disbursedFormatted = disbursedRaw ? formatDate(disbursedRaw) : null;
    const disbursedTitle =
      disbursedFormatted && disbursedFormatted !== "—"
        ? `Disbursed on ${disbursedFormatted}`
        : "Already disbursed";
    // A disputed advance keeps its disbursement row; mirror the red Status badge instead of staying green "Disbursed".
    if (status === "disputed") {
      return {
        label: "Disputed",
        badgeClass: "bg-red-50 text-red-700 border border-red-300",
        title: `${disbursedTitle} — now disputed`,
      };
    }
    return {
      label: "Disbursed",
      badgeClass: "bg-emerald-50 text-emerald-700 border border-emerald-300",
      title: disbursedTitle,
    };
  }

  if (status === "rejected") return null;

  const expectedDate = parseCalendarDate(
    row.expected_disbursement_date || row.expectedDisbursementDate,
  );
  if (!expectedDate) return null;

  const today = new Date();
  today.setHours(0, 0, 0, 0);
  const diffDays = Math.round(
    (expectedDate.getTime() - today.getTime()) / (1000 * 60 * 60 * 24),
  );

  let label;
  if (diffDays < 0) {
    const overdueDays = Math.abs(diffDays);
    label = `${overdueDays} ${overdueDays === 1 ? "day" : "days"} overdue`;
  } else if (diffDays === 0) {
    label = "Due today";
  } else {
    label = `${diffDays} ${diffDays === 1 ? "day" : "days"} left`;
  }

  let badgeClass;
  if (diffDays <= 3) {
    badgeClass = "bg-red-50 text-red-700 border border-red-300";
  } else if (diffDays <= 10) {
    badgeClass = "bg-amber-50 text-amber-700 border border-amber-300";
  } else {
    badgeClass = "bg-emerald-50 text-emerald-700 border border-emerald-300";
  }

  return {
    label,
    badgeClass,
    title: `Expected disbursement: ${formatDate(expectedDate)}`,
  };
}

const sortKey = ref("requested");
const sortDirection = ref("desc");
const pageSize = 10;
const currentPage = ref(1);

const columns = computed(() => [
  { key: "purpose", label: "Description" },
  ...(props.isAdmin ? [{ key: "user", label: "Submitted By" }] : []),
  { key: "status", label: "Status", align: "center" },
  { key: "disbursement", label: "Disbursement", align: "center" },
  { key: "requested", label: "Date Requested" },
  { key: "dueDate", label: "Due Date" },
  { key: "amount", label: "Amount", align: "right" },
  { key: "actions", sortKey: "id", label: "Actions", align: "center" },
]);

const sortedRows = computed(() => {
  const rows = [...props.rows];
  if (!sortKey.value) {
    return rows.sort((a, b) => {
      const aTime = new Date(a.created_at || a.submitted_at || a.date || a.requested || 0).getTime();
      const bTime = new Date(b.created_at || b.submitted_at || b.date || b.requested || 0).getTime();
      if (aTime !== bTime) return bTime - aTime;
      return (Number(b.id) || 0) - (Number(a.id) || 0);
    });
  }

  return rows.sort((a, b) => {
    const aValue = getSortValue(a, sortKey.value);
    const bValue = getSortValue(b, sortKey.value);
    if (aValue === bValue) {
      const aTime = new Date(a.created_at || a.submitted_at || a.date || a.requested || 0).getTime();
      const bTime = new Date(b.created_at || b.submitted_at || b.date || b.requested || 0).getTime();
      if (aTime !== bTime) return bTime - aTime;
      return (Number(b.id) || 0) - (Number(a.id) || 0);
    }
    const result = aValue > bValue ? 1 : -1;
    return sortDirection.value === "asc" ? result : -result;
  });
});

const totalPages = computed(() =>
  Math.max(1, Math.ceil(sortedRows.value.length / pageSize)),
);
const paginatedRows = computed(() => {
  const start = (currentPage.value - 1) * pageSize;
  return sortedRows.value.slice(start, start + pageSize);
});

watch(
  () => props.rows,
  () => {
    currentPage.value = 1;
  },
);

watch(totalPages, (pages) => {
  if (currentPage.value > pages) currentPage.value = pages;
});

function getSortValue(row, key) {
  const value = row[key];
  if (key === "amount") return Number(value || 0);
  if (key === "requested") {
    const raw = row.created_at || row.submitted_at || row.date || row.requested;
    const timestamp = new Date(raw).getTime();
    return Number.isNaN(timestamp)
      ? String(value || "").toLowerCase()
      : timestamp;
  }
  if (key === "disbursement") {
    const parsed = parseCalendarDate(
      row.expected_disbursement_date || row.expectedDisbursementDate,
    );
    return parsed ? parsed.getTime() : Number.MAX_SAFE_INTEGER;
  }
  if (key === "dueDate") {
    const raw = row.expected_liquidation_date || row.dueDate;
    const timestamp = new Date(raw).getTime();
    return Number.isNaN(timestamp)
      ? String(value || "").toLowerCase()
      : timestamp;
  }
  if (key === "id" || key === "actions") {
    return Number(row.id || 0);
  }
  return String(value || "").toLowerCase();
}

function toggleSort(column) {
  const key = column.sortKey || column.key;
  if (sortKey.value === key) {
    sortDirection.value = sortDirection.value === "asc" ? "desc" : "asc";
    currentPage.value = 1;
    return;
  }
  sortKey.value = key;
  sortDirection.value = ["requested", "dueDate", "id", "actions"].includes(key) ? "desc" : "asc";
  currentPage.value = 1;
}

function isSorted(column) {
  return sortKey.value === (column.sortKey || column.key);
}


</script>

<template>
  <section
    class="overflow-hidden bg-white border shadow-sm rounded-xl border-slate-200"
  >
    <div
      class="flex flex-col gap-1 px-5 py-4 bg-white border-b border-slate-200 sm:flex-row sm:items-center sm:justify-between"
    >
      <div>
        <h2
          class="text-base font-bold leading-tight font-heading text-slate-800"
        >
          Cash Advance {{ isAdmin ? "Management" : "Requests" }}
        </h2>
        <p class="mt-0.5 text-xs text-slate-400">
          {{
            isAdmin
              ? "Administrative review queue"
              : "Your cash advance records"
          }}
        </p>
      </div>
      <span class="kpi-label text-slate-400">
        <template v-if="isLoading">Loading...</template>
        <template v-else>Showing {{ sortedRows.length }} records</template>
      </span>
    </div>
    <div class="overflow-x-auto">
      <table
        class="w-full text-left border-collapse"
        :class="isAdmin ? 'min-w-[980px]' : 'min-w-[780px]'"
      >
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
                class="inline-flex items-center gap-1.5 transition-colors hover:text-accent"
                :class="
                  column.align === 'right'
                    ? 'justify-end text-right'
                    : column.align === 'center'
                      ? 'justify-center text-center'
                      : 'justify-start text-left'
                "
                type="button"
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
          <template v-if="isLoading">
            <CashAdvanceTableSkeleton
              v-for="i in pageSize"
              :key="`skeleton-${i}`"
              :is-admin="isAdmin"
            />
          </template>
          <template v-else-if="sortedRows.length === 0">
            <tr>
              <td
                :colspan="columns.length"
                class="px-5 py-8 text-sm text-center text-slate-500"
              >
                No cash advance records found.
              </td>
            </tr>
          </template>
          <template v-else>
            <tr
              v-for="row in paginatedRows"
              :key="row.id"
              class="transition-colors duration-200 ease-out group whitespace-nowrap hover:bg-slate-50/80"
            >
              <td
                class="max-w-[200px] px-5 py-5 text-sm font-medium text-slate-800 sm:max-w-[260px]"
              >
                <span class="block truncate" :title="row.purpose">
                  {{ row.purpose || "—" }}
                </span>
              </td>
              <td v-if="isAdmin" class="px-5 py-5">
                <div class="flex items-center gap-2">
                  <span class="text-sm font-medium text-slate-700">{{
                    row.user
                  }}</span>
                </div>
              </td>
              <td class="px-5 py-5 text-center">
                <StatusBadge :status="row.status" />
              </td>
              <td class="px-5 py-5 text-center">
                <Badge
                  v-if="getDisbursementBadge(row)"
                  data-testid="disbursement-badge"
                  :title="getDisbursementBadge(row).title"
                  :class="[
                    'inline-flex items-center font-sans text-[11px] font-semibold h-6 px-3 rounded-full',
                    getDisbursementBadge(row).badgeClass,
                  ]"
                >
                  {{ getDisbursementBadge(row).label }}
                </Badge>
                <span v-else class="text-sm text-slate-400">—</span>
              </td>
              <td class="px-5 py-5 text-sm text-slate-500">
                {{ formatDate(row.date || row.requested) }}
              </td>
              <td class="px-5 py-5 text-sm text-slate-500">
                {{ formatDate(row.dueDate) }}
              </td>
              <td class="px-5 py-5 text-right text-sm font-bold tabular-nums text-primary">
                {{ formatPeso(row.amount) }}
              </td>
              <td class="px-5 py-5 text-center">
                <ActionDropdownMenu
                  :actions="getActions(row)"
                  :show-indicator="Boolean(getRequiredAction(row))"
                  :indicator-label="getRequiredAction(row) || undefined"
                />
              </td>
            </tr>
          </template>
        </tbody>
      </table>
    </div>
    <BasePagination
      v-if="!isLoading && sortedRows.length > pageSize"
      v-model:page="currentPage"
      :page-size="pageSize"
      :total="sortedRows.length"
      label="records"
    />
  </section>
</template>
