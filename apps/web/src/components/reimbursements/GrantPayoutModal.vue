<script setup>
import { ref, computed, watch } from "vue";
import { getActivePinia } from "pinia";
import { useAuthStore } from "@/stores/auth";
import BaseButton from "@/components/base/BaseButton.vue";
import BaseSignaturePad from "@/components/base/BaseSignaturePad.vue";
import PenaltyDeductionSummaryCard from "@/components/reimbursements/PenaltyDeductionSummaryCard.vue";
import { formatAmount, formatDate } from "@/utils/formatters";
import { Eye, EyeOff, X } from "lucide-vue-next";

const auth = getActivePinia() ? useAuthStore() : null;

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
      "Has the money been handed to the employee? Enter your password to confirm handover and lock this record for audit.",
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

const emit = defineEmits(["close", "confirm"]);

const isConfirmStep = ref(false);
const showPassword = ref(false);

const grantedBy = ref("");
const payoutMethod = ref("Cash");
const payoutMethodOther = ref("");
const granterSignature = ref("");
const password = ref("");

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
const resolvedConfirmMessage = computed(() => {
  if (isFullPenaltyOffset.value) {
    return "100% of this reimbursement offsets the employee's overdue liquidation penalties (PHP 0.00 cash handover). Enter your password to record the Penalty Offset and lock this record for audit.";
  }
  return props.confirmMessage;
});

watch(
  () => [props.isOpen, isFullPenaltyOffset.value],
  ([open, fullOffset]) => {
    if (open) {
      isConfirmStep.value = false;
      showPassword.value = false;
      grantedBy.value = props.defaultGrantedBy || auth?.user?.name || "Finance / Admin";
      payoutMethod.value = fullOffset ? "Penalty Offset" : "Cash";
      payoutMethodOther.value = "";
      granterSignature.value = auth?.user?.signature || "";
      password.value = "";
    }
  },
  { immediate: true },
);

const isFormValid = computed(() => {
  if (!grantedBy.value?.trim()) return false;
  if (!payoutMethod.value) return false;
  if (payoutMethod.value === "Other" && !payoutMethodOther.value?.trim()) return false;
  if (!granterSignature.value) return false;
  return true;
});

const isProceedDisabled = computed(() => {
  return !password.value?.trim() || props.isSubmitting;
});

function pickValidDate(...candidates) {
  return candidates.find((val) => val && val !== "—" && val !== "--") || null;
}

function handleClose() {
  isConfirmStep.value = false;
  showPassword.value = false;
  emit("close");
}

function handleNext() {
  if (!isFormValid.value) return;
  isConfirmStep.value = true;
}

