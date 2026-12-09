<script setup>
import { ref, reactive, onMounted } from "vue";
import { usePenaltyStore } from "@/stores/penalty";
import { useToast } from "@/composables/useToast";
import BaseButton from "@/components/base/BaseButton.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";
import { Edit3, Plus, Save, X } from "lucide-vue-next";

const penaltyStore = usePenaltyStore();
const { addToast } = useToast();

const editingId = ref(null);
const showForm = ref(false);
const isSaving = ref(false);
const formError = ref("");

const form = reactive({
  channel_type: "maya",
  provider_name: "Maya",
  account_name: "Science Biotech Specialties Inc.",
  account_number: "",
  instructions: "",
  is_active: true,
  sort_order: 1,
});

onMounted(() => {
  penaltyStore.fetchAdminPaymentChannels().catch(() => {});
});

function startCreate() {
  editingId.value = null;
  formError.value = "";
  Object.assign(form, {
    channel_type: "bank_transfer",
    provider_name: "",
    account_number: "",
    account_name: "Science Biotech Specialties Inc.",
    instructions: "",
    is_active: true,
    sort_order: (penaltyStore.adminPaymentChannels?.length || 0) + 1,
  });
  showForm.value = true;
}

function startEdit(channel) {
  editingId.value = channel.id;
  formError.value = "";
  Object.assign(form, {
    channel_type: channel.channel_type,
    provider_name: channel.provider_name,
    account_name: channel.account_name,
    account_number: channel.account_number,
    instructions: channel.instructions || "",
    is_active: Boolean(channel.is_active),
    sort_order: Number(channel.sort_order ?? 0),
  });
  showForm.value = true;
}

async function handleSave() {
  if (isSaving.value) return;
  formError.value = "";
  isSaving.value = true;
  try {
    await penaltyStore.saveAdminPaymentChannel({
      ...(editingId.value ? { id: editingId.value } : {}),
      ...form,
    });
    addToast({ type: "success", message: "Company payment channel saved." });
    showForm.value = false;
  } catch (err) {
    formError.value = err?.message || "Failed to save payment channel.";
  } finally {
    isSaving.value = false;
  }
}

function formatChannelType(type) {
  if (type === "maya") return "Maya";
  if (type === "gcash") return "GCash";
  return "Bank Transfer";
}
</script>

<template>
  <section class="overflow-hidden bg-white border shadow-sm rounded-xl border-slate-200">
    <div class="flex flex-col gap-3 px-5 py-4 border-b border-slate-200 sm:flex-row sm:items-center sm:justify-between">
      <div>
        <h2 class="text-base font-bold text-slate-800">SBSI Receiving Payment Channels</h2>
        <p class="text-xs text-slate-500 mt-0.5">
          Accounts displayed to employees in the Penalty Settlement modal and checked by OCR.
        </p>
      </div>
      <BaseButton variant="primary" class="min-h-[44px]" @click="startCreate">
        <Plus class="w-4 h-4" aria-hidden="true" />
        <span>Add Channel</span>
      </BaseButton>
    </div>

    <div v-if="showForm" class="p-5 bg-slate-50/70 border-b border-slate-200 space-y-4">
      <div class="flex items-center justify-between">
        <h3 class="text-sm font-bold text-slate-800">
          {{ editingId ? "Edit Payment Channel" : "Add Payment Channel" }}
        </h3>
        <button
          type="button"
          aria-label="Close form"
          class="p-2 text-slate-500 hover:text-slate-700"
          @click="showForm = false"
        >
          <X class="w-4 h-4" />
        </button>
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1">Channel Type</label>
          <select v-model="form.channel_type" class="input w-full min-h-[44px]">
            <option value="maya">Maya</option>
            <option value="gcash">GCash</option>
            <option value="bank_transfer">Bank Transfer</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1">Provider Name</label>
          <input v-model="form.provider_name" type="text" class="input w-full min-h-[44px]" placeholder="e.g. BDO, BPI, Maya" />
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1">Account Name</label>
          <input v-model="form.account_name" type="text" class="input w-full min-h-[44px]" />
        </div>
        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1">Account Number</label>
          <input v-model="form.account_number" type="text" class="input w-full min-h-[44px] tabular-nums" />
        </div>
      </div>

      <div>
        <label class="block text-xs font-semibold text-slate-700 mb-1">Payment Instructions</label>
        <input v-model="form.instructions" type="text" class="input w-full min-h-[44px]" />
      </div>

      <div class="flex flex-wrap items-center justify-between gap-3">
        <label class="inline-flex items-center gap-2 text-xs font-medium text-slate-700">
          <input v-model="form.is_active" type="checkbox" class="rounded border-slate-300" />
          <span>Active for employee settlements</span>
        </label>
        <div class="flex items-center gap-2">
          <BaseButton variant="secondary" @click="showForm = false">Cancel</BaseButton>
          <BaseButton variant="primary" :loading="isSaving" @click="handleSave">
            <Save class="w-4 h-4" aria-hidden="true" />
            <span>Save Channel</span>
          </BaseButton>
        </div>
      </div>
      <p v-if="formError" role="alert" class="text-xs text-red-600">{{ formError }}</p>
    </div>

    <div class="overflow-x-auto">
      <table class="w-full text-left border-collapse min-w-[700px]">
        <thead>
          <tr class="border-b border-slate-200 bg-slate-50 text-xs font-bold text-slate-500">
            <th class="px-5 py-3.5">Channel</th>
            <th class="px-5 py-3.5">Provider</th>
            <th class="px-5 py-3.5">Account Name</th>
            <th class="px-5 py-3.5">Account Number</th>
            <th class="px-5 py-3.5 text-center">Status</th>
            <th class="px-5 py-3.5 text-center">Action</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100 text-sm">
          <tr v-for="ch in penaltyStore.adminPaymentChannels" :key="ch.id" class="hover:bg-slate-50/70">
            <td class="px-5 py-4 text-slate-700">{{ formatChannelType(ch.channel_type) }}</td>
            <td class="px-5 py-4 font-semibold text-slate-800">{{ ch.provider_name }}</td>
            <td class="px-5 py-4 text-slate-700">{{ ch.account_name }}</td>
            <td class="px-5 py-4 font-semibold text-primary tabular-nums">{{ ch.account_number }}</td>
            <td class="px-5 py-4 text-center">
              <StatusBadge :status="ch.is_active ? 'active' : 'closed'" tier="low" />
            </td>
            <td class="px-5 py-4 text-center">
              <BaseButton variant="secondary" size="sm" @click="startEdit(ch)">
                <Edit3 class="w-3.5 h-3.5" aria-hidden="true" />
                <span>Edit</span>
              </BaseButton>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
