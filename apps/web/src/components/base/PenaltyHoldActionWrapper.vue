<script setup>
import { computed } from "vue";

/**
 * PenaltyHoldActionWrapper — Wraps a creation button to display a top-right red indicator
 * dot with a native tooltip (`title`) explaining why submissions are paused.
 */
const props = defineProps({
  isPenalized: {
    type: Boolean,
    default: false,
  },
  activeStrikesCount: {
    type: Number,
    default: 0,
  },
  tooltipText: {
    type: String,
    default: "",
  },
  wrapperClass: {
    type: String,
    default: "w-full sm:w-auto",
  },
});

const resolvedTooltipText = computed(() => {
  if (props.tooltipText && props.tooltipText.trim()) {
    return props.tooltipText.trim();
  }
  const count = Number(props.activeStrikesCount || 0);
  const strikeWord = count === 1 ? "strike" : "strikes";
  const countPrefix = count > 0 ? ` (${count} active ${strikeWord})` : "";
  return `Submissions paused due to penalty hold${countPrefix}. Sign overdue payouts in Penalties to re-enable.`;
});
</script>

<template>
  <div
    :class="['relative inline-block', wrapperClass]"
    :title="isPenalized ? resolvedTooltipText : undefined"
  >
    <slot :disabled="isPenalized" />

    <span
      v-if="isPenalized"
      data-testid="penalty-hold-indicator"
      :title="resolvedTooltipText"
      aria-hidden="true"
      class="pointer-events-none absolute -top-1 -right-1 z-20 h-2.5 w-2.5 rounded-full bg-red-500 ring-2 ring-white"
    />

    <span v-if="isPenalized" class="sr-only">{{ resolvedTooltipText }}</span>
  </div>
</template>
