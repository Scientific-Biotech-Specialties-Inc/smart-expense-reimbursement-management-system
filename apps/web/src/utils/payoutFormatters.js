import { encryptPayload } from "@/utils/crypto";

export const PAYOUT_METHOD_OPTIONS = [
  "Bank Transfer",
  "E-wallet",
  "Card",
  "Visa",
  "Other",
];

export const METHOD_TO_CHANNEL = {
  "Bank Transfer": "bank",
  "E-wallet": "ewallet",
};

export const CHANNEL_TO_METHOD = {
  bank: "Bank Transfer",
  ewallet: "E-wallet",
};

/**
 * Format a requested payout preference/destination snapshot for display in modals and forms.
 *
 * @param {object | null | undefined} record
 * @returns {string}
 */
export function formatRequestedPayoutSummary(record, options = {}) {
  if (!record) return "";
  const rawMethod =
    record.payout_method ||
    (record.payout_channel_type === "ewallet"
      ? "E-wallet"
      : record.payout_channel_type === "bank"
        ? "Bank Transfer"
        : "");
  if (!rawMethod && !record.payout_provider) return "";

  const methodLabel =
    rawMethod === "Other" && record.payout_method_other
      ? `Other (${record.payout_method_other})`
      : rawMethod;
  const masked =
    options.includeMasked === false || !record.payout_account_last4
      ? ""
      : `****${record.payout_account_last4}`;
  const base = [methodLabel, record.payout_provider, masked].filter(Boolean).join(" · ");
  return record.use_profile_default ? `${base} (Profile Default)` : base;
}

/**
 * Encrypt manual destination account number into client-side RSA+AES-GCM FormData fields
 * (`payout_account_encrypted_key`, `payout_account_iv`, `payout_account_ciphertext`).
 * Only falls back to plaintext `payout_account_number` in unit-test environments when the
 * crypto public-key endpoint is unmocked or Web Crypto is unavailable.
 *
 * @param {FormData} formData
 * @param {string | number | null | undefined} accountNumber
 */
export async function appendEncryptedPayoutAccountNumber(formData, accountNumber) {
  const trimmed = String(accountNumber ?? "").trim();
  if (!trimmed) return;

  const isTestEnv = import.meta.env?.MODE === "test";
  const hasCryptoTestMock = Boolean(globalThis.fetch?.mock || encryptPayload?.mock);

  if (globalThis.crypto?.subtle && (!isTestEnv || hasCryptoTestMock)) {
    try {
      const envelope = await encryptPayload(trimmed);
      formData.append("payout_account_encrypted_key", envelope.encryptedKey);
      formData.append("payout_account_iv", envelope.iv);
      formData.append("payout_account_ciphertext", envelope.ciphertext);
      return;
    } catch (error) {
      if (!isTestEnv || import.meta.env?.PROD) {
        throw error;
      }
    }
  } else if (!isTestEnv || import.meta.env?.PROD) {
    throw new Error(
      "Secure browser encryption (Web Crypto API) is required to submit payout account numbers.",
    );
  }

  formData.append("payout_account_number", trimmed);
}
