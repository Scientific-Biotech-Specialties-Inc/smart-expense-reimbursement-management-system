<script setup>
import { ref, reactive, computed, onMounted, nextTick } from "vue";
import { useRouter } from "vue-router";
import { useAuthStore } from "@/stores/auth";
import { useCashAdvanceStore } from "@/stores/cashAdvance";
import { usePenaltyHoldGuard } from "@/composables/usePenaltyHoldGuard";
import { useToast } from "@/composables/useToast";
import ConfirmModal from "@/components/base/ConfirmModal.vue";
import CmsContractSelect from "@/components/base/CmsContractSelect.vue";
import PayoutMethodSelector from "@/components/base/PayoutMethodSelector.vue";
import { appendEncryptedPayoutAccountNumber } from "@/utils/payoutFormatters";
import SbsiReportDocumentEditor from "@/components/base/SbsiReportDocumentEditor.vue";
import { useUnsavedChanges } from "@/composables/useUnsavedChanges";
import {
  useRevisionGuard,
  isManualReportTemplate,
  isRevisionStatus,
  serializeFileAttachment,
  serializeTemplateData,
} from "@/composables/useRevisionGuard";
import {
  createDefaultTemplateData,
  validateTemplateData,
} from "@/utils/sbsiReportTemplateUtils";
import { createSbsiReportPdfFile } from "@/utils/sbsiPdfGenerator";
import {
  ArrowLeft,
  Info,
  Send,
} from "lucide-vue-next";

const props = defineProps({
  id: {
    type: [String, Number],
    default: null,
  },
});

const router = useRouter();
const auth = useAuthStore();
const store = useCashAdvanceStore();
const { isPenalized, hasMonetaryHold, isCashAdvanceBlocked: isPenaltyHoldActive, refreshPenaltyHold } = usePenaltyHoldGuard();
const { addToast } = useToast();

const submitting = ref(false);
const attemptedSubmit = ref(false);
const isEditMode = computed(() => !!props.id);
const loadingRequest = ref(isEditMode.value);
const existingStatus = ref("");
const isReviseMode = computed(() => isRevisionStatus(existingStatus.value));

const form = reactive({
  purpose: "",
  contract_id: null,
  client_name: "",
  amount: "",
  expected_disbursement_date: "",
  expected_liquidation_date: "",
  payout_method: "",
  payout_method_other: "",
  payout_provider: "",
  payout_account_number: "",
  use_profile_default: false,
  payout_account_id: null,
  payout_channel_type: null,
  documents: [],
});
const existingAccountLast4 = ref("");
const hydratedPayoutSnapshot = ref(null);
const isPayoutValid = ref(false);
const legacyCashPayoutWarning = ref(false);

const manualReportFile = ref(null);
const isManualMode = ref(false);
const reportTemplateData = ref(
  isEditMode.value
    ? null
    : createDefaultTemplateData("cash-advance", {
        user: auth.user,
        purpose: form.purpose,
        totalAmount: form.amount,
        disbursementDate: form.expected_disbursement_date,
        liquidationDeadline: form.expected_liquidation_date,
      }),
);

function handleEditorModeUpdate(nextMode) {
  const manual = nextMode === "manual";
  isManualMode.value = manual;
  if (!manual) {
    manualReportFile.value = null;
    form.documents = [];
  }
}

function handleReportFileUpdate(file) {
  manualReportFile.value = file;
  form.documents = file ? [file] : [];
  if (file) {
    isManualMode.value = true;
  }
}

function handleTemplatePurposeUpdate(val) {
  if (val !== form.purpose) {
    form.purpose = val;
  }
}

function handleTemplateTotalUpdate(val) {
  const numeric = Number(val) || 0;
  if (numeric !== (Number(form.amount) || 0)) {
    form.amount = numeric > 0 ? numeric : "";
  }
}

function handleTemplateDisbursementUpdate(val) {
  if (val !== form.expected_disbursement_date) {
    form.expected_disbursement_date = val;
  }
}

function handleTemplateLiquidationUpdate(val) {
  if (val !== form.expected_liquidation_date) {
    form.expected_liquidation_date = val;
  }
}

const isTemplateValid = computed(() => validateTemplateData(reportTemplateData.value).valid);
const hasValidAttachment = computed(() =>
  isManualMode.value
    ? Boolean(manualReportFile.value) && form.documents.length > 0
    : isTemplateValid.value,
);

