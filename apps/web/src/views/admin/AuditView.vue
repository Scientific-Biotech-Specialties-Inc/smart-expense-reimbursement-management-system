<script setup>
import { ref, reactive, computed, watch, onMounted } from 'vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseUtilityToolbar from '@/components/base/BaseUtilityToolbar.vue'
import BasePagination from '@/components/base/BasePagination.vue'
import BaseAuditTrail from '@/components/base/BaseAuditTrail.vue'
import StatusBadge from '@/components/base/StatusBadge.vue'
import SkeletonLoader from '@/components/base/SkeletonLoader.vue'
import { apiFetch } from '@/utils/apiFetch'
import { formatDateTime } from '@/utils/formatters'
import { ChevronDown, ChevronUp, Download } from 'lucide-vue-next'

const filters = reactive({ employeeId: '', entityType: '', actionType: '', from: '', to: '' })
const searchQuery = ref('')
const sort = ref('newest')
const employees = ref([])
const actionTypes = ref([])
const logs = ref([])
const loading = ref(false)
const selected = ref(null)
const page = ref(1)
const perPage = 10
const total = ref(0)

const columns = [
  { key: 'created_at', label: 'Date', sortable: true },
  { key: 'owner_name', label: 'Employee' },
  { key: 'actor_name', label: 'Acted By' },
  { key: 'label', label: 'Action' },
  { key: 'entity_ref', label: 'Reference' },
  { key: 'ip_address', label: 'IP Address' },
]

const paginationFrom = computed(() => (total.value === 0 ? 0 : (page.value - 1) * perPage + 1))
const paginationTo = computed(() => Math.min(page.value * perPage, total.value))

function buildQuery(includePage = true) {
  const params = new URLSearchParams()
  if (filters.employeeId) params.set('employee_id', filters.employeeId)
  if (filters.entityType) params.set('entity_type', filters.entityType)
  if (filters.actionType) params.set('action_type', filters.actionType)
  if (filters.from) params.set('from', filters.from)
  if (filters.to) params.set('to', filters.to)
  if (searchQuery.value.trim()) params.set('search', searchQuery.value.trim())
  params.set('sort', sort.value)
  if (includePage) {
    params.set('page', page.value)
    params.set('per_page', perPage)
  }
  return params.toString()
}

async function fetchLogs() {
  loading.value = true
  try {
    const response = await apiFetch(`/api/serms/audit-logs?${buildQuery()}`)
    const body = await response.json()
    logs.value = (body.data || []).map((row) => ({
      ...row,
      owner_name: row.owner_name || '—',
      entity_ref: `${row.domain_label || row.entity_type} #${row.entity_id}`,
    }))
    total.value = body.total ?? logs.value.length
    page.value = body.current_page ?? page.value
  } finally {
    loading.value = false
  }
}

async function fetchEmployees() {
  const response = await apiFetch('/api/serms/audit-logs/employees')
  const body = await response.json()
  employees.value = body.data || []
  actionTypes.value = body.action_types || []
}

async function exportCsv() {
  const response = await apiFetch(`/api/serms/audit-logs/export?${buildQuery(false)}`)
  const blob = await response.blob()
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = 'audit-log.csv'
  link.click()
  URL.revokeObjectURL(url)
}

function resetAndFetch() {
  page.value = 1
  selected.value = null
  fetchLogs()
}

function toggleDateSort() {
  sort.value = sort.value === 'newest' ? 'oldest' : 'newest'
}

watch(filters, resetAndFetch)
watch(sort, resetAndFetch)

let searchDebounceTimer = null
watch(searchQuery, () => {
  if (searchDebounceTimer) clearTimeout(searchDebounceTimer)
  searchDebounceTimer = setTimeout(resetAndFetch, 300)
})

onMounted(() => {
  fetchEmployees()
  fetchLogs()
})
</script>

