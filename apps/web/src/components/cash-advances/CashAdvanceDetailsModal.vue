<script setup>
import { computed, ref, watch } from "vue";
import { useAuthStore } from "@/stores/auth";
import { useCashAdvanceStore } from "@/stores/cashAdvance";
import { useLiquidationStore } from "@/stores/liquidation";
import { useToast } from "@/composables/useToast";
import { useReportExport } from "@/composables/useReportExport";
import BaseModalTabs from "@/components/base/BaseModalTabs.vue";
import BaseButton from "@/components/base/BaseButton.vue";
import ActionDropdownMenu from "@/components/base/ActionDropdownMenu.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";
import DaysLeftBadge from "@/components/base/DaysLeftBadge.vue";
import MustSignBadge from "@/components/base/MustSignBadge.vue";
import DecisionConfirmationModal from "@/components/base/DecisionConfirmationModal.vue";
import GrantPayoutModal from "@/components/reimbursements/GrantPayoutModal.vue";
import UnifiedRoadmapStepper from "@/components/base/UnifiedRoadmapStepper.vue";
import BaseAuditTrail from "@/components/base/BaseAuditTrail.vue";
import PayoutSignaturesSection from "@/components/payouts/PayoutSignaturesSection.vue";
import DisputePayoutModal from "@/components/payouts/DisputePayoutModal.vue";
import PayoutDisputeReviewModal from "@/components/payouts/PayoutDisputeReviewModal.vue";
import ImagePreviewModal from "@/components/base/ImagePreviewModal.vue";
import SbsiReportPreviewModal from "@/components/base/SbsiReportPreviewModal.vue";
import { formatPeso, formatDate } from "@/utils/formatters";
import { formatRequestedPayoutSummary } from "@/utils/payoutFormatters";
import { getFileUrl } from "@/utils/fileUtils";
import { downloadSbsiReportPdf } from "@/utils/sbsiPdfGenerator";
import {
  CA_SIGNING_GRACE_DAYS,
  computeSigningDeadline,
  sumPenaltyRecords,
  resolveAdvanceBalance,
  resolveLiquidationPrincipalBalance,
} from "@/utils/liquidationPenalties";
import {
  X,
  CheckCircle,
  Wallet,
  Download,
  FileText,
  Loader2,
  Eye,
  MapPin,
  PenTool,
  AlertTriangle,
  ShieldAlert,
  Pencil,
  RotateCcw,
  XCircle,
} from "lucide-vue-next";

const props = defineProps({
  isOpen: {
    type: Boolean,
    required: true,
  },
  record: {
    type: Object,
    default: null,
  },
});

const emit = defineEmits([
  "close",
  "view-liquidation",
  "view-cash-advance",
  "open-payout",
]);

const auth = useAuthStore();
const store = useCashAdvanceStore();
const liquidationStore = useLiquidationStore();
const { addToast } = useToast();
const { isExporting, exportReport } = useReportExport();

/** Unified roadmap helpers */
const linkedLiquidation = computed(() => {
  if (!props.record) return null;
  const found = liquidationStore.settlements.find(
    (s) => String(s.cash_advance_id) === String(props.record.id),
  );
  if (found) return found;
  return props.record.liquidation || props.record.settlement || null;
});

const combinedAuditTrail = computed(() => {
  const list = [...(props.record?.audit_trail || [])];
  if (linkedLiquidation.value?.audit_trail?.length) {
    for (const item of linkedLiquidation.value.audit_trail) {
      if (!list.some((existing) => existing.id === item.id)) {
        list.push(item);
      }
    }
  }
  return list;
});

const roadmapCashAdvance = computed(() => {
  if (!props.record) return null;
  const fromStore = store.items.find(
    (i) => String(i.id) === String(props.record.id),
  );
  return {
    ...(fromStore || {}),
    ...(props.record || {}),
    disbursement: props.record.disbursement || fromStore?.disbursement || null,
    approval_actions:
      props.record.approval_actions ||
      props.record.approvalActions ||
      fromStore?.approval_actions ||
      fromStore?.approvalActions ||
      [],
    approvalActions:
      props.record.approvalActions ||
      props.record.approval_actions ||
      fromStore?.approvalActions ||
      fromStore?.approval_actions ||
      [],
    status_history:
      props.record.status_history ||
      props.record.statusHistory ||
      fromStore?.status_history ||
      fromStore?.statusHistory ||
      [],
    statusHistory:
      props.record.statusHistory ||
      props.record.status_history ||
      fromStore?.statusHistory ||
      fromStore?.status_history ||
      [],
  };
});

const roadmapHistory = computed(() => {
  if (!props.record) return [];
  const fromStore = store.items.find(
    (i) => String(i.id) === String(props.record.id),
  );
  const target = props.record;

  const entries = [];
  const append = (list) => {
    if (Array.isArray(list)) {
      entries.push(...list);
    } else if (list && typeof list === "object") {
      entries.push(list);
    }
  };

  append(target.status_history);
  append(target.statusHistory);
  append(target.approval_actions);
  append(target.approvalActions);
  append(target.history);
  append(target.audit_logs);

  if (fromStore) {
    append(fromStore.status_history);
    append(fromStore.statusHistory);
    append(fromStore.approval_actions);
    append(fromStore.approvalActions);
  }

  const seen = new Set();
  const deduped = [];
  for (const h of entries) {
    if (!h) continue;
    const key = `${h.id || ""}-${h.status || h.action || h.to_status || ""}-${h.changed_at || h.actioned_at || h.created_at || ""}`;
    if (!seen.has(key)) {
      seen.add(key);
      deduped.push(h);
    }
  }
  return deduped;
});

const roadmapPenalties = computed(() => {
  if (!props.record) return [];
  const fromStore = store.items.find(
    (i) => String(i.id) === String(props.record.id),
  );
  const p =
    props.record.penalties ||
    props.record.penalty_logs ||
    fromStore?.penalties ||
    [];
  return Array.isArray(p) ? p : [];
});

