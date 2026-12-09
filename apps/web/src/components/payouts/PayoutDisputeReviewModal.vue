<script setup>
import { ref, computed, watch } from "vue";
import { getActivePinia } from "pinia";
import { useReimbursementStore } from "@/stores/reimbursement";
import { useCashAdvanceStore } from "@/stores/cashAdvance";
import { useToast } from "@/composables/useToast";
import BaseModal from "@/components/base/BaseModal.vue";
import BaseButton from "@/components/base/BaseButton.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";
import { formatAmount, formatDate } from "@/utils/formatters";
import { validatePayoutProofFile } from "@/utils/fileUtils";
import {
  ShieldAlert,
  FileText,
  ExternalLink,
  Eye,
  EyeOff,
  X,
  Loader2,
} from "lucide-vue-next";

const reimbursementStore = getActivePinia() ? useReimbursementStore() : null;
const cashAdvanceStore = getActivePinia() ? useCashAdvanceStore() : null;
const { addToast } = useToast();

const props = defineProps({
  isOpen: {
    type: Boolean,
    default: false,
  },
  disputeId: {
    type: [Number, String],
    default: null,
  },
  initialDispute: {
    type: Object,
    default: null,
  },
  isCashAdvance: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits(["close", "resolved", "updated"]);

const dispute = ref(null);
const isLoading = ref(false);
const loadError = ref("");
const isActionSubmitting = ref(false);
const actionError = ref("");

const outcome = ref("resolved_confirmed");
const differenceAmount = ref("");
const resolutionNotes = ref("");
const resolutionNotesTouched = ref(false);
const redisburseFile = ref(null);
const redisburseFileError = ref("");
const password = ref("");
const showPassword = ref(false);

async function loadDispute() {
  if (props.initialDispute) {
    dispute.value = props.initialDispute;
    return;
  }
  if (!props.disputeId) return;
  if (props.isCashAdvance && !cashAdvanceStore?.fetchCashAdvanceDisputeDetails) return;
  if (!props.isCashAdvance && !reimbursementStore?.fetchDisputeDetails) return;
  isLoading.value = true;
  loadError.value = "";
  try {
    dispute.value =
      props.isCashAdvance && cashAdvanceStore?.fetchCashAdvanceDisputeDetails
        ? await cashAdvanceStore.fetchCashAdvanceDisputeDetails(props.disputeId)
        : await reimbursementStore.fetchDisputeDetails(props.disputeId);
  } catch (e) {
    loadError.value = e.message || "Failed to load dispute details.";
  } finally {
    isLoading.value = false;
  }
}

watch(
  () => [props.isOpen, props.disputeId, props.initialDispute],
  ([open]) => {
    if (open) {
      actionError.value = "";
      resolutionNotes.value = "";
      resolutionNotesTouched.value = false;
      differenceAmount.value = "";
      redisburseFile.value = null;
      redisburseFileError.value = "";
      password.value = "";
      showPassword.value = false;
      outcome.value = "resolved_confirmed";
      loadDispute();
    }
  },
  { immediate: true },
);

const REASON_CATEGORY_LABELS = {
  not_credited: "Not Credited",
  wrong_account: "Wrong Account",
  wrong_amount: "Wrong Amount",
};

const disputeReasonCategoryLabel = computed(() => {
  if (!dispute.value) return "";
  return (
    dispute.value.reason_category_label ||
    REASON_CATEGORY_LABELS[dispute.value.reason_category] ||
    ""
  );
});

const hasWrongAmountBreakdown = computed(
  () =>
    dispute.value?.reason_category === "wrong_amount" &&
    dispute.value?.actual_amount_received !== null &&
    dispute.value?.actual_amount_received !== undefined,
);

watch([outcome, dispute], ([nextOutcome, currentDispute]) => {
  if (
    ["resolved_redisbursed", "resolved_fee_only"].includes(nextOutcome) &&
    String(differenceAmount.value ?? "").trim() === "" &&
    currentDispute?.reason_category === "wrong_amount" &&
    Number(currentDispute?.shortfall_amount) > 0
  ) {
    differenceAmount.value = Number(currentDispute.shortfall_amount).toFixed(2);
  }
});

const hasOfficialPdf = computed(() => Boolean(dispute.value?.official_pdf_proof?.url));
const canRequestOfficialPdf = computed(
  () =>
    Boolean(dispute.value?.can_resolve) &&
    dispute.value?.status === "open" &&
    !hasOfficialPdf.value,
);
const requiresRedisburseProof = computed(
  () => outcome.value === "resolved_redisbursed",
);
const showDifferenceInput = computed(() =>
  ["resolved_redisbursed", "resolved_fee_only"].includes(outcome.value),
);

const resolutionNotesError = computed(() => {
  if (!resolutionNotesTouched.value) return "";
  if (!resolutionNotes.value.trim()) return "Resolution notes are required.";
  return "";
});

const canSubmitResolution = computed(() => {
  if (!dispute.value?.can_resolve || isActionSubmitting.value) return false;
  if (!resolutionNotes.value.trim()) return false;
  if (!password.value.trim()) return false;
  if (requiresRedisburseProof.value) {
    if (!hasOfficialPdf.value) return false;
    if (!redisburseFile.value || redisburseFileError.value) return false;
  }
  return true;
});

function handleRedisburseFileChange(event) {
  const file = event?.target?.files?.[0] || null;
  redisburseFile.value = file;
  actionError.value = "";
  redisburseFileError.value = file ? validatePayoutProofFile(file) || "" : "";
}

async function handleRequestOfficialPdf() {
  const targetId = dispute.value?.id ?? props.disputeId;
  if (!targetId || isActionSubmitting.value) return;
  if (props.isCashAdvance && !cashAdvanceStore?.requestCashAdvanceOfficialDisputePdf) return;
  if (!props.isCashAdvance && !reimbursementStore?.requestOfficialDisputePdf) return;
  isActionSubmitting.value = true;
  actionError.value = "";
  try {
    const updated =
      props.isCashAdvance && cashAdvanceStore?.requestCashAdvanceOfficialDisputePdf
        ? await cashAdvanceStore.requestCashAdvanceOfficialDisputePdf(targetId)
        : await reimbursementStore.requestOfficialDisputePdf(targetId);
    dispute.value = { ...dispute.value, ...updated };
    emit("updated", dispute.value);
  } catch (e) {
    const message = e?.message || "Failed to request official PDF.";
    actionError.value = message;
    addToast({
      title: "Request Failed",
      message,
      type: "error",
      duration: 6000,
    });
  } finally {
    isActionSubmitting.value = false;
  }
}

async function handleSubmitResolution() {
  resolutionNotesTouched.value = true;
  const targetId = dispute.value?.id ?? props.disputeId;
  if (!canSubmitResolution.value || !targetId) return;
  if (props.isCashAdvance && !cashAdvanceStore?.resolveCashAdvanceDispute) return;
  if (!props.isCashAdvance && !reimbursementStore?.resolvePayoutDispute) return;
  isActionSubmitting.value = true;
  actionError.value = "";
  try {
    const resolvePayload = {
      outcome: outcome.value,
      resolution_notes: resolutionNotes.value.trim(),
      difference_amount: showDifferenceInput.value ? differenceAmount.value : null,
      file: requiresRedisburseProof.value ? redisburseFile.value : null,
      password: password.value,
    };
    const resolved =
      props.isCashAdvance && cashAdvanceStore?.resolveCashAdvanceDispute
        ? await cashAdvanceStore.resolveCashAdvanceDispute(targetId, resolvePayload)
        : await reimbursementStore.resolvePayoutDispute(targetId, resolvePayload);
    emit("resolved", resolved);
    emit("close");
  } catch (e) {
    const message = e?.message || "Failed to resolve payout dispute.";
    actionError.value = message;
    addToast({
      title: "Resolution Failed",
      message,
      type: "error",
      duration: 6000,
    });
  } finally {
    isActionSubmitting.value = false;
  }
}

function isImageMime(mime) {
  return String(mime || "").toLowerCase().startsWith("image/");
}
</script>

<template>
  <BaseModal
    :is-open="isOpen"
    max-width-class="max-w-5xl"
    z-index-class="z-[60]"
    title="Payout Dispute Review"
    description="Review company disbursement proof alongside employee proof and resolve the payout dispute."
    @close="emit('close')"
  >
    <div class="flex flex-col max-h-[92vh] overflow-hidden">
      <!-- Header -->
      <div class="px-6 py-4 border-b border-slate-200 bg-slate-50/90 flex items-center justify-between gap-4 shrink-0">
        <div class="min-w-0">
          <div class="flex flex-wrap items-center gap-2">
            <h3 class="font-heading text-lg font-bold text-slate-800">
              Payout Dispute Review
            </h3>
            <StatusBadge v-if="dispute?.status" :status="dispute.status" />
          </div>
          <p v-if="dispute?.reimbursement" class="text-xs text-slate-500 mt-0.5 tabular-nums">
            {{ dispute.reimbursement.reference_no || `Ref #${dispute.reimbursement.id}` }}
            &bull; {{ dispute.reimbursement.employee_name || "Employee" }}
            &bull; {{ formatAmount(dispute.payout?.amount ?? dispute.reimbursement.amount ?? 0, "PHP") }}
            <span v-if="dispute.payout?.disbursed_at">
              &bull; Disbursed {{ formatDate(dispute.payout.disbursed_at) }}
            </span>
          </p>
          <p v-else-if="dispute?.cash_advance" class="text-xs text-slate-500 mt-0.5 tabular-nums">
            {{ dispute.cash_advance.reference_no || `Ref #${dispute.cash_advance.id}` }}
            &bull; {{ dispute.cash_advance.employee_name || "Employee" }}
            &bull; {{ formatAmount(dispute.payout?.amount ?? dispute.cash_advance.amount ?? 0, "PHP") }}
            <span v-if="dispute.payout?.disbursed_at">
              &bull; Disbursed {{ formatDate(dispute.payout.disbursed_at) }}
            </span>
          </p>
        </div>
        <button
          type="button"
          class="min-h-11 min-w-11 flex items-center justify-center rounded-lg text-slate-400 hover:text-slate-600 hover:bg-slate-200/60 transition-colors"
          aria-label="Close modal"
          @click="emit('close')"
        >
          <X class="w-4 h-4" />
        </button>
      </div>

      <!-- Body -->
      <div class="flex-1 overflow-y-auto px-6 py-5 space-y-5">
        <div
          v-if="isLoading"
          role="status"
          aria-busy="true"
          class="py-10 flex items-center justify-center gap-2 text-sm text-slate-500"
        >
          <Loader2 class="w-4 h-4 animate-spin" />
          <span>Loading dispute comparison...</span>
        </div>

        <p v-else-if="loadError" class="text-sm text-red-600" role="alert">
          {{ loadError }}
        </p>

        <template v-else-if="dispute">
          <!-- Segregation Warning -->
          <div
            v-if="dispute.segregation_blocked_reason"
            data-testid="segregation-blocked-banner"
            class="rounded-xl border border-red-200 bg-red-50/80 p-3.5 flex items-start gap-2.5 text-xs text-red-800"
            role="alert"
          >
            <ShieldAlert class="w-4 h-4 text-red-600 shrink-0 mt-0.5" />
            <span>{{ dispute.segregation_blocked_reason }}</span>
          </div>

          <!-- Employee Dispute Reason -->
          <div class="rounded-xl border border-slate-200 bg-slate-50/60 p-3.5 text-xs space-y-2">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <p class="font-semibold text-slate-500">Employee Dispute Reason</p>
              <span
                v-if="disputeReasonCategoryLabel"
                data-testid="dispute-reason-category-badge"
                class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold bg-amber-100 text-amber-800 border border-amber-200"
              >
                {{ disputeReasonCategoryLabel }}
              </span>
            </div>
            <div
              v-if="hasWrongAmountBreakdown"
              class="grid grid-cols-1 sm:grid-cols-3 gap-2 pt-1 pb-2 border-b border-slate-200/80 tabular-nums"
            >
              <div>
                <span class="text-slate-400 block">Expected Net Payout</span>
                <span class="font-semibold text-slate-800">
                  {{ formatAmount(dispute.payout?.amount ?? dispute.reimbursement?.net_payout_amount ?? 0, "PHP") }}
                </span>
              </div>
              <div>
                <span class="text-slate-400 block">Reported Received</span>
                <span class="font-semibold text-slate-800">
                  {{ formatAmount(dispute.actual_amount_received, "PHP") }}
                </span>
              </div>
              <div>
                <span class="text-slate-400 block">Reported Shortfall</span>
                <span class="font-semibold text-amber-800">
                  {{ formatAmount(dispute.shortfall_amount ?? 0, "PHP") }}
                </span>
              </div>
            </div>
            <p class="text-sm text-slate-800 whitespace-pre-wrap">{{ dispute.reason }}</p>
          </div>

          <!-- Side-by-Side Proof Comparison -->
          <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
            <!-- Left: Company Raw Proof -->
            <section
              data-testid="company-proof-panel"
              class="rounded-xl border border-slate-200 bg-white p-4 space-y-3"
            >
              <div class="flex items-center justify-between gap-2">
                <h4 class="text-sm font-semibold text-slate-800">Company Disbursement Proof</h4>
                <span class="text-xs text-slate-500">
                  {{ dispute.company_proof?.visibility === "raw" ? "Raw (Finance)" : "Masked" }}
                </span>
              </div>
              <div v-if="dispute.company_proof" class="space-y-2.5 text-xs">
                <div class="flex flex-wrap gap-3 text-slate-600 tabular-nums">
                  <span v-if="dispute.company_proof.reference_number">
                    Ref: <strong class="text-slate-800">{{ dispute.company_proof.reference_number }}</strong>
                  </span>
                  <span v-if="dispute.company_proof.metadata_status">
                    Metadata: <strong class="text-slate-800">{{ dispute.company_proof.metadata_status }}</strong>
                  </span>
                </div>
                <img
                  v-if="isImageMime(dispute.company_proof.mime_type) && dispute.company_proof.url"
                  :src="dispute.company_proof.url"
                  alt="Company disbursement proof"
                  class="w-full max-h-64 object-contain rounded-lg border border-slate-200 bg-slate-50"
                />
                <a
                  v-if="dispute.company_proof.url"
                  :href="dispute.company_proof.url"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="inline-flex items-center gap-1.5 text-xs font-medium text-emerald-700 hover:underline"
                >
                  <ExternalLink class="w-3.5 h-3.5" />
                  Open Company Proof
                </a>
              </div>
              <p v-else class="text-xs italic text-slate-400">No company proof available.</p>
            </section>

            <!-- Right: Employee Screenshot + Official Statement PDF -->
            <section
              data-testid="employee-proof-panel"
              class="rounded-xl border border-slate-200 bg-white p-4 space-y-4"
            >
              <div class="space-y-2.5">
                <h4 class="text-sm font-semibold text-slate-800">Employee Submitted Proof</h4>
                <div v-if="dispute.initial_proof" class="space-y-2 text-xs">
                  <img
                    v-if="isImageMime(dispute.initial_proof.mime_type) && dispute.initial_proof.url"
                    :src="dispute.initial_proof.url"
                    alt="Employee submitted proof"
                    class="w-full max-h-48 object-contain rounded-lg border border-slate-200 bg-slate-50"
                  />
                  <a
                    v-if="dispute.initial_proof.url"
                    :href="dispute.initial_proof.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex items-center gap-1.5 text-xs font-medium text-emerald-700 hover:underline"
                  >
                    <ExternalLink class="w-3.5 h-3.5" />
                    Open Employee Proof
                  </a>
                </div>
                <p v-else class="text-xs italic text-slate-400">No initial employee proof.</p>
              </div>

              <div
                data-testid="official-pdf-panel"
                class="pt-3 border-t border-slate-100 space-y-2"
              >
                <div class="flex items-center justify-between gap-2">
                  <h4 class="text-sm font-semibold text-slate-800">Official Statement PDF</h4>
                  <BaseButton
                    v-if="canRequestOfficialPdf"
                    data-testid="request-official-pdf-btn"
                    variant="secondary"
                    size="sm"
                    :disabled="isActionSubmitting"
                    @click="handleRequestOfficialPdf"
                  >
                    Request Official PDF
                  </BaseButton>
                </div>
                <div v-if="dispute.official_pdf_proof?.url" class="flex items-center gap-2 text-xs">
                  <FileText class="w-4 h-4 text-emerald-600 shrink-0" />
                  <a
                    :href="dispute.official_pdf_proof.url"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="font-medium text-emerald-700 hover:underline inline-flex items-center gap-1"
                  >
                    View Official Bank / E-Wallet PDF
                    <ExternalLink class="w-3 h-3" />
                  </a>
                </div>
                <p v-else class="text-xs text-slate-500">
                  Official PDF not yet uploaded. Re-disbursement remains disabled until provided.
                </p>
              </div>
            </section>
          </div>

          <!-- Resolution Form -->
          <section
            v-if="dispute.can_resolve"
            class="rounded-xl border border-slate-200 bg-slate-50/60 p-4 space-y-4"
          >
            <h4 class="text-sm font-semibold text-slate-800">Resolve Dispute</h4>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div class="space-y-1">
                <label for="dispute-outcome-select" class="block text-xs font-medium text-slate-700">
                  Outcome <span class="text-danger">*</span>
                </label>
                <select
                  id="dispute-outcome-select"
                  data-testid="dispute-outcome-select"
                  v-model="outcome"
                  class="input w-full bg-white"
                >
                  <option value="resolved_confirmed">Confirm Original Transfer Valid</option>
                  <option value="resolved_fee_only">Bank / E-Wallet Fee Difference Only</option>
                  <option
                    value="resolved_redisbursed"
                    :disabled="!hasOfficialPdf"
                  >
                    Re-disburse Funds {{ hasOfficialPdf ? "" : "(Requires Official PDF)" }}
                  </option>
                  <option value="resolved_tampered">Tampered Employee Proof (Strike Penalty)</option>
                </select>
              </div>

              <div v-if="showDifferenceInput" class="space-y-1">
                <label for="dispute-difference-amount" class="block text-xs font-medium text-slate-700">
                  Difference Amount (PHP, optional for full re-disburse)
                </label>
                <input
                  id="dispute-difference-amount"
                  data-testid="dispute-difference-amount-input"
                  v-model="differenceAmount"
                  type="number"
                  step="0.01"
                  min="0.01"
                  class="input w-full tabular-nums"
                  placeholder="e.g. 1500.00"
                />
              </div>
            </div>

            <div v-if="requiresRedisburseProof" class="space-y-1.5">
              <label for="dispute-redisburse-proof" class="block text-xs font-medium text-slate-700">
                New Re-disbursement Proof <span class="text-danger">*</span>
              </label>
              <input
                id="dispute-redisburse-proof"
                data-testid="dispute-redisburse-proof-input"
                type="file"
                accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                class="block w-full text-xs text-slate-600"
                @change="handleRedisburseFileChange"
              />
              <p class="text-xs text-red-600 min-h-4" role="alert">
                {{ redisburseFileError }}
              </p>
            </div>

            <div class="space-y-1">
              <label for="dispute-resolution-notes" class="block text-xs font-medium text-slate-700">
                Resolution Notes <span class="text-danger">*</span>
              </label>
              <textarea
                id="dispute-resolution-notes"
                data-testid="dispute-resolution-notes-input"
                v-model="resolutionNotes"
                rows="3"
                class="input w-full"
                :aria-invalid="Boolean(resolutionNotesError)"
                aria-describedby="dispute-resolution-notes-error"
                placeholder="Document your findings and verification details."
                @blur="resolutionNotesTouched = true"
              />
              <p
                id="dispute-resolution-notes-error"
                class="text-xs text-red-600 min-h-4"
                role="alert"
              >
                {{ resolutionNotesError }}
              </p>
            </div>

            <div class="space-y-1 max-w-sm">
              <label for="dispute-resolve-password" class="block text-xs font-medium text-slate-700">
                Password Re-verification <span class="text-danger">*</span>
              </label>
              <div class="relative">
                <input
                  id="dispute-resolve-password"
                  data-testid="dispute-resolve-password-input"
                  :type="showPassword ? 'text' : 'password'"
                  v-model="password"
                  class="input w-full pr-10"
                  placeholder="Enter your password"
                  autocomplete="current-password"
                />
                <button
                  type="button"
                  class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600"
                  :aria-label="showPassword ? 'Hide password' : 'Show password'"
                  tabindex="-1"
                  @click="showPassword = !showPassword"
                >
                  <Eye v-if="!showPassword" class="w-4 h-4" />
                  <EyeOff v-else class="w-4 h-4" />
                </button>
              </div>
            </div>

            <p v-if="actionError" class="text-xs text-red-600" role="alert">
              {{ actionError }}
            </p>
          </section>
        </template>
      </div>

      <!-- Footer -->
      <div class="px-6 py-4 bg-slate-50 border-t border-slate-100 flex items-center justify-end gap-2 shrink-0">
        <BaseButton variant="secondary" :disabled="isActionSubmitting" @click="emit('close')">
          Close
        </BaseButton>
        <BaseButton
          v-if="dispute?.can_resolve"
          data-testid="submit-dispute-resolution-btn"
          variant="primary"
          :loading="isActionSubmitting"
          :disabled="!canSubmitResolution"
          @click="handleSubmitResolution"
        >
          {{ isActionSubmitting ? "Resolving..." : "Resolve Dispute" }}
        </BaseButton>
      </div>
    </div>
  </BaseModal>
</template>
