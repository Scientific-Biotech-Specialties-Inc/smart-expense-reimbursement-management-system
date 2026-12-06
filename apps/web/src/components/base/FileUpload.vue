<script setup>
import { ref, onMounted, onBeforeUnmount } from 'vue'
import {
  AlertTriangle,
  FileText,
  PlusCircle,
  Trash2,
  UploadCloud,
  X,
  Layers,
  ChevronDown,
  RefreshCw,
} from 'lucide-vue-next'
import ReceiptQualityRejectionModal from '../reimbursements/ReceiptQualityRejectionModal.vue'
import { useLiquidationReceiptUploads } from '@/composables/useLiquidationReceiptUploads'

const props = defineProps({
  modelValue: { type: Array, default: () => [] },
  accept: { type: String, default: 'image/jpeg,image/png' },
  maxSizeMb: { type: Number, default: 2 },
})

const emit = defineEmits(['update:modelValue', 'ocr-result', 'upload-error'])

const isDragging = ref(false)
const showDropConfirmModal = ref(false)
const pendingDropFiles = ref([])
const isDropdownOpen = ref(false)
const selectDropdownRef = ref(null)
const addMoreDropdownRef = ref(null)

const {
  files,
  localError,
  fileInput,
  uploadMode,
  qualityRejection,
  clearQualityRejection,
  handleRetake,
  validateFiles,
  enqueueValidFiles,
  processFiles,
  triggerFileInput,
  onFileInput,
  hydrateEntry,
  startPolling,
  retryOcr,
  removeFile,
  cleanupUploadedFiles,
} = useLiquidationReceiptUploads({
  getReceipts: () => props.modelValue,
  onUpdateReceipts: (next) => emit('update:modelValue', next),
  onUploadError: (payload) => emit('upload-error', payload),
  onOcrResult: (ocrData) => emit('ocr-result', ocrData),
  getMaxSizeMb: () => props.maxSizeMb,
})

function handleWindowClick(event) {
  const isInsideSelect = selectDropdownRef.value && selectDropdownRef.value.contains(event.target)
  const isInsideAddMore = addMoreDropdownRef.value && addMoreDropdownRef.value.contains(event.target)
  if (!isInsideSelect && !isInsideAddMore) {
    isDropdownOpen.value = false
  }
}

onMounted(() => {
  window.addEventListener('click', handleWindowClick)
})

onBeforeUnmount(() => {
  window.removeEventListener('click', handleWindowClick)
})

function formatSize(bytes) {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
}

function handleConfirmDrop(mode) {
  showDropConfirmModal.value = false
  if (pendingDropFiles.value.length > 0) {
    enqueueValidFiles(pendingDropFiles.value, mode)
  }
  pendingDropFiles.value = []
}

function onDrop(event) {
  isDragging.value = false
  const droppedFiles = validateFiles(Array.from(event.dataTransfer.files))
  if (droppedFiles.length > 1) {
    pendingDropFiles.value = droppedFiles
    showDropConfirmModal.value = true
  } else if (droppedFiles.length === 1) {
    enqueueValidFiles(droppedFiles, 'single')
  }
}

defineExpose({ retryOcr, startPolling, hydrateEntry, cleanupUploadedFiles, processFiles, files })
</script>