const totalPenaltyAmount = computed(() =>
  sumPenaltyRecords(roadmapPenalties.value),
);

const roadmapAging = computed(() => {
  if (!props.record) return null;
  try {
    return liquidationStore.calculateAging(props.record);
  } catch {
    return null;
  }
});

const roadmapOverpayment = computed(() => {
  const liq = linkedLiquidation.value;
  if (!liq) {
    return Number(
      props.record?.overpayment_amount ??
        props.record?.overpaymentAmount ??
        0,
    );
  }
  // Backend hydrates the authoritative overpayment (submission-time
  // principal basis); the live balance is already settled for liquidated
  // advances, so recomputing from it would report the full expense total.
  const backendOverpayment = Number(
    liq.overpayment_amount ?? liq.overpaymentAmount ?? NaN,
  );
  if (Number.isFinite(backendOverpayment)) {
    return Math.max(0, Math.round(backendOverpayment * 100) / 100);
  }
  const total = Number(
    liq.total_expense_amount ?? liq.totalExpenseAmount ?? liq.total_amount ?? 0,
  );
  const bal = resolveLiquidationPrincipalBalance(
    props.record,
    liq,
    liquidationStore.settlements,
  );
  return Math.max(0, Math.round((total - bal) * 100) / 100);
});

const roadmapLayout = computed(() => "horizontal");

function handleRoadmapNavigate(payload) {
  const step = payload?.step;
  if (!step) return;
  if (step.domain === "liquidation") {
    if (!linkedLiquidation.value) {
      addToast({
        message: "No liquidation submitted yet for this advance.",
        type: "info",
      });
      return;
    }
    emit("view-liquidation", {
      cashAdvanceId: props.record?.id,
      liquidation: linkedLiquidation.value,
      step,
    });
  } else {
    emit("view-cash-advance", { step, record: props.record });
  }
}

const adminReviewNotes = ref("");
const confirmationAction = ref("");
const isDisbursePayoutModalOpen = ref(false);
const isDisputeModalOpen = ref(false);
const isDisputeReviewOpen = ref(false);
const isProofLoading = ref(false);
const proofLoadError = ref("");
const previewImageUrl = ref("");
const isPreviewOpen = ref(false);
const isOfficialPdfSubmitting = ref(false);
const officialPdfInputRef = ref(null);
const isAdminDecisionSubmitting = ref(false);
const adminPassword = ref("");

const documentData = ref(null);
const isLoadingDocument = ref(false);
const isReportPreviewOpen = ref(false);

const resolvedAdminNotes = computed(() => {
  const note = props.record?.adminNotes ?? props.record?.admin_notes ?? "";
  return typeof note === "string" ? note.trim() : "";
});

const resolvedTemplateData = computed(
  () =>
    props.record?.report_template_data ||
    props.record?.reportTemplateData ||
    null,
);

const resolvedDocUrl = computed(() => {
  const rawPath =
    documentData.value?.file_path ||
    props.record?.document?.file_path ||
    documentData.value?.file_url ||
    props.record?.documentUrl ||
    props.record?.document_url ||
    props.record?.document_path ||
    props.record?.file_path;

  return (
    getFileUrl(rawPath, "cash_advances") ||
    documentData.value?.file_url ||
    props.record?.documentUrl ||
    props.record?.document_url ||
    null
  );
});

const hasDocument = computed(() => {
  return Boolean(
    documentData.value?.file_name ||
      documentData.value?.file_path ||
      documentData.value?.file_url ||
      props.record?.documentFileName ||
      props.record?.document_file_name ||
      props.record?.document ||
      props.record?.documentUrl ||
      props.record?.document_url ||
      props.record?.document_path ||
      props.record?.file_path ||
      resolvedTemplateData.value,
  );
});

const documentDisplayName = computed(() => {
  return (
    documentData.value?.file_name ||
    documentData.value?.fileName ||
    documentData.value?.data?.file_name ||
    props.record?.documentFileName ||
    props.record?.document_file_name ||
    props.record?.document?.file_name ||
    props.record?.document?.fileName ||
    (hasDocument.value ? "Document Attached" : "")
  );
});

const isOwnSubmission = computed(() => {
  const currentUserId = auth?.user?.id;
  const ownerId =
    props.record?.userId ??
    props.record?.user_id ??
    props.record?.requester?.id ??
    props.record?.user?.id;

  return (
    currentUserId !== null &&
    currentUserId !== undefined &&
    ownerId !== null &&
    ownerId !== undefined &&
    String(currentUserId) === String(ownerId)
  );
});

const payoutMeta = computed(() => props.record?.payout || null);
const disbursementMeta = computed(() => props.record?.disbursement || null);

const resolvedPayoutMethod = computed(() => {
  const method =
    payoutMeta.value?.payout_method ||
    disbursementMeta.value?.payout_method ||
    props.record?.payoutMethod ||
    disbursementMeta.value?.channel ||
    null;
  const other =
    payoutMeta.value?.payout_method_other ||
    disbursementMeta.value?.payout_method_other ||
    null;
  if (method && String(method).toLowerCase() === "other" && other) {
    return other;
  }
  return method;
});

const requestedPayoutSummary = computed(() =>
  formatRequestedPayoutSummary(props.record),
);

const resolvedPayoutReference = computed(
  () =>
    payoutMeta.value?.reference_number ||
    disbursementMeta.value?.reference_number ||
    props.record?.reference_number ||
    null,
);

const resolvedGrantedBy = computed(
  () =>
    payoutMeta.value?.granted_by ||
    disbursementMeta.value?.granted_by ||
    disbursementMeta.value?.disbursed_by?.name ||
    props.record?.granted_by ||
    null,
);

