<script setup>
import { computed, ref, watch } from "vue";
import BaseModal from "@/components/base/BaseModal.vue";
import BaseModalTabs from "@/components/base/BaseModalTabs.vue";
import BaseAuditTrail from "@/components/base/BaseAuditTrail.vue";
import BaseButton from "@/components/base/BaseButton.vue";
import StatusBadge from "@/components/base/StatusBadge.vue";
import SkeletonLoader from "@/components/base/SkeletonLoader.vue";
import {
  formatPhpAmount,
  formatMediumDate,
  formatSourceModule,
  formatTriggerType,
  sanitizeAttachmentUrl,
  isPdfAttachment,
  isSelfPenaltyRecord,
} from "@/utils/penaltyFormatters";
import {
  X,
  ArrowRight,
  ExternalLink,
  Eye,
  AlertCircle,
  CheckCircle2,
} from "lucide-vue-next";

const CHARGES_CAP = 10;

const props = defineProps({
  isOpen: {
    type: Boolean,
    required: true,
  },
  detail: {
    type: Object,
    default: null,
  },
  isLoading: {
    type: Boolean,
    default: false,
  },
  error: {
    type: String,
    default: null,
  },
  currentAdminId: {
    type: [Number, String],
    default: null,
  },
});

const emit = defineEmits(["close", "review-appeal", "navigate-record"]);

const activeTab = ref("strikes");
const strikeStatusFilter = ref("all");
const expandedCharges = ref(false);
const previewAppealId = ref(null);

watch(
  () => [props.isOpen, props.detail?.user?.id],
  ([open]) => {
    if (open) {
      activeTab.value = "strikes";
      strikeStatusFilter.value = "all";
      expandedCharges.value = false;
      previewAppealId.value = null;
    }
  },
);

const employee = computed(() => props.detail?.user || null);
const activeStrikesCount = computed(() => Number(props.detail?.active_strikes_count ?? 0));
const strikeLimit = computed(() => Number(props.detail?.strike_limit ?? 3));
const standing = computed(() => props.detail?.standing || "clear");
const isPenalized = computed(
  () => Boolean(props.detail?.is_penalized) || activeStrikesCount.value >= strikeLimit.value,
);
const currentCycle = computed(() => Number(props.detail?.current_cycle ?? 1));
const totals = computed(() => props.detail?.totals || {});

const allStrikes = computed(() =>
  Array.isArray(props.detail?.all_strikes) ? props.detail.all_strikes : [],
);

const filteredStrikes = computed(() => {
  if (strikeStatusFilter.value === "active") {
    return allStrikes.value.filter((s) => s.status === "active");
  }
  if (strikeStatusFilter.value === "resolved") {
    return allStrikes.value.filter((s) => s.status !== "active");
  }
  return allStrikes.value;
});

const appeals = computed(() =>
  Array.isArray(props.detail?.appeals) ? props.detail.appeals : [],
);

const pendingAppeal = computed(() => props.detail?.pending_appeal || null);

const isOwnPendingAppeal = computed(() =>
  pendingAppeal.value ? isSelfPenaltyRecord(pendingAppeal.value, props.currentAdminId) : false,
);

const monetaryTotal = computed(
  () => Number(props.detail?.overdue_monetary_penalties?.total_amount ?? totals.value.overdue_monetary_total ?? 0),
);

const monetaryRecords = computed(() =>
  Array.isArray(props.detail?.overdue_monetary_penalties?.records)
    ? props.detail.overdue_monetary_penalties.records
    : [],
);

const visibleMonetaryRecords = computed(() =>
  expandedCharges.value || monetaryRecords.value.length <= CHARGES_CAP
    ? monetaryRecords.value
    : monetaryRecords.value.slice(0, CHARGES_CAP),
);

const auditTrail = computed(() =>
  Array.isArray(props.detail?.audit_trail) ? props.detail.audit_trail : [],
);

const modalTabs = computed(() => [
  { key: "strikes", label: "Strikes", count: allStrikes.value.length },
  { key: "appeals", label: "Appeals", count: appeals.value.length },
  { key: "charges", label: "Overdue Charges", count: monetaryRecords.value.length },
  { key: "audit", label: "Audit Trail", count: auditTrail.value.length },
]);

