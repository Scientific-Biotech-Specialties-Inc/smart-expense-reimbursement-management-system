<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { getActivePinia } from "pinia";
import * as vueRouter from "vue-router";
import { usePayoutAccountStore } from "@/stores/payoutAccount";
import BaseButton from "@/components/base/BaseButton.vue";
import {
  PAYOUT_METHOD_OPTIONS,
  METHOD_TO_CHANNEL,
  CHANNEL_TO_METHOD,
} from "@/utils/payoutFormatters";
import { AlertCircle, Landmark, Lock } from "lucide-vue-next";

const props = defineProps({
  payoutMethod: {
    type: String,
    default: "",
  },
  payoutMethodOther: {
    type: String,
    default: "",
  },
  useProfileDefault: {
    type: Boolean,
    default: false,
  },
  payoutAccountId: {
    type: [Number, String, null],
    default: null,
  },
  payoutChannelType: {
    type: [String, null],
    default: null,
  },
  payoutProvider: {
    type: String,
    default: "",
  },
  payoutAccountNumber: {
    type: String,
    default: "",
  },
  existingAccountLast4: {
    type: String,
    default: "",
  },
  hydratedSnapshot: {
    type: Object,
    default: null,
  },
  isEditMode: {
    type: Boolean,
    default: false,
  },
  disabled: {
    type: Boolean,
    default: false,
  },
  showErrors: {
    type: Boolean,
    default: false,
  },
  variant: {
    type: String,
    default: "card", // 'card' | 'embedded'
  },
  idPrefix: {
    type: String,
    default: "request",
  },
  legacyCashWarning: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits([
  "update:payoutMethod",
  "update:payoutMethodOther",
  "update:useProfileDefault",
  "update:payoutAccountId",
  "update:payoutChannelType",
  "update:payoutProvider",
  "update:payoutAccountNumber",
  "validity-change",
]);

const activePinia = getActivePinia();
const payoutAccountStore = activePinia ? usePayoutAccountStore(activePinia) : null;
const router = typeof vueRouter.useRouter === "function" ? vueRouter.useRouter() : null;

const hasTouched = ref(false);
const otherTouched = ref(false);
const accountTouched = ref(false);
const manualSelectionChanged = ref(false);
const loadError = ref("");
let fetchAbortController = null;

const accounts = computed(() => payoutAccountStore?.accounts || []);
const defaultAccount = computed(() => payoutAccountStore?.defaultAccount || null);
const isLoading = computed(() => Boolean(payoutAccountStore?.isLoading));

const defaultAccountSummary = computed(() => {
  const acc = defaultAccount.value;
  if (!acc) return "";
  const methodLabel = CHANNEL_TO_METHOD[acc.channel_type] || "Bank Transfer";
  const masked = acc.masked_account_number || (acc.account_last4 ? `****${acc.account_last4}` : "");
  return [methodLabel, acc.provider_name, masked].filter(Boolean).join(" · ");
});

const primarySelection = computed(() => {
  if (props.useProfileDefault) return "profile_default";
  return props.payoutMethod || "";
});

const activeChannelType = computed(() => {
  if (props.useProfileDefault) {
    return defaultAccount.value?.channel_type || props.payoutChannelType || null;
  }
  return METHOD_TO_CHANNEL[props.payoutMethod] || null;
});

const matchingSavedAccounts = computed(() => {
  const channel = activeChannelType.value;
  if (!channel) return [];
  return accounts.value.filter((acc) => acc.channel_type === channel);
});

const showSavedAccountSubSelect = computed(
  () =>
    !props.useProfileDefault &&
    Boolean(METHOD_TO_CHANNEL[props.payoutMethod]) &&
    (matchingSavedAccounts.value.length > 0 || showHydratedSnapshotOption.value),
);

const selectedAccount = computed(() => {
  if (props.payoutAccountId === null || props.payoutAccountId === undefined || props.payoutAccountId === "") {
    return null;
  }
  return (
    accounts.value.find((acc) => Number(acc.id) === Number(props.payoutAccountId)) ||
    null
  );
});

const showHydratedSnapshotOption = computed(() => {
  if (!props.hydratedSnapshot?.id) return false;
  const channel = METHOD_TO_CHANNEL[props.payoutMethod];
  if (channel && props.hydratedSnapshot.channel_type && props.hydratedSnapshot.channel_type !== channel) {
    return false;
  }
  return !accounts.value.some(
    (acc) => Number(acc.id) === Number(props.hydratedSnapshot.id),
  );
});

const activePreview = computed(() => {
  if (props.useProfileDefault) {
    if (defaultAccount.value) return defaultAccount.value;
    if (props.hydratedSnapshot?.id) return props.hydratedSnapshot;
    return null;
  }
  if (selectedAccount.value) return selectedAccount.value;
  if (
    props.hydratedSnapshot?.id &&
    Number(props.hydratedSnapshot.id) === Number(props.payoutAccountId)
  ) {
    return props.hydratedSnapshot;
  }
  return null;
});

const missingProfileDefault = computed(
  () => props.useProfileDefault && !isLoading.value && !defaultAccount.value && !props.hydratedSnapshot?.id,
);

const otherInputError = computed(() => {
  if (props.payoutMethod !== "Other" || props.useProfileDefault) return "";
  if (!otherTouched.value && !props.showErrors) return "";
  if (!String(props.payoutMethodOther || "").trim()) {
    return "Please specify the payout method.";
  }
  return "";
});

const requiresManualAccountInput = computed(
  () =>
    !props.useProfileDefault &&
    PAYOUT_METHOD_OPTIONS.includes(props.payoutMethod) &&
    !props.payoutAccountId,
);

const canReuseExistingManualNumber = computed(
  () =>
    props.isEditMode &&
    Boolean(props.existingAccountLast4) &&
    !manualSelectionChanged.value,
);

const manualFieldCopy = computed(() => {
  if (props.payoutMethod === "E-wallet") {
    return {
      providerLabel: "E-wallet Provider",
      providerPlaceholder: "e.g., GCash, Maya, GrabPay",
      accountLabel: "Mobile / E-wallet Number",
      accountPlaceholder: "e.g., 0917 123 4567",
    };
  }
  if (props.payoutMethod === "Card" || props.payoutMethod === "Visa") {
    return {
      providerLabel: "Bank / Card Issuer",
      providerPlaceholder: "e.g., BPI Credit, UnionBank Visa",
      accountLabel: "Card / Account Number",
      accountPlaceholder: "Enter card or linked account number",
    };
  }
  if (props.payoutMethod === "Other") {
    return {
      providerLabel: "Provider / Institution",
      providerPlaceholder: "e.g., Western Union, PayPal",
      accountLabel: "Account / Reference Number",
      accountPlaceholder: "Enter destination account number",
    };
  }
  return {
    providerLabel: "Bank Name",
    providerPlaceholder: "e.g., BPI, BDO, UnionBank",
    accountLabel: "Account Number",
    accountPlaceholder: "e.g., 1234-5678-9012",
  };
});

const accountNumberError = computed(() => {
  if (!requiresManualAccountInput.value || (!accountTouched.value && !props.showErrors)) return "";
  const trimmed = String(props.payoutAccountNumber || "").trim();
  if (!trimmed) {
    if (canReuseExistingManualNumber.value) return "";
    return "Please enter an account number where Finance can send the grant.";
  }
  const alnumCount = trimmed.replace(/[^A-Za-z0-9]/g, "").length;
  if (alnumCount < 4) {
    return "Account number must contain at least 4 alphanumeric characters.";
  }
  return "";
});

const isValid = computed(() => {
  if (props.useProfileDefault) {
    return Boolean(defaultAccount.value || props.hydratedSnapshot?.id);
  }
  if (!PAYOUT_METHOD_OPTIONS.includes(props.payoutMethod)) {
    return false;
  }
  if (props.payoutMethod === "Other" && !String(props.payoutMethodOther || "").trim()) {
    return false;
  }
  if (requiresManualAccountInput.value) {
    const trimmedNumber = String(props.payoutAccountNumber || "").trim();
    if (!trimmedNumber) {
      return canReuseExistingManualNumber.value;
    }
    const alnumCount = trimmedNumber.replace(/[^A-Za-z0-9]/g, "").length;
    if (alnumCount < 4 || trimmedNumber.length > 60) {
      return false;
    }
  }
  return true;
});

watch(
  isValid,
  (val) => {
    emit("validity-change", val);
  },
  { immediate: true },
);

function applyProfileDefault() {
  const def = defaultAccount.value;
  accountTouched.value = false;
  emit("update:useProfileDefault", true);
  emit("update:payoutMethodOther", "");
  emit("update:payoutProvider", "");
  emit("update:payoutAccountNumber", "");
  if (def) {
    emit("update:payoutAccountId", Number(def.id));
    emit("update:payoutChannelType", def.channel_type);
    emit("update:payoutMethod", CHANNEL_TO_METHOD[def.channel_type] || "Bank Transfer");
  } else {
    emit("update:payoutAccountId", null);
    emit("update:payoutChannelType", null);
    emit("update:payoutMethod", "");
  }
}

function handlePrimaryChange(event) {
  hasTouched.value = true;
  otherTouched.value = false;
  accountTouched.value = false;
  manualSelectionChanged.value = true;
  const val = event?.target?.value ?? "";

  if (val === "profile_default") {
    applyProfileDefault();
    return;
  }

  emit("update:useProfileDefault", false);
  emit("update:payoutMethod", val);
  emit("update:payoutProvider", "");
  emit("update:payoutAccountNumber", "");

  if (val !== "Other") {
    emit("update:payoutMethodOther", "");
  }

  const channel = METHOD_TO_CHANNEL[val] || null;
  emit("update:payoutChannelType", channel);

  if (!channel) {
    emit("update:payoutAccountId", null);
    return;
  }

  const matching = accounts.value.filter((acc) => acc.channel_type === channel);
  const preferred = matching.find((acc) => acc.is_default) || (matching.length === 1 ? matching[0] : null);
  emit("update:payoutAccountId", preferred ? Number(preferred.id) : null);
}

function handleSavedAccountChange(event) {
  hasTouched.value = true;
  accountTouched.value = false;
  manualSelectionChanged.value = true;
  const raw = event?.target?.value ?? "";
  emit("update:payoutAccountId", raw === "" ? null : Number(raw));
  if (raw !== "") {
    emit("update:payoutProvider", "");
    emit("update:payoutAccountNumber", "");
  }
}

function handleOtherInput(event) {
  hasTouched.value = true;
  emit("update:payoutMethodOther", event?.target?.value ?? "");
}

function handleProviderInput(event) {
  hasTouched.value = true;
  emit("update:payoutProvider", event?.target?.value ?? "");
}

function handleAccountNumberInput(event) {
  hasTouched.value = true;
  emit("update:payoutAccountNumber", event?.target?.value ?? "");
}

function goToProfilePayoutAccounts() {
  router?.push("/profile");
}

async function initAccounts() {
  if (!payoutAccountStore) return;
  loadError.value = "";

  if (
    !props.isEditMode &&
    !hasTouched.value &&
    !props.payoutMethod &&
    !props.useProfileDefault &&
    payoutAccountStore.defaultAccount
  ) {
    applyProfileDefault();
  }

  if (payoutAccountStore.hasLoaded) return;

  fetchAbortController?.abort();
  fetchAbortController =
    typeof AbortController !== "undefined" ? new AbortController() : null;
  try {
    await payoutAccountStore.fetchAccounts(
      fetchAbortController ? { signal: fetchAbortController.signal } : {},
    );
    if (
      !props.isEditMode &&
      !hasTouched.value &&
      !props.payoutMethod &&
      !props.useProfileDefault &&
      payoutAccountStore.defaultAccount
    ) {
      applyProfileDefault();
    }
  } catch (err) {
    if (err?.name === "AbortError") return;
    loadError.value =
      err?.message || "Saved payout accounts are temporarily unavailable.";
  }
}

watch(
  () => payoutAccountStore?.defaultAccount,
  (def) => {
    if (props.useProfileDefault && def && !hasTouched.value && !props.isEditMode) {
      applyProfileDefault();
    } else if (
      !props.isEditMode &&
      !hasTouched.value &&
      !props.payoutMethod &&
      !props.useProfileDefault &&
      def
    ) {
      applyProfileDefault();
    }
  },
);

onMounted(() => {
  initAccounts();
});

onBeforeUnmount(() => {
  fetchAbortController?.abort();
});

defineExpose({
  isValid,
});
</script>

<template>
  <section
    data-testid="payout-destination-section"
    :class="
      variant === 'card'
        ? 'card p-6 flex flex-col gap-3 text-left'
        : 'flex flex-col gap-3 text-left pt-2 border-t border-slate-100'
    "
  >
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
      <label
        :for="`${idPrefix}-payout-method`"
        :class="
          variant === 'card'
            ? 'text-base font-bold text-primary flex items-center gap-2'
            : 'input-label !mb-0 flex items-center gap-2'
        "
      >
        <Landmark class="w-4 h-4 shrink-0" aria-hidden="true" />
        <span>Preferred Payout Method</span>
        <span class="text-danger">*</span>
      </label>

      <BaseButton
        variant="secondary"
        size="sm"
        type="button"
        class="w-full sm:w-auto min-h-[44px] sm:min-h-[34px]"
        @click="goToProfilePayoutAccounts"
      >
        Manage Profile Accounts
      </BaseButton>
    </div>

    <div
      v-if="legacyCashWarning && !primarySelection"
      data-testid="legacy-cash-warning"
      role="alert"
      class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800 flex items-start gap-2"
    >
      <AlertCircle class="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
      <span>Cash payout is no longer supported because a reference is required. Select a payout method below.</span>
    </div>

    <select
      :id="`${idPrefix}-payout-method`"
      data-testid="payout-method-select"
      :value="primarySelection"
      class="input text-sm bg-white min-h-[44px]"
      :class="{ 'input-error !border-danger focus:!border-danger': showErrors && !primarySelection }"
      :disabled="disabled"
      :aria-invalid="showErrors && !primarySelection || undefined"
      :aria-describedby="`${idPrefix}-payout-method-help`"
      @change="handlePrimaryChange"
    >
      <option value="" disabled>
        Select preferred payout method...
      </option>
      <option value="profile_default">
        Use Profile Default{{ defaultAccountSummary ? ` (${defaultAccountSummary})` : " (Not configured)" }}
      </option>
      <option
        v-for="method in PAYOUT_METHOD_OPTIONS"
        :key="method"
        :value="method"
      >
        {{ method }}
      </option>
    </select>

    <!-- Conditional: Missing Default Account Notice -->
    <Transition name="payout-field">
      <div
        v-if="missingProfileDefault"
        data-testid="missing-profile-default-alert"
        role="alert"
        class="rounded-lg border border-red-200 bg-red-50 px-3 py-2.5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 text-xs text-red-700"
      >
        <div class="flex items-start gap-2">
          <AlertCircle class="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
          <span>No default payment method is set in your Profile. Set a default account in Profile or pick another method above.</span>
        </div>
        <BaseButton
          variant="secondary"
          size="sm"
          type="button"
          class="shrink-0 min-h-[36px]"
          @click="goToProfilePayoutAccounts"
        >
          Set Default in Profile
        </BaseButton>
      </div>
    </Transition>

    <!-- Conditional: Other Method Input -->
    <Transition name="payout-field">
      <div v-if="payoutMethod === 'Other' && !useProfileDefault" class="space-y-1">
        <label :for="`${idPrefix}-payout-method-other`" class="input-label !mb-0">
          Specify Payout Method <span class="text-danger">*</span>
        </label>
        <input
          :id="`${idPrefix}-payout-method-other`"
          data-testid="payout-method-other-input"
          type="text"
          maxlength="255"
          :value="payoutMethodOther"
          :disabled="disabled"
          class="input w-full min-h-[44px]"
          :class="{ 'input-error': otherInputError }"
          placeholder="e.g., Direct Bank Wire, GCash Corporate"
          :aria-invalid="Boolean(otherInputError)"
          :aria-describedby="otherInputError ? `${idPrefix}-payout-other-error` : undefined"
          @input="handleOtherInput"
          @blur="otherTouched = true"
        />
        <p
          v-if="otherInputError"
          :id="`${idPrefix}-payout-other-error`"
          role="alert"
          class="text-xs text-danger"
        >
          {{ otherInputError }}
        </p>
      </div>
    </Transition>

    <!-- Conditional: Saved Account Sub-selector when Bank Transfer or E-wallet chosen directly -->
    <Transition name="payout-field">
      <div v-if="showSavedAccountSubSelect" class="space-y-1">
        <label :for="`${idPrefix}-payout-account`" class="input-label !mb-0">
          Saved {{ payoutMethod }} Account <span class="text-xs font-normal text-slate-400">(Optional)</span>
        </label>
        <select
          :id="`${idPrefix}-payout-account`"
          data-testid="payout-account-select"
          :value="payoutAccountId ?? ''"
          class="input text-sm bg-white min-h-[44px]"
          :disabled="isLoading || disabled"
          @change="handleSavedAccountChange"
        >
          <option value="">
            No specific saved account (enter manually)
          </option>
          <option
            v-if="showHydratedSnapshotOption"
            :value="hydratedSnapshot.id"
          >
            {{ hydratedSnapshot.channel_type === "ewallet" ? "E-wallet" : "Bank Transfer" }} ·
            {{ hydratedSnapshot.provider_name }} ·
            {{ hydratedSnapshot.masked_account_number }} (Saved snapshot)
          </option>
          <option
            v-for="account in matchingSavedAccounts"
            :key="account.id"
            :value="account.id"
          >
            {{ account.provider_name }} ·
            {{ account.masked_account_number || `****${account.account_last4}` }}{{ account.is_default ? " (Default)" : "" }}
          </option>
        </select>
      </div>
    </Transition>

    <!-- Conditional: Manual Account Details (when not Profile Default or saved profile account) -->
    <Transition name="payout-field">
      <div
        v-if="requiresManualAccountInput"
        data-testid="manual-payout-account-fields"
        class="grid grid-cols-1 sm:grid-cols-2 gap-3"
      >
        <div class="space-y-1">
          <label :for="`${idPrefix}-payout-provider`" class="input-label !mb-0">
            {{ manualFieldCopy.providerLabel }}
            <span class="text-xs font-normal text-slate-400">(Optional)</span>
          </label>
          <input
            :id="`${idPrefix}-payout-provider`"
            data-testid="payout-provider-input"
            type="text"
            maxlength="80"
            :value="payoutProvider"
            :disabled="disabled"
            class="input w-full min-h-[44px]"
            :placeholder="manualFieldCopy.providerPlaceholder"
            @input="handleProviderInput"
          />
        </div>

        <div class="space-y-1">
          <label :for="`${idPrefix}-payout-account-number`" class="input-label !mb-0">
            {{ manualFieldCopy.accountLabel }}
            <span v-if="!canReuseExistingManualNumber" class="text-danger">*</span>
          </label>
          <input
            :id="`${idPrefix}-payout-account-number`"
            data-testid="payout-account-number-input"
            type="text"
            maxlength="60"
            autocomplete="off"
            :value="payoutAccountNumber"
            :disabled="disabled"
            class="input w-full min-h-[44px] tabular-nums"
            :class="{ 'input-error': accountNumberError }"
            :placeholder="
              canReuseExistingManualNumber
                ? `Saved ****${existingAccountLast4} (leave blank to keep)`
                : manualFieldCopy.accountPlaceholder
            "
            :aria-invalid="Boolean(accountNumberError)"
            :aria-describedby="
              accountNumberError
                ? `${idPrefix}-payout-account-number-error`
                : `${idPrefix}-payout-account-number-hint`
            "
            @input="handleAccountNumberInput"
            @blur="accountTouched = true"
          />
          <p
            v-if="accountNumberError"
            :id="`${idPrefix}-payout-account-number-error`"
            data-testid="payout-account-number-error"
            role="alert"
            class="text-xs text-danger"
          >
            {{ accountNumberError }}
          </p>
          <p
            v-else
            :id="`${idPrefix}-payout-account-number-hint`"
            class="text-[11px] text-slate-500 flex items-center gap-1"
          >
            <Lock class="w-3 h-3 shrink-0 text-slate-400" aria-hidden="true" />
            <span>
              <template v-if="canReuseExistingManualNumber">
                Currently ending in ****{{ existingAccountLast4 }}. Enter a new number to replace, or leave blank to keep.
              </template>
              <template v-else>
                Encrypted in transit and revealed only to Finance on grant.
              </template>
            </span>
          </p>
        </div>
      </div>
    </Transition>

    <p
      :id="`${idPrefix}-payout-method-help`"
      class="text-xs text-slate-500 tabular-nums"
    >
      <template v-if="activePreview">
        Selected destination:
        <span class="font-semibold text-slate-700">
          {{ activePreview.channel_type === "ewallet" ? "E-wallet" : "Bank Transfer" }} ·
          {{ activePreview.provider_name }} ·
          {{ activePreview.account_name }} ·
          {{ activePreview.masked_account_number || `****${activePreview.account_last4}` }}
        </span>
      </template>
      <template v-else-if="loadError">
        Saved profile accounts could not be loaded right now; enter your payout account number above.
      </template>
      <template v-else-if="payoutMethod === 'Card' || payoutMethod === 'Visa' || payoutMethod === 'Other'">
        Finance will send to your destination account above and record the transaction reference number.
      </template>
      <template v-else>
        Cash payouts are disabled because every grant requires a transaction reference.
      </template>
    </p>
  </section>
</template>

<style scoped>
.payout-field-enter-active {
  transition: opacity 180ms cubic-bezier(0.16, 1, 0.3, 1),
    transform 180ms cubic-bezier(0.16, 1, 0.3, 1);
}
.payout-field-leave-active {
  transition: opacity 120ms cubic-bezier(0.7, 0, 0.84, 0);
}
.payout-field-enter-from,
.payout-field-leave-to {
  opacity: 0;
  transform: translateY(-4px);
}
@media (prefers-reduced-motion: reduce) {
  .payout-field-enter-active,
  .payout-field-leave-active {
    transition-duration: 0.01ms;
    transform: none;
  }
}
</style>
