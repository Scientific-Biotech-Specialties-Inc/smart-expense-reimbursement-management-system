<script setup>
import { ref, computed, watch, onBeforeUnmount } from "vue";
import { getActivePinia } from "pinia";
import { useAuthStore } from "@/stores/auth";
import { useReimbursementStore } from "@/stores/reimbursement";
import BaseButton from "@/components/base/BaseButton.vue";
import BaseSignaturePad from "@/components/base/BaseSignaturePad.vue";
import PenaltyDeductionSummaryCard from "@/components/reimbursements/PenaltyDeductionSummaryCard.vue";
import { formatAmount, formatDate } from "@/utils/formatters";
import { formatRequestedPayoutSummary, PAYOUT_METHOD_OPTIONS } from "@/utils/payoutFormatters";
import { validatePayoutProofFile } from "@/utils/fileUtils";
import {
  Eye,
  EyeOff,
  X,
  UploadCloud,
  AlertTriangle,
  Loader2,
  ShieldCheck,
  Copy,
  Check,
  CheckCircle2,
  XCircle,
} from "lucide-vue-next";

const auth = getActivePinia() ? useAuthStore() : null;
const reimbursementStore = getActivePinia() ? useReimbursementStore() : null;

const props = defineProps({
  isOpen: {
    type: Boolean,
    default: false,
  },
  record: {
    type: Object,
    default: null,
  },
  defaultGrantedBy: {
    type: String,
    default: "",
  },
  isSubmitting: {
    type: Boolean,
    default: false,
  },
  isCashAdvance: {
    type: Boolean,
    default: false,
  },
  title: {
    type: String,
    default: "Grant Reimbursement Payout",
  },
  confirmTitle: {
    type: String,
    default: "Confirm Payout Handover",
  },
  confirmMessage: {
    type: String,
    default:
      "Has the money been handed to the employee? Enter your signature and password to confirm handover and lock this record for audit.",
  },
  submitLabel: {
    type: String,
    default: "Submit Payout",
  },
  confirmLabel: {
    type: String,
    default: "Confirm & Grant",
  },
});

const emit = defineEmits(["close", "confirm", "proof-verified"]);

const currentStep = ref(1);
const showPassword = ref(false);
const grantedBy = ref(props.defaultGrantedBy || auth?.user?.name || "Finance / Admin");
const payoutMethod = ref("Bank Transfer");
const payoutMethodOther = ref("");
const referenceNumber = ref("");
const referenceTouched = ref(false);
const granterSignature = ref("");
const password = ref("");

const localPayout = ref(null);
const localPreGrantProof = ref(null);
const selectedProofFile = ref(null);
const proofFileError = ref("");
const proofSubmitError = ref("");
const isProofSubmitting = ref(false);
const overrideReason = ref("");
const overrideReasonTouched = ref(false);
const overridePassword = ref("");
const showOverridePassword = ref(false);
const copiedAccount = ref(false);
let pollTimer = null;
let copyResetTimer = null;

function stopPolling() {
  if (pollTimer) {
    clearInterval(pollTimer);
    pollTimer = null;
  }
}

onBeforeUnmount(() => {
  stopPolling();
  clearTimeout(copyResetTimer);
});

const activePayout = computed(() => localPayout.value || props.record?.payout || null);
const activeProof = computed(
  () =>
    activePayout.value?.latest_disbursement_proof ||
    activePayout.value?.latestDisbursementProof ||
    null,
);
const payoutStatus = computed(() => String(activePayout.value?.status || ""));
const proofMatchStatus = computed(() => String(activeProof.value?.content_match_status || ""));
const isProofStep = computed(() =>
  ["pending_proof", "verifying"].includes(payoutStatus.value),
);
const isNeedsOverride = computed(
  () => payoutStatus.value === "pending_proof" && proofMatchStatus.value === "needs_override",
);
const extractedFields = computed(() => activeProof.value?.extracted_fields_json || {});
const softFlags = computed(() =>
  Array.isArray(extractedFields.value?.soft_flags) ? extractedFields.value.soft_flags : [],
);

const activePreGrantProof = computed(
  () =>
    localPreGrantProof.value ||
    props.record?.latest_pre_grant_proof ||
    props.record?.latestPreGrantProof ||
    null,
);
const preGrantStatus = computed(() =>
  String(activePreGrantProof.value?.content_match_status || ""),
);
const preGrantFields = computed(() => activePreGrantProof.value?.extracted_fields_json || {});
const isPreGrantVerifying = computed(() => preGrantStatus.value === "pending");
const isPreGrantVerified = computed(() => preGrantStatus.value === "passed");
const isPreGrantRejected = computed(() =>
  ["failed_hard", "needs_override", "verification_error"].includes(preGrantStatus.value),
);
const preGrantFailureReasons = computed(() => {
  const fields = preGrantFields.value || {};
  const list = [
    ...(Array.isArray(fields.hard_errors) ? fields.hard_errors : []),
    ...(Array.isArray(fields.soft_flags) ? fields.soft_flags : []),
    ...(fields.verification_error ? [String(fields.verification_error)] : []),
  ]
    .map((item) => String(item || "").trim())
    .filter(Boolean);
  return [...new Set(list)];
});

const isCashAdvanceContext = computed(
  () =>
    props.isCashAdvance ||
    Boolean(
      props.record?.expected_liquidation_date ||
        props.record?.cash_advance_id ||
        String(props.title || "").toLowerCase().includes("cash advance"),
    ),
);

const requestedPayoutSummary = computed(() =>
  formatRequestedPayoutSummary(props.record),
);