const resolvedGrantedAt = computed(
  () =>
    payoutMeta.value?.granted_at ||
    disbursementMeta.value?.created_at ||
    disbursementMeta.value?.disbursement_date ||
    props.record?.disbursedAt ||
    props.record?.grantedDate ||
    props.record?.granted_at ||
    null,
);

const resolvedGranterSignature = computed(
  () =>
    payoutMeta.value?.granter_signature ||
    disbursementMeta.value?.granter_signature ||
    props.record?.granterSignature ||
    null,
);

const resolvedEmployeeSignature = computed(
  () =>
    payoutMeta.value?.employee_signature ||
    props.record?.signatureImage ||
    props.record?.signature ||
    null,
);

const resolvedAcknowledgedAt = computed(
  () =>
    payoutMeta.value?.acknowledged_at ||
    props.record?.acknowledgedAt ||
    props.record?.acknowledged_at ||
    null,
);

const hasPayoutMetadata = computed(() =>
  Boolean(
    resolvedPayoutMethod.value ||
      resolvedGrantedBy.value ||
      resolvedGranterSignature.value,
  ),
);

const showSignatureSection = computed(
  () =>
    Boolean(
      resolvedEmployeeSignature.value ||
        resolvedAcknowledgedAt.value ||
        hasPayoutMetadata.value ||
        props.record?.status === "disbursed" ||
        props.record?.status === "signed",
    ) && Boolean(isOwnSubmission.value || auth?.isAdmin),
);

const canAcknowledgeFromCurrentView = computed(
  () =>
    isOwnSubmission.value &&
    props.record?.status === "disbursed" &&
    !resolvedAcknowledgedAt.value &&
    !resolvedEmployeeSignature.value,
);

const activeDispute = computed(
  () => props.record?.active_dispute || props.record?.activeDispute || null,
);

const canOpenDispute = computed(
  () => canAcknowledgeFromCurrentView.value && !activeDispute.value,
);

const showReviewDispute = computed(
  () =>
    Boolean(auth?.isAdmin) &&
    normalizeStatus(props.record?.status) === "disputed" &&
    Boolean(activeDispute.value?.id),
);

const disbursementProof = computed(
  () =>
    props.record?.latest_pre_grant_proof ||
    props.record?.latestPreGrantProof ||
    props.record?.disbursement?.payout_proof ||
    props.record?.disbursement?.payoutProof ||
    null,
);

async function handleViewProof() {
  const recordId = props.record?.id;
  if (!recordId || !store?.fetchPayoutProofUrl || isProofLoading.value) return;
  isProofLoading.value = true;
  proofLoadError.value = "";
  try {
    const payload = await store.fetchPayoutProofUrl(recordId);
    const url = payload?.url;
    const mime = String(payload?.mime_type || "").toLowerCase();
    if (!url) throw new Error("Proof URL unavailable.");
    if (mime.startsWith("image/")) {
      previewImageUrl.value = url;
      isPreviewOpen.value = true;
    } else {
      window.open(url, "_blank", "noopener,noreferrer");
    }
  } catch (e) {
    proofLoadError.value = e.message || "Unable to load disbursement proof.";
  } finally {
    isProofLoading.value = false;
  }
}

const showOfficialPdfUpload = computed(
  () =>
    isOwnSubmission.value &&
    activeDispute.value?.status === "awaiting_official_pdf",
);

const isAwaitingSignature = computed(() => {
  const status = normalizeStatus(props.record?.status);
  const isAck = Boolean(
    resolvedAcknowledgedAt.value ||
      resolvedEmployeeSignature.value ||
      props.record?.acknowledged,
  );
  return status === "disbursed" && !isAck;
});

const showMustSignBadge = computed(() =>
  Boolean(canAcknowledgeFromCurrentView.value),
);

const signingDeadline = computed(() => {
  if (!isAwaitingSignature.value) return null;
  return computeSigningDeadline(resolvedGrantedAt.value);
});

const modalTabs = computed(() => {
  const tabs = [{ key: "report", label: "Report Attachment" }];
  if (disbursementProof.value) {
    tabs.push({ key: "proof", label: "Proof of Payment" });
  }
  tabs.push(
    { key: "signatures", label: "Signatures" },
    {
      key: "audit",
      label: "Audit Trail",
      count: combinedAuditTrail.value.length,
    },
  );
  return tabs;
});

function resolveDefaultTab() {
  return canAcknowledgeFromCurrentView.value ? "signatures" : "report";
}

const activeTab = ref(resolveDefaultTab());

watch(
  [() => props.isOpen, () => props.record?.id],
  ([open, id], [prevOpen, prevId]) => {
    if ((open && !prevOpen) || id !== prevId) {
      activeTab.value = resolveDefaultTab();
    }
  },
);

watch(
  () => props.isOpen,
  async (newVal) => {
    if (newVal) {
      adminReviewNotes.value = "";
      confirmationAction.value = "";
      isDisbursePayoutModalOpen.value = false;
      documentData.value = props.record?.document || null;
      adminPassword.value = "";
      if (liquidationStore.settlements.length === 0) {
        try {
          await liquidationStore.fetchSettlements();
        } catch (error) {
          console.error("Failed to fetch settlements for roadmap", error);
        }
      }
    }
  },
);

watch(
  () => props.record,
  (newRec) => {
    documentData.value = newRec?.document || null;
  },
);

function closeDetails() {
  isDisbursePayoutModalOpen.value = false;
  confirmationAction.value = "";
  emit("close");
}

function outstandingBalance(record) {
  return resolveAdvanceBalance(record);
}

function formatDateOnly(value) {
  if (!value) return "--";
  const formatted = formatDate(value);
  return formatted === "—" ? "--" : formatted;
}

