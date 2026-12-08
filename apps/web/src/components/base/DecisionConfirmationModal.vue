<script setup>
import { ref, computed, watch } from "vue";
import BaseModal from "@/components/base/BaseModal.vue";
import BaseButton from "@/components/base/BaseButton.vue";
import {
  CheckCircle,
  Eye,
  EyeOff,
} from "lucide-vue-next";
import { useAuthStore } from "@/stores/auth";

const props = defineProps({
  isOpen: {
    type: Boolean,
    default: false,
  },
  mode: {
    type: String, // 'approve' | 'revise' | 'reject' | 'disburse' | 'grant' | 'revert'
    required: true,
  },
  isSubmitting: {
    type: Boolean,
    default: false,
  },
  password: {
    type: String,
    default: "",
  },
  comment: {
    type: String,
    default: "",
  },
  title: {
    type: String,
    default: "",
  },
  description: {
    type: String,
    default: "",
  },
  stepOneDescription: {
    type: String,
    default: "",
  },
  minCommentLength: {
    type: Number,
    default: 10,
  },
  maxCommentLength: {
    type: Number,
    default: 255,
  },
  fastTrackEligible: {
    type: Boolean,
    default: false,
  },
  requiresSecondaryAudit: {
    type: Boolean,
    default: false,
  },
  unverifiedVendors: {
    type: Array,
    default: () => [],
  },
  secondaryAuditConfirmed: {
    type: Boolean,
    default: false,
  },
  secondaryAuditNote: {
    type: String,
    default: "",
  },
  requirePassword: {
    type: Boolean,
    default: true,
  },
  zIndexClass: {
    type: String,
    default: "z-50",
  },
  confirmLabel: {
    type: String,
    default: "",
  },
  commentPlaceholder: {
    type: String,
    default: "",
  },
});

const emit = defineEmits([
  "update:password",
  "update:comment",
  "update:secondaryAuditConfirmed",
  "update:secondaryAuditNote",
  "close",
  "confirm",
]);

const auth = useAuthStore();
const isConfirmStep = ref(false);
const showConfirmPassword = ref(false);
const commentTouched = ref(false);
// Freeze mode while closing so parent prop resets don't flash another mode's icon/text during the exit transition
const effectiveMode = ref(props.mode);

const localComment = computed({
  get: () => props.comment,
  set: (val) => emit("update:comment", val),
});

const localPassword = computed({
  get: () => props.password,
  set: (val) => emit("update:password", val),
});

watch(
  () => [props.isOpen, props.mode],
  ([open, newMode]) => {
    if (open) {
      effectiveMode.value = newMode;
    }
  },
  { immediate: true },
);

watch(
  () => props.isOpen,
  (open) => {
    if (open) {
      isConfirmStep.value = false;
      showConfirmPassword.value = false;
      commentTouched.value = false;
    }
  },
);

const isCommentMode = computed(() =>
  ["reject", "revise", "revert"].includes(effectiveMode.value),
);

const isTwoStep = computed(() => isCommentMode.value && props.requirePassword);

const stepOneLabel = computed(() => {
  if (effectiveMode.value === "revert") return "Revert reason";
  if (effectiveMode.value === "revise") return "Revision instructions";
  return "Rejection reason";
});

const stepOneMessage = computed(() => {
  const defaultMessage =
    effectiveMode.value === "revert"
      ? "Provide a reason for reverting this request to Pending."
      : effectiveMode.value === "revise"
        ? "Provide revision instructions for the applicant."
        : "Provide a reason for rejecting this request.";
  if (isTwoStep.value) {
    return props.stepOneDescription || defaultMessage;
  }
  return props.description || defaultMessage;
});

const trimmedCommentLength = computed(
  () => (localComment.value || "").trim().length,
);

const commentValidationError = computed(() => {
  if (!commentTouched.value) return "";
  if (trimmedCommentLength.value < props.minCommentLength) {
    return `Please enter at least ${props.minCommentLength} characters.`;
  }
  if ((localComment.value || "").length > props.maxCommentLength) {
    return `Must be ${props.maxCommentLength} characters or fewer.`;
  }
  return "";
});