const employeeInitials = computed(() => {
  const name = String(employee.value?.name || "").trim();
  if (!name) return "EM";
  return name
    .split(/\s+/)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase() || "")
    .join("");
});

const meterBarClass = computed(() => {
  if (isPenalized.value) return "bg-red-600";
  if (activeStrikesCount.value > 0) return "bg-amber-500";
  return "bg-emerald-600";
});

function toggleAppealPreview(appealId) {
  previewAppealId.value = previewAppealId.value === appealId ? null : appealId;
}

function safeUrl(appeal) {
  return sanitizeAttachmentUrl(appeal?.letter_url);
}

function handleReviewAppeal(appeal) {
  if (!appeal || isSelfPenaltyRecord(appeal, props.currentAdminId)) return;
  emit("review-appeal", {
    ...appeal,
    user: appeal.user || employee.value || null,
  });
}
</script>

<template>
  <BaseModal
    :is-open="isOpen"
    max-width-class="max-w-4xl"
    content-class="w-[calc(100vw-1.5rem)] sm:w-full"
    z-index-class="z-50"
    title="Employee Penalty Breakdown"
    description="Inspect employee compliance strikes, appeal letters, overdue monetary charges, and audit trail."
    @close="emit('close')"
  >
    <div class="flex max-h-[88vh] flex-col font-sans text-slate-800">
      <!-- Header -->
      <div class="flex items-start justify-between gap-4 border-b border-slate-200 px-6 py-4">
        <div class="flex min-w-0 items-center gap-3.5">
          <div
            class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-slate-100 text-sm font-bold text-slate-700"
            aria-hidden="true"
          >
            {{ employeeInitials }}
          </div>
          <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2.5">
              <h2 class="truncate text-lg font-bold leading-tight text-slate-900">
                {{ employee?.name || "Employee Penalty Breakdown" }}
              </h2>
              <StatusBadge v-if="detail && !isLoading" :status="standing" tier="medium" />
            </div>
            <p v-if="employee" class="mt-0.5 truncate text-xs text-slate-500">
              <span>{{ employee.email }}</span>
              <span v-if="employee.department" class="mx-1.5">|</span>
              <span v-if="employee.department">{{ employee.department }}</span>
              <span v-if="employee.employee_id" class="mx-1.5">|</span>
              <span v-if="employee.employee_id" class="tabular-nums">{{ employee.employee_id }}</span>
            </p>
          </div>
        </div>

        <button
          type="button"
          aria-label="Close modal"
          class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-slate-500 transition-colors duration-150 ease-out hover:bg-slate-100 hover:text-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
          @click="emit('close')"
        >
          <X class="h-4 w-4" aria-hidden="true" />
        </button>
      </div>

      <!-- Scrollable Body -->
      <div class="flex-1 overflow-y-auto px-6 py-5 space-y-5 min-h-[320px]">
        <!-- Loading State -->
        <div v-if="isLoading && !detail" class="space-y-4">
          <SkeletonLoader variant="list" :rows="4" />
        </div>

        <!-- Error State -->
        <div
          v-else-if="error && !detail"
          role="alert"
          class="flex items-start gap-2.5 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800"
        >
          <AlertCircle class="mt-0.5 h-4 w-4 shrink-0 text-red-600" aria-hidden="true" />
          <span>{{ error }}</span>
        </div>

        <!-- Loaded Detail -->
        <template v-else-if="detail">
          <!-- 3-Strike Meter + Summary Strip -->
          <div class="rounded-xl bg-slate-50/80 p-4 space-y-4">
            <div>
              <div class="flex items-center justify-between text-xs font-semibold text-slate-600 mb-2">
                <span>Compliance Standing Meter</span>
                <span class="tabular-nums text-slate-800">
                  {{ activeStrikesCount }}/{{ strikeLimit }} active strikes
                </span>
              </div>
              <div
                class="grid grid-cols-3 gap-2"
                role="meter"
                :aria-valuenow="activeStrikesCount"
                aria-valuemin="0"
                :aria-valuemax="strikeLimit"
                aria-label="Employee active compliance strikes"
              >
                <div
                  v-for="slot in strikeLimit"
                  :key="slot"
                  class="h-2 rounded-full meter-segment"
                  :class="slot <= activeStrikesCount ? meterBarClass : 'bg-slate-200'"
                />
              </div>
            </div>

            <div class="grid grid-cols-2 gap-3 border-t border-slate-200 pt-3.5 sm:grid-cols-4">
              <div>
                <p class="text-xs font-medium text-slate-500">Active Strikes</p>
                <p class="mt-0.5 text-lg font-bold tabular-nums text-slate-900">
                  {{ activeStrikesCount }}/{{ strikeLimit }}
                </p>
              </div>
              <div>
                <p class="text-xs font-medium text-slate-500">Current Cycle</p>
                <p class="mt-0.5 text-lg font-bold tabular-nums text-slate-900">
                  Cycle {{ currentCycle }}
                </p>
              </div>
              <div>
                <p class="text-xs font-medium text-slate-500">Lifetime Strikes</p>
                <p class="mt-0.5 text-lg font-bold tabular-nums text-slate-900">
                  {{ totals.total_strikes_count ?? allStrikes.length }}
                </p>
              </div>
              <div>
                <p class="text-xs font-medium text-slate-500">Overdue Charges</p>
                <p class="mt-0.5 text-lg font-bold tabular-nums text-slate-900">
                  {{ formatPhpAmount(monetaryTotal) }}
                </p>
              </div>
            </div>
          </div>

          <!-- Self-Appeal Prohibition Notice -->
          <div
            v-if="pendingAppeal && isOwnPendingAppeal"
            role="alert"
            class="flex items-start gap-2 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-xs font-semibold text-red-800"
          >
            <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
            <span>Self-approval is prohibited. Another administrator must review your pending appeal.</span>
          </div>

          <!-- Modal Tabs -->
          <div class="space-y-4 border-t border-slate-200 pt-4">
            <BaseModalTabs v-model="activeTab" :tabs="modalTabs" />

            <!-- TAB 1: STRIKES -->
            <div v-if="activeTab === 'strikes'" class="space-y-3">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-xs font-medium text-slate-500">
                  Showing {{ filteredStrikes.length }} of {{ allStrikes.length }} compliance strike records
                </p>
                <select
                  v-model="strikeStatusFilter"
                  data-testid="modal-strike-status-filter"
                  aria-label="Filter employee strikes"
                  class="input py-1.5 text-xs w-36"
                >
                  <option value="all">All Strikes</option>
                  <option value="active">Active Only</option>
                  <option value="resolved">Resolved Only</option>
                </select>
              </div>

              <div
                v-if="filteredStrikes.length === 0"
                class="flex items-center gap-2.5 py-6 text-sm text-slate-500"
              >
                <CheckCircle2 class="h-4 w-4 text-emerald-600 shrink-0" aria-hidden="true" />
                <span>No compliance strikes recorded for this employee.</span>
              </div>

              <ul v-else class="divide-y divide-slate-200 border-t border-slate-200">
                <li
                  v-for="strike in filteredStrikes"
                  :key="strike.id"
                  class="flex flex-col gap-3 py-3.5 sm:flex-row sm:items-start sm:justify-between"
                >
                  <div class="min-w-0 space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                      <span class="text-sm font-semibold text-slate-900">
                        {{ formatTriggerType(strike.trigger_type) }}
                      </span>
                      <StatusBadge :status="strike.status || 'active'" tier="medium" />
                      <span class="text-xs text-slate-500 tabular-nums">
                        Cycle {{ strike.cycle_number }}
                      </span>
                    </div>
                    <p class="text-sm text-slate-700 break-words [overflow-wrap:anywhere]">
                      {{ strike.reason }}
                    </p>
                    <p class="text-xs text-slate-500">
                      <span>{{ formatSourceModule(strike.source_module) }}</span>
                      <span v-if="strike.source_reference" class="ml-1 tabular-nums">
                        ({{ strike.source_reference }})
                      </span>
                      <span class="mx-1.5">|</span>
                      <span>Issued {{ formatMediumDate(strike.created_at) }}</span>
                      <template v-if="strike.resolved_at">
                        <span class="mx-1.5">|</span>
                        <span>Resolved {{ formatMediumDate(strike.resolved_at) }}</span>
                      </template>
                    </p>
                    <p
                      v-if="strike.resolution_note"
                      class="text-xs text-slate-500 break-words [overflow-wrap:anywhere]"
                    >
                      Resolution note: {{ strike.resolution_note }}
                    </p>
                  </div>

                  <div v-if="strike.redirect_path" class="shrink-0">
                    <BaseButton
                      :data-testid="`strike-go-to-${strike.id}`"
                      variant="secondary"
                      size="sm"
                      @click="emit('navigate-record', strike.redirect_path)"
                    >
                      <span>Go to Record</span>
                      <ArrowRight class="h-3.5 w-3.5" aria-hidden="true" />
                    </BaseButton>
                  </div>
                </li>
              </ul>
            </div>

            <!-- TAB 2: APPEALS -->
            <div v-else-if="activeTab === 'appeals'" class="space-y-3">
              <p v-if="appeals.length === 0" class="py-6 text-sm text-slate-500">
                No compliance appeal letters submitted yet.
              </p>

              <ul v-else class="divide-y divide-slate-200 border-t border-slate-200">
                <li v-for="appeal in appeals" :key="appeal.id" class="py-4 space-y-2.5">
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex flex-wrap items-center gap-2">
                      <span class="text-sm font-semibold text-slate-900 tabular-nums">
                        Cycle {{ appeal.cycle_number }} Appeal Letter
                      </span>
                      <StatusBadge :status="appeal.status || 'pending'" tier="medium" />
                    </div>
                    <span class="text-xs text-slate-500">
                      Submitted {{ formatMediumDate(appeal.created_at) }}
                    </span>
                  </div>

                  <p class="rounded-lg bg-slate-50 p-3 text-sm text-slate-700 leading-relaxed break-words [overflow-wrap:anywhere]">
                    {{ appeal.explanation }}
                  </p>

                  <div
                    v-if="appeal.admin_comment || appeal.reviewed_at"
                    class="text-xs text-slate-600 space-y-0.5"
                  >
                    <p v-if="appeal.reviewed_at">
                      Reviewed {{ formatMediumDate(appeal.reviewed_at) }}
                      <template v-if="appeal.reviewed_by_name">
                        by {{ appeal.reviewed_by_name }}
                      </template>
                    </p>
                    <p v-if="appeal.admin_comment" class="break-words [overflow-wrap:anywhere]">
                      Reviewer comment: {{ appeal.admin_comment }}
                    </p>
                  </div>

                  <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                    <div v-if="safeUrl(appeal)" class="flex min-w-0 items-center gap-3 text-xs">
                      <span class="max-w-[220px] truncate font-medium text-slate-600">
                        {{ appeal.letter_file_name || "Letter Attachment" }}
                      </span>
                      <button
                        type="button"
                        class="inline-flex items-center gap-1 font-semibold text-primary hover:underline"
                        @click="toggleAppealPreview(appeal.id)"
                      >
                        <Eye class="h-3.5 w-3.5" aria-hidden="true" />
                        <span>{{ previewAppealId === appeal.id ? "Hide Preview" : "Preview" }}</span>
                      </button>
                      <a
                        :href="safeUrl(appeal)"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="inline-flex items-center gap-1 font-semibold text-primary hover:underline"
                      >
                        <span>Open File</span>
                        <ExternalLink class="h-3.5 w-3.5" aria-hidden="true" />
                      </a>
                    </div>

                    <BaseButton
                      v-if="appeal.status === 'pending'"
                      data-testid="modal-review-appeal-btn"
                      variant="primary"
                      size="sm"
                      :disabled="isSelfPenaltyRecord(appeal, currentAdminId)"
                      @click="handleReviewAppeal(appeal)"
                    >
                      <span>Review Letter</span>
                    </BaseButton>
                  </div>

                  <div v-if="previewAppealId === appeal.id && safeUrl(appeal)" class="pt-2">
                    <iframe
                      v-if="isPdfAttachment(appeal)"
                      :src="safeUrl(appeal)"
                      title="Submitted appeal PDF preview"
                      class="h-48 sm:h-60 w-full rounded-lg border border-slate-200 bg-white"
                    />
                    <img
                      v-else
                      :src="safeUrl(appeal)"
                      :alt="appeal.letter_file_name || 'Submitted appeal letter'"
                      class="max-h-60 w-full rounded-lg border border-slate-200 bg-slate-50 object-contain"
                    />
                  </div>
                </li>
              </ul>
            </div>

            <!-- TAB 3: OVERDUE MONETARY CHARGES -->
            <div v-else-if="activeTab === 'charges'" class="space-y-3">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-xs text-slate-500">
                  Append-only daily penalty ledger from overdue cash advance liquidations.
                </p>
                <span class="text-sm font-bold tabular-nums text-slate-900">
                  Total: {{ formatPhpAmount(monetaryTotal) }}
                </span>
              </div>

              <p v-if="monetaryRecords.length === 0" class="py-6 text-sm text-slate-500">
                No overdue monetary penalty charges recorded.
              </p>

              <template v-else>
                <div class="overflow-x-auto border-t border-slate-200">
                  <table class="table-base">
                    <thead>
                      <tr>
                        <th>Cash Advance Ref</th>
                        <th class="text-right">Days Overdue</th>
                        <th class="text-right">Penalty Amount</th>
                        <th>Recorded Date</th>
                        <th class="text-right">Action</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr
                        v-for="record in visibleMonetaryRecords"
                        :key="record.id"
                        data-testid="charge-row"
                      >
                        <td class="font-semibold tabular-nums text-slate-800">
                          {{ record.reference_no || `CA-${record.cash_advance_id}` }}
                        </td>
                        <td class="text-right tabular-nums">{{ record.days_overdue }}</td>
                        <td class="text-right font-semibold tabular-nums text-slate-900">
                          {{ formatPhpAmount(record.penalty_amount) }}
                        </td>
                        <td>{{ formatMediumDate(record.created_at) }}</td>
                        <td class="text-right">
                          <BaseButton
                            v-if="record.redirect_path"
                            variant="secondary"
                            size="sm"
                            @click="emit('navigate-record', record.redirect_path)"
                          >
                            <span>Go to Record</span>
                            <ArrowRight class="h-3.5 w-3.5" aria-hidden="true" />
                          </BaseButton>
                        </td>
                      </tr>
                    </tbody>
                  </table>
                </div>

                <div v-if="monetaryRecords.length > CHARGES_CAP" class="text-center pt-1">
                  <button
                    type="button"
                    data-testid="charges-expand-btn"
                    class="text-xs font-semibold text-primary hover:underline"
                    @click="expandedCharges = !expandedCharges"
                  >
                    {{
                      expandedCharges
                        ? "Show less"
                        : `Show all ${monetaryRecords.length} charges`
                    }}
                  </button>
                </div>
              </template>
            </div>

            <!-- TAB 4: AUDIT TRAIL -->
            <div v-else-if="activeTab === 'audit'">
              <BaseAuditTrail
                :trail="auditTrail"
                :entity-title="`${employee?.name || 'Employee'} - Penalty Compliance`"
                :show-domain-badge="true"
                :cap="6"
              />
            </div>
          </div>
        </template>
      </div>

      <!-- Footer -->
      <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 px-6 py-4">
        <BaseButton
          v-if="employee?.id"
          data-testid="modal-footer-financial-overview-btn"
          variant="secondary"
          @click="emit('navigate-record', `/admin/employees?user=${employee.id}`)"
        >
          <span>Financial Overview</span>
          <ArrowRight class="h-3.5 w-3.5" aria-hidden="true" />
        </BaseButton>
        <div class="flex flex-wrap items-center justify-end gap-3 ml-auto">
          <BaseButton variant="secondary" @click="emit('close')">
            Close
          </BaseButton>
          <BaseButton
            v-if="pendingAppeal"
            data-testid="modal-footer-review-appeal-btn"
            variant="primary"
            :disabled="isOwnPendingAppeal"
            @click="handleReviewAppeal(pendingAppeal)"
          >
            Review Pending Appeal
          </BaseButton>
        </div>
      </div>
    </div>
  </BaseModal>
</template>

<style scoped>
.meter-segment {
  transition: background-color 180ms cubic-bezier(0.22, 1, 0.36, 1);
}

@media (prefers-reduced-motion: reduce) {
  .meter-segment {
    transition: none;
  }
}
</style>