const summaryMetadataItems = computed(() => {
  const rec = props.record;
  if (!rec) return [];

  const disbursementDateItem = {
    key: "disbursement-date",
    label: "Disbursement Date",
    value: formatDateOnly(
      rec.expected_disbursement_date || rec.expectedDisbursementDate,
    ),
    valueClass: "text-slate-700",
  };

  const dateRequestedItem = {
    key: "date-requested",
    label: "Date Requested",
    value: formatDateOnly(rec.date || rec.created_at),
    valueClass: "text-slate-700",
  };

  const settlementDueDateItem = {
    key: "settlement-due-date",
    label: "Settlement Due Date",
    value: formatDateOnly(rec.dueDate || rec.expected_liquidation_date),
    valueClass: "text-slate-700",
  };

  if (auth.isAdmin) {
    return [
      {
        key: "requestor",
        label: "Requestor",
        value:
          rec.requestedBy || rec.requester?.name || rec.user?.name || "--",
        valueClass: "font-medium text-slate-700",
      },
      dateRequestedItem,
      settlementDueDateItem,
      disbursementDateItem,
    ];
  }

  return [disbursementDateItem, dateRequestedItem, settlementDueDateItem];
});

function normalizeStatus(status) {
  const normalized = String(status || "").toLowerCase();
  const statusMap = {
    pending: "pending",
    revise: "revise",
    approved: "approved",
    disbursed: "disbursed",
    signed: "disbursed",
    liquidated: "liquidated",
    rejected: "rejected",
  };
  return statusMap[normalized] || normalized;
}

async function downloadDocument() {
  if (!props.record) return;
  if (!documentData.value && props.record.id) {
    isLoadingDocument.value = true;
    try {
      const fetched = await store.fetchDocument(props.record.id);
      if (fetched) {
        documentData.value = fetched;
      }
    } catch (error) {
      console.error("Failed to load document", error);
    } finally {
      isLoadingDocument.value = false;
    }
  }

  const fileName = documentDisplayName.value || "document.pdf";
  const rawPath =
    documentData.value?.file_path ||
    props.record?.document?.file_path ||
    documentData.value?.file_url ||
    props.record?.documentUrl ||
    props.record?.document_path ||
    props.record?.file_path;

  const resolvedUrl =
    getFileUrl(rawPath, "cash_advances") ||
    documentData.value?.file_url ||
    props.record?.documentUrl;

  if (!resolvedUrl && resolvedTemplateData.value) {
    try {
      downloadSbsiReportPdf(
        resolvedTemplateData.value,
        props.record?.id ? `SBSI-cash-advance-${props.record.id}.pdf` : null,
      );
      return;
    } catch (error) {
      console.error("PDF generation failed", error);
      addToast({
        message: "Failed to download document.",
        type: "error",
      });
      return;
    }
  }

  const fileUrl = resolvedUrl || "/mock_receipt.png";

  try {
    const a = document.createElement("a");
    a.href = fileUrl;
    a.download = fileName;
    a.target = "_blank";
    a.rel = "noopener noreferrer";
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
  } catch (error) {
    console.error("Download failed", error);
    addToast({
      message: "Failed to download document.",
      type: "error",
    });
  }
}

function requestConfirmation(action) {
  if (
    isOwnSubmission.value &&
    ["approve", "revise", "reject", "disburse", "revert"].includes(action)
  ) {
    addToast({
      message: "You cannot process your own request.",
      type: "error",
    });
    return;
  }

  if (action === "disburse") {
    isDisbursePayoutModalOpen.value = true;
    return;
  }

  confirmationAction.value = action;
}

function cancelConfirmation() {
  confirmationAction.value = "";
}

const adminFooterActions = computed(() => [
  {
    label: "Request Revision",
    icon: Pencil,
    visible: true,
    handler: () => requestConfirmation("revise"),
  },
  {
    label: "Reject",
    icon: XCircle,
    visible: true,
    variant: "danger",
    handler: () => requestConfirmation("reject"),
  },
  {
    label: "Revert to Pending",
    icon: RotateCcw,
    visible: normalizeStatus(props.record?.status) === "revise",
    handler: () => requestConfirmation("revert"),
  },
]);

function cancelDisbursePayout() {
  isDisbursePayoutModalOpen.value = false;
}

async function handleConfirmDisbursePayout(payoutPayload) {
  if (!props.record || isAdminDecisionSubmitting.value) return;

  try {
    isAdminDecisionSubmitting.value = true;
    await store.disburseRequest(props.record.id, payoutPayload);
    addToast({
      message: "Request successfully disbursed",
      type: "success",
    });
    isDisbursePayoutModalOpen.value = false;
    closeDetails();
  } catch (error) {
    addToast({ message: error.message || "Action failed", type: "error" });
  } finally {
    isAdminDecisionSubmitting.value = false;
  }
}

function handleDisputeSubmitted() {
  isDisputeModalOpen.value = false;
  addToast({
    message: "Funds Not Received dispute submitted. Your signing clock is paused while under review.",
    type: "success",
  });
  closeDetails();
}

function handleDisputeResolved() {
  isDisputeReviewOpen.value = false;
  addToast({ message: "Dispute resolved successfully", type: "success" });
  closeDetails();
}

function handleDisputeUpdated() {
  isDisputeReviewOpen.value = false;
  closeDetails();
}

async function handleOfficialPdfChange(event) {
  const file = event?.target?.files?.[0] || null;
  if (!file || !activeDispute.value?.id || isOfficialPdfSubmitting.value) return;
  isOfficialPdfSubmitting.value = true;
  try {
    await store.uploadCashAdvanceOfficialDisputePdf(activeDispute.value.id, file);
    addToast({ message: "Official statement PDF uploaded successfully", type: "success" });
    closeDetails();
  } catch (error) {
    addToast({ message: error.message || "Failed to upload official statement PDF", type: "error" });
  } finally {
    isOfficialPdfSubmitting.value = false;
    if (event?.target) event.target.value = "";
  }
}

