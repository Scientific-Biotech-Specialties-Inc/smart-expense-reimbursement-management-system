<script setup>
import { computed, onBeforeUnmount, onMounted, ref, useSlots } from "vue";
import { ArrowUpDown, Filter, Search } from "lucide-vue-next";
import BaseDropdownOptionList from "@/components/base/BaseDropdownOptionList.vue";

const props = defineProps({
  search: { type: String, default: "" },
  statusValue: { type: String, default: "All" },
  categoryValue: { type: String, default: "All" },
  statuses: { type: Array, default: () => [] },
  categories: { type: Array, default: () => [] },
  sortValue: { type: String, default: "" },
  sortOptions: { type: Array, default: () => [] },
  searchPlaceholder: {
    type: String,
    default: "Search requests, merchants, or IDs...",
  },
});

const emit = defineEmits([
  "update:search",
  "update:statusValue",
  "update:categoryValue",
  "update:sortValue",
]);

const slots = useSlots();
const isOpen = ref(false);
const isSortOpen = ref(false);
const root = ref(null);

const hasFilters = computed(
  () => props.statuses.length > 0 || props.categories.length > 0 || Boolean(slots["extra-filters"]),
);

const hasSort = computed(() => props.sortOptions.length > 0);

const normalizedSortOptions = computed(() => {
  return props.sortOptions.map((opt) => {
    if (typeof opt === "object" && opt !== null) {
      return { value: opt.value, label: opt.label || opt.value };
    }
    return { value: opt, label: opt };
  });
});

const currentSortLabel = computed(() => {
  if (!props.sortValue || props.sortValue === "newest") {
    return "Sort by";
  }
  const matched = normalizedSortOptions.value.find(
    (opt) => opt.value === props.sortValue,
  );
  return matched ? `Sort: ${matched.label}` : "Sort by";
});

const popoverWidthClass = computed(() =>
  (props.statuses.length > 0 && props.categories.length > 0) || Boolean(slots["extra-filters"])
    ? "w-[min(30rem,calc(100vw-2rem))]"
    : "w-56",
);

const filterSections = computed(() => {
  const sections = [];
  if (props.statuses.length > 0) {
    sections.push({
      key: "status",
      title: "Status",
      options: props.statuses,
      value: props.statusValue,
      onSelect: chooseStatus,
    });
  }
  if (props.categories.length > 0) {
    sections.push({
      key: "category",
      title: "Category",
      options: props.categories,
      value: props.categoryValue,
      onSelect: chooseCategory,
    });
  }
  return sections;
});

function closePopovers() {
  isOpen.value = false;
  isSortOpen.value = false;
}

function chooseStatus(status) {
  emit("update:statusValue", status);
}

function chooseCategory(category) {
  emit("update:categoryValue", category);
}

function chooseSort(sortVal) {
  emit("update:sortValue", sortVal);
  isSortOpen.value = false;
}

function toggleFilters() {
  if (!isOpen.value) {
    isSortOpen.value = false;
  }
  isOpen.value = !isOpen.value;
}

function toggleSort() {
  if (!isSortOpen.value) {
    isOpen.value = false;
  }
  isSortOpen.value = !isSortOpen.value;
}

function onDocumentClick(event) {
  if (!root.value || root.value.contains(event.target)) return;
  closePopovers();
}

onMounted(() => document.addEventListener("click", onDocumentClick));
onBeforeUnmount(() => document.removeEventListener("click", onDocumentClick));
</script>

<template>
  <div
    ref="root"
    class="relative flex w-full flex-col gap-2 sm:flex-row sm:items-center"
    @keydown.escape="closePopovers"
  >
    <div class="relative min-w-0 w-full max-w-lg">
      <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
      <input
        :value="search"
        class="input min-h-[42px] pl-9"
        :placeholder="searchPlaceholder"
        autocomplete="off"
        @input="emit('update:search', $event.target.value)"
      />
    </div>

    <div v-if="hasFilters" class="relative w-fit shrink-0">
      <button
        class="btn btn-secondary min-h-[42px] shrink-0 !px-4"
        type="button"
        aria-haspopup="true"
        :aria-expanded="isOpen"
        @click.stop="toggleFilters"
      >
        <Filter class="h-4 w-4" />
        Filters
      </button>

      <Transition
        enter-active-class="transition-[opacity,transform] duration-150 ease-out motion-reduce:transition-none"
        enter-from-class="scale-95 opacity-0"
        enter-to-class="scale-100 opacity-100"
        leave-active-class="transition-[opacity,transform] duration-100 ease-in motion-reduce:transition-none"
        leave-from-class="scale-100 opacity-100"
        leave-to-class="scale-95 opacity-0"
      >
        <div
          v-if="isOpen"
          class="absolute left-0 top-[calc(100%+0.5rem)] z-30 max-h-[75vh] origin-top-left overflow-y-auto rounded-xl border border-slate-200 bg-white p-1.5 shadow-xl scrollbar-none"
          :class="popoverWidthClass"
          @click.stop
        >
          <div
            v-if="filterSections.length"
            class="grid divide-y divide-slate-100 sm:divide-y-0"
            :class="filterSections.length > 1 ? 'sm:grid-cols-2 sm:divide-x' : 'grid-cols-1'"
          >
            <BaseDropdownOptionList
              v-for="(section, idx) in filterSections"
              :key="section.key"
              :title="section.title"
              :options="section.options"
              :model-value="section.value"
              :key-prefix="section.key"
              :class="
                filterSections.length > 1
                  ? idx === 0
                    ? 'pb-1.5 sm:pb-0 sm:pr-1.5'
                    : 'pt-1.5 sm:pt-0 sm:pl-1.5'
                  : ''
              "
              @update:model-value="section.onSelect"
            />
          </div>
          <div
            v-if="$slots['extra-filters']"
            :class="
              filterSections.length
                ? 'mt-1.5 border-t border-slate-100 px-2.5 pb-1.5 pt-2.5'
                : 'p-1.5'
            "
          >
            <slot name="extra-filters" />
          </div>
        </div>
      </Transition>
    </div>

    <!-- ── Sort Dropdown ── -->
    <div v-if="hasSort" class="relative w-fit shrink-0">
      <button
        class="btn btn-secondary min-h-[42px] shrink-0 !px-4"
        type="button"
        aria-haspopup="true"
        :aria-expanded="isSortOpen"
        @click.stop="toggleSort"
      >
        <ArrowUpDown class="h-4 w-4" />
        <span>{{ currentSortLabel }}</span>
      </button>

      <Transition
        enter-active-class="transition-[opacity,transform] duration-150 ease-out motion-reduce:transition-none"
        enter-from-class="scale-95 opacity-0"
        enter-to-class="scale-100 opacity-100"
        leave-active-class="transition-[opacity,transform] duration-100 ease-in motion-reduce:transition-none"
        leave-from-class="scale-100 opacity-100"
        leave-to-class="scale-95 opacity-0"
      >
        <div
          v-if="isSortOpen"
          class="absolute left-0 top-[calc(100%+0.5rem)] z-30 max-h-[75vh] w-56 origin-top-left overflow-y-auto rounded-xl border border-slate-200 bg-white p-1.5 shadow-xl scrollbar-none"
          @click.stop
        >
          <BaseDropdownOptionList
            title="Sort by"
            :options="normalizedSortOptions"
            :model-value="sortValue"
            key-prefix="sort"
            @update:model-value="chooseSort"
          />
        </div>
      </Transition>
    </div>

    <div v-if="$slots.actions" class="flex w-full shrink-0 sm:ml-auto sm:w-fit">
      <slot name="actions" />
    </div>
  </div>
</template>
