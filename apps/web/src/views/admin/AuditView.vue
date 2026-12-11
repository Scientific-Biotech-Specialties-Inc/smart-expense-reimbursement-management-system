<script setup>
import { ref, reactive, watch, onMounted } from 'vue'
import BaseTable from '@/components/base/BaseTable.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseAuditTrail from '@/components/base/BaseAuditTrail.vue'
import { apiFetch } from '@/utils/apiFetch'
import { formatDateTime } from '@/utils/formatters'
import { Download } from 'lucide-vue-next'

const actionTypes = ref([])

const filters = reactive({ employeeId: '', entityType: '', actionType: '', from: '', to: '' })
const employees = ref([])
const logs = ref([])
const loading = ref(false)
const selected = ref(null)
const page = ref(1)
const lastPage = ref(1)
const total = ref(0)
const perPage = 25

const columns = [
  { key: 'created_at', label: 'DATE', sortable: true, cellClass: 'text-slate-400 font-mono whitespace-nowrap' },
  { key: 'owner_name', label: 'EMPLOYEE', sortable: true, cellClass: 'font-bold text-slate-700' },
  { key: 'actor_name', label: 'ACTED BY', sortable: true },
  { key: 'label', label: 'ACTION', sortable: true },
  { key: 'entity_ref', label: 'REFERENCE', sortable: false, cellClass: 'font-mono' },
  { key: 'ip_address', label: 'IP ADDRESS', sortable: false, cellClass: 'text-slate-400 font-mono' },
]

function toneClasses(tone) {
  switch (tone) {
    case 'success': return 'border-emerald-500/70 text-emerald-700 bg-emerald-50/60'
    case 'warning': return 'border-amber-500/70 text-amber-700 bg-amber-50/60'
    case 'danger': return 'border-rose-500/70 text-rose-700 bg-rose-50/60'
    default: return 'border-slate-300 text-slate-700 bg-slate-50'
  }
}

function buildQuery(includePage = true) {
  const params = new URLSearchParams()
  if (filters.employeeId) params.set('employee_id', filters.employeeId)
  if (filters.entityType) params.set('entity_type', filters.entityType)
  if (filters.actionType) params.set('action_type', filters.actionType)
  if (filters.from) params.set('from', filters.from)
  if (filters.to) params.set('to', filters.to)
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
    lastPage.value = body.last_page ?? 1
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

function changePage(next) {
  page.value = next
  fetchLogs()
}

watch(filters, () => {
  page.value = 1
  selected.value = null
  fetchLogs()
})

onMounted(() => {
  fetchEmployees()
  fetchLogs()
})
</script>

<template>
  <div class="flex flex-col gap-6 font-sans">
    <div class="flex flex-col gap-4 md:flex-row md:items-end md:justify-between">
      <div class="min-w-0">
        <h1 class="font-heading text-2xl font-bold leading-tight text-slate-800">
          Audit & Compliance
        </h1>
        <p class="mt-1 text-sm text-slate-400">
          Immutable system activity logs per employee (request owner)
        </p>
      </div>
      <BaseButton variant="secondary" class="!py-1 !text-[10px]" @click="exportCsv">
        <Download class="w-3 h-3 mr-1.5" /> EXPORT_CSV
      </BaseButton>
    </div>

    <!-- Filters -->
    <div class="flex flex-wrap items-end gap-3">
      <label class="flex flex-col gap-1">
        <span class="text-[9px] font-bold uppercase tracking-widest text-slate-400">Employee</span>
        <select
          v-model="filters.employeeId"
          data-testid="audit-employee-filter"
          class="input !py-1.5 text-[11px] font-bold bg-slate-50 border-slate-200 min-w-[180px]"
        >
          <option value="">All employees</option>
          <option v-for="emp in employees" :key="emp.id" :value="emp.id">{{ emp.name }}</option>
        </select>
      </label>
      <label class="flex flex-col gap-1">
        <span class="text-[9px] font-bold uppercase tracking-widest text-slate-400">Type</span>
        <select v-model="filters.entityType" class="input !py-1.5 text-[11px] font-bold bg-slate-50 border-slate-200 min-w-[140px]">
          <option value="">All types</option>
          <option value="reimbursement">Reimbursement</option>
          <option value="cash_advance">Cash Advance</option>
          <option value="liquidation">Liquidation</option>
        </select>
      </label>
      <label class="flex flex-col gap-1">
        <span class="text-[9px] font-bold uppercase tracking-widest text-slate-400">Action</span>
        <select v-model="filters.actionType" class="input !py-1.5 text-[11px] font-bold bg-slate-50 border-slate-200 min-w-[200px]">
          <option value="">All actions</option>
          <option v-for="action in actionTypes" :key="action" :value="action">
            {{ action.replaceAll('_', ' ') }}
          </option>
        </select>
      </label>
      <label class="flex flex-col gap-1">
        <span class="text-[9px] font-bold uppercase tracking-widest text-slate-400">From</span>
        <input v-model="filters.from" type="date" class="input !py-1.5 text-[11px] font-bold bg-slate-50 border-slate-200" />
      </label>
      <label class="flex flex-col gap-1">
        <span class="text-[9px] font-bold uppercase tracking-widest text-slate-400">To</span>
        <input v-model="filters.to" type="date" class="input !py-1.5 text-[11px] font-bold bg-slate-50 border-slate-200" />
      </label>
    </div>

    <BaseTable :columns="columns" :rows="logs" :loading="loading" :page-size="perPage" @row-click="selected = $event">
      <template #cell-created_at="{ value }">
        <span class="whitespace-nowrap">{{ formatDateTime(value) }}</span>
      </template>
      <template #cell-actor_name="{ row }">
        <span>{{ row.actor_name }} <span class="text-slate-400 text-[10px]">({{ row.actor_role }})</span></span>
      </template>
      <template #cell-label="{ row }">
        <span :class="['text-[9px] font-bold uppercase py-0.5 px-1.5 border tracking-widest text-center whitespace-nowrap', toneClasses(row.tone)]">
          {{ row.label }}
        </span>
      </template>
      <template #cell-ip_address="{ value }">
        <span>{{ value || '—' }}</span>
      </template>
    </BaseTable>

    <!-- Server-side pager (BaseTable paginates only the fetched page) -->
    <div class="flex items-center justify-between">
      <span class="text-xs font-semibold text-slate-500">{{ total }} records</span>
      <div class="flex items-center gap-1.5">
        <BaseButton variant="secondary" size="sm" :disabled="page <= 1 || loading" @click="changePage(page - 1)">Previous</BaseButton>
        <span class="px-2 text-xs font-medium text-slate-600">Page {{ page }} of {{ lastPage }}</span>
        <BaseButton variant="secondary" size="sm" :disabled="page >= lastPage || loading" @click="changePage(page + 1)">Next</BaseButton>
      </div>
    </div>

    <!-- Row detail -->
    <div v-if="selected" data-testid="audit-log-detail" class="flex flex-col gap-2">
      <p class="text-[10px] font-bold uppercase tracking-widest text-slate-400">
        {{ selected.owner_name }} — {{ selected.entity_ref }} — {{ selected.action_type }}
      </p>
      <BaseAuditTrail :trail="[selected]" :show-domain-badge="true" />
    </div>
  </div>
</template>
