<script setup>
import { ref, computed, onMounted } from "vue";
import * as vueRouter from "vue-router";
import { useReimbursementStore } from "@/stores/reimbursement";
import { useCashAdvanceStore } from "@/stores/cashAdvance";
import { useAuthStore } from "@/stores/auth";
import { usePenaltyHoldGuard } from "@/composables/usePenaltyHoldGuard";
import { useToast } from "@/composables/useToast";
import BaseKpiGrid from "@/components/base/BaseKpiGrid.vue";
import BaseUtilityToolbar from "@/components/base/BaseUtilityToolbar.vue";
import PayoutsTable from "@/components/payouts/PayoutsTable.vue";
import PayoutDetailsModal from "@/components/payouts/PayoutDetailsModal.vue";
import DisputePayoutModal from "@/components/payouts/DisputePayoutModal.vue";
import PayoutDisputeReviewModal from "@/components/payouts/PayoutDisputeReviewModal.vue";
import DecisionConfirmationModal from "@/components/base/DecisionConfirmationModal.vue";
import { formatPeso } from "@/utils/formatters";
import { usePayoutFilters } from "@/composables/payouts/usePayoutFilters";
import { useNotificationDeepLink } from "@/composables/useNotificationDeepLink";
import {
  Banknote,
  Wallet,
  CheckCircle2,
  Clock,
  AlertTriangle,
} from "lucide-vue-next";

const store = useReimbursementStore();
const cashAdvanceStore = useCashAdvanceStore();
const auth = useAuthStore();
const { refreshPenaltyHold } = usePenaltyHoldGuard();
const { addToast } = useToast();

const isLoading = computed(() => store.isLoading || cashAdvanceStore.isLoading);

const statusFilters = [
  "All",
  "Acknowledged",
  "Awaiting Acknowledgement",
  "Disputed",
];

const employeePayoutColumns = [
  { key: "description", sortKey: "description", label: "Description" },
  {
    key: "acknowledgementStatus",
    label: "Acknowledgement Status",
    align: "center",
    widthClass: "w-[140px]",
  },
  {
    key: "grantedDate",
    label: "Granted Date",
    widthClass: "w-[128px]",
  },
  {
    key: "amount",
    label: "Amount",
    align: "right",
    widthClass: "w-[132px]",
  },
  {
    key: "typeLabel",
    sortKey: "typeLabel",
    label: "Category",
    widthClass: "w-[144px]",
  },
  {
    key: "action",
    sortKey: "id",
    label: "Action",
    align: "center",
    widthClass: "w-[100px]",
  },
];

const adminPayoutColumns = [
  { key: "description", sortKey: "description", label: "Description" },
  {
    key: "employeeName",
    sortKey: "employeeName",
    label: "Submitted By",
    widthClass: "w-[136px]",
  },
  {
    key: "acknowledgementStatus",
    label: "Acknowledgement Status",
    align: "center",
    widthClass: "w-[140px]",
  },
  {
    key: "grantedDate",
    label: "Granted Date",
    widthClass: "w-[128px]",
  },
  {
    key: "amount",
    label: "Amount",
    align: "right",
    widthClass: "w-[132px]",
  },
  {
    key: "typeLabel",
    sortKey: "typeLabel",
    label: "Category",
    widthClass: "w-[144px]",
  },
  {
    key: "action",
    sortKey: "id",
    label: "Action",
    align: "center",
    widthClass: "w-[100px]",
  },
];

const payoutColumns = computed(() =>
  auth.isAdmin ? adminPayoutColumns : employeePayoutColumns,
);

const {
  searchQuery,
  activeType,
  typeOptions,
  activeStatus,
  activeEmployee,
  activeMethod,
  dateFrom,
  dateTo,
  employeeOptions,
  methodOptions,
  sortKey,
  sortDirection,
  pageSize,
  currentPage,
  tableRows,
  sortedTableRows,
  paginatedTableRows,
  toggleSort,
} = usePayoutFilters(store, auth, cashAdvanceStore);

