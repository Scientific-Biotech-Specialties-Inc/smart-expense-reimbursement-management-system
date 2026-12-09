<script setup>
import { ref, onBeforeUnmount } from "vue";
import { Check, Copy } from "lucide-vue-next";

const props = defineProps({
  label: {
    type: String,
    required: true,
  },
  value: {
    type: String,
    default: "",
  },
  copyValue: {
    type: String,
    default: "",
  },
  canCopy: {
    type: Boolean,
    default: true,
  },
  containerTestId: {
    type: String,
    default: "",
  },
  buttonTestId: {
    type: String,
    default: "",
  },
  copyAriaLabel: {
    type: String,
    default: "Copy value",
  },
  copiedAriaLabel: {
    type: String,
    default: "Copied value",
  },
});

const copied = ref(false);
let copyResetTimer = null;

onBeforeUnmount(() => {
  clearTimeout(copyResetTimer);
});

async function handleCopy() {
  const text = String(props.copyValue || props.value || "").trim();
  if (!text || typeof navigator === "undefined" || !navigator.clipboard?.writeText) {
    return;
  }
  try {
    await navigator.clipboard.writeText(text);
    copied.value = true;
    clearTimeout(copyResetTimer);
    copyResetTimer = setTimeout(() => {
      copied.value = false;
    }, 1800);
  } catch {
    // Clipboard unavailable; value stays visible for manual selection.
  }
}
</script>

<template>
  <div
    :data-testid="containerTestId || undefined"
    class="flex items-center justify-between gap-2 rounded-md bg-white/80 border border-slate-200 px-2.5 py-1.5"
  >
    <div class="min-w-0">
      <p class="text-[11px] font-semibold text-slate-500">
        {{ label }}
      </p>
      <p class="text-xs font-semibold text-primary tabular-nums break-all">
        {{ value }}
      </p>
    </div>
    <button
      v-if="canCopy && (copyValue || value)"
      type="button"
      :data-testid="buttonTestId || undefined"
      class="shrink-0 inline-flex items-center gap-1 rounded px-2.5 py-1.5 text-xs font-medium text-slate-600 hover:text-primary hover:bg-slate-100 min-h-[44px] transition-colors duration-150 ease-out"
      :aria-label="copied ? copiedAriaLabel : copyAriaLabel"
      @click="handleCopy"
    >
      <Check v-if="copied" class="w-3.5 h-3.5 text-emerald-600" aria-hidden="true" />
      <Copy v-else class="w-3.5 h-3.5" aria-hidden="true" />
      <span>{{ copied ? "Copied" : "Copy" }}</span>
    </button>
  </div>
</template>
