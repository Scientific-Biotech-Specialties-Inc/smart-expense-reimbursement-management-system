<script setup>
import { ref } from "vue";
import { ArrowLeftRight } from "lucide-vue-next";
import BaseKpiCardSkeleton from "./BaseKpiCardSkeleton.vue";
import { formatKpiValue } from "@/utils/formatters";

defineProps({
  kpis: {
    type: Array,
    required: true,
  },
  gridClasses: {
    type: String,
    default: "grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4",
  },
  isLoading: {
    type: Boolean,
    default: false,
  },
  skeletonCount: {
    type: Number,
    default: 3,
  },
});

const toggledCards = ref({});

function resolveCardKey(kpi, index) {
  return kpi.key ?? kpi.label ?? index;
}

function isSwitched(kpi, index) {
  return Boolean(kpi.alternate && toggledCards.value[resolveCardKey(kpi, index)]);
}

function toggleCard(kpi, index) {
  if (!kpi.alternate) return;
  const key = resolveCardKey(kpi, index);
  toggledCards.value = {
    ...toggledCards.value,
    [key]: !toggledCards.value[key],
  };
}

function resolveDisplayedKpi(kpi, index) {
  return isSwitched(kpi, index) ? { ...kpi, ...kpi.alternate } : kpi;
}
</script>

<template>
  <div class="grid" :class="gridClasses">
    <template v-if="isLoading">
      <template v-if="kpis && kpis.length > 0">
        <BaseKpiCardSkeleton v-for="(kpi, i) in kpis" :key="`skeleton-${resolveCardKey(kpi, i)}`" :kpi="kpi" />
      </template>
      <template v-else>
        <BaseKpiCardSkeleton v-for="i in skeletonCount" :key="`skeleton-empty-${i}`" />
      </template>
    </template>
    <template v-else>
      <div
        v-for="(kpi, index) in kpis"
        :key="resolveCardKey(kpi, index)"
        class="kpi-card group"
      >
        <button
          v-if="kpi.alternate"
          type="button"
          :data-testid="kpi.key ? `kpi-switch-${kpi.key}` : `kpi-switch-${index}`"
          :aria-pressed="isSwitched(kpi, index)"
          :aria-label="`Switch ${resolveDisplayedKpi(kpi, index).label} to ${isSwitched(kpi, index) ? kpi.label : kpi.alternate.label}`"
          :title="isSwitched(kpi, index) ? `Show ${kpi.label}` : `Show ${kpi.alternate.label}`"
          class="absolute right-1.5 top-1.5 inline-flex h-11 w-11 items-center justify-center rounded-lg text-slate-400 transition-[color,background-color,transform] duration-150 ease-out hover:bg-slate-100 hover:text-slate-700 active:scale-95 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 motion-reduce:transition-none motion-reduce:active:scale-100"
          @click="toggleCard(kpi, index)"
        >
          <ArrowLeftRight
            class="h-3.5 w-3.5 transition-transform duration-200 ease-out motion-reduce:transition-none"
            :class="isSwitched(kpi, index) ? 'rotate-180 text-primary' : ''"
            aria-hidden="true"
          />
        </button>

        <div aria-live="polite" class="min-w-0">
          <p
            class="kpi-value tabular-nums truncate"
            :class="kpi.alternate ? 'pr-9' : ''"
            :title="formatKpiValue(resolveDisplayedKpi(kpi, index).value)"
          >
            {{ formatKpiValue(resolveDisplayedKpi(kpi, index).value) }}
          </p>
          <p class="kpi-label">{{ resolveDisplayedKpi(kpi, index).label }}</p>
          <div
            v-if="resolveDisplayedKpi(kpi, index).subtext"
            class="kpi-label mt-1 normal-case tracking-normal text-[11px]"
          >
            <span>{{ resolveDisplayedKpi(kpi, index).subtext }}</span>
          </div>
        </div>
      </div>
    </template>
  </div>
</template>
