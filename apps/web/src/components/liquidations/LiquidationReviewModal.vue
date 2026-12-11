<script setup>
import { computed, ref, watch } from "vue";
import { X, ShieldCheck, Eye, FileText, Download, Pencil, RotateCcw } from "lucide-vue-next";
import { formatPeso, formatDate } from "@/utils/formatters";
import {
  isLiquidationOverdue,
  resolveLiquidationPrincipalBalance,
  resolveUnpaidPenalty,
  sumPenaltyRecords,
} from "@/utils/liquidationPenalties";
import { downloadSbsiReportPdf } from "@/utils/sbsiPdfGenerator";
import BaseButton from "@/components/base/BaseButton.vue";
import BaseModalTabs from "@/components/base/BaseModalTabs.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";
import DaysLeftBadge from "@/components/base/DaysLeftBadge.vue";
import BaseReceiptCard from "@/components/base/BaseReceiptCard.vue";
import UnifiedRoadmapStepper from "@/components/base/UnifiedRoadmapStepper.vue";
import BaseAuditTrail from "@/components/base/BaseAuditTrail.vue";
import SbsiReportPreviewModal from "@/components/base/SbsiReportPreviewModal.vue";
import { useLiquidationStore } from "@/stores/liquidation";
import { useReportExport } from "@/composables/useReportExport";
import {
  useCurrencyRates,
  resolveReceiptExchangeRate,
} from "@/composables/useCurrencyRates";

const props = defineProps({
  isOpen: {
    type: Boolean,
    required: true,
  },
  reviewingCase: {
    type: Object,
    default: null,
  },
  reviewStatus: {
    type: String,
    required: true,
  },
  reviewOutstandingBalance: {
    type: [Number, String],
    required: true,
  },
  reviewReceipts: {
    type: Array,
    default: () => [],
  },
  acceptedReviewTotal: {
    type: [Number, String],
    default: 0,
  },
  isReviewingOwnLiquidation: {
    type: Boolean,
    default: false,
  },
  getFileUrl: {
    type: Function,
    required: true,
  },
  formatDateOnly: {
    type: Function,
    default: formatDate,
  },
});

const emit = defineEmits(["close", "view-receipt", "reject", "approve", "revert", "navigate"]);

const liqStore = useLiquidationStore();
const { isExporting, exportReport } = useReportExport();
const { getConvertedPhpAmount } = useCurrencyRates();

function getReceiptPhpAmount(receipt) {
  const raw = Number(receipt?.amount || 0);
  const converted = getConvertedPhpAmount(
    raw,
    receipt?.currency || "PHP",
    resolveReceiptExchangeRate(receipt),
  );
  return converted ?? raw;
}

const rawLiquidationStatus = computed(() =>
  String(
    props.reviewingCase?.rawStatus || props.reviewingCase?.status || "",
  ).toLowerCase(),
);

const isReportPreviewOpen = ref(false);
const activeTab = ref("receipts");

watch(
  () => [props.reviewingCase?.id, props.isOpen],
  ([nextId, open], [prevId, wasOpen] = []) => {
    if ((open && !wasOpen) || nextId !== prevId) {
      activeTab.value = "receipts";
    }
  },
);

const auditTrailItems = computed(() => props.reviewingCase?.audit_trail || []);

const modalTabs = computed(() => [
  { key: "receipts", label: "Receipts", count: props.reviewReceipts.length },
  { key: "report", label: "Report Attachment" },
  { key: "audit", label: "Audit Trail", count: auditTrailItems.value.length },
]);

const applicantExplanation = computed(() =>
  String(
    props.reviewingCase?.shortfallExplanation ??
      props.reviewingCase?.shortfall_explanation ??
      "",
  ).trim(),
);

const reviewerAdminNote = computed(() =>
  String(
    props.reviewingCase?.adminNote ?? props.reviewingCase?.admin_note ?? "",
  ).trim(),
);