const {
  isRevisionUnchanged,
  captureBaseline: captureRevisionBaseline,
} = useRevisionGuard({
  isRevise: isReviseMode,
  getSnapshot: () => ({
    purpose: form.purpose,
    contract_id: form.contract_id,
    client_name: form.client_name,
    amount:
      form.amount === "" || form.amount === null || form.amount === undefined
        ? ""
        : Number.isFinite(Number(form.amount))
          ? Number(form.amount)
          : String(form.amount),
    expected_disbursement_date: form.expected_disbursement_date,
    expected_liquidation_date: form.expected_liquidation_date,
    payout_method: form.payout_method,
    payout_method_other: form.payout_method_other,
    payout_provider: form.payout_provider,
    payout_account_number: form.payout_account_number,
    use_profile_default: form.use_profile_default,
    payout_account_id: form.payout_account_id ?? null,
    payout_channel_type: form.payout_channel_type ?? null,
    isManualMode: isManualMode.value,
    documents: serializeFileAttachment(form.documents),
    manualReportFile: serializeFileAttachment(manualReportFile.value),
    reportTemplateData: serializeTemplateData(reportTemplateData.value),
  }),
});
const todayDate = computed(() => formatDateInputValue(new Date()));
const liquidationMinDate = computed(() => {
  if (!form.expected_disbursement_date) {
    return todayDate.value;
  }

  const nextDateAfterDisbursement = addDays(
    parseDateInputValue(form.expected_disbursement_date),
    1,
  );
  const minDateAfterDisbursement = formatDateInputValue(
    nextDateAfterDisbursement,
  );

  return minDateAfterDisbursement > todayDate.value
    ? minDateAfterDisbursement
    : todayDate.value;
});

const dateRangeError = computed(() => {
  if (
    form.expected_disbursement_date &&
    form.expected_liquidation_date &&
    form.expected_disbursement_date >= form.expected_liquidation_date
  ) {
    return "Liquidation deadline must be after the disbursement date.";
  }
  return "";
});

const isDirty = computed(() => {
  return (
    form.purpose !== "" ||
    form.amount !== "" ||
    form.expected_disbursement_date !== "" ||
    form.expected_liquidation_date !== "" ||
    form.documents.length > 0
  );
});

const isSubmitted = ref(false);
const showSubmitConfirmModal = ref(false);

const {
  showConfirmModal,
  handleConfirmLeave,
  handleCancelLeave,
  dismissWithConfirm
} = useUnsavedChanges(isDirty, isSubmitted);

function formatDateInputValue(date) {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, "0");
  const day = String(date.getDate()).padStart(2, "0");

  return `${year}-${month}-${day}`;
}

function parseDateInputValue(value) {
  const [year, month, day] = value.split("-").map(Number);

  return new Date(year, month - 1, day);
}

function addDays(date, days) {
  const nextDate = new Date(date);
  nextDate.setDate(nextDate.getDate() + days);

  return nextDate;
}

