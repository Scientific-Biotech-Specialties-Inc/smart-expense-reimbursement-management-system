<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from "vue";
import { useRouter } from "vue-router";
import { useReimbursementStore } from "@/stores/reimbursement";
import { useAuthStore } from "@/stores/auth";
import { usePenaltyHoldGuard } from "@/composables/usePenaltyHoldGuard";
import { useToast } from "@/composables/useToast";
import BaseKpiGrid from "@/components/base/BaseKpiGrid.vue";
import BaseUtilityToolbar from "@/components/base/BaseUtilityToolbar.vue";
import BaseButton from "@/components/base/BaseButton.vue";
import PenaltyHoldActionWrapper from "@/components/base/PenaltyHoldActionWrapper.vue";
import ReimbursementDetailsModal from "@/components/reimbursements/ReimbursementDetailsModal.vue";
import ReceiptDetailsModal from "@/components/reimbursements/ReceiptDetailsModal.vue";
import DecisionConfirmationModal from "@/components/base/DecisionConfirmationModal.vue";
import GrantPayoutModal from "@/components/reimbursements/GrantPayoutModal.vue";
import PayoutDetailsModal from "@/components/payouts/PayoutDetailsModal.vue";
import DisputePayoutModal from "@/components/payouts/DisputePayoutModal.vue";
import PayoutDisputeReviewModal from "@/components/payouts/PayoutDisputeReviewModal.vue";
import DeleteConfirmModal from "@/components/base/DeleteConfirmModal.vue";
import ReimbursementsTable from "@/components/reimbursements/ReimbursementsTable.vue";
import CmsRecurringExpensesPanel from "@/components/reimbursements/CmsRecurringExpensesPanel.vue";
import { formatPeso } from "@/utils/formatters";
import { normalizePayoutRow } from "@/composables/payouts/usePayoutFilters";
import {
  useReimbursementFilters,
  normalizeStatus,
} from "@/composables/reimbursements/useReimbursementFilters";
import { useReimbursementDetails } from "@/composables/reimbursements/useReimbursementDetails";
import { useReimbursementDecisions } from "@/composables/reimbursements/useReimbursementDecisions";
import { useNotificationDeepLink } from "@/composables/useNotificationDeepLink";
import {
  Plus,
  ShieldCheck,
  XCircle,
  Clock,
  Wallet,
  Send,
  ChevronDown,
  UploadCloud,
  Layers,
} from "lucide-vue-next";

const store = useReimbursementStore();
const auth = useAuthStore();
const { isPenalized, activeStrikesCount, refreshPenaltyHold } = usePenaltyHoldGuard();
const router = useRouter();
const { addToast } = useToast();
const activeTab = ref("all");

const statusFilters = computed(() =>
  auth.isAdmin
    ? ["All", "Pending", "Revise", "Approved", "Rejected", "Granted", "Disputed"]
    : ["All", "Pending", "Revise", "Approved", "Rejected", "Granted", "Disputed"],
);

const employeeReimbursementColumns = [
  { key: "reportDescription", label: "Description" },
  {
    key: "displayStatus",
    label: "Status",
    align: "center",
    widthClass: "w-[148px]",
  },
  { key: "dateSubmitted", label: "Date Submitted", widthClass: "w-[144px]" },
  { key: "amount", label: "Amount", align: "right", widthClass: "w-[136px]" },
  {
    key: "category",
    label: "Category",
    widthClass: "w-[140px]",
    paddingClass: "px-3",
  },
  {
    key: "action",
    sortKey: "id",
    label: "Action",
    align: "center",
    widthClass: "w-[116px]",
  },
];

const adminReimbursementColumns = [
  { key: "reportDescription", label: "Description" },
  { key: "submittedBy", label: "Submitted By", widthClass: "w-[160px]" },
  {
    key: "displayStatus",
    label: "Status",
    align: "center",
    widthClass: "w-[148px]",
  },
  { key: "dateSubmitted", label: "Date Submitted", widthClass: "w-[144px]" },
  { key: "amount", label: "Amount", align: "right", widthClass: "w-[136px]" },
  {
    key: "category",
    label: "Category",
    widthClass: "w-[140px]",
    paddingClass: "px-3",
  },
  {
    key: "action",
    sortKey: "id",
    label: "Action",
    align: "center",
    widthClass: "w-[116px]",
  },
];

