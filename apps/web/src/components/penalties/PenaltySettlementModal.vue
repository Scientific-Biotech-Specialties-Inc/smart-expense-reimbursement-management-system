<script setup>
import { ref, computed, watch, onBeforeUnmount } from "vue";
import { getActivePinia } from "pinia";
import { usePenaltyStore } from "@/stores/penalty";
import { useToast } from "@/composables/useToast";
import BaseButton from "@/components/base/BaseButton.vue";
import BasePaymentProofWizardModal from "@/components/base/BasePaymentProofWizardModal.vue";
import CopyableFieldBox from "@/components/base/CopyableFieldBox.vue";
import { formatPhpAmount, formatMediumDate } from "@/utils/penaltyFormatters";
import { validatePayoutProofFile } from "@/utils/fileUtils";
import { AlertTriangle, UploadCloud, ShieldCheck, CheckCircle2, Loader2, Sparkles } from "lucide-vue-next";

const penaltyStore = getActivePinia() ? usePenaltyStore() : null;
const { addToast } = useToast();

const props = defineProps({
  isOpen: {
    type: Boolean,
    default: false,
  },
  overdueItem: {
    type: Object,
    default: null,
  },
  channels: {
    type: Array,
    default: () => [],
  },
});

const emit = defineEmits(["close", "submitted"]);

const METHOD_GROUPS = [
  { key: "maya", label: "Maya" },
  { key: "gcash", label: "GCash" },
  { key: "bank_transfer", label: "Bank Transfer (BDO / BPI)" },
];

const currentStep = ref(1);
const selectedMethod = ref("maya");
const selectedChannelId = ref(null);
const paymentDate = ref("");
const referenceNumber = ref("");
const referenceTouched = ref(false);
const dateTouched = ref(false);
const selectedFile = ref(null);
const fileError = ref("");
const extractError = ref("");
const submitError = ref("");
const isExtracting = ref(false);
const isSubmitting = ref(false);
const draftSettlement = ref(null);
const wasReferenceAutoExtracted = ref(false);
const extractionNotice = ref("");
const extractionTimedOut = ref(false);

// Payout-proof OCR (PaddleOCR + callback) routinely takes ~30s, so poll 60s
// before offering the manual-entry fallback; Keep waiting resumes another window.
const POLL_INTERVAL_MS = 2000;
const MAX_POLL_ATTEMPTS = 30;

let pollTimer = null;
let pollAttempts = 0;

function stopPolling() {
  if (pollTimer) {
    clearInterval(pollTimer);
    pollTimer = null;
  }
}

onBeforeUnmount(() => {
  stopPolling();
});

const wizardSteps = [
  { id: 1, number: 1, label: "Overdue Info" },
  { id: 2, number: 2, label: "Upload & Extract" },
  { id: 3, number: 3, label: "Review & Submit" },
];

const availableChannels = computed(() => {
  const list = props.channels?.length ? props.channels : penaltyStore?.paymentChannels || [];
  return list.filter((c) => c.is_active !== false);
});

const channelsForSelectedMethod = computed(() =>
  availableChannels.value.filter((c) => c.channel_type === selectedMethod.value),
);

const activeChannel = computed(
  () =>
    channelsForSelectedMethod.value.find((c) => Number(c.id) === Number(selectedChannelId.value)) ||
    channelsForSelectedMethod.value[0] ||
    null,
);

const unsettledAmount = computed(() => Number(props.overdueItem?.unpaid_penalty ?? 0));
const transferNoteCode = computed(() => String(props.overdueItem?.transfer_note_code || ""));
const previousRejection = computed(() => {
  const latest = props.overdueItem?.latest_settlement;
  if (latest?.status === "rejected" && latest?.rejection_reason) {
    return latest.rejection_reason;
  }
  return "";
});

const todayIso = computed(() => {
  const d = new Date();
  const yyyy = d.getFullYear();
  const mm = String(d.getMonth() + 1).padStart(2, "0");
  const dd = String(d.getDate()).padStart(2, "0");
  return `${yyyy}-${mm}-${dd}`;
});

