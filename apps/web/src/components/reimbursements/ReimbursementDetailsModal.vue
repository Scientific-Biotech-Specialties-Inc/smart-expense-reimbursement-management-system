<script setup>
import { computed, ref, watch } from "vue";
import { useAuthStore } from "@/stores/auth";
import { formatAmount, formatDate } from "@/utils/formatters";
import BaseButton from "@/components/base/BaseButton.vue";
import BaseModalTabs from "@/components/base/BaseModalTabs.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";
import DaysLeftBadge from "@/components/base/DaysLeftBadge.vue";
import MustSignBadge from "@/components/base/MustSignBadge.vue";
import BaseReceiptImage from "@/components/base/BaseReceiptImage.vue";
import BaseAuditTrail from "@/components/base/BaseAuditTrail.vue";
import PayoutSignaturesSection from "@/components/payouts/PayoutSignaturesSection.vue";
import SbsiReportPreviewModal from "@/components/base/SbsiReportPreviewModal.vue";
import { isPayoutAcknowledged } from "@/composables/payouts/usePayoutFilters";
import { useReportExport } from "@/composables/useReportExport";
import { useHorizontalScroll } from "@/composables/useHorizontalScroll";
import { useToast } from "@/composables/useToast";
import { downloadSbsiReportPdf } from "@/utils/sbsiPdfGenerator";
import {
  CA_SIGNING_GRACE_DAYS,
  computeSigningDeadline,
} from "@/utils/liquidationPenalties";
import {
  X,
  FileText,
  Download,
  Eye,
  MapPin,
  Ticket,
  Wallet,
  PenTool,
  RotateCcw,
} from "lucide-vue-next";

