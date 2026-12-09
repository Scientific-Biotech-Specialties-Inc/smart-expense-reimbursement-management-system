<script setup>
import { ref, computed, watch } from "vue";
import { getActivePinia } from "pinia";
import { usePenaltyStore } from "@/stores/penalty";
import { useToast } from "@/composables/useToast";
import BaseModal from "@/components/base/BaseModal.vue";
import BaseButton from "@/components/base/BaseButton.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";
import { formatPhpAmount, formatMediumDate } from "@/utils/penaltyFormatters";
import {
  X,
  CheckCircle2,
  AlertTriangle,
  ExternalLink,
  Eye,
  EyeOff,
  Loader2,
  ShieldCheck,
} from "lucide-vue-next";

const penaltyStore = getActivePinia() ? usePenaltyStore() : null;
const { addToast } = useToast();

const props = defineProps({
  isOpen: {
    type: Boolean,
    default: false,
  },
  settlement: {
    type: Object,
    default: null,
  },
});

const emit = defineEmits(["close", "updated"]);

const proofUrl = ref("");
const proofMime = ref("");
const loadingProof = ref(false);
const proofLoadError = ref("");

const activeDecision = ref(""); // '' | 'verify' | 'reject'
const verifyPassword = ref("");
const showPassword = ref(false);
const rejectReason = ref("");
const rejectTouched = ref(false);
const actionError = ref("");
const isSubmitting = ref(false);

const isPendingVerification = computed(
  () => props.settlement?.status === "pending_verification",
);
const extracted = computed(() => props.settlement?.extracted_fields_json || {});
const comparisons = computed(() =>
  Array.isArray(extracted.value?.comparisons) ? extracted.value.comparisons : [],
);
const ocrFlags = computed(() =>
  Array.isArray(extracted.value?.flags) ? extracted.value.flags : [],
);
const confidencePercent = computed(() => {
  const val = extracted.value?.confidence ?? extracted.value?.ocr_confidence_score;
  if (val === null || val === undefined || Number.isNaN(Number(val))) return null;
  return Math.round(Number(val) * 100);
});
const isLowConfidence = computed(
  () => Boolean(extracted.value?.low_confidence) || (confidencePercent.value !== null && confidencePercent.value < 80),
);
const isPdf = computed(() =>
  String(proofMime.value || props.settlement?.proof_mime_type || "").includes("pdf"),
);

const rejectError = computed(() => {
  if (!rejectTouched.value) return "";
  if (rejectReason.value.trim().length < 10) {
    return "Rejection reason must be at least 10 characters.";
  }
  return "";
});

watch(
  () => [props.isOpen, props.settlement?.id],
  async ([open, id]) => {
    activeDecision.value = "";
    verifyPassword.value = "";
    showPassword.value = false;
    rejectReason.value = "";
    rejectTouched.value = false;
    actionError.value = "";
    proofUrl.value = "";
    proofLoadError.value = "";

    if (!open || !id || !penaltyStore?.fetchSettlementProofUrl) return;

    loadingProof.value = true;
    try {
      const res = await penaltyStore.fetchSettlementProofUrl(id);
      proofUrl.value = res?.url || "";
      proofMime.value = res?.mime_type || props.settlement?.proof_mime_type || "";
    } catch (err) {
      proofLoadError.value = err?.message || "Unable to load proof preview.";
    } finally {
      loadingProof.value = false;
    }
  },
  { immediate: true },
);

async function handleConfirmVerify() {
  if (!verifyPassword.value.trim() || isSubmitting.value || !penaltyStore) return;
  isSubmitting.value = true;
  actionError.value = "";
  try {
    const updated = await penaltyStore.verifyAdminSettlement(
      props.settlement.id,
      verifyPassword.value,
    );
    addToast({
      type: "success",
      message: `Verified ${props.settlement.settlement_reference} and recorded overdue payment.`,
    });
    emit("updated", updated);
    emit("close");
  } catch (err) {
    actionError.value = err?.message || "Failed to verify penalty payment.";
  } finally {
    isSubmitting.value = false;
  }
}

async function handleConfirmReject() {
  rejectTouched.value = true;
  if (rejectReason.value.trim().length < 10 || isSubmitting.value || !penaltyStore) return;
  isSubmitting.value = true;
  actionError.value = "";
  try {
    const updated = await penaltyStore.rejectAdminSettlement(
      props.settlement.id,
      rejectReason.value.trim(),
    );
    addToast({
      type: "info",
      message: `Rejected ${props.settlement.settlement_reference}. Employee notified to re-upload.`,
    });
    emit("updated", updated);
    emit("close");
  } catch (err) {
    actionError.value = err?.message || "Failed to reject penalty settlement.";
  } finally {
    isSubmitting.value = false;
  }
}
</script>

