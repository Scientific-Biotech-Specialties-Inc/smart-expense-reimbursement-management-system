import { defineStore } from "pinia";
import { ref } from "vue";
import { apiFetch } from "@/utils/apiFetch";
import { extractErrorMessage, unwrapPayload } from "@/utils/apiResponse";
import { withEncryptedPassword } from "@/utils/crypto";

export const usePenaltyStore = defineStore("penalty", () => {
  const activeStrikesCount = ref(0);
  const standing = ref("clear");
  const isPenalized = ref(false);
  const hasMonetaryHold = ref(false);
  const isCashAdvanceBlocked = ref(false);
  const currentCycle = ref(1);
  const activeStrikes = ref([]);
  const historyStrikes = ref([]);
  const overdueMonetaryPenalties = ref({
    total_amount: 0,
    accrued_total: 0,
    paid_total: 0,
    unpaid_total: 0,
    overdue_requests_count: 0,
    unsettled_requests_count: 0,
    count: 0,
    overdue_requests: [],
    records: [],
    payments: [],
    settlements: [],
    unpaid_advances: [],
  });
  const paymentChannels = ref([]);

  const adminOverview = ref({
    kpis: {
      penalized_count: 0,
      active_strikes_total: 0,
      auto_cleared_count: 0,
      overdue_monetary_total: 0,
      pending_settlements_count: 0,
    },
    standings: [],
  });
  const adminStrikes = ref([]);
  const adminSettlements = ref([]);
  const adminPaymentChannels = ref([]);
  const selectedEmployeeDetail = ref(null);
  const isEmployeeDetailLoading = ref(false);
  const employeeDetailError = ref(null);
  let detailRequestSeq = 0;
  let strikeTrailRequestSeq = 0;

  const isLoading = ref(false);
  const isAdminLoading = ref(false);
  const isSubmittingSettlement = ref(false);
  const error = ref(null);

  const hasLoaded = ref(false);

  function applyMySummary(data = {}) {
    activeStrikesCount.value = Number(data.active_strikes_count ?? 0);
    standing.value = data.standing || (activeStrikesCount.value >= 1 ? "penalized" : "clear");
    isPenalized.value = Boolean(data.is_penalized ?? activeStrikesCount.value >= 1);
    const mp = data.overdue_monetary_penalties || {};
    const unpaidTotal = Number(mp.unpaid_total ?? mp.total_amount ?? 0);
    hasMonetaryHold.value = Boolean(data.has_monetary_hold ?? unpaidTotal > 0);
    isCashAdvanceBlocked.value = Boolean(
      data.is_cash_advance_blocked ?? (isPenalized.value || hasMonetaryHold.value),
    );
    currentCycle.value = Number(data.current_cycle ?? 1);
    activeStrikes.value = Array.isArray(data.active_strikes) ? data.active_strikes : [];
    historyStrikes.value = Array.isArray(data.history_strikes) ? data.history_strikes : [];
    overdueMonetaryPenalties.value = {
      total_amount: unpaidTotal,
      accrued_total: Number(mp.accrued_total ?? unpaidTotal),
      paid_total: Number(mp.paid_total ?? 0),
      unpaid_total: unpaidTotal,
      overdue_requests_count: Number(
        mp.overdue_requests_count ?? (Array.isArray(mp.overdue_requests) ? mp.overdue_requests.length : 0),
      ),
      unsettled_requests_count: Number(mp.unsettled_requests_count ?? 0),
      count: Number(mp.count ?? (Array.isArray(mp.records) ? mp.records.length : 0)),
      overdue_requests: Array.isArray(mp.overdue_requests) ? mp.overdue_requests : [],
      records: Array.isArray(mp.records) ? mp.records : [],
      payments: Array.isArray(mp.payments) ? mp.payments : [],
      settlements: Array.isArray(mp.settlements) ? mp.settlements : [],
      unpaid_advances: Array.isArray(mp.unpaid_advances) ? mp.unpaid_advances : [],
    };
    if (Array.isArray(data.payment_channels)) {
      paymentChannels.value = data.payment_channels;
    }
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

  async function fetchMyStrikeAuditTrail(strikeId) {
    const seq = ++strikeTrailRequestSeq;
    const response = await apiFetch(
      `/api/serms/penalties/me/strikes/${strikeId}/audit-trail`
    );
    if (!response.ok) {
      const msg = await extractErrorMessage(response, "Failed to load strike audit trail.");
      throw new Error(msg);
    }
    const json = await response.json();
    const data = unwrapPayload(json);
    if (seq !== strikeTrailRequestSeq) return null;
    return Array.isArray(data) ? data : [];
  }

  async function fetchPaymentChannels() {
    const response = await apiFetch("/api/serms/penalties/payment-channels");
    if (!response.ok) {
      const msg = await extractErrorMessage(response, "Failed to load SBSI payment channels.");
      throw new Error(msg);
    }
    const json = await response.json();
    const data = unwrapPayload(json);
    paymentChannels.value = Array.isArray(data) ? data : [];
    return paymentChannels.value;
  }

  async function extractPenaltyProof(formData) {
    const response = await apiFetch("/api/serms/penalties/settlements/extract-proof", {
      method: "POST",
      body: formData,
    });
    if (!response.ok) {
      const msg = await extractErrorMessage(response, "Failed to scan and extract proof of payment.");
      const err = new Error(msg);
      err.status = response.status;
      throw err;
    }
    const json = await response.json();
    return unwrapPayload(json);
  }

  async function fetchPenaltySettlement(settlementId) {
    const response = await apiFetch(`/api/serms/penalties/settlements/${settlementId}`);
    if (!response.ok) {
      const msg = await extractErrorMessage(response, "Failed to check proof extraction status.");
      throw new Error(msg);
    }
    const json = await response.json();
    return unwrapPayload(json);
  }

  async function submitDraftPenaltySettlement(settlementId, payload) {
    isSubmittingSettlement.value = true;
    try {
      const response = await apiFetch(`/api/serms/penalties/settlements/${settlementId}/submit`, {
        method: "POST",
        body: JSON.stringify(payload),
      });
      if (!response.ok) {
        const msg = await extractErrorMessage(response, "Failed to submit overdue payment proof.");
        const err = new Error(msg);
        err.status = response.status;
        throw err;
      }
      const json = await response.json();
      const data = unwrapPayload(json);
      await fetchMyPenalties().catch(() => {});
      return data;
    } finally {
      isSubmittingSettlement.value = false;
    }
  }

  async function submitPenaltySettlement(formData) {
    isSubmittingSettlement.value = true;
    try {
      const response = await apiFetch("/api/serms/penalties/settlements", {
        method: "POST",
        body: formData,
      });
      if (!response.ok) {
        const msg = await extractErrorMessage(response, "Failed to submit overdue payment proof.");
        const err = new Error(msg);
        err.status = response.status;
        throw err;
      }
      const json = await response.json();
      const data = unwrapPayload(json);
      await fetchMyPenalties().catch(() => {});
      return data;
    } finally {
      isSubmittingSettlement.value = false;
    }
  }

  async function fetchSettlementProofUrl(settlementId) {
    const response = await apiFetch(`/api/serms/penalties/settlements/${settlementId}/proof-url`);
    if (!response.ok) {
      const msg = await extractErrorMessage(response, "Failed to load proof file.");
      throw new Error(msg);
    }
    const json = await response.json();
    return unwrapPayload(json);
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
          pending_settlements_count: Number(data.kpis?.pending_settlements_count ?? 0),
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

  async function fetchAdminSettlements({ status = "all", search = "" } = {}) {
    isAdminLoading.value = true;
    error.value = null;
    try {
      const params = new URLSearchParams();
      if (status && status !== "all") params.set("status", status);
      if (search && search.trim()) params.set("search", search.trim());
      const qs = params.toString();
      const url = `/api/serms/penalties/admin/settlements${qs ? `?${qs}` : ""}`;
      const response = await apiFetch(url);
      if (!response.ok) {
        const msg = await extractErrorMessage(response, "Failed to load penalty settlements.");
        throw new Error(msg);
      }
      const json = await response.json();
      const data = unwrapPayload(json);
      adminSettlements.value = Array.isArray(data) ? data : [];
      return adminSettlements.value;
    } catch (err) {
      error.value = err?.message || "Failed to load penalty settlements.";
      throw err;
    } finally {
      isAdminLoading.value = false;
    }
  }

  async function verifyAdminSettlement(settlementId, password) {
    const body = await withEncryptedPassword(password, {});
    const response = await apiFetch(`/api/serms/penalties/admin/settlements/${settlementId}/verify`, {
      method: "POST",
      body: JSON.stringify(body),
    });
    if (!response.ok) {
      const msg = await extractErrorMessage(response, "Failed to verify penalty payment.");
      const err = new Error(msg);
      err.status = response.status;
      throw err;
    }
    const json = await response.json();
    return unwrapPayload(json);
  }

  async function rejectAdminSettlement(settlementId, reason) {
    const response = await apiFetch(`/api/serms/penalties/admin/settlements/${settlementId}/reject`, {
      method: "POST",
      body: JSON.stringify({ reason }),
    });
    if (!response.ok) {
      const msg = await extractErrorMessage(response, "Failed to reject penalty settlement.");
      const err = new Error(msg);
      err.status = response.status;
      throw err;
    }
    const json = await response.json();
    return unwrapPayload(json);
  }

  async function fetchAdminPaymentChannels() {
    const response = await apiFetch("/api/serms/penalties/admin/payment-channels");
    if (!response.ok) {
      const msg = await extractErrorMessage(response, "Failed to load company payment channels.");
      throw new Error(msg);
    }
    const json = await response.json();
    const data = unwrapPayload(json);
    adminPaymentChannels.value = Array.isArray(data) ? data : [];
    return adminPaymentChannels.value;
  }

  async function saveAdminPaymentChannel(channel) {
    const isEdit = Boolean(channel?.id);
    const url = isEdit
      ? `/api/serms/penalties/admin/payment-channels/${channel.id}`
      : "/api/serms/penalties/admin/payment-channels";
    const response = await apiFetch(url, {
      method: isEdit ? "PATCH" : "POST",
      body: JSON.stringify(channel),
    });
    if (!response.ok) {
      const msg = await extractErrorMessage(response, "Failed to save company payment channel.");
      throw new Error(msg);
    }
    const json = await response.json();
    const saved = unwrapPayload(json);
    await fetchAdminPaymentChannels().catch(() => {});
    return saved;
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
    hasMonetaryHold,
    isCashAdvanceBlocked,
    currentCycle,
    activeStrikes,
    historyStrikes,
    overdueMonetaryPenalties,
    paymentChannels,
    adminOverview,
    adminStrikes,
    adminSettlements,
    adminPaymentChannels,
    selectedEmployeeDetail,
    isEmployeeDetailLoading,
    employeeDetailError,
    isLoading,
    isAdminLoading,
    isSubmittingSettlement,
    error,
    hasLoaded,
    fetchMyPenalties,
    fetchMyStrikeAuditTrail,
    fetchPaymentChannels,
    extractPenaltyProof,
    fetchPenaltySettlement,
    submitDraftPenaltySettlement,
    submitPenaltySettlement,
    fetchSettlementProofUrl,
    fetchAdminOverview,
    fetchAdminStrikes,
    fetchAdminSettlements,
    verifyAdminSettlement,
    rejectAdminSettlement,
    fetchAdminPaymentChannels,
    saveAdminPaymentChannel,
    fetchAdminEmployeeDetail,
    clearSelectedEmployeeDetail,
  };
});