const props = defineProps({
  viewingRecord: {
    type: Object,
    default: null,
  },
  modalLoading: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits([
  "close",
  "view-receipt-details",
  "reject",
  "approve",
  "grant",
  "revert",
  "edit",
  "open-payout",
]);

const auth = useAuthStore();
const { isExporting, exportReport } = useReportExport();
const { addToast } = useToast();
const previewReportOpen = ref(false);

const isOwnSubmission = computed(() => {
  const currentUserId = auth.user?.id;
  const ownerId =
    props.viewingRecord?.user?.id ??
    props.viewingRecord?.user_id ??
    props.viewingRecord?.userId ??
    props.viewingRecord?.submitted_by;

  return (
    currentUserId !== null &&
    currentUserId !== undefined &&
    ownerId !== null &&
    ownerId !== undefined &&
    String(currentUserId) === String(ownerId)
  );
});

const payoutMeta = computed(() => props.viewingRecord?.payout || null);

const resolvedPayoutMethod = computed(() => {
  const method =
    payoutMeta.value?.payout_method ||
    props.viewingRecord?.payout_method ||
    props.viewingRecord?.payoutMethod ||
    null;
  const other =
    payoutMeta.value?.payout_method_other ||
    props.viewingRecord?.payout_method_other ||
    null;
  if (method && String(method).toLowerCase() === "other" && other) {
    return other;
  }
  return method;
});

const resolvedGrantedBy = computed(
  () =>
    payoutMeta.value?.granted_by ||
    props.viewingRecord?.granted_by ||
    null,
);

const resolvedGrantedAt = computed(
  () =>
    payoutMeta.value?.granted_at ||
    props.viewingRecord?.granted_at ||
    props.viewingRecord?.grantedDate ||
    null,
);

const resolvedGranterSignature = computed(
  () =>
    payoutMeta.value?.granter_signature ||
    props.viewingRecord?.granter_signature ||
    props.viewingRecord?.granterSignature ||
    null,
);

const resolvedEmployeeSignature = computed(
  () =>
    payoutMeta.value?.employee_signature ||
    props.viewingRecord?.employee_signature ||
    props.viewingRecord?.signatureImage ||
    props.viewingRecord?.signature ||
    null,
);

const resolvedAcknowledgedAt = computed(
  () =>
    payoutMeta.value?.acknowledged_at ||
    props.viewingRecord?.acknowledged_at ||
    props.viewingRecord?.acknowledgedAt ||
    null,
);

const isGrantedStatus = computed(
  () => normalizeStatus(props.viewingRecord?.status) === "granted",
);

const showSignatureSection = computed(
  () =>
    Boolean(
      resolvedEmployeeSignature.value ||
        resolvedAcknowledgedAt.value ||
        resolvedPayoutMethod.value ||
        resolvedGrantedBy.value ||
        resolvedGranterSignature.value ||
        isGrantedStatus.value,
    ) && Boolean(isOwnSubmission.value || auth.isAdmin),
);

const canAcknowledgeFromCurrentView = computed(() =>
  Boolean(
    props.viewingRecord &&
      isOwnSubmission.value &&
      isGrantedStatus.value &&
      !isPayoutAcknowledged(props.viewingRecord),
  ),
);

const isAwaitingSignature = computed(() =>
  Boolean(
    props.viewingRecord &&
      isGrantedStatus.value &&
      !isPayoutAcknowledged(props.viewingRecord),
  ),
);

const signingDeadline = computed(() => {
  if (!isAwaitingSignature.value) return null;
  return computeSigningDeadline(resolvedGrantedAt.value);
});

function resolveDefaultTab() {
  return canAcknowledgeFromCurrentView.value ? "signatures" : "receipts";
}

const activeTab = ref(resolveDefaultTab());

watch(
  () => props.viewingRecord,
  () => {
    previewReportOpen.value = false;
    activeTab.value = resolveDefaultTab();
  },
);

function handleDownloadGeneratedReport() {
  if (!props.viewingRecord?.report_template_data) return;
  try {
    downloadSbsiReportPdf(
      props.viewingRecord.report_template_data,
      props.viewingRecord.id
        ? `SBSI-reimbursement-${props.viewingRecord.id}.pdf`
        : null,
    );
  } catch (error) {
    console.error("Failed to download generated reimbursement report:", error);
    addToast({
      message: "Failed to generate PDF report for download.",
      type: "error",
    });
  }
}

const scrollContainerRef = ref(null);
const { canScrollLeft, canScrollRight, scrollToActive } = useHorizontalScroll(
  scrollContainerRef,
  {
    activeSelector: '[aria-current="step"]',
    autoScrollOnMount: true,
  },
);

watch(
  () => props.viewingRecord?.status,
  () => {
    scrollToActive();
  },
);

const activeReceiptItems = computed(() => props.viewingRecord?.receipts || []);

const modalTabs = computed(() => [
  {
    key: "receipts",
    label: "Receipts",
    count: activeReceiptItems.value.length,
  },
  { key: "report", label: "Report Attachment" },
  { key: "signatures", label: "Signatures" },
  {
    key: "audit",
    label: "Audit Trail",
    count: (props.viewingRecord?.audit_trail || []).length,
  },
]);

const hasReportAttachment = computed(() =>
  Boolean(
    props.viewingRecord?.report_url ||
    props.viewingRecord?.report_file_path ||
    props.viewingRecord?.report_template_data,
  ),
);

const userCommentText = computed(() =>
  props.viewingRecord?.user_comment
    ? String(props.viewingRecord.user_comment).trim()
    : "",
);

const reviewerNoteText = computed(() =>
  String(
    props.viewingRecord?.admin_notes ||
      props.viewingRecord?.rejection_comment ||
      "",
  ).trim(),
);

function normalizeStatus(status) {
  const normalized = String(status || "").toLowerCase();
  const statusMap = {
    submitted: "pending",
    review: "pending",
    draft: "pending",
    reject: "rejected",
    rejected: "rejected",
    paid: "granted",
    processing: "processing",
  };
  return statusMap[normalized] || normalized;
}

function categoryName(record) {
  return (
    record?.expense_category?.name ||
    record?.category?.name ||
    record?.category ||
    "Uncategorized"
  );
}
</script>

<template>
  <Transition name="modal">
    <div
      v-if="viewingRecord"
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
    >
      <div
        class="relative bg-white w-full max-w-[960px] rounded-3xl shadow-[0_20px_40px_-10px_rgba(0,0,0,0.1)] flex flex-col overflow-hidden max-h-[96vh]"
        @click.stop
      >
        <!-- Close Button -->
        <button
          @click="emit('close')"
          class="absolute top-2 right-2 text-slate-400 hover:bg-slate-100 transition-colors p-1.5 rounded-full flex items-center justify-center z-10"
        >
          <X class="w-4 h-4" />
        </button>

        <!-- Header -->
        <div class="px-6 pt-8 pb-4 border-b border-slate-100 shrink-0">
          <div class="flex items-start justify-between gap-4">
            <div>
              <p
                data-testid="reimbursement-ref-number"
                class="text-[11px] text-slate-400 uppercase tracking-wide mb-1"
              >
                Reimbursement Ref #{{
                  viewingRecord.reference_no || viewingRecord.id
                }}
              </p>
              <div class="flex flex-wrap items-center gap-2.5">
                <h2 class="text-2xl font-bold text-slate-800">
                  {{
                    formatAmount(
                      viewingRecord.amount || 0,
                      viewingRecord.currency || "PHP",
                    )
                  }}
                </h2>
                <span
                  v-if="
                    viewingRecord.source_system === 'ts' ||
                    viewingRecord.ticket_id
                  "
                  class="inline-flex items-center gap-1 rounded-full border border-indigo-200 bg-indigo-50 px-2.5 py-0.5 text-[11px] font-semibold text-indigo-700"
                >
                  <Ticket class="w-3 h-3" aria-hidden="true" />
                  <span>From TS</span>
                </span>
                <span
                  v-if="viewingRecord.ticket_id || viewingRecord.ticket_number"
                  class="inline-flex items-center gap-1 rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 text-[11px] font-semibold text-slate-700"
                >
                  Ticket
                  {{
                    viewingRecord.ticket_number || `#${viewingRecord.ticket_id}`
                  }}
                </span>
                <span
                  v-if="
                    viewingRecord.source_system === 'prs' ||
                    viewingRecord.prs_activity_id
                  "
                  class="inline-flex items-center gap-1 rounded-full border border-teal-200 bg-teal-50 px-2.5 py-0.5 text-[11px] font-semibold text-teal-700"
                >
                  <MapPin class="w-3 h-3" aria-hidden="true" />
                  <span>From PRS</span>
                </span>
                <span
                  v-if="
                    (viewingRecord.source_system === 'prs' ||
                      viewingRecord.prs_activity_id) &&
                    (viewingRecord.prs_activity_id ||
                      viewingRecord.source_submission_id)
                  "
                  class="inline-flex items-center gap-1 rounded-full border border-slate-200 bg-slate-100 px-2.5 py-0.5 text-[11px] font-semibold text-slate-700"
                >
                  Activity #{{
                    viewingRecord.prs_activity_id ||
                    viewingRecord.source_submission_id
                  }}
                </span>
                <span
                  v-if="viewingRecord.fast_track_eligible"
                  class="inline-flex items-center rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-700"
                >
                  [Fast-Track Eligible]
                </span>
                <span
                  v-else-if="
                    viewingRecord.vendor_audit_required &&
                    !viewingRecord.secondary_audit_confirmed_at
                  "
                  class="inline-flex items-center rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-[11px] font-semibold text-amber-800"
                >
                  Secondary Audit Required
                </span>
              </div>
            </div>
            <div class="flex flex-wrap items-center justify-end gap-2 shrink-0">
              <MustSignBadge
                v-if="canAcknowledgeFromCurrentView"
                data-testid="reimbursement-must-sign-badge"
              />
              <DaysLeftBadge
                v-if="signingDeadline"
                variant="signing"
                :due-date="signingDeadline"
                :start-date="resolvedGrantedAt"
                :total-days="CA_SIGNING_GRACE_DAYS"
              />
              <StatusBadge :status="viewingRecord.status" />
            </div>
          </div>
        </div>

        <!-- Content -->
        <div class="flex-1 overflow-y-auto px-6 py-5 space-y-5">
          <!-- Loading -->
          <div
            v-if="modalLoading"
            class="flex items-center justify-center py-16"
          >
            <p class="text-sm text-slate-400">Loading...</p>
          </div>

          <template v-else>
            <!-- 1. Alert / Status Banners -->
            <div
              v-if="
                (!auth.isAdmin || isOwnSubmission) &&
                normalizeStatus(viewingRecord.status) === 'revise'
              "
              class="p-4 rounded-lg border border-orange-200 bg-orange-50"
            >
              <p
                class="text-[11px] text-orange-600 uppercase tracking-wide mb-1 font-bold"
              >
                Needs Revision — Attempt
                {{ viewingRecord.revision_count || 1 }}/3
                <span
                  v-if="(viewingRecord.revision_count || 1) >= 3"
                  class="text-red-600"
                  >(final attempt)</span
                >
              </p>
              <p class="text-sm text-orange-800">
                {{
                  viewingRecord.admin_notes ||
                  viewingRecord.rejection_comment ||
                  "Please revise your submission per admin feedback."
                }}
              </p>
              <p class="text-[11px] text-orange-700/70 mt-2">
                Edit your request and resubmit — it will return to Pending.
              </p>
            </div>

            <div
              v-if="
                !auth.isAdmin &&
                normalizeStatus(viewingRecord.status) === 'rejected' &&
                viewingRecord.admin_notes
              "
              class="p-4 rounded-lg border border-red-100 bg-red-50"
            >
              <p class="text-[11px] text-red-400 uppercase tracking-wide mb-1">
                Rejection Reason — Revision limit exceeded ({{
                  viewingRecord.revision_count || 4
                }}/3)
              </p>
              <p class="text-sm text-red-700">
                {{ viewingRecord.admin_notes }}
              </p>
            </div>

            <div
              v-if="viewingRecord.secondary_audit_confirmed_at"
              class="rounded-lg border border-emerald-200 bg-emerald-50/70 p-3"
            >
              <p
                class="text-[11px] font-bold uppercase tracking-wide text-emerald-800 mb-0.5"
              >
                Secondary Accounting Audit Completed
              </p>
              <p class="text-xs text-emerald-900">
                Verified by
                {{ viewingRecord.secondary_audit_by || "Accounting" }} &bull;
                {{ formatDate(viewingRecord.secondary_audit_confirmed_at) }}
              </p>
              <p
                v-if="viewingRecord.secondary_audit_note"
                class="mt-1 text-xs text-emerald-800 italic"
              >
                "{{ viewingRecord.secondary_audit_note }}"
              </p>
            </div>
            <div
              v-else-if="viewingRecord.vendor_audit_required"
              class="rounded-lg border border-amber-200 bg-amber-50/80 p-3"
            >
              <p
                class="text-[11px] font-bold uppercase tracking-wide text-amber-900 mb-0.5"
              >
                [Unverified Vendor — Secondary Accounting Audit Required]
              </p>
              <p class="text-xs text-amber-800">
                Manual vendor/TIN verification must be confirmed before this
                claim can be approved.
                <span
                  v-if="
                    Array.isArray(viewingRecord.unverified_vendors) &&
                    viewingRecord.unverified_vendors.length
                  "
                >
                  Flagged: {{ viewingRecord.unverified_vendors.join(", ") }}
                </span>
              </p>
            </div>

            <!-- 2. Roadmap / Steps -->
            <section
              class="relative w-full"
              aria-label="Reimbursement Timeline"
            >
              <div
                v-show="canScrollLeft"
                class="pointer-events-none absolute left-0 top-0 bottom-0 w-6 bg-gradient-to-r from-white to-transparent z-20 transition-opacity duration-200"
                aria-hidden="true"
              ></div>

              <div
                v-show="canScrollRight"
                class="pointer-events-none absolute right-0 top-0 bottom-0 w-6 bg-gradient-to-l from-white to-transparent z-20 transition-opacity duration-200"
                aria-hidden="true"
              ></div>

              <div
                ref="scrollContainerRef"
                class="relative w-full overflow-x-auto scrollbar-none py-1"
                tabindex="0"
                aria-label="Reimbursement steps roadmap"
              >
                <div
                  class="relative flex items-start justify-between w-full min-w-[440px]"
                >
                  <div
                    class="pointer-events-none absolute top-4 -translate-y-1/2 left-[12.5%] right-[12.5%] h-0.5 bg-slate-100 z-0"
                    aria-hidden="true"
                  ></div>

                  <!-- Step 1: Submitted -->
                  <div
                    class="relative flex flex-col items-center text-center flex-1 min-w-[110px] px-1 z-10"
                    :aria-current="
                      normalizeStatus(viewingRecord.status) === 'draft'
                        ? 'step'
                        : undefined
                    "
                  >
                    <div
                      class="h-8 w-8 rounded-full bg-emerald-500 text-white flex items-center justify-center ring-4 ring-white z-10 shrink-0 mb-2"
                    >
                      <svg
                        class="w-3.5 h-3.5"
                        fill="none"
                        viewBox="0 0 24 24"
                        stroke="currentColor"
                        stroke-width="2.5"
                      >
                        <path
                          stroke-linecap="round"
                          stroke-linejoin="round"
                          d="M5 13l4 4L19 7"
                        />
                      </svg>
                    </div>
                    <p
                      class="text-[10px] text-slate-400 uppercase tracking-wide mb-0.5"
                    >
                      Submitted
                    </p>
                    <p
                      class="text-xs text-slate-700 font-medium truncate max-w-full px-1"
                    >
                      {{
                        viewingRecord.user?.name ||
                        viewingRecord.submitted_by_name ||
                        "Employee"
                      }}
                    </p>
                  </div>

                  <!-- Step 2: Under Review -->
                  <div
                    class="relative flex flex-col items-center text-center flex-1 min-w-[110px] px-1 z-10"
                    :aria-current="
                      normalizeStatus(viewingRecord.status) === 'pending'
                        ? 'step'
                        : undefined
                    "
                  >
                    <div
                      :class="[
                        'h-8 w-8 rounded-full flex items-center justify-center ring-4 ring-white z-10 shrink-0 mb-2',
                        ['approved', 'granted', 'rejected'].includes(
                          normalizeStatus(viewingRecord.status),
                        )
                          ? 'bg-emerald-500 text-white'
                          : normalizeStatus(viewingRecord.status) === 'pending'
                            ? 'bg-amber-400 text-white animate-pulse'
                            : 'bg-slate-200 text-slate-400',
                      ]"
                    >
                      <svg
                        v-if="
                          ['approved', 'granted', 'rejected'].includes(
                            normalizeStatus(viewingRecord.status),
                          )
                        "
                        class="w-3.5 h-3.5"
                        fill="none"
                        viewBox="0 0 24 24"
                        stroke="currentColor"
                        stroke-width="2.5"
                      >
                        <path
                          stroke-linecap="round"
                          stroke-linejoin="round"
                          d="M5 13l4 4L19 7"
                        />
                      </svg>
                      <svg
                        v-else-if="
                          normalizeStatus(viewingRecord.status) === 'pending'
                        "
                        class="w-3.5 h-3.5"
                        fill="none"
                        viewBox="0 0 24 24"
                        stroke="currentColor"
                        stroke-width="2"
                      >
                        <path
                          stroke-linecap="round"
                          stroke-linejoin="round"
                          d="M12 8v4l3 3"
                        />
                        <circle
                          cx="12"
                          cy="12"
                          r="9"
                          stroke="currentColor"
                          stroke-width="2"
                          fill="none"
                        />
                      </svg>
                      <span v-else class="text-[10px] font-bold">2</span>
                    </div>
                    <p
                      class="text-[10px] text-slate-400 uppercase tracking-wide mb-0.5"
                    >
                      Review
                    </p>
                    <p
                      class="text-xs font-medium truncate max-w-full px-1"
                      :class="
                        normalizeStatus(viewingRecord.status) === 'pending'
                          ? 'text-amber-600'
                          : 'text-slate-700'
                      "
                    >
                      {{
                        normalizeStatus(viewingRecord.status) === "pending"
                          ? "In Progress"
                          : "Reviewed"
                      }}
                    </p>
                  </div>

                  <!-- Step 3: Decision -->
                  <div
                    class="relative flex flex-col items-center text-center flex-1 min-w-[110px] px-1 z-10"
                    :aria-current="
                      ['approved', 'rejected'].includes(
                        normalizeStatus(viewingRecord.status),
                      )
                        ? 'step'
                        : undefined
                    "
                  >
                    <div
                      :class="[
                        'h-8 w-8 rounded-full flex items-center justify-center ring-4 ring-white z-10 shrink-0 mb-2',
                        normalizeStatus(viewingRecord.status) === 'approved' ||
                        normalizeStatus(viewingRecord.status) === 'granted'
                          ? 'bg-emerald-500 text-white'
                          : normalizeStatus(viewingRecord.status) === 'rejected'
                            ? 'bg-red-500 text-white'
                            : 'bg-slate-200 text-slate-400',
                      ]"
                    >
                      <svg
                        v-if="
                          normalizeStatus(viewingRecord.status) ===
                            'approved' ||
                          normalizeStatus(viewingRecord.status) === 'granted'
                        "
                        class="w-3.5 h-3.5"
                        fill="none"
                        viewBox="0 0 24 24"
                        stroke="currentColor"
                        stroke-width="2.5"
                      >
                        <path
                          stroke-linecap="round"
                          stroke-linejoin="round"
                          d="M5 13l4 4L19 7"
                        />
                      </svg>
                      <svg
                        v-else-if="
                          normalizeStatus(viewingRecord.status) === 'rejected'
                        "
                        class="w-3.5 h-3.5"
                        fill="none"
                        viewBox="0 0 24 24"
                        stroke="currentColor"
                        stroke-width="2.5"
                      >
                        <path
                          stroke-linecap="round"
                          stroke-linejoin="round"
                          d="M6 18L18 6M6 6l12 12"
                        />
                      </svg>
                      <span v-else class="text-[10px] font-bold">3</span>
                    </div>
                    <p
                      class="text-[10px] text-slate-400 uppercase tracking-wide mb-0.5"
                    >
                      Decision
                    </p>
                    <p
                      class="text-xs font-medium truncate max-w-full px-1"
                      :class="[
                        normalizeStatus(viewingRecord.status) === 'approved' ||
                        normalizeStatus(viewingRecord.status) === 'granted'
                          ? 'text-emerald-600'
                          : '',
                        normalizeStatus(viewingRecord.status) === 'rejected'
                          ? 'text-red-600'
                          : '',
                        normalizeStatus(viewingRecord.status) === 'pending'
                          ? 'text-slate-400'
                          : '',
                      ]"
                    >
                      {{
                        normalizeStatus(viewingRecord.status) === "approved"
                          ? "Approved"
                          : normalizeStatus(viewingRecord.status) === "granted"
                            ? "Granted"
                            : normalizeStatus(viewingRecord.status) ===
                                "rejected"
                              ? "Rejected"
                              : "Awaiting"
                      }}
                    </p>
                  </div>

                  <!-- Step 4: Released -->
                  <div
                    class="relative flex flex-col items-center text-center flex-1 min-w-[110px] px-1 z-10"
                    :aria-current="
                      normalizeStatus(viewingRecord.status) === 'granted'
                        ? 'step'
                        : undefined
                    "
                  >
                    <div
                      :class="[
                        'h-8 w-8 rounded-full flex items-center justify-center ring-4 ring-white z-10 shrink-0 mb-2',
                        normalizeStatus(viewingRecord.status) === 'granted'
                          ? 'bg-emerald-500 text-white'
                          : 'bg-slate-200 text-slate-400',
                      ]"
                    >
                      <svg
                        v-if="
                          normalizeStatus(viewingRecord.status) === 'granted'
                        "
                        class="w-3.5 h-3.5"
                        fill="none"
                        viewBox="0 0 24 24"
                        stroke="currentColor"
                        stroke-width="2.5"
                      >
                        <path
                          stroke-linecap="round"
                          stroke-linejoin="round"
                          d="M5 13l4 4L19 7"
                        />
                      </svg>
                      <span v-else class="text-[10px] font-bold">4</span>
                    </div>
                    <p
                      class="text-[10px] text-slate-400 uppercase tracking-wide mb-0.5"
                    >
                      Released
                    </p>
                    <p
                      class="text-xs font-medium truncate max-w-full px-1"
                      :class="
                        normalizeStatus(viewingRecord.status) === 'granted'
                          ? 'text-emerald-600'
                          : 'text-slate-400'
                      "
                    >
                      {{
                        normalizeStatus(viewingRecord.status) === "granted"
                          ? "Disbursed"
                          : "Pending"
                      }}
                    </p>
                  </div>
                </div>
              </div>
            </section>

            <!-- 3. Tabs + Active Tab Panel -->
            <div class="space-y-4 pt-3 border-t border-slate-100">
              <BaseModalTabs v-model="activeTab" :tabs="modalTabs" />

              <!-- Panel: Receipts -->
              <div v-if="activeTab === 'receipts'">
                <div class="flex items-center justify-between gap-3 mb-3">
                  <h3 class="text-sm font-medium text-slate-700">
                    Receipts ({{ activeReceiptItems.length }})
                  </h3>
                  <BaseButton
                    data-testid="export-reimbursement-report-btn"
                    variant="secondary"
                    size="sm"
                    type="button"
                    :loading="isExporting"
                    :disabled="isExporting"
                    @click="exportReport('reimbursement', viewingRecord.id)"
                  >
                    <Download class="w-3.5 h-3.5" />
                    <span>{{
                      isExporting ? "Exporting..." : "Export Report"
                    }}</span>
                  </BaseButton>
                </div>

                <div
                  v-if="activeReceiptItems.length > 0"
                  class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3"
                >
                  <article
                    v-for="receipt in activeReceiptItems"
                    :key="receipt.id"
                    class="rounded-xl overflow-hidden border border-slate-200"
                  >
                    <BaseReceiptImage
                      :src="receipt.file_url"
                      :alt="receipt.vendor_name || 'Receipt'"
                      :file-type="receipt.file_type"
                      img-class="h-full w-full object-cover object-top"
                      container-class="bg-slate-50 aspect-[4/3] flex items-center justify-center border-b border-slate-100 overflow-hidden"
                    />

                    <div class="p-3 space-y-2.5">
                      <div class="flex justify-between items-start gap-2">
                        <div class="min-w-0">
                          <p
                            class="text-sm font-medium text-slate-800 truncate"
                          >
                            {{ receipt.vendor_name || "Receipt" }}
                          </p>
                          <p class="text-xs text-slate-400 mt-0.5">
                            Invoice: {{ receipt.invoice_number || "--" }}
                          </p>
                        </div>
                        <StatusBadge :status="receipt.status || 'pending'" />
                      </div>

                      <div class="flex justify-between items-center gap-2">
                        <div class="flex flex-wrap items-center gap-1.5">
                          <span
                            class="text-[10px] font-medium uppercase tracking-wide text-primary bg-primary/5 px-2 py-0.5 rounded"
                          >
                            {{ categoryName(receipt) }}
                          </span>
                          <span
                            v-if="receipt.event_type"
                            class="text-[10px] font-medium uppercase tracking-wide text-slate-600 bg-slate-100 px-2 py-0.5 rounded"
                          >
                            {{ receipt.event_type }}
                          </span>
                        </div>
                        <span
                          class="text-sm font-semibold text-slate-800 shrink-0"
                        >
                          {{
                            formatAmount(
                              receipt.total_amount || 0,
                              receipt.currency || "PHP",
                            )
                          }}
                        </span>
                      </div>

                      <button
                        class="w-full py-2 bg-slate-50 text-slate-600 text-xs font-medium rounded-lg hover:bg-slate-100 transition-colors flex items-center justify-center gap-1.5"
                        :class="
                          receipt.status === 'processing'
                            ? 'opacity-50 cursor-not-allowed'
                            : ''
                        "
                        :disabled="receipt.status === 'processing'"
                        @click="emit('view-receipt-details', receipt)"
                      >
                        <Eye
                          v-if="receipt.status !== 'processing'"
                          class="w-3.5 h-3.5"
                        />
                        {{
                          receipt.status === "processing"
                            ? "Processing..."
                            : "Details"
                        }}
                      </button>
                    </div>
                  </article>
                </div>
                <div
                  v-else
                  class="rounded-xl border border-dashed border-slate-200 bg-slate-50/50 py-8 px-4 text-center"
                >
                  <p class="text-sm text-slate-400 italic">
                    No receipts attached.
                  </p>
                </div>
              </div>

              <!-- Panel: Report Attachment -->
              <div v-else-if="activeTab === 'report'">
                <div
                  v-if="hasReportAttachment"
                  class="rounded-xl border border-slate-200 bg-slate-50/50 p-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3"
                >
                  <div class="flex items-center gap-2.5 min-w-0">
                    <div
                      class="h-9 w-9 rounded-lg bg-primary/10 text-primary flex items-center justify-center shrink-0"
                    >
                      <FileText class="w-4 h-4" />
                    </div>
                    <div class="min-w-0">
                      <p class="text-sm font-medium text-slate-800">
                        Supporting Report Document
                      </p>
                      <p class="text-xs text-slate-500">
                        Preview or download the attached reimbursement report
                      </p>
                    </div>
                  </div>
                  <div class="flex flex-wrap items-center gap-3">
                    <BaseButton
                      data-testid="preview-report-btn"
                      variant="secondary"
                      size="sm"
                      type="button"
                      @click="previewReportOpen = true"
                    >
                      <Eye class="w-3.5 h-3.5" />
                      <span>Preview Report</span>
                    </BaseButton>
                    <a
                      v-if="viewingRecord.report_url"
                      :href="viewingRecord.report_url"
                      target="_blank"
                      class="inline-flex items-center gap-2 text-sm text-primary hover:underline"
                    >
                      <FileText class="w-3.5 h-3.5" />
                      <span>Download Report</span>
                      <Download class="w-3 h-3" />
                    </a>
                    <BaseButton
                      v-else-if="viewingRecord.report_template_data"
                      data-testid="download-template-report-btn"
                      variant="ghost"
                      size="sm"
                      type="button"
                      @click="handleDownloadGeneratedReport"
                    >
                      <FileText class="w-3.5 h-3.5" />
                      <span>Download Report</span>
                      <Download class="w-3 h-3" />
                    </BaseButton>
                  </div>
                </div>
                <div
                  v-else
                  class="rounded-xl border border-dashed border-slate-200 bg-slate-50/50 py-8 px-4 text-center"
                >
                  <p class="text-sm text-slate-400 italic">
                    No report attachment uploaded.
                  </p>
                </div>
              </div>

              <!-- Panel: Signatures -->
              <div
                v-else-if="activeTab === 'signatures'"
                data-testid="modal-panel-signatures"
                class="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5"
              >
                <PayoutSignaturesSection
                  v-if="isOwnSubmission || auth.isAdmin"
                  :is-disbursed="showSignatureSection"
                  :payout-method="resolvedPayoutMethod || ''"
                  :granted-by="resolvedGrantedBy || ''"
                  :granted-at="resolvedGrantedAt || ''"
                  :granter-signature="resolvedGranterSignature || ''"
                  :employee-signature="resolvedEmployeeSignature || ''"
                  :acknowledged-at="resolvedAcknowledgedAt || ''"
                  :amount="viewingRecord.amount || 0"
                  :currency="viewingRecord.currency || 'PHP'"
                  :can-acknowledge="canAcknowledgeFromCurrentView"
                  :is-admin="auth.isAdmin"
                  certify-label="reimbursement"
                  empty-message="Signatures and payout details will appear once the reimbursement is granted."
                />
                <div
                  v-else
                  class="rounded-xl border border-dashed border-slate-200 bg-slate-50/50 px-4 py-6 text-center text-sm text-slate-500"
                >
                  Signatures and payout details will appear once the reimbursement is granted.
                </div>
              </div>

              <!-- Panel: Audit Trail -->
              <div v-else-if="activeTab === 'audit'">
                <BaseAuditTrail
                  :trail="viewingRecord.audit_trail || []"
                  :entity-title="`Reimbursement-#${viewingRecord.id}`"
                />
              </div>
            </div>

            <!-- 4. Reviewer Note / Explanation Section -->
            <section
              data-testid="modal-notes-section"
              class="pt-4 border-t border-slate-100 space-y-3"
            >
              <h3
                class="text-xs font-semibold uppercase tracking-wide text-slate-500"
              >
                Reviewer Note / Explanation
              </h3>
              <template v-if="userCommentText || reviewerNoteText">
                <div v-if="userCommentText">
                  <p
                    class="text-[11px] text-slate-400 uppercase tracking-wide mb-1"
                  >
                    User Comment
                  </p>
                  <div
                    class="rounded-lg bg-slate-50 border border-slate-200 p-3 text-sm text-slate-700 whitespace-pre-wrap leading-relaxed"
                  >
                    {{ viewingRecord.user_comment }}
                  </div>
                </div>
                <div v-if="reviewerNoteText">
                  <p
                    class="text-[11px] text-slate-400 uppercase tracking-wide mb-1"
                  >
                    Reviewer / Admin Note
                  </p>
                  <div
                    class="rounded-lg bg-slate-50 border border-slate-200 p-3 text-sm text-slate-700 whitespace-pre-wrap leading-relaxed"
                  >
                    {{ reviewerNoteText }}
                  </div>
                </div>
              </template>
              <p v-else class="text-sm text-slate-400 italic">
                No notes provided
              </p>
            </section>

            <!-- 5. Summary Section -->
            <section
              data-testid="modal-summary-section"
              class="rounded-2xl border border-slate-200 bg-slate-50/60 p-4 sm:p-5 space-y-4"
            >
              <h3
                class="text-xs font-semibold uppercase tracking-wide text-slate-500"
              >
                Summary
              </h3>

              <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3">
                <div>
                  <p
                    class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5"
                  >
                    Submitted By
                  </p>
                  <p class="text-sm text-slate-700 font-medium">
                    {{
                      viewingRecord.user?.name ||
                      viewingRecord.submitted_by_name ||
                      "Employee"
                    }}
                  </p>
                </div>

                <div v-if="viewingRecord.event_type">
                  <p
                    class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5"
                  >
                    Type of Event
                  </p>
                  <p class="text-sm text-slate-700">
                    {{ viewingRecord.event_type }}
                  </p>
                </div>

                <div v-if="viewingRecord.contract_id" class="sm:col-span-2">
                  <p
                    class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5"
                  >
                    Linked CMS Contract
                  </p>
                  <p class="text-sm text-slate-700">
                    {{
                      viewingRecord.client_name
                        ? `${viewingRecord.client_name} (Contract #${viewingRecord.contract_id})`
                        : `Contract #${viewingRecord.contract_id}`
                    }}
                  </p>
                </div>

                <div
                  v-if="viewingRecord.ticket_id || viewingRecord.ticket_number"
                  class="sm:col-span-2"
                >
                  <p
                    class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5"
                  >
                    Linked Support Ticket (TS)
                  </p>
                  <p
                    class="text-sm text-slate-700 inline-flex items-center gap-2"
                  >
                    <Ticket
                      class="w-4 h-4 text-indigo-600 shrink-0"
                      aria-hidden="true"
                    />
                    <span class="font-medium">
                      {{
                        viewingRecord.ticket_number
                          ? `Ticket ${viewingRecord.ticket_number}`
                          : `Ticket #${viewingRecord.ticket_id}`
                      }}
                    </span>
                    <span
                      v-if="
                        viewingRecord.ticket_id && viewingRecord.ticket_number
                      "
                      class="text-xs text-slate-400"
                    >
                      (ID #{{ viewingRecord.ticket_id }})
                    </span>
                  </p>
                </div>

                <div
                  v-if="
                    ['approved', 'granted'].includes(
                      normalizeStatus(viewingRecord.status),
                    ) || viewingRecord.approved_by
                  "
                >
                  <p
                    class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5"
                  >
                    Approved By
                  </p>
                  <p class="text-sm text-slate-700">
                    {{ viewingRecord.approved_by || "Approver" }}
                    <span
                      v-if="viewingRecord.approved_at"
                      class="text-xs text-slate-400"
                    >
                      &bull; {{ formatDate(viewingRecord.approved_at) }}
                    </span>
                  </p>
                </div>
              </div>

              <div
                class="pt-3.5 border-t border-slate-200/80 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2"
              >
                <div
                  class="flex items-center justify-between sm:justify-start gap-2 text-xs text-slate-500"
                >
                  <span class="uppercase tracking-wide">Receipt Count</span>
                  <span class="font-semibold text-slate-700">{{
                    activeReceiptItems.length
                  }}</span>
                </div>
                <div
                  class="flex items-center justify-between sm:justify-end gap-3"
                >
                  <span class="text-xs uppercase tracking-wide text-slate-500"
                    >Total Claim Amount</span
                  >
                  <span class="text-base font-bold text-slate-900">
                    {{
                      formatAmount(
                        viewingRecord.amount || 0,
                        viewingRecord.currency || "PHP",
                      )
                    }}
                  </span>
                </div>
              </div>
            </section>
          </template>
        </div>

        <!-- Footer Actions (Admin: Pending/Revise) -->
        <footer
          v-if="
            auth.isAdmin &&
            viewingRecord &&
            ['pending', 'revise'].includes(
              normalizeStatus(viewingRecord.status),
            )
          "
          class="px-6 py-4 border-t border-slate-100 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-end shrink-0"
        >
          <p
            v-if="isOwnSubmission"
            class="text-sm text-danger text-center sm:text-left w-full"
          >
            You cannot process your own request.
          </p>
          <template v-else>
            <div class="w-full sm:w-auto">
              <select
                @change="
                  $event.target.value === 'revert'
                    ? emit('revert', viewingRecord.id)
                    : emit('reject', viewingRecord.id, $event.target.value);
                  $event.target.value = '';
                "
                class="w-full sm:w-auto py-2.5 px-4 border border-slate-200 text-slate-700 text-sm font-medium rounded-lg bg-white hover:bg-slate-50 transition-colors text-center cursor-pointer"
                value=""
              >
                <option value="" disabled selected>Actions ▾</option>
                <option value="revise">Request Revision</option>
                <option value="reject">Reject</option>
                <option
                  v-if="normalizeStatus(viewingRecord.status) === 'revise'"
                  value="revert"
                >
                  Revert to Pending
                </option>
              </select>
            </div>
            <button
              class="w-full sm:w-auto px-5 py-2.5 bg-primary text-white text-sm font-medium rounded-lg hover:bg-primary/90 transition-colors shadow-sm flex items-center justify-center gap-2"
              @click="emit('approve', viewingRecord.id)"
            >
              Approve Claim
            </button>
          </template>
        </footer>

        <!-- Footer Actions (Admin: Approved → Grant / Revert) -->
        <footer
          v-if="
            auth.isAdmin &&
            viewingRecord &&
            normalizeStatus(viewingRecord.status) === 'approved'
          "
          class="px-6 py-4 border-t border-slate-100 shrink-0 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-end"
        >
          <template v-if="!isOwnSubmission">
            <BaseButton
              data-testid="revert-reimbursement-btn"
              variant="secondary"
              type="button"
              class="w-full sm:w-auto"
              @click="emit('revert', viewingRecord.id)"
            >
              <RotateCcw class="w-4 h-4" />
              <span>Revert to Pending</span>
            </BaseButton>
            <button
              class="w-full sm:w-auto px-5 py-2.5 bg-primary text-white text-sm font-medium rounded-lg hover:bg-primary/90 transition-colors shadow-sm flex items-center justify-center gap-2"
              @click="emit('grant', viewingRecord.id)"
            >
              <Wallet class="w-4 h-4" /> Grant Claim
            </button>
          </template>
          <p v-else class="text-sm text-danger text-center sm:text-right">
            You cannot process your own request.
          </p>
        </footer>

        <!-- Footer Actions (Admin: Rejected → Revert to Pending) -->
        <footer
          v-if="
            auth.isAdmin &&
            viewingRecord &&
            normalizeStatus(viewingRecord.status) === 'rejected'
          "
          class="px-6 py-4 border-t border-slate-100 shrink-0 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-end"
        >
          <BaseButton
            v-if="!isOwnSubmission"
            data-testid="revert-reimbursement-btn"
            variant="secondary"
            type="button"
            class="w-full sm:w-auto"
            @click="emit('revert', viewingRecord.id)"
          >
            <RotateCcw class="w-4 h-4" />
            <span>Revert to Pending</span>
          </BaseButton>
          <p v-else class="text-sm text-danger text-center sm:text-right">
            You cannot process your own request.
          </p>
        </footer>

        <!-- Footer Actions (Employee: Revise → Edit) -->
        <footer
          v-if="
            (!auth.isAdmin || isOwnSubmission) &&
            viewingRecord &&
            normalizeStatus(viewingRecord.status) === 'revise'
          "
          class="px-6 py-4 border-t border-orange-100 bg-orange-50/30 shrink-0 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"
        >
          <p class="text-sm text-orange-800 text-center sm:text-left">
            Ready to revise? Edit your submission and it will return to Pending.
          </p>
          <button
            data-testid="edit-resubmit-btn"
            class="px-5 py-2.5 bg-orange-500 text-white text-sm font-medium rounded-lg hover:bg-orange-600 transition-colors shadow-sm whitespace-nowrap"
            @click="emit('edit', viewingRecord)"
          >
            Edit & Resubmit
          </button>
        </footer>

        <!-- Footer Actions (Owner: Granted → Acknowledge Payout) -->
        <footer
          v-if="viewingRecord && canAcknowledgeFromCurrentView"
          data-testid="reimbursement-acknowledge-footer"
          class="px-6 py-4 border-t border-slate-100 shrink-0 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"
        >
          <p class="text-sm text-slate-600 text-center sm:text-left">
            Payout granted. Sign to acknowledge receipt.
          </p>
          <BaseButton
            data-testid="open-payout-acknowledge-btn"
            variant="primary"
            type="button"
            class="sm:w-auto"
            @click="emit('open-payout', viewingRecord)"
          >
            <PenTool class="w-4 h-4" />
            <span>Acknowledge</span>
          </BaseButton>
        </footer>
      </div>
    </div>
  </Transition>

  <SbsiReportPreviewModal
    v-if="viewingRecord"
    :is-open="previewReportOpen"
    :template-data="viewingRecord.report_template_data || null"
    fallback-type="reimbursement"
    :record="viewingRecord"
    :file-url="
      viewingRecord.report_url || viewingRecord.report_file_path || null
    "
    @close="previewReportOpen = false"
  />
</template>