const financeAccountNumber = computed(() => {
  const full = String(props.record?.payout_account_number || "").trim();
  if (full) return full;
  if (props.record?.payout_account_last4) {
    return `****${props.record.payout_account_last4}`;
  }
  return "";
});
const hasFullAccountNumber = computed(() =>
  Boolean(String(props.record?.payout_account_number || "").trim()),
);

async function copyFinanceAccountNumber() {
  const value = String(props.record?.payout_account_number || "").trim();
  if (!value || typeof navigator === "undefined" || !navigator.clipboard?.writeText) {
    return;
  }
  try {
    await navigator.clipboard.writeText(value);
    copiedAccount.value = true;
    clearTimeout(copyResetTimer);
    copyResetTimer = setTimeout(() => {
      copiedAccount.value = false;
    }, 1800);
  } catch {
    // Clipboard unavailable; full number remains visible for manual copy.
  }
}

const penaltyPreview = computed(() => props.record?.penalty_deduction_preview || null);
const estimatedDeduction = computed(() =>
  Math.max(0, Number(penaltyPreview.value?.estimated_deduction ?? 0)),
);
const estimatedNetPayout = computed(() => {
  if (estimatedDeduction.value > 0) {
    return Math.max(0, Number(penaltyPreview.value?.estimated_net_payout ?? 0));
  }
  return Math.max(0, Number(props.record?.amount ?? 0));
});
const isFullPenaltyOffset = computed(
  () => estimatedDeduction.value > 0 && estimatedNetPayout.value <= 0,
);

const requiresProofForSelectedMethod = computed(() => {
  if (isCashAdvanceContext.value || isFullPenaltyOffset.value || estimatedNetPayout.value <= 0) {
    return false;
  }
  const raw =
    payoutMethod.value === "Other" ? payoutMethodOther.value : payoutMethod.value;
  return ["bank transfer", "e-wallet", "bank", "ewallet"].includes(
    String(raw || "").trim().toLowerCase(),
  );
});

const requiresReferenceInput = computed(() => {
  if (isFullPenaltyOffset.value) return false;
  if (isCashAdvanceContext.value) return true;
  return ["card", "visa", "other"].includes(
    String(payoutMethod.value || "").trim().toLowerCase(),
  );
});

const hasMiddleStep = computed(() => !isFullPenaltyOffset.value);

const wizardSteps = computed(() => {
  if (!hasMiddleStep.value) {
    return [
      { id: 1, number: 1, label: "Summary" },
      { id: 3, number: 2, label: "Sign & Grant" },
    ];
  }
  return [
    { id: 1, number: 1, label: "Summary" },
    {
      id: 2,
      number: 2,
      label: requiresProofForSelectedMethod.value ? "Verify Proof" : "Reference",
    },
    { id: 3, number: 3, label: "Sign & Grant" },
  ];
});

const isConfirmStep = computed(() => currentStep.value === 3);

const referenceError = computed(() => {
  if (!requiresReferenceInput.value || !referenceTouched.value) return "";
  if (!referenceNumber.value?.trim()) {
    return "Reference number is required.";
  }
  return "";
});

const overrideReasonError = computed(() => {
  if (!overrideReasonTouched.value) return "";
  if (overrideReason.value.trim().length < 20) {
    return "Justification must be at least 20 characters.";
  }
  return "";
});

const isOverrideDisabled = computed(
  () =>
    overrideReason.value.trim().length < 20 ||
    !overridePassword.value.trim() ||
    isProofSubmitting.value,
);

const resolvedConfirmMessage = computed(() => {
  if (isFullPenaltyOffset.value) {
    return "100% of this reimbursement offsets the employee's overdue liquidation penalties (PHP 0.00 cash handover). Add your signature and password to record the Penalty Offset and lock this record for audit.";
  }
  return props.confirmMessage;
});

function resolveInitialPayoutMethod(record, fullOffset) {
  if (fullOffset) return "Penalty Offset";
  const direct = record?.payout_method;
  if (PAYOUT_METHOD_OPTIONS.includes(direct)) return direct;
  if (record?.payout_channel_type === "ewallet") return "E-wallet";
  if (record?.payout_channel_type === "bank") return "Bank Transfer";
  return "Bank Transfer";
}

watch(
  () => [props.isOpen, props.record?.id, props.record?.payout?.status, isFullPenaltyOffset.value],
  ([open, , , fullOffset]) => {
    if (open) {
      currentStep.value = 1;
      showPassword.value = false;
      grantedBy.value = props.defaultGrantedBy || auth?.user?.name || "Finance / Admin";
      const initialMethod = resolveInitialPayoutMethod(props.record, fullOffset);
      payoutMethod.value = initialMethod;
      payoutMethodOther.value =
        initialMethod === "Other" ? (props.record?.payout_method_other || "") : "";
      referenceNumber.value = "";
      referenceTouched.value = false;
      granterSignature.value = auth?.user?.signature || "";
      password.value = "";
      localPayout.value = props.record?.payout || null;
      localPreGrantProof.value =
        props.record?.latest_pre_grant_proof || props.record?.latestPreGrantProof || null;
      selectedProofFile.value = null;
      proofFileError.value = "";
      proofSubmitError.value = "";
      overrideReason.value = "";
      overrideReasonTouched.value = false;
      overridePassword.value = "";
      showOverridePassword.value = false;
    } else {
      stopPolling();
    }
  },
  { immediate: true },
);