const isRejectNextDisabled = computed(() => {
  const len = trimmedCommentLength.value;
  return (
    len < props.minCommentLength ||
    (localComment.value || "").length > props.maxCommentLength ||
    props.isSubmitting
  );
});

const isProceedDisabled = computed(() => {
  const missingSecondaryAudit =
    effectiveMode.value === "approve" &&
    props.requiresSecondaryAudit &&
    !props.secondaryAuditConfirmed;
  const missingPassword =
    props.requirePassword && !localPassword.value?.trim();
  const invalidComment =
    !props.requirePassword && isCommentMode.value && isRejectNextDisabled.value;
  return (
    missingPassword ||
    invalidComment ||
    missingSecondaryAudit ||
    props.isSubmitting
  );
});

const config = computed(() => {
  if (effectiveMode.value === "approve") {
    return {
      headerBgClass: "bg-emerald-50/80",
      headerTitleClass: "text-emerald-700",
      title: props.title || "Approve Request",
      promptTitle: "Confirm Approval",
      promptMessage:
        props.description ||
        (props.requirePassword
          ? "Enter your password to approve this request."
          : "Confirm approval of this item."),
      confirmLabel: props.confirmLabel || "Approve",
      proceedBtnClass: "btn-primary",
    };
  }
  if (effectiveMode.value === "disburse") {
    return {
      headerBgClass: "bg-slate-50/80",
      headerTitleClass: "text-slate-700",
      title: props.title || "Disburse Request",
      promptTitle: "Confirm Disbursement",
      promptMessage:
        props.description || "Enter your password to disburse this request.",
      confirmLabel: props.confirmLabel || "Disburse",
      proceedBtnClass: "btn-primary",
    };
  }
  if (effectiveMode.value === "grant") {
    return {
      headerBgClass: "bg-emerald-50/80",
      headerTitleClass: "text-emerald-700",
      title: props.title || "Grant Reimbursement",
      promptTitle: "Confirm Grant",
      promptMessage:
        props.description ||
        "Enter your password to mark this claim as granted.",
      confirmLabel: props.confirmLabel || "Grant",
      proceedBtnClass: "btn-primary",
    };
  }
  if (effectiveMode.value === "revert") {
    return {
      headerBgClass: "bg-amber-50/80",
      headerTitleClass: "text-amber-700",
      title: props.title || "Revert Request to Pending",
      promptTitle: "Confirm Revert to Pending",
      promptMessage:
        props.description ||
        "Enter your password to revert this request to Pending.",
      confirmLabel: props.confirmLabel || "Revert",
      proceedBtnClass: "btn-primary",
    };
  }
  if (effectiveMode.value === "revise") {
    return {
      headerBgClass: "bg-yellow-50/80",
      headerTitleClass: "text-yellow-700",
      title: props.title || "Request Revision",
      promptTitle: "Confirm Revision Request",
      promptMessage:
        props.description ||
        "Enter your password to request revision. Auto-rejects after 3 revisions.",
      confirmLabel: props.confirmLabel || "Request Revision",
      proceedBtnClass: "btn-primary",
    };
  }
  return {
    headerBgClass: "bg-red-50/80",
    headerTitleClass: "text-red-700",
    title: props.title || "Reject Request",
    promptTitle: "Confirm Rejection",
    promptMessage:
      props.description ||
      (props.requirePassword
        ? "Enter your password to reject this request. Counts toward the 3-strike limit."
        : "Provide a reason for rejecting this item."),
    confirmLabel: props.confirmLabel || "Reject",
    proceedBtnClass: "btn-danger",
  };
});

function handleClose() {
  emit("close");
}

function handleRejectNext() {
  commentTouched.value = true;
  if (isRejectNextDisabled.value) {
    return;
  }
  if (!props.requirePassword) {
    emit("confirm");
    return;
  }
  isConfirmStep.value = true;
}

function handleFinalConfirm() {
  if (props.isSubmitting || isProceedDisabled.value) {
    return;
  }
  emit("confirm");
}
</script>

