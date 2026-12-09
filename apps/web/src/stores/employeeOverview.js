import { defineStore } from "pinia";
import { ref } from "vue";
import { apiFetch } from "@/utils/apiFetch";
import { extractErrorMessage, unwrapPayload } from "@/utils/apiResponse";

export const useEmployeeOverviewStore = defineStore("employeeOverview", () => {
  const directory = ref({
    period: "all",
    date_from: null,
    date_to: null,
    departments: [],
    kpis: {
      total_employees: 0,
      penalized_count: 0,
      warning_count: 0,
      reimbursements_approved_total: 0,
      reimbursements_approved_count: 0,
      reimbursements_pending_count: 0,
      reimbursements_pending_total: 0,
      cash_advances_disbursed_total: 0,
      cash_advances_disbursed_count: 0,
      cash_advances_pending_total: 0,
      cash_advances_pending_count: 0,
      live_outstanding_balance: 0,
      liquidations_approved_total: 0,
      liquidations_approved_count: 0,
      liquidations_pending_total: 0,
      liquidations_pending_count: 0,
      overdue_monetary_total: 0,
    },
    employees: [],
  });

  const selectedEmployeeDetail = ref(null);
  const pagination = ref({
    currentPage: 1,
    lastPage: 1,
    pageSize: 10,
    total: 0,
    from: 0,
    to: 0,
  });
  const isLoading = ref(false);
  const isDetailLoading = ref(false);
  const error = ref(null);
  const detailError = ref(null);

  let directoryRequestSeq = 0;
  let detailRequestSeq = 0;
  let directoryAbortController = null;
  let detailAbortController = null;

  async function fetchDirectory({
    search = "",
    standing = "all",
    department = "all",
    period = "all",
    dateFrom = "",
    dateTo = "",
    page = 1,
    perPage = 10,
    sortBy = "",
    sortDir = "asc",
  } = {}) {
    const seq = ++directoryRequestSeq;
    directoryAbortController?.abort();
    directoryAbortController =
      typeof AbortController !== "undefined" ? new AbortController() : null;
    isLoading.value = true;
    error.value = null;

    try {
      const params = new URLSearchParams();
      params.set("page", String(page || 1));
      params.set("per_page", String(perPage || pagination.value.pageSize || 10));
      if (search && search.trim()) params.set("search", search.trim());
      if (standing && standing !== "all") params.set("standing", standing);
      if (department && department !== "all") params.set("department", department);
      if (period) params.set("period", period);
      if (period === "custom") {
        if (dateFrom) params.set("date_from", dateFrom);
        if (dateTo) params.set("date_to", dateTo);
      }
      if (sortBy) {
        params.set("sort_by", sortBy);
        params.set("sort_dir", sortDir || "asc");
      }

      const qs = params.toString();
      const response = await apiFetch(
        `/api/serms/admin/employees${qs ? `?${qs}` : ""}`,
        directoryAbortController ? { signal: directoryAbortController.signal } : {},
      );
      if (!response.ok) {
        const msg = await extractErrorMessage(response, "Failed to load employee overview.");
        const err = new Error(msg);
        err.status = response.status;
        throw err;
      }

      const json = await response.json();
      const data = unwrapPayload(json) || {};
      if (seq !== directoryRequestSeq) {
        return directory.value;
      }

      const fetchedEmployees = Array.isArray(data.employees) ? data.employees : [];
      const meta = json?.meta || data?.pagination || {};
      const resolvedPageSize = Number(meta.per_page ?? perPage ?? 10) || 10;
      const resolvedTotal = Number(meta.total ?? fetchedEmployees.length);
      const resolvedCurrentPage = Number(meta.current_page ?? page ?? 1) || 1;
      const resolvedLastPage = Number(
        meta.last_page ?? Math.max(1, Math.ceil(resolvedTotal / resolvedPageSize)),
      ) || 1;

      directory.value = {
        period: data.period || period || "all",
        date_from: data.date_from || (period === "custom" && dateFrom ? dateFrom : null),
        date_to: data.date_to || (period === "custom" && dateTo ? dateTo : null),
        departments: Array.isArray(data.departments) ? data.departments : [],
        kpis: {
          total_employees: Number(data.kpis?.total_employees ?? 0),
          penalized_count: Number(data.kpis?.penalized_count ?? 0),
          warning_count: Number(data.kpis?.warning_count ?? 0),
          reimbursements_approved_total: Number(data.kpis?.reimbursements_approved_total ?? 0),
          reimbursements_approved_count: Number(data.kpis?.reimbursements_approved_count ?? 0),
          reimbursements_pending_count: Number(data.kpis?.reimbursements_pending_count ?? 0),
          reimbursements_pending_total: Number(data.kpis?.reimbursements_pending_total ?? 0),
          cash_advances_disbursed_total: Number(data.kpis?.cash_advances_disbursed_total ?? 0),
          cash_advances_disbursed_count: Number(data.kpis?.cash_advances_disbursed_count ?? 0),
          cash_advances_pending_total: Number(data.kpis?.cash_advances_pending_total ?? 0),
          cash_advances_pending_count: Number(data.kpis?.cash_advances_pending_count ?? 0),
          live_outstanding_balance: Number(data.kpis?.live_outstanding_balance ?? 0),
          liquidations_approved_total: Number(data.kpis?.liquidations_approved_total ?? 0),
          liquidations_approved_count: Number(data.kpis?.liquidations_approved_count ?? 0),
          liquidations_pending_total: Number(data.kpis?.liquidations_pending_total ?? 0),
          liquidations_pending_count: Number(data.kpis?.liquidations_pending_count ?? 0),
          overdue_monetary_total: Number(data.kpis?.overdue_monetary_total ?? 0),
        },
        employees: fetchedEmployees,
      };

      pagination.value = {
        currentPage: resolvedCurrentPage,
        lastPage: resolvedLastPage,
        pageSize: resolvedPageSize,
        total: resolvedTotal,
        from: Number(meta.from ?? (fetchedEmployees.length ? (resolvedCurrentPage - 1) * resolvedPageSize + 1 : 0)),
        to: Number(meta.to ?? (fetchedEmployees.length ? (resolvedCurrentPage - 1) * resolvedPageSize + fetchedEmployees.length : 0)),
      };

      return directory.value;
    } catch (err) {
      if (err?.name === "AbortError" || seq !== directoryRequestSeq) {
        return directory.value;
      }
      error.value = err?.message || "Failed to load employee overview.";
      throw err;
    } finally {
      if (seq === directoryRequestSeq) {
        isLoading.value = false;
        directoryAbortController = null;
      }
    }
  }

  function clearSelectedEmployeeDetail() {
    detailRequestSeq += 1;
    detailAbortController?.abort();
    detailAbortController = null;
    selectedEmployeeDetail.value = null;
    isDetailLoading.value = false;
    detailError.value = null;
  }

  async function fetchEmployeeDetail(userId, { period = "all", dateFrom = "", dateTo = "" } = {}) {
    const seq = ++detailRequestSeq;
    detailAbortController?.abort();
    detailAbortController =
      typeof AbortController !== "undefined" ? new AbortController() : null;
    isDetailLoading.value = true;
    detailError.value = null;

    try {
      const params = new URLSearchParams();
      if (period) params.set("period", period);
      if (period === "custom") {
        if (dateFrom) params.set("date_from", dateFrom);
        if (dateTo) params.set("date_to", dateTo);
      }
      const qs = params.toString();

      const response = await apiFetch(
        `/api/serms/admin/employees/${userId}${qs ? `?${qs}` : ""}`,
        detailAbortController ? { signal: detailAbortController.signal } : {},
      );
      if (!response.ok) {
        const msg = await extractErrorMessage(response, "Failed to load employee details.");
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
      return data;
    } catch (err) {
      if (err?.name === "AbortError" || seq !== detailRequestSeq) {
        return selectedEmployeeDetail.value;
      }
      selectedEmployeeDetail.value = null;
      detailError.value = err?.message || "Failed to load employee details.";
      throw err;
    } finally {
      if (seq === detailRequestSeq) {
        isDetailLoading.value = false;
        detailAbortController = null;
      }
    }
  }

  return {
    directory,
    pagination,
    selectedEmployeeDetail,
    isLoading,
    isDetailLoading,
    error,
    detailError,
    fetchDirectory,
    fetchEmployeeDetail,
    clearSelectedEmployeeDetail,
  };
});
