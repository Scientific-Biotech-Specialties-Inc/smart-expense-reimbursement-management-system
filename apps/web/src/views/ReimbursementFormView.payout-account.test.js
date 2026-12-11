// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { ref } from "vue";
import ReimbursementFormView from "@/views/ReimbursementFormView.vue";
import ConfirmModal from "@/components/base/ConfirmModal.vue";
import { usePayoutAccountStore } from "@/stores/payoutAccount";

const { submitApiMock, updateApiMock, fetchOneMock, receiptsState } = vi.hoisted(() => ({
  submitApiMock: vi.fn().mockResolvedValue({ id: 99 }),
  updateApiMock: vi.fn().mockResolvedValue({ id: 99 }),
  fetchOneMock: vi.fn(),
  receiptsState: { value: [] },
}));

vi.mock("@/stores/policy", () => ({
  usePolicyStore: () => ({ fetchAll: vi.fn() }),
}));

vi.mock("@/stores/receipts", () => ({
  useReceiptStore: () => ({ fetchCategories: vi.fn(), categories: [{ id: 1, name: "Meals" }] }),
}));

vi.mock("@/stores/reimbursement", () => ({
  useReimbursementStore: () => ({
    submit: submitApiMock,
    updateRequest: updateApiMock,
    fetchOne: fetchOneMock,
  }),
}));

vi.mock("@/stores/auth", () => ({
  useAuthStore: () => ({
    user: { id: 10, name: "Juan Dela Cruz", department: "Operations" },
    token: "test-token",
  }),
}));

vi.mock("@/composables/useToast", () => ({
  useToast: () => ({ addToast: vi.fn() }),
}));

vi.mock("@/composables/useUnsavedChanges", () => ({
  useUnsavedChanges: () => ({
    showConfirmModal: ref(false),
    handleConfirmLeave: vi.fn(),
    handleCancelLeave: vi.fn(),
    dismissWithConfirm: (cb) => cb(),
  }),
}));

vi.mock("@/utils/ocrErrors", () => ({
  isOcrOfflineFailure: () => false,
}));

vi.mock("@/composables/reimbursements/useReceiptUploads", () => ({
  useReceiptUploads: () => ({
    localReceipts: receiptsState,
    receiptDrag: ref(false),
    receiptInput: ref(null),
    handleReceiptDrop: vi.fn(),
    handleReceiptSelect: vi.fn(),
    addReceiptFiles: vi.fn(),
    removeReceipt: vi.fn(),
    clearDraftReceipts: vi.fn(),
    abortSessionReceipts: vi.fn(),
    qualityRejection: ref(null),
    clearQualityRejection: vi.fn(),
    showSegmentedUpload: ref(false),
    submitSegments: vi.fn(),
  }),
}));

vi.mock("vue-router", () => ({
  useRouter: () => ({
    push: vi.fn(),
    back: vi.fn(),
    replace: vi.fn(),
  }),
}));

