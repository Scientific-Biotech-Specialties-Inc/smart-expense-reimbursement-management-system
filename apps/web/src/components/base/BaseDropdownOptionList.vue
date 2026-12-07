<script setup>
import { computed } from "vue";

/**
 * BaseDropdownOptionList — Single-level scrollable option list with active indicator dot for toolbar popovers.
 *
 * @prop {String} title — Section heading displayed above the option buttons
 * @prop {Array<String|{value: String, label: String}>} options — Selectable options
 * @prop {String} modelValue — Currently active option value
 * @prop {String} keyPrefix — Unique prefix for option v-for keys
 * @emits update:modelValue — Emits the selected option value when clicked
 */
const props = defineProps({
  title: { type: String, required: true },
  options: { type: Array, default: () => [] },
  modelValue: { type: String, default: "" },
  keyPrefix: { type: String, default: "option" },
});

const emit = defineEmits(["update:modelValue"]);

const normalizedOptions = computed(() =>
  props.options.map((opt) =>
    typeof opt === "object" && opt !== null
      ? { value: String(opt.value), label: String(opt.label ?? opt.value) }
      : { value: String(opt), label: String(opt) },
  ),
);
</script>

<template>
  <div class="space-y-1">
    <p class="px-2.5 pt-1 pb-0.5 text-xs font-semibold text-slate-500">
      {{ title }}
    </p>
    <div class="max-h-64 space-y-0.5 overflow-y-auto scrollbar-none">
      <button
        v-for="option in normalizedOptions"
        :key="`${keyPrefix}-${option.value}`"
        type="button"
        :aria-pressed="modelValue === option.value"
        class="flex w-full items-center justify-between gap-2 rounded-lg px-2.5 py-2 text-left text-xs font-semibold transition-colors duration-150 ease-out motion-reduce:transition-none"
        :class="
          modelValue === option.value
            ? 'bg-primary text-white'
            : 'text-slate-600 hover:bg-accent-50 hover:text-accent'
        "
        @click="emit('update:modelValue', option.value)"
      >
        <span class="truncate">{{ option.label }}</span>
        <span
          aria-hidden="true"
          class="h-2 w-2 shrink-0 rounded-full"
          :class="modelValue === option.value ? 'bg-white' : 'bg-slate-200'"
        />
      </button>
    </div>
  </div>
</template>