watch(
  () => [
    props.isOpen,
    isProofStep.value,
    payoutStatus.value,
    preGrantStatus.value,
    props.record?.id,
  ],
  ([open, legacyProofMode, legacyStatus, preStatus, recordId]) => {
    stopPolling();
    if (!open || !recordId || !reimbursementStore?.fetchOne) return;

    const shouldPollLegacy = legacyProofMode && legacyStatus === "verifying";
    const shouldPollPreGrant = !legacyProofMode && preStatus === "pending";

    if (shouldPollLegacy || shouldPollPreGrant) {
      pollTimer = setInterval(async () => {
        try {
          const fresh = await reimbursementStore.fetchOne(recordId);
          if (shouldPollLegacy && fresh?.payout) {
            localPayout.value = fresh.payout;
            if (fresh.payout.status !== "verifying") {
              stopPolling();
              if (fresh.payout.status === "disbursed") {
                emit("proof-verified", fresh);
              }
            }
          }
          if (shouldPollPreGrant) {
            const freshPreGrant =
              fresh?.latest_pre_grant_proof || fresh?.latestPreGrantProof || null;
            if (freshPreGrant) {
              localPreGrantProof.value = freshPreGrant;
              if (freshPreGrant.content_match_status !== "pending") {
                stopPolling();
              }
            }
          }
        } catch {
          // Keep polling quietly on transient network hiccup
        }
      }, 2500);
    }
  },
  { immediate: true },
);

const isStep1Valid = computed(() => Boolean(grantedBy.value?.trim()) && Boolean(payoutMethod.value));

const isStep2Valid = computed(() => {
  if (!hasMiddleStep.value) return true;
  if (requiresProofForSelectedMethod.value) {
    return isPreGrantVerified.value;
  }
  if (requiresReferenceInput.value) {
    return Boolean(referenceNumber.value?.trim());
  }
  return true;
});

const isProceedDisabled = computed(() => {
  if (!isStep1Valid.value || !isStep2Valid.value) return true;
  if (!granterSignature.value || !password.value?.trim()) return true;
  return props.isSubmitting;
});

function pickValidDate(...candidates) {
  return candidates.find((val) => val && val !== "—" && val !== "--") || null;
}

function handleClose() {
  stopPolling();
  currentStep.value = 1;
  showPassword.value = false;
  emit("close");
}

function handleProofFileChange(event) {
  const file = event?.target?.files?.[0] || null;
  selectedProofFile.value = file;
  proofSubmitError.value = "";
  proofFileError.value = file ? validatePayoutProofFile(file) || "" : "";
}

async function handlePreGrantUploadProof() {
  if (!selectedProofFile.value || proofFileError.value || isProofSubmitting.value) return;
  if (!reimbursementStore?.uploadPreGrantProof || !props.record?.id) return;
  isProofSubmitting.value = true;
  proofSubmitError.value = "";
  try {
    const result = await reimbursementStore.uploadPreGrantProof(
      props.record.id,
      selectedProofFile.value,
    );
    if (result?.proof) {
      localPreGrantProof.value = result.proof;
      selectedProofFile.value = null;
    }
  } catch (e) {
    proofSubmitError.value = e.message || "Failed to verify disbursement proof.";
  } finally {
    isProofSubmitting.value = false;
  }
}

async function handleUploadProof() {
  if (!selectedProofFile.value || proofFileError.value || isProofSubmitting.value) return;
  if (!reimbursementStore?.uploadPayoutProof || !props.record?.id) return;
  isProofSubmitting.value = true;
  proofSubmitError.value = "";
  try {
    const result = await reimbursementStore.uploadPayoutProof(
      props.record.id,
      selectedProofFile.value,
    );
    if (result?.payout) {
      localPayout.value = result.proof
        ? { ...result.payout, latest_disbursement_proof: result.proof }
        : result.payout;
      if (result.payout.status === "disbursed") {
        emit("proof-verified", result);
      }
    }
  } catch (e) {
    proofSubmitError.value = e.message || "Failed to upload disbursement proof.";
  } finally {
    isProofSubmitting.value = false;
  }
}

async function handleSubmitOverride() {
  overrideReasonTouched.value = true;
  if (isOverrideDisabled.value || !reimbursementStore?.overridePayoutProof || !props.record?.id) {
    return;
  }
  isProofSubmitting.value = true;
  proofSubmitError.value = "";
  try {
    const result = await reimbursementStore.overridePayoutProof(props.record.id, {
      proof_id: activeProof.value?.id ?? null,
      reason: overrideReason.value.trim(),
      password: overridePassword.value,
    });
    if (result?.payout) {
      localPayout.value = result.proof
        ? { ...result.payout, latest_disbursement_proof: result.proof }
        : result.payout;
      if (result.payout.status === "disbursed") {
        emit("proof-verified", result);
      }
    }
  } catch (e) {
    proofSubmitError.value = e.message || "Failed to override payout proof.";
  } finally {
    isProofSubmitting.value = false;
  }
}

function goFromStep1() {
  if (!isStep1Valid.value) return;
  currentStep.value = hasMiddleStep.value ? 2 : 3;
}

function goFromStep2() {
  if (!isStep2Valid.value) {
    if (requiresReferenceInput.value) {
      referenceTouched.value = true;
    }
    return;
  }
  currentStep.value = 3;
}

function goBack() {
  if (currentStep.value === 3) {
    currentStep.value = hasMiddleStep.value ? 2 : 1;
    return;
  }
  if (currentStep.value === 2) {
    currentStep.value = 1;
  }
}

function handleConfirm() {
  if (isProceedDisabled.value) return;
  const trimmedRef = referenceNumber.value.trim();
  const payload = {
    granted_by: grantedBy.value.trim(),
    payout_method: payoutMethod.value,
    payout_method_other: payoutMethod.value === "Other" ? payoutMethodOther.value.trim() : null,
    granter_signature: granterSignature.value,
    password: password.value,
  };
  if (requiresProofForSelectedMethod.value && activePreGrantProof.value?.id) {
    payload.payout_proof_id = Number(activePreGrantProof.value.id);
  }
  if (requiresReferenceInput.value) {
    payload.reference = trimmedRef;
    payload.reference_number = trimmedRef;
  }
  emit("confirm", payload);
}
</script>

