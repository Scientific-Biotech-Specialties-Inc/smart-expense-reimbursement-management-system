import { defineStore } from "pinia";
import { ref, computed } from "vue";
import { apiFetch } from "@/utils/apiFetch";

function unwrapPayload(payload) {
  return payload?.data ?? payload;
}

async function extractErrorMessage(response, fallback) {
  const errJson = await response.json().catch(() => ({}));
  if (errJson?.errors && typeof errJson.errors === "object") {
    const flattened = Object.values(errJson.errors).flat().filter(Boolean);
    if (flattened.length > 0) return flattened.join(" ");
  }
  return errJson?.message || fallback;
}

export const usePenaltyStore = defineStore("penalty", () => {
  const activeStrikesCount = ref(0);
  const strikeLimit = ref(3);
  const standing = ref("clear");
  const isPenalized = ref(false);
  const currentCycle = ref(1);
  const activeStrikes = ref([]);
  const historyStrikes = ref([]);
  const appeals = ref([]);
  const pendingAppeal = ref(null);
  const overdueMonetaryPenalties = ref({ total_amount: 0, records: [] });

  const adminOverview = ref({
    kpis: {
      penalized_count: 0,
      pending_appeals_count: 0,
      warning_count: 0,
      resolved_cycles_count: 0,
    },
    pending_appeals: [],
    standings: [],
  });
  const adminStrikes = ref([]);
  const selectedEmployeeDetail = ref(null);
  const isEmployeeDetailLoading = ref(false);
  const employeeDetailError = ref(null);
  let detailRequestSeq = 0;

  const isLoading = ref(false);
  const isAdminLoading = ref(false);
  const isSubmitting = ref(false);
  const error = ref(null);

  const hasLoaded = ref(false);

  const latestAppeal = computed(() => {
    if (pendingAppeal.value) return pendingAppeal.value;
    if (!Array.isArray(appeals.value) || appeals.value.length === 0) return null;
    return appeals.value[0];
  });

  function applyMySummary(data = {}) {
    activeStrikesCount.value = Number(data.active_strikes_count ?? 0);
    strikeLimit.value = Number(data.strike_limit ?? 3);
    standing.value = data.standing || "clear";
    isPenalized.value = Boolean(data.is_penalized);
    currentCycle.value = Number(data.current_cycle ?? 1);
    activeStrikes.value = Array.isArray(data.active_strikes) ? data.active_strikes : [];
    historyStrikes.value = Array.isArray(data.history_strikes) ? data.history_strikes : [];
    appeals.value = Array.isArray(data.appeals) ? data.appeals : [];
    pendingAppeal.value = data.pending_appeal ?? null;
    overdueMonetaryPenalties.value = {
      total_amount: Number(data.overdue_monetary_penalties?.total_amount ?? 0),
      records: Array.isArray(data.overdue_monetary_penalties?.records)
        ? data.overdue_monetary_penalties.records
        : [],
    };
    hasLoaded.value = true;
  }

  async function fetchMyPenalties() {
    isLoading.value = true;
    error.value = null;
    try {
      const response = await apiFetch("/api/serms/penalties/me");
      if (!response.ok) {
        const msg = await extractErrorMessage(response, "Failed to load compliance standing.");
        throw new Error(msg);
      }
      const json = await response.json();
      const data = unwrapPayload(json);
      applyMySummary(data);
      return data;
    } catch (err) {
      error.value = err?.message || "Failed to load compliance standing.";
      throw err;
    } finally {
      isLoading.value = false;
    }
  }

  async function submitAppeal(payload) {
    isSubmitting.value = true;
    error.value = null;
    try {
      let formData;
      if (payload instanceof FormData) {
        formData = payload;
      } else {
        formData = new FormData();
        formData.append("explanation", payload.explanation);
        if (payload.letter_file) {
          formData.append("letter_file", payload.letter_file);
        }
      }

      const response = await apiFetch("/api/serms/penalties/appeals", {
        method: "POST",
        body: formData,
      });

      if (!response.ok) {
        const msg = await extractErrorMessage(response, "Failed to submit appeal letter.");
        throw new Error(msg);
      }

      const json = await response.json();
      const created = unwrapPayload(json);
      await fetchMyPenalties();
      return created;
    } catch (err) {
      error.value = err?.message || "Failed to submit appeal letter.";
      throw err;
    } finally {
      isSubmitting.value = false;
    }
  }

  async function fetchAdminOverview({ search = "", standing: standingFilter = "" } = {}) {
    isAdminLoading.value = true;
    error.value = null;
    try {
      const params = new URLSearchParams();
      if (search && search.trim()) params.set("search", search.trim());
      if (standingFilter && standingFilter !== "all") {
        params.set("standing", standingFilter);
      } else if (standingFilter === "all") {
        params.set("standing", "all");
      }
      const qs = params.toString();
      const url = `/api/serms/penalties/admin/overview${qs ? `?${qs}` : ""}`;
      const response = await apiFetch(url);
      if (!response.ok) {
        const msg = await extractErrorMessage(response, "Failed to load penalty overview.");
        throw new Error(msg);
      }
      const json = await response.json();
      const data = unwrapPayload(json) || {};
      adminOverview.value = {
        kpis: {
          penalized_count: Number(data.kpis?.penalized_count ?? 0),
          pending_appeals_count: Number(data.kpis?.pending_appeals_count ?? 0),
          warning_count: Number(data.kpis?.warning_count ?? 0),
          resolved_cycles_count: Number(data.kpis?.resolved_cycles_count ?? 0),
        },
        pending_appeals: Array.isArray(data.pending_appeals) ? data.pending_appeals : [],
        standings: Array.isArray(data.standings) ? data.standings : [],
      };
      return adminOverview.value;
    } catch (err) {
      error.value = err?.message || "Failed to load penalty overview.";
      throw err;
    } finally {
      isAdminLoading.value = false;
    }
  }

  async function fetchAdminStrikes({ status = "", module = "", search = "" } = {}) {
    isAdminLoading.value = true;
    error.value = null;
    try {
      const params = new URLSearchParams();
      if (status && status !== "all") params.set("status", status);
      if (module && module !== "all") params.set("module", module);
      if (search && search.trim()) params.set("search", search.trim());
      const qs = params.toString();
      const url = `/api/serms/penalties/admin/strikes${qs ? `?${qs}` : ""}`;
      const response = await apiFetch(url);
      if (!response.ok) {
        const msg = await extractErrorMessage(response, "Failed to load strike history.");
        throw new Error(msg);
      }
      const json = await response.json();
      const data = unwrapPayload(json);
      adminStrikes.value = Array.isArray(data)
        ? data
        : Array.isArray(data?.strikes)
          ? data.strikes
          : [];
      return adminStrikes.value;
    } catch (err) {
      error.value = err?.message || "Failed to load strike history.";
      throw err;
    } finally {
      isAdminLoading.value = false;
    }
  }

  async function reviewAppeal(appealId, { decision, comment = "" }) {
    isSubmitting.value = true;
    error.value = null;
    try {
      const response = await apiFetch(`/api/serms/penalties/admin/appeals/${appealId}/review`, {
        method: "POST",
        body: JSON.stringify({ decision, comment }),
      });
      if (!response.ok) {
        const msg = await extractErrorMessage(response, "Failed to review appeal.");
        const err = new Error(msg);
        err.status = response.status;
        throw err;
      }
      const json = await response.json();
      return unwrapPayload(json);
    } catch (err) {
      error.value = err?.message || "Failed to review appeal.";
      throw err;
    } finally {
      isSubmitting.value = false;
    }
  }

  function clearSelectedEmployeeDetail() {
    detailRequestSeq += 1;
    selectedEmployeeDetail.value = null;
    isEmployeeDetailLoading.value = false;
    employeeDetailError.value = null;
  }

  async function fetchAdminEmployeeDetail(userId) {
    const seq = ++detailRequestSeq;
    isEmployeeDetailLoading.value = true;
    employeeDetailError.value = null;
    try {
      const response = await apiFetch(`/api/serms/penalties/admin/users/${userId}`);
      if (!response.ok) {
        const msg = await extractErrorMessage(response, "Failed to load employee penalty breakdown.");
        const err = new Error(msg);
        err.status = response.status;
        throw err;
      }
      const json = await response.json();
      const data = unwrapPayload(json);
      if (seq !== detailRequestSeq) {
        return selectedEmployeeDetail.value;
      }
      selectedEmployeeDetail.value = data;

      // Reconcile matching row in adminOverview.standings so background table stays in sync
      const targetUserId = Number(data?.user?.id ?? userId);
      if (Array.isArray(adminOverview.value.standings) && targetUserId > 0) {
        const idx = adminOverview.value.standings.findIndex(
          (row) => Number(row.user_id ?? row.id) === targetUserId,
        );
        if (idx !== -1) {
          const existing = adminOverview.value.standings[idx];
          adminOverview.value.standings[idx] = {
            ...existing,
            active_strikes_count: Number(data.active_strikes_count ?? existing.active_strikes_count ?? 0),
            standing: data.standing || existing.standing || "clear",
            is_penalized: Boolean(data.is_penalized),
            current_cycle: Number(data.current_cycle ?? existing.current_cycle ?? 1),
            total_strikes_count: Number(data.totals?.total_strikes_count ?? existing.total_strikes_count ?? 0),
            overdue_monetary_total: Number(
              data.totals?.overdue_monetary_total ?? existing.overdue_monetary_total ?? 0,
            ),
            overdue_monetary_count: Number(
              data.totals?.overdue_monetary_count ?? existing.overdue_monetary_count ?? 0,
            ),
            pending_appeal: data.pending_appeal ?? null,
          };
        }
      }

      return data;
    } catch (err) {
      if (seq === detailRequestSeq) {
        employeeDetailError.value = err?.message || "Failed to load employee penalty breakdown.";
      }
      throw err;
    } finally {
      if (seq === detailRequestSeq) {
        isEmployeeDetailLoading.value = false;
      }
    }
  }

  return {
    activeStrikesCount,
    strikeLimit,
    standing,
    isPenalized,
    currentCycle,
    activeStrikes,
    historyStrikes,
    appeals,
    pendingAppeal,
    latestAppeal,
    overdueMonetaryPenalties,
    adminOverview,
    adminStrikes,
    selectedEmployeeDetail,
    isEmployeeDetailLoading,
    employeeDetailError,
    isLoading,
    isAdminLoading,
    isSubmitting,
    error,
    hasLoaded,
    fetchMyPenalties,
    submitAppeal,
    fetchAdminOverview,
    fetchAdminStrikes,
    fetchAdminEmployeeDetail,
    clearSelectedEmployeeDetail,
    reviewAppeal,
  };
});