<template>
  <BaseModal
    :isOpen="isOpen"
    :z-index-class="zIndexClass"
    :title="isConfirmStep && isCommentMode ? config.promptTitle : config.title"
    :description="isCommentMode && !isConfirmStep ? stepOneMessage : config.promptMessage"
    @close="handleClose"
    contentClass="!p-0 gap-0 overflow-hidden"
  >
    <!-- Header -->
    <div
      class="border-b border-slate-200 px-6 py-4 flex items-center justify-between gap-3"
      :class="config.headerBgClass"
    >
      <h3
        class="font-heading text-lg font-bold tracking-tight"
        :class="config.headerTitleClass"
      >
        {{
          isConfirmStep && isCommentMode
            ? config.promptTitle
            : config.title
        }}
      </h3>
      <span
        v-if="isTwoStep"
        data-testid="decision-step-counter"
        class="text-xs font-medium tabular-nums shrink-0 opacity-80"
        :class="config.headerTitleClass"
      >
        Step {{ isConfirmStep ? 2 : 1 }} of 2
      </span>
    </div>

    <!-- Content Area -->
    <div class="px-6 pt-4 pb-5 flex flex-col gap-3.5">
      <!-- REJECT/REVISE/REVERT: Step 1 (or single-step when password not required) -->
      <template
        v-if="
          isCommentMode && !isConfirmStep
        "
      >
        <p class="text-sm text-slate-600 leading-relaxed">
          {{ stepOneMessage }}
        </p>

        <div class="space-y-1.5">
          <label
            for="decision-reason-textarea"
            class="block text-xs font-medium text-slate-700"
          >
            {{ stepOneLabel }}
          </label>
          <textarea
            id="decision-reason-textarea"
            v-model="localComment"
            rows="3"
            :maxlength="maxCommentLength"
            :aria-invalid="Boolean(commentValidationError)"
            aria-describedby="decision-reason-feedback"
            class="input !font-sans resize-none"
            :class="commentValidationError ? 'border-danger focus:ring-danger/20' : ''"
            :placeholder="
              commentPlaceholder ||
              (effectiveMode === 'revert'
                ? 'Explain why this request is being reverted (min. 10 characters)...'
                : effectiveMode === 'revise'
                  ? 'Explain what needs to be revised...'
                  : 'Explain the reason for rejecting...')
            "
            @blur="commentTouched = true"
          />
          <div
            id="decision-reason-feedback"
            class="min-h-[1rem] text-[11px] font-medium flex items-center justify-between gap-2 tabular-nums"
          >
            <span
              class="text-danger"
              role="alert"
            >
              {{ commentValidationError }}
            </span>
            <span
              class="ml-auto"
              :class="
                commentTouched &&
                (trimmedCommentLength < minCommentLength ||
                  (localComment || '').length > maxCommentLength)
                  ? 'text-danger'
                  : 'text-slate-400'
              "
            >
              {{ (localComment || "").length }}/{{ maxCommentLength }}
            </span>
          </div>
        </div>

        <div
          class="flex items-center justify-end gap-2 mt-1 pt-3 border-t border-slate-100"
        >
          <BaseButton
            variant="secondary"
            class="min-h-9 px-4"
            :disabled="isSubmitting"
            @click="handleClose"
          >
            Cancel
          </BaseButton>
          <BaseButton
            :variant="effectiveMode === 'reject' ? 'destructive' : 'primary'"
            class="min-h-9 px-4"
            :loading="!requirePassword && isSubmitting"
            :disabled="isRejectNextDisabled"
            @click="handleRejectNext"
          >
            {{
              requirePassword
                ? "Continue"
                : isSubmitting
                  ? "Processing..."
                  : config.confirmLabel
            }}
          </BaseButton>
        </div>
      </template>

      <!-- Confirmation + Password Input -->
      <template v-else>
        <p class="text-sm text-slate-600 leading-relaxed">
          {{ config.promptMessage }}
        </p>

        <div
          v-if="effectiveMode === 'approve' && requiresSecondaryAudit"
          class="rounded-xl border border-amber-200 bg-amber-50/70 p-3.5 space-y-2.5"
        >
          <div class="space-y-1.5">
            <p class="text-xs font-semibold text-amber-900">
              Secondary Accounting Audit Required
            </p>
            <ul
              v-if="unverifiedVendors.length"
              class="list-disc pl-4 text-xs font-medium text-amber-900 space-y-0.5"
            >
              <li v-for="vendor in unverifiedVendors" :key="vendor">
                {{ vendor }}
              </li>
            </ul>
          </div>

          <label
            class="flex items-start gap-2 cursor-pointer text-xs font-medium text-slate-800"
          >
            <input
              type="checkbox"
              class="mt-0.5 h-4 w-4 rounded border-amber-400 text-primary focus:ring-primary"
              :checked="secondaryAuditConfirmed"
              @change="
                emit('update:secondaryAuditConfirmed', $event.target.checked)
              "
            />
            <span>Secondary accounting audit completed</span>
          </label>

          <div class="space-y-1">
            <label class="block text-xs font-medium text-slate-700"
              >Audit note (optional)</label
            >
            <textarea
              :value="secondaryAuditNote"
              rows="2"
              maxlength="500"
              class="input !font-sans text-xs resize-none"
              placeholder="Verification details or audit reference..."
              @input="emit('update:secondaryAuditNote', $event.target.value)"
            />
          </div>
        </div>

        <div
          v-if="
            ['reject', 'revert'].includes(effectiveMode) && localComment
          "
          class="rounded-lg bg-slate-50 px-3 py-2.5 space-y-1"
        >
          <p class="text-xs font-medium text-slate-500">
            {{ stepOneLabel }}
          </p>
          <p class="text-xs text-slate-700 break-words">
            "{{ localComment }}"
          </p>
        </div>

        <template v-if="requirePassword">
          <input
            type="text"
            :value="auth.user?.email"
            autocomplete="username"
            tabindex="-1"
            aria-hidden="true"
            class="sr-only"
          />
          <div class="space-y-1.5">
            <label class="block text-xs font-medium text-slate-700"
              >Password</label
            >
            <div class="relative">
              <input
                :type="showConfirmPassword ? 'text' : 'password'"
                class="input w-full pr-10"
                v-model="localPassword"
                placeholder="Enter your password"
                autocomplete="current-password"
                @keyup.enter="handleFinalConfirm"
              />
              <button
                type="button"
                @click="showConfirmPassword = !showConfirmPassword"
                class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 transition-colors"
                :aria-label="showConfirmPassword ? 'Hide password' : 'Show password'"
                tabindex="-1"
              >
                <Eye v-if="!showConfirmPassword" class="w-4 h-4" />
                <EyeOff v-else class="w-4 h-4" />
              </button>
            </div>
          </div>
        </template>

        <div
          v-if="effectiveMode === 'approve' && fastTrackEligible"
          data-testid="fast-track-indicator"
          class="inline-flex items-center gap-1.5 text-xs font-medium text-emerald-700"
          title="All receipts on this claim are from Accredited SBSI Vendors with clean OCR and duplicate checks."
        >
          <CheckCircle
            class="w-4 h-4 text-emerald-600 shrink-0"
            aria-hidden="true"
          />
          <span>Fast-Track Eligible</span>
        </div>

        <div
          class="flex items-center justify-end gap-2 mt-1 pt-3 border-t border-slate-100"
        >
          <BaseButton
            variant="secondary"
            class="min-h-9 px-4"
            :disabled="isSubmitting"
            @click="isConfirmStep ? (isConfirmStep = false) : handleClose()"
          >
            {{ isConfirmStep ? "Back" : "Cancel" }}
          </BaseButton>
          <BaseButton
            :variant="effectiveMode === 'reject' ? 'destructive' : 'primary'"
            :class="effectiveMode === 'reject' ? '' : config.proceedBtnClass"
            class="min-h-9 px-5"
            :loading="isSubmitting"
            :disabled="isProceedDisabled"
            @click="handleFinalConfirm"
          >
            {{ isSubmitting ? "Processing..." : config.confirmLabel }}
          </BaseButton>
        </div>
      </template>
    </div>
  </BaseModal>
</template>
