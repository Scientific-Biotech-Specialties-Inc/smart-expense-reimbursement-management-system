<script setup>
import { ref, watch } from 'vue';
import { Eye, EyeOff } from 'lucide-vue-next';
import { useAuthStore } from "@/stores/auth";
import BaseModal from "./BaseModal.vue";
import BaseButton from "./BaseButton.vue";

const props = defineProps({
  modelValue: {
    type: Boolean,
    required: true
  },
  title: {
    type: String,
    default: "Delete Receipt"
  },
  message: {
    type: String,
    default: "This action cannot be undone. Enter your password to delete."
  },
  loading: {
    type: Boolean,
    default: false,
  },
  isSubmitting: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits(['update:modelValue', 'confirm']);

const auth = useAuthStore();
const password = ref("");
const showPassword = ref(false);

watch(() => props.modelValue, (newVal) => {
  if (newVal) {
    password.value = "";
    showPassword.value = false;
  }
});

function handleConfirm() {
  if (props.loading || props.isSubmitting) return;
  if (password.value) {
    emit('confirm', password.value);
  }
}

function close() {
  if (props.loading || props.isSubmitting) return;
  emit('update:modelValue', false);
}
</script>

<template>
  <BaseModal
    :is-open="modelValue"
    @close="close"
    max-width-class="max-w-sm"
    content-class="!p-0 gap-0 overflow-hidden"
  >
    <!-- Header -->
    <div class="border-b border-slate-200 bg-red-50/80 px-6 py-4">
      <h3 class="font-heading text-lg font-bold tracking-tight text-red-700">
        {{ title }}
      </h3>
    </div>

    <!-- Body -->
    <div class="px-6 pt-4 pb-5 flex flex-col gap-3.5">
      <p class="text-sm text-slate-600 leading-relaxed">
        {{ message }}
      </p>

      <input
        type="text"
        :value="auth.user?.email"
        autocomplete="username"
        tabindex="-1"
        aria-hidden="true"
        class="sr-only"
      />
      <div class="space-y-1.5">
        <label class="block text-xs font-medium text-slate-700">Password</label>
        <div class="relative">
          <input
            :type="showPassword ? 'text' : 'password'"
            class="input w-full pr-10"
            v-model="password"
            :disabled="loading || isSubmitting"
            placeholder="Enter your password"
            autocomplete="current-password"
            @keyup.enter="handleConfirm"
          />
          <button
            type="button"
            @click="showPassword = !showPassword"
            class="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 transition-colors"
            :aria-label="showPassword ? 'Hide password' : 'Show password'"
            tabindex="-1"
          >
            <Eye v-if="!showPassword" class="w-4 h-4" />
            <EyeOff v-else class="w-4 h-4" />
          </button>
        </div>
      </div>

      <!-- Right-Aligned Action Footer -->
      <div class="flex items-center justify-end gap-2 mt-1 pt-3 border-t border-slate-100">
        <BaseButton
          variant="secondary"
          class="px-4 min-h-9"
          :disabled="loading || isSubmitting"
          @click="close"
        >
          Cancel
        </BaseButton>
        <BaseButton
          variant="destructive"
          class="px-5 min-h-9"
          :disabled="password.length === 0 || loading || isSubmitting"
          :loading="loading || isSubmitting"
          @click="handleConfirm"
        >
          Delete
        </BaseButton>
      </div>
    </div>
  </BaseModal>
</template>
