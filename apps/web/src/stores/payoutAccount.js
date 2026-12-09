import { defineStore } from "pinia";
import { computed, ref } from "vue";
import { apiFetch } from "@/utils/apiFetch";
import { extractErrorMessage, unwrapPayload } from "@/utils/apiResponse";
import { encryptPayload } from "@/utils/crypto";

const ENDPOINT_BASE = "/api/serms/profile/payout-accounts";

/**
 * Encrypt sensitive payout account number via Web Crypto AES-256-GCM + RSA-OAEP
 * before submitting to POST /api/serms/profile/payout-accounts.
 *
 * Preserves an already-encrypted `{ encryptedKey, iv, ciphertext }` envelope if
 * supplied by the caller.
 *
 * @param {Record<string, any>} payload
 * @returns {Promise<Record<string, any>>}
 */
export async function encryptPayoutAccountPayload(payload = {}) {
  const {
    account_number: rawAccountNumber,
    encryptedKey,
    iv,
    ciphertext,
    ...metadata
  } = payload || {};

  const base = {
    channel_type: metadata.channel_type,
    provider_name: String(metadata.provider_name ?? "").trim(),
    account_name: String(metadata.account_name ?? "").trim(),
    is_default: Boolean(metadata.is_default),
  };

  if (encryptedKey && iv && ciphertext) {
    return {
      ...base,
      encryptedKey,
      iv,
      ciphertext,
    };
  }

  const trimmedNumber = String(rawAccountNumber ?? "").trim();
  if (!trimmedNumber) {
    return base;
  }

  if (globalThis.crypto?.subtle) {
    const envelope = await encryptPayload(trimmedNumber);
    return {
      ...base,
      encryptedKey: envelope.encryptedKey,
      iv: envelope.iv,
      ciphertext: envelope.ciphertext,
    };
  }

  if (import.meta.env?.PROD) {
    throw new Error(
      "Secure browser encryption (Web Crypto API) is required to save payout accounts.",
    );
  }

  return {
    ...base,
    account_number: trimmedNumber,
  };
}

function sortAccounts(list) {
  return [...list].sort((a, b) => {
    const defaultDiff = Number(Boolean(b?.is_default)) - Number(Boolean(a?.is_default));
    if (defaultDiff !== 0) return defaultDiff;
    return Number(b?.id ?? 0) - Number(a?.id ?? 0);
  });
}

export const usePayoutAccountStore = defineStore("payoutAccount", () => {
  const accounts = ref([]);
  const isLoading = ref(false);
  const isSaving = ref(false);
  const updatingId = ref(null);
  const error = ref(null);
  const hasLoaded = ref(false);

  const defaultAccount = computed(
    () => accounts.value.find((acc) => Boolean(acc.is_default)) ?? null,
  );

  async function fetchAccounts(options = {}) {
    isLoading.value = true;
    error.value = null;
    try {
      const response = await apiFetch(ENDPOINT_BASE, options);
      if (!response.ok) {
        const msg = await extractErrorMessage(
          response,
          "Failed to load saved payout accounts.",
        );
        throw new Error(msg);
      }
      const json = await response.json();
      const list = unwrapPayload(json);
      accounts.value = sortAccounts(Array.isArray(list) ? list : []);
      hasLoaded.value = true;
      return accounts.value;
    } catch (err) {
      if (err?.name !== "AbortError") {
        error.value = err?.message || "Failed to load saved payout accounts.";
      }
      throw err;
    } finally {
      isLoading.value = false;
    }
  }

  async function createAccount(payload) {
    isSaving.value = true;
    error.value = null;
    try {
      const bodyPayload = await encryptPayoutAccountPayload(payload);
      const response = await apiFetch(ENDPOINT_BASE, {
        method: "POST",
        body: JSON.stringify(bodyPayload),
      });
      if (!response.ok) {
        const msg = await extractErrorMessage(
          response,
          "Failed to save payout account.",
        );
        throw new Error(msg);
      }
      const json = await response.json();
      const created = unwrapPayload(json);
      if (created && created.id) {
        const nextList = created.is_default
          ? accounts.value.map((acc) => ({ ...acc, is_default: false }))
          : [...accounts.value];
        nextList.unshift(created);
        accounts.value = sortAccounts(nextList);
      }
      hasLoaded.value = true;
      return created;
    } catch (err) {
      error.value = err?.message || "Failed to save payout account.";
      throw err;
    } finally {
      isSaving.value = false;
    }
  }

  async function setDefaultAccount(id) {
    updatingId.value = id;
    error.value = null;
    try {
      const response = await apiFetch(`${ENDPOINT_BASE}/${id}/default`, {
        method: "PATCH",
      });
      if (!response.ok) {
        const msg = await extractErrorMessage(
          response,
          "Failed to update default payout account.",
        );
        throw new Error(msg);
      }
      const json = await response.json();
      const updated = unwrapPayload(json);
      accounts.value = sortAccounts(
        accounts.value.map((acc) =>
          Number(acc.id) === Number(id)
            ? { ...acc, ...(updated || {}), is_default: true }
            : { ...acc, is_default: false },
        ),
      );
      return updated;
    } catch (err) {
      error.value = err?.message || "Failed to update default payout account.";
      throw err;
    } finally {
      updatingId.value = null;
    }
  }

  async function deleteAccount(id) {
    updatingId.value = id;
    error.value = null;
    try {
      const response = await apiFetch(`${ENDPOINT_BASE}/${id}`, {
        method: "DELETE",
      });
      if (!response.ok) {
        const msg = await extractErrorMessage(
          response,
          "Failed to delete payout account.",
        );
        throw new Error(msg);
      }
      accounts.value = accounts.value.filter(
        (acc) => Number(acc.id) !== Number(id),
      );
      return true;
    } catch (err) {
      error.value = err?.message || "Failed to delete payout account.";
      throw err;
    } finally {
      updatingId.value = null;
    }
  }

  return {
    accounts,
    defaultAccount,
    isLoading,
    isSaving,
    updatingId,
    error,
    hasLoaded,
    fetchAccounts,
    createAccount,
    setDefaultAccount,
    deleteAccount,
  };
});
