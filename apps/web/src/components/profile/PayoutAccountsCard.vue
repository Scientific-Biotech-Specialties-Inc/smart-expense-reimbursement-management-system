<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from "vue";
import { getActivePinia } from "pinia";
import {
  encryptPayoutAccountPayload,
  usePayoutAccountStore,
} from "@/stores/payoutAccount";
import { useAuthStore } from "@/stores/auth";
import { useToast } from "@/composables/useToast";
import BaseButton from "@/components/base/BaseButton.vue";
import ConfirmModal from "@/components/base/ConfirmModal.vue";
import SkeletonLoader from "@/components/base/SkeletonLoader.vue";
import {
  AlertCircle,
  CheckCircle2,
  Landmark,
  Plus,
  ShieldCheck,
  Trash2,
  Wallet,
  X,
} from "lucide-vue-next";

const activePinia = getActivePinia();
const payoutAccountStore = activePinia ? usePayoutAccountStore(activePinia) : null;
const authStore = activePinia ? useAuthStore(activePinia) : null;

const { addToast } = useToast();

const isFormOpen = ref(false);
const submitError = ref("");
const pendingDeleteAccount = ref(null);
const isDeleting = ref(false);

const form = reactive({
  channel_type: "bank",
  provider_name: "",
  account_name: authStore?.user?.name || "",
  account_number: "",
  is_default: false,
});

const touched = reactive({
  provider_name: false,
  account_name: false,
  account_number: false,
});

const errors = reactive({
  provider_name: "",
  account_name: "",
  account_number: "",
});

const accounts = computed(() => payoutAccountStore?.accounts || []);
const isLoading = computed(() => Boolean(payoutAccountStore?.isLoading));
const isSaving = computed(() => Boolean(payoutAccountStore?.isSaving));
const updatingId = computed(() => payoutAccountStore?.updatingId ?? null);
const loadError = computed(() => payoutAccountStore?.error || "");

const providerSuggestions = computed(() =>
  form.channel_type === "ewallet"
    ? ["GCash", "Maya", "GrabPay", "Coins.ph", "ShopeePay"]
    : ["BPI", "BDO", "UnionBank", "Metrobank", "LandBank", "RCBC", "Security Bank", "PNB"],
);

function setChannel(channel) {
  if (form.channel_type === channel) return;
  form.channel_type = channel;
  form.provider_name = "";
  errors.provider_name = "";
  touched.provider_name = false;
}

function validateField(field) {
  if (field === "provider_name") {
    const val = form.provider_name.trim();
    if (!val) {
      errors.provider_name = "Provider or bank name is required.";
    } else if (val.length > 80) {
      errors.provider_name = "Provider name must not exceed 80 characters.";
    } else {
      errors.provider_name = "";
    }
    return !errors.provider_name;
  }

  if (field === "account_name") {
    const val = form.account_name.trim();
    if (!val) {
      errors.account_name = "Account holder name is required.";
    } else if (val.length > 150) {
      errors.account_name = "Account name must not exceed 150 characters.";
    } else {
      errors.account_name = "";
    }
    return !errors.account_name;
  }

  if (field === "account_number") {
    const val = form.account_number.trim();
    const alnum = val.replace(/[^A-Za-z0-9]/g, "");
    if (!val) {
      errors.account_number = "Account or wallet number is required.";
    } else if (alnum.length < 4) {
      errors.account_number = "Account number must contain at least 4 digits or characters.";
    } else if (val.length > 60) {
      errors.account_number = "Account number must not exceed 60 characters.";
    } else {
      errors.account_number = "";
    }
    return !errors.account_number;
  }

  return true;
}

function handleBlur(field) {
  touched[field] = true;
  validateField(field);
}

function handleInput(field) {
  if (touched[field] || errors[field]) {
    validateField(field);
  }
}

function validateAll() {
  touched.provider_name = true;
  touched.account_name = true;
  touched.account_number = true;
  const pOk = validateField("provider_name");
  const nOk = validateField("account_name");
  const numOk = validateField("account_number");
  return pOk && nOk && numOk;
}

function resetForm() {
  form.channel_type = "bank";
  form.provider_name = "";
  form.account_name = authStore?.user?.name || "";
  form.account_number = "";
  form.is_default = accounts.value.length === 0;
  touched.provider_name = false;
  touched.account_name = false;
  touched.account_number = false;
  errors.provider_name = "";
  errors.account_name = "";
  errors.account_number = "";
  submitError.value = "";
}