const reviewPurpose = computed(() =>
  String(
    props.reviewingCase?.purpose ||
      props.reviewingCase?.cash_advance?.purpose ||
      props.reviewingCase?.cashAdvance?.purpose ||
      "",
  ).trim(),
);
const resolvedTemplateData = computed(
  () =>
    props.reviewingCase?.reportTemplateData ||
    props.reviewingCase?.report_template_data ||
    null,
);
const resolvedReportUrl = computed(() => {
  if (!props.reviewingCase) return null;
  if (props.reviewingCase.reportUrl) return props.reviewingCase.reportUrl;
  if (props.reviewingCase.reportFilePath) {
    return props.getFileUrl(props.reviewingCase.reportFilePath) || props.reviewingCase.reportFilePath;
  }
  return null;
});
const hasReportAttachment = computed(() =>
  Boolean(
    props.reviewingCase?.reportFilePath ||
    props.reviewingCase?.reportUrl ||
    resolvedTemplateData.value,
  ),
);

function handleFallbackPdfDownload() {
  if (!resolvedTemplateData.value) return;
  downloadSbsiReportPdf(
    resolvedTemplateData.value,
    props.reviewingCase?.id ? `SBSI-liquidation-${props.reviewingCase.id}.pdf` : null,
  );
}

/* Bridge unified roadmap props from reviewingCase */
const roadmapCashAdvance = computed(() => {
  const rc = props.reviewingCase || {};
  // reviewingCase may have cash_advance nested from backend via liqStore raw, or mapped fields
  if (rc.cash_advance) return rc.cash_advance;
  if (rc.cashAdvance) return rc.cashAdvance;
  // fallback fabricate minimal cash-advance shape
  return {
    id: rc.cash_advance_id ?? rc.cashAdvanceId ?? rc.advanceId ?? rc.id,
    status: rc.cashAdvanceStatus || rc.advanceStatus || "signed",
    amount: rc.cashAdvanceAmount,
    balance: rc.outstandingBalance,
    expected_liquidation_date: rc.dueDate,
    dueDate: rc.dueDate,
    penalties_unpaid_total:
      rc.penaltiesUnpaidTotal ?? rc.penalties_unpaid_total ?? undefined,
    penalties_paid_total:
      rc.penaltiesPaidTotal ?? rc.penalties_paid_total ?? undefined,
    pending: false,
  };
});

const roadmapLiquidation = computed(() => {
  const rc = props.reviewingCase || {};
  // raw settlement if available via liqStore
  const raw = liqStore.settlements.find(
    (s) => `LIQ-${String(s.id).padStart(3, "0")}` === rc.id || String(s.id) === String(rc.databaseId)
  );
  if (raw) {
    return {
      id: raw.id,
      status: raw.status,
      revision_count: raw.revision_count,
      total_expense_amount: raw.total_expense_amount,
      penalties: raw.penalties,
    };
  }
  return {
    id: rc.databaseId ?? rc.id,
    status: props.reviewStatus,
    revision_count: rc.revision_count,
    total_expense_amount: rc.submittedReceiptTotal ?? rc.acceptedTotal,
    penalties: rc.penalties,
  };
});

const roadmapHistory = computed(() => {
  const rc = props.reviewingCase || {};
  return rc.status_history || rc.statusHistory || rc.history || rc.audit_logs || [];
});

const roadmapPenalties = computed(() => {
  const rc = props.reviewingCase || {};
  if (Array.isArray(rc.penalties)) return rc.penalties;
  if (Array.isArray(roadmapCashAdvance.value?.penalties)) return roadmapCashAdvance.value.penalties;
  return [];
});

const roadmapAging = computed(() => {
  try {
    return liqStore.calculateAging(roadmapCashAdvance.value || {});
  } catch {
    return null;
  }
});

const reviewPenaltyTotal = computed(() => {
  // Unpaid penalty only; it settles separately and is excluded from totals below.
  const ca = roadmapCashAdvance.value;
  if (
    ca &&
    (ca.penalties_unpaid_total !== undefined && ca.penalties_unpaid_total !== null ||
      ca.penalties_paid_total !== undefined && ca.penalties_paid_total !== null)
  ) {
    return resolveUnpaidPenalty(ca);
  }
  if (Number(props.reviewingCase?.penaltiesUnpaidTotal) > 0) {
    return Number(props.reviewingCase.penaltiesUnpaidTotal);
  }
  const fromRecords = sumPenaltyRecords(roadmapPenalties.value);
  if (fromRecords > 0) return fromRecords;
  const explicit = Number(
    props.reviewingCase?.penaltiesTotal ??
      roadmapCashAdvance.value?.penalties_total ??
      0,
  );
  if (Number.isFinite(explicit) && explicit > 0) return explicit;
  return Number(roadmapAging.value?.penalty || 0);
});