<template>
  <div class="flex flex-col w-full gap-6 mx-auto font-sans max-w-7xl">
    <!-- Page Header -->
    <section class="flex flex-col gap-4 md:flex-row md:items-end md:justify-between">
      <div class="min-w-0">
        <h1 class="text-2xl font-bold leading-tight font-heading text-slate-800">
          Audit & Compliance
        </h1>
        <p class="mt-1 text-sm text-slate-400">
          Immutable system activity logs per employee (request owner)
        </p>
      </div>
    </section>

    <!-- Standard Search & Filters Toolbar -->
    <BaseUtilityToolbar
      v-model:search="searchQuery"
      v-model:sort-value="sort"
      :sort-options="[
        { value: 'newest', label: 'Newest first' },
        { value: 'oldest', label: 'Oldest first' },
      ]"
      search-placeholder="Search by employee, action, or type..."
    >
      <template #extra-filters>
        <div class="space-y-3">
          <div class="space-y-1.5">
            <label for="audit-employee-filter" class="input-label">Employee</label>
            <select
              id="audit-employee-filter"
              v-model="filters.employeeId"
              data-testid="audit-employee-filter"
              class="input py-2 text-xs"
            >
              <option value="">All employees</option>
              <option v-for="emp in employees" :key="emp.id" :value="emp.id">{{ emp.name }}</option>
            </select>
          </div>

          <div class="space-y-1.5">
            <label for="audit-type-filter" class="input-label">Type</label>
            <select
              id="audit-type-filter"
              v-model="filters.entityType"
              class="input py-2 text-xs"
            >
              <option value="">All types</option>
              <option value="reimbursement">Reimbursement</option>
              <option value="cash_advance">Cash Advance</option>
              <option value="liquidation">Liquidation</option>
            </select>
          </div>

          <div class="space-y-1.5">
            <label for="audit-action-filter" class="input-label">Action</label>
            <select
              id="audit-action-filter"
              v-model="filters.actionType"
              class="input py-2 text-xs"
            >
              <option value="">All actions</option>
              <option v-for="action in actionTypes" :key="action" :value="action">
                {{ action.replaceAll('_', ' ') }}
              </option>
            </select>
          </div>

          <div class="grid grid-cols-2 gap-2">
            <div>
              <label for="audit-date-from" class="mb-1 block text-[11px] font-semibold text-slate-500">From</label>
              <input
                id="audit-date-from"
                v-model="filters.from"
                type="date"
                class="input py-2 text-xs tabular-nums"
              />
            </div>
            <div>
              <label for="audit-date-to" class="mb-1 block text-[11px] font-semibold text-slate-500">To</label>
              <input
                id="audit-date-to"
                v-model="filters.to"
                type="date"
                class="input py-2 text-xs tabular-nums"
              />
            </div>
          </div>
        </div>
      </template>

      <template #actions>
        <BaseButton variant="secondary" class="!py-1 !text-[10px]" @click="exportCsv">
          <Download class="w-3 h-3 mr-1.5" /> EXPORT TO CSV
        </BaseButton>
      </template>
    </BaseUtilityToolbar>

    <!-- Audit Log Table Card -->
    <section
      class="overflow-hidden bg-white border shadow-sm rounded-xl border-slate-200"
      aria-label="Audit Log"
    >
      <div class="flex flex-col gap-1 px-5 py-4 bg-white border-b border-slate-200 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h2 class="text-base font-bold leading-tight font-heading text-slate-800">
            Audit Log
          </h2>
          <p class="mt-0.5 text-xs text-slate-400">
            Every action on each employee's requests · click a row for detail
          </p>
        </div>
        <span class="kpi-label text-slate-400 tabular-nums">
          <template v-if="loading && !logs.length">Loading...</template>
          <template v-else-if="total === 0">Showing 0 records</template>
          <template v-else>Showing {{ paginationFrom }}-{{ paginationTo }} of {{ total }} records</template>
        </span>
      </div>

      <div class="overflow-x-auto">
        <table class="w-full text-left border-collapse min-w-[980px]">
          <thead>
            <tr class="border-b border-slate-200 bg-slate-50">
              <th
                v-for="column in columns"
                :key="column.key"
                class="px-5 py-4 text-[11px] font-bold uppercase tracking-[0.08em] leading-tight"
                :class="column.sortable ? 'text-accent' : 'text-slate-500'"
              >
                <button
                  v-if="column.sortable"
                  type="button"
                  class="inline-flex items-center gap-1.5 transition-colors hover:text-accent"
                  @click="toggleDateSort"
                >
                  <span class="leading-tight">{{ column.label }}</span>
                  <ChevronUp v-if="sort === 'oldest'" class="h-3.5 w-3.5 shrink-0" />
                  <ChevronDown v-else class="h-3.5 w-3.5 shrink-0" />
                </button>
                <span v-else>{{ column.label }}</span>
              </th>
            </tr>
          </thead>

          <tbody class="divide-y divide-slate-100">
            <template v-if="loading && !logs.length">
              <tr>
                <td :colspan="columns.length" class="p-5">
                  <SkeletonLoader variant="list" :rows="5" />
                </td>
              </tr>
            </template>

            <template v-else-if="logs.length === 0">
              <tr>
                <td :colspan="columns.length" class="px-5 py-8 text-sm text-center text-slate-500">
                  No audit logs match the selected filters.
                </td>
              </tr>
            </template>

            <template v-else>
              <tr
                v-for="row in logs"
                :key="row.id"
                class="transition-colors duration-150 ease-out group whitespace-nowrap hover:bg-slate-50/80 cursor-pointer"
                @click="selected = row"
              >
                <td class="px-5 py-5 text-sm tabular-nums text-slate-700 whitespace-nowrap">
                  {{ formatDateTime(row.created_at) }}
                </td>
                <td class="px-5 py-5 text-sm font-medium text-slate-800">
                  {{ row.owner_name }}
                </td>
                <td class="px-5 py-5 text-sm text-slate-800">
                  {{ row.actor_name }}
                  <span class="block text-xs text-slate-400">({{ row.actor_role }})</span>
                </td>
                <td class="px-5 py-5">
                  <StatusBadge :status="row.action_type" :label="row.label" :tone="row.tone" tier="medium" />
                </td>
                <td class="px-5 py-5 text-sm tabular-nums text-slate-700">
                  {{ row.entity_ref }}
                </td>
                <td class="px-5 py-5 text-sm tabular-nums text-slate-500">
                  {{ row.ip_address || '—' }}
                </td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>

      <BasePagination
        v-if="!loading && total > 0"
        :page="page"
        :page-size="perPage"
        :total="total"
        label="records"
        @update:page="page = $event; fetchLogs()"
      />
    </section>

    <!-- Row detail -->
    <div v-if="selected" data-testid="audit-log-detail" class="flex flex-col gap-2">
      <p class="text-[10px] font-bold uppercase tracking-widest text-slate-400">
        {{ selected.owner_name }} — {{ selected.entity_ref }} — {{ selected.action_type }}
      </p>
      <BaseAuditTrail :trail="[selected]" :show-domain-badge="true" />
    </div>
  </div>
</template>