const payoutKpis = computed(() => {
  const allGranted = tableRows.value;
  const totalAmount = allGranted.reduce(
    (sum, item) => sum + (parseFloat(item.amount) || 0),
    0,
  );
  const acknowledgedCount = allGranted.filter((item) => item.acknowledged).length;
  const disputedCount = allGranted.filter(
    (item) => item.acknowledgementStatus === "disputed",
  ).length;
  // Disputed payouts are paused under Finance review, not awaiting a signature.
  const awaitingCount =
    allGranted.length - acknowledgedCount - disputedCount;

  if (auth.isAdmin) {
    return [
      {
        label: "Total Payouts",
        value: allGranted.length,
        sub: "Total releases",
        icon: Banknote,
        iconBg: "bg-accent/10",
        iconColor: "text-accent",
        accent: "bg-accent",
      },
      {
        label: "Total Amount Released",
        value: formatPeso(totalAmount),
        sub: "Disbursed funds",
        icon: Wallet,
        iconBg: "bg-emerald-500/10",
        iconColor: "text-emerald-500",
        accent: "bg-emerald-500",
      },
      {
        label: "Awaiting Acknowledgement",
        value: awaitingCount,
        sub: "Pending employee sign",
        icon: Clock,
        iconBg: "bg-amber-500/10",
        iconColor: "text-amber-500",
        accent: "bg-amber-500",
      },
      {
        label: "Disputed",
        value: disputedCount,
        sub: "Funds not received under review",
        icon: AlertTriangle,
        iconBg: "bg-red-500/10",
        iconColor: "text-red-500",
        accent: "bg-red-500",
      },
    ];
  }

  return [
    {
      label: "Total Payouts",
      value: allGranted.length,
      sub: "Granted claims",
      icon: Banknote,
      iconBg: "bg-accent/10",
      iconColor: "text-accent",
      accent: "bg-accent",
    },
    {
      label: "Total Amount Received",
      value: formatPeso(totalAmount),
      sub: "Released funds",
      icon: Wallet,
      iconBg: "bg-emerald-500/10",
      iconColor: "text-emerald-500",
      accent: "bg-emerald-500",
    },
    {
      label: "Acknowledged",
      value: acknowledgedCount,
      sub: "Signed payouts",
      icon: CheckCircle2,
      iconBg: "bg-emerald-500/10",
      iconColor: "text-emerald-500",
      accent: "bg-emerald-500",
    },
    {
      label: "Awaiting Acknowledgement",
      value: awaitingCount,
      sub: "Pending signature",
      icon: Clock,
      iconBg: "bg-amber-500/10",
      iconColor: "text-amber-500",
      accent: "bg-amber-500",
    },
    {
      label: "Disputed",
      value: disputedCount,
      sub: "Funds not received under review",
      icon: AlertTriangle,
      iconBg: "bg-red-500/10",
      iconColor: "text-red-500",
      accent: "bg-red-500",
    },
  ];
});

const viewingRecord = ref(null);
const isAcknowledgeSubmitting = ref(false);
const disputingRecord = ref(null);
const reviewingDisputeId = ref(null);
const revertingPayoutRecord = ref(null);
const revertPayoutReason = ref("");
const revertPayoutPassword = ref("");
const isRevertPayoutSubmitting = ref(false);

function openDetails(row) {
  viewingRecord.value = row;
}

function closeDetails() {
  viewingRecord.value = null;
}

async function refreshAndSyncViewingRecord(target) {
  await store.fetchAll();
  refreshPenaltyHold();
  if (!target) return;
  const updated = tableRows.value.find(
    (r) => String(r.id) === String(target.id) && r.type === target.type,
  );
  if (updated) {
    viewingRecord.value = updated;
  } else {
    closeDetails();
  }
}

async function handleConfirmReceipt(record) {
  const target = record || viewingRecord.value;
  if (!target) return;
  isAcknowledgeSubmitting.value = true;
  try {
    await store.confirmPayoutReceipt(target.rawId ?? target.id);
    addToast({ message: "Payout receipt confirmed!", type: "success" });
    await refreshAndSyncViewingRecord(target);
  } catch (e) {
    addToast({
      message: e.message || "Failed to confirm payout receipt",
      type: "error",
    });
  } finally {
    isAcknowledgeSubmitting.value = false;
  }
}

function handleOpenDispute(record) {
  disputingRecord.value = record || viewingRecord.value;
}

function handleReviewDispute(disputeId) {
  reviewingDisputeId.value = disputeId;
}

async function handleDisputeChanged() {
  addToast({ message: "Dispute status updated.", type: "success" });
  await refreshAndSyncViewingRecord(viewingRecord.value);
}

function handleOpenRevertPayout(record) {
  revertingPayoutRecord.value = record || viewingRecord.value;
  revertPayoutReason.value = "";
  revertPayoutPassword.value = "";
}

function closeRevertPayoutModal() {
  revertingPayoutRecord.value = null;
  revertPayoutReason.value = "";
  revertPayoutPassword.value = "";
}