const headerSubtitle = computed(() => {
  if (!props.overdueItem) return "";
  return `${props.overdueItem.reference_no || "Cash Advance"} \u2022 ${formatPhpAmount(unsettledAmount.value)}`;
});

const referenceError = computed(() => {
  if (!referenceTouched.value) return "";
  if (!referenceNumber.value.trim()) return "Reference number is required.";
  if (referenceNumber.value.trim().length < 3) return "Reference number must be at least 3 characters.";
  return "";
});

const dateError = computed(() => {
  if (!dateTouched.value) return "";
  if (!paymentDate.value) return "Payment date is required.";
  if (paymentDate.value > todayIso.value) return "Payment date cannot be in the future.";
  return "";
});

const isProofReady = computed(
  () => Boolean(draftSettlement.value?.id) && !isExtracting.value && !extractError.value,
);

const isStep1Valid = computed(() => Boolean(activeChannel.value) && unsettledAmount.value > 0);
const isStep2Valid = computed(
  () =>
    isProofReady.value &&
    Boolean(paymentDate.value) &&
    paymentDate.value <= todayIso.value &&
    referenceNumber.value.trim().length >= 3 &&
    !fileError.value,
);

function normalizeExtractedDate(raw) {
  if (!raw || typeof raw !== "string") return "";
  const match = raw.trim().match(/^(\d{4}-\d{2}-\d{2})/);
  if (match && match[1] <= todayIso.value) return match[1];
  const parsed = new Date(raw);
  if (Number.isNaN(parsed.getTime())) return "";
  const yyyy = parsed.getFullYear();
  const mm = String(parsed.getMonth() + 1).padStart(2, "0");
  const dd = String(parsed.getDate()).padStart(2, "0");
  const iso = `${yyyy}-${mm}-${dd}`;
  return iso <= todayIso.value ? iso : "";
}

function applyExtractedFields(settlement) {
  extractionTimedOut.value = false;
  const fields = settlement?.extracted_fields_json || {};
  const extractedRef = String(
    fields.reference_number || fields.invoice_number || settlement?.reference_number || "",
  ).trim();
  const extractedDate = normalizeExtractedDate(
    fields.transfer_date || fields.transaction_date || "",
  );

  if (extractedRef) {
    referenceNumber.value = extractedRef;
    wasReferenceAutoExtracted.value = true;
    extractionNotice.value = "";
  } else {
    wasReferenceAutoExtracted.value = false;
    extractionNotice.value =
      "Reference number could not be auto-extracted from this file. Please enter it manually below.";
  }

  if (extractedDate) {
    paymentDate.value = extractedDate;
  }
}

watch(
  () => [props.isOpen, props.overdueItem?.cash_advance_id],
  ([open]) => {
    stopPolling();
    if (open) {
      currentStep.value = 1;
      const firstChannel = availableChannels.value[0] || null;
      selectedMethod.value = firstChannel?.channel_type || "maya";
      selectedChannelId.value = firstChannel?.id || null;
      paymentDate.value = todayIso.value;
      referenceNumber.value = "";
      referenceTouched.value = false;
      dateTouched.value = false;
      selectedFile.value = null;
      fileError.value = "";
      extractError.value = "";
      submitError.value = "";
      isExtracting.value = false;
      draftSettlement.value = null;
      wasReferenceAutoExtracted.value = false;
      extractionNotice.value = "";
      extractionTimedOut.value = false;
    }
  },
  { immediate: true },
);

watch(selectedMethod, () => {
  const match = channelsForSelectedMethod.value[0] || null;
  selectedChannelId.value = match?.id || null;
});

function handleClose() {
  if (isSubmitting.value) return;
  stopPolling();
  emit("close");
}