const reimbursementColumns = computed(() =>
  auth.isAdmin ? adminReimbursementColumns : employeeReimbursementColumns,
);

const {
  searchQuery,
  activeStatus,
  activeCategory,
  activeVendorFilter,
  sortKey,
  sortDirection,
  pageSize,
  currentPage,
  categoryFilters,
  vendorFilters,
  paginatedTableRows,
  sortedTableRows,
  toggleSort,
} = useReimbursementFilters(store);

const reimbursementKpis = computed(() => [
  {
    label: "Pending",
    value: store.items.filter(
      (item) => normalizeStatus(item.status) === "pending",
    ).length,
    sub: "Awaiting review",
    icon: Clock,
    iconBg: "bg-amber-500/10",
    iconColor: "text-amber-500",
    accent: "bg-amber-500",
  },
  {
    label: "Approved",
    value: store.items.filter((item) => item.status === "approved").length,
    sub: "Ready for payment",
    icon: ShieldCheck,
    iconBg: "bg-emerald-500/10",
    iconColor: "text-emerald-500",
    accent: "bg-emerald-500",
  },
  {
    label: "Rejected",
    value: store.items.filter(
      (item) => normalizeStatus(item.status) === "rejected",
    ).length,
    sub: "Denied claims",
    icon: XCircle,
    iconBg: "bg-red-500/10",
    iconColor: "text-red-500",
    accent: "bg-red-500",
  },
  {
    label: "Total Amount",
    value: formatPeso(store.totalAmount),
    sub: "All claims",
    icon: Wallet,
    iconBg: "bg-accent/10",
    iconColor: "text-accent",
    accent: "bg-accent",
  },
  {
    label: "Total Submitted",
    value: store.items.length,
    sub: "Claim records",
    icon: Send,
    iconBg: "bg-slate-500/10",
    iconColor: "text-slate-500",
    accent: "bg-slate-500",
  },
]);

const {
  viewingRecord,
  receiptDetailsOpen,
  selectedReceipt,
  reviewerNotes,
  pendingReceiptDecision,
  isReceiptReviewSubmitting,
  modalLoading,
  closeDetails,
  viewReceiptDetails,
  openDetails,
  requestReceiptDecision,
  cancelReceiptDecision,
  isReceiptDecisionPending,
  confirmReceiptDecision,
} = useReimbursementDetails(store, addToast);

const {
  approvingId,
  rejectingId,
  grantingId,
  revertingId,
  revisionAction,
  rejectionComment,
  confirmPassword,
  secondaryAuditConfirmed,
  secondaryAuditNote,
  isReviewSubmitting,
  openApproveModal,
  cancelApprove,
  confirmApprove,
  openRejectModal,
  cancelReject,
  confirmReject,
  openGrantModal,
  cancelGrant,
  confirmGrant,
  openRevertModal,
  cancelRevert,
  confirmRevert,
} = useReimbursementDecisions(store, addToast, viewingRecord);

const approvingRecord = computed(() => {
  if (!approvingId.value) return null;
  if (
    viewingRecord.value &&
    String(viewingRecord.value.id) === String(approvingId.value)
  ) {
    return viewingRecord.value;
  }
  return (
    store.items.find((item) => String(item.id) === String(approvingId.value)) ||
    null
  );
});

const isDeleteModalOpen = ref(false);
const deletingRequestId = ref(null);
const viewingPayoutRecord = ref(null);
const isAcknowledgeSubmitting = ref(false);
const disputingPayoutRecord = ref(null);
const reviewingDisputeId = ref(null);
const revertingPayoutRecord = ref(null);
const revertPayoutReason = ref("");
const revertPayoutPassword = ref("");
const isRevertPayoutSubmitting = ref(false);
const newRequestFileInput = ref(null);
const isDropdownOpen = ref(false);
const newRequestUploadMode = ref("single");

function openPayoutModal(record) {
  const targetId = record?.id;
  const fromStore =
    targetId !== undefined && targetId !== null
      ? store.items.find((r) => String(r.id) === String(targetId))
      : null;
  const source = fromStore ? { ...fromStore, ...record } : record;
  // Keep the reimbursement details modal open underneath: closing it here
  // dumped the user back on the list after signing instead of returning here.
  viewingPayoutRecord.value = source
    ? normalizePayoutRow(source, "reimbursement")
    : null;
}

function closePayoutModal() {
  viewingPayoutRecord.value = null;
}