<template>
  <Transition name="modal">
    <div
      v-if="isOpen && Boolean(record)"
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
      @click="handleClose"
    >
      <div
        class="relative bg-white w-full max-w-xl rounded-2xl shadow-2xl flex flex-col overflow-hidden max-h-[90vh]"
        @click.stop
      >
        <!-- Modal Header -->
        <div class="border-b border-slate-200 bg-emerald-50/80 px-6 py-4 space-y-3">
          <div class="flex items-start justify-between gap-4">
            <div>
              <h3 class="font-heading text-lg font-bold tracking-tight text-emerald-700">
                {{ isConfirmStep ? confirmTitle : title }}
              </h3>
              <p
                v-if="!isConfirmStep"
                data-testid="payout-header-meta"
                class="text-xs text-emerald-700/80 font-medium mt-0.5 tabular-nums"
              >
                Ref #{{ record?.id }} &bull; {{ formatAmount(estimatedNetPayout, record?.currency || 'PHP') }}
              </p>
            </div>
            <button
              v-if="!isConfirmStep"
              type="button"
              class="text-slate-400 hover:text-slate-600 p-1 rounded-lg hover:bg-slate-200/60 transition-colors"
              aria-label="Close modal"
              @click="handleClose"
            >
              <X class="w-4 h-4" />
            </button>
          </div>

          <!-- Step Indicator (when not resuming legacy post-grant proof upload) -->
          <nav
            v-if="!isProofStep"
            aria-label="Grant payout steps"
            data-testid="grant-payout-stepper"
            class="flex items-center gap-2 text-xs"
          >
            <template v-for="(step, idx) in wizardSteps" :key="step.id">
              <div
                class="flex items-center gap-1.5"
                :data-testid="`grant-step-pill-${step.number}`"
                :aria-current="currentStep === step.id ? 'step' : undefined"
              >
                <span
                  class="w-5 h-5 rounded-full flex items-center justify-center text-[11px] font-bold transition-colors"
                  :class="
                    currentStep > step.id
                      ? 'bg-emerald-600 text-white'
                      : currentStep === step.id
                        ? 'bg-primary text-white'
                        : 'bg-slate-200 text-slate-500'
                  "
                >
                  <Check v-if="currentStep > step.id" class="w-3 h-3" aria-hidden="true" />
                  <template v-else>{{ step.number }}</template>
                </span>
                <span
                  class="font-semibold"
                  :class="
                    currentStep === step.id
                      ? 'text-slate-900'
                      : currentStep > step.id
                        ? 'text-emerald-700'
                        : 'text-slate-400'
                  "
                >
                  {{ step.label }}
                </span>
              </div>
              <div
                v-if="idx < wizardSteps.length - 1"
                class="flex-1 h-0.5 rounded-full transition-colors"
                :class="currentStep > step.id ? 'bg-emerald-500' : 'bg-slate-200'"
                aria-hidden="true"
              />
            </template>
          </nav>
        </div>

        <!-- Modal Body -->
        <div class="px-6 pt-4 pb-5 flex flex-col max-h-[75vh] overflow-y-auto gap-4">
          <!-- Legacy Post-Grant / Re-Disbursement Proof Flow -->
          <template v-if="isProofStep">
            <div
              v-if="payoutStatus === 'verifying'"
              data-testid="payout-verifying-status"
              role="status"
              aria-busy="true"
              aria-live="polite"
              class="rounded-xl border border-blue-200 bg-blue-50/70 p-4 flex items-start gap-3"
            >
              <Loader2 class="w-5 h-5 text-blue-600 animate-spin shrink-0 mt-0.5" />
              <div class="space-y-1">
                <p class="text-sm font-semibold text-blue-900">
                  Verifying disbursement proof
                </p>
                <p class="text-xs text-blue-700 leading-relaxed">
                  Scanning document metadata, extracting reference details, and generating the employee-safe masked copy.
                </p>
              </div>
            </div>

            <div
              v-else-if="isNeedsOverride"
              data-testid="override-comparison-panel"
              class="space-y-4"
            >
              <div class="rounded-xl border border-amber-200 bg-amber-50/70 p-3.5 flex items-start gap-2.5">
                <AlertTriangle class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
                <div class="space-y-1 text-xs text-amber-900">
                  <p class="font-semibold">Manual override required</p>
                  <ul v-if="softFlags.length" class="list-disc pl-4 space-y-0.5">
                    <li v-for="(flag, idx) in softFlags" :key="idx">{{ flag }}</li>
                  </ul>
                </div>
              </div>

              <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 rounded-xl border border-slate-200 bg-slate-50/60 p-3.5 text-xs">
                <div class="space-y-1">
                  <p class="font-semibold text-slate-500">Extracted from proof</p>
                  <p class="text-slate-800 tabular-nums">
                    Amount: <span class="font-semibold">{{ formatAmount(extractedFields.amount ?? 0, record?.currency || 'PHP') }}</span>
                  </p>
                  <p v-if="extractedFields.reference_number" class="text-slate-700 tabular-nums">
                    Ref: <span class="font-medium">{{ extractedFields.reference_number }}</span>
                  </p>
                  <p v-if="extractedFields.account_last4" class="text-slate-700 tabular-nums">
                    Account: <span class="font-medium">****{{ extractedFields.account_last4 }}</span>
                  </p>
                </div>
                <div class="space-y-1">
                  <p class="font-semibold text-slate-500">Expected payout</p>
                  <p class="text-slate-800 tabular-nums">
                    Amount: <span class="font-semibold">{{ formatAmount(activePayout?.amount ?? estimatedNetPayout, record?.currency || 'PHP') }}</span>
                  </p>
                  <p v-if="financeAccountNumber" class="text-slate-700 tabular-nums">
                    Send To Account #: <span class="font-semibold">{{ financeAccountNumber }}</span>
                  </p>
                  <p v-if="record?.payout_provider" class="text-slate-700">
                    Provider: <span class="font-medium">{{ record.payout_provider }}</span>
                  </p>
                </div>
              </div>

              <div class="space-y-1.5">
                <label for="override-reason-input" class="block text-xs font-medium text-slate-700">
                  Override Justification (min 20 characters) <span class="text-danger">*</span>
                </label>
                <textarea
                  id="override-reason-input"
                  data-testid="override-reason-input"
                  v-model="overrideReason"
                  rows="3"
                  class="input w-full"
                  :aria-invalid="Boolean(overrideReasonError)"
                  aria-describedby="override-reason-error"
                  placeholder="Explain why the extracted fields differ (e.g., bank transfer fee deducted)."
                  @blur="overrideReasonTouched = true"
                />
                <div class="flex items-center justify-between min-h-4">
                  <p
                    v-if="overrideReasonError"
                    id="override-reason-error"
                    data-testid="override-reason-error"
                    role="alert"
                    class="text-xs text-red-600"
                  >
                    {{ overrideReasonError }}
                  </p>
                  <span v-else id="override-reason-error" class="text-xs text-slate-400">
                    {{ overrideReason.trim().length }}/20 minimum characters
                  </span>
                </div>
              </div>

              <div class="space-y-1.5">
                <label for="override-password-input" class="block text-xs font-medium text-slate-700">
                  Password <span class="text-danger">*</span>
                </label>
                <div class="relative">
                  <input
                    id="override-password-input"
                    data-testid="override-password-input"
                    :type="showOverridePassword ? 'text' : 'password'"
                    v-model="overridePassword"
                    class="input w-full pr-10"
                    placeholder="Enter your password to authorize override"
                    autocomplete="current-password"
                  />
                  <button
                    type="button"
                    class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 transition-colors"
                    :aria-label="showOverridePassword ? 'Hide password' : 'Show password'"
                    tabindex="-1"
                    @click="showOverridePassword = !showOverridePassword"
                  >
                    <Eye v-if="!showOverridePassword" class="w-4 h-4" />
                    <EyeOff v-else class="w-4 h-4" />
                  </button>
                </div>
              </div>

              <p v-if="proofSubmitError" class="text-xs text-red-600" role="alert">
                {{ proofSubmitError }}
              </p>

              <div class="flex flex-wrap items-center justify-end gap-2 pt-3 border-t border-slate-100">
                <BaseButton variant="secondary" :disabled="isProofSubmitting" @click="handleClose">
                  Close
                </BaseButton>
                <BaseButton
                  data-testid="submit-override-btn"
                  variant="primary"
                  :loading="isProofSubmitting"
                  :disabled="isOverrideDisabled"
                  @click="handleSubmitOverride"
                >
                  {{ isProofSubmitting ? "Authorizing..." : "Override & Verify" }}
                </BaseButton>
              </div>
            </div>

            <div v-else class="space-y-4">
              <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 flex items-start gap-2.5">
                <UploadCloud class="w-4 h-4 text-emerald-600 shrink-0 mt-0.5" />
                <div class="text-xs text-slate-700 space-y-0.5">
                  <p class="font-semibold text-slate-800">Upload bank or e-wallet disbursement proof</p>
                  <p>Accepted formats: JPEG, PNG, or PDF up to 2MB.</p>
                </div>
              </div>

              <div class="space-y-1.5">
                <label for="payout-proof-file-input" class="block text-xs font-medium text-slate-700">
                  Proof File <span class="text-danger">*</span>
                </label>
                <input
                  id="payout-proof-file-input"
                  data-testid="payout-proof-file-input"
                  type="file"
                  accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                  class="block w-full text-xs text-slate-600 file:mr-3 file:py-2 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-emerald-50 file:text-emerald-700 hover:file:bg-emerald-100"
                  aria-describedby="payout-proof-file-error"
                  @change="handleProofFileChange"
                />
                <p id="payout-proof-file-error" class="text-xs text-red-600 min-h-4" role="alert">
                  {{ proofFileError }}
                </p>
              </div>

              <p v-if="proofSubmitError" class="text-xs text-red-600" role="alert">
                {{ proofSubmitError }}
              </p>

              <div class="flex flex-wrap items-center justify-end gap-2 pt-3 border-t border-slate-100">
                <BaseButton variant="secondary" :disabled="isProofSubmitting" @click="handleClose">
                  Close
                </BaseButton>
                <BaseButton
                  data-testid="upload-payout-proof-btn"
                  variant="primary"
                  :loading="isProofSubmitting"
                  :disabled="!selectedProofFile || Boolean(proofFileError) || isProofSubmitting"
                  @click="handleUploadProof"
                >
                  {{ isProofSubmitting ? "Uploading..." : "Upload Proof" }}
                </BaseButton>
              </div>
            </div>
          </template>

          <!-- Step 1: Requestor Summary & Granted By -->
          <Transition v-else name="step-fade" mode="out-in">
            <div v-if="currentStep === 1" key="step-1" class="space-y-4">
              <div class="rounded-xl border border-slate-200 bg-slate-50/60 p-4 grid grid-cols-2 gap-3 text-left">
                <div>
                  <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Date of Request</p>
                  <p class="text-xs font-semibold text-slate-700 mt-0.5 tabular-nums">
                    {{ formatDate(pickValidDate(record?.date, record?.requested, record?.created_at)) }}
                  </p>
                </div>
                <div>
                  <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Date of Approval</p>
                  <p class="text-xs font-semibold text-slate-700 mt-0.5 tabular-nums">
                    {{ formatDate(pickValidDate(record?.approved_at, record?.approvedAt, record?.payout?.approved_at, record?.updated_at, record?.updatedAt)) }}
                  </p>
                </div>
                <div>
                  <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Date of Granting</p>
                  <p class="text-xs font-semibold text-slate-700 mt-0.5 tabular-nums">
                    {{ formatDate(new Date().toISOString()) }}
                  </p>
                </div>
                <div>
                  <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">
                    {{ estimatedDeduction > 0 ? "Net Amount to Receive" : "Amount to Receive" }}
                  </p>
                  <p class="text-xs font-bold text-primary mt-0.5 tabular-nums">
                    {{ formatAmount(estimatedNetPayout, record?.currency || 'PHP') }}
                  </p>
                </div>
                <div class="col-span-2 pt-2 border-t border-slate-200/60">
                  <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Approved by</p>
                  <p class="text-xs font-medium text-slate-700 mt-0.5">
                    {{ record?.approved_by || record?.approvedBy || record?.payout?.approved_by || 'Approver' }}
                  </p>
                </div>
                <div
                  data-testid="requested-payout-summary"
                  class="col-span-2 pt-2 border-t border-slate-200/60 space-y-1.5"
                >
                  <div>
                    <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">
                      Requested Payout Destination
                    </p>
                    <p class="text-xs font-semibold text-slate-700 mt-0.5 tabular-nums">
                      {{ requestedPayoutSummary || (isFullPenaltyOffset ? 'Penalty Offset' : payoutMethod) }}
                    </p>
                  </div>
                  <div
                    v-if="financeAccountNumber"
                    data-testid="grant-payout-account-number"
                    class="flex items-center justify-between gap-2 rounded-md bg-white/80 border border-slate-200 px-2.5 py-1.5"
                  >
                    <div class="min-w-0">
                      <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">
                        Send To Account #
                      </p>
                      <p class="text-xs font-semibold text-primary tabular-nums break-all">
                        {{ financeAccountNumber }}
                      </p>
                    </div>
                    <button
                      v-if="hasFullAccountNumber"
                      type="button"
                      data-testid="copy-payout-account-btn"
                      class="shrink-0 inline-flex items-center gap-1 rounded px-2 py-1 text-[11px] font-medium text-slate-600 hover:text-primary hover:bg-slate-100 min-h-[36px] transition-colors"
                      :aria-label="copiedAccount ? 'Copied account number' : 'Copy account number'"
                      @click="copyFinanceAccountNumber"
                    >
                      <Check v-if="copiedAccount" class="w-3.5 h-3.5 text-emerald-600" aria-hidden="true" />
                      <Copy v-else class="w-3.5 h-3.5" aria-hidden="true" />
                      <span>{{ copiedAccount ? "Copied" : "Copy" }}</span>
                    </button>
                  </div>
                </div>
              </div>

              <PenaltyDeductionSummaryCard
                v-if="estimatedDeduction > 0"
                :gross-amount="Number(record?.amount || 0)"
                :deduction-amount="estimatedDeduction"
                :net-payout-amount="estimatedNetPayout"
                :unpaid-penalty-total="Number(penaltyPreview?.unpaid_penalty_total || 0)"
                :remaining-penalty-after="Number(penaltyPreview?.remaining_penalty_after || 0)"
                :allocations="penaltyPreview?.allocations || []"
                :currency="record?.currency || 'PHP'"
                :is-locked="false"
              />

              <div class="input-wrapper">
                <label for="grant-granted-by-input" class="input-label mb-1 block">
                  Granted by <span class="text-danger">*</span>
                </label>
                <input
                  id="grant-granted-by-input"
                  data-testid="grant-granted-by-input"
                  v-model="grantedBy"
                  type="text"
                  class="input w-full min-h-[44px]"
                  placeholder="Name of staff granting the payout"
                />
              </div>

              <p
                v-if="isFullPenaltyOffset"
                data-testid="penalty-offset-notice"
                class="text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2"
              >
                Payout method is set to <span class="font-semibold">Penalty Offset</span> because net payout is PHP 0.00.
              </p>
              <p
                v-else-if="requiresProofForSelectedMethod"
                data-testid="proof-required-notice"
                class="text-xs text-blue-700 bg-blue-50 border border-blue-200 rounded-lg px-2.5 py-2 flex items-center gap-1.5"
              >
                <ShieldCheck class="w-3.5 h-3.5 shrink-0" aria-hidden="true" />
                <span>Next step requires uploading and auto-verifying {{ payoutMethod }} proof before you can sign and grant.</span>
              </p>

              <div class="flex items-center justify-end gap-2 pt-3 border-t border-slate-100">
                <BaseButton variant="secondary" :disabled="isSubmitting" @click="handleClose">
                  Cancel
                </BaseButton>
                <BaseButton
                  data-testid="grant-step1-next-btn"
                  variant="primary"
                  class="min-h-[44px]"
                  :disabled="!isStep1Valid || isSubmitting"
                  @click="goFromStep1"
                >
                  {{ hasMiddleStep ? (requiresProofForSelectedMethod ? "Next: Upload & Verify Proof" : "Next: Reference Number") : "Next: Sign & Grant" }}
                </BaseButton>
              </div>
            </div>

            <!-- Step 2: Proof Upload & Strict Verification OR Reference Number -->
            <div v-else-if="currentStep === 2" key="step-2" class="space-y-4">
              <!-- Compact Context Strip -->
              <div class="rounded-xl border border-slate-200 bg-slate-50/70 px-3.5 py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs">
                <div class="space-y-0.5">
                  <p class="font-semibold text-slate-800 tabular-nums">
                    {{ requestedPayoutSummary || payoutMethod }}
                  </p>
                  <p v-if="financeAccountNumber" class="text-slate-600 tabular-nums">
                    Send To Account #: <span class="font-semibold text-primary">{{ financeAccountNumber }}</span>
                  </p>
                </div>
                <p class="font-bold text-primary tabular-nums">
                  {{ formatAmount(estimatedNetPayout, record?.currency || 'PHP') }}
                </p>
              </div>

              <!-- Branch A: Pre-Grant Proof Upload & Verification (Bank Transfer / E-wallet) -->
              <template v-if="requiresProofForSelectedMethod">
                <!-- Pending / Async OCR Verifying -->
                <div
                  v-if="isPreGrantVerifying"
                  data-testid="pregrant-verifying-status"
                  role="status"
                  aria-busy="true"
                  aria-live="polite"
                  class="rounded-xl border border-blue-200 bg-blue-50/70 p-4 flex items-start gap-3"
                >
                  <Loader2 class="w-5 h-5 text-blue-600 animate-spin shrink-0 mt-0.5" />
                  <div class="space-y-1">
                    <p class="text-sm font-semibold text-blue-900">
                      Verifying proof of payment
                    </p>
                    <p class="text-xs text-blue-700 leading-relaxed">
                      Running tamper scan and automated field verification against amount, recipient, and date. You can sign once verified.
                    </p>
                  </div>
                </div>

                <!-- Strictly Verified (Unlocks Next: Sign & Grant) -->
                <div
                  v-else-if="isPreGrantVerified"
                  data-testid="pregrant-verified-card"
                  class="rounded-xl border border-emerald-200 bg-emerald-50/70 p-4 space-y-2.5"
                >
                  <div class="flex items-start gap-2.5">
                    <CheckCircle2 class="w-5 h-5 text-emerald-600 shrink-0 mt-0.5" aria-hidden="true" />
                    <div class="space-y-0.5">
                      <p class="text-sm font-semibold text-emerald-900">
                        Proof Verified
                      </p>
                      <p class="text-xs text-emerald-700">
                        Automated verification passed. Proceed to sign and grant this payout.
                      </p>
                    </div>
                  </div>
                  <div class="grid grid-cols-2 gap-2 rounded-lg bg-white/80 border border-emerald-200/80 p-3 text-xs tabular-nums">
                    <div>
                      <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Amount Matched</p>
                      <p class="font-semibold text-slate-800 mt-0.5">
                        {{ formatAmount(preGrantFields.amount ?? estimatedNetPayout, record?.currency || 'PHP') }}
                      </p>
                    </div>
                    <div v-if="activePreGrantProof?.reference_number || preGrantFields.reference_number">
                      <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Reference No.</p>
                      <p class="font-semibold text-slate-800 mt-0.5">
                        {{ activePreGrantProof?.reference_number || preGrantFields.reference_number }}
                      </p>
                    </div>
                    <div v-if="preGrantFields.transfer_date">
                      <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Transfer Date</p>
                      <p class="font-medium text-slate-700 mt-0.5">{{ preGrantFields.transfer_date }}</p>
                    </div>
                    <div v-if="preGrantFields.account_last4">
                      <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Account Ending</p>
                      <p class="font-medium text-slate-700 mt-0.5">****{{ preGrantFields.account_last4 }}</p>
                    </div>
                  </div>
                </div>

                <!-- Upload Form + Strict Verification Rejection Feedback -->
                <template v-else>
                  <div
                    v-if="isPreGrantRejected"
                    data-testid="pregrant-rejected-alert"
                    role="alert"
                    class="rounded-xl border border-red-200 bg-red-50/80 p-3.5 flex items-start gap-2.5"
                  >
                    <XCircle class="w-4 h-4 text-red-600 shrink-0 mt-0.5" aria-hidden="true" />
                    <div class="space-y-1 text-xs text-red-900">
                      <p class="font-semibold">Proof not verified (grant blocked)</p>
                      <ul v-if="preGrantFailureReasons.length" class="list-disc pl-4 space-y-0.5">
                        <li v-for="(reason, idx) in preGrantFailureReasons" :key="idx">{{ reason }}</li>
                      </ul>
                      <p v-else>Upload a clear, unedited disbursement proof matching the exact net payout and recipient details.</p>
                    </div>
                  </div>

                  <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 flex items-start gap-2.5">
                    <UploadCloud class="w-4 h-4 text-emerald-600 shrink-0 mt-0.5" />
                    <div class="text-xs text-slate-700 space-y-0.5">
                      <p class="font-semibold text-slate-800">Upload proof of payment for verification</p>
                      <p>Accepted formats: JPEG, PNG, or PDF up to 2MB. Verification must pass before signing.</p>
                    </div>
                  </div>

                  <div class="space-y-1.5">
                    <label for="payout-proof-file-input" class="block text-xs font-medium text-slate-700">
                      Proof File <span class="text-danger">*</span>
                    </label>
                    <input
                      id="payout-proof-file-input"
                      data-testid="payout-proof-file-input"
                      type="file"
                      accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                      class="block w-full text-xs text-slate-600 file:mr-3 file:py-2 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-emerald-50 file:text-emerald-700 hover:file:bg-emerald-100"
                      aria-describedby="payout-proof-file-error"
                      @change="handleProofFileChange"
                    />
                    <p id="payout-proof-file-error" class="text-xs text-red-600 min-h-4" role="alert">
                      {{ proofFileError }}
                    </p>
                  </div>

                  <p v-if="proofSubmitError" class="text-xs text-red-600" role="alert">
                    {{ proofSubmitError }}
                  </p>

                  <div class="flex justify-end">
                    <BaseButton
                      data-testid="upload-payout-proof-btn"
                      variant="secondary"
                      class="min-h-[44px]"
                      :loading="isProofSubmitting"
                      :disabled="!selectedProofFile || Boolean(proofFileError) || isProofSubmitting"
                      @click="handlePreGrantUploadProof"
                    >
                      {{ isProofSubmitting ? "Verifying..." : (isPreGrantRejected ? "Re-upload & Verify Proof" : "Upload & Verify Proof") }}
                    </BaseButton>
                  </div>
                </template>
              </template>

              <!-- Branch B: Reference Number (Card / Visa / Other / Cash Advance) -->
              <div v-else-if="requiresReferenceInput" class="input-wrapper space-y-1">
                <label for="payout-reference-number-input" class="input-label mb-1 block">
                  Reference Number <span class="text-danger">*</span>
                </label>
                <input
                  id="payout-reference-number-input"
                  data-testid="payout-reference-input"
                  v-model="referenceNumber"
                  type="text"
                  maxlength="100"
                  class="input w-full min-h-[44px] tabular-nums"
                  :class="{ 'input-error': referenceError }"
                  placeholder="Enter transaction or voucher reference number"
                  :aria-invalid="Boolean(referenceError)"
                  :aria-describedby="referenceError ? 'payout-reference-error' : undefined"
                  @blur="referenceTouched = true"
                />
                <p v-if="referenceError" id="payout-reference-error" role="alert" class="text-xs text-danger">
                  {{ referenceError }}
                </p>
              </div>

              <div class="flex items-center justify-between gap-2 pt-3 border-t border-slate-100">
                <BaseButton
                  data-testid="grant-step2-back-btn"
                  variant="secondary"
                  :disabled="isProofSubmitting"
                  @click="goBack"
                >
                  Back
                </BaseButton>
                <BaseButton
                  data-testid="grant-step2-next-btn"
                  variant="primary"
                  class="min-h-[44px]"
                  :disabled="!isStep2Valid || isProofSubmitting"
                  @click="goFromStep2"
                >
                  Next: Sign &amp; Grant
                </BaseButton>
              </div>
            </div>

            <!-- Step 3: Signify & Confirm Grant (Signature + Handover Password) -->
            <div v-else key="step-3" class="space-y-3.5">
              <p class="text-sm text-slate-600 leading-relaxed">
                {{ resolvedConfirmMessage }}
              </p>

              <div class="pt-1 border-t border-slate-100 space-y-1.5 flex flex-col items-center">
                <BaseSignaturePad
                  v-model="granterSignature"
                  label="Granter's Signature *"
                  placeholder="Draw granter's signature here"
                  required
                />
              </div>

              <input
                type="text"
                :value="auth?.user?.email"
                autocomplete="username"
                tabindex="-1"
                aria-hidden="true"
                class="sr-only"
              />

              <div class="space-y-1.5">
                <label for="grant-confirm-password-input" class="block text-xs font-medium text-slate-700">
                  Password <span class="text-danger">*</span>
                </label>
                <div class="relative">
                  <input
                    id="grant-confirm-password-input"
                    data-testid="grant-confirm-password-input"
                    :type="showPassword ? 'text' : 'password'"
                    v-model="password"
                    class="input w-full pr-10 min-h-[44px]"
                    placeholder="Enter your password"
                    autocomplete="current-password"
                    @keyup.enter="handleConfirm"
                  />
                  <button
                    type="button"
                    class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 transition-colors"
                    :aria-label="showPassword ? 'Hide password' : 'Show password'"
                    tabindex="-1"
                    @click="showPassword = !showPassword"
                  >
                    <Eye v-if="!showPassword" class="w-4 h-4" />
                    <EyeOff v-else class="w-4 h-4" />
                  </button>
                </div>
              </div>

              <div class="flex items-center justify-between gap-2 pt-3 border-t border-slate-100">
                <BaseButton
                  data-testid="grant-step3-back-btn"
                  variant="secondary"
                  class="min-h-9 px-4"
                  :disabled="isSubmitting"
                  @click="goBack"
                >
                  Back
                </BaseButton>
                <BaseButton
                  data-testid="final-grant-proceed-btn"
                  variant="primary"
                  class="min-h-[44px] px-5"
                  :loading="isSubmitting"
                  :disabled="isProceedDisabled"
                  @click="handleConfirm"
                >
                  {{ isSubmitting ? "Processing..." : confirmLabel }}
                </BaseButton>
              </div>
            </div>
          </Transition>
        </div>
      </div>
    </div>
  </Transition>
</template>

<style scoped>
.modal-enter-active {
  transition: opacity 200ms cubic-bezier(0.16, 1, 0.3, 1);
}
.modal-leave-active {
  transition: opacity 130ms cubic-bezier(0.7, 0, 0.84, 0);
}
.modal-enter-from,
.modal-leave-to {
  opacity: 0;
}
.step-fade-enter-active {
  transition: opacity 180ms cubic-bezier(0.16, 1, 0.3, 1),
    transform 180ms cubic-bezier(0.16, 1, 0.3, 1);
}
.step-fade-leave-active {
  transition: opacity 120ms cubic-bezier(0.7, 0, 0.84, 0);
}
.step-fade-enter-from,
.step-fade-leave-to {
  opacity: 0;
  transform: translateY(-4px);
}
@media (prefers-reduced-motion: reduce) {
  .modal-enter-active,
  .modal-leave-active,
  .step-fade-enter-active,
  .step-fade-leave-active {
    transition-duration: 0.01ms;
    transform: none;
  }
}
</style>
