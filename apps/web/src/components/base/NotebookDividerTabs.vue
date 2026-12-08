<script setup>
import { nextTick, ref } from "vue";

/**
 * NotebookDividerTabs — Top-right horizontal notebook divider tabs.
 * Implements WAI-ARIA tablist keyboard navigation (roving tabindex + arrows/Home/End)
 * and uses compositor-only transform/opacity transitions without shifting sibling widths.
 */
const props = defineProps({
  tabs: {
    type: Array,
    required: true,
  },
  modelValue: {
    type: String,
    required: true,
  },
  idPrefix: {
    type: String,
    default: "overview",
  },
});

const emit = defineEmits(["update:modelValue"]);
const tabRefs = ref([]);

const COLOR_STYLES = {
  sky: {
    active:
      "bg-white text-sky-900 border-slate-200 border-b-4 border-b-sky-600",
    inactive:
      "bg-sky-50/95 text-sky-800 border-sky-200/90 border-b-4 border-b-sky-500 hover:bg-sky-100",
    badgeActive: "bg-sky-100 text-sky-800",
    badgeInactive: "bg-white/95 text-sky-700",
  },
  violet: {
    active:
      "bg-white text-violet-900 border-slate-200 border-b-4 border-b-violet-600",
    inactive:
      "bg-violet-50/95 text-violet-800 border-violet-200/90 border-b-4 border-b-violet-500 hover:bg-violet-100",
    badgeActive: "bg-violet-100 text-violet-800",
    badgeInactive: "bg-white/95 text-violet-700",
  },
  emerald: {
    active:
      "bg-white text-emerald-900 border-slate-200 border-b-4 border-b-emerald-600",
    inactive:
      "bg-emerald-50/95 text-emerald-800 border-emerald-200/90 border-b-4 border-b-emerald-500 hover:bg-emerald-100",
    badgeActive: "bg-emerald-100 text-emerald-800",
    badgeInactive: "bg-white/95 text-emerald-700",
  },
  amber: {
    active:
      "bg-white text-amber-900 border-slate-200 border-b-4 border-b-amber-600",
    inactive:
      "bg-amber-50/95 text-amber-900 border-amber-200/90 border-b-4 border-b-amber-500 hover:bg-amber-100",
    badgeActive: "bg-amber-100 text-amber-800",
    badgeInactive: "bg-white/95 text-amber-800",
  },
};

function getTabColor(tab) {
  return COLOR_STYLES[tab.color] || COLOR_STYLES.sky;
}

async function onTabKeydown(event, index) {
  const total = props.tabs.length;
  if (!total) return;

  let nextIndex = null;
  if (event.key === "ArrowRight") {
    nextIndex = (index + 1) % total;
  } else if (event.key === "ArrowLeft") {
    nextIndex = (index - 1 + total) % total;
  } else if (event.key === "Home") {
    nextIndex = 0;
  } else if (event.key === "End") {
    nextIndex = total - 1;
  }

  if (nextIndex === null) return;
  event.preventDefault();

  const targetTab = props.tabs[nextIndex];
  if (!targetTab) return;
  emit("update:modelValue", targetTab.key);
  await nextTick();
  tabRefs.value[nextIndex]?.focus?.();
}
</script>

<template>
  <div
    role="tablist"
    aria-label="Employee overview sections"
    class="notebook-divider-tablist flex max-w-full items-start justify-start sm:justify-end gap-1.5 overflow-x-auto pb-1"
  >
    <button
      v-for="(tab, index) in tabs"
      :id="`${idPrefix}-tab-${tab.key}`"
      :key="tab.key"
      ref="tabRefs"
      type="button"
      role="tab"
      :tabindex="modelValue === tab.key ? 0 : -1"
      :aria-selected="modelValue === tab.key"
      :aria-controls="`${idPrefix}-panel-${tab.key}`"
      :aria-label="`${tab.label}${tab.count !== undefined && tab.count !== null ? ` (${tab.count})` : ''}`"
      :title="tab.label"
      :data-testid="'modal-tab-' + tab.key"
      class="notebook-divider-tab snap-start relative flex min-h-[44px] shrink-0 items-center justify-between gap-2 rounded-b-xl border border-t-0 px-3 py-2 text-xs font-semibold whitespace-nowrap shadow-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
      :class="[
        modelValue === tab.key
          ? [getTabColor(tab).active, 'z-20 translate-y-0 shadow-md']
          : [
              getTabColor(tab).inactive,
              '-translate-y-0.5 hover:translate-y-0 focus-visible:translate-y-0 opacity-95 hover:opacity-100 hover:shadow-md',
            ],
      ]"
      @click="emit('update:modelValue', tab.key)"
      @keydown="onTabKeydown($event, index)"
    >
      <span class="flex items-center gap-1.5">
        <component
          :is="tab.icon"
          v-if="tab.icon"
          class="h-4 w-4 shrink-0"
          aria-hidden="true"
        />
        <span>{{ tab.label }}</span>
      </span>

      <span
        v-if="tab.count !== undefined && tab.count !== null"
        class="inline-flex min-w-[20px] items-center justify-center rounded-full px-1.5 py-0.5 text-[10px] font-bold leading-none tabular-nums shrink-0"
        :class="
          modelValue === tab.key
            ? getTabColor(tab).badgeActive
            : getTabColor(tab).badgeInactive
        "
      >
        {{ tab.count }}
      </span>
    </button>
  </div>
</template>

<style scoped>
.notebook-divider-tablist {
  scroll-snap-type: x proximity;
}

.notebook-divider-tab {
  transition-property: transform, background-color, border-color, box-shadow, opacity;
  transition-duration: 160ms;
  transition-timing-function: cubic-bezier(0.22, 1, 0.36, 1);
}

@media (prefers-reduced-motion: reduce) {
  .notebook-divider-tab {
    transition: none;
    transform: none;
  }
}
</style>