async function handleAcknowledgePayout(signature) {
  if (!viewingPayoutRecord.value) return;
  const target = viewingPayoutRecord.value;
  const targetId = target.rawId ?? target.id;
  isAcknowledgeSubmitting.value = true;
  try {
    await store.acknowledgePayout(targetId, signature);
    await store.fetchAll();
    refreshPenaltyHold();
    addToast({ message: "Payout acknowledged successfully!", type: "success" });
    const updated = store.items.find((r) => String(r.id) === String(targetId));
    if (updated) {
      viewingPayoutRecord.value = normalizePayoutRow(updated, "reimbursement");
      if (viewingRecord.value && String(viewingRecord.value.id) === String(targetId)) {
        viewingRecord.value = updated;
      }
    } else {
      closePayoutModal();
    }
  } catch (error) {
    addToast({
      message: error.message || "Failed to acknowledge payout",
      type: "error",
    });
  } finally {
    isAcknowledgeSubmitting.value = false;
  }
}

async function handleConfirmPayoutReceipt(record) {
  const target = record || viewingPayoutRecord.value;
  if (!target) return;
  const targetId = target.rawId ?? target.id;
  isAcknowledgeSubmitting.value = true;
  try {
    await store.confirmPayoutReceipt(targetId);
    await store.fetchAll();
    refreshPenaltyHold();
    addToast({ message: "Payout receipt confirmed!", type: "success" });
    const updated = store.items.find((r) => String(r.id) === String(targetId));
    if (updated) {
      viewingPayoutRecord.value = normalizePayoutRow(updated, "reimbursement");
      if (viewingRecord.value && String(viewingRecord.value.id) === String(targetId)) {
        viewingRecord.value = updated;
      }
    } else {
      closePayoutModal();
    }
  } catch (error) {
    addToast({
      message: error.message || "Failed to confirm payout receipt",
      type: "error",
    });
  } finally {
    isAcknowledgeSubmitting.value = false;
  }
}

function handleOpenDispute(record) {
  disputingPayoutRecord.value = record || viewingPayoutRecord.value;
}

function handleReviewDispute(disputeId) {
  reviewingDisputeId.value = disputeId;
}

async function handleDisputeChanged() {
  addToast({ message: "Dispute status updated.", type: "success" });
  const targetId = viewingPayoutRecord.value?.rawId ?? viewingPayoutRecord.value?.id;
  await store.fetchAll();
  refreshPenaltyHold();
  if (targetId) {
    const updated = store.items.find((r) => String(r.id) === String(targetId));
    if (updated) {
      viewingPayoutRecord.value = normalizePayoutRow(updated, "reimbursement");
      if (viewingRecord.value && String(viewingRecord.value.id) === String(targetId)) {
        viewingRecord.value = updated;
      }
    } else {
      closePayoutModal();
    }
  }
}