onMounted(async () => {
  if (!isEditMode.value) {
    await refreshPenaltyHold();
    if (isPenaltyHoldActive.value) {
      addToast({
        message: isPenalized.value
          ? "Submissions are paused due to active unsigned payout strikes. Sign overdue payouts in Penalties first."
          : hasMonetaryHold.value
            ? "Cash Advance requests are paused due to unsettled overdue liquidation charges. Settle your overdue balance in Penalties first."
            : "Submissions are currently paused due to an active penalty hold.",
        type: "error",
      });
      router.replace("/cash-advances");
      return;
    }
  }
  if (isEditMode.value) {
    loadingRequest.value = true;
    let hydrated = false;
    try {
      const data = await store.fetchRequest(props.id);
      if (data) {
        existingStatus.value = data.status || "";
        form.purpose = data.purpose || "";
        form.contract_id = data.contract_id ?? null;
        form.client_name = data.client_name || "";
        form.amount = data.amount ?? "";
        if (data.expected_disbursement_date) {
          form.expected_disbursement_date = new Date(data.expected_disbursement_date).toISOString().split("T")[0];
        }
        if (data.expected_liquidation_date) {
          form.expected_liquidation_date = new Date(data.expected_liquidation_date).toISOString().split("T")[0];
        }
        const isLegacyCash =
          String(data.payout_channel_type || "").toLowerCase() === "cash" ||
          String(data.payout_method || "").toLowerCase() === "cash";
        if (isLegacyCash) {
          legacyCashPayoutWarning.value = true;
          form.use_profile_default = false;
          form.payout_method = "";
          form.payout_method_other = "";
          form.payout_provider = "";
          form.payout_account_number = "";
          existingAccountLast4.value = "";
          form.payout_account_id = null;
          form.payout_channel_type = null;
          hydratedPayoutSnapshot.value = null;
        } else {
          legacyCashPayoutWarning.value = false;
          form.use_profile_default = Boolean(data.use_profile_default);
          form.payout_account_id = data.payout_account_id ?? null;
          form.payout_channel_type = data.payout_channel_type ?? null;
          form.payout_method =
            data.payout_method ||
            (data.payout_channel_type === "ewallet"
              ? "E-wallet"
              : data.payout_channel_type === "bank"
                ? "Bank Transfer"
                : "");
          form.payout_method_other = data.payout_method_other || "";
          form.payout_provider = data.payout_account_id ? "" : (data.payout_provider || "");
          form.payout_account_number = "";
          existingAccountLast4.value = data.payout_account_id ? "" : (data.payout_account_last4 || "");
          hydratedPayoutSnapshot.value = data.payout_account_id
            ? {
                id: Number(data.payout_account_id),
                channel_type: data.payout_channel_type || "bank",
                provider_name: data.payout_provider || "Saved Account",
                account_name: data.payout_account_name || "",
                account_last4: data.payout_account_last4 || "",
                masked_account_number: data.payout_account_last4
                  ? `****${data.payout_account_last4}`
                  : "",
              }
            : null;
        }
        const existingDoc = (() => {
          const doc = data.document;
          if (doc) {
            const rawDocPath = Array.isArray(doc.file_path) ? doc.file_path[0] : doc.file_path;
            const docPathStr = typeof rawDocPath === "string" ? rawDocPath : rawDocPath ? String(rawDocPath) : "";
            return {
              name: doc.file_name || (docPathStr ? docPathStr.split("/").pop() : "document.pdf"),
              isExisting: true,
              file_path: doc.file_path,
            };
          }
          if (data.report_file_path) {
            const rawPath = Array.isArray(data.report_file_path)
              ? data.report_file_path[0]
              : String(data.report_file_path);
            return {
              name: rawPath ? rawPath.split("/").pop() : "document.pdf",
              isExisting: true,
              file_path: rawPath,
            };
          }
          return null;
        })();

        if (
          data.report_template_data &&
          !isManualReportTemplate(data.report_template_data)
        ) {
          reportTemplateData.value = createDefaultTemplateData("cash-advance", {
            user: auth.user,
            purpose: form.purpose,
            totalAmount: form.amount,
            disbursementDate: form.expected_disbursement_date,
            liquidationDeadline: form.expected_liquidation_date,
            existingData: data.report_template_data,
          });
          // Template mode regenerates the PDF on submit; keep manual attachment state empty.
          form.documents = [];
          manualReportFile.value = null;
          isManualMode.value = false;
        } else if (existingDoc) {
          form.documents = [existingDoc];
          reportTemplateData.value = null;
          manualReportFile.value = existingDoc;
          isManualMode.value = true;
        } else if (isManualReportTemplate(data.report_template_data)) {
          form.documents = [];
          reportTemplateData.value = { mode: "manual" };
          manualReportFile.value = null;
          isManualMode.value = true;
        } else {
          reportTemplateData.value = createDefaultTemplateData("cash-advance", {
            user: auth.user,
            purpose: form.purpose,
            totalAmount: form.amount,
            disbursementDate: form.expected_disbursement_date,
            liquidationDeadline: form.expected_liquidation_date,
          });
          form.documents = [];
          manualReportFile.value = null;
          isManualMode.value = false;
        }
        hydrated = true;
      }
    } catch (error) {
      addToast({
        message: "Failed to load cash advance details.",
        type: "error",
      });
      router.push("/cash-advances");
    } finally {
      loadingRequest.value = false;
    }
    if (hydrated) {
      await nextTick();
      await nextTick();
      captureRevisionBaseline();
    }
  }
});

