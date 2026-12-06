<script setup>
import { MoreHorizontal, ChevronDown } from "lucide-vue-next";
import {
  DropdownMenu,
  DropdownMenuTrigger,
  DropdownMenuContent,
  DropdownMenuItem,
} from "@/components/ui/dropdown-menu";
import { cn } from "@/utils/cn";

/**
 * ActionDropdownMenu — Accessible Radix-backed dropdown for table row and modal footer actions.
 *
 * @prop {Array} actions — Each item: { label, icon, visible, disabled, handler, variant }
 * @prop {String} label — Optional text label for a labeled button trigger (defaults to icon-only trigger)
 * @prop {String} side — Preferred popover side ('bottom' | 'top' | 'left' | 'right')
 * @prop {String} align — Preferred popover alignment ('start' | 'center' | 'end')
 * @prop {Boolean} disabled — Disables the trigger button and prevents opening the menu
 * @prop {Boolean} showIndicator — Shows a red dot on the top-right when a user action is required
 * @prop {String} indicatorLabel — Accessible label & tooltip for the action-required indicator
 */
defineProps({
  actions: {
    type: Array,
    required: true,
    validator: (v) => v.every((a) => a.label && a.handler),
  },
  label: {
    type: String,
    default: "",
  },
  side: {
    type: String,
    default: "bottom",
  },
  align: {
    type: String,
    default: "end",
  },
  disabled: {
    type: Boolean,
    default: false,
  },
  showIndicator: {
    type: Boolean,
    default: false,
  },
  indicatorLabel: {
    type: String,
    default: "Action required",
  },
});

function handleAction(action) {
  if (action.disabled) return;
  action.handler();
}
</script>

<template>
  <DropdownMenu>
    <DropdownMenuTrigger as-child :disabled="disabled">
      <button
        type="button"
        :disabled="disabled"
        :class="
          label
            ? 'group relative inline-flex w-full sm:w-auto items-center justify-center gap-2 rounded-lg border border-slate-200 bg-white py-2.5 px-4 text-sm font-medium text-slate-700 transition-colors duration-150 ease-out enabled:hover:border-[#2E85D8]/40 enabled:hover:bg-[#EFF6FF] enabled:hover:text-[#2E85D8] focus:outline-none focus:ring-2 focus:ring-[#2E85D8]/20 disabled:cursor-not-allowed disabled:opacity-60'
            : 'relative inline-flex h-9 w-9 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-500 transition-colors duration-150 ease-out enabled:hover:border-[#2E85D8]/40 enabled:hover:bg-[#EFF6FF] enabled:hover:text-[#2E85D8] focus:outline-none focus:ring-2 focus:ring-[#2E85D8]/20 disabled:cursor-not-allowed disabled:opacity-60'
        "
        :title="label || 'Actions'"
        :aria-label="
          showIndicator
            ? `${label || 'Actions'} — ${indicatorLabel}`
            : label || 'Actions'
        "
        @click.stop
      >
        <template v-if="label">
          <span>{{ label }}</span>
          <ChevronDown
            class="h-4 w-4 shrink-0 transition-transform duration-150 ease-out group-data-[state=open]:rotate-180 motion-reduce:transition-none"
            aria-hidden="true"
          />
        </template>
        <MoreHorizontal v-else class="h-4 w-4" aria-hidden="true" />
        <span
          v-if="showIndicator"
          data-testid="action-pending-indicator"
          :title="indicatorLabel"
          aria-hidden="true"
          class="absolute -top-1 -right-1 h-2.5 w-2.5 rounded-full bg-red-500 ring-2 ring-white"
        />
        <span v-if="showIndicator" class="sr-only">{{ indicatorLabel }}</span>
      </button>
    </DropdownMenuTrigger>

    <DropdownMenuContent
      :side="side"
      :align="align"
      class="z-[60] min-w-[160px] origin-[--radix-dropdown-menu-content-transform-origin] p-1 shadow-md rounded-xl"
    >
      <template v-for="(action, index) in actions" :key="index">
        <DropdownMenuItem
          v-if="action.visible !== false"
          :disabled="action.disabled"
          :class="
            cn(
              'flex items-center gap-2.5 px-3 py-2 text-xs font-semibold font-sans rounded-lg transition-colors cursor-pointer',
              action.disabled
                ? 'opacity-40 cursor-not-allowed'
                : action.variant === 'danger'
                  ? 'text-red-600 hover:bg-red-50 focus:bg-red-50 focus:text-red-700'
                  : 'text-slate-700 hover:bg-slate-100 focus:bg-slate-100'
            )
          "
          @select.stop="handleAction(action)"
        >
          <component
            :is="action.icon"
            v-if="action.icon"
            class="h-3.5 w-3.5 shrink-0"
          />
          <span>{{ action.label }}</span>
        </DropdownMenuItem>
      </template>
    </DropdownMenuContent>
  </DropdownMenu>
</template>