const reviewTotalAdvanceBalance = computed(() => {
  // Liquidated cases carry the post-audit balance (already settled to the
  // penalty residue); measure against the submission-time principal instead.
  const liquidationStatus = String(
    roadmapLiquidation.value?.status || props.reviewStatus || "",
  )
    .toLowerCase()
    .trim()
    .replace(/[\s/_-]+/g, "-");
  if (liquidationStatus === "liquidated") {
    return resolveLiquidationPrincipalBalance(
      roadmapCashAdvance.value,
      roadmapLiquidation.value,
      liqStore.settlements,
    );
  }
  // Parent supplies a principal-only outstandingBalance; only the raw
  // cash-advance fallback is penalty-inclusive and needs conversion.
  if (
    props.reviewingCase?.outstandingBalance !== undefined &&
    props.reviewingCase?.outstandingBalance !== null
  ) {
    return Number(props.reviewingCase.outstandingBalance) || 0;
  }
  const mixed = Number(
    roadmapCashAdvance.value?.outstanding_balance ??
      roadmapCashAdvance.value?.balance ??
      Number(props.reviewingCase?.cashAdvanceAmount || 0) +
        reviewPenaltyTotal.value,
  );
  return Math.max(0, Math.round((mixed - reviewPenaltyTotal.value) * 100) / 100);
});

const roadmapOverpayment = computed(() => {
  const total = Number(roadmapLiquidation.value?.total_expense_amount ?? 0);
  const bal = reviewTotalAdvanceBalance.value;
  return Math.max(0, total - bal);
});

const isCaseOverdue = computed(() =>
  isLiquidationOverdue({
    status: props.reviewStatus,
    aging: roadmapAging.value,
    penalties: roadmapPenalties.value,
    dueDate:
      props.reviewingCase?.dueDate ||
      props.reviewingCase?.expected_liquidation_date ||
      roadmapCashAdvance.value?.expected_liquidation_date,
  }),
);

function handleRoadmapNavigate(payload) {
  emit("navigate", payload);
}
</script>