function validateRequestForm() {
  const missing = [];
  if (!String(form.purpose ?? "").trim()) missing.push("Purpose");
  if (!(Number(form.amount) > 0)) missing.push("Amount");
  if (!form.expected_disbursement_date) missing.push("Disbursement Date");
  if (!form.expected_liquidation_date) missing.push("Liquidation Deadline");
  if (!isPayoutValid.value) missing.push("Payout Details");
  if (!hasValidAttachment.value) missing.push("Report Document");
  if (missing.length) {
    addToast({
      message: `Please fill in the required fields: ${missing.join(", ")}.`,
      type: "error",
    });
    return false;
  }

  if (form.purpose.length > 255) {
    addToast({
      message: "Purpose must not exceed 255 characters.",
      type: "error",
    });
    return false;
  }

  const today = todayDate.value;
  if (form.expected_disbursement_date < today) {
    addToast({
      message: "Disbursement date must be today or a future date.",
      type: "error",
    });
    return false;
  }

  if (form.expected_liquidation_date < today) {
    addToast({
      message: "Liquidation Deadline must be today or a future date.",
      type: "error",
    });
    return false;
  }

  if (form.expected_disbursement_date >= form.expected_liquidation_date) {
    addToast({
      message:
        "Disbursement date cannot be greater than or equal to the liquidation date.",
      type: "error",
    });
    return false;
  }

  return true;
}

function promptSubmit() {
  if (submitting.value || isRevisionUnchanged.value) return;
  attemptedSubmit.value = true;
  if (!validateRequestForm()) return;
  showSubmitConfirmModal.value = true;
}

function handleConfirmSubmit() {
  showSubmitConfirmModal.value = false;
  handleRequest();
}

function handleCancelSubmit() {
  showSubmitConfirmModal.value = false;
}

async function handleRequest() {
  if (submitting.value || isRevisionUnchanged.value || !validateRequestForm()) return;

  submitting.value = true;

  const formData = new FormData();
  formData.append("purpose", form.purpose);
  if (isEditMode.value) {
    formData.append("contract_id", form.contract_id ?? "");
    formData.append("client_name", form.client_name ?? "");
  } else if (form.contract_id) {
    formData.append("contract_id", form.contract_id);
    if (form.client_name) {
      formData.append("client_name", form.client_name);
    }
  }
  formData.append("amount", form.amount);
  formData.append(
    "expected_disbursement_date",
    form.expected_disbursement_date,
  );
  formData.append("expected_liquidation_date", form.expected_liquidation_date);
  formData.append("use_profile_default", form.use_profile_default ? "1" : "0");
  formData.append("payout_method", form.payout_method || "");
  if (form.payout_method === "Other") {
    formData.append("payout_method_other", (form.payout_method_other || "").trim());
  }
  if (form.payout_account_id !== null && form.payout_account_id !== "") {
    formData.append("payout_account_id", String(form.payout_account_id));
  } else if (isEditMode.value) {
    formData.append("payout_account_id", "");
  }
  if (form.payout_channel_type) {
    formData.append("payout_channel_type", form.payout_channel_type);
  } else if (isEditMode.value) {
    formData.append("payout_channel_type", "");
  }
  if (!form.use_profile_default && !form.payout_account_id && String(form.payout_provider || "").trim()) {
    formData.append("payout_provider", String(form.payout_provider).trim());
  } else if (isEditMode.value) {
    formData.append("payout_provider", "");
  }

  if (!isManualMode.value) {
    const pdfFile = createSbsiReportPdfFile(reportTemplateData.value);
    formData.append("documents[]", pdfFile);
    formData.append("report_template_data", JSON.stringify(reportTemplateData.value));
  } else {
    form.documents.forEach((file) => {
      if (!file.isExisting) {
        formData.append("documents[]", file);
      }
    });
  }

  try {
    if (!form.use_profile_default && !form.payout_account_id && String(form.payout_account_number || "").trim()) {
      await appendEncryptedPayoutAccountNumber(formData, form.payout_account_number);
    }
    if (isEditMode.value) {
      await store.updateRequest(props.id, formData);
      addToast({
        message: "Cash advance request updated successfully",
        type: "success",
      });
    } else {
      await store.request(formData);
      addToast({
        message: "Cash advance requested successfully",
        type: "success",
      });
    }
    isSubmitted.value = true;
    router.push("/cash-advances");
  } catch (error) {
    addToast({
      message: error.message || "Failed to process request",
      type: "error",
    });
  } finally {
    submitting.value = false;
  }
}

