<script setup>
import { X, Check } from "lucide-vue-next";

defineProps({
  isOpen: {
    type: Boolean,
    default: false,
  },
  title: {
    type: String,
    required: true,
  },
  subtitle: {
    type: String,
    default: "",
  },
  subtitleTestId: {
    type: String,
    default: "",
  },
  steps: {
    type: Array,
    default: () => [],
  },
  currentStep: {
    type: [Number, String],
    default: 1,
  },
  showStepper: {
    type: Boolean,
    default: true,
  },
  showClose: {
    type: Boolean,
    default: true,
  },
  stepperAriaLabel: {
    type: String,
    default: "Workflow steps",
  },
  stepperTestId: {
    type: String,
    default: "wizard-stepper",
  },
  stepPillTestIdPrefix: {
    type: String,
    default: "wizard-step-pill",
  },
  headerTone: {
    type: String,
    default: "emerald", // emerald | slate
  },
  maxWidthClass: {
    type: String,
    default: "max-w-xl",
  },
  zIndexClass: {
    type: String,
    default: "z-50",
  },
});

const emit = defineEmits(["close"]);
</script>

<template>
  <Transition name="modal">
    <div
      v-if="isOpen"
      :class="[
        'fixed inset-0 flex items-center justify-center bg-black/40 p-4',
        zIndexClass,
      ]"
      role="dialog"
      aria-modal="true"
      @click="emit('close')"
    >
      <div
        :class="[
          'relative bg-white w-full rounded-2xl shadow-2xl flex flex-col overflow-hidden max-h-[90vh]',
          maxWidthClass,
        ]"
        @click.stop
      >
        <!-- Modal Header -->
        <div
          :class="[
            'border-b border-slate-200 px-6 py-4 space-y-3',
            headerTone === 'emerald' ? 'bg-emerald-50/80' : 'bg-slate-50/90',
          ]"
        >
          <div class="flex items-start justify-between gap-4">
            <div class="min-w-0">
              <h3
                :class="[
                  'font-heading text-lg font-bold tracking-tight',
                  headerTone === 'emerald' ? 'text-emerald-700' : 'text-slate-900',
                ]"
              >
                {{ title }}
              </h3>
              <p
                v-if="subtitle"
                :data-testid="subtitleTestId || undefined"
                :class="[
                  'text-xs font-medium mt-0.5 tabular-nums',
                  headerTone === 'emerald' ? 'text-emerald-700/80' : 'text-slate-500',
                ]"
              >
                {{ subtitle }}
              </p>
            </div>
            <button
              v-if="showClose"
              type="button"
              class="text-slate-400 hover:text-slate-600 p-2 -mr-2 rounded-lg hover:bg-slate-200/60 transition-colors duration-150 ease-out min-h-[44px] min-w-[44px] flex items-center justify-center"
              aria-label="Close modal"
              @click="emit('close')"
            >
              <X class="w-4 h-4" aria-hidden="true" />
            </button>
          </div>

          <!-- Step Indicator -->
          <nav
            v-if="showStepper && steps.length > 0"
            :aria-label="stepperAriaLabel"
            :data-testid="stepperTestId"
            class="flex items-center gap-2 text-xs"
          >
            <template v-for="(step, idx) in steps" :key="step.id">
              <div
                class="flex items-center gap-1.5"
                :data-testid="`${stepPillTestIdPrefix}-${step.number}`"
                :aria-current="currentStep === step.id ? 'step' : undefined"
              >
                <span
                  class="w-5 h-5 rounded-full flex items-center justify-center text-[11px] font-bold transition-colors duration-150 ease-out"
                  :class="
                    Number(currentStep) > Number(step.id)
                      ? 'bg-emerald-600 text-white'
                      : currentStep === step.id
                        ? 'bg-primary text-white'
                        : 'bg-slate-200 text-slate-500'
                  "
                >
                  <Check v-if="Number(currentStep) > Number(step.id)" class="w-3 h-3" aria-hidden="true" />
                  <template v-else>{{ step.number }}</template>
                </span>
                <span
                  class="font-semibold whitespace-nowrap"
                  :class="
                    currentStep === step.id
                      ? 'text-slate-900'
                      : Number(currentStep) > Number(step.id)
                        ? 'text-emerald-700'
                        : 'text-slate-400'
                  "
                >
                  {{ step.label }}
                </span>
              </div>
              <div
                v-if="idx < steps.length - 1"
                class="flex-1 h-0.5 rounded-full transition-colors duration-150 ease-out"
                :class="Number(currentStep) > Number(step.id) ? 'bg-emerald-500' : 'bg-slate-200'"
                aria-hidden="true"
              />
            </template>
          </nav>
        </div>

        <!-- Modal Body -->
        <div class="px-6 pt-4 pb-5 flex flex-col max-h-[75vh] overflow-y-auto gap-4">
          <slot />
        </div>
      </div>
    </div>
  </Transition>
</template>

<style scoped>
.modal-enter-active {
  transition: opacity 200ms cubic-bezier(0.16, 1, 0.3, 1);
}
.modal-leave-active {
  transition: opacity 130ms cubic-bezier(0.7, 0, 0.84, 0);
}
.modal-enter-from,
.modal-leave-to {
  opacity: 0;
}
:deep(.step-fade-enter-active) {
  transition: opacity 180ms cubic-bezier(0.16, 1, 0.3, 1),
    transform 180ms cubic-bezier(0.16, 1, 0.3, 1);
}
:deep(.step-fade-leave-active) {
  transition: opacity 120ms cubic-bezier(0.7, 0, 0.84, 0);
}
:deep(.step-fade-enter-from),
:deep(.step-fade-leave-to) {
  opacity: 0;
  transform: translateY(-4px);
}
@media (prefers-reduced-motion: reduce) {
  .modal-enter-active,
  .modal-leave-active,
  :deep(.step-fade-enter-active),
  :deep(.step-fade-leave-active) {
    transition-duration: 0.01ms;
    transform: none;
  }
}
</style>