async function confirmAdminDecision() {
  if (!props.record) return;

  const id = props.record.id;

  if (!adminPassword.value?.trim()) {
    addToast({
      message: "Password is required to confirm this action.",
      type: "error",
    });
    return;
  }

  try {
    isAdminDecisionSubmitting.value = true;
    if (confirmationAction.value === "approve") {
      await store.approveRequest(
        id,
        adminReviewNotes.value,
        adminPassword.value,
      );
    } else if (
      confirmationAction.value === "revise" ||
      confirmationAction.value === "reject"
    ) {
      const reason =
        adminReviewNotes.value ||
        (confirmationAction.value === "revise"
          ? "Revision requested by admin"
          : "Rejected by admin");
      await store.rejectRequest(
        id,
        reason,
        confirmationAction.value,
        adminPassword.value,
      );
    } else if (confirmationAction.value === "revert") {
      await store.revertRequest(
        id,
        adminReviewNotes.value.trim(),
        adminPassword.value,
      );
    }

    addToast({
      message:
        confirmationAction.value === "revert"
          ? "Cash advance reverted to pending."
          : `Request successfully ${confirmationAction.value}d`,
      type: "success",
    });
    adminPassword.value = "";
    confirmationAction.value = "";
    closeDetails();
  } catch (error) {
    addToast({ message: error.message || "Action failed", type: "error" });
  } finally {
    isAdminDecisionSubmitting.value = false;
  }
}
</script>