function goBack() {
  dismissWithConfirm(
    () => {
      router.push("/cash-advances");
    },
    { navigates: true },
  );
}
</script>

<template>
  <div class="flex min-h-full flex-col bg-clinical">
    <main class="flex-1 overflow-y-auto">
      <div class="mx-auto flex w-full max-w-5xl flex-col gap-8 p-6">
        <header
          class="flex flex-col gap-4 md:flex-row md:items-end md:justify-between"
        >
          <div class="flex items-start gap-3">
            <button
              class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full border border-slate-200 bg-white text-slate-500 shadow-sm transition-all hover:bg-slate-50 hover:text-primary"
              type="button"
              title="Back to Cash Advances"
              @click="goBack"
            >
              <ArrowLeft class="h-4 w-4" />
            </button>
            <div class="min-w-0">

              <h1
                class="font-heading text-2xl font-bold leading-tight text-slate-800"
              >
                {{ isEditMode ? "Edit Cash Advance Request" : "New Cash Advance Request" }}
              </h1>
              <p class="mt-1 text-sm text-slate-400">
                {{ isEditMode ? "Update your cash advance request details." : "Submit a cash advance request for review and disbursement." }}
              </p>
            </div>
          </div>
        </header>

        <section class="card p-5 md:p-6">
          <form
            id="cashAdvanceForm"
            class="space-y-6"
            @submit.prevent="promptSubmit"
          >
            <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
              <div class="input-wrapper">
                <label class="input-label" for="ca-amount"
                  >Amount Requested <span class="text-danger">*</span></label
                >
                <div class="relative">
                  <span
                    class="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 font-mono text-slate-400"
                    >PHP</span
                  >
                  <input
                    id="ca-amount"
                    v-model="form.amount"
                    class="input !pl-14 text-base"
                    :class="{ 'input-error !border-danger focus:!border-danger': attemptedSubmit && !(Number(form.amount) > 0) }"
                    :aria-invalid="attemptedSubmit && !(Number(form.amount) > 0) || undefined"
                    min="0"
                    placeholder="0.00"
                    type="number"
                  />
                </div>
              </div>

              <div class="input-wrapper">
                <label class="input-label" for="ca-disbursement"
                  >Disbursement Date <span class="text-danger">*</span></label
                >
                <div class="relative">
                  <input
                    id="ca-disbursement"
                    v-model="form.expected_disbursement_date"
                    class="input text-base"
                    :class="{ 'input-error !border-danger focus:!border-danger': attemptedSubmit && !form.expected_disbursement_date }"
                    :aria-invalid="attemptedSubmit && !form.expected_disbursement_date || undefined"
                    :min="todayDate"
                    type="date"
                  />
                </div>
              </div>

              <div class="input-wrapper">
                <label class="input-label" for="ca-due"
                  >Liquidation Deadline
                  <span class="text-danger">*</span></label
                >
                <div class="relative">
                  <input
                    id="ca-due"
                    v-model="form.expected_liquidation_date"
                    class="input text-base"
                    :class="{
                      'input-error !border-danger focus:!border-danger':
                        attemptedSubmit && (!form.expected_liquidation_date || !!dateRangeError),
                    }"
                    :aria-invalid="attemptedSubmit && (!form.expected_liquidation_date || !!dateRangeError) || undefined"
                    :min="liquidationMinDate"
                    type="date"
                  />
                </div>
                <p
                  v-if="dateRangeError"
                  data-testid="ca-date-range-error"
                  class="mt-1 text-xs font-medium text-danger"
                  role="alert"
                >
                  {{ dateRangeError }}
                </p>
              </div>
            </div>

            <div class="input-wrapper">
              <CmsContractSelect
                v-model:contract-id="form.contract_id"
                v-model:client-name="form.client_name"
                :disabled="submitting"
              />
            </div>

            <div class="input-wrapper">
              <label class="input-label" for="ca-purpose"
                >Purpose <span class="text-danger">*</span></label
              >
              <textarea
                id="ca-purpose"
                v-model="form.purpose"
                class="input min-h-[132px] resize-none text-base leading-relaxed"
                :class="{ 'input-error !border-danger focus:!border-danger': attemptedSubmit && !String(form.purpose ?? '').trim() }"
                :aria-invalid="attemptedSubmit && !String(form.purpose ?? '').trim() || undefined"
                placeholder="Describe the purpose of this cash advance request..."
                maxlength="255"
                rows="4"
              />
              <div class="mt-1 flex justify-end">
                <span
                  class="text-xs font-medium text-slate-400"
                  :class="{ 'text-danger': form.purpose.length >= 255 }"
                >
                  {{ form.purpose.length }} / 255
                </span>
              </div>
            </div>

            <PayoutMethodSelector
              v-model:payout-method="form.payout_method"
              v-model:payout-method-other="form.payout_method_other"
              v-model:use-profile-default="form.use_profile_default"
              v-model:payout-account-id="form.payout_account_id"
              v-model:payout-channel-type="form.payout_channel_type"
              v-model:payout-provider="form.payout_provider"
              v-model:payout-account-number="form.payout_account_number"
              :existing-account-last4="existingAccountLast4"
              :hydrated-snapshot="hydratedPayoutSnapshot"
              :is-edit-mode="isEditMode"
              :disabled="submitting"
              :legacy-cash-warning="legacyCashPayoutWarning"
              :show-errors="attemptedSubmit"
              variant="embedded"
              id-prefix="cash-advance"
              @validity-change="isPayoutValid = $event"
            />

            <div class="input-wrapper">
              <label class="input-label"
                >Request Report Document
                <span class="text-danger">*</span></label
              >
              <SbsiReportDocumentEditor
                v-if="!loadingRequest"
                type="cash-advance"
                :model-value="reportTemplateData"
                :report-file="manualReportFile"
                :purpose="form.purpose"
                :show-errors="attemptedSubmit"
                :total-amount="form.amount"
                :disbursement-date="form.expected_disbursement_date"
                :liquidation-deadline="form.expected_liquidation_date"
                :record-id="props.id"
                @update:model-value="reportTemplateData = $event"
                @update:report-file="handleReportFileUpdate"
                @update:mode="handleEditorModeUpdate"
                @update:purpose="handleTemplatePurposeUpdate"
                @update:total-amount="handleTemplateTotalUpdate"
                @update:disbursement-date="handleTemplateDisbursementUpdate"
                @update:liquidation-deadline="handleTemplateLiquidationUpdate"
              />
            </div>
          </form>
        </section>

        <section class="grid grid-cols-1 gap-6 md:grid-cols-2">
          <div class="rounded-lg border border-accent/20 bg-accent-50 p-5">
            <div class="mb-4 flex items-start gap-3">
              <Info class="mt-0.5 h-5 w-5 text-accent" />
              <h3 class="font-heading text-base font-bold text-accent-800">
                Important Information
              </h3>
            </div>
            <ul
              class="list-inside list-disc space-y-2 text-sm leading-relaxed text-accent-800"
            >
              <li>Unused amounts must be returned to the company</li>
            </ul>
          </div>
        </section>

        <footer
          class="flex flex-col items-center justify-end gap-3 border-t border-black/5 pt-6 sm:flex-row"
        >
          <button
            id="submit-advance-btn"
            class="btn btn-primary min-h-[42px] w-full sm:w-fit disabled:opacity-60 disabled:cursor-not-allowed"
            :disabled="submitting || isRevisionUnchanged"
            form="cashAdvanceForm"
            type="submit"
          >
            <span
              v-if="submitting"
              class="h-3.5 w-3.5 rounded-full border-2 border-current border-t-transparent animate-spin"
              aria-hidden="true"
            />
            <Send v-else class="h-4 w-4" />
            {{ submitting ? (isEditMode ? "Updating..." : "Submitting...") : (isEditMode ? "Update Request" : "Submit Request") }}
          </button>
        </footer>
      </div>
    </main>

    <ConfirmModal
      :is-open="showSubmitConfirmModal"
      title="Submit Request"
      message="Are you sure do you want to submit this request?"
      confirm-text="Done"
      cancel-text="Cancel"
      :danger="false"
      :loading="submitting"
      @confirm="handleConfirmSubmit"
      @close="handleCancelSubmit"
    />

    <ConfirmModal
      :is-open="showConfirmModal"
      title="Unsaved Changes"
      message="You have unsaved changes. Are you sure you want to leave? All progress will be lost."
      confirm-text="Leave Page"
      cancel-text="Stay"
      :danger="true"
      @confirm="handleConfirmLeave"
      @close="handleCancelLeave"
    />
  </div>
</template>