<template>
  <BaseModal
    :is-open="isOpen && Boolean(settlement)"
    max-width-class="max-w-4xl"
    content-class="w-[calc(100vw-1.5rem)] sm:w-full"
    z-index-class="z-50"
    title="Review Overdue Settlement"
    description="Inspect uploaded receipt, metadata checks, and OCR content match before recording overdue payment."
    @close="emit('close')"
  >
    <div class="flex max-h-[88vh] flex-col font-sans text-slate-800">
      <!-- Header -->
      <div class="flex items-start justify-between gap-4 border-b border-slate-200 px-6 py-4">
        <div class="min-w-0">
          <div class="flex flex-wrap items-center gap-2.5">
            <h2 class="text-lg font-bold text-slate-900 tabular-nums">
              {{ settlement?.settlement_reference }}
            </h2>
            <StatusBadge v-if="settlement" :status="settlement.status" tier="medium" />
          </div>
          <p class="text-xs text-slate-500 mt-0.5">
            {{ settlement?.user?.name || "Employee" }}
            <span class="mx-1.5">|</span>
            <span class="tabular-nums">{{ settlement?.cash_advance?.reference_no || `CA-${settlement?.cash_advance_id}` }}</span>
            <span class="mx-1.5">|</span>
            <span>Submitted {{ formatMediumDate(settlement?.created_at) }}</span>
          </p>
        </div>
        <button
          type="button"
          aria-label="Close modal"
          class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-slate-800 transition-colors duration-150 ease-out"
          @click="emit('close')"
        >
          <X class="w-4 h-4" aria-hidden="true" />
        </button>
      </div>

      <!-- Body -->
      <div class="flex-1 overflow-y-auto px-6 py-5 space-y-5">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
          <!-- Left: Proof Preview -->
          <div class="space-y-2.5">
            <div class="flex items-center justify-between">
              <h3 class="text-sm font-bold text-slate-800">Uploaded Proof of Payment</h3>
              <a
                v-if="proofUrl"
                :href="proofUrl"
                target="_blank"
                rel="noopener noreferrer"
                class="inline-flex items-center gap-1 text-xs font-semibold text-primary hover:underline"
              >
                <span>Open original</span>
                <ExternalLink class="w-3.5 h-3.5" aria-hidden="true" />
              </a>
            </div>

            <div class="rounded-xl border border-slate-200 bg-slate-50 min-h-[260px] flex items-center justify-center p-3 overflow-hidden">
              <div v-if="loadingProof" class="flex items-center gap-2 text-xs text-slate-500">
                <Loader2 class="w-4 h-4 animate-spin" aria-hidden="true" />
                <span>Loading proof preview...</span>
              </div>
              <p v-else-if="proofLoadError" class="text-xs text-red-600">{{ proofLoadError }}</p>
              <iframe
                v-else-if="proofUrl && isPdf"
                :src="proofUrl"
                title="Proof of Payment PDF"
                class="w-full h-[300px] rounded-lg bg-white"
              />
              <img
                v-else-if="proofUrl"
                :src="proofUrl"
                alt="Uploaded penalty payment proof"
                class="max-h-[320px] w-auto object-contain rounded-lg"
              />
              <p v-else class="text-xs text-slate-400">Preview unavailable.</p>
            </div>

            <!-- Check #1: Metadata Check -->
            <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-3.5 space-y-1.5 text-xs">
              <div class="flex items-center justify-between">
                <span class="font-bold text-slate-700">Check #1: Metadata &amp; Tamper Scan</span>
                <StatusBadge :status="settlement?.metadata_status === 'failed_tamper' ? 'flagged' : 'verified'" tier="low" />
              </div>
              <p class="text-slate-600">
                Format: <span class="font-medium">{{ settlement?.proof_mime_type }}</span>
                <span class="mx-1.5">|</span>
                EXIF/PDF check: <span class="font-medium">{{ settlement?.metadata_status }}</span>
              </p>
              <p class="text-[11px] text-slate-500 tabular-nums truncate">
                SHA-256: {{ settlement?.proof_file_hash }}
              </p>
            </div>
          </div>

          <!-- Right: Submitted Details + Check #2 Content Match -->
          <div class="space-y-4">
            <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-4 grid grid-cols-2 gap-3 text-xs">
              <div>
                <p class="text-[11px] font-semibold text-slate-500">Amount Paid</p>
                <p class="text-sm font-bold text-primary tabular-nums mt-0.5">
                  {{ formatPhpAmount(settlement?.amount_paid ?? 0) }}
                </p>
              </div>
              <div>
                <p class="text-[11px] font-semibold text-slate-500">Payment Date</p>
                <p class="font-semibold text-slate-800 tabular-nums mt-0.5">
                  {{ formatMediumDate(settlement?.payment_date) }}
                </p>
              </div>
              <div>
                <p class="text-[11px] font-semibold text-slate-500">Payment Channel</p>
                <p class="font-semibold text-slate-800 mt-0.5">
                  {{ settlement?.payment_provider }}
                </p>
              </div>
              <div>
                <p class="text-[11px] font-semibold text-slate-500">Reference Number</p>
                <p class="font-semibold text-slate-800 tabular-nums mt-0.5">
                  {{ settlement?.reference_number }}
                </p>
              </div>
              <div>
                <p class="text-[11px] font-semibold text-slate-500">Transfer Note</p>
                <p class="font-semibold text-slate-800 tabular-nums mt-0.5">
                  {{ settlement?.transfer_note_code }}
                </p>
              </div>
              <div>
                <p class="text-[11px] font-semibold text-slate-500">SBSI Destination</p>
                <p class="font-medium text-slate-700 tabular-nums mt-0.5">
                  {{ settlement?.recipient_account_number }}
                </p>
              </div>
            </div>

            <!-- Check #2: OCR Content Match -->
            <div class="rounded-xl border border-slate-200 p-4 space-y-3">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-xs font-bold text-slate-800">Check #2: OCR Content Match</h3>
                <div class="flex items-center gap-2">
                  <span
                    v-if="confidencePercent !== null"
                    data-testid="ocr-confidence-badge"
                    class="text-xs font-semibold tabular-nums"
                    :class="isLowConfidence ? 'text-amber-700' : 'text-emerald-700'"
                  >
                    Confidence: {{ confidencePercent }}%
                  </span>
                  <StatusBadge :status="settlement?.content_match_status || 'pending'" tier="low" />
                </div>
              </div>

              <div
                v-if="settlement?.content_match_status === 'pending'"
                class="flex items-center gap-2 text-xs text-blue-700 bg-blue-50 rounded-lg p-2.5"
              >
                <Loader2 class="w-4 h-4 animate-spin shrink-0" aria-hidden="true" />
                <span>OCR extraction is still processing. You can wait or inspect the proof manually.</span>
              </div>

              <div
                v-if="isLowConfidence"
                data-testid="low-confidence-warning"
                class="flex items-start gap-2 rounded-lg bg-amber-50 border border-amber-200 p-2.5 text-xs text-amber-900"
              >
                <AlertTriangle class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" aria-hidden="true" />
                <span>Low OCR confidence (&lt; 80%). Manual verification required.</span>
              </div>

              <div v-if="comparisons.length" class="divide-y divide-slate-100 text-xs">
                <div
                  v-for="row in comparisons"
                  :key="row.field"
                  class="py-2 flex items-start justify-between gap-3"
                >
                  <div>
                    <p class="font-semibold text-slate-700">{{ row.label }}</p>
                    <p class="text-slate-500 tabular-nums">
                      Entered: {{ row.expected || "—" }}
                    </p>
                    <p class="text-slate-700 tabular-nums">
                      OCR: {{ row.extracted || "Not detected" }}
                    </p>
                  </div>
                  <span
                    class="inline-flex items-center gap-1 text-[11px] font-semibold shrink-0"
                    :class="row.matched ? 'text-emerald-700' : 'text-amber-700'"
                  >
                    <CheckCircle2 v-if="row.matched" class="w-3.5 h-3.5" aria-hidden="true" />
                    <AlertTriangle v-else class="w-3.5 h-3.5" aria-hidden="true" />
                    <span>{{ row.note }}</span>
                  </span>
                </div>
              </div>

              <ul v-if="ocrFlags.length" class="list-disc pl-4 space-y-0.5 text-xs text-amber-800">
                <li v-for="(flag, idx) in ocrFlags" :key="idx">{{ flag }}</li>
              </ul>
            </div>
          </div>
        </div>

        <!-- Finance Decision Area -->
        <div
          v-if="isPendingVerification"
          class="border-t border-slate-200 pt-4 space-y-3"
        >
          <div v-if="!activeDecision" class="flex flex-wrap items-center justify-end gap-2.5">
            <BaseButton
              data-testid="open-reject-settlement-btn"
              variant="danger"
              class="min-h-[44px]"
              @click="activeDecision = 'reject'"
            >
              Reject Proof
            </BaseButton>
            <BaseButton
              data-testid="open-verify-settlement-btn"
              variant="primary"
              class="min-h-[44px]"
              @click="activeDecision = 'verify'"
            >
              <ShieldCheck class="w-4 h-4" aria-hidden="true" />
              <span>Verify &amp; Record Payment</span>
            </BaseButton>
          </div>

          <!-- Verify Confirmation with Password -->
          <div
            v-else-if="activeDecision === 'verify'"
            data-testid="verify-password-panel"
            class="rounded-xl border border-emerald-200 bg-emerald-50/50 p-4 space-y-3"
          >
            <p class="text-xs font-semibold text-emerald-900">
              Confirm recording {{ formatPhpAmount(settlement?.amount_paid ?? 0) }} into the immutable overdue settlement ledger. Enter your password to authorize.
            </p>
            <div>
              <label for="verify-settlement-password" class="block text-xs font-semibold text-slate-700 mb-1">
                Finance Password <span class="text-danger">*</span>
              </label>
              <div class="relative">
                <input
                  id="verify-settlement-password"
                  data-testid="verify-settlement-password-input"
                  v-model="verifyPassword"
                  :type="showPassword ? 'text' : 'password'"
                  class="input w-full pr-10 min-h-[44px]"
                  placeholder="Enter your password"
                  autocomplete="current-password"
                  @keyup.enter="handleConfirmVerify"
                />
                <button
                  type="button"
                  class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600"
                  :aria-label="showPassword ? 'Hide password' : 'Show password'"
                  @click="showPassword = !showPassword"
                >
                  <Eye v-if="!showPassword" class="w-4 h-4" />
                  <EyeOff v-else class="w-4 h-4" />
                </button>
              </div>
            </div>
            <p v-if="actionError" role="alert" class="text-xs text-red-600">{{ actionError }}</p>
            <div class="flex items-center justify-end gap-2">
              <BaseButton variant="secondary" :disabled="isSubmitting" @click="activeDecision = ''">
                Cancel
              </BaseButton>
              <BaseButton
                data-testid="confirm-verify-settlement-btn"
                variant="primary"
                class="min-h-[44px]"
                :loading="isSubmitting"
                :disabled="!verifyPassword.trim() || isSubmitting"
                @click="handleConfirmVerify"
              >
                {{ isSubmitting ? "Recording..." : "Confirm & Record Payment" }}
              </BaseButton>
            </div>
          </div>

          <!-- Reject Panel with Reason -->
          <div
            v-else-if="activeDecision === 'reject'"
            data-testid="reject-reason-panel"
            class="rounded-xl border border-red-200 bg-red-50/50 p-4 space-y-3"
          >
            <div>
              <label for="reject-settlement-reason" class="block text-xs font-semibold text-slate-700 mb-1">
                Rejection Reason (min 10 characters) <span class="text-danger">*</span>
              </label>
              <textarea
                id="reject-settlement-reason"
                data-testid="reject-settlement-reason-input"
                v-model="rejectReason"
                rows="3"
                class="input w-full"
                placeholder="Explain why the payment proof is rejected so the employee can re-upload."
                :aria-invalid="Boolean(rejectError)"
                aria-describedby="reject-settlement-reason-error"
                @blur="rejectTouched = true"
              />
              <p id="reject-settlement-reason-error" role="alert" class="text-xs text-red-600 min-h-4 mt-1">
                {{ rejectError }}
              </p>
            </div>
            <p v-if="actionError" role="alert" class="text-xs text-red-600">{{ actionError }}</p>
            <div class="flex items-center justify-end gap-2">
              <BaseButton variant="secondary" :disabled="isSubmitting" @click="activeDecision = ''">
                Cancel
              </BaseButton>
              <BaseButton
                data-testid="confirm-reject-settlement-btn"
                variant="danger"
                class="min-h-[44px]"
                :loading="isSubmitting"
                :disabled="rejectReason.trim().length < 10 || isSubmitting"
                @click="handleConfirmReject"
              >
                {{ isSubmitting ? "Rejecting..." : "Confirm Rejection" }}
              </BaseButton>
            </div>
          </div>
        </div>

        <div
          v-else-if="settlement?.rejection_reason"
          class="rounded-xl border border-red-200 bg-red-50/70 p-3.5 text-xs text-red-900"
        >
          <p class="font-semibold">Rejection Reason</p>
          <p class="mt-0.5">{{ settlement.rejection_reason }}</p>
        </div>
      </div>
    </div>
  </BaseModal>
</template>