function handleOpenRevertPayout(record) {
  revertingPayoutRecord.value = record || viewingPayoutRecord.value;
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
  const targetId = target.rawId ?? target.id;
  isRevertPayoutSubmitting.value = true;
  try {
    await store.revertPayoutToDisbursed(targetId, {
      reason: revertPayoutReason.value.trim(),
      password: revertPayoutPassword.value,
    });
    addToast({
      message: "Payout reverted to Disbursed with a fresh 3-business-day timer.",
      type: "success",
    });
    closeRevertPayoutModal();
    await store.fetchAll();
    refreshPenaltyHold();
    const updated = store.items.find((r) => String(r.id) === String(targetId));
    if (updated) {
      viewingPayoutRecord.value = normalizePayoutRow(updated, "reimbursement");
      if (viewingRecord.value && String(viewingRecord.value.id) === String(targetId)) {
        viewingRecord.value = updated;
      }
    } else {
      closePayoutModal();
    }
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

function triggerNewRequestUpload(mode) {
  if (isPenalized.value) return;
  newRequestUploadMode.value = mode;
  isDropdownOpen.value = false;
  if (newRequestFileInput.value) {
    newRequestFileInput.value.multiple = mode === "multi";
    newRequestFileInput.value.value = "";
    newRequestFileInput.value.click();
  }
}

function handleNewRequestFiles(e) {
  const files = e.target.files;
  if (files && files.length > 0) {
    const fileArray = Array.from(files);
    if (newRequestUploadMode.value === "single") {
      const selected = [fileArray[0]];
      window.__serms_pending_upload = { mode: "single", files: selected };
      window.__serms_pending_files = selected;
    } else {
      if (fileArray.length >= 2) {
        const segments = fileArray.slice(0, 6);
        window.__serms_pending_upload = { mode: "multi", files: segments };
        window.__serms_pending_files = segments;
      } else {
        // Graceful fallback to single receipt if only 1 file was chosen
        const selected = [fileArray[0]];
        window.__serms_pending_upload = { mode: "single", files: selected };
        window.__serms_pending_files = selected;
      }
    }
    router.push("/reimbursements/new");
  }
  if (e.target) e.target.value = "";
}

function handleEdit(row) {
  const id = typeof row === "object" && row !== null ? row.id : row;
  if (!id) return;
  closeDetails();
  router.push({ name: "ReimbursementEdit", params: { id } });
}

function handleDelete(row) {
  deletingRequestId.value = row.id;
  isDeleteModalOpen.value = true;
}

async function confirmDelete(password) {
  if (!deletingRequestId.value) return;
  try {
    await store.deleteRequest(deletingRequestId.value, password);
    addToast({
      message: "Reimbursement request deleted successfully.",
      type: "success",
    });
    isDeleteModalOpen.value = false;
    deletingRequestId.value = null;
  } catch (error) {
    addToast({
      message: error.message || "Failed to delete request.",
      type: "error",
    });
  }
}

const { checkDeepLink } = useNotificationDeepLink({
  verifyUrl: (id) => `/api/serms/reimbursements/${id}`,
  onOpenRecord: (record) => openDetails(record),
});

const dropdownRef = ref(null);

function handleWindowClick(event) {
  if (dropdownRef.value && !dropdownRef.value.contains(event.target)) {
    isDropdownOpen.value = false;
  }
}

onMounted(async () => {
  window.addEventListener("click", handleWindowClick);
  refreshPenaltyHold();
  await store.fetchAll();
  checkDeepLink();
});

onBeforeUnmount(() => {
  window.removeEventListener("click", handleWindowClick);
});
</script>

<template>
  <div class="flex flex-col gap-6 font-sans animate-fade-up">
    <!-- Hidden file input for New Request -->
    <input
      ref="newRequestFileInput"
      type="file"
      class="hidden"
      accept=".jpg,.jpeg,.png,.pdf"
      :multiple="newRequestUploadMode === 'multi'"
      @change="handleNewRequestFiles"
    />

    <!-- ── Page Header ── -->
    <div
      class="flex flex-col gap-4 md:flex-row md:items-end md:justify-between"
    >
      <div class="min-w-0">
        <h1
          class="text-2xl font-bold leading-tight font-heading text-slate-800"
        >
          Reimbursements
        </h1>
        <p class="mt-1 text-sm text-slate-400">
          Manage and track all submitted expense claims.
        </p>
      </div>

      <div
        v-if="auth.isAdmin"
        role="tablist"
        aria-label="Reimbursements sections"
        class="inline-flex flex-wrap rounded-lg border border-slate-200 bg-white self-start md:self-auto"
      >
        <button
          type="button"
          role="tab"
          :aria-selected="activeTab === 'all'"
          class="px-3 py-1.5 text-xs font-semibold rounded-md rounded-r-none transition-colors"
          :class="
            activeTab === 'all'
              ? 'bg-primary text-white'
              : 'text-slate-600 hover:bg-slate-50'
          "
          @click="activeTab = 'all'"
        >
          Reimbursement Requests
        </button>
        <button
          type="button"
          role="tab"
          :aria-selected="activeTab === 'recurring'"
          class="px-3 py-1.5 text-xs font-semibold rounded-md rounded-l-none transition-colors"
          :class="
            activeTab === 'recurring'
              ? 'bg-primary text-white'
              : 'text-slate-600 hover:bg-slate-50'
          "
          @click="activeTab = 'recurring'"
        >
          Recurring Expenses
        </button>
      </div>
    </div>

    <CmsRecurringExpensesPanel
      v-if="auth.isAdmin && activeTab === 'recurring'"
    />

    <template v-else>
      <!-- ── KPI Cards ── -->
      <BaseKpiGrid
        :kpis="reimbursementKpis"
        gridClasses="grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-4"
        :isLoading="store.isLoading"
        :skeletonCount="5"
      />
      <BaseUtilityToolbar
        v-model:search="searchQuery"
        v-model:status-value="activeStatus"
        v-model:category-value="activeCategory"
        :statuses="statusFilters"
        :categories="categoryFilters"
      >
        <template #extra-filters>
          <div class="space-y-1.5">
            <p class="text-xs font-semibold text-slate-500">Vendor Review</p>
            <div class="flex flex-wrap gap-1.5">
              <button
                v-for="vf in vendorFilters"
                :key="`vendor-filter-${vf}`"
                type="button"
                class="rounded-lg px-2.5 py-1.5 text-xs font-semibold transition-colors"
                :class="
                  activeVendorFilter === vf
                    ? 'bg-primary text-white'
                    : 'bg-white text-slate-600 border border-slate-200 hover:bg-accent-50 hover:text-accent'
                "
                @click="activeVendorFilter = vf"
              >
                {{ vf }}
              </button>
            </div>
          </div>
        </template>
        <template #actions>
          <div
            ref="dropdownRef"
            class="relative inline-block text-left w-full sm:w-auto"
            @click.stop
          >
            <PenaltyHoldActionWrapper
              :is-penalized="isPenalized"
              :active-strikes-count="activeStrikesCount"
            >
              <BaseButton
                id="new-reimbursement-btn"
                variant="primary"
                :disabled="isPenalized"
                class="min-h-[42px] px-5 w-full sm:w-fit font-bold whitespace-nowrap"
                @click="if (!isPenalized) isDropdownOpen = !isDropdownOpen;"
              >
                <Plus class="w-4 h-4" />
                <span>New Request</span>
                <ChevronDown class="w-3.5 h-3.5 ml-1 -mr-1" aria-hidden="true" />
              </BaseButton>
            </PenaltyHoldActionWrapper>

            <transition
              enter-active-class="transition duration-100 ease-out"
              enter-from-class="transform scale-95 opacity-0"
              enter-to-class="transform scale-100 opacity-100"
              leave-active-class="transition duration-75 ease-in"
              leave-from-class="transform scale-100 opacity-100"
              leave-to-class="transform scale-95 opacity-0"
            >
              <div
                v-if="isDropdownOpen && !isPenalized"
                class="absolute z-30 w-48 mt-2 origin-top-right right-0 bg-white divide-y divide-gray-100 rounded-md shadow-lg ring-1 ring-black ring-opacity-5 focus:outline-none"
              >
                <div class="px-1 py-1">
                  <button
                    type="button"
                    id="new-request-single-btn"
                    class="group flex w-full items-center rounded-md px-3 py-2 text-xs font-bold text-gray-900 hover:bg-accent hover:text-white transition-colors"
                    @click="triggerNewRequestUpload('single')"
                  >
                    <UploadCloud
                      class="mr-2 h-4 w-4 text-accent group-hover:text-white"
                      aria-hidden="true"
                    />
                    Single Receipt
                  </button>
                  <button
                    type="button"
                    id="new-request-multi-btn"
                    class="group flex w-full items-center rounded-md px-3 py-2 text-xs font-bold text-gray-900 hover:bg-accent hover:text-white transition-colors"
                    @click="triggerNewRequestUpload('multi')"
                  >
                    <Layers
                      class="mr-2 h-4 w-4 text-accent group-hover:text-white"
                      aria-hidden="true"
                    />
                    Multi Receipt
                  </button>
                </div>
              </div>
            </transition>
          </div>
        </template>
      </BaseUtilityToolbar>

      <!-- ── Main Table ── -->
      <ReimbursementsTable
        :is-loading="store.isLoading"
        :rows="paginatedTableRows"
        :total-rows="sortedTableRows.length"
        :columns="reimbursementColumns"
        :sort-key="sortKey"
        :sort-direction="sortDirection"
        :is-admin="auth.isAdmin"
        :current-user-id="auth.user?.id ?? null"
        v-model:current-page="currentPage"
        :page-size="pageSize"
        @toggle-sort="toggleSort"
        @view-details="openDetails"
        @edit-request="handleEdit"
        @delete-request="handleDelete"
        @revert-request="(row) => openRevertModal(row.id)"
      />
    </template>

    <!-- ── Record Detail Panel (Modal) ── -->
    <ReimbursementDetailsModal
      :viewing-record="viewingRecord"
      :modal-loading="modalLoading"
      @close="closeDetails"
      @view-receipt-details="viewReceiptDetails"
      @reject="(id, action) => openRejectModal(id, action || 'revise')"
      @approve="openApproveModal"
      @grant="openGrantModal"
      @revert="openRevertModal"
      @edit="handleEdit"
      @open-payout="openPayoutModal"
      @review-dispute="handleReviewDispute"
    />

    <!-- Payout Details Modal (for signing reimbursement acknowledgement) -->
    <PayoutDetailsModal
      :record="viewingPayoutRecord"
      :is-admin="auth.isAdmin"
      :is-submitting="isAcknowledgeSubmitting"
      @close="closePayoutModal"
      @acknowledge="handleAcknowledgePayout"
      @confirm-receipt="handleConfirmPayoutReceipt"
      @open-dispute="handleOpenDispute"
      @review-dispute="handleReviewDispute"
      @revert-to-disbursed="handleOpenRevertPayout"
      @official-pdf-uploaded="handleDisputeChanged"
    />

    <DisputePayoutModal
      :is-open="Boolean(disputingPayoutRecord)"
      :record="disputingPayoutRecord"
      @close="disputingPayoutRecord = null"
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

    <!-- ── Single Receipt Details Modal ── -->
    <ReceiptDetailsModal
      :is-open="!!viewingRecord && receiptDetailsOpen"
      :receipt="selectedReceipt"
      :reimbursement-status="viewingRecord?.status || ''"
      v-model:reviewer-notes="reviewerNotes"
      :pending-decision-action="
        isReceiptDecisionPending(selectedReceipt)
          ? pendingReceiptDecision?.action
          : null
      "
      :is-submitting="isReceiptReviewSubmitting"
      @close="receiptDetailsOpen = false"
      @request-decision="
        (action) => requestReceiptDecision(selectedReceipt, action)
      "
      @cancel-decision="cancelReceiptDecision"
      @confirm-decision="confirmReceiptDecision"
    />

    <!-- Approve / Revise / Reject / Revert Confirmation Modal -->
    <DecisionConfirmationModal
      :is-open="!!approvingId || !!rejectingId || !!revertingId"
      :mode="
        approvingId
          ? 'approve'
          : revertingId
            ? 'revert'
            : revisionAction || 'revise'
      "
      :is-submitting="isReviewSubmitting"
      :fast-track-eligible="Boolean(approvingRecord?.fast_track_eligible)"
      :requires-secondary-audit="
        Boolean(approvingRecord?.vendor_audit_required)
      "
      :unverified-vendors="approvingRecord?.unverified_vendors || []"
      v-model:password="confirmPassword"
      v-model:comment="rejectionComment"
      v-model:secondary-audit-confirmed="secondaryAuditConfirmed"
      v-model:secondary-audit-note="secondaryAuditNote"
      @close="
        approvingId
          ? cancelApprove()
          : revertingId
            ? cancelRevert()
            : cancelReject()
      "
      @confirm="
        approvingId
          ? confirmApprove()
          : revertingId
            ? confirmRevert()
            : confirmReject()
      "
    />

    <!-- Grant Reimbursement Payout Modal (G2-043 to G2-046) -->
    <GrantPayoutModal
      :is-open="!!grantingId"
      :record="viewingRecord || store.items.find((i) => i.id === grantingId)"
      :default-granted-by="auth.user?.name"
      :is-submitting="isReviewSubmitting"
      @close="cancelGrant"
      @confirm="confirmGrant"
    />

    <!-- Delete Confirmation Modal -->
    <DeleteConfirmModal
      v-model="isDeleteModalOpen"
      title="Delete Reimbursement Request"
      message="Are you sure you want to delete this pending reimbursement request? This action cannot be undone."
      @confirm="confirmDelete"
    />
  </div>
</template>

<style scoped>
.modal-enter-active {
  transition: opacity 0.2s ease-out;
}
.modal-leave-active {
  transition: opacity 0.15s ease-in;
}
.modal-enter-from,
.modal-leave-to {
  opacity: 0;
}

.modal-enter-active > div {
  animation: modal-pop 0.2s cubic-bezier(0.34, 1.56, 0.64, 1) both;
}
@keyframes modal-pop {
  from {
    transform: scale(0.95) translateY(8px);
    opacity: 0;
  }
  to {
    transform: scale(1) translateY(0);
    opacity: 1;
  }
}
</style>