async function handleConfirmRevertPayout() {
  if (!revertingPayoutRecord.value || isRevertPayoutSubmitting.value) return;
  const target = revertingPayoutRecord.value;
  isRevertPayoutSubmitting.value = true;
  try {
    await store.revertPayoutToDisbursed(target.rawId ?? target.id, {
      reason: revertPayoutReason.value.trim(),
      password: revertPayoutPassword.value,
    });
    addToast({
      message: "Payout reverted to Disbursed with a fresh 3-business-day timer.",
      type: "success",
    });
    closeRevertPayoutModal();
    await refreshAndSyncViewingRecord(viewingRecord.value || target);
  } catch (e) {
    addToast({
      title: "Revert Failed",
      message: e.message || "Failed to revert payout to disbursed.",
      type: "error",
      duration: 6000,
    });
  } finally {
    isRevertPayoutSubmitting.value = false;
  }
}

async function handleAcknowledge(signature) {
  if (!viewingRecord.value) return;
  const target = viewingRecord.value;
  isAcknowledgeSubmitting.value = true;
  try {
    if (target.type === "cash_advance") {
      await cashAdvanceStore.acknowledgeRequest(
        target.rawId ?? target.id,
        signature,
      );
      await cashAdvanceStore.fetchAll();
    } else {
      await store.acknowledgePayout(target.rawId ?? target.id, signature);
      await store.fetchAll();
    }
    addToast({ message: "Payout acknowledged successfully!", type: "success" });
    refreshPenaltyHold();
    const updated = tableRows.value.find(
      (r) => String(r.id) === String(target.id) && r.type === target.type,
    );
    if (updated) {
      viewingRecord.value = updated;
    } else {
      closeDetails();
    }
  } catch (e) {
    addToast({
      message: e.message || "Failed to acknowledge payout",
      type: "error",
    });
  } finally {
    isAcknowledgeSubmitting.value = false;
  }
}

let route = null;
try {
  route =
    typeof vueRouter.useRoute === "function" ? vueRouter.useRoute() : null;
} catch {
  route = null;
}

const isCashAdvanceDeepLink = () =>
  String(route?.query?.type || "").toLowerCase() === "cash_advance";

const { checkDeepLink } = useNotificationDeepLink({
  verifyUrl: (id) =>
    isCashAdvanceDeepLink()
      ? `/api/serms/cash-advances/${id}`
      : `/api/serms/reimbursements/${id}`,
  onOpenRecord: (record) => {
    const targetType =
      isCashAdvanceDeepLink() ||
      "purpose" in (record || {}) ||
      "expected_liquidation_date" in (record || {})
        ? "cash_advance"
        : "reimbursement";
    const row = tableRows.value.find(
      (r) => String(r.id) === String(record.id) && r.type === targetType,
    );
    if (row) openDetails(row);
  },
});

onMounted(async () => {
  await Promise.all([store.fetchAll(), cashAdvanceStore.fetchAll()]);
  checkDeepLink();
});
</script>