function toggleAddForm() {
  if (isFormOpen.value) {
    isFormOpen.value = false;
    resetForm();
  } else {
    resetForm();
    isFormOpen.value = true;
  }
}

let fetchAbortController = null;

async function loadAccounts() {
  if (!payoutAccountStore) return;
  fetchAbortController?.abort();
  fetchAbortController = typeof AbortController !== "undefined" ? new AbortController() : null;
  try {
    await payoutAccountStore.fetchAccounts(
      fetchAbortController ? { signal: fetchAbortController.signal } : {},
    );
  } catch (err) {
    // Store error state (`payoutAccountStore.error`) renders inline UI retry feedback.
    if (err?.name === "AbortError") return;
  }
}

async function handleSaveAccount() {
  submitError.value = "";
  if (!validateAll() || isSaving.value || !payoutAccountStore) return;

  try {
    const encryptedPayload = await encryptPayoutAccountPayload({
      channel_type: form.channel_type,
      provider_name: form.provider_name.trim(),
      account_name: form.account_name.trim(),
      account_number: form.account_number.trim(),
      is_default: Boolean(form.is_default),
    });

    const created = await payoutAccountStore.createAccount(encryptedPayload);
    addToast({
      type: "success",
      title: "Payout Account Saved",
      message: `${created?.provider_name || form.provider_name.trim()} (${created?.masked_account_number || "saved"}) is ready for reimbursement claims.`,
    });
    isFormOpen.value = false;
    resetForm();
  } catch (err) {
    submitError.value = err?.message || "Failed to save payout account. Please try again.";
  }
}

async function handleSetDefault(account) {
  if (!payoutAccountStore || updatingId.value !== null) return;
  try {
    await payoutAccountStore.setDefaultAccount(account.id);
    addToast({
      type: "success",
      title: "Default Updated",
      message: `${account.provider_name} (${account.masked_account_number || `****${account.account_last4}`}) is now your default payout account.`,
    });
  } catch (err) {
    addToast({
      type: "error",
      title: "Update Failed",
      message: err?.message || "Unable to update default payout account.",
    });
  }
}

function promptDelete(account) {
  pendingDeleteAccount.value = account;
}

function cancelDelete() {
  if (isDeleting.value) return;
  pendingDeleteAccount.value = null;
}

async function confirmDelete() {
  const target = pendingDeleteAccount.value;
  if (!target || !payoutAccountStore || isDeleting.value) return;

  isDeleting.value = true;
  try {
    await payoutAccountStore.deleteAccount(target.id);
    addToast({
      type: "success",
      title: "Payout Account Removed",
      message: `${target.provider_name} (${target.masked_account_number || `****${target.account_last4}`}) has been removed.`,
    });
    pendingDeleteAccount.value = null;
  } catch (err) {
    addToast({
      type: "error",
      title: "Removal Failed",
      message: err?.message || "Failed to remove payout account.",
    });
  } finally {
    isDeleting.value = false;
  }
}

onMounted(() => {
  loadAccounts();
});

onBeforeUnmount(() => {
  fetchAbortController?.abort();
});
</script>

