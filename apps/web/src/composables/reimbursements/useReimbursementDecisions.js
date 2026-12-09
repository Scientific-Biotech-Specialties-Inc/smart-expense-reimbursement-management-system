import { ref } from "vue";
import { useAuthStore } from "@/stores/auth";

export function useReimbursementDecisions(store, addToast, viewingRecord) {
  const auth = useAuthStore();
  const approvingId = ref(null);
  const rejectingId = ref(null);
  const grantingId = ref(null);
  const revertingId = ref(null);
  const rejectionComment = ref("");
  const confirmPassword = ref("");
  const secondaryAuditConfirmed = ref(false);
  const secondaryAuditNote = ref("");
  const isReviewSubmitting = ref(false);

  function getTargetRecord(id) {
    if (viewingRecord.value && String(viewingRecord.value.id) === String(id)) {
      return viewingRecord.value;
    }
    return store.items.find((item) => String(item.id) === String(id)) || null;
  }

  function isOwnSubmission(targetId = null) {
    const record = targetId !== null && targetId !== undefined
      ? getTargetRecord(targetId)
      : viewingRecord.value;
    const currentUserId = auth.user?.id;
    const ownerId =
      record?.user?.id ??
      record?.user_id ??
      record?.userId ??
      record?.submitted_by;

    return (
      currentUserId !== null &&
      currentUserId !== undefined &&
      ownerId !== null &&
      ownerId !== undefined &&
      String(currentUserId) === String(ownerId)
    );
  }

  function openApproveModal(id) {
    if (isOwnSubmission(id)) {
      addToast({
        message: "You cannot process your own request.",
        type: "error",
      });
      return;
    }

    approvingId.value = id;
    confirmPassword.value = "";
    secondaryAuditConfirmed.value = false;
    secondaryAuditNote.value = "";
  }

  function cancelApprove() {
    approvingId.value = null;
    confirmPassword.value = "";
    secondaryAuditConfirmed.value = false;
    secondaryAuditNote.value = "";
  }

  async function confirmApprove() {
    if (!approvingId.value || isReviewSubmitting.value) return;
    const targetRecord = getTargetRecord(approvingId.value);
    if (targetRecord?.vendor_audit_required && !secondaryAuditConfirmed.value) {
      addToast({
        message: "Please confirm that the Secondary Accounting Audit is completed.",
        type: "error",
      });
      return;
    }
    if (!confirmPassword.value?.trim()) {
      addToast({
        message: "Password is required to approve this request.",
        type: "error",
      });
      return;
    }

    isReviewSubmitting.value = true;
    try {
      const updated = await store.approve(approvingId.value, confirmPassword.value, {
        secondaryAuditConfirmed: secondaryAuditConfirmed.value,
        secondaryAuditNote: secondaryAuditNote.value,
      });
      if (viewingRecord.value?.id === approvingId.value) {
        viewingRecord.value = updated;
      }
      addToast({ message: "Reimbursement approved!", type: "success" });
      cancelApprove();
    } catch (e) {
      addToast({
        message: e.message || "Error approving reimbursement",
        type: "error",
      });
    } finally {
      isReviewSubmitting.value = false;
    }
  }

  const revisionAction = ref("revise"); // 'revise' | 'reject'

  function openRejectModal(id, action = "revise") {
    if (isOwnSubmission(id)) {
      addToast({
        message: "You cannot process your own request.",
        type: "error",
      });
      return;
    }

    revisionAction.value = action;
    rejectingId.value = id;
    rejectionComment.value = "";
    confirmPassword.value = "";
  }

  function cancelReject() {
    rejectingId.value = null;
    rejectionComment.value = "";
    confirmPassword.value = "";
    revisionAction.value = "revise";
  }

  async function confirmReject() {
    if (!rejectingId.value || isReviewSubmitting.value) return;
    if (!confirmPassword.value?.trim()) {
      addToast({
        message: `Password is required to ${revisionAction.value} this request.`,
        type: "error",
      });
      return;
    }
    if (rejectionComment.value.length < 10) {
      addToast({
        message: `${revisionAction.value === "revise" ? "Revision" : "Rejection"} comment must be at least 10 characters.`,
        type: "error",
      });
      return;
    }

    if (rejectionComment.value.length > 255) {
      addToast({
        message: `${revisionAction.value === "revise" ? "Revision" : "Rejection"} comment cannot exceed 255 characters.`,
        type: "error",
      });
      return;
    }

    isReviewSubmitting.value = true;
    try {
      const updated = await store.reject(
        rejectingId.value,
        rejectionComment.value,
        confirmPassword.value,
        revisionAction.value,
      );
      if (viewingRecord.value?.id === rejectingId.value) {
        viewingRecord.value = updated;
      }
      const isRejected = updated?.status === "rejected";
      addToast({
        message: isRejected
          ? "Reimbursement rejected (exceeded revision limit)."
          : revisionAction.value === "revise"
            ? "Reimbursement returned for revision."
            : "Reimbursement rejected.",
        type: "success",
      });
      cancelReject();
    } catch (e) {
      addToast({
        message: e.message || "Error processing reimbursement",
        type: "error",
      });
    } finally {
      isReviewSubmitting.value = false;
    }
  }

  function openGrantModal(id) {
    if (isOwnSubmission(id)) {
      addToast({
        message: "You cannot process your own request.",
        type: "error",
      });
      return;
    }

    grantingId.value = id;
    confirmPassword.value = "";
  }

  function cancelGrant() {
    grantingId.value = null;
    confirmPassword.value = "";
  }

  async function confirmGrant(payoutPayload) {
    if (!grantingId.value || isReviewSubmitting.value) return;

    isReviewSubmitting.value = true;
    try {
      const payload = payoutPayload || confirmPassword.value;
      const updated = await store.grant(grantingId.value, payload);
      if (viewingRecord.value?.id === grantingId.value) {
        viewingRecord.value = updated;
      }
      if (updated?.payout?.status === "pending_proof") {
        addToast({
          message: "Payout granted. Upload disbursement proof to complete verification.",
          type: "info",
        });
      } else {
        addToast({ message: "Reimbursement granted!", type: "success" });
        cancelGrant();
      }
    } catch (e) {
      addToast({
        message: e.message || "Error granting reimbursement",
        type: "error",
      });
    } finally {
      isReviewSubmitting.value = false;
    }
  }

  function openRevertModal(id) {
    if (isOwnSubmission(id)) {
      addToast({
        message: "You cannot process your own request.",
        type: "error",
      });
      return;
    }

    revertingId.value = id;
    rejectionComment.value = "";
    confirmPassword.value = "";
  }

  function cancelRevert() {
    revertingId.value = null;
    rejectionComment.value = "";
    confirmPassword.value = "";
  }

  async function confirmRevert() {
    if (!revertingId.value || isReviewSubmitting.value) return;
    const trimmedReason = (rejectionComment.value || "").trim();
    if (!confirmPassword.value?.trim()) {
      addToast({
        message: "Password is required to revert this request.",
        type: "error",
      });
      return;
    }
    if (trimmedReason.length < 10) {
      addToast({
        message: "Revert reason must be at least 10 characters.",
        type: "error",
      });
      return;
    }
    if (trimmedReason.length > 255) {
      addToast({
        message: "Revert reason cannot exceed 255 characters.",
        type: "error",
      });
      return;
    }

    isReviewSubmitting.value = true;
    try {
      const updated = await store.revert(
        revertingId.value,
        trimmedReason,
        confirmPassword.value,
      );
      if (viewingRecord.value?.id === revertingId.value) {
        viewingRecord.value = updated;
      }
      addToast({
        message: "Reimbursement reverted to pending.",
        type: "success",
      });
      cancelRevert();
    } catch (e) {
      addToast({
        message: e.message || "Error reverting reimbursement",
        type: "error",
      });
    } finally {
      isReviewSubmitting.value = false;
    }
  }

  return {
    approvingId,
    rejectingId,
    grantingId,
    revertingId,
    revisionAction,
    rejectionComment,
    confirmPassword,
    secondaryAuditConfirmed,
    secondaryAuditNote,
    isReviewSubmitting,
    openApproveModal,
    cancelApprove,
    confirmApprove,
    openRejectModal,
    cancelReject,
    confirmReject,
    openGrantModal,
    cancelGrant,
    confirmGrant,
    openRevertModal,
    cancelRevert,
    confirmRevert,
  };
}
