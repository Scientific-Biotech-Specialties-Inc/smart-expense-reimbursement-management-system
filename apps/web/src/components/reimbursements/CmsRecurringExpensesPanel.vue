<script setup>
import { computed, onMounted, reactive, ref, watch } from "vue";
import { useCmsStore } from "@/stores/cms";
import { useToast } from "@/composables/useToast";
import { formatDate, formatPeso } from "@/utils/formatters";
import ActionDropdownMenu from "@/components/base/ActionDropdownMenu.vue";
import BaseButton from "@/components/base/BaseButton.vue";
import BaseModal from "@/components/base/BaseModal.vue";
import BasePagination from "@/components/base/BasePagination.vue";
import BaseUtilityToolbar from "@/components/base/BaseUtilityToolbar.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";
import { Eye, RefreshCw, Send, X } from "lucide-vue-next";

const cmsStore = useCmsStore();
const { addToast } = useToast();

const searchQuery = ref("");
const statusFilter = ref("All");
const currentPage = ref(1);
const pageSize = 10;

const viewingCandidate = ref(null);
const activeCandidate = ref(null);
const forwarding = ref(false);

const forwardForm = reactive({
  service_description: "",
  category: "Service Agreement",
  region: "Luzon",
});

const statusOptions = ["All", "Not Forwarded", "Forwarded"];

const filteredVendors = computed(() => {
  const query = searchQuery.value.trim().toLowerCase();
  return cmsStore.recurringVendors.filter((vendor) => {
    const isForwarded = Boolean(vendor.forwarded_request);
    if (statusFilter.value === "Forwarded" && !isForwarded) return false;
    if (statusFilter.value === "Not Forwarded" && isForwarded) return false;

    if (!query) return true;
    const haystack = [
      vendor.vendor_name,
      vendor.tin_number,
      vendor.forwarded_request?.contract_code,
    ]
      .filter(Boolean)
      .join(" ")
      .toLowerCase();
    return haystack.includes(query);
  });
});

const paginatedVendors = computed(() => {
  const start = (currentPage.value - 1) * pageSize;
  return filteredVendors.value.slice(start, start + pageSize);
});

watch([searchQuery, statusFilter], () => {
  currentPage.value = 1;
});

function getExpenseItems(candidate) {
  if (!candidate) return [];
  if (Array.isArray(candidate.expense_items) && candidate.expense_items.length > 0) {
    return candidate.expense_items;
  }
  const summary = candidate.forwarded_request?.supporting_expense_summary;
  if (typeof summary === "string" && summary.trim().startsWith("{")) {
    try {
      const parsed = JSON.parse(summary);
      if (Array.isArray(parsed?.expense_items)) {
        return parsed.expense_items;
      }
    } catch {
      return [];
    }
  }
  return [];
}

function getRowActions(vendor) {
  return [
    {
      label: "View",
      icon: Eye,
      visible: true,
      handler: () => openViewModal(vendor),
    },
    {
      label: "Forward to CMS",
      icon: Send,
      visible: !vendor.forwarded_request,
      handler: () => openForwardModal(vendor),
    },
  ];
}

function openViewModal(candidate) {
  viewingCandidate.value = candidate;
}

function closeViewModal() {
  viewingCandidate.value = null;
}

function openForwardModal(candidate) {
  viewingCandidate.value = null;
  activeCandidate.value = candidate;
  forwardForm.service_description = `Recurring ${candidate.default_category || "service"} purchases (${candidate.occurrence_count}x in SERMS)`;
  forwardForm.category = candidate.default_category || "Service Agreement";
  forwardForm.region = "Luzon";
}

function closeForwardModal() {
  activeCandidate.value = null;
}

