// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach } from "vitest";
import { mount, flushPromises } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import CashAdvanceFormView from "@/views/CashAdvanceFormView.vue";
import ConfirmModal from "@/components/base/ConfirmModal.vue";

const { mockPush, mockRequest, mockUpdateRequest, mockFetchRequest, mockAddToast } = vi.hoisted(() => ({
  mockPush: vi.fn(),
  mockRequest: vi.fn(),
  mockUpdateRequest: vi.fn(),
  mockFetchRequest: vi.fn(),
  mockAddToast: vi.fn(),
}));

vi.mock("vue-router", () => ({
  useRouter: () => ({ push: mockPush }),
}));

vi.mock("@/stores/auth", () => ({
  useAuthStore: () => ({
    user: { id: 7, name: "Juan Dela Cruz", role: "Employee", department: "Operations" },
  }),
}));

vi.mock("@/stores/cashAdvance", () => ({
  useCashAdvanceStore: () => ({
    request: mockRequest,
    updateRequest: mockUpdateRequest,
    fetchRequest: mockFetchRequest,
  }),
}));

vi.mock("@/composables/useToast", () => ({
  useToast: () => ({ addToast: mockAddToast }),
}));

vi.mock("@/composables/useUnsavedChanges", () => ({
  useUnsavedChanges: () => ({
    showConfirmModal: false,
    handleConfirmLeave: vi.fn(),
    handleCancelLeave: vi.fn(),
    dismissWithConfirm: (cb) => cb(),
  }),
}));

function futureDate(days) {
  const d = new Date();
  d.setDate(d.getDate() + days);
  const p = (n) => String(n).padStart(2, "0");
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}