function startPollingExtraction(settlementId) {
  stopPolling();
  pollAttempts = 0;
  pollTimer = setInterval(async () => {
    pollAttempts += 1;
    try {
      const fresh = await penaltyStore.fetchPenaltySettlement(settlementId);
      if (fresh && fresh.content_match_status !== "pending") {
        stopPolling();
        draftSettlement.value = fresh;
        applyExtractedFields(fresh);
        isExtracting.value = false;
        return;
      }
    } catch {
      // Keep polling briefly on transient network errors
    }
    if (pollAttempts >= MAX_POLL_ATTEMPTS) {
      stopPolling();
      isExtracting.value = false;
      wasReferenceAutoExtracted.value = false;
      extractionTimedOut.value = true;
      extractionNotice.value =
        "OCR extraction is still taking longer than expected. Keep waiting for the auto-extracted reference, or enter the reference number manually to continue.";
    }
  }, POLL_INTERVAL_MS);
}

function keepWaitingForExtraction() {
  if (!draftSettlement.value?.id || isExtracting.value) return;
  extractionNotice.value = "";
  extractionTimedOut.value = false;
  isExtracting.value = true;
  startPollingExtraction(draftSettlement.value.id);
}

async function handleFileChange(event) {
  stopPolling();
  const file = event?.target?.files?.[0] || null;
  selectedFile.value = file;
  submitError.value = "";
  extractError.value = "";
  extractionNotice.value = "";
  extractionTimedOut.value = false;
  wasReferenceAutoExtracted.value = false;
  draftSettlement.value = null;

  if (!file) {
    fileError.value = "";
    return;
  }

  const validationMsg = validatePayoutProofFile(file) || "";
  fileError.value = validationMsg;
  if (validationMsg || !penaltyStore?.extractPenaltyProof || !activeChannel.value) {
    return;
  }

  isExtracting.value = true;
  try {
    const formData = new FormData();
    formData.append("cash_advance_id", String(props.overdueItem.cash_advance_id));
    formData.append("company_payment_account_id", String(activeChannel.value.id));
    formData.append("payment_method", selectedMethod.value);
    formData.append("amount_paid", unsettledAmount.value.toFixed(2));
    formData.append("proof", file);

    const draft = await penaltyStore.extractPenaltyProof(formData);
    draftSettlement.value = draft;

    if (draft?.content_match_status && draft.content_match_status !== "pending") {
      applyExtractedFields(draft);
      isExtracting.value = false;
    } else if (draft?.id && penaltyStore?.fetchPenaltySettlement) {
      startPollingExtraction(draft.id);
    } else {
      isExtracting.value = false;
    }
  } catch (err) {
    isExtracting.value = false;
    extractError.value = err?.message || "Proof scan failed. Please upload a valid unedited receipt.";
  }
}

function goStep1Next() {
  if (!isStep1Valid.value) return;
  currentStep.value = 2;
}

function goStep2Next() {
  referenceTouched.value = true;
  dateTouched.value = true;
  if (!selectedFile.value && !fileError.value) {
    fileError.value = "Proof of payment is required.";
  }
  if (!isStep2Valid.value) return;
  currentStep.value = 3;
}

function goBack() {
  if (currentStep.value > 1) {
    currentStep.value -= 1;
  }
}

async function handleSubmit() {
  if (!isStep1Valid.value || !isStep2Valid.value || isSubmitting.value || !penaltyStore) return;

  isSubmitting.value = true;
  submitError.value = "";

  try {
    let created;
    if (draftSettlement.value?.id && penaltyStore.submitDraftPenaltySettlement) {
      created = await penaltyStore.submitDraftPenaltySettlement(draftSettlement.value.id, {
        amount_paid: Number(unsettledAmount.value.toFixed(2)),
        payment_date: paymentDate.value,
        reference_number: referenceNumber.value.trim(),
      });
    } else {
      const formData = new FormData();
      formData.append("cash_advance_id", String(props.overdueItem.cash_advance_id));
      formData.append("company_payment_account_id", String(activeChannel.value.id));
      formData.append("payment_method", selectedMethod.value);
      formData.append("amount_paid", unsettledAmount.value.toFixed(2));
      formData.append("payment_date", paymentDate.value);
      formData.append("reference_number", referenceNumber.value.trim());
      formData.append("proof", selectedFile.value);
      created = await penaltyStore.submitPenaltySettlement(formData);
    }

    addToast({
      type: "success",
      message: "Overdue payment proof submitted for Finance verification.",
    });
    emit("submitted", created);
    emit("close");
  } catch (err) {
    submitError.value = err?.message || "Failed to submit overdue settlement proof.";
  } finally {
    isSubmitting.value = false;
  }
}
</script>