async function submitForward() {
  if (!activeCandidate.value || forwarding.value) return;
  forwarding.value = true;
  try {
    const c = activeCandidate.value;
    const created = await cmsStore.forwardContractRequest({
      vendor_name: c.vendor_name,
      tin_number: c.tin_number || null,
      service_description: forwardForm.service_description.trim(),
      category: forwardForm.category.trim(),
      region: forwardForm.region.trim() || null,
      occurrence_count: c.occurrence_count,
      total_spend: c.total_spend,
      period_start: c.period_start,
      period_end: c.period_end,
      source_reference_id: c.source_reference_id,
      expense_items: c.expense_items,
    });
    addToast({
      message: `Forwarded to CMS as Contract Request ${created?.contract_code || ""}`.trim(),
      type: "success",
    });
    closeForwardModal();
  } catch (err) {
    addToast({
      message: err?.message || "Failed to forward contract request to CMS.",
      type: "error",
    });
  } finally {
    forwarding.value = false;
  }
}

onMounted(() => {
  cmsStore.fetchRecurringExpenses().catch((err) => {
    addToast({ message: err?.message || "Failed to load recurring vendors.", type: "error" });
  });
});
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
      <BaseUtilityToolbar
        v-model:search="searchQuery"
        v-model:status-value="statusFilter"
        :statuses="statusOptions"
        search-placeholder="Search vendor, TIN, or contract code..."
      />
      <BaseButton
        variant="outline"
        size="sm"
        type="button"
        class="shrink-0 self-start sm:self-auto"
        :disabled="cmsStore.loadingRecurring"
        @click="cmsStore.fetchRecurringExpenses()"
      >
        <RefreshCw class="h-3.5 w-3.5" :class="{ 'animate-spin': cmsStore.loadingRecurring }" />
        <span>Refresh</span>
      </BaseButton>
    </div>

    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
      <div
        class="flex flex-col gap-1 border-b border-slate-200 bg-white px-5 py-4 sm:flex-row sm:items-center sm:justify-between"
      >
        <div>
          <h2 class="font-heading text-base font-bold leading-tight text-slate-800">
            Recurring Vendor Purchases
          </h2>
          <p class="mt-0.5 text-xs text-slate-500">
            Vendors with 3 or more non-rejected reimbursements in the past 12 months.
          </p>
        </div>
        <span class="text-xs font-medium text-slate-400 tabular-nums">
          <template v-if="cmsStore.loadingRecurring">Loading...</template>
          <template v-else>Showing {{ filteredVendors.length }} records</template>
        </span>
      </div>

      <div v-if="cmsStore.loadingRecurring" class="py-12 text-center text-sm text-slate-400">
        Scanning recurring vendor purchases...
      </div>

      <div
        v-else-if="filteredVendors.length === 0"
        class="py-12 text-center text-sm text-slate-400"
      >
        <template v-if="cmsStore.recurringVendors.length === 0">
          No recurring vendor purchase patterns detected yet (minimum 3 claims per vendor in 12 months).
        </template>
        <template v-else>
          No recurring vendors match your current search or filter.
        </template>
      </div>

      <div v-else class="overflow-x-auto">
        <table class="w-full min-w-[680px] border-collapse text-left">
          <thead>
            <tr class="border-b border-slate-200 bg-slate-50 text-xs font-semibold text-slate-500">
              <th class="px-5 py-3.5 text-left">Vendor</th>
              <th class="px-5 py-3.5 text-right">Occurrences</th>
              <th class="px-5 py-3.5 text-right">Total Spend</th>
              <th class="px-5 py-3.5 text-left">CMS Status</th>
              <th class="w-20 px-5 py-3.5 text-right">Action</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100 bg-white text-sm">
            <tr
              v-for="vendor in paginatedVendors"
              :key="vendor.source_reference_id"
              class="cursor-pointer transition-colors duration-150 hover:bg-slate-50/80"
              @click="openViewModal(vendor)"
            >
              <td class="px-5 py-4 font-medium text-slate-800">
                {{ vendor.vendor_name }}
              </td>
              <td class="px-5 py-4 text-right font-medium text-slate-700 tabular-nums">
                {{ vendor.occurrence_count }}x
              </td>
              <td class="px-5 py-4 text-right font-semibold text-primary tabular-nums">
                {{ formatPeso(vendor.total_spend) }}
              </td>
              <td class="px-5 py-4">
                <div v-if="vendor.forwarded_request" class="flex items-center gap-2">
                  <span class="text-xs font-semibold text-primary tabular-nums">
                    {{ vendor.forwarded_request.contract_code || "Pending Code" }}
                  </span>
                  <StatusBadge
                    :status="(vendor.forwarded_request.status || 'pending').toLowerCase()"
                  />
                </div>
                <span v-else class="text-xs text-slate-400">Not forwarded</span>
              </td>
              <td class="px-5 py-4 text-right" @click.stop>
                <ActionDropdownMenu :actions="getRowActions(vendor)" />
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <BasePagination
        v-if="filteredVendors.length > pageSize"
        v-model:current-page="currentPage"
        :total-items="filteredVendors.length"
        :page-size="pageSize"
      />
    </section>

    <!-- View Recurring Vendor Details Modal -->
    <BaseModal
      :is-open="Boolean(viewingCandidate)"
      max-width-class="max-w-2xl"
      title="Recurring Vendor Details"
      description="Summary and itemized expense history for this recurring vendor."
      @close="closeViewModal"
    >
      <div v-if="viewingCandidate" class="flex flex-col">
        <div class="flex items-start justify-between gap-4 border-b border-slate-100 px-6 py-4">
          <div>
            <h3 class="font-heading text-base font-bold text-slate-800">
              {{ viewingCandidate.vendor_name }}
            </h3>
            <p class="mt-0.5 text-xs text-slate-500">
              Recurring vendor summary and itemized expense history
            </p>
          </div>
          <button
            type="button"
            class="rounded-lg p-1.5 text-slate-400 transition-colors hover:bg-slate-100 hover:text-slate-600"
            aria-label="Close modal"
            @click="closeViewModal"
          >
            <X class="h-4 w-4" />
          </button>
        </div>

        <div class="space-y-5 px-6 py-5">
          <dl class="grid grid-cols-2 gap-x-6 gap-y-4 sm:grid-cols-3">
            <div>
              <dt class="text-xs font-medium text-slate-500">TIN</dt>
              <dd class="mt-1 text-sm font-medium text-slate-800 tabular-nums">
                {{ viewingCandidate.tin_number || "—" }}
              </dd>
            </div>
            <div>
              <dt class="text-xs font-medium text-slate-500">Period</dt>
              <dd class="mt-1 text-sm font-medium text-slate-800">
                {{ formatDate(viewingCandidate.period_start) }} to {{ formatDate(viewingCandidate.period_end) }}
              </dd>
            </div>
            <div>
              <dt class="text-xs font-medium text-slate-500">Occurrences</dt>
              <dd class="mt-1 text-sm font-medium text-slate-800 tabular-nums">
                {{ viewingCandidate.occurrence_count }}x
              </dd>
            </div>
            <div>
              <dt class="text-xs font-medium text-slate-500">Total Spend</dt>
              <dd class="mt-1 text-sm font-semibold text-primary tabular-nums">
                {{ formatPeso(viewingCandidate.total_spend) }}
              </dd>
            </div>
            <div class="col-span-2">
              <dt class="text-xs font-medium text-slate-500">CMS Contract Request</dt>
              <dd class="mt-1 flex items-center gap-2">
                <template v-if="viewingCandidate.forwarded_request">
                  <span class="text-sm font-semibold text-primary tabular-nums">
                    {{ viewingCandidate.forwarded_request.contract_code || "Pending Code" }}
                  </span>
                  <StatusBadge
                    :status="(viewingCandidate.forwarded_request.status || 'pending').toLowerCase()"
                  />
                </template>
                <span v-else class="text-sm text-slate-400">Not forwarded</span>
              </dd>
            </div>
          </dl>

          <div class="border-t border-slate-100 pt-4">
            <h4 class="text-xs font-semibold text-slate-700">Expense History</h4>
            <div
              v-if="getExpenseItems(viewingCandidate).length === 0"
              class="mt-2 py-4 text-center text-xs text-slate-400"
            >
              No itemized expense records available.
            </div>
            <div v-else class="mt-2 overflow-hidden rounded-lg border border-slate-200">
              <table class="w-full border-collapse text-left text-xs">
                <thead>
                  <tr class="border-b border-slate-200 bg-slate-50 font-semibold text-slate-500">
                    <th class="px-4 py-2.5">Reference</th>
                    <th class="px-4 py-2.5">Date</th>
                    <th class="px-4 py-2.5 text-right">Amount</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 bg-white">
                  <tr
                    v-for="(item, index) in getExpenseItems(viewingCandidate)"
                    :key="`${item.reference || index}-${item.date}`"
                  >
                    <td class="px-4 py-2.5 font-medium text-slate-800 tabular-nums">
                      {{ item.reference || "—" }}
                    </td>
                    <td class="px-4 py-2.5 text-slate-600">
                      {{ formatDate(item.date) }}
                    </td>
                    <td class="px-4 py-2.5 text-right font-semibold text-slate-800 tabular-nums">
                      {{ formatPeso(item.amount) }}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <div class="flex items-center justify-end gap-2 border-t border-slate-100 bg-slate-50/60 px-6 py-3.5">
          <BaseButton variant="ghost" size="sm" type="button" @click="closeViewModal">
            Close
          </BaseButton>
          <BaseButton
            v-if="!viewingCandidate.forwarded_request"
            variant="primary"
            size="sm"
            type="button"
            @click="openForwardModal(viewingCandidate)"
          >
            <Send class="h-3.5 w-3.5" />
            <span>Forward to CMS</span>
          </BaseButton>
        </div>
      </div>
    </BaseModal>

    <!-- Forward to CMS Modal -->
    <BaseModal
      :is-open="Boolean(activeCandidate)"
      max-width-class="max-w-lg"
      title="Forward Recurring Spend to CMS"
      description="Submit this recurring vendor to CMS to initiate a formal service contract."
      @close="closeForwardModal"
    >
      <div v-if="activeCandidate" class="space-y-4 p-6">
        <div class="flex items-start justify-between gap-4">
          <div>
            <h3 class="font-heading text-base font-bold text-slate-800">
              Forward Recurring Spend to CMS
            </h3>
            <p class="mt-1 text-xs text-slate-500">
              {{ activeCandidate.vendor_name }} ({{ activeCandidate.occurrence_count }} purchases totaling {{ formatPeso(activeCandidate.total_spend) }})
            </p>
          </div>
          <button
            type="button"
            class="rounded-lg p-1.5 text-slate-400 transition-colors hover:bg-slate-100 hover:text-slate-600"
            aria-label="Close modal"
            @click="closeForwardModal"
          >
            <X class="h-4 w-4" />
          </button>
        </div>

        <div class="space-y-3">
          <div>
            <label class="input-label" for="cms-req-desc">Service Description *</label>
            <textarea
              id="cms-req-desc"
              v-model="forwardForm.service_description"
              class="input min-h-[72px] text-sm"
              maxlength="1000"
            />
          </div>
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <div>
              <label class="input-label" for="cms-req-category">Category *</label>
              <input
                id="cms-req-category"
                v-model="forwardForm.category"
                type="text"
                class="input text-sm"
              />
            </div>
            <div>
              <label class="input-label" for="cms-req-region">Region</label>
              <input
                id="cms-req-region"
                v-model="forwardForm.region"
                type="text"
                class="input text-sm"
              />
            </div>
          </div>
        </div>

        <div class="flex justify-end gap-2 border-t border-slate-100 pt-3">
          <BaseButton
            variant="ghost"
            size="sm"
            type="button"
            :disabled="forwarding"
            @click="closeForwardModal"
          >
            Cancel
          </BaseButton>
          <BaseButton
            variant="primary"
            size="sm"
            type="button"
            :disabled="forwarding || !forwardForm.service_description.trim() || !forwardForm.category.trim()"
            @click="submitForward"
          >
            {{ forwarding ? "Forwarding..." : "Confirm & Forward" }}
          </BaseButton>
        </div>
      </div>
    </BaseModal>
  </div>
</template>
