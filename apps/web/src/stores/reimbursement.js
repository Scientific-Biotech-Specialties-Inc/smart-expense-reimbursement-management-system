import { defineStore } from "pinia";
import { ref, computed } from "vue";
import { apiFetch } from "../utils/apiFetch";
import { unwrapPayload, extractErrorMessage } from "../utils/apiResponse";
import { encryptPayload, withEncryptedPassword } from "../utils/crypto";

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

  async function fetchOne(id, options = {}) {
    // Silent polls (proof verification) must not toggle global isLoading:
    // the list page swaps table/KPI skeletons on it and would flash every tick.
    const silent = Boolean(options?.silent);
    if (!silent) isLoading.value = true;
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
      if (!silent) isLoading.value = false;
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
          errJson.errors?.payout_proof_id?.[0] ||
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

  function syncPayoutOnItem(id, payout) {
    if (!payout) return;
    const index = items.value.findIndex((i) => i.id == id);
    if (index !== -1) {
      items.value[index] = { ...items.value[index], payout };
    }
    if (currentItem.value?.id == id) {
      currentItem.value = { ...currentItem.value, payout };
    }
  }

  // Proof actions are modal-only with local spinners; toggling global
  // isLoading here flashes the list page skeletons behind the modal.
  async function uploadPreGrantProof(id, file) {
    try {
      const formData = new FormData();
      formData.append("proof", file);
      const response = await apiFetch(
        `/api/serms/reimbursements/${id}/payout/pre-grant-proof`,
        {
          method: "POST",
          body: formData,
        },
      );
      if (!response.ok) {
        throw new Error(
          await extractErrorMessage(
            response,
            "Failed to verify disbursement proof",
          ),
        );
      }
      const data = unwrapPayload(await response.json());
      if (data?.proof) {
        const index = items.value.findIndex((i) => i.id == id);
        if (index !== -1) {
          items.value[index] = {
            ...items.value[index],
            latest_pre_grant_proof: data.proof,
          };
        }
        if (currentItem.value?.id == id) {
          currentItem.value = {
            ...currentItem.value,
            latest_pre_grant_proof: data.proof,
          };
        }
      }
      return data;
    } catch (e) {
      console.error(e);
      throw e;
    }
  }

  async function uploadPayoutProof(id, file) {
    try {
      const formData = new FormData();
      formData.append("proof", file);
      const response = await apiFetch(`/api/serms/reimbursements/${id}/payout/proof`, {
        method: "POST",
        body: formData,
      });
      if (!response.ok) {
        throw new Error(await extractErrorMessage(response, "Failed to upload disbursement proof"));
      }
      const data = unwrapPayload(await response.json());
      if (data?.payout) {
        const mergedPayout = data.proof
          ? { ...data.payout, latest_disbursement_proof: data.proof }
          : data.payout;
        syncPayoutOnItem(id, mergedPayout);
      }
      return data;
    } catch (e) {
      console.error(e);
      throw e;
    }
  }

  async function overridePayoutProof(id, { proof_id = null, reason, password }) {
    try {
      const payload = { reason };
      if (proof_id !== null && proof_id !== undefined) {
        payload.proof_id = proof_id;
      }
      const body = await withEncryptedPassword(password, payload);
      const response = await apiFetch(`/api/serms/reimbursements/${id}/payout/override`, {
        method: "POST",
        body: JSON.stringify(body),
      });
      if (!response.ok) {
        throw new Error(await extractErrorMessage(response, "Failed to override payout proof"));
      }
      const data = unwrapPayload(await response.json());
      if (data?.payout) {
        const mergedPayout = data.proof
          ? { ...data.payout, latest_disbursement_proof: data.proof }
          : data.payout;
        syncPayoutOnItem(id, mergedPayout);
      }
      return data;
    } catch (e) {
      console.error(e);
      throw e;
    }
  }

  async function confirmPayoutReceipt(id) {
    isLoading.value = true;
    try {
      const response = await apiFetch(`/api/serms/reimbursements/${id}/payout/confirm`, {
        method: "POST",
      });
      if (!response.ok) {
        throw new Error(await extractErrorMessage(response, "Failed to confirm payout receipt"));
      }
      const updated = unwrapPayload(await response.json());
      const index = items.value.findIndex((i) => i.id == id);
      if (index !== -1) items.value[index] = updated;
      if (currentItem.value?.id == id) currentItem.value = updated;
      return updated;
    } catch (e) {
      console.error(e);
      throw e;
    } finally {
      isLoading.value = false;
    }
  }

  async function fetchPayoutProofUrl(id, proofId = null) {
    const query = proofId ? `?proof_id=${encodeURIComponent(proofId)}` : "";
    const response = await apiFetch(`/api/serms/reimbursements/${id}/payout/proof-url${query}`);
    if (!response.ok) {
      throw new Error(await extractErrorMessage(response, "Failed to load payout proof URL"));
    }
    return unwrapPayload(await response.json());
  }

  async function openPayoutDispute(
    id,
    { file, reasonCategory, actualAmountReceived = null, reason = "" },
  ) {
    isLoading.value = true;
    try {
      const formData = new FormData();
      formData.append("proof", file);
      formData.append("reason_category", reasonCategory);
      if (
        reasonCategory === "wrong_amount" &&
        actualAmountReceived !== null &&
        actualAmountReceived !== undefined &&
        String(actualAmountReceived).trim() !== ""
      ) {
        formData.append("actual_amount_received", String(actualAmountReceived));
      }
      if (reason && String(reason).trim() !== "") {
        formData.append("reason", String(reason).trim());
      }
      const response = await apiFetch(`/api/serms/reimbursements/${id}/payout/dispute`, {
        method: "POST",
        body: formData,
      });
      if (!response.ok) {
        throw new Error(await extractErrorMessage(response, "Failed to submit payout dispute"));
      }
      return unwrapPayload(await response.json());
    } catch (e) {
      console.error(e);
      throw e;
    } finally {
      isLoading.value = false;
    }
  }

  async function fetchDisputeDetails(disputeId) {
    const response = await apiFetch(`/api/serms/payout-disputes/${disputeId}`);
    if (!response.ok) {
      throw new Error(await extractErrorMessage(response, "Failed to load dispute details"));
    }
    return unwrapPayload(await response.json());
  }

  async function requestOfficialDisputePdf(disputeId, note = "") {
    isLoading.value = true;
    try {
      const response = await apiFetch(`/api/serms/payout-disputes/${disputeId}/request-official-pdf`, {
        method: "POST",
        body: JSON.stringify(note ? { note } : {}),
      });
      if (!response.ok) {
        throw new Error(await extractErrorMessage(response, "Failed to request official PDF"));
      }
      return unwrapPayload(await response.json());
    } catch (e) {
      console.error(e);
      throw e;
    } finally {
      isLoading.value = false;
    }
  }

  async function uploadOfficialDisputePdf(disputeId, file) {
    isLoading.value = true;
    try {
      const formData = new FormData();
      formData.append("proof", file);
      const response = await apiFetch(`/api/serms/payout-disputes/${disputeId}/official-statement`, {
        method: "POST",
        body: formData,
      });
      if (!response.ok) {
        throw new Error(await extractErrorMessage(response, "Failed to upload official statement PDF"));
      }
      return unwrapPayload(await response.json());
    } catch (e) {
      console.error(e);
      throw e;
    } finally {
      isLoading.value = false;
    }
  }

  async function resolvePayoutDispute(
    disputeId,
    { outcome, resolution_notes, difference_amount = null, file = null, password },
  ) {
    isLoading.value = true;
    try {
      const encrypted = await encryptPayload(password);
      const formData = new FormData();
      formData.append("outcome", outcome);
      formData.append("resolution_notes", resolution_notes);
      if (difference_amount !== null && difference_amount !== undefined && difference_amount !== "") {
        formData.append("difference_amount", String(difference_amount));
      }
      if (file) {
        formData.append("proof", file);
      }
      formData.append("encryptedKey", encrypted.encryptedKey);
      formData.append("iv", encrypted.iv);
      formData.append("ciphertext", encrypted.ciphertext);

      const response = await apiFetch(`/api/serms/payout-disputes/${disputeId}/resolve`, {
        method: "POST",
        body: formData,
      });
      if (!response.ok) {
        throw new Error(await extractErrorMessage(response, "Failed to resolve payout dispute"));
      }
      return unwrapPayload(await response.json());
    } catch (e) {
      console.error(e);
      throw e;
    } finally {
      isLoading.value = false;
    }
  }

  async function revertPayoutToDisbursed(id, { reason, password }) {
    isLoading.value = true;
    try {
      const body = await withEncryptedPassword(password, { reason });
      const response = await apiFetch(
        `/api/serms/reimbursements/${id}/payout/revert-to-disbursed`,
        {
          method: "POST",
          body: JSON.stringify(body),
        },
      );
      if (!response.ok) {
        throw new Error(
          await extractErrorMessage(response, "Failed to revert payout to disbursed"),
        );
      }
      return unwrapPayload(await response.json());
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
    uploadPreGrantProof,
    uploadPayoutProof,
    overridePayoutProof,
    confirmPayoutReceipt,
    fetchPayoutProofUrl,
    openPayoutDispute,
    fetchDisputeDetails,
    requestOfficialDisputePdf,
    uploadOfficialDisputePdf,
    resolvePayoutDispute,
    revertPayoutToDisbursed,
    updateRequest,
    deleteRequest,
  };
});
