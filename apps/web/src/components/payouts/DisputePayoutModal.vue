<script setup>
import { ref, computed, watch, onBeforeUnmount } from "vue";
import { getActivePinia } from "pinia";
import { useReimbursementStore } from "@/stores/reimbursement";
import { useCashAdvanceStore } from "@/stores/cashAdvance";
import { useToast } from "@/composables/useToast";
import BaseModal from "@/components/base/BaseModal.vue";
import BaseButton from "@/components/base/BaseButton.vue";
import { validatePayoutProofFile } from "@/utils/fileUtils";
import { formatAmount } from "@/utils/formatters";
import { AlertTriangle, FileText, X } from "lucide-vue-next";

const reimbursementStore = getActivePinia() ? useReimbursementStore() : null;
const cashAdvanceStore = getActivePinia() ? useCashAdvanceStore() : null;
const { addToast } = useToast();

const REASON_OPTIONS = [
  { value: "not_credited", label: "Not Credited" },
  { value: "wrong_account", label: "Wrong Account" },
  { value: "wrong_amount", label: "Wrong Amount" },
];

const props = defineProps({
  isOpen: {
    type: Boolean,
    default: false,
  },
  record: {
    type: Object,
    default: null,
  },
  isCashAdvance: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits(["close", "submitted"]);

const selectedFile = ref(null);
const proofPreviewUrl = ref("");
const fileError = ref("");
const reasonCategory = ref("");
const reasonCategoryTouched = ref(false);
const actualAmountReceived = ref("");
const actualAmountTouched = ref(false);
const reason = ref("");
const submitError = ref("");
const isSubmitting = ref(false);

function revokePreviewUrl() {
  if (proofPreviewUrl.value && typeof URL !== "undefined" && typeof URL.revokeObjectURL === "function") {
    URL.revokeObjectURL(proofPreviewUrl.value);
  }
  proofPreviewUrl.value = "";
}

function resetForm() {
  revokePreviewUrl();
  selectedFile.value = null;
  fileError.value = "";
  reasonCategory.value = "";
  reasonCategoryTouched.value = false;
  actualAmountReceived.value = "";
  actualAmountTouched.value = false;
  reason.value = "";
  submitError.value = "";
}

watch(
  () => props.isOpen,
  (open) => {
    if (open) {
      resetForm();
    } else {
      revokePreviewUrl();
    }
  },
);

onBeforeUnmount(() => {
  revokePreviewUrl();
});

const currencyCode = computed(() => props.record?.currency || "PHP");

const expectedNetPayout = computed(() => {
  const raw = props.record?.payout?.amount ?? props.record?.amount ?? 0;
  const parsed = Number(raw);
  return Number.isFinite(parsed) ? Math.max(0, parsed) : 0;
});

const isWrongAccount = computed(() => reasonCategory.value === "wrong_account");
const isWrongAmount = computed(() => reasonCategory.value === "wrong_amount");

const disbursedDestination = computed(() => {
  const r = props.record || {};
  const p = r.payout || {};
  return {
    method: r.payoutMethod || p.payout_method || "Not specified",
    provider: r.payout_provider || p.payout_provider || null,
    accountName: r.payout_account_name || p.payout_account_name || null,
    last4: r.payout_account_last4 || p.payout_account_last4 || null,
  };
});

const reasonCategoryError = computed(() => {
  if (!reasonCategoryTouched.value) return "";
  if (!reasonCategory.value) return "Please select a reason.";
  return "";
});

const parsedActualAmount = computed(() => {
  const raw = String(actualAmountReceived.value ?? "").trim();
  if (raw === "") return null;
  const num = Number(raw);
  return Number.isFinite(num) ? num : NaN;
});

const actualAmountValidationMessage = computed(() => {
  if (!isWrongAmount.value) return "";
  if (parsedActualAmount.value === null) {
    return "Enter the actual amount you received.";
  }
  if (Number.isNaN(parsedActualAmount.value) || parsedActualAmount.value < 0) {
    return "Actual amount received must be PHP 0.00 or higher.";
  }
  if (parsedActualAmount.value >= expectedNetPayout.value) {
    return `Actual amount received must be less than ${formatAmount(expectedNetPayout.value, currencyCode.value)}.`;
  }
  return "";
});

const actualAmountError = computed(() => {
  if (!actualAmountTouched.value) return "";
  return actualAmountValidationMessage.value;
});

const reportedShortfall = computed(() => {
  if (
    !isWrongAmount.value ||
    parsedActualAmount.value === null ||
    Number.isNaN(parsedActualAmount.value) ||
    parsedActualAmount.value < 0 ||
    parsedActualAmount.value >= expectedNetPayout.value
  ) {
    return null;
  }
  return Math.max(0, Number((expectedNetPayout.value - parsedActualAmount.value).toFixed(2)));
});

const isImageSelected = computed(() => {
  if (!selectedFile.value) return false;
  const type = String(selectedFile.value.type || "").toLowerCase();
  const name = String(selectedFile.value.name || "").toLowerCase();
  return type.startsWith("image/") || /\.(jpe?g|png)$/i.test(name);
});

const selectedFileSizeLabel = computed(() => {
  const bytes = Number(selectedFile.value?.size || 0);
  if (!bytes) return "";
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
});

const canSubmit = computed(() => {
  if (isSubmitting.value) return false;
  if (!reasonCategory.value) return false;
  if (!selectedFile.value || Boolean(fileError.value)) return false;
  if (isWrongAmount.value && actualAmountValidationMessage.value !== "") return false;
  return true;
});

function handleFileChange(event) {
  const file = event?.target?.files?.[0] || null;
  revokePreviewUrl();
  selectedFile.value = file;
  submitError.value = "";
  fileError.value = file ? validatePayoutProofFile(file) || "" : "";

  if (
    file &&
    !fileError.value &&
    isImageSelected.value &&
    typeof URL !== "undefined" &&
    typeof URL.createObjectURL === "function"
  ) {
    proofPreviewUrl.value = URL.createObjectURL(file);
  }
}

function clearSelectedFile() {
  revokePreviewUrl();
  selectedFile.value = null;
  fileError.value = "";
}

async function handleSubmit() {
  reasonCategoryTouched.value = true;
  if (isWrongAmount.value) {
    actualAmountTouched.value = true;
  }
  if (!canSubmit.value || !props.record) return;
  const recordId = props.record.rawId ?? props.record.id;
  if (!recordId) return;
  if (props.isCashAdvance && !cashAdvanceStore?.openCashAdvanceDispute) return;
  if (!props.isCashAdvance && !reimbursementStore?.openPayoutDispute) return;

  isSubmitting.value = true;
  submitError.value = "";
  try {
    const disputePayload = {
      file: selectedFile.value,
      reasonCategory: reasonCategory.value,
      actualAmountReceived: isWrongAmount.value
        ? String(actualAmountReceived.value).trim()
        : null,
      reason: reason.value.trim(),
    };
    const dispute =
      props.isCashAdvance && cashAdvanceStore?.openCashAdvanceDispute
        ? await cashAdvanceStore.openCashAdvanceDispute(recordId, disputePayload)
        : await reimbursementStore.openPayoutDispute(recordId, disputePayload);
    emit("submitted", dispute);
    emit("close");
  } catch (e) {
    const message = e?.message || "Failed to submit payout dispute.";
    submitError.value = message;
    addToast({
      title: "Dispute Submission Failed",
      message,
      type: "error",
      duration: 6000,
    });
  } finally {
    isSubmitting.value = false;
  }
}
</script>

<template>
  <BaseModal
    :is-open="isOpen"
    max-width-class="max-w-lg"
    z-index-class="z-[60]"
    title="Report Funds Not Received"
    description="Submit proof of transaction and select why the payout funds were not received."
    @close="emit('close')"
  >
    <div class="flex flex-col max-h-[90vh] overflow-hidden">
      <div class="px-6 py-4 border-b border-slate-200 bg-slate-50/80 flex items-center justify-between gap-4">
        <div class="flex items-center gap-2.5 min-w-0">
          <AlertTriangle class="w-5 h-5 text-amber-600 shrink-0" />
          <div class="min-w-0">
            <h3 class="font-heading text-lg font-bold text-slate-800 truncate">
              Report Funds Not Received
            </h3>
            <p v-if="record" class="text-xs text-slate-600 tabular-nums">
              Ref #{{ record.rawId ?? record.id }} &bull; {{ formatAmount(expectedNetPayout, currencyCode) }}
            </p>
          </div>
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

      <div class="px-6 py-5 space-y-4 overflow-y-auto">
        <p class="text-xs text-slate-600 leading-relaxed">
          Select the issue and attach an image or PDF proof from your bank or e-wallet transaction history. Your 3-business-day confirmation timer will pause while Finance reviews your dispute.
        </p>

        <!-- 1. Reason Dropdown (Required) -->
        <div class="space-y-1.5">
          <label for="dispute-reason-category-select" class="block text-xs font-medium text-slate-700">
            Reason <span class="text-danger">*</span>
          </label>
          <select
            id="dispute-reason-category-select"
            data-testid="dispute-reason-category-select"
            v-model="reasonCategory"
            class="input w-full bg-white"
            :aria-invalid="Boolean(reasonCategoryError)"
            aria-describedby="dispute-reason-category-error"
            @blur="reasonCategoryTouched = true"
          >
            <option value="">Select a reason...</option>
            <option
              v-for="opt in REASON_OPTIONS"
              :key="opt.value"
              :value="opt.value"
            >
              {{ opt.label }}
            </option>
          </select>
          <p
            id="dispute-reason-category-error"
            class="text-xs text-red-600 min-h-4"
            role="alert"
          >
            {{ reasonCategoryError }}
          </p>
        </div>

        <!-- Conditional Context: Wrong Account -->
        <div
          v-if="isWrongAccount"
          data-testid="dispute-wrong-account-summary"
          class="rounded-xl border border-slate-200 bg-slate-50/80 p-3.5 space-y-1.5 text-xs"
        >
          <p class="font-semibold text-slate-700">Recorded Disbursement Destination</p>
          <div class="grid grid-cols-2 gap-2 text-slate-600">
            <div>
              <span class="text-slate-400 block">Method</span>
              <span class="font-medium text-slate-800">
                {{ disbursedDestination.method }}{{ disbursedDestination.provider ? ` (${disbursedDestination.provider})` : "" }}
              </span>
            </div>
            <div>
              <span class="text-slate-400 block">Account</span>
              <span class="font-medium text-slate-800 tabular-nums">
                {{ disbursedDestination.last4 ? `****${disbursedDestination.last4}` : "Not specified" }}
              </span>
            </div>
            <div v-if="disbursedDestination.accountName" class="col-span-2">
              <span class="text-slate-400 block">Account Name</span>
              <span class="font-medium text-slate-800">{{ disbursedDestination.accountName }}</span>
            </div>
          </div>
        </div>

        <!-- Conditional Input: Wrong Amount -->
        <div v-if="isWrongAmount" class="space-y-2">
          <div class="space-y-1.5">
            <label for="dispute-actual-amount-input" class="block text-xs font-medium text-slate-700">
              Actual Amount Received ({{ currencyCode }}) <span class="text-danger">*</span>
            </label>
            <input
              id="dispute-actual-amount-input"
              data-testid="dispute-actual-amount-input"
              v-model="actualAmountReceived"
              type="number"
              step="0.01"
              min="0"
              class="input w-full tabular-nums"
              :aria-invalid="Boolean(actualAmountError)"
              aria-describedby="dispute-actual-amount-error"
              placeholder="0.00"
              @blur="actualAmountTouched = true"
            />
            <p
              id="dispute-actual-amount-error"
              data-testid="dispute-actual-amount-error"
              class="text-xs text-red-600 min-h-4"
              role="alert"
            >
              {{ actualAmountError }}
            </p>
          </div>

          <div
            v-if="reportedShortfall !== null"
            data-testid="dispute-shortfall-readout"
            class="rounded-xl border border-amber-200 bg-amber-50/70 px-3.5 py-2.5 flex items-center justify-between text-xs"
          >
            <span class="font-medium text-amber-900">Reported Shortfall</span>
            <span class="font-semibold text-amber-900 tabular-nums">
              {{ formatAmount(reportedShortfall, currencyCode) }}
            </span>
          </div>
        </div>

        <!-- 2. Proof of Transaction Upload (Required) -->
        <div class="space-y-1.5">
          <label for="dispute-proof-file" class="block text-xs font-medium text-slate-700">
            Proof of Transaction (Image or PDF, max 2MB) <span class="text-danger">*</span>
          </label>
          <input
            id="dispute-proof-file"
            data-testid="dispute-proof-file-input"
            type="file"
            accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
            class="block w-full text-xs text-slate-600 file:mr-3 file:py-2 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-slate-100 file:text-slate-700 hover:file:bg-slate-200 transition-colors"
            aria-describedby="dispute-proof-file-error"
            @change="handleFileChange"
          />

          <div
            v-if="selectedFile && !fileError"
            data-testid="dispute-proof-preview"
            class="rounded-xl border border-slate-200 bg-slate-50/70 p-2.5 flex items-center justify-between gap-3"
          >
            <div class="flex items-center gap-2.5 min-w-0">
              <img
                v-if="isImageSelected && proofPreviewUrl"
                :src="proofPreviewUrl"
                alt="Selected proof preview"
                class="w-12 h-12 rounded-lg object-cover border border-slate-200 bg-white shrink-0"
              />
              <div
                v-else
                class="w-10 h-10 rounded-lg bg-white border border-slate-200 flex items-center justify-center shrink-0"
              >
                <FileText class="w-4 h-4 text-slate-500" />
              </div>
              <div class="min-w-0">
                <p class="text-xs font-medium text-slate-800 truncate">
                  {{ selectedFile.name }}
                </p>
                <p v-if="selectedFileSizeLabel" class="text-[11px] text-slate-500 tabular-nums">
                  {{ selectedFileSizeLabel }}
                </p>
              </div>
            </div>
            <button
              type="button"
              class="min-h-11 min-w-11 flex items-center justify-center rounded-lg text-slate-400 hover:text-slate-600 hover:bg-slate-200/60 transition-colors shrink-0"
              aria-label="Remove selected file"
              @click="clearSelectedFile"
            >
              <X class="w-4 h-4" />
            </button>
          </div>

          <p
            id="dispute-proof-file-error"
            class="text-xs text-red-600 min-h-4"
            role="alert"
          >
            {{ fileError }}
          </p>
        </div>

        <!-- 3. Additional Details (Optional) -->
        <div class="space-y-1.5">
          <label for="dispute-reason-input" class="block text-xs font-medium text-slate-700">
            Additional Details (Optional)
          </label>
          <textarea
            id="dispute-reason-input"
            data-testid="dispute-reason-input"
            v-model="reason"
            rows="3"
            maxlength="2000"
            class="input w-full"
            placeholder="Add any extra context from your bank or e-wallet statement."
          />
        </div>

        <p v-if="submitError" class="text-xs text-red-600" role="alert">
          {{ submitError }}
        </p>
      </div>

      <div class="px-6 py-4 bg-slate-50 border-t border-slate-100 flex items-center justify-end gap-2">
        <BaseButton variant="secondary" :disabled="isSubmitting" @click="emit('close')">
          Cancel
        </BaseButton>
        <BaseButton
          data-testid="submit-dispute-btn"
          variant="primary"
          :loading="isSubmitting"
          :disabled="!canSubmit"
          @click="handleSubmit"
        >
          {{ isSubmitting ? "Submitting..." : "Submit Dispute" }}
        </BaseButton>
      </div>
    </div>
  </BaseModal>
</template>
