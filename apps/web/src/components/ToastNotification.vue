<template>
  <div
    class="fixed bottom-6 right-6 z-[1200] pointer-events-none w-80 max-w-full sm:w-96"
    role="status"
    aria-live="polite"
  >
    <TransitionGroup name="toast" tag="div" class="flex flex-col gap-3">
      <div
        v-for="toast in toasts"
        :key="toast.id"
        class="toast-item pointer-events-auto flex items-center gap-3 p-4 rounded-xl bg-white border border-slate-200/80 shadow-lg text-sm min-w-[300px] max-w-md transform transition-[transform,opacity] duration-200 ease-out font-sans"
        @mouseenter="pauseToast(toast.id)"
        @mouseleave="resumeToast(toast.id)"
      >
        <!-- Circular status icon badge per Section VI.8 -->
        <div
          class="toast-icon w-7 h-7 rounded-full flex items-center justify-center shrink-0"
          :class="getIconBadgeClass(toast.type)"
        >
          <component
            :is="getIcon(toast.type)"
            class="w-4 h-4"
          />
        </div>

        <div class="flex-1 min-w-0 flex flex-col">
          <div v-if="toast.title" class="font-bold text-xs uppercase tracking-wider text-slate-800 mb-0.5 font-sans">
            {{ toast.title }}
          </div>
          <div class="text-sm font-semibold text-slate-700 break-words font-sans" :class="{ 'uppercase tracking-wide': !toast.title }">
            {{ toast.message }}
          </div>
        </div>

        <button
          @click="removeToast(toast.id)"
          class="shrink-0 ml-2 text-slate-400 hover:text-slate-700 transition-colors p-1 rounded-md hover:bg-slate-100"
          aria-label="Close"
        >
          <X class="w-4 h-4" />
        </button>
      </div>
    </TransitionGroup>
  </div>
</template>

<script setup>
import { AlertCircle, AlertTriangle, CheckCircle, Info, X } from 'lucide-vue-next'
import { useToast } from '@/composables/useToast'

const { toasts, removeToast, pauseToast, resumeToast } = useToast()

function getIconBadgeClass(type) {
  switch (type) {
    case 'error':
    case 'danger':
      return 'bg-red-50 text-red-500'
    case 'warning':
    case 'warn':
      return 'bg-amber-50 text-amber-500'
    case 'success':
      return 'bg-emerald-50 text-emerald-500'
    case 'info':
    default:
      return 'bg-blue-50 text-blue-500'
  }
}

function getIcon(type) {
  switch (type) {
    case 'error':
    case 'danger':
      return AlertCircle
    case 'warning':
    case 'warn':
      return AlertTriangle
    case 'success':
      return CheckCircle
    case 'info':
    default:
      return Info
  }
}
</script>

<style scoped>
.toast-enter-active {
  transition: transform 220ms cubic-bezier(0.16, 1, 0.3, 1), opacity 220ms cubic-bezier(0.16, 1, 0.3, 1);
}
.toast-leave-active {
  transition: transform 140ms cubic-bezier(0.7, 0, 0.84, 0), opacity 140ms cubic-bezier(0.7, 0, 0.84, 0);
}
.toast-enter-from {
  opacity: 0;
  transform: translateX(24px) scale(0.96);
}
.toast-leave-to {
  opacity: 0;
  transform: translateX(24px) scale(0.96);
}
@media (prefers-reduced-motion: reduce) {
  .toast-enter-from,
  .toast-leave-to {
    transform: none;
  }
}
</style>
