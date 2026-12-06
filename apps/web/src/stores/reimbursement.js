import { defineStore } from "pinia";
import { ref, computed } from "vue";
import { apiFetch } from "../utils/apiFetch";
import { withEncryptedPassword } from "../utils/crypto";

export const useReimbursementStore = defineStore("reimbursement", () => {
  const items = ref([]);
  const currentItem = ref(null);
  const isLoading = ref(false);

  const totalAmount = computed(() =>
    items.value.reduce((s, i) => s + parseFloat(i.amount), 0),
  );

  async function fetchAll() {
    isLoading.value = true;
    try {
      const response = await apiFetch("/api/serms/reimbursements");
      if (!response.ok) throw new Error("Failed to fetch reimbursements");
      const data = await response.json();
      items.value = data;
    } catch (e) {
      console.error(e);
    } finally {
      isLoading.value = false;
    }
  }

  async function fetchOne(id) {
    isLoading.value = true;
    try {
      const response = await apiFetch(`/api/serms/reimbursements/${id}`);
      if (!response.ok) throw new Error("Failed to fetch reimbursement");
      const data = await response.json();
      currentItem.value = data;
      return data;
    } catch (e) {
      console.error(e);
      throw e;
    } finally {
      isLoading.value = false;
    }
  }

  async function submit(formData) {
    isLoading.value = true;
    try {
      const response = await apiFetch("/api/serms/reimbursements", {
        method: "POST",
        body: formData,
      });
      if (!response.ok) {
        const errorJson = await response.json().catch(() => ({}));
        const message = errorJson.errors
          ? Object.values(errorJson.errors).flat().join(" ")
          : errorJson.message || "Failed to submit reimbursement";
        throw new Error(message);
      }
      const json = await response.json();
      items.value.unshift(json.data);
      return json.data;
    } catch (e) {
      console.error(e);
      throw e;
    } finally {
      isLoading.value = false;
    }
  }

  async function approve(id, password, auditOptions = {}) {
    isLoading.value = true;
    try {
      const payload = {};
      if (auditOptions.secondaryAuditConfirmed) {
        payload.secondary_audit_confirmed = true;
      }
      if (auditOptions.secondaryAuditNote?.trim()) {
        payload.secondary_audit_note = auditOptions.secondaryAuditNote.trim();
      }
      const body = await withEncryptedPassword(password, payload);
      const response = await apiFetch(
        `/api/serms/reimbursements/${id}/approve`,
        {
          method: "POST",
          body: JSON.stringify(body),
        },
      );
      if (!response.ok) {
        const errJson = await response.json().catch(() => ({}));
        const errMsg =
          errJson.errors?.password?.[0] ||
          errJson.errors?.secondary_audit_confirmed?.[0] ||
          errJson.message ||
          "Failed to approve";
        throw new Error(errMsg);
      }
      const json = await response.json();
      const index = items.value.findIndex((i) => i.id == id);
      if (index !== -1) items.value[index] = json.data;
      if (currentItem.value?.id == id) currentItem.value = json.data;
      return json.data;
    } catch (e) {
      console.error(e);
      throw e;
    } finally {
      isLoading.value = false;
    }
  }

  async function reject(id, comment, password, action = "revise") {
    isLoading.value = true;
    try {
      const body = await withEncryptedPassword(password, { comment, action });
      const response = await apiFetch(
        `/api/serms/reimbursements/${id}/reject`,
        {
          method: "POST",
          body: JSON.stringify(body),
        },
      );
      if (!response.ok) {
        const errJson = await response.json().catch(() => ({}));
        const errMsg = errJson.errors?.password?.[0] || errJson.message || "Failed to reject";
        throw new Error(errMsg);
      }
      const json = await response.json();
      const index = items.value.findIndex((i) => i.id == id);
      if (index !== -1) items.value[index] = json.data;
      if (currentItem.value?.id == id) currentItem.value = json.data;
      return json.data;
    } catch (e) {
      console.error(e);
      throw e;
    } finally {
      isLoading.value = false;
    }
  }

  /**
   * Update a pending/rejected reimbursement request (employee self-edit).
   */
  async function updateRequest(id, formData) {
    isLoading.value = true;
    try {
      if (formData instanceof FormData) {
        formData.append("_method", "PATCH");
      }
      const response = await apiFetch(`/api/serms/reimbursements/${id}`, {
        method: "POST",
        body: formData,
      });
      if (!response.ok) {
        const errJson = await response.json().catch(() => ({}));
        throw new Error(errJson.message || "Failed to update reimbursement");
      }
      const json = await response.json();
      const index = items.value.findIndex((i) => i.id == id);
      if (index !== -1) items.value[index] = json.data;
      if (currentItem.value?.id == id) currentItem.value = json.data;
      return json.data;
    } catch (e) {
      console.error(e);
      throw e;
    } finally {
      isLoading.value = false;
    }
  }

  /**
   * Delete a pending reimbursement request.
   */
  async function deleteRequest(id, password) {
    isLoading.value = true;
    try {
      const body = await withEncryptedPassword(password);
      const response = await apiFetch(`/api/serms/reimbursements/${id}`, {
        method: "DELETE",
        body: JSON.stringify(body),
      });
      if (!response.ok) {
        const errJson = await response.json().catch(() => ({}));
        const errMsg = errJson.errors?.password?.[0] || errJson.message || "Failed to delete";
        throw new Error(errMsg);
      }
      items.value = items.value.filter((i) => i.id != id);
      if (currentItem.value?.id == id) currentItem.value = null;
      return true;
    } catch (e) {
      console.error(e);
      throw e;
    } finally {
      isLoading.value = false;
    }
  }

  async function grant(id, payload) {
    isLoading.value = true;
    try {
      const rawPayload = typeof payload === "string" ? {} : payload;
      const rawPassword = typeof payload === "string" ? payload : payload?.password;
      const body = await withEncryptedPassword(rawPassword, rawPayload);
      const response = await apiFetch(`/api/serms/reimbursements/${id}/grant`, {
        method: "POST",
        body: JSON.stringify(body),
      });
      if (!response.ok) {
        const errJson = await response.json().catch(() => ({}));
        const errMsg =
          errJson.errors?.password?.[0] ||
          errJson.errors?.granter_signature?.[0] ||
          errJson.errors?.granted_by?.[0] ||
          errJson.message ||
          "Failed to grant";
        throw new Error(errMsg);
      }
      const json = await response.json();
      const index = items.value.findIndex((i) => i.id == id);
      if (index !== -1) items.value[index] = json.data;
      if (currentItem.value?.id == id) currentItem.value = json.data;
      return json.data;
    } catch (e) {
      console.error(e);
      throw e;
    } finally {
      isLoading.value = false;
    }
  }

  async function revert(id, reason, password) {
    isLoading.value = true;
    try {
      const body = await withEncryptedPassword(password, { reason });
      const response = await apiFetch(
        `/api/serms/reimbursements/${id}/revert`,
        {
          method: "POST",
          body: JSON.stringify(body),
        },
      );
      if (!response.ok) {
        const errJson = await response.json().catch(() => ({}));
        const errMsg =
          errJson.errors?.password?.[0] ||
          errJson.errors?.reason?.[0] ||
          errJson.message ||
          "Failed to revert reimbursement";
        throw new Error(errMsg);
      }
      const json = await response.json();
      const index = items.value.findIndex((i) => i.id == id);
      if (index !== -1) items.value[index] = json.data;
      if (currentItem.value?.id == id) currentItem.value = json.data;
      return json.data;
    } catch (e) {
      console.error(e);
      throw e;
    } finally {
      isLoading.value = false;
    }
  }

  async function acknowledgePayout(id, employeeSignature) {
    isLoading.value = true;
    try {
      const response = await apiFetch(`/api/serms/reimbursements/${id}/acknowledge`, {
        method: "POST",
        body: JSON.stringify({ employee_signature: employeeSignature }),
      });
      if (!response.ok) {
        const errJson = await response.json().catch(() => ({}));
        const errMsg =
          errJson.errors?.employee_signature?.[0] ||
          errJson.message ||
          "Failed to acknowledge payout";
        throw new Error(errMsg);
      }
      const json = await response.json();
      const index = items.value.findIndex((i) => i.id == id);
      if (index !== -1) items.value[index] = json.data;
      if (currentItem.value?.id == id) currentItem.value = json.data;
      return json.data;
    } catch (e) {
      console.error(e);
      throw e;
    } finally {
      isLoading.value = false;
    }
  }

  return {
    items,
    currentItem,
    isLoading,
    totalAmount,
    fetchAll,
    fetchOne,
    submit,
    approve,
    reject,
    grant,
    revert,
    acknowledgePayout,
    updateRequest,
    deleteRequest,
  };
});