<template>
  <BasePaymentProofWizardModal
    :is-open="isOpen && Boolean(overdueItem)"
    title="Settle Overdue Charge"
    :subtitle="headerSubtitle"
    subtitle-test-id="settlement-header-meta"
    :steps="wizardSteps"
    :current-step="currentStep"
    :show-close="!isSubmitting"
    stepper-aria-label="Overdue settlement steps"
    stepper-test-id="penalty-settlement-stepper"
    step-pill-test-id-prefix="settlement-step-pill"
    @close="handleClose"
  >
    <Transition name="step-fade" mode="out-in">
      <!-- STEP 1: Overdue Charge Summary & SBSI Payment Instructions -->
      <div v-if="currentStep === 1" key="step-1" class="space-y-4">
        <div
          v-if="previousRejection"
          data-testid="settlement-rejection-notice"
          role="alert"
          class="rounded-xl border border-amber-200 bg-amber-50/80 p-3.5 flex items-start gap-2.5 text-xs text-amber-900"
        >
          <AlertTriangle class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" aria-hidden="true" />
          <div>
            <p class="font-semibold">Previous proof rejected</p>
            <p class="mt-0.5">{{ previousRejection }}</p>
          </div>
        </div>

        <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-4 grid grid-cols-2 gap-3 text-left">
          <div>
            <p class="text-[11px] font-semibold text-slate-500">Cash Advance</p>
            <p class="text-xs font-bold text-slate-800 mt-0.5 tabular-nums">
              {{ overdueItem?.reference_no }}
            </p>
          </div>
          <div>
            <p class="text-[11px] font-semibold text-slate-500">Days Overdue</p>
            <p class="text-xs font-semibold text-slate-800 mt-0.5 tabular-nums">
              {{ overdueItem?.days_overdue ?? 0 }} days
            </p>
          </div>
          <div>
            <p class="text-[11px] font-semibold text-slate-500">Total Overdue Accrued</p>
            <p class="text-xs font-semibold text-slate-700 mt-0.5 tabular-nums">
              {{ formatPhpAmount(overdueItem?.accrued_penalty ?? 0) }}
            </p>
          </div>
          <div>
            <p class="text-[11px] font-semibold text-slate-500">Unsettled Overdue Amount</p>
            <p class="text-sm font-bold text-primary mt-0.5 tabular-nums">
              {{ formatPhpAmount(unsettledAmount) }}
            </p>
          </div>
        </div>

        <!-- Payment Method Selector -->
        <div class="space-y-2">
          <label class="block text-xs font-semibold text-slate-700">
            Payment Method <span class="text-danger">*</span>
          </label>
          <div
            role="radiogroup"
            aria-label="Payment method"
            class="grid grid-cols-1 sm:grid-cols-3 gap-2"
          >
            <button
              v-for="method in METHOD_GROUPS"
              :key="method.key"
              type="button"
              role="radio"
              :aria-checked="selectedMethod === method.key"
              :data-testid="`method-option-${method.key}`"
              class="min-h-[44px] rounded-xl border px-3 py-2 text-xs font-semibold transition-colors duration-150 ease-out text-left sm:text-center"
              :class="
                selectedMethod === method.key
                  ? 'border-primary bg-primary/5 text-primary ring-1 ring-primary/30'
                  : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
              "
              @click="selectedMethod = method.key"
            >
              {{ method.label }}
            </button>
          </div>
        </div>

        <!-- Bank selector when multiple banks (BDO / BPI) exist -->
        <div v-if="channelsForSelectedMethod.length > 1" class="space-y-1.5">
          <label for="bank-channel-select" class="block text-xs font-semibold text-slate-700">
            Select Receiving Bank <span class="text-danger">*</span>
          </label>
          <select
            id="bank-channel-select"
            v-model="selectedChannelId"
            data-testid="bank-channel-select"
            class="input w-full min-h-[44px]"
          >
            <option
              v-for="ch in channelsForSelectedMethod"
              :key="ch.id"
              :value="ch.id"
            >
              {{ ch.provider_name }} - {{ ch.account_number }}
            </option>
          </select>
        </div>

        <!-- SBSI Account Details & Required Transfer Note -->
        <div
          v-if="activeChannel"
          data-testid="sbsi-channel-details"
          class="rounded-xl border border-emerald-200 bg-emerald-50/50 p-4 space-y-2.5"
        >
          <div class="flex items-center justify-between gap-2">
            <p class="text-xs font-bold text-emerald-900">
              SBSI Receiving Account ({{ activeChannel.provider_name }})
            </p>
            <span class="text-xs font-semibold text-emerald-800">
              {{ activeChannel.account_name }}
            </span>
          </div>

          <CopyableFieldBox
            label="Account Number"
            :value="activeChannel.account_number"
            container-test-id="sbsi-account-number-box"
            button-test-id="copy-sbsi-account-btn"
            copy-aria-label="Copy SBSI account number"
            copied-aria-label="Copied SBSI account number"
          />

          <CopyableFieldBox
            label="Required Transfer Note"
            :value="transferNoteCode"
            container-test-id="required-transfer-note-box"
            button-test-id="copy-transfer-note-btn"
            copy-aria-label="Copy required transfer note"
            copied-aria-label="Copied required transfer note"
          />

          <p v-if="activeChannel.instructions" class="text-xs text-emerald-900/90 leading-relaxed">
            {{ activeChannel.instructions }}
          </p>
        </div>

        <div class="flex items-center justify-end gap-2 pt-3 border-t border-slate-100">
          <BaseButton variant="secondary" @click="handleClose">Cancel</BaseButton>
          <BaseButton
            data-testid="settlement-step1-next-btn"
            variant="primary"
            class="min-h-[44px]"
            :disabled="!isStep1Valid"
            @click="goStep1Next"
          >
            Next: Upload &amp; Extract Proof
          </BaseButton>
        </div>
      </div>

      <!-- STEP 2: Upload Proof First -> Auto-Extract Reference # & Date -->
      <div v-else-if="currentStep === 2" key="step-2" class="space-y-4">
        <div class="rounded-xl border border-slate-200 bg-slate-50/70 px-3.5 py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs">
          <div>
            <p class="font-semibold text-slate-800">
              {{ activeChannel?.provider_name }} ({{ activeChannel?.account_number }})
            </p>
            <p class="text-slate-600 tabular-nums">
              Transfer Note: <span class="font-semibold text-primary">{{ transferNoteCode }}</span>
            </p>
          </div>
          <p class="font-bold text-primary tabular-nums">
            {{ formatPhpAmount(unsettledAmount) }}
          </p>
        </div>

        <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 flex items-start gap-2.5">
          <UploadCloud class="w-4 h-4 text-emerald-600 shrink-0 mt-0.5" aria-hidden="true" />
          <div class="text-xs text-slate-700 space-y-0.5">
            <p class="font-semibold text-slate-800">Upload proof of payment to auto-extract reference</p>
            <p>Accepted formats: JPEG, PNG, or PDF up to 2MB. Unedited screenshots or bank PDFs only.</p>
          </div>
        </div>

        <div>
          <label for="settlement-proof-file-input" class="block text-xs font-semibold text-slate-700 mb-1">
            Proof of Payment <span class="text-danger">*</span>
          </label>
          <input
            id="settlement-proof-file-input"
            data-testid="settlement-proof-file-input"
            type="file"
            accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
            class="block w-full text-xs text-slate-600 file:mr-3 file:py-2.5 file:px-3.5 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-emerald-50 file:text-emerald-700 hover:file:bg-emerald-100"
            aria-describedby="settlement-proof-file-error"
            @change="handleFileChange"
          />
          <p id="settlement-proof-file-error" role="alert" class="text-xs text-red-600 min-h-4 mt-1">
            {{ fileError || extractError }}
          </p>
        </div>

        <!-- Extracting Spinner -->
        <div
          v-if="isExtracting"
          data-testid="settlement-extracting-status"
          role="status"
          aria-live="polite"
          class="rounded-xl border border-blue-200 bg-blue-50/70 p-3.5 flex items-center gap-3 text-xs text-blue-900"
        >
          <Loader2 class="w-4 h-4 text-blue-600 animate-spin shrink-0" aria-hidden="true" />
          <span>Scanning metadata and extracting reference number from your proof...</span>
        </div>

        <!-- Auto-Extracted Notice / Manual Fallback Notice -->
        <div
          v-else-if="isProofReady && wasReferenceAutoExtracted"
          data-testid="settlement-extracted-badge"
          class="rounded-xl border border-emerald-200 bg-emerald-50/70 p-3 flex items-center gap-2 text-xs text-emerald-900"
        >
          <Sparkles class="w-4 h-4 text-emerald-600 shrink-0" aria-hidden="true" />
          <span>Reference number automatically extracted from your proof. Please verify before continuing.</span>
        </div>
        <div
          v-else-if="extractionNotice"
          class="rounded-xl border border-amber-200 bg-amber-50/70 p-3 flex items-center gap-2 text-xs text-amber-900"
        >
          <AlertTriangle class="w-4 h-4 text-amber-600 shrink-0" aria-hidden="true" />
          <span class="flex-1">{{ extractionNotice }}</span>
          <BaseButton
            v-if="extractionTimedOut"
            data-testid="settlement-keep-waiting-btn"
            variant="secondary"
            class="shrink-0"
            @click="keepWaitingForExtraction"
          >
            Keep waiting
          </BaseButton>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
          <div>
            <label for="settlement-amount-input" class="block text-xs font-semibold text-slate-700 mb-1">
              Amount Paid (PHP)
            </label>
            <input
              id="settlement-amount-input"
              data-testid="settlement-amount-input"
              :value="unsettledAmount.toFixed(2)"
              type="text"
              readonly
              class="input w-full min-h-[44px] bg-slate-100 text-slate-700 font-semibold tabular-nums cursor-not-allowed"
            />
            <p class="text-[11px] text-slate-500 mt-1">Full unsettled overdue balance is required.</p>
          </div>

          <div>
            <label for="settlement-date-input" class="block text-xs font-semibold text-slate-700 mb-1">
              Payment Date <span class="text-danger">*</span>
            </label>
            <input
              id="settlement-date-input"
              data-testid="settlement-date-input"
              v-model="paymentDate"
              type="date"
              :max="todayIso"
              class="input w-full min-h-[44px] tabular-nums"
              :class="{ 'input-error': dateError }"
              :aria-invalid="Boolean(dateError)"
              aria-describedby="settlement-date-error"
              @blur="dateTouched = true"
            />
            <p id="settlement-date-error" role="alert" class="text-xs text-red-600 min-h-4 mt-1">
              {{ dateError }}
            </p>
          </div>
        </div>

        <div>
          <div class="flex items-center justify-between mb-1">
            <label for="settlement-reference-input" class="block text-xs font-semibold text-slate-700">
              Reference Number <span class="text-danger">*</span>
            </label>
            <span
              v-if="wasReferenceAutoExtracted"
              class="text-[11px] font-semibold text-emerald-700"
            >
              Auto-extracted
            </span>
          </div>
          <input
            id="settlement-reference-input"
            data-testid="settlement-reference-input"
            v-model="referenceNumber"
            type="text"
            maxlength="100"
            :disabled="isExtracting"
            class="input w-full min-h-[44px] tabular-nums"
            :class="{ 'input-error': referenceError }"
            placeholder="Upload proof above to auto-extract or enter reference number"
            :aria-invalid="Boolean(referenceError)"
            aria-describedby="settlement-reference-error"
            @blur="referenceTouched = true"
          />
          <p id="settlement-reference-error" role="alert" class="text-xs text-red-600 min-h-4 mt-1">
            {{ referenceError }}
          </p>
        </div>

        <div class="flex items-center justify-between gap-2 pt-3 border-t border-slate-100">
          <BaseButton variant="secondary" :disabled="isExtracting" @click="goBack">Back</BaseButton>
          <BaseButton
            data-testid="settlement-step2-next-btn"
            variant="primary"
            class="min-h-[44px]"
            :disabled="!isStep2Valid || isExtracting"
            @click="goStep2Next"
          >
            Next: Review &amp; Submit
          </BaseButton>
        </div>
      </div>

      <!-- STEP 3: Review & Confirm Submission -->
      <div v-else key="step-3" class="space-y-4">
        <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-4 space-y-3 text-xs">
          <div class="flex items-center gap-2 text-emerald-800 font-semibold">
            <ShieldCheck class="w-4 h-4 shrink-0" aria-hidden="true" />
            <span>Confirm Overdue Settlement Submission</span>
          </div>
          <div class="grid grid-cols-2 gap-3">
            <div>
              <p class="text-[11px] font-semibold text-slate-500">Cash Advance</p>
              <p class="font-bold text-slate-800 tabular-nums mt-0.5">{{ overdueItem?.reference_no }}</p>
            </div>
            <div>
              <p class="text-[11px] font-semibold text-slate-500">Amount Paid</p>
              <p class="font-bold text-primary tabular-nums mt-0.5">{{ formatPhpAmount(unsettledAmount) }}</p>
            </div>
            <div>
              <p class="text-[11px] font-semibold text-slate-500">Payment Channel</p>
              <p class="font-semibold text-slate-800 mt-0.5">{{ activeChannel?.provider_name }}</p>
            </div>
            <div>
              <p class="text-[11px] font-semibold text-slate-500">Payment Date</p>
              <p class="font-semibold text-slate-800 tabular-nums mt-0.5">{{ formatMediumDate(paymentDate) }}</p>
            </div>
            <div>
              <p class="text-[11px] font-semibold text-slate-500">Reference Number</p>
              <p class="font-semibold text-slate-800 tabular-nums mt-0.5">{{ referenceNumber }}</p>
            </div>
            <div>
              <p class="text-[11px] font-semibold text-slate-500">Transfer Note</p>
              <p class="font-semibold text-slate-800 tabular-nums mt-0.5">{{ transferNoteCode }}</p>
            </div>
            <div class="col-span-2">
              <p class="text-[11px] font-semibold text-slate-500">Proof File</p>
              <p class="font-medium text-slate-700 mt-0.5 flex items-center gap-1.5">
                <CheckCircle2 class="w-3.5 h-3.5 text-emerald-600 shrink-0" aria-hidden="true" />
                <span class="truncate">{{ selectedFile?.name }}</span>
              </p>
            </div>
          </div>
        </div>

        <p class="text-xs text-slate-600 leading-relaxed">
          Your receipt will undergo automated Metadata &amp; OCR verification and move to <strong>Pending Verification</strong> until Finance confirms and records the payment.
        </p>

        <p v-if="submitError" role="alert" data-testid="settlement-submit-error" class="text-xs text-red-600">
          {{ submitError }}
        </p>

        <div class="flex items-center justify-between gap-2 pt-3 border-t border-slate-100">
          <BaseButton variant="secondary" :disabled="isSubmitting" @click="goBack">
            Back
          </BaseButton>
          <BaseButton
            data-testid="settlement-submit-btn"
            variant="primary"
            class="min-h-[44px] px-5"
            :loading="isSubmitting"
            :disabled="isSubmitting"
            @click="handleSubmit"
          >
            {{ isSubmitting ? "Submitting..." : "Submit Overdue Payment" }}
          </BaseButton>
        </div>
      </div>
    </Transition>
  </BasePaymentProofWizardModal>
</template>