function handleConfirm() {
  if (isProceedDisabled.value) return;
  emit("confirm", {
    granted_by: grantedBy.value.trim(),
    payout_method: payoutMethod.value,
    payout_method_other: payoutMethod.value === "Other" ? payoutMethodOther.value.trim() : null,
    granter_signature: granterSignature.value,
    password: password.value,
  });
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
        class="relative bg-white w-full rounded-2xl shadow-2xl flex flex-col overflow-hidden max-h-[90vh]"
        :class="isConfirmStep ? 'max-w-md' : 'max-w-xl'"
        @click.stop
      >
        <!-- Modal Header -->
        <div
          class="border-b border-slate-200 bg-emerald-50/80 px-6 py-4"
          :class="!isConfirmStep ? 'flex items-center justify-between gap-4' : ''"
        >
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

    <!-- Modal Body -->
    <div
      class="px-6 pt-4 pb-5 flex flex-col max-h-[80vh] overflow-y-auto"
      :class="isConfirmStep ? 'gap-3.5' : 'gap-4'"
    >
      <!-- Step 1: Payout Details & Signature Form -->
      <template v-if="!isConfirmStep">
        <!-- Auto-filled Read-Only Grid (G2-044, G2-045) -->
        <div class="rounded-xl border border-slate-200 bg-slate-50/60 p-4 grid grid-cols-2 gap-3 text-left">
          <div>
            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Date of Request</p>
            <p class="text-xs font-semibold text-slate-700 mt-0.5">
              {{ formatDate(pickValidDate(record?.date, record?.requested, record?.created_at)) }}
            </p>
          </div>
          <div>
            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Date of Approval</p>
            <p class="text-xs font-semibold text-slate-700 mt-0.5">
              {{ formatDate(pickValidDate(record?.approved_at, record?.approvedAt, record?.payout?.approved_at, record?.updated_at, record?.updatedAt)) }}
            </p>
          </div>
          <div>
            <p class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Date of Granting</p>
            <p class="text-xs font-semibold text-slate-700 mt-0.5">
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

        <!-- Editable Inputs (G2-045) -->
        <div class="flex flex-col gap-3">
          <div class="input-wrapper">
            <label class="input-label mb-1 block">
              Granted by <span class="text-danger">*</span>
            </label>
            <input
              v-model="grantedBy"
              type="text"
              class="input w-full"
              placeholder="Name of staff granting the payout"
            />
          </div>

          <div class="input-wrapper">
            <label class="input-label mb-1 block">
              Payout Method <span class="text-danger">*</span>
            </label>
            <select
              id="payout-method-select"
              v-model="payoutMethod"
              :disabled="isFullPenaltyOffset"
              class="input w-full bg-white cursor-pointer disabled:bg-slate-100 disabled:text-slate-600 disabled:cursor-not-allowed"
            >
              <option v-if="isFullPenaltyOffset" value="Penalty Offset">Penalty Offset</option>
              <option value="Cash">Cash</option>
              <option value="E-wallet">E-wallet</option>
              <option value="Card">Card</option>
              <option value="Visa">Visa</option>
              <option value="Other">Other</option>
            </select>
            <p v-if="isFullPenaltyOffset" class="text-xs text-amber-800 mt-1">
              Automatically set to Penalty Offset because net payout is PHP 0.00.
            </p>
          </div>

          <div v-if="payoutMethod === 'Other'" class="input-wrapper animate-fade-in">
            <label class="input-label mb-1 block">
              Specify Method <span class="text-danger">*</span>
            </label>
            <input
              id="payout-method-other-input"
              v-model="payoutMethodOther"
              type="text"
              class="input w-full"
              placeholder="e.g. Bank Transfer, GCash Corporate"
            />
          </div>
        </div>

        <!-- Granter Signature Pad (G2-046 & G2-109) -->
        <div class="pt-2 border-t border-slate-100 space-y-1.5 flex flex-col items-center">
          <BaseSignaturePad
            v-model="granterSignature"
            label="Granter's Signature *"
            placeholder="Draw granter's signature here"
            required
          />
        </div>

        <!-- Actions -->
        <div class="flex items-center justify-end gap-2 pt-3 border-t border-slate-100">
          <BaseButton variant="secondary" :disabled="isSubmitting" @click="handleClose">
            Cancel
          </BaseButton>
          <BaseButton
            data-testid="submit-payout-btn"
            variant="primary"
            :disabled="!isFormValid || isSubmitting"
            @click="handleNext"
          >
            {{ submitLabel }}
          </BaseButton>
        </div>
      </template>

      <!-- Step 2: Handover Confirmation & Password (G2-046 Task 3) -->
      <template v-else>
        <p class="text-sm text-slate-600 leading-relaxed">
          {{ resolvedConfirmMessage }}
        </p>

        <input
          type="text"
          :value="auth?.user?.email"
          autocomplete="username"
          tabindex="-1"
          aria-hidden="true"
          class="sr-only"
        />

        <div class="space-y-1.5">
          <label class="block text-xs font-medium text-slate-700">
            Password
          </label>
          <div class="relative">
            <input
              :type="showPassword ? 'text' : 'password'"
              v-model="password"
              class="input w-full pr-10"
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

        <div class="flex items-center justify-end gap-2 mt-1 pt-3 border-t border-slate-100">
          <BaseButton
            variant="secondary"
            class="min-h-9 px-4"
            :disabled="isSubmitting"
            @click="isConfirmStep = false"
          >
            Back
          </BaseButton>
          <BaseButton
            data-testid="final-grant-proceed-btn"
            variant="primary"
            class="min-h-9 px-5"
            :loading="isSubmitting"
            :disabled="isProceedDisabled"
            @click="handleConfirm"
          >
            {{ isSubmitting ? "Processing..." : confirmLabel }}
          </BaseButton>
        </div>
      </template>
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
@media (prefers-reduced-motion: reduce) {
  .modal-enter-active,
  .modal-leave-active {
    transition-duration: 0.01ms;
  }
}
</style>

