<script setup>
import { computed, ref, watch } from "vue";
import { ArrowRight, X } from "lucide-vue-next";
import BaseModal from "@/components/base/BaseModal.vue";
import BaseModalTabs from "@/components/base/BaseModalTabs.vue";
import BaseAuditTrail from "@/components/base/BaseAuditTrail.vue";
import BaseButton from "@/components/base/BaseButton.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";
import SkeletonLoader from "@/components/base/SkeletonLoader.vue";
import { usePenaltyStore } from "@/stores/penalty";
import {
  formatMediumDate,
  formatSourceModule,
  formatTriggerType,
} from "@/utils/penaltyFormatters";

const props = defineProps({
  isOpen: { type: Boolean, default: false },
  strike: { type: Object, default: null },
});

const emit = defineEmits(["close", "go-to-record"]);

const penaltyStore = usePenaltyStore();

const activeTab = ref("details");
const trailEntries = ref([]);
const trailLoading = ref(false);
const trailError = ref("");

const tabs = computed(() => [
  { key: "details", label: "Details" },
  {
    key: "audit",
    label: "Audit Trail",
    count: trailLoading.value ? undefined : trailEntries.value.length,
  },
]);

async function loadTrail() {
  const strikeId = props.strike?.id;
  if (!strikeId) return;
  trailLoading.value = true;
  trailError.value = "";
  try {
    const entries = await penaltyStore.fetchMyStrikeAuditTrail(strikeId);
    if (entries !== null && props.strike?.id === strikeId) {
      trailEntries.value = entries;
    }
  } catch (err) {
    if (props.strike?.id === strikeId) {
      trailError.value = err?.message || "Failed to load audit trail.";
    }
  } finally {
    if (props.strike?.id === strikeId) {
      trailLoading.value = false;
    }
  }
}

watch(
  () => [props.isOpen, props.strike?.id],
  ([open]) => {
    if (!open) return;
    activeTab.value = "details";
    trailEntries.value = [];
    trailError.value = "";
    loadTrail();
  },
  { immediate: true }
);

function handleGoToRecord() {
  if (!props.strike?.redirect_path) return;
  emit("go-to-record", props.strike.redirect_path);
  emit("close");
}
</script>

<template>
  <BaseModal
    :is-open="isOpen"
    max-width-class="max-w-2xl"
    content-class="w-[calc(100vw-1.5rem)] sm:w-full"
    z-index-class="z-50"
    title="Strike Details"
    description="View penalty strike details and its audit trail."
    @close="emit('close')"
  >
    <div v-if="strike" class="flex max-h-[88vh] flex-col font-sans text-slate-800">
      <!-- Header -->
      <div class="flex items-start justify-between gap-4 border-b border-slate-200 px-6 py-4">
        <div class="min-w-0">
          <div class="flex flex-wrap items-center gap-2.5">
            <h2 class="truncate text-lg font-bold leading-tight text-slate-900">
              {{ formatTriggerType(strike.trigger_type) }}
            </h2>
            <StatusBadge :status="strike.status" tier="medium" />
          </div>
          <p class="mt-0.5 truncate text-xs text-slate-500">
            <span v-if="strike.source_reference" class="tabular-nums">{{ strike.source_reference }}</span>
            <span v-if="strike.source_reference" class="mx-1.5">|</span>
            <span>{{ formatSourceModule(strike.source_module) }}</span>
          </p>
        </div>

        <button
          type="button"
          aria-label="Close modal"
          class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-slate-500 transition-colors duration-150 ease-out hover:bg-slate-100 hover:text-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
          @click="emit('close')"
        >
          <X class="h-4 w-4" aria-hidden="true" />
        </button>
      </div>

      <!-- Body -->
      <div class="flex-1 overflow-y-auto px-6 py-5 min-h-[280px] space-y-4">
        <!-- Summary Section (always visible, above tabs like ReimbursementDetailsModal) -->
        <section
          data-testid="strike-summary-section"
          class="rounded-2xl border border-slate-200 bg-slate-50/60 p-4 sm:p-5 space-y-4"
        >
          <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">
            Summary
          </h3>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3">
            <div>
              <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">Strike Type</p>
              <p class="text-sm text-slate-700 font-medium">{{ formatTriggerType(strike.trigger_type) }}</p>
            </div>
            <div>
              <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">Status</p>
              <p class="text-sm text-slate-700 font-medium">
                <StatusBadge :status="strike.status" tier="medium" />
              </p>
            </div>
            <div>
              <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">Reference</p>
              <p class="text-sm text-slate-700 font-medium tabular-nums">{{ strike.source_reference || "—" }}</p>
            </div>
            <div>
              <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">Source Module</p>
              <p class="text-sm text-slate-700 font-medium">{{ formatSourceModule(strike.source_module) }}</p>
            </div>
            <div>
              <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">Issued</p>
              <p class="text-sm text-slate-700 font-medium">{{ formatMediumDate(strike.created_at) }}</p>
            </div>
            <div>
              <p class="text-[11px] text-slate-400 uppercase tracking-wide mb-0.5">Cleared</p>
              <p class="text-sm text-slate-700 font-medium">{{ strike.resolved_at ? formatMediumDate(strike.resolved_at) : "—" }}</p>
            </div>
          </div>
        </section>

        <BaseModalTabs v-model="activeTab" :tabs="tabs" />

        <dl
          v-if="activeTab === 'details'"
          class="grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2"
        >
          <div class="sm:col-span-2">
            <dt class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Reason</dt>
            <dd class="mt-1 text-sm text-slate-700">{{ strike.reason || "—" }}</dd>
          </div>
          <div v-if="strike.resolution_note" class="sm:col-span-2">
            <dt class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Resolution Note</dt>
            <dd class="mt-1 text-sm text-slate-700">{{ strike.resolution_note }}</dd>
          </div>
          <div>
            <dt class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Issued By</dt>
            <dd class="mt-1 text-sm text-slate-700">{{ strike.issued_by_name || "—" }}</dd>
          </div>
          <div>
            <dt class="text-[11px] font-bold uppercase tracking-wider text-slate-400">Cycle</dt>
            <dd class="mt-1 text-sm tabular-nums text-slate-700">{{ strike.cycle_number ?? "—" }}</dd>
          </div>
        </dl>

        <div v-else>
          <div v-if="trailLoading" class="space-y-4">
            <SkeletonLoader variant="list" :rows="4" />
          </div>
          <div v-else-if="trailError" role="alert" class="space-y-3">
            <p class="text-sm text-red-700">{{ trailError }}</p>
            <BaseButton variant="secondary" size="sm" @click="loadTrail">Retry</BaseButton>
          </div>
          <BaseAuditTrail
            v-else
            :trail="trailEntries"
            :entity-title="`${strike.source_reference || 'Strike'} - Penalty Strike`"
            :cap="10"
          />
        </div>
      </div>

      <!-- Footer -->
      <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 px-6 py-4">
        <BaseButton
          v-if="strike.redirect_path"
          variant="secondary"
          @click="handleGoToRecord"
        >
          <span>Go to Record</span>
          <ArrowRight class="h-3.5 w-3.5" aria-hidden="true" />
        </BaseButton>
        <div class="flex flex-wrap items-center justify-end gap-3 ml-auto">
          <BaseButton variant="secondary" @click="emit('close')">
            Close
          </BaseButton>
        </div>
      </div>
    </div>
  </BaseModal>
</template>