<template>
  <section
    data-testid="payout-accounts-card"
    class="bg-white rounded-2xl border border-slate-200 shadow-sm p-6 space-y-5 text-left"
  >
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 pb-3 border-b border-slate-100">
      <div class="space-y-0.5 min-w-0">
        <div class="flex items-center gap-2">
          <Landmark class="w-4 h-4 text-primary shrink-0" aria-hidden="true" />
          <h2 class="text-sm font-bold font-heading text-slate-800">
            Saved Payout Accounts
          </h2>
        </div>
        <p class="text-xs text-slate-500 font-sans">
          Encrypted in your browser before saving. Only the last 4 digits are displayed.
        </p>
      </div>

      <BaseButton
        v-if="!isFormOpen"
        data-testid="add-payout-account-btn"
        variant="primary"
        size="sm"
        class="w-full sm:w-auto min-h-[44px] sm:min-h-[36px] shrink-0"
        @click="toggleAddForm"
      >
        <Plus class="w-3.5 h-3.5" aria-hidden="true" />
        <span>Add Account</span>
      </BaseButton>
      <BaseButton
        v-else
        data-testid="cancel-add-payout-btn"
        variant="secondary"
        size="sm"
        class="w-full sm:w-auto min-h-[44px] sm:min-h-[36px] shrink-0"
        @click="toggleAddForm"
      >
        <X class="w-3.5 h-3.5" aria-hidden="true" />
        <span>Cancel</span>
      </BaseButton>
    </div>

    <!-- Add Payout Account Form -->
    <Transition name="payout-panel">
      <form
        v-if="isFormOpen"
        data-testid="payout-account-form"
        class="rounded-xl bg-slate-50/80 border border-slate-200/80 p-4 sm:p-5 space-y-4"
        novalidate
        @submit.prevent="handleSaveAccount"
      >
        <div
          v-if="submitError"
          role="alert"
          aria-live="polite"
          class="rounded-lg border border-red-200 bg-red-50 px-3 py-2.5 flex items-start gap-2 text-xs text-red-700"
        >
          <AlertCircle class="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
          <span>{{ submitError }}</span>
        </div>

        <!-- Channel Segmented Control -->
        <div class="space-y-1.5">
          <span id="payout-channel-label" class="input-label !mb-0">Payout channel</span>
          <div
            role="radiogroup"
            aria-labelledby="payout-channel-label"
            class="grid grid-cols-2 rounded-lg border border-slate-200 bg-white p-1 gap-1"
          >
            <div
              role="radio"
              tabindex="0"
              data-testid="channel-bank-radio"
              :aria-checked="form.channel_type === 'bank'"
              :class="[
                'min-h-[44px] sm:min-h-[38px] rounded-md px-3 flex items-center justify-center gap-2 text-xs font-semibold cursor-pointer select-none transition-colors duration-150',
                form.channel_type === 'bank'
                  ? 'bg-primary text-white shadow-sm'
                  : 'text-slate-600 hover:bg-slate-50',
              ]"
              @click="setChannel('bank')"
              @keydown.enter.prevent="setChannel('bank')"
              @keydown.space.prevent="setChannel('bank')"
            >
              <Landmark class="w-3.5 h-3.5 shrink-0" aria-hidden="true" />
              <span>Bank Transfer</span>
            </div>

            <div
              role="radio"
              tabindex="0"
              data-testid="channel-ewallet-radio"
              :aria-checked="form.channel_type === 'ewallet'"
              :class="[
                'min-h-[44px] sm:min-h-[38px] rounded-md px-3 flex items-center justify-center gap-2 text-xs font-semibold cursor-pointer select-none transition-colors duration-150',
                form.channel_type === 'ewallet'
                  ? 'bg-primary text-white shadow-sm'
                  : 'text-slate-600 hover:bg-slate-50',
              ]"
              @click="setChannel('ewallet')"
              @keydown.enter.prevent="setChannel('ewallet')"
              @keydown.space.prevent="setChannel('ewallet')"
            >
              <Wallet class="w-3.5 h-3.5 shrink-0" aria-hidden="true" />
              <span>E-Wallet</span>
            </div>
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <!-- Provider Name -->
          <div class="space-y-1">
            <label for="payout-provider-name" class="input-label !mb-0">
              {{ form.channel_type === "ewallet" ? "E-Wallet Provider" : "Bank Name" }}
              <span class="text-danger">*</span>
            </label>
            <input
              id="payout-provider-name"
              v-model="form.provider_name"
              data-testid="payout-provider-input"
              type="text"
              list="payout-provider-options"
              maxlength="80"
              class="input w-full"
              :class="{ 'input-error': errors.provider_name }"
              :placeholder="form.channel_type === 'ewallet' ? 'e.g., GCash, Maya' : 'e.g., BPI, BDO, UnionBank'"
              :aria-invalid="Boolean(errors.provider_name)"
              :aria-describedby="errors.provider_name ? 'payout-provider-error' : undefined"
              @blur="handleBlur('provider_name')"
              @input="handleInput('provider_name')"
            />
            <datalist id="payout-provider-options">
              <option v-for="option in providerSuggestions" :key="option" :value="option" />
            </datalist>
            <p
              id="payout-provider-error"
              class="min-h-[16px] text-xs text-danger"
              role="status"
              aria-live="polite"
            >
              {{ errors.provider_name }}
            </p>
          </div>

          <!-- Account Holder Name -->
          <div class="space-y-1">
            <label for="payout-account-name" class="input-label !mb-0">
              Account Holder Name <span class="text-danger">*</span>
            </label>
            <input
              id="payout-account-name"
              v-model="form.account_name"
              data-testid="payout-account-name-input"
              type="text"
              maxlength="150"
              class="input w-full"
              :class="{ 'input-error': errors.account_name }"
              placeholder="Full name registered on account"
              :aria-invalid="Boolean(errors.account_name)"
              :aria-describedby="errors.account_name ? 'payout-account-name-error' : undefined"
              @blur="handleBlur('account_name')"
              @input="handleInput('account_name')"
            />
            <p
              id="payout-account-name-error"
              class="min-h-[16px] text-xs text-danger"
              role="status"
              aria-live="polite"
            >
              {{ errors.account_name }}
            </p>
          </div>
        </div>

        <!-- Account Number -->
        <div class="space-y-1">
          <label for="payout-account-number" class="input-label !mb-0">
            {{ form.channel_type === "ewallet" ? "Mobile / Wallet Number" : "Account Number" }}
            <span class="text-danger">*</span>
          </label>
          <input
            id="payout-account-number"
            v-model="form.account_number"
            data-testid="payout-account-number-input"
            type="text"
            inputmode="numeric"
            autocomplete="off"
            maxlength="60"
            class="input w-full tabular-nums"
            :class="{ 'input-error': errors.account_number }"
            :placeholder="form.channel_type === 'ewallet' ? '0917 123 4567' : '1234-5678-9012'"
            :aria-invalid="Boolean(errors.account_number)"
            aria-describedby="payout-account-number-hint payout-account-number-error"
            @blur="handleBlur('account_number')"
            @input="handleInput('account_number')"
          />
          <p id="payout-account-number-hint" class="text-xs text-slate-500 flex items-center gap-1.5">
            <ShieldCheck class="w-3.5 h-3.5 text-emerald-600 shrink-0" aria-hidden="true" />
            <span>Encrypted with AES-256-GCM + RSA before leaving your device.</span>
          </p>
          <p
            id="payout-account-number-error"
            class="min-h-[16px] text-xs text-danger"
            role="status"
            aria-live="polite"
          >
            {{ errors.account_number }}
          </p>
        </div>

        <!-- Default Toggle -->
        <label
          for="payout-default-checkbox"
          class="min-h-[44px] inline-flex items-center gap-2.5 text-xs font-medium text-slate-700 cursor-pointer select-none"
        >
          <input
            id="payout-default-checkbox"
            v-model="form.is_default"
            data-testid="payout-default-checkbox"
            type="checkbox"
            class="h-4 w-4 rounded border-slate-300 text-primary focus:ring-secondary"
          />
          <span>Set as default payout account for new reimbursements</span>
        </label>

        <!-- Form Footer -->
        <div class="flex flex-col-reverse sm:flex-row sm:items-center sm:justify-end gap-2 pt-2 border-t border-slate-200/80">
          <BaseButton
            variant="secondary"
            size="sm"
            class="w-full sm:w-auto min-h-[44px] sm:min-h-[36px]"
            :disabled="isSaving"
            @click="toggleAddForm"
          >
            Cancel
          </BaseButton>
          <BaseButton
            data-testid="save-payout-account-btn"
            variant="primary"
            size="sm"
            type="submit"
            class="w-full sm:w-auto min-h-[44px] sm:min-h-[36px]"
            :loading="isSaving"
            :disabled="isSaving"
          >
            Save Payout Account
          </BaseButton>
        </div>
      </form>
    </Transition>

    <!-- Loading Skeleton -->
    <SkeletonLoader
      v-if="isLoading && accounts.length === 0"
      variant="list"
      :rows="2"
    />

    <!-- Error State -->
    <div
      v-else-if="loadError && accounts.length === 0"
      role="alert"
      class="rounded-xl border border-red-200 bg-red-50/70 p-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 text-xs text-red-700"
    >
      <div class="flex items-start gap-2">
        <AlertCircle class="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
        <span>{{ loadError }}</span>
      </div>
      <BaseButton
        variant="secondary"
        size="sm"
        class="w-full sm:w-auto min-h-[44px] sm:min-h-[36px] shrink-0"
        @click="loadAccounts"
      >
        Retry
      </BaseButton>
    </div>

    <!-- Empty State -->
    <div
      v-else-if="accounts.length === 0 && !isFormOpen"
      class="rounded-xl border border-dashed border-slate-200 bg-slate-50/60 px-4 py-6 text-center space-y-2"
    >
      <p class="text-sm font-medium text-slate-700">No saved payout accounts yet</p>
      <p class="text-xs text-slate-500 max-w-md mx-auto">
        Save your bank or e-wallet destination once to pre-fill reimbursement claims and speed up payout verification.
      </p>
    </div>

    <!-- Saved Accounts List -->
    <div v-else-if="accounts.length > 0" class="divide-y divide-slate-100">
      <div
        v-for="account in accounts"
        :key="account.id"
        :data-testid="`payout-account-row-${account.id}`"
        class="py-3.5 first:pt-1 last:pb-1 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3"
      >
        <div class="flex items-start gap-3 min-w-0">
          <div
            class="w-9 h-9 rounded-lg flex items-center justify-center shrink-0 border"
            :class="
              account.is_default
                ? 'bg-emerald-50 border-emerald-200 text-emerald-700'
                : 'bg-slate-50 border-slate-200 text-slate-600'
            "
          >
            <Wallet v-if="account.channel_type === 'ewallet'" class="w-4 h-4" aria-hidden="true" />
            <Landmark v-else class="w-4 h-4" aria-hidden="true" />
          </div>

          <div class="min-w-0 space-y-0.5">
            <div class="flex items-center gap-2 flex-wrap">
              <span class="text-sm font-semibold text-slate-800 truncate">
                {{ account.provider_name }}
              </span>
              <span class="text-xs text-slate-500">
                {{ account.channel_type === "ewallet" ? "E-Wallet" : "Bank Transfer" }}
              </span>
              <span
                v-if="account.is_default"
                class="inline-flex items-center gap-1 text-xs font-semibold text-emerald-700"
              >
                <CheckCircle2 class="w-3.5 h-3.5 shrink-0" aria-hidden="true" />
                <span>Default</span>
              </span>
            </div>

            <p class="text-xs text-slate-600 font-sans tabular-nums">
              {{ account.account_name }} · {{ account.masked_account_number || `****${account.account_last4}` }}
            </p>
          </div>
        </div>

        <div class="flex items-center gap-2 sm:shrink-0">
          <BaseButton
            v-if="!account.is_default"
            :data-testid="`set-default-payout-${account.id}`"
            variant="secondary"
            size="sm"
            class="flex-1 sm:flex-initial min-h-[44px] sm:min-h-[34px]"
            :loading="updatingId === account.id"
            :disabled="updatingId !== null"
            @click="handleSetDefault(account)"
          >
            Set Default
          </BaseButton>

          <BaseButton
            :data-testid="`delete-payout-${account.id}`"
            variant="ghost"
            size="sm"
            class="flex-1 sm:flex-initial min-h-[44px] sm:min-h-[34px] text-slate-500 hover:text-danger"
            :disabled="updatingId !== null || isDeleting"
            @click="promptDelete(account)"
          >
            <Trash2 class="w-3.5 h-3.5" aria-hidden="true" />
            <span>Delete</span>
          </BaseButton>
        </div>
      </div>
    </div>

    <!-- Confirm Deletion Modal -->
    <ConfirmModal
      :is-open="Boolean(pendingDeleteAccount)"
      title="Remove Payout Account"
      :message="
        pendingDeleteAccount
          ? `Remove ${pendingDeleteAccount.provider_name} (${pendingDeleteAccount.masked_account_number || `****${pendingDeleteAccount.account_last4}`}) from your saved payout accounts? Submitted claims retain their existing snapshot.`
          : ''
      "
      confirm-text="Remove Account"
      cancel-text="Keep Account"
      :danger="true"
      :loading="isDeleting"
      @confirm="confirmDelete"
      @close="cancelDelete"
    />
  </section>
</template>

<style scoped>
.payout-panel-enter-active {
  transition: opacity 180ms cubic-bezier(0.22, 1, 0.36, 1),
    transform 180ms cubic-bezier(0.22, 1, 0.36, 1);
}
.payout-panel-leave-active {
  transition: opacity 120ms cubic-bezier(0.7, 0, 0.84, 0),
    transform 120ms cubic-bezier(0.7, 0, 0.84, 0);
}
.payout-panel-enter-from,
.payout-panel-leave-to {
  opacity: 0;
  transform: translateY(-4px);
}

@media (prefers-reduced-motion: reduce) {
  .payout-panel-enter-active,
  .payout-panel-leave-active {
    transition: opacity 100ms linear;
  }
  .payout-panel-enter-from,
  .payout-panel-leave-to {
    transform: none;
  }
}
</style>
