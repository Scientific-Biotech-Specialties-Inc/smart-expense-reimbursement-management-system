import { defineStore } from "pinia";
import { ref } from "vue";
import { apiFetch } from "@/utils/apiFetch";
import { extractErrorMessage, unwrapPayload } from "@/utils/apiResponse";

export const usePenaltyStore = defineStore("penalty", () => {
  const activeStrikesCount = ref(0);
  const standing = ref("clear");
  const isPenalized = ref(false);
  const currentCycle = ref(1);
  const activeStrikes = ref([]);
  const historyStrikes = ref([]);
  const overdueMonetaryPenalties = ref({ total_amount: 0, records: [] });

  const adminOverview = ref({
    kpis: {
      penalized_count: 0,
      active_strikes_total: 0,
      auto_cleared_count: 0,
      overdue_monetary_total: 0,
    },
    standings: [],
  });
  const adminStrikes = ref([]);
  const selectedEmployeeDetail = ref(null);
  const isEmployeeDetailLoading = ref(false);
  const employeeDetailError = ref(null);
  let detailRequestSeq = 0;

  const isLoading = ref(false);
  const isAdminLoading = ref(false);
  const error = ref(null);

  const hasLoaded = ref(false);

  function applyMySummary(data = {}) {
    activeStrikesCount.value = Number(data.active_strikes_count ?? 0);
    standing.value = data.standing || (activeStrikesCount.value >= 1 ? "penalized" : "clear");
    isPenalized.value = Boolean(data.is_penalized ?? activeStrikesCount.value >= 1);
    currentCycle.value = Number(data.current_cycle ?? 1);
    activeStrikes.value = Array.isArray(data.active_strikes) ? data.active_strikes : [];
    historyStrikes.value = Array.isArray(data.history_strikes) ? data.history_strikes : [];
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
          active_strikes_total: Number(data.kpis?.active_strikes_total ?? 0),
          auto_cleared_count: Number(data.kpis?.auto_cleared_count ?? 0),
          overdue_monetary_total: Number(data.kpis?.overdue_monetary_total ?? 0),
        },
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
          const count = Number(data.active_strikes_count ?? existing.active_strikes_count ?? 0);
          adminOverview.value.standings[idx] = {
            ...existing,
            active_strikes_count: count,
            standing: data.standing || (count >= 1 ? "penalized" : "clear"),
            is_penalized: Boolean(data.is_penalized ?? count >= 1),
            current_cycle: Number(data.current_cycle ?? existing.current_cycle ?? 1),
            total_strikes_count: Number(data.totals?.total_strikes_count ?? existing.total_strikes_count ?? 0),
            overdue_monetary_total: Number(
              data.totals?.overdue_monetary_total ?? existing.overdue_monetary_total ?? 0,
            ),
            overdue_monetary_count: Number(
              data.totals?.overdue_monetary_count ?? existing.overdue_monetary_count ?? 0,
            ),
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
    standing,
    isPenalized,
    currentCycle,
    activeStrikes,
    historyStrikes,
    overdueMonetaryPenalties,
    adminOverview,
    adminStrikes,
    selectedEmployeeDetail,
    isEmployeeDetailLoading,
    employeeDetailError,
    isLoading,
    isAdminLoading,
    error,
    hasLoaded,
    fetchMyPenalties,
    fetchAdminOverview,
    fetchAdminStrikes,
    fetchAdminEmployeeDetail,
    clearSelectedEmployeeDetail,
  };
});