<template>
  <Transition name="modal">
    <div
      v-if="isOpen && reviewingCase"
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
    >
      <div
        class="relative bg-white w-full max-w-[960px] rounded-3xl shadow-[0_20px_40px_-10px_rgba(0,0,0,0.1)] flex flex-col overflow-hidden max-h-[96vh]"
        @click.stop
      >
        <!-- Close Button -->
        <button
          @click="$emit('close')"
          class="absolute top-2 right-2 text-slate-400 hover:bg-slate-100 transition-colors p-1.5 rounded-full flex items-center justify-center z-10"
        >
          <X class="w-4 h-4" />
        </button>

        <!-- Header -->
        <div class="px-6 pt-8 pb-4 border-b border-slate-100 shrink-0">
          <div class="flex items-start justify-between gap-4">
            <div>
              <p
                data-testid="liquidation-ref-number"
                class="text-[11px] text-slate-400 uppercase tracking-wide mb-1"
              >
                Liquidation Ref #{{
                  reviewingCase.reference_no ||
                  reviewingCase.referenceNumber ||
                  reviewingCase.id
                }}
              </p>
              <h2 class="text-2xl font-bold text-slate-800">
                {{ formatPeso(reviewingCase.cashAdvanceAmount) }}
              </h2>
            </div>
            <div class="flex items-center gap-2 sm:gap-2.5 shrink-0">
              <DaysLeftBadge
                v-if="reviewingCase.dueDate || roadmapCashAdvance?.expected_liquidation_date"
                :due-date="reviewingCase.dueDate || roadmapCashAdvance?.expected_liquidation_date"
                :start-date="reviewingCase.dateOfAdvances || reviewingCase.createdAt || roadmapCashAdvance?.date"
                :status="reviewStatus"
                :is-overdue="isCaseOverdue"
              />
              <StatusBadge :status="reviewStatus" />
            </div>
          </div>
        </div>

        <!-- Content -->
        <div class="flex-1 overflow-y-auto px-6 py-5 space-y-5">
          <div v-if="String(reviewStatus).toLowerCase() === 'revise'" class="p-3 rounded-lg border border-orange-200 bg-orange-50">
            <p class="text-[11px] text-orange-600 uppercase tracking-wide font-bold">Needs Revision — Attempt {{ reviewingCase.revision_count || 1 }}/3</p>
            <p class="text-sm text-orange-800 mt-1">{{ reviewingCase.adminNote || reviewingCase.admin_note || 'Please revise per admin feedback.' }}</p>
          </div>

          <!-- UNIFIED 8-step Roadmap -->
          <UnifiedRoadmapStepper
            :cash-advance="roadmapCashAdvance"
            :liquidation="roadmapLiquidation"
            :status-history="roadmapHistory"
            :penalties="roadmapPenalties"
            :overpayment-amount="roadmapOverpayment"
            :aging="roadmapAging"
            @navigate="handleRoadmapNavigate"
          />

          <!-- Summary Section -->
          <section
            data-testid="modal-summary-section"
            class="rounded-2xl border border-slate-200 bg-slate-50/60 p-4 sm:p-5 space-y-4"
          >
            <h3 class="text-sm font-semibold text-slate-800">
              Liquidation Summary
            </h3>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3">
              <div>
                <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">
                  Employee Name
                </p>
                <p class="text-sm font-medium text-slate-700">
                  {{ reviewingCase.requestorName || "--" }}
                </p>
              </div>
              <div v-if="reviewPurpose">
                <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">
                  Purpose
                </p>
                <p class="text-sm font-medium text-slate-700">
                  {{ reviewPurpose }}
                </p>
              </div>
              <div>
                <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">
                  Advance Date
                </p>
                <p class="text-sm text-slate-700">
                  {{ formatDateOnly(reviewingCase.dateOfAdvances || roadmapCashAdvance?.date) }}
                </p>
              </div>
              <div>
                <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">
                  Due Date
                </p>
                <p class="text-sm text-slate-700">
                  {{ formatDateOnly(reviewingCase.dueDate || roadmapCashAdvance?.expected_liquidation_date) }}
                </p>
              </div>
            </div>

            <div class="pt-3 border-t border-slate-200 space-y-2.5">
              <div class="flex items-center justify-between gap-3">
                <span class="text-sm text-slate-600">Cash Advance Amount</span>
                <span class="text-sm font-semibold text-slate-700">
                  {{ formatPeso(reviewingCase.cashAdvanceAmount || 0) }}
                </span>
              </div>
              <div class="flex items-center justify-between gap-3">
                <span class="text-sm text-slate-600">Total Balance</span>
                <span class="text-sm font-semibold text-slate-800">
                  {{ formatPeso(reviewTotalAdvanceBalance) }}
                </span>
              </div>
              <div class="flex items-center justify-between gap-3">
                <span class="text-sm text-slate-600">Accepted Receipts Total</span>
                <span class="text-sm font-semibold text-primary">
                  {{ formatPeso(acceptedReviewTotal) }}
                </span>
              </div>
              <div class="flex items-center justify-between gap-3 pt-2 border-t border-slate-200">
                <span class="text-sm font-medium text-slate-700">Outstanding Balance</span>
                <span class="text-base font-bold text-primary">
                  {{ formatPeso(reviewOutstandingBalance) }}
                </span>
              </div>
              <div
                v-if="reviewPenaltyTotal > 0"
                class="flex items-center justify-between gap-3"
              >
                <span class="text-xs text-slate-500">
                  Overdue Penalty — paid separately, not settled by receipts
                </span>
                <span class="text-sm font-semibold text-danger">
                  +{{ formatPeso(reviewPenaltyTotal) }}
                </span>
              </div>
            </div>
          </section>

          <!-- Reviewer Note / Explanation Section -->
          <section
            data-testid="modal-notes-section"
            class="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5 space-y-3"
          >
            <h3 class="text-sm font-semibold text-slate-800">
              Reviewer Note / Explanation
            </h3>

            <template v-if="applicantExplanation || reviewerAdminNote">
              <div v-if="applicantExplanation" class="space-y-1">
                <p class="text-[11px] text-slate-400 uppercase tracking-wide">
                  Applicant Explanation
                </p>
                <p class="text-sm leading-relaxed text-slate-700">
                  {{ applicantExplanation }}
                </p>
              </div>
              <div
                v-if="reviewerAdminNote"
                class="space-y-1"
                :class="{ 'pt-2.5 border-t border-slate-100': applicantExplanation }"
              >
                <p class="text-[11px] text-slate-400 uppercase tracking-wide">
                  Admin Notes
                </p>
                <p class="text-sm leading-relaxed text-slate-700">
                  {{ reviewerAdminNote }}
                </p>
              </div>
            </template>

            <p v-else class="text-sm italic text-slate-400">
              No notes provided
            </p>
          </section>

          <!-- Tabs + Active Panel -->
          <div class="space-y-4 pt-4 border-t border-slate-100">
            <BaseModalTabs v-model="activeTab" :tabs="modalTabs" />

            <!-- Receipts Tab -->
            <div
              v-show="activeTab === 'receipts'"
              data-testid="modal-panel-receipts"
            >
              <div class="flex items-center justify-between gap-3 mb-3">
                <h3 class="text-sm font-medium text-slate-700">
                  Receipts ({{ reviewReceipts.length }})
                </h3>
                <BaseButton
                  data-testid="export-admin-liquidation-report-btn"
                  variant="secondary"
                  size="sm"
                  type="button"
                  :loading="isExporting"
                  :disabled="isExporting"
                  @click="exportReport('liquidation', reviewingCase.databaseId ?? reviewingCase.id)"
                >
                  <Download class="w-3.5 h-3.5" />
                  <span>{{ isExporting ? "Exporting..." : "Export Report" }}</span>
                </BaseButton>
              </div>

              <div
                v-if="reviewReceipts.length > 0"
                class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4"
              >
                <BaseReceiptCard
                  v-for="receipt in reviewReceipts"
                  :key="receipt.id"
                  :src="receipt.filePath ? getFileUrl(receipt.filePath) : (receipt.thumbnail || receipt.preview || receipt.file_url)"
                  :alt="receipt.merchantName || 'Receipt'"
                  :file-type="receipt.fileType || receipt.file_type || ''"
                  :vendor-name="receipt.merchantName || 'Receipt'"
                  :invoice-number="receipt.invoiceNumber || receipt.invoice_number || ''"
                  :status="receipt.decision === 'accepted' ? 'approved' : (receipt.decision || receipt.status || 'pending')"
                  :category="receipt.category || 'General'"
                  :event-type="receipt.eventType || receipt.event_type || ''"
                  :amount="getReceiptPhpAmount(receipt)"
                  currency="PHP"
                  @details="$emit('view-receipt', receipt)"
                />
              </div>

              <div
                v-else
                class="rounded-xl border border-dashed border-slate-200 bg-slate-50 p-6 text-center text-sm text-slate-400"
              >
                No receipts attached.
              </div>
            </div>

            <!-- Report Attachment Tab -->
            <div
              v-show="activeTab === 'report'"
              data-testid="modal-panel-report"
            >
              <div
                v-if="hasReportAttachment"
                class="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5 space-y-3"
              >
                <p class="text-[11px] text-slate-400 uppercase tracking-wide">
                  Report Attachment
                </p>
                <div class="flex flex-wrap items-center gap-3">
                  <BaseButton
                    data-testid="preview-liquidation-report-btn"
                    variant="outline"
                    size="sm"
                    type="button"
                    @click="isReportPreviewOpen = true"
                  >
                    <Eye class="w-3.5 h-3.5" />
                    <span>Preview Report</span>
                  </BaseButton>
                  <a
                    v-if="reviewingCase.reportUrl || reviewingCase.reportFilePath"
                    :href="reviewingCase.reportUrl || getFileUrl(reviewingCase.reportFilePath)"
                    target="_blank"
                    rel="noopener noreferrer"
                    data-testid="download-liquidation-report-link"
                    class="inline-flex items-center gap-2 text-sm text-primary hover:underline"
                  >
                    <FileText class="w-3.5 h-3.5" />
                    <span>View / Download Report</span>
                    <Download class="w-3 h-3" />
                  </a>
                  <BaseButton
                    v-else-if="resolvedTemplateData"
                    data-testid="download-liquidation-report-pdf-btn"
                    variant="ghost"
                    size="sm"
                    type="button"
                    @click="handleFallbackPdfDownload"
                  >
                    <Download class="w-3.5 h-3.5" />
                    <span>Download PDF</span>
                  </BaseButton>
                </div>
              </div>

              <div
                v-else
                class="rounded-xl border border-dashed border-slate-200 bg-slate-50 p-6 text-center text-sm text-slate-400"
              >
                No report attachment uploaded.
              </div>
            </div>

            <!-- Audit Trail Tab -->
            <div
              v-show="activeTab === 'audit'"
              data-testid="modal-panel-audit"
            >
              <BaseAuditTrail
                :trail="auditTrailItems"
                :entity-title="`Liquidation-#${reviewingCase.id}`"
              />
            </div>
          </div>
        </div>

        <!-- Footer -->
        <footer class="px-6 py-4 border-t border-slate-100 shrink-0">
          <div
            v-if="reviewingCase.status !== 'Liquidated' && reviewingCase.status !== 'Rejected'"
            class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"
          >
            <div class="text-sm font-semibold text-slate-500">
              Accepted receipts total:
              <span class="font-bold text-primary">{{ formatPeso(acceptedReviewTotal) }}</span>
            </div>
            <p
              v-if="isReviewingOwnLiquidation"
              class="text-sm font-semibold text-danger"
            >
              You cannot process your own liquidation settlement.
            </p>
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-end">
              <BaseButton
                v-if="rawLiquidationStatus === 'revise'"
                data-testid="revert-liquidation-btn"
                variant="secondary"
                type="button"
                class="w-full sm:w-auto"
                :disabled="isReviewingOwnLiquidation"
                @click="$emit('revert')"
              >
                <RotateCcw class="w-4 h-4" />
                <span>Revert to Pending</span>
              </BaseButton>
              <BaseButton
                data-testid="request-revision-btn"
                variant="secondary"
                type="button"
                class="w-full sm:w-auto"
                :disabled="isReviewingOwnLiquidation"
                @click="$emit('reject', 'revise')"
              >
                <Pencil class="w-4 h-4" />
                <span>Request Revision</span>
              </BaseButton>
              <BaseButton
                variant="primary"
                type="button"
                class="w-full sm:w-auto"
                :disabled="isReviewingOwnLiquidation"
                @click="$emit('approve')"
              >
                <ShieldCheck class="w-4 h-4" />
                <span>Approve</span>
              </BaseButton>
            </div>
          </div>
          <div
            v-else
            class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between"
          >
            <div class="text-sm font-semibold text-slate-500">
              Liquidation status:
              <StatusBadge :status="reviewingCase.status" />
            </div>
            <BaseButton
              v-if="
                !isReviewingOwnLiquidation &&
                ['liquidated', 'rejected'].includes(rawLiquidationStatus)
              "
              data-testid="revert-liquidation-btn"
              variant="secondary"
              type="button"
              @click="$emit('revert')"
            >
              <RotateCcw class="w-4 h-4" />
              <span>Revert to Pending</span>
            </BaseButton>
          </div>
        </footer>
      </div>
    </div>
  </Transition>

  <SbsiReportPreviewModal
    :is-open="isReportPreviewOpen"
    :template-data="resolvedTemplateData"
    fallback-type="liquidation"
    :record="reviewingCase"
    :file-url="resolvedReportUrl"
    @close="isReportPreviewOpen = false"
  />
</template>