<template>
  <div class="flex flex-col gap-6 font-sans animate-fade-up">
    <!-- Page Header -->
    <div
      class="flex flex-col gap-4 md:flex-row md:items-end md:justify-between"
    >
      <div class="min-w-0">
        <h1
          class="text-2xl font-bold leading-tight font-heading text-slate-800"
        >
          Payout
        </h1>
        <p class="mt-1 text-sm text-slate-400">
          {{ auth.isAdmin ? "Monitor, audit, and track all granted reimbursement and cash advance payouts across employees." : "View and track all granted reimbursement and cash advance payouts released to you." }}
        </p>
      </div>
    </div>

    <!-- KPI Cards -->
    <BaseKpiGrid
      :kpis="payoutKpis"
      :gridClasses="auth.isAdmin ? 'grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4' : 'grid-cols-1 sm:grid-cols-2 xl:grid-cols-5 gap-4'"
      :isLoading="isLoading"
      :skeletonCount="auth.isAdmin ? 4 : 5"
    />

    <!-- Search & Filter Toolbar -->
    <BaseUtilityToolbar
      v-model:search="searchQuery"
      v-model:status-value="activeStatus"
      :statuses="statusFilters"
      search-placeholder="Search reference number, type, payout method, or amount..."
    >
      <template #extra-filters>
        <div class="flex flex-col gap-3">
          <div>
            <label class="text-[10px] font-bold uppercase tracking-wider text-slate-400 mb-1 block">
              Type
            </label>
            <select
              id="payout-type-filter"
              v-model="activeType"
              class="w-full text-xs rounded-lg border border-slate-200 bg-white p-2 text-slate-700"
            >
              <option v-for="t in typeOptions" :key="t" :value="t">
                {{ t === "All" ? "All Types" : t }}
              </option>
            </select>
          </div>

          <template v-if="auth.isAdmin">
            <div>
              <label class="text-[10px] font-bold uppercase tracking-wider text-slate-400 mb-1 block">
                Employee
              </label>
              <select
                id="admin-employee-filter"
                v-model="activeEmployee"
                class="w-full text-xs rounded-lg border border-slate-200 bg-white p-2 text-slate-700"
              >
                <option value="All">All Employees</option>
                <option v-for="emp in employeeOptions" :key="emp" :value="emp">
                  {{ emp }}
                </option>
              </select>
            </div>

            <div>
              <label class="text-[10px] font-bold uppercase tracking-wider text-slate-400 mb-1 block">
                Payout Method
              </label>
              <select
                id="admin-method-filter"
                v-model="activeMethod"
                class="w-full text-xs rounded-lg border border-slate-200 bg-white p-2 text-slate-700"
              >
                <option v-for="m in methodOptions" :key="m" :value="m">
                  {{ m === "All" ? "All Methods" : m }}
                </option>
              </select>
            </div>

            <div class="grid grid-cols-2 gap-2">
              <div>
                <label class="text-[10px] font-bold uppercase tracking-wider text-slate-400 mb-1 block">
                  From
                </label>
                <input
                  id="admin-date-from"
                  type="date"
                  v-model="dateFrom"
                  class="w-full text-xs rounded-lg border border-slate-200 bg-white p-2 text-slate-700"
                />
              </div>
              <div>
                <label class="text-[10px] font-bold uppercase tracking-wider text-slate-400 mb-1 block">
                  To
                </label>
                <input
                  id="admin-date-to"
                  type="date"
                  v-model="dateTo"
                  class="w-full text-xs rounded-lg border border-slate-200 bg-white p-2 text-slate-700"
                />
              </div>
            </div>
          </template>
        </div>
      </template>
    </BaseUtilityToolbar>

    <!-- Main Payouts Table -->
    <PayoutsTable
      :is-loading="isLoading"
      :rows="paginatedTableRows"
      :total-rows="sortedTableRows.length"
      :columns="payoutColumns"
      :sort-key="sortKey"
      :sort-direction="sortDirection"
      v-model:current-page="currentPage"
      :page-size="pageSize"
      :is-admin="auth.isAdmin"
      :current-user-id="auth.user?.id ?? null"
      @toggle-sort="toggleSort"
      @view-details="openDetails"
    />

    <!-- Payout Details Modal (G2-049, G2-050, G2-052) -->
    <PayoutDetailsModal
      :record="viewingRecord"
      :is-admin="auth.isAdmin"
      :is-submitting="isAcknowledgeSubmitting"
      @close="closeDetails"
      @acknowledge="handleAcknowledge"
      @confirm-receipt="handleConfirmReceipt"
      @open-dispute="handleOpenDispute"
      @review-dispute="handleReviewDispute"
      @revert-to-disbursed="handleOpenRevertPayout"
      @official-pdf-uploaded="handleDisputeChanged"
    />

    <DisputePayoutModal
      :is-open="Boolean(disputingRecord)"
      :record="disputingRecord"
      @close="disputingRecord = null"
      @submitted="handleDisputeChanged"
    />

    <PayoutDisputeReviewModal
      :is-open="Boolean(reviewingDisputeId)"
      :dispute-id="reviewingDisputeId"
      @close="reviewingDisputeId = null"
      @resolved="handleDisputeChanged"
      @updated="handleDisputeChanged"
    />

    <DecisionConfirmationModal
      :is-open="Boolean(revertingPayoutRecord)"
      mode="revert"
      z-index-class="z-[60]"
      title="Revert Payout to Disbursed"
      description="Reopen this dispute-closed payout back to Disbursed with a fresh 3-business-day confirmation window."
      step-one-description="Explain why this payout is being reverted back to Disbursed (10-255 characters)."
      confirm-label="Revert to Disbursed"
      comment-placeholder="e.g. Bank trace showed transfer bounced after dispute closure."
      :is-submitting="isRevertPayoutSubmitting"
      v-model:comment="revertPayoutReason"
      v-model:password="revertPayoutPassword"
      @close="closeRevertPayoutModal"
      @confirm="handleConfirmRevertPayout"
    />
  </div>
</template>