<template>
  <div class="flex flex-col gap-4 font-sans">
    <input
      ref="fileInput"
      type="file"
      :accept="accept"
      :multiple="uploadMode === 'multi'"
      class="hidden"
      @change="onFileInput"
    />

    <section v-if="files.length === 0" class="rounded-xl border border-slate-200 bg-white p-4">
      <div class="mb-4">
        <h3 class="text-sm font-semibold text-slate-700">Upload Receipts</h3>
      </div>

      <div
        :class="[
          'flex min-h-[260px] w-full flex-col items-center justify-center rounded-xl border-2 border-dashed p-8 text-center transition-colors',
          isDragging
            ? 'border-accent bg-accent/5'
            : 'border-slate-200 bg-slate-50/60',
        ]"
        @dragover.prevent="isDragging = true"
        @dragleave="isDragging = false"
        @drop.prevent="onDrop"
      >
        <span class="mb-4 inline-flex h-16 w-16 items-center justify-center rounded-2xl bg-accent/10 text-accent">
          <UploadCloud class="h-8 w-8" />
        </span>
        <h4 class="font-heading text-base font-bold text-slate-800">
          Drag and drop receipt images here, or choose an option
        </h4>
        <p class="mt-1 text-sm text-slate-400">
          Supports: JPG, PNG (Max {{ maxSizeMb }}MB per file)
        </p>
        <p class="mt-4 flex items-center gap-2 text-sm font-bold text-danger">
          <AlertTriangle class="h-4 w-4" />
          At least 1 receipt is required to proceed
        </p>
        <div class="mt-6">
          <div ref="selectDropdownRef" class="relative inline-block text-left" @click.stop>
            <div>
              <button
                @click.stop="isDropdownOpen = !isDropdownOpen"
                class="inline-flex h-9 items-center justify-center gap-2 rounded-lg bg-primary px-4 text-xs font-bold text-white transition-colors hover:bg-primary/90 focus:outline-none"
              >
                <UploadCloud class="h-3.5 w-3.5" />
                Select Files
                <ChevronDown class="w-3.5 h-3.5 ml-1 -mr-1" aria-hidden="true" />
              </button>
            </div>

            <transition
              enter-active-class="transition duration-100 ease-out"
              enter-from-class="transform scale-95 opacity-0"
              enter-to-class="transform scale-100 opacity-100"
              leave-active-class="transition duration-75 ease-in"
              leave-from-class="transform scale-100 opacity-100"
              leave-to-class="transform scale-95 opacity-0"
            >
              <div
                v-if="isDropdownOpen"
                class="absolute z-10 w-48 mt-2 origin-top right-1/2 translate-x-1/2 bg-white divide-y divide-gray-100 rounded-md shadow-lg ring-1 ring-black ring-opacity-5 focus:outline-none"
              >
                <div class="px-1 py-1">
                  <button
                    class="group flex w-full items-center rounded-md px-2 py-2 text-xs font-bold text-gray-900 hover:bg-accent hover:text-white"
                    @click="triggerFileInput('single'); isDropdownOpen = false"
                  >
                    <UploadCloud class="mr-2 h-4 w-4 text-accent group-hover:text-white" aria-hidden="true" />
                    Single Receipt
                  </button>
                  <button
                    class="group flex w-full items-center rounded-md px-2 py-2 text-xs font-bold text-gray-900 hover:bg-accent hover:text-white"
                    @click="triggerFileInput('multi'); isDropdownOpen = false"
                  >
                    <Layers class="mr-2 h-4 w-4 text-accent group-hover:text-white" aria-hidden="true" />
                    Multi Receipt
                  </button>
                </div>
              </div>
            </transition>
          </div>
        </div>
      </div>
    </section>

    <section v-else class="rounded-xl border border-slate-200 bg-white p-4">
      <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h3 class="text-sm font-semibold text-slate-700">Receipts ({{ files.length }})</h3>
        </div>
        <div class="flex items-center gap-2">
          <div ref="addMoreDropdownRef" class="relative inline-block text-left" @click.stop>
            <div>
              <button
                @click.stop="isDropdownOpen = !isDropdownOpen"
                class="inline-flex h-9 items-center justify-center gap-2 rounded-lg bg-white border border-slate-300 px-3.5 text-xs font-bold text-slate-700 transition-colors hover:bg-slate-50 focus:outline-none"
              >
                <PlusCircle class="h-3.5 w-3.5" />
                Add More Receipts
                <ChevronDown class="w-3.5 h-3.5 ml-1 -mr-1" aria-hidden="true" />
              </button>
            </div>
            <transition
              enter-active-class="transition duration-100 ease-out"
              enter-from-class="transform scale-95 opacity-0"
              enter-to-class="transform scale-100 opacity-100"
              leave-active-class="transition duration-75 ease-in"
              leave-from-class="transform scale-100 opacity-100"
              leave-to-class="transform scale-95 opacity-0"
            >
              <div
                v-if="isDropdownOpen"
                class="absolute z-10 w-48 mt-2 origin-top-right right-0 bg-white divide-y divide-gray-100 rounded-md shadow-lg ring-1 ring-black ring-opacity-5 focus:outline-none"
              >
                <div class="px-1 py-1">
                  <button
                    class="group flex w-full items-center rounded-md px-2 py-2 text-xs font-bold text-gray-900 hover:bg-accent hover:text-white"
                    @click="triggerFileInput('single'); isDropdownOpen = false"
                  >
                    <UploadCloud class="mr-2 h-4 w-4 text-accent group-hover:text-white" aria-hidden="true" />
                    Single Receipt
                  </button>
                  <button
                    class="group flex w-full items-center rounded-md px-2 py-2 text-xs font-bold text-gray-900 hover:bg-accent hover:text-white"
                    @click="triggerFileInput('multi'); isDropdownOpen = false"
                  >
                    <Layers class="mr-2 h-4 w-4 text-accent group-hover:text-white" aria-hidden="true" />
                    Multi Receipt
                  </button>
                </div>
              </div>
            </transition>
          </div>
        </div>
      </div>

      <div
        :class="[
          'mb-4 flex min-h-[120px] flex-col items-center justify-center rounded-xl border border-dashed p-5 text-center transition-colors',
          isDragging ? 'border-accent bg-accent/5' : 'border-slate-200 bg-slate-50/60',
        ]"
        @dragover.prevent="isDragging = true"
        @dragleave="isDragging = false"
        @drop.prevent="onDrop"
      >
        <UploadCloud :class="['h-5 w-5', isDragging ? 'text-accent' : 'text-slate-400']" />
        <p class="mt-2 text-xs font-bold text-slate-500">
          Drop more receipts here
        </p>
      </div>
    </section>

    <Transition name="fade">
      <div
        v-if="localError"
        class="flex items-center justify-between rounded-lg border border-red-200 bg-red-50 p-3 text-xs text-red-700"
      >
        <span>{{ localError }}</span>
        <button class="hover:text-danger-700" type="button" @click="localError = null">
          <X class="h-3.5 w-3.5" />
        </button>
      </div>
    </Transition>

    <TransitionGroup v-if="files.length > 0" name="file-list" tag="div" class="flex flex-col gap-3">
      <div
        v-for="(entry, index) in files"
        :key="entry.localId || entry.id || (entry.name + index)"
        class="flex items-center gap-3 rounded-xl border border-accent/15 bg-accent-50/20 p-3"
      >
        <div class="relative flex h-14 w-14 flex-shrink-0 items-center justify-center rounded-lg border border-slate-200 bg-white">
          <template v-if="entry.previews?.length > 0">
            <div
              v-for="(preview, idx) in entry.previews.slice(0, 3)"
              :key="idx"
              class="absolute h-full w-full rounded-lg overflow-hidden border border-slate-200 bg-white shadow-sm transition-transform"
              :style="{ transform: `translate(${idx * 4}px, ${idx * 4}px)`, zIndex: 10 - idx }"
            >
              <img v-if="preview" :src="preview" class="h-full w-full object-cover" alt="" />
              <FileText v-else class="h-5 w-5 text-slate-300 m-auto mt-4" />
            </div>
            <div v-if="entry.previews.length > 3" class="absolute -bottom-1 -right-1 z-20 rounded bg-slate-800 px-1 text-[8px] font-bold text-white">
              +{{ entry.previews.length - 3 }}
            </div>
          </template>
          <FileText v-else class="h-5 w-5 text-slate-300" />

          <div v-if="entry.ocrStatus === 'processing'" class="absolute inset-0 z-30 pointer-events-none rounded-lg overflow-hidden">
            <div class="h-0.5 w-full bg-accent/80 animate-scan"></div>
            <div class="absolute inset-0 bg-accent/5"></div>
          </div>
        </div>

        <div class="min-w-0 flex-1">
          <div class="flex items-center justify-between gap-3">
            <p class="truncate text-xs font-bold text-slate-700">{{ entry.name }}</p>
            <span class="shrink-0 text-xs text-slate-400">{{ formatSize(entry.size) }}</span>
          </div>

          <div
            v-if="entry.ocrStatus === 'processing'"
            class="mt-1 flex items-center gap-1.5 text-xs text-slate-500"
          >
            <span
              class="h-2.5 w-2.5 rounded-full border-2 border-current border-t-transparent animate-spin"
              aria-hidden="true"
            />
            Processing — OCR running...
          </div>
          <div v-else-if="entry.ocrStatus === 'rejected'" class="mt-1 flex flex-col gap-1">
            <span class="text-xs font-semibold text-amber-600">Rejected: {{ entry.rejectionReason || entry.rejectionCode || 'Image quality issue' }}</span>
            <span v-if="entry.rejectionCode === 'duplicate'" class="text-[10px] text-amber-500">Duplicate receipt detected.</span>
          </div>
          <div v-else-if="entry.ocrStatus === 'failed'" class="mt-1 flex flex-col gap-1">
            <span class="text-xs font-semibold text-danger">OCR failed: {{ entry.rejectionReason || 'Could not process. Please retry.' }}</span>
          </div>
          <div v-else-if="entry.ocrStatus === 'done' && entry.ocrData" class="mt-1 flex flex-wrap items-center gap-2">
            <span class="text-xs font-medium text-slate-600">
              PHP {{ Number(entry.ocrData.amount).toLocaleString() }}
            </span>
            <span v-if="entry.ocrData.confidence" class="rounded bg-emerald-50 px-1.5 py-0.5 text-[10px] font-bold text-emerald-700">{{ entry.ocrData.confidence }}% confidence</span>
          </div>
        </div>

        <div class="flex shrink-0 items-center gap-1.5">
          <button
            v-if="entry.ocrStatus === 'failed'"
            class="inline-flex h-8 items-center justify-center gap-1.5 rounded-lg border border-amber-200 bg-amber-50 px-2.5 text-xs font-bold text-amber-700 transition-colors hover:bg-amber-100"
            type="button"
            @click="retryOcr(entry)"
          >
            <RefreshCw class="h-3.5 w-3.5" />
            Retry OCR
          </button>
          <button
            class="inline-flex h-8 w-fit shrink-0 items-center justify-center gap-1.5 rounded-lg border border-red-200 bg-red-50 px-2.5 text-xs font-bold text-danger transition-colors hover:bg-red-100"
            type="button"
            @click="removeFile(index)"
          >
            <Trash2 class="h-3.5 w-3.5" />
            Delete
          </button>
        </div>
      </div>
    </TransitionGroup>

    <ConfirmModal
      :is-open="showDropConfirmModal"
      title="Multiple Files Dropped"
      message="You dropped multiple files. Are these separate receipts or pages of a single receipt?"
      confirm-text="Single Multi-Page Receipt"
      cancel-text="Separate Receipts"
      @confirm="handleConfirmDrop('multi')"
      @close="handleConfirmDrop('single')"
    />

    <ReceiptQualityRejectionModal
      :is-open="!!qualityRejection"
      :rejected-file="qualityRejection?.file ?? null"
      :rejection-code="qualityRejection?.rejectionCode ?? ''"
      :rejection-reason="qualityRejection?.rejectionReason ?? ''"
      :show-segmented-option="false"
      @retake="handleRetake"
      @close="clearQualityRejection"
    />
  </div>
</template>

<style scoped>
.file-list-enter-active,
.file-list-leave-active {
  transition: opacity 0.15s linear;
}

.file-list-enter-from,
.file-list-leave-to {
  opacity: 0;
}

@keyframes scan {
  0% {
    transform: translateY(0);
    opacity: 0;
  }
  10% {
    opacity: 1;
  }
  90% {
    opacity: 1;
  }
  100% {
    transform: translateY(56px);
    opacity: 0;
  }
}

.animate-scan {
  animation: scan 1.5s linear infinite;
}
</style>