<template>
  <div v-if="isOpen && record">
    <div
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
    >
      <div
        class="relative bg-white w-full max-w-[960px] rounded-3xl shadow-[0_20px_40px_-10px_rgba(0,0,0,0.1)] flex flex-col overflow-hidden max-h-[96vh]"
        @click.stop
      >
        <!-- Close Button -->
        <button
          type="button"
          class="absolute top-2 right-2 text-slate-400 hover:bg-slate-100 transition-colors p-1.5 rounded-full flex items-center justify-center z-10"
          @click="closeDetails"
        >
          <X class="w-4 h-4" />
        </button>

        <!-- Sticky Header -->
        <div class="px-6 pt-8 pb-4 border-b border-slate-100 shrink-0">
          <div class="flex items-start justify-between gap-4 pr-6">
            <div>
              <p
                data-testid="cash-advance-ref-number"
                class="text-[11px] text-slate-400 uppercase tracking-wide mb-1"
              >
                Cash Advance Ref #{{ record.reference_no || record.id }}
              </p>
              <div class="flex flex-wrap items-center gap-2.5">
                <h2 class="text-2xl font-bold text-slate-800">
                  {{ formatPeso(record.amount) }}
                </h2>
                <span
                  v-if="record.source_system === 'prs' || record.itinerary_id"
                  class="inline-flex items-center gap-1 rounded-full border border-teal-200 bg-teal-50 px-2.5 py-0.5 text-[11px] font-semibold text-teal-700"
                >
                  <MapPin class="w-3 h-3" aria-hidden="true" />
                  <span>From PRS</span>
                </span>
                <span
                  v-if="record.itinerary_id"
                  class="inline-flex items-center gap-1 rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 text-[11px] font-semibold text-slate-700"
                >
                  Planned Activity #{{ record.itinerary_id }}
                </span>
              </div>
            </div>
            <div class="flex flex-wrap items-center justify-end gap-2 shrink-0">
              <MustSignBadge
                v-if="showMustSignBadge"
                data-testid="cash-advance-must-sign-badge"
              />
              <DaysLeftBadge
                v-if="signingDeadline"
                variant="signing"
                :due-date="signingDeadline"
                :start-date="resolvedGrantedAt"
                :total-days="CA_SIGNING_GRACE_DAYS"
              />
              <StatusBadge :status="record.status" />
            </div>
          </div>
        </div>

        <!-- Single Scrollable Body: Banners -> Roadmap -> Summary -> Notes -> Tabs -->
        <div class="flex-1 overflow-y-auto px-6 py-5 space-y-5">
          <!-- 1. Alert / Status Banners -->
          <div
            v-if="normalizeStatus(record.status) === 'revise'"
            class="p-3 rounded-lg border border-orange-200 bg-orange-50"
          >
            <p class="text-[11px] text-orange-600 uppercase tracking-wide font-bold">
              Needs Revision — Attempt {{ record.revision_count || 1 }}/3
            </p>
            <p class="text-sm text-orange-800 mt-1">
              {{
                resolvedAdminNotes ||
                (auth.isAdmin
                  ? "Awaiting employee revision."
                  : "Please revise per admin feedback and resubmit.")
              }}
            </p>
            <p v-if="!auth.isAdmin" class="text-[11px] text-orange-700/70 mt-1">
              Edit your request via the pencil icon — it will return to Pending.
            </p>
          </div>
          <div
            v-else-if="normalizeStatus(record.status) === 'rejected'"
            class="p-3 rounded-lg border border-red-100 bg-red-50"
          >
            <p class="text-[11px] text-red-600 uppercase tracking-wide font-bold">
              Rejected — Revision limit exceeded ({{ record.revision_count || 4 }}/3)
            </p>
            <p class="text-sm text-red-700 mt-1">
              {{
                resolvedAdminNotes ||
                (auth.isAdmin
                  ? "Terminal rejection."
                  : "This request can no longer be edited.")
              }}
            </p>
          </div>

          <!-- 2. Unified 8-Step Roadmap -->
          <UnifiedRoadmapStepper
            :cash-advance="roadmapCashAdvance"
            :liquidation="linkedLiquidation"
            :status-history="roadmapHistory"
            :penalties="roadmapPenalties"
            :overpayment-amount="roadmapOverpayment"
            :aging="roadmapAging"
            :layout="roadmapLayout"
            @navigate="handleRoadmapNavigate"
          />

          <!-- 3. Summary Section (Always Visible) -->
          <section
            data-testid="modal-summary-section"
            class="rounded-2xl border border-slate-200 bg-slate-50/60 p-4 sm:p-5 space-y-4"
          >
            <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">
              Request Summary
            </p>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3">
              <div
                v-for="item in summaryMetadataItems"
                :key="item.key"
                :data-testid="`summary-${item.key}`"
              >
                <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">
                  {{ item.label }}
                </p>
                <p class="text-sm" :class="item.valueClass">
                  {{ item.value }}
                </p>
              </div>
              <div :class="record.contract_id ? '' : 'sm:col-span-2'">
                <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">
                  Purpose
                </p>
                <p class="text-sm text-slate-700">
                  {{ record.purpose || "--" }}
                </p>
              </div>
              <div v-if="requestedPayoutSummary" data-testid="summary-requested-payout">
                <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">
                  Requested Payout Method
                </p>
                <p class="text-sm font-medium text-slate-700 tabular-nums">
                  {{ requestedPayoutSummary }}
                </p>
              </div>
              <div v-if="record.contract_id">
                <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">
                  Linked CMS Contract
                </p>
                <p class="text-sm text-slate-700">
                  {{
                    record.client_name
                      ? `${record.client_name} (Contract #${record.contract_id})`
                      : `Contract #${record.contract_id}`
                  }}
                </p>
              </div>
            </div>

            <div class="border-t border-slate-200/80 pt-3.5 space-y-2">
              <div class="flex items-center justify-between text-sm">
                <span class="text-slate-500">Requested Amount</span>
                <span class="font-medium text-slate-800">{{
                  formatPeso(record.amount)
                }}</span>
              </div>
              <div
                v-if="totalPenaltyAmount > 0"
                class="flex items-center justify-between text-sm"
              >
                <span class="text-rose-600">Overdue Penalty</span>
                <span class="font-medium text-rose-600">{{
                  formatPeso(totalPenaltyAmount)
                }}</span>
              </div>
              <div
                class="flex items-center justify-between text-sm pt-1 border-t border-slate-200/60"
              >
                <span class="font-semibold text-slate-700">
                  Outstanding Balance
                </span>
                <span class="font-bold text-primary">{{
                  formatPeso(outstandingBalance(record))
                }}</span>
              </div>
            </div>
          </section>

          <!-- 4. Reviewer Note / Explanation Section (Always Visible) -->
          <section
            data-testid="modal-notes-section"
            class="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5 space-y-1.5"
          >
            <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">
              Reviewer / Admin Note
            </p>
            <p
              v-if="resolvedAdminNotes"
              class="text-sm text-slate-700 whitespace-pre-line"
            >
              {{ resolvedAdminNotes }}
            </p>
            <p v-else class="text-sm italic text-slate-400">
              No notes provided
            </p>
          </section>

          <!-- 5. Tabs + Active Tab Panel -->
          <div class="space-y-4 pt-4 border-t border-slate-100">
            <BaseModalTabs v-model="activeTab" :tabs="modalTabs" />

            <!-- Report Attachment Tab -->
            <section
              v-if="activeTab === 'report'"
              data-testid="modal-panel-report"
              class="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5"
            >
              <div v-if="hasDocument" class="space-y-2.5">
                <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">
                  Report Attachment
                </p>
                <div class="flex flex-wrap items-center gap-3">
                  <BaseButton
                    data-testid="preview-cash-advance-report-btn"
                    variant="outline"
                    size="sm"
                    type="button"
                    @click="isReportPreviewOpen = true"
                  >
                    <Eye class="w-3.5 h-3.5" />
                    <span>Preview Report</span>
                  </BaseButton>
                  <a
                    role="button"
                    tabindex="0"
                    data-testid="download-cash-advance-report-btn"
                    class="inline-flex max-w-full items-center gap-2 text-sm text-primary hover:underline cursor-pointer group"
                    :class="{ 'opacity-70 pointer-events-none': isLoadingDocument }"
                    :title="documentDisplayName"
                    @click.stop.prevent="downloadDocument"
                    @keydown.enter.stop.prevent="downloadDocument"
                    @keydown.space.stop.prevent="downloadDocument"
                  >
                    <FileText class="w-3.5 h-3.5 shrink-0" />
                    <span class="truncate max-w-[260px] sm:max-w-[420px]">{{
                      documentDisplayName || "Download PDF"
                    }}</span>
                    <Loader2
                      v-if="isLoadingDocument"
                      class="w-3 h-3 shrink-0 animate-spin"
                    />
                    <Download v-else class="w-3 h-3 shrink-0" />
                  </a>
                </div>
              </div>

              <div v-else-if="isLoadingDocument" class="space-y-2">
                <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">
                  Report Attachment
                </p>
                <div class="h-4 w-40 animate-pulse rounded bg-slate-200"></div>
              </div>

              <div
                v-else
                class="rounded-xl border border-dashed border-slate-200 bg-slate-50/50 px-4 py-6 text-center text-sm text-slate-500"
              >
                No report attachment uploaded.
              </div>
            </section>

            <!-- Proof of Payment Tab -->
            <section
              v-else-if="activeTab === 'proof' && disbursementProof"
              data-testid="proof-of-payment-panel"
              class="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5"
            >
              <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <div class="flex items-center gap-2.5 min-w-0">
                  <div
                    class="h-9 w-9 rounded-lg bg-primary/10 text-primary flex items-center justify-center shrink-0"
                  >
                    <FileText class="w-4 h-4" />
                  </div>
                  <div class="min-w-0">
                    <p class="text-sm font-medium text-slate-800">
                      Disbursement Proof ({{ auth.isAdmin ? "Raw" : "Masked Copy" }})
                    </p>
                    <p class="text-xs text-slate-500">
                      {{ disbursementProof.proof_stage === "redisbursement" ? "Re-disbursement" : "Disbursement" }}
                      <template v-if="disbursementProof.reference_number">
                        · {{ disbursementProof.reference_number }}
                      </template>
                    </p>
                  </div>
                </div>
                <BaseButton
                  data-testid="view-cash-advance-proof-btn"
                  variant="secondary"
                  size="sm"
                  type="button"
                  :loading="isProofLoading"
                  @click="handleViewProof"
                >
                  <Eye class="w-3.5 h-3.5" />
                  <span>View Proof</span>
                </BaseButton>
              </div>
              <dl class="mt-4 grid grid-cols-2 lg:grid-cols-4 gap-3 text-sm">
                <div>
                  <dt class="text-[11px] uppercase tracking-wide text-slate-400">Amount</dt>
                  <dd class="font-medium text-slate-800">
                    {{ formatPeso(record.amount || 0) }}
                  </dd>
                </div>
                <div>
                  <dt class="text-[11px] uppercase tracking-wide text-slate-400">Payout Method</dt>
                  <dd class="font-medium text-slate-800">
                    {{ record.disbursement?.payout_method || record.disbursement?.channel || record.payout_method || "—" }}
                  </dd>
                </div>
                <div>
                  <dt class="text-[11px] uppercase tracking-wide text-slate-400">Date Uploaded</dt>
                  <dd class="font-medium text-slate-800">
                    {{ disbursementProof.created_at ? formatDateOnly(disbursementProof.created_at) : "—" }}
                  </dd>
                </div>
                <div>
                  <dt class="text-[11px] uppercase tracking-wide text-slate-400">Reference No.</dt>
                  <dd class="font-medium text-slate-800">
                    {{ disbursementProof.reference_number || "—" }}
                  </dd>
                </div>
              </dl>
              <p v-if="proofLoadError" class="mt-3 text-xs text-red-600" role="alert">
                {{ proofLoadError }}
              </p>
            </section>

            <!-- Signatures Tab -->
            <section
              v-else-if="activeTab === 'signatures'"
              data-testid="modal-panel-signatures"
              class="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5"
            >
              <PayoutSignaturesSection
                v-if="isOwnSubmission || auth.isAdmin"
                :is-disbursed="showSignatureSection"
                :payout-method="resolvedPayoutMethod || ''"
                :reference-number="resolvedPayoutReference || ''"
                :granted-by="resolvedGrantedBy || ''"
                :granted-at="resolvedGrantedAt || ''"
                :granter-signature="resolvedGranterSignature || ''"
                :employee-signature="resolvedEmployeeSignature || ''"
                :acknowledged-at="resolvedAcknowledgedAt || ''"
                :amount="record.amount || 0"
                :currency="record.currency || 'PHP'"
                :can-acknowledge="canAcknowledgeFromCurrentView"
                :is-admin="auth.isAdmin"
                certify-label="cash advance"
                empty-message="Signatures and payout details will appear once the cash advance is disbursed."
              />
              <div
                v-else
                class="rounded-xl border border-dashed border-slate-200 bg-slate-50/50 px-4 py-6 text-center text-sm text-slate-500"
              >
                Signatures and payout details will appear once the cash advance is disbursed.
              </div>
            </section>

            <!-- Audit Trail Tab -->
            <section
              v-else-if="activeTab === 'audit'"
              data-testid="modal-panel-audit"
            >
              <BaseAuditTrail
                :trail="combinedAuditTrail"
                :entity-title="`Cash-Advance-#${record.id}`"
              />
            </section>
          </div>
        </div>

        <!-- 6. Sticky Footer (Admin) -->
        <footer
          v-if="auth.isAdmin"
          class="px-6 py-4 border-t border-slate-100 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between shrink-0"
        >
          <BaseButton
            data-testid="export-cash-advance-report-btn"
            variant="secondary"
            type="button"
            class="sm:w-auto"
            :loading="isExporting"
            :disabled="isExporting"
            @click="exportReport('cash-advance', record.id)"
          >
            <Download class="w-4 h-4" />
            <span>{{ isExporting ? "Exporting..." : "Export Report" }}</span>
          </BaseButton>

          <template v-if="['pending', 'revise', 'approved', 'rejected'].includes(normalizeStatus(record.status))">
            <p
              v-if="isOwnSubmission"
              class="text-sm text-danger text-center sm:text-right"
            >
              You cannot process your own request.
            </p>
            <div
              v-else
              class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-end"
            >
              <template v-if="['pending', 'revise'].includes(normalizeStatus(record.status))">
                <div class="w-full sm:w-auto">
                  <ActionDropdownMenu
                    label="Actions"
                    side="top"
                    align="end"
                    :actions="adminFooterActions"
                  />
                </div>
                <button
                  class="w-full sm:w-auto py-2.5 px-5 bg-primary text-white text-sm font-medium rounded-lg hover:bg-primary/90 transition-colors shadow-sm flex items-center justify-center gap-2"
                  type="button"
                  @click="requestConfirmation('approve')"
                >
                  <CheckCircle class="w-4 h-4" />
                  Approve
                </button>
              </template>
              <template v-if="normalizeStatus(record.status) === 'approved'">
                <BaseButton
                  v-if="!record.disbursement"
                  data-testid="revert-cash-advance-btn"
                  variant="secondary"
                  type="button"
                  class="w-full sm:w-auto"
                  @click="requestConfirmation('revert')"
                >
                  <RotateCcw class="w-4 h-4" />
                  <span>Revert to Pending</span>
                </BaseButton>
                <button
                  class="w-full sm:w-auto py-2.5 px-5 bg-primary text-white text-sm font-medium rounded-lg hover:bg-primary/90 transition-colors shadow-sm flex items-center justify-center gap-2"
                  type="button"
                  @click="requestConfirmation('disburse')"
                >
                  <Wallet class="w-4 h-4" />
                  Disburse
                </button>
              </template>
              <template v-if="normalizeStatus(record.status) === 'rejected'">
                <BaseButton
                  v-if="!record.disbursement"
                  data-testid="revert-cash-advance-btn"
                  variant="secondary"
                  type="button"
                  class="w-full sm:w-auto"
                  @click="requestConfirmation('revert')"
                >
                  <RotateCcw class="w-4 h-4" />
                  <span>Revert to Pending</span>
                </BaseButton>
              </template>
            </div>
          </template>
          <BaseButton
            v-if="showReviewDispute"
            data-testid="review-cash-advance-dispute-btn"
            variant="primary"
            type="button"
            class="sm:w-auto"
            @click="isDisputeReviewOpen = true"
          >
            <ShieldAlert class="w-4 h-4" />
            <span>Review Dispute</span>
          </BaseButton>
          <BaseButton
            v-if="canAcknowledgeFromCurrentView"
            data-testid="open-payout-acknowledge-btn"
            variant="primary"
            type="button"
            class="sm:w-auto"
            @click="emit('open-payout', record)"
          >
            <PenTool class="w-4 h-4" />
            <span>Acknowledge</span>
          </BaseButton>
        </footer>

        <!-- 6. Sticky Footer (Employee) -->
        <footer
          v-else
          class="px-6 py-4 border-t border-slate-100 flex flex-wrap items-center justify-between gap-3 text-xs text-slate-500 shrink-0"
        >
          <div class="flex items-center gap-4">
            <p>
              <span class="font-bold uppercase tracking-widest">Requested</span>
              <span class="ml-2 font-semibold text-slate-800">{{
                formatDateOnly(record.date)
              }}</span>
            </p>
            <p>
              <span class="font-bold uppercase tracking-widest">Updated</span>
              <span class="ml-2 font-semibold text-slate-800">{{
                formatDateOnly(record.updatedAt)
              }}</span>
            </p>
          </div>
          <div class="flex items-center gap-2">
            <BaseButton
              data-testid="export-cash-advance-report-btn"
              variant="secondary"
              size="sm"
              type="button"
              :loading="isExporting"
              :disabled="isExporting"
              @click="exportReport('cash-advance', record.id)"
            >
              <Download class="w-3.5 h-3.5" />
              <span>{{ isExporting ? "Exporting..." : "Export Report" }}</span>
            </BaseButton>
            <BaseButton
              v-if="canOpenDispute"
              data-testid="open-cash-advance-dispute-btn"
              variant="secondary"
              size="sm"
              type="button"
              @click="isDisputeModalOpen = true"
            >
              <AlertTriangle class="w-3.5 h-3.5" />
              <span>Funds Not Received</span>
            </BaseButton>
            <template v-if="showOfficialPdfUpload">
              <input
                ref="officialPdfInputRef"
                type="file"
                accept=".pdf,application/pdf"
                class="sr-only"
                aria-label="Upload official statement PDF"
                @change="handleOfficialPdfChange"
              />
              <BaseButton
                data-testid="upload-cash-advance-official-pdf-btn"
                variant="secondary"
                size="sm"
                type="button"
                :loading="isOfficialPdfSubmitting"
                :disabled="isOfficialPdfSubmitting"
                @click="officialPdfInputRef?.click()"
              >
                <span>{{ isOfficialPdfSubmitting ? "Uploading..." : "Upload Official Statement" }}</span>
              </BaseButton>
            </template>
            <BaseButton
              v-if="canAcknowledgeFromCurrentView"
              data-testid="open-payout-acknowledge-btn"
              variant="primary"
              size="sm"
              type="button"
              @click="emit('open-payout', record)"
            >
              <PenTool class="w-3.5 h-3.5" />
              <span>Acknowledge</span>
            </BaseButton>
          </div>
        </footer>
      </div>
    </div>

    <!-- Admin Decision Confirmation -->
    <DecisionConfirmationModal
      :is-open="!!confirmationAction"
      :mode="confirmationAction || 'approve'"
      :is-submitting="isAdminDecisionSubmitting"
      v-model:password="adminPassword"
      v-model:comment="adminReviewNotes"
      @close="cancelConfirmation"
      @confirm="confirmAdminDecision"
    />

    <!-- Cash Advance Disbursement Payout Modal -->
    <GrantPayoutModal
      :is-open="isDisbursePayoutModalOpen"
      :record="record"
      :default-granted-by="auth?.user?.name || ''"
      :is-submitting="isAdminDecisionSubmitting"
      :is-cash-advance="true"
      title="Disburse Cash Advance"
      confirm-title="Confirm Cash Advance Handover"
      submit-label="Submit Disbursement"
      confirm-label="Confirm & Disburse"
      @close="cancelDisbursePayout"
      @confirm="handleConfirmDisbursePayout"
    />

    <!-- Cash Advance Funds Not Received Dispute -->
    <DisputePayoutModal
      :is-open="isDisputeModalOpen"
      :record="record"
      :is-cash-advance="true"
      @close="isDisputeModalOpen = false"
      @submitted="handleDisputeSubmitted"
    />
    <ImagePreviewModal
      v-model="isPreviewOpen"
      :src="previewImageUrl"
      title="Proof of Payment"
    />
    <PayoutDisputeReviewModal
      :is-open="isDisputeReviewOpen"
      :dispute-id="activeDispute?.id ?? null"
      :is-cash-advance="true"
      @close="isDisputeReviewOpen = false"
      @resolved="handleDisputeResolved"
      @updated="handleDisputeUpdated"
    />

    <!-- SBSI Report Preview Modal -->
    <SbsiReportPreviewModal
      :is-open="isReportPreviewOpen"
      :template-data="resolvedTemplateData"
      fallback-type="cash-advance"
      :record="record"
      :file-url="resolvedDocUrl"
      @close="isReportPreviewOpen = false"
    />
  </div>
</template>
