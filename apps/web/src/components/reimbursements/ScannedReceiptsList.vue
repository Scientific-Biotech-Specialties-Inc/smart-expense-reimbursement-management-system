<script setup>
import {
  MapPin,
  ChevronDown,
  X,
  PlusCircle,
} from "lucide-vue-next";
import {
  DISCOUNT_TYPE_OPTIONS,
  itemsGrossAmount,
  isReceiptFieldMissing,
  cleanName,
  formatTinValue,
} from "@/utils/receiptUtils";
import { truncateDecimal } from "@/utils/formatters";
import { REIMBURSEMENT_EVENT_TYPES } from "@/utils/constants";
import CurrencySelect from "@/components/base/CurrencySelect.vue";
import ReceiptImagePreview from "@/components/base/ReceiptImagePreview.vue";
import {
  useCurrencyRates,
  useReceiptCurrencyWatcher,
  resolveReceiptExchangeRate,
} from "@/composables/useCurrencyRates";

const props = defineProps({
  receipts: {
    type: Array,
    required: true,
  },
  categories: {
    type: Array,
    default: () => [],
  },
  allowRemove: {
    type: Boolean,
    default: true,
  },
  requireEventType: {
    type: Boolean,
    default: true,
  },
  disabled: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits(["remove-receipt"]);

const { isForeignCurrency, formatPhpConversionLabel } = useCurrencyRates();
useReceiptCurrencyWatcher(() => props.receipts);

function getPhpConversionLabel(receipt) {
  if (!receipt || !isForeignCurrency(receipt.currency)) return "";
  return formatPhpConversionLabel(
    receipt.amount ?? receipt.total_amount ?? receipt.ocrData?.amount ?? 0,
    receipt.currency,
    resolveReceiptExchangeRate(receipt),
  );
}

function isReceiptBusy(receipt) {
  return Boolean(
    receipt?.isUploading ||
      receipt?.isProcessing ||
      receipt?.ocrStatus === "processing",
  );
}

function getCategoryOptions() {
  return props.categories;
}

function isTransportCategory(receipt) {
  const category = props.categories.find(
    (cat) => String(cat.id) === String(receipt.categoryId),
  );
  return /transport/i.test(category?.name || receipt.category || "");
}

function syncCategoryName(receipt) {
  const category = props.categories.find(
    (cat) => String(cat.id) === String(receipt.categoryId),
  );
  receipt.category = category?.name || "";
  if (receipt.ocrData) {
    receipt.ocrData.expense_category_id = receipt.categoryId;
  }
}

function handleTinInput(receipt) {
  receipt.tin = formatTinValue(receipt.tin);
  if (receipt.ocrData) {
    receipt.ocrData.tin = receipt.tin;
  }
}

function handleTinBlur(receipt) {
  receipt.tin = formatTinValue(receipt.tin, { padLastBlock: true });
  if (receipt.ocrData) {
    receipt.ocrData.tin = receipt.tin;
  }
}

function syncOcrData(receipt) {
  if (receipt.ocrData) {
    receipt.ocrData.vendor = receipt.merchantName;
    receipt.ocrData.date = receipt.date;
    receipt.ocrData.invoiceNumber = receipt.invoiceNumber;
    receipt.ocrData.tin = receipt.tin;
    receipt.ocrData.location = receipt.location;
    receipt.ocrData.amount = receipt.amount;
    receipt.ocrData.subtotal = receipt.subtotal;
    receipt.ocrData.vat = receipt.tax;
    receipt.ocrData.discount_amount = receipt.discountAmount;
    receipt.ocrData.discount_type = receipt.discountType;
    receipt.ocrData.expense_category_id = receipt.categoryId;
    receipt.ocrData.event_type = receipt.eventType;
    receipt.ocrData.notes = receipt.notes || "";
  }
}

function handleSubtotalChange(receipt) {
  syncOcrData(receipt);
}

function handleTaxChange(receipt) {
  syncOcrData(receipt);
}

function handleDiscountTypeChange(receipt) {
  if (!receipt.discountType || receipt.discountType === "none") {
    receipt.discountType = "none";
    receipt.discountAmount = "0.00";
  }
  if ((receipt.items || []).length > 0) {
    recalculateFromItems(receipt);
  } else {
    syncOcrData(receipt);
  }
}

function handleDiscountAmountInput(receipt, event) {
  const rawValue = event?.target?.value ?? receipt.discountAmount;
  const truncated = truncateDecimal(rawValue, 2);
  receipt.discountAmount = truncated;
  if (event?.target && event.target.value !== truncated) {
    event.target.value = truncated;
  }
  if (Number(receipt.discountAmount) > 0 && (!receipt.discountType || receipt.discountType === "none")) {
    receipt.discountType = "other";
  }
  if ((receipt.items || []).length > 0) {
    recalculateFromItems(receipt);
  } else {
    syncOcrData(receipt);
  }
}

function handleAmountInput(receipt, event) {
  const rawValue = event?.target?.value ?? receipt.amount;
  const truncated = truncateDecimal(rawValue, 2);
  receipt.amount = truncated;
  if (event?.target && event.target.value !== truncated) {
    event.target.value = truncated;
  }
  handleAmountChange(receipt);
}

function handleAmountBlur(receipt, event) {
  if (receipt.amount !== null && receipt.amount !== undefined && receipt.amount !== "") {
    let str = String(receipt.amount);
    if (str.endsWith(".")) {
      str = str.slice(0, -1);
    }
    const truncated = truncateDecimal(str, 2);
    receipt.amount = truncated;
    if (event?.target && event.target.value !== truncated) {
      event.target.value = truncated;
    }
    syncOcrData(receipt);
  }
}

function handleAmountChange(receipt) {
  if (receipt.amount !== null && receipt.amount !== undefined && receipt.amount !== "") {
    receipt.amount = truncateDecimal(receipt.amount, 2);
  }
  if (receipt.vatClassification === 'non-vat') {
    receipt.tax = "0.00";
    if (!receipt.subtotal || receipt.subtotal === "" || Number(receipt.subtotal) <= 0) {
      receipt.subtotal = receipt.amount ? Number(receipt.amount).toFixed(2) : "";
    }
  }
  syncOcrData(receipt);
}

function handleVatClassChange(receipt) {
  if (receipt.vatClassification === 'non-vat') {
    receipt.tax = "0.00";
    if (!receipt.subtotal || receipt.subtotal === "" || Number(receipt.subtotal) <= 0) {
      receipt.subtotal = receipt.amount ? Number(receipt.amount).toFixed(2) : "";
    }
  }
  syncOcrData(receipt);
}

function addReceiptItem(receipt) {
  if (!receipt.items) {
    receipt.items = [];
  }
  receipt.items.push({ name: "New Item", qty: 1, price: 0 });
}

function recalculateFromItems(receipt) {
  const itemsSum = itemsGrossAmount(receipt.items || []);
  const discountVal = (!receipt.discountType || receipt.discountType === "none")
    ? 0
    : (Number(receipt.discountAmount) || 0);
  const newTotal = Math.max(0, itemsSum - discountVal);
  receipt.amount = newTotal > 0 ? newTotal.toFixed(2) : (itemsSum > 0 ? "0.00" : "");
  if (receipt.vatClassification === 'non-vat') {
    receipt.tax = "0.00";
    if (!receipt.subtotal || receipt.subtotal === "" || Number(receipt.subtotal) <= 0) {
      receipt.subtotal = receipt.amount;
    }
  }
  syncOcrData(receipt);
}

function removeReceiptItem(receipt, index) {
  receipt.items.splice(index, 1);
  recalculateFromItems(receipt);
}
</script>

<template>
  <section class="card p-4 sm:p-6">
    <div class="flex items-center justify-between mb-4 sm:mb-5">
      <h2
        class="text-lg font-bold text-primary"
      >
        Scanned Receipts
      </h2>
    </div>
    <!-- One block per receipt -->
    <div class="flex flex-col gap-6 sm:gap-8">
      <div
        v-for="(receipt, idx) in receipts"
        :key="receipt.id"
        class="border border-accent/15 rounded-xl p-4 sm:p-6 bg-accent-50/20 min-w-0"
      >
        <!-- Receipt number badge -->
        <div class="flex items-center gap-2 mb-4 min-w-0">
          <span
            class="w-6 h-6 shrink-0 rounded-full bg-primary text-white text-[11px] font-bold flex items-center justify-center"
            >{{ idx + 1 }}</span
          >
          <span
            class="text-xs font-bold text-primary truncate min-w-0"
            >{{ cleanName(receipt.fileName) }}</span
          >
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 lg:gap-8">
          <!-- Left: Image Preview -->
          <div class="lg:col-span-4">
            <ReceiptImagePreview
              :src="receipt.thumbnail || receipt.preview || receipt.filePath || receipt.file_url"
              :images="receipt.images"
              :file-name="receipt.fileName || receipt.name"
              :file-type="receipt.fileType"
              :is-uploading="Boolean(receipt.isUploading)"
              :is-processing="Boolean(receipt.isProcessing || receipt.ocrStatus === 'processing')"
              :allow-remove="allowRemove"
              :disabled="disabled"
              :show-badge="false"
              :receipt="receipt"
              @remove="$emit('remove-receipt', $event)"
            />
          </div>

          <!-- Right: Extracted Fields -->
          <div
            class="lg:col-span-8 min-w-0"
            :class="isReceiptBusy(receipt) ? 'cursor-not-allowed' : ''"
          >
            <fieldset
              data-testid="receipt-fields-fieldset"
              :disabled="disabled || isReceiptBusy(receipt)"
              :inert="isReceiptBusy(receipt) ? '' : undefined"
              class="flex flex-col gap-4 min-w-0 border-0 p-0 m-0"
              :class="isReceiptBusy(receipt) ? 'pointer-events-none select-none' : ''"
            >
            <!-- Row 1: Invoice + Date -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <div class="input-wrapper">
                <label class="input-label">Invoice Number <span class="text-danger">*</span></label>
                <input
                  class="input disabled:opacity-50 disabled:cursor-not-allowed"
                  :class="{
                    'cursor-not-allowed bg-slate-100 text-slate-500': disabled,
                    'input-error !border-danger focus:!border-danger': isReceiptFieldMissing(receipt, 'invoiceNumber'),
                  }"
                  type="text"
                  v-model="receipt.invoiceNumber"
                  :disabled="disabled || isReceiptBusy(receipt)"
                  @input="syncOcrData(receipt)"
                />
                <span v-if="isReceiptFieldMissing(receipt, 'invoiceNumber')" class="text-[10px] text-danger font-medium mt-0.5">
                  Invoice number is required
                </span>
              </div>
              <div class="input-wrapper">
                <label class="input-label">Date <span class="text-danger">*</span></label>
                <div class="relative">
                  <input
                    class="input disabled:opacity-50 disabled:cursor-not-allowed"
                    :class="{
                      'cursor-not-allowed bg-slate-100 text-slate-500': disabled,
                      'input-error !border-danger focus:!border-danger': isReceiptFieldMissing(receipt, 'date'),
                    }"
                    type="date"
                    v-model="receipt.date"
                    :disabled="disabled || isReceiptBusy(receipt)"
                    @input="syncOcrData(receipt)"
                  />
                </div>
                <span v-if="isReceiptFieldMissing(receipt, 'date')" class="text-[10px] text-danger font-medium mt-0.5">
                  Date is required
                </span>
              </div>
            </div>

            <!-- Merchant -->
            <div class="input-wrapper">
              <div class="flex items-center justify-between">
                <label class="input-label">TIN Number <span class="text-danger">*</span></label>
              </div>
              <input
                class="input disabled:opacity-50 disabled:cursor-not-allowed"
                :class="{
                  'cursor-not-allowed bg-slate-100 text-slate-500': disabled,
                  'input-error !border-danger focus:!border-danger': isReceiptFieldMissing(receipt, 'tin'),
                }"
                type="text"
                v-model="receipt.tin"
                inputmode="numeric"
                maxlength="15"
                placeholder="000-000-000-000"
                :disabled="disabled || isReceiptBusy(receipt)"
                @input="handleTinInput(receipt)"
                @blur="handleTinBlur(receipt)"
              />
              <span v-if="isReceiptFieldMissing(receipt, 'tin')" class="text-[10px] text-danger font-medium mt-0.5">
                TIN number is required
              </span>
            </div>

            <div class="input-wrapper">
              <label class="input-label">Merchant Name <span class="text-danger">*</span></label>
              <input
                class="input disabled:opacity-50 disabled:cursor-not-allowed"
                :class="{
                  'cursor-not-allowed bg-slate-100 text-slate-500': disabled,
                  'input-error !border-danger focus:!border-danger': isReceiptFieldMissing(receipt, 'merchantName'),
                }"
                type="text"
                v-model="receipt.merchantName"
                :disabled="disabled || isReceiptBusy(receipt)"
                @input="syncOcrData(receipt)"
              />
              <span v-if="isReceiptFieldMissing(receipt, 'merchantName')" class="text-[10px] text-danger font-medium mt-0.5">
                Merchant name is required
              </span>
            </div>

            <!-- Location -->
            <div class="input-wrapper">
              <label class="input-label">Location <span class="text-danger">*</span></label>
              <div class="relative">
                <input
                  class="input pr-10 disabled:opacity-50 disabled:cursor-not-allowed"
                  :class="{
                    'cursor-not-allowed bg-slate-100 text-slate-500': disabled,
                    'input-error !border-danger focus:!border-danger': isReceiptFieldMissing(receipt, 'location'),
                  }"
                  type="text"
                  v-model="receipt.location"
                  placeholder="Enter location..."
                  :disabled="disabled || isReceiptBusy(receipt)"
                  @input="syncOcrData(receipt)"
                />
                <MapPin
                  class="w-4 h-4 absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none"
                />
              </div>
              <span v-if="isReceiptFieldMissing(receipt, 'location')" class="text-[10px] text-danger font-medium mt-0.5">
                Location is required
              </span>
            </div>

            <!-- Category & Type of Event (2-column layout to save space) -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
              <!-- Category with AI badge -->
              <div class="input-wrapper">
                <label class="input-label"
                  >Category (AI Auto-Detected) <span class="text-danger">*</span></label
                >
                <div class="flex gap-2">
                  <div class="relative flex-1">
                    <select
                      class="input appearance-none cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
                      :class="{
                        'cursor-not-allowed bg-slate-100 text-slate-500': disabled,
                        'input-error !border-danger focus:!border-danger': isReceiptFieldMissing(receipt, 'categoryId'),
                      }"
                      v-model="receipt.categoryId"
                      :disabled="disabled || isReceiptBusy(receipt)"
                      @change="syncCategoryName(receipt)"
                    >
                      <option value="" disabled>Select category</option>
                      <option
                        v-for="cat in getCategoryOptions()"
                        :key="cat.id"
                        :value="Number(cat.id)"
                      >
                        {{ cat.name }}
                      </option>
                    </select>
                    <ChevronDown
                      class="w-4 h-4 absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none"
                    />
                  </div>
                </div>
                <span v-if="isReceiptFieldMissing(receipt, 'categoryId')" class="text-[10px] text-danger font-medium mt-0.5">
                  Category is required
                </span>
              </div>

              <!-- Type of Event -->
              <div class="input-wrapper">
                <label class="input-label"
                  >Type of Event <span v-if="requireEventType" class="text-danger">*</span></label
                >
                <div class="relative">
                  <select
                    data-testid="receipt-event-type-select"
                    class="input appearance-none cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
                    :class="{
                      'cursor-not-allowed bg-slate-100 text-slate-500': disabled,
                      'input-error !border-danger focus:!border-danger': requireEventType && isReceiptFieldMissing(receipt, 'eventType'),
                    }"
                    v-model="receipt.eventType"
                    :disabled="disabled || isReceiptBusy(receipt)"
                    @change="syncOcrData(receipt)"
                  >
                    <option value="" :disabled="requireEventType">Select type of event</option>
                    <option
                      v-for="eventType in REIMBURSEMENT_EVENT_TYPES"
                      :key="eventType"
                      :value="eventType"
                    >
                      {{ eventType }}
                    </option>
                  </select>
                  <ChevronDown
                    class="w-4 h-4 absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none"
                  />
                </div>
                <span v-if="requireEventType && isReceiptFieldMissing(receipt, 'eventType')" class="text-[10px] text-danger font-medium mt-0.5">
                  Type of event is required
                </span>
              </div>
            </div>

            <!-- Order Items -->
            <div class="input-wrapper">
              <label class="input-label"
                >Order Items
                <span
                  v-if="isTransportCategory(receipt)"
                  class="text-slate-400 font-normal"
                  >(optional)</span
                >
                <span v-else class="text-danger">*</span></label
              >
              <div
                class="border border-slate-100 rounded-lg overflow-x-auto shadow-sm bg-white"
              >
                <table class="w-full min-w-[420px] sm:min-w-0 text-left border-collapse table-fixed">
                  <thead
                    class="bg-slate-50 text-[11px] text-slate-500 uppercase"
                  >
                    <tr>
                      <th class="px-4 py-2.5 font-bold" style="width: 45%">Items</th>
                      <th class="px-4 py-2.5 font-bold text-center" style="width: 18%">
                        Qty
                      </th>
                      <th class="px-4 py-2.5 font-bold text-right" style="width: 25%">
                        Price
                      </th>
                      <th v-if="!disabled" style="width: 12%"></th>
                    </tr>
                  </thead>
                  <tbody class="text-sm divide-y divide-slate-50">
                    <tr
                      v-if="
                        isTransportCategory(receipt) &&
                        !(receipt.items || []).length
                      "
                    >
                      <td
                        :colspan="disabled ? 3 : 4"
                        class="px-4 py-3 text-xs text-slate-500"
                      >
                        No line items — normal for transport receipts (taxi, Grab, tolls).
                      </td>
                    </tr>
                    <tr
                      v-for="(item, itemIdx) in (receipt.items || [])"
                      :key="itemIdx"
                    >
                      <td class="px-4 py-2">
                        <input
                          type="text"
                          class="input !py-1 !text-sm disabled:opacity-50 disabled:cursor-not-allowed"
                          :class="{ 'cursor-not-allowed bg-slate-100 text-slate-500': disabled }"
                          v-model="item.name"
                          :disabled="disabled || isReceiptBusy(receipt)"
                        />
                      </td>
                      <td class="px-2 py-2">
                        <input
                          type="number"
                          class="input !py-1 !text-sm text-center min-w-[60px] disabled:opacity-50 disabled:cursor-not-allowed"
                          :class="{ 'cursor-not-allowed bg-slate-100 text-slate-500': disabled }"
                          v-model="item.qty"
                          :disabled="disabled || isReceiptBusy(receipt)"
                        />
                      </td>
                      <td class="px-4 py-2">
                        <input
                          type="number"
                          class="input !py-1 !text-sm text-right text-primary font-bold disabled:opacity-50 disabled:cursor-not-allowed"
                          :class="{ 'cursor-not-allowed bg-slate-100 text-slate-500': disabled }"
                          v-model.number="item.price"
                          :disabled="disabled || isReceiptBusy(receipt)"
                          @input="recalculateFromItems(receipt)"
                        />
                      </td>
                      <td v-if="!disabled" class="py-2 text-center">
                        <button
                          class="text-slate-400 hover:text-danger transition-colors p-1 disabled:opacity-50 disabled:cursor-not-allowed"
                          :disabled="disabled || isReceiptBusy(receipt)"
                          @click="removeReceiptItem(receipt, itemIdx)"
                        >
                          <X class="w-4 h-4" />
                        </button>
                      </td>
                    </tr>
                  </tbody>
                </table>
                <div
                  v-if="!disabled"
                  class="px-4 py-2 bg-slate-50/50 border-t border-slate-50"
                >
                  <button
                    class="text-xs font-bold text-accent flex items-center gap-1 hover:text-accent-600 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
                    :disabled="disabled || isReceiptBusy(receipt)"
                    @click="addReceiptItem(receipt)"
                  >
                    <PlusCircle class="w-3.5 h-3.5" /> Add Item
                  </button>
                </div>
              </div>
            </div>

            <!-- Financials for this receipt -->
            <div
              class="flex flex-col gap-4 pt-2 border-t border-slate-100"
            >
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 items-end">
                <div class="input-wrapper">
                  <label class="input-label">Currency</label>
                  <CurrencySelect
                    v-model="receipt.currency"
                    :disabled="disabled || isReceiptBusy(receipt)"
                    select-class="!bg-white"
                  />
                </div>
                <div class="input-wrapper">
                  <label class="input-label">VAT Classification <span class="text-danger">*</span></label>
                  <div class="relative">
                    <select
                      class="input !bg-white appearance-none cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
                      :class="{ 'cursor-not-allowed bg-slate-100 text-slate-500': disabled }"
                      v-model="receipt.vatClassification"
                      :disabled="disabled || isReceiptBusy(receipt)"
                      @change="handleVatClassChange(receipt)"
                    >
                      <option value="vat">VAT</option>
                      <option value="non-vat">NON-VAT</option>
                    </select>
                    <ChevronDown class="w-4 h-4 absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none" />
                  </div>
                </div>
              </div>
              <div
                v-if="isForeignCurrency(receipt.currency)"
                data-testid="receipt-php-conversion-badge"
                class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-600"
              >
                <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">
                  PHP Equivalent (System Rate)
                </span>
                <span class="font-semibold text-primary">
                  {{ getPhpConversionLabel(receipt) }}
                </span>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 items-end">
                <div class="input-wrapper">
                  <label class="input-label">Discount Type</label>
                  <div class="relative">
                    <select
                      data-testid="receipt-discount-type-select"
                      class="input !bg-white appearance-none cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
                      :class="{ 'cursor-not-allowed bg-slate-100 text-slate-500': disabled }"
                      v-model="receipt.discountType"
                      :disabled="disabled || isReceiptBusy(receipt)"
                      @change="handleDiscountTypeChange(receipt)"
                    >
                      <option
                        v-for="opt in DISCOUNT_TYPE_OPTIONS"
                        :key="opt.value"
                        :value="opt.value"
                      >
                        {{ opt.label }}
                      </option>
                    </select>
                    <ChevronDown class="w-4 h-4 absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none" />
                  </div>
                </div>
                <div class="input-wrapper">
                  <label class="input-label">Discount Amount</label>
                  <input
                    data-testid="receipt-discount-amount-input"
                    class="input !bg-white disabled:opacity-50 disabled:cursor-not-allowed"
                    :class="{ 'cursor-not-allowed bg-slate-100 text-slate-500': disabled || !receipt.discountType || receipt.discountType === 'none' }"
                    type="number"
                    step="0.01"
                    min="0"
                    placeholder="0.00"
                    v-model="receipt.discountAmount"
                    :disabled="disabled || !receipt.discountType || receipt.discountType === 'none' || isReceiptBusy(receipt)"
                    @input="handleDiscountAmountInput(receipt, $event)"
                  />
                </div>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 items-end">
                <div class="input-wrapper">
                  <label class="input-label">Subtotal <span class="text-danger">*</span></label>
                  <input
                    class="input !bg-white disabled:opacity-50 disabled:cursor-not-allowed"
                    :class="{
                      'cursor-not-allowed bg-slate-100 text-slate-500': disabled,
                      'input-error !border-danger focus:!border-danger': isReceiptFieldMissing(receipt, 'subtotal'),
                    }"
                    type="number"
                    step="0.01"
                    min="0"
                    v-model="receipt.subtotal"
                    :disabled="disabled || isReceiptBusy(receipt)"
                    @input="handleSubtotalChange(receipt)"
                  />
                  <span v-if="isReceiptFieldMissing(receipt, 'subtotal')" class="text-[10px] text-danger font-medium mt-0.5">
                    Subtotal is required
                  </span>
                </div>
                <div class="input-wrapper">
                  <label class="input-label">Tax (VAT 12%) <span class="text-danger">*</span></label>
                  <input
                    class="input !bg-white disabled:opacity-50 disabled:cursor-not-allowed"
                    :class="{ 'cursor-not-allowed bg-slate-100 text-slate-500': disabled }"
                    type="number"
                    step="0.01"
                    min="0"
                    v-model="receipt.tax"
                    :disabled="disabled || receipt.vatClassification === 'non-vat' || isReceiptBusy(receipt)"
                    @input="handleTaxChange(receipt)"
                  />
                </div>
                <div class="input-wrapper">
                  <label class="input-label text-accent">Total <span class="text-danger">*</span></label>
                  <input
                    type="number"
                    step="0.01"
                    min="0"
                    class="input !bg-white text-lg font-bold text-accent text-right disabled:opacity-50 disabled:cursor-not-allowed"
                    :class="{
                      'cursor-not-allowed !bg-slate-100 !text-slate-500': disabled,
                      'input-error !border-danger focus:!border-danger': isReceiptFieldMissing(receipt, 'amount'),
                    }"
                    v-model="receipt.amount"
                    :disabled="disabled || isReceiptBusy(receipt)"
                    @input="handleAmountInput(receipt, $event)"
                    @blur="handleAmountBlur(receipt, $event)"
                  />
                  <span v-if="isReceiptFieldMissing(receipt, 'amount')" class="text-[10px] text-danger font-medium mt-0.5">
                    Total amount is required
                  </span>
                </div>
              </div>
            </div>

            <!-- Per-receipt Notes -->
            <div class="input-wrapper pt-2 border-t border-slate-100">
              <label class="input-label">Notes</label>
              <textarea
                data-testid="receipt-notes-input"
                rows="2"
                class="input !bg-white resize-y min-h-[68px] disabled:opacity-50 disabled:cursor-not-allowed"
                :class="{ 'cursor-not-allowed bg-slate-100 text-slate-500': disabled }"
                placeholder="Add optional notes or remarks for this receipt..."
                v-model="receipt.notes"
                :disabled="disabled || isReceiptBusy(receipt)"
                @input="syncOcrData(receipt)"
              />
            </div>
            </fieldset>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>