describe("ReimbursementFormView — Payout Method & Profile Default Selector", () => {
  const savedAccounts = [
    {
      id: 11,
      channel_type: "bank",
      provider_name: "BPI",
      account_name: "Juan Dela Cruz",
      account_last4: "9012",
      masked_account_number: "****9012",
      is_default: true,
    },
    {
      id: 12,
      channel_type: "ewallet",
      provider_name: "GCash",
      account_name: "Juan Dela Cruz",
      account_last4: "5678",
      masked_account_number: "****5678",
      is_default: false,
    },
  ];

  let pinia;

  beforeEach(() => {
    pinia = createPinia();
    setActivePinia(pinia);
    vi.clearAllMocks();

    receiptsState.value = [
      {
        id: "rcpt-1",
        fileName: "lunch.jpg",
        merchantName: "Jollibee",
        amount: 350,
        categoryId: 1,
        eventType: "Client Meeting",
        date: "2026-12-08",
        isUploading: false,
      },
    ];

    globalThis.fetch = vi.fn(async (url) => {
      if (url === "/api/serms/profile/payout-accounts") {
        return {
          ok: true,
          status: 200,
          json: async () => ({ data: savedAccounts }),
        };
      }
      if (url.startsWith("/api/serms/currencies/rates")) {
        return {
          ok: true,
          status: 200,
          json: async () => ({ rates: { PHP: 1 } }),
        };
      }
      return { ok: true, status: 200, json: async () => ({}) };
    });
  });

  function mountForm(props = { forwardedReceipts: [], id: null }) {
    return mount(ReimbursementFormView, {
      props,
      global: {
        plugins: [pinia],
        stubs: {
          ReimbursementFormHeader: true,
          ReceiptsManagementHeader: true,
          ScannedReceiptsList: true,
          MetaAndAttachments: true,
          ReimbursementSummaryPanel: true,
          SegmentedReceiptUpload: true,
          ReceiptQualityRejectionModal: true,
          BaseToggleSwitch: true,
        },
      },
    });
  }

  it("defaults to Use Profile Default, excludes Cash, and switches to E-wallet saved account", async () => {
    const wrapper = mountForm();
    await flushPromises();

    const methodSelect = wrapper.find('[data-testid="payout-method-select"]');
    expect(methodSelect.exists()).toBe(true);
    expect(methodSelect.find('option[value="Cash"]').exists()).toBe(false);
    expect(methodSelect.text()).toContain("Use Profile Default");
    expect(methodSelect.text()).toContain("BPI");
    expect(methodSelect.element.value).toBe("profile_default");

    // Switch to E-wallet -> shows matching saved GCash account
    await methodSelect.setValue("E-wallet");
    await flushPromises();

    const accountSelect = wrapper.find('[data-testid="payout-account-select"]');
    expect(accountSelect.exists()).toBe(true);
    await accountSelect.setValue("12");
    await flushPromises();
    expect(wrapper.text()).toContain("GCash");
    expect(wrapper.text()).toContain("****5678");

    wrapper.vm.isManualMode = true;
    wrapper.vm.reportTemplateData = { mode: "manual" };
    wrapper.vm.reportFile = new File(["pdf"], "report.pdf", { type: "application/pdf" });
    await flushPromises();

    await wrapper.find("button.btn-cta").trigger("click");
    await flushPromises();

    const submitModal = wrapper
      .findAllComponents(ConfirmModal)
      .find((m) => m.props("title") === "Submit Request");
    await submitModal.vm.$emit("confirm");
    await flushPromises();

    expect(submitApiMock).toHaveBeenCalledTimes(1);
    const sentFormData = submitApiMock.mock.calls[0][0];
    expect(sentFormData.get("use_profile_default")).toBe("0");
    expect(sentFormData.get("payout_method")).toBe("E-wallet");
    expect(sentFormData.get("payout_account_id")).toBe("12");
    expect(sentFormData.get("payout_channel_type")).toBe("ewallet");
  });

  it("supports Card, Visa, Other (with required specification), and blocks missing profile default", async () => {
    globalThis.fetch = vi.fn(async (url) => {
      if (url === "/api/serms/profile/payout-accounts") {
        return { ok: true, status: 200, json: async () => ({ data: [] }) };
      }
      return { ok: true, status: 200, json: async () => ({ rates: { PHP: 1 } }) };
    });

    const wrapper = mountForm();
    await flushPromises();

    wrapper.vm.isManualMode = true;
    wrapper.vm.reportTemplateData = { mode: "manual" };
    wrapper.vm.reportFile = new File(["pdf"], "report.pdf", { type: "application/pdf" });
    await flushPromises();

    const methodSelect = wrapper.find('[data-testid="payout-method-select"]');
    const submitBtn = wrapper.find("button.btn-cta");

    // Manual fields stay hidden while Use Profile Default or saved profile account is chosen
    expect(wrapper.find('[data-testid="payout-account-number-input"]').exists()).toBe(false);

    // Selecting Use Profile Default with no default shows warning; submit stays enabled (toast perimeter blocks)
    await methodSelect.setValue("profile_default");
    await flushPromises();
    expect(wrapper.find('[data-testid="missing-profile-default-alert"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="payout-account-number-input"]').exists()).toBe(false);
    expect(submitBtn.attributes("disabled")).toBeUndefined();

    // Selecting Other requires specification AND manual account number (>= 4 alnum chars)
    await methodSelect.setValue("Other");
    await flushPromises();
    expect(wrapper.find('[data-testid="payout-account-number-input"]').exists()).toBe(true);
    expect(submitBtn.attributes("disabled")).toBeUndefined();

    await wrapper.find('[data-testid="payout-method-other-input"]').setValue("Corporate Visa");
    await flushPromises();
    expect(submitBtn.attributes("disabled")).toBeUndefined();

    const accountInput = wrapper.find('[data-testid="payout-account-number-input"]');
    await accountInput.setValue("12");
    await accountInput.trigger("blur");
    await flushPromises();
    expect(wrapper.find('[data-testid="payout-account-number-error"]').text()).toContain("at least 4");
    expect(submitBtn.attributes("disabled")).toBeUndefined();

    await wrapper.find('[data-testid="payout-provider-input"]').setValue("UnionBank");
    await accountInput.setValue("4532-1111-2222-9876");
    await flushPromises();
    expect(submitBtn.attributes("disabled")).toBeUndefined();

    await submitBtn.trigger("click");
    await flushPromises();

    const submitModal = wrapper
      .findAllComponents(ConfirmModal)
      .find((m) => m.props("title") === "Submit Request");
    await submitModal.vm.$emit("confirm");
    await flushPromises();

    expect(submitApiMock).toHaveBeenCalledTimes(1);
    const sentFormData = submitApiMock.mock.calls[0][0];
    expect(sentFormData.get("use_profile_default")).toBe("0");
    expect(sentFormData.get("payout_method")).toBe("Other");
    expect(sentFormData.get("payout_method_other")).toBe("Corporate Visa");
    expect(sentFormData.get("payout_provider")).toBe("UnionBank");
    expect(sentFormData.get("payout_account_number")).toBe("4532-1111-2222-9876");
  });

  it("hydrates payout preference in edit mode without overwriting and sends updated method", async () => {
    const store = usePayoutAccountStore();
    store.accounts = [...savedAccounts];
    store.hasLoaded = true;

    fetchOneMock.mockResolvedValueOnce({
      id: 55,
      status: "revise",
      admin_notes: "Update payout destination",
      user_comment: "Check payout account",
      report_file_path: "reports/rep.pdf",
      report_template_data: { mode: "manual" },
      use_profile_default: false,
      payout_method: "E-wallet",
      payout_account_id: 12,
      payout_channel_type: "ewallet",
      payout_provider: "GCash",
      payout_account_name: "Juan Dela Cruz",
      payout_account_last4: "5678",
      receipts: [
        {
          id: 101,
          vendor_name: "Jollibee",
          transaction_date: "2026-12-01",
          total_amount: 350,
          vat_amount: 37.5,
          vat_classification: "vat",
          expense_category_id: 1,
          event_type: "Client Meeting",
          items: [{ name: "Meal", quantity: 1, price: 350 }],
        },
      ],
    });

    const wrapper = mountForm({ forwardedReceipts: [], id: "55" });
    await flushPromises();
    await flushPromises();

    const methodSelect = wrapper.find('[data-testid="payout-method-select"]');
    const accountSelect = wrapper.find('[data-testid="payout-account-select"]');
    expect(methodSelect.element.value).toBe("E-wallet");
    expect(accountSelect.element.value).toBe("12");

    const submitBtn = wrapper.find("button.btn-cta");
    expect(submitBtn.attributes("disabled")).toBeDefined();

    // Switching to Use Profile Default enables Update & Resubmit
    await methodSelect.setValue("profile_default");
    await flushPromises();
    expect(submitBtn.attributes("disabled")).toBeUndefined();

    await submitBtn.trigger("click");
    await flushPromises();

    const submitModal = wrapper
      .findAllComponents(ConfirmModal)
      .find((m) => m.props("title") === "Submit Request");
    await submitModal.vm.$emit("confirm");
    await flushPromises();

    expect(updateApiMock).toHaveBeenCalledTimes(1);
    const sentFormData = updateApiMock.mock.calls[0][1];
    expect(sentFormData.get("use_profile_default")).toBe("1");
    expect(sentFormData.get("payout_method")).toBe("Bank Transfer");
    expect(sentFormData.get("payout_account_id")).toBe("11");
    expect(sentFormData.get("payout_channel_type")).toBe("bank");
  });

  it("encrypts manual account number with Web Crypto RSA+AES-GCM envelope when server public key is available", async () => {
    const keyPair = await globalThis.crypto.subtle.generateKey(
      { name: "RSA-OAEP", modulusLength: 2048, publicExponent: new Uint8Array([1, 0, 1]), hash: "SHA-256" },
      true,
      ["encrypt", "decrypt"],
    );
    const spki = await globalThis.crypto.subtle.exportKey("spki", keyPair.publicKey);
    const b64 = btoa(String.fromCharCode(...new Uint8Array(spki)));
    const pem = `-----BEGIN PUBLIC KEY-----\n${b64.match(/.{1,64}/g).join("\n")}\n-----END PUBLIC KEY-----`;

    globalThis.fetch = vi.fn(async (url) => {
      if (url === "/api/serms/crypto/key") {
        return { ok: true, status: 200, json: async () => ({ public_key: pem }) };
      }
      return { ok: true, status: 200, json: async () => ({ rates: { PHP: 1 } }) };
    });

    const { appendEncryptedPayoutAccountNumber } = await import("@/utils/payoutFormatters");
    const fd = new FormData();
    await appendEncryptedPayoutAccountNumber(fd, "4532-0011-2233-8899");

    expect(fd.get("payout_account_number")).toBeNull();
    expect(fd.get("payout_account_encrypted_key")).toBeTruthy();
    expect(fd.get("payout_account_iv")).toBeTruthy();
    expect(fd.get("payout_account_ciphertext")).toBeTruthy();
  });
});