describe("CashAdvanceFormView — Payout Method & Profile Default Selector", () => {
  const savedAccounts = [
    {
      id: 21,
      channel_type: "ewallet",
      provider_name: "GCash",
      account_name: "Juan Dela Cruz",
      account_last4: "4321",
      masked_account_number: "****4321",
      is_default: true,
    },
  ];

  let pinia;

  beforeEach(() => {
    pinia = createPinia();
    setActivePinia(pinia);
    vi.clearAllMocks();
    mockRequest.mockResolvedValue({ id: 88 });

    globalThis.fetch = vi.fn(async (url) => {
      if (url === "/api/serms/profile/payout-accounts") {
        return { ok: true, status: 200, json: async () => ({ data: savedAccounts }) };
      }
      return { ok: true, status: 200, json: async () => ({ rates: { PHP: 1 } }) };
    });
  });

  it("marks the preferred payout method dropdown red only after a failed submit and clears it on selection", async () => {
    globalThis.fetch = vi.fn(async (url) => {
      if (url === "/api/serms/profile/payout-accounts") {
        return { ok: true, status: 200, json: async () => ({ data: [] }) };
      }
      return { ok: true, status: 200, json: async () => ({ rates: { PHP: 1 } }) };
    });

    const wrapper = mount(CashAdvanceFormView, {
      global: {
        plugins: [pinia],
        stubs: { SbsiReportPreviewModal: true },
      },
    });
    await flushPromises();

    const select = wrapper.find('[data-testid="payout-method-select"]');
    expect(select.classes()).not.toContain("input-error");
    expect(select.attributes("aria-invalid")).toBeUndefined();

    await wrapper.find("#cashAdvanceForm").trigger("submit");
    await flushPromises();
    expect(wrapper.find('[data-testid="payout-method-select"]').classes()).toContain("input-error");
    expect(wrapper.find('[data-testid="payout-method-select"]').attributes("aria-invalid")).toBe("true");

    await select.setValue("Bank Transfer");
    await flushPromises();
    expect(wrapper.find('[data-testid="payout-method-select"]').classes()).not.toContain("input-error");
    expect(wrapper.find('[data-testid="payout-method-select"]').attributes("aria-invalid")).toBeUndefined();
  });

  it("renders non-cash payout dropdown, auto-selects Use Profile Default, and appends payout preference to FormData", async () => {
    const wrapper = mount(CashAdvanceFormView, {
      global: {
        plugins: [pinia],
        stubs: { SbsiReportPreviewModal: true },
      },
    });
    await flushPromises();

    const methodSelect = wrapper.find('[data-testid="payout-method-select"]');
    expect(methodSelect.exists()).toBe(true);
    expect(methodSelect.find('option[value="Cash"]').exists()).toBe(false);
    expect(methodSelect.findAll("option").map((o) => o.text())).not.toContain("Cash");
    expect(methodSelect.element.value).toBe("profile_default");
    expect(wrapper.text()).toContain("GCash");
    expect(wrapper.text()).toContain("****4321");

    await wrapper.find("#ca-purpose").setValue("Regional Travel");
    await wrapper.find("#ca-disbursement").setValue(futureDate(2));
    await wrapper.find("#ca-due").setValue(futureDate(7));
    await wrapper.find('[data-testid="breakdown-description-0"]').setValue("Hotel");
    await wrapper.find('[data-testid="breakdown-amount-0"]').setValue("4000");
    await flushPromises();

    const submitBtn = wrapper.find("#submit-advance-btn");
    expect(submitBtn.attributes("disabled")).toBeUndefined();

    await wrapper.find("#cashAdvanceForm").trigger("submit");
    await flushPromises();

    const submitModal = wrapper
      .findAllComponents(ConfirmModal)
      .find((m) => m.props("title") === "Submit Request");
    await submitModal.vm.$emit("confirm");
    await flushPromises();

    expect(mockRequest).toHaveBeenCalledTimes(1);
    const fd = mockRequest.mock.calls[0][0];
    expect(fd.get("use_profile_default")).toBe("1");
    expect(fd.get("payout_method")).toBe("E-wallet");
    expect(fd.get("payout_account_id")).toBe("21");
    expect(fd.get("payout_channel_type")).toBe("ewallet");
    expect(wrapper.find('[data-testid="payout-account-number-input"]').exists()).toBe(false);
    expect(fd.get("payout_account_number")).toBeNull();
  });

  it("hides manual account number for saved account, requires it for manual Visa, and submits provider + account number", async () => {
    const wrapper = mount(CashAdvanceFormView, {
      global: {
        plugins: [pinia],
        stubs: { SbsiReportPreviewModal: true },
      },
    });
    await flushPromises();

    await wrapper.find("#ca-purpose").setValue("Client Field Trip");
    await wrapper.find("#ca-disbursement").setValue(futureDate(2));
    await wrapper.find("#ca-due").setValue(futureDate(7));
    await wrapper.find('[data-testid="breakdown-description-0"]').setValue("Transport");
    await wrapper.find('[data-testid="breakdown-amount-0"]').setValue("2500");

    const methodSelect = wrapper.find('[data-testid="payout-method-select"]');
    const submitBtn = wrapper.find("#submit-advance-btn");

    // Choosing Visa reveals manual account number input; submit stays enabled and
    // a failed submit attempt marks the empty account number red.
    await methodSelect.setValue("Visa");
    await flushPromises();
    expect(wrapper.find('[data-testid="payout-account-number-input"]').exists()).toBe(true);
    expect(submitBtn.attributes("disabled")).toBeUndefined();
    expect(wrapper.find('[data-testid="payout-account-number-input"]').classes()).not.toContain("input-error");

    await wrapper.find("#cashAdvanceForm").trigger("submit");
    await flushPromises();
    expect(wrapper.find('[data-testid="payout-account-number-input"]').classes()).toContain("input-error");

    await wrapper.find('[data-testid="payout-provider-input"]').setValue("BPI Visa");
    await wrapper.find('[data-testid="payout-account-number-input"]').setValue("4111-2222-3333-4444");
    await flushPromises();
    expect(submitBtn.attributes("disabled")).toBeUndefined();

    await wrapper.find("#cashAdvanceForm").trigger("submit");
    await flushPromises();
    const submitModal = wrapper
      .findAllComponents(ConfirmModal)
      .find((m) => m.props("title") === "Submit Request");
    await submitModal.vm.$emit("confirm");
    await flushPromises();

    expect(mockRequest).toHaveBeenCalledTimes(1);
    const fd = mockRequest.mock.calls[0][0];
    expect(fd.get("use_profile_default")).toBe("0");
    expect(fd.get("payout_method")).toBe("Visa");
    expect(fd.get("payout_provider")).toBe("BPI Visa");
    expect(fd.get("payout_account_number")).toBe("4111-2222-3333-4444");
  });
});
