// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach, afterEach } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { webcrypto } from "node:crypto";
import PayoutAccountsCard from "./PayoutAccountsCard.vue";
import { usePayoutAccountStore } from "@/stores/payoutAccount";
import { useAuthStore } from "@/stores/auth";
import ConfirmModal from "@/components/base/ConfirmModal.vue";

const mockAddToast = vi.fn();
vi.mock("@/composables/useToast", () => ({
  useToast: () => ({ addToast: mockAddToast }),
}));

async function generateTestPublicKeyPem() {
  const { publicKey } = await webcrypto.subtle.generateKey(
    {
      name: "RSA-OAEP",
      modulusLength: 2048,
      publicExponent: new Uint8Array([1, 0, 1]),
      hash: "SHA-256",
    },
    true,
    ["encrypt", "decrypt"],
  );
  const spki = await webcrypto.subtle.exportKey("spki", publicKey);
  const pemBody = Buffer.from(spki)
    .toString("base64")
    .match(/.{1,64}/g)
    .join("\n");
  return `-----BEGIN PUBLIC KEY-----\n${pemBody}\n-----END PUBLIC KEY-----`;
}

describe("PayoutAccountsCard.vue", () => {
  let originalCrypto;
  let originalFetch;
  let testPublicKeyPem;
  let pinia;

  const initialAccounts = [
    {
      id: 1,
      channel_type: "bank",
      provider_name: "BPI",
      account_name: "Juan Dela Cruz",
      account_last4: "1234",
      masked_account_number: "****1234",
      is_default: true,
    },
    {
      id: 2,
      channel_type: "ewallet",
      provider_name: "GCash",
      account_name: "Juan Dela Cruz",
      account_last4: "5678",
      masked_account_number: "****5678",
      is_default: false,
    },
  ];

  beforeEach(async () => {
    pinia = createPinia();
    setActivePinia(pinia);
    vi.clearAllMocks();
    originalCrypto = globalThis.crypto;
    originalFetch = globalThis.fetch;

    Object.defineProperty(globalThis, "crypto", {
      value: webcrypto,
      configurable: true,
      writable: true,
    });

    testPublicKeyPem = await generateTestPublicKeyPem();

    const auth = useAuthStore();
    auth.user = { id: 10, name: "Juan Dela Cruz", role: "employee" };
    auth.token = "test-jwt-token";
  });

  afterEach(() => {
    Object.defineProperty(globalThis, "crypto", {
      value: originalCrypto,
      configurable: true,
      writable: true,
    });
    globalThis.fetch = originalFetch;
  });

  function setupFetchMock(overrides = {}) {
    globalThis.fetch = vi.fn(async (url, options = {}) => {
      if (url === "/api/serms/crypto/key") {
        return {
          ok: true,
          status: 200,
          json: async () => ({ public_key: testPublicKeyPem }),
        };
      }

      if (url === "/api/serms/profile/payout-accounts" && (!options.method || options.method === "GET")) {
        if (overrides.onGet) return overrides.onGet(url, options);
        return {
          ok: true,
          status: 200,
          json: async () => ({ data: initialAccounts }),
        };
      }

      if (url === "/api/serms/profile/payout-accounts" && options.method === "POST") {
        if (overrides.onPost) return overrides.onPost(url, options);
        return {
          ok: true,
          status: 201,
          json: async () => ({
            message: "Payout account saved successfully.",
            data: {
              id: 3,
              channel_type: "ewallet",
              provider_name: "Maya",
              account_name: "Juan Dela Cruz",
              account_last4: "4321",
              masked_account_number: "****4321",
              is_default: false,
            },
          }),
        };
      }

      if (url === "/api/serms/profile/payout-accounts/2/default" && options.method === "PATCH") {
        if (overrides.onSetDefault) return overrides.onSetDefault(url, options);
        return {
          ok: true,
          status: 200,
          json: async () => ({
            message: "Default payout account updated.",
            data: { ...initialAccounts[1], is_default: true },
          }),
        };
      }

      if (url === "/api/serms/profile/payout-accounts/2" && options.method === "DELETE") {
        if (overrides.onDelete) return overrides.onDelete(url, options);
        return {
          ok: true,
          status: 200,
          json: async () => ({ message: "Payout account deleted successfully." }),
        };
      }

      throw new Error(`Unexpected fetch call: ${options.method || "GET"} ${url}`);
    });
  }

  it("fetches and renders ****1234 masked accounts with provider and default indicator", async () => {
    setupFetchMock();

    const wrapper = mount(PayoutAccountsCard, {
      global: { plugins: [pinia] },
    });
    await flushPromises();

    expect(wrapper.text()).toContain("Saved Payout Accounts");
    expect(wrapper.text()).toContain("BPI");
    expect(wrapper.text()).toContain("****1234");
    expect(wrapper.text()).toContain("GCash");
    expect(wrapper.text()).toContain("****5678");
    expect(wrapper.text()).toContain("Default");
  });

  it("encrypts account_number via Web Crypto helper before calling store createAccount", async () => {
    let capturedPostBody = null;
    setupFetchMock({
      onPost: async (_url, options) => {
        capturedPostBody = JSON.parse(options.body);
        return {
          ok: true,
          status: 201,
          json: async () => ({
            message: "Payout account saved successfully.",
            data: {
              id: 3,
              channel_type: "ewallet",
              provider_name: capturedPostBody.provider_name,
              account_name: capturedPostBody.account_name,
              account_last4: "4321",
              masked_account_number: "****4321",
              is_default: Boolean(capturedPostBody.is_default),
            },
          }),
        };
      },
    });

    const store = usePayoutAccountStore();
    const createSpy = vi.spyOn(store, "createAccount");

    const wrapper = mount(PayoutAccountsCard, {
      global: { plugins: [pinia] },
    });
    await flushPromises();

    await wrapper.find('[data-testid="add-payout-account-btn"]').trigger("click");

    await wrapper.find('[data-testid="channel-ewallet-radio"]').trigger("click");
    await wrapper.find('[data-testid="payout-provider-input"]').setValue("Maya");
    await wrapper.find('[data-testid="payout-account-name-input"]').setValue("Juan Dela Cruz");
    await wrapper.find('[data-testid="payout-account-number-input"]').setValue("09187654321");

    await wrapper.find('[data-testid="payout-account-form"]').trigger("submit");
    await vi.waitFor(() => {
      expect(createSpy).toHaveBeenCalledTimes(1);
    });
    await flushPromises();
    const argPassedToStore = createSpy.mock.calls[0][0];
    expect(argPassedToStore.account_number).toBeUndefined();
    expect(typeof argPassedToStore.encryptedKey).toBe("string");
    expect(argPassedToStore.encryptedKey.length).toBeGreaterThan(0);
    expect(typeof argPassedToStore.iv).toBe("string");
    expect(argPassedToStore.iv.length).toBeGreaterThan(0);
    expect(typeof argPassedToStore.ciphertext).toBe("string");
    expect(argPassedToStore.ciphertext.length).toBeGreaterThan(0);

    expect(capturedPostBody).not.toBeNull();
    expect(capturedPostBody.account_number).toBeUndefined();
    expect(capturedPostBody.channel_type).toBe("ewallet");
    expect(capturedPostBody.provider_name).toBe("Maya");
    expect(capturedPostBody.account_name).toBe("Juan Dela Cruz");
    expect(capturedPostBody.encryptedKey).toBe(argPassedToStore.encryptedKey);

    expect(wrapper.text()).toContain("****4321");
    expect(mockAddToast).toHaveBeenCalledWith(expect.objectContaining({ type: "success" }));
  });

  it("shows accessible inline validation errors on invalid account number without clearing input", async () => {
    setupFetchMock();

    const store = usePayoutAccountStore();
    const createSpy = vi.spyOn(store, "createAccount");

    const wrapper = mount(PayoutAccountsCard, {
      global: { plugins: [pinia] },
    });
    await flushPromises();

    await wrapper.find('[data-testid="add-payout-account-btn"]').trigger("click");

    const numberInput = wrapper.find('[data-testid="payout-account-number-input"]');
    await numberInput.setValue("12");
    await numberInput.trigger("blur");

    expect(numberInput.attributes("aria-invalid")).toBe("true");
    const describedBy = numberInput.attributes("aria-describedby");
    expect(describedBy).toContain("payout-account-number-error");
    expect(wrapper.find("#payout-account-number-error").text()).toContain("4");
    expect(numberInput.element.value).toBe("12");

    await wrapper.find('[data-testid="payout-account-form"]').trigger("submit");
    await flushPromises();
    expect(createSpy).not.toHaveBeenCalled();
  });

  it("allows setting a non-default account as default", async () => {
    setupFetchMock();
    const store = usePayoutAccountStore();
    const defaultSpy = vi.spyOn(store, "setDefaultAccount");

    const wrapper = mount(PayoutAccountsCard, {
      global: { plugins: [pinia] },
    });
    await flushPromises();

    const setDefaultBtn = wrapper.find('[data-testid="set-default-payout-2"]');
    expect(setDefaultBtn.exists()).toBe(true);
    await setDefaultBtn.trigger("click");
    await flushPromises();

    expect(defaultSpy).toHaveBeenCalledWith(2);
    expect(store.defaultAccount?.id).toBe(2);
    expect(wrapper.find('[data-testid="set-default-payout-2"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="set-default-payout-1"]').exists()).toBe(true);
  });

  it("requires confirmation and deletes a payout account", async () => {
    setupFetchMock();
    const store = usePayoutAccountStore();
    const deleteSpy = vi.spyOn(store, "deleteAccount");

    const wrapper = mount(PayoutAccountsCard, {
      global: { plugins: [pinia] },
    });
    await flushPromises();

    await wrapper.find('[data-testid="delete-payout-2"]').trigger("click");
    expect(deleteSpy).not.toHaveBeenCalled();

    const confirmModal = wrapper.findComponent(ConfirmModal);
    expect(confirmModal.exists()).toBe(true);
    expect(confirmModal.props("isOpen")).toBe(true);

    await confirmModal.vm.$emit("confirm");
    await flushPromises();

    expect(deleteSpy).toHaveBeenCalledWith(2);
    expect(wrapper.text()).not.toContain("****5678");
    expect(wrapper.text()).toContain("****1234");
  });
});
