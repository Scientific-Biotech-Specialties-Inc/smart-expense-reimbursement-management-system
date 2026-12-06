import { ref } from "vue";
import { useAuthStore } from "@/stores/auth";

export function useLiquidationDecisions(liqStore, addToast, reviewingCase, refreshAllCallback, closeReviewCallback) {
  const auth = useAuthStore();
  const approvingId = ref(null);
  const rejectingId = ref(null);
  const revertingId = ref(null);
  const rejectionComment = ref("");
  const confirmPassword = ref("");
  const isReviewSubmitting = ref(false);

  function isOwnRow(target) {
    const currentUserId = auth.user?.id;
    const ownerId =
      target?.requestorId ??
      target?.userId ??
      target?.user_id;

    return (
      currentUserId !== null &&
      currentUserId !== undefined &&
      ownerId !== null &&
      ownerId !== undefined &&
      String(currentUserId) === String(ownerId)
    );
  }

  function isReviewingOwnLiquidation() {
    return isOwnRow(reviewingCase.value);
  }

  function openApproveModal() {
    if (isReviewingOwnLiquidation()) {
      addToast({
        title: "Action Not Allowed",
        message: "You cannot process your own liquidation settlement.",
        type: "danger",
      });
      return;
    }

    confirmPassword.value = "";
    rejectionComment.value = "";
    approvingId.value = reviewingCase.value?.databaseId || null;
    rejectingId.value = null;
  }

  const revisionAction = ref("revise");

  function openRejectModal(action = "revise", initialComment = "") {
    if (isReviewingOwnLiquidation()) {
      addToast({
        title: "Action Not Allowed",
        message: "You cannot process your own liquidation settlement.",
        type: "danger",
      });
      return;
    }

    revisionAction.value = action;
    confirmPassword.value = "";
    rejectionComment.value = initialComment || "";
    rejectingId.value = reviewingCase.value?.databaseId || null;
    approvingId.value = null;
  }

  function cancelApprove() {
    approvingId.value = null;
    confirmPassword.value = "";
  }

  function cancelReject() {
    rejectingId.value = null;
    confirmPassword.value = "";
    rejectionComment.value = "";
  }

  async function confirmApprove() {
    if (!approvingId.value) return;
    if (!confirmPassword.value?.trim()) {
      addToast({
        title: "Validation Error",
        message: "Password is required to approve this settlement.",
        type: "danger",
      });
      return;
    }
    if (
      rejectionComment.value.trim() &&
      rejectionComment.value.trim().length < 10
    ) {
      addToast({
        title: "Validation Error",
        message: "Admin note must be at least 10 characters.",
        type: "danger",
      });
      return;
    }
    isReviewSubmitting.value = true;
    try {
      await liqStore.auditSettlement(approvingId.value, {
        status: "approved",
        password: confirmPassword.value,
        admin_note: rejectionComment.value.trim() || null,
      });
      addToast({
        title: "Settlement Approved",
        message: "The liquidation settlement was successfully approved.",
        type: "success",
      });

      if (refreshAllCallback) await refreshAllCallback();
      if (closeReviewCallback) closeReviewCallback();
      
      cancelApprove();
    } catch (err) {
      addToast({
        title: "Audit Failed",
        message: err.message || "Failed to approve liquidation settlement.",
        type: "danger",
      });
    } finally {
      isReviewSubmitting.value = false;
    }
  }

  async function confirmReject() {
    if (!rejectingId.value) return;
    if (!confirmPassword.value?.trim()) {
      addToast({
        title: "Validation Error",
        message: `Password is required to ${revisionAction.value} this settlement.`,
        type: "danger",
      });
      return;
    }
    if (rejectionComment.value.length < 5) {
      addToast({
        title: "Validation Error",
        message: `${revisionAction.value === "revise" ? "Revision" : "Rejection"} comment must be at least 5 characters.`,
        type: "danger",
      });
      return;
    }
    isReviewSubmitting.value = true;
    try {
      const result = await liqStore.auditSettlement(rejectingId.value, {
        status: revisionAction.value,
        password: confirmPassword.value,
        admin_note: rejectionComment.value,
      });
      const isRejected = result?.status === "rejected";
      addToast({
        title: isRejected ? "Settlement Rejected" : "Settlement Returned for Revision",
        message: isRejected ? "The liquidation settlement was rejected (exceeded revision limit)." : "The liquidation settlement was returned for revision.",
        type: "success",
      });

      if (refreshAllCallback) await refreshAllCallback();
      if (closeReviewCallback) closeReviewCallback();
      
      cancelReject();
    } catch (err) {
      addToast({
        title: "Audit Failed",
        message: err.message || "Failed to reject liquidation settlement.",
        type: "danger",
      });
    } finally {
      isReviewSubmitting.value = false;
    }
  }

  function openRevertModal(targetRow = null) {
    const target = targetRow || reviewingCase.value;
    if (isOwnRow(target)) {
      addToast({
        title: "Action Not Allowed",
        message: "You cannot process your own liquidation settlement.",
        type: "danger",
      });
      return;
    }

    confirmPassword.value = "";
    rejectionComment.value = "";
    revertingId.value = target?.databaseId ?? target?.id ?? null;
    approvingId.value = null;
    rejectingId.value = null;
  }

  function cancelRevert() {
    revertingId.value = null;
    confirmPassword.value = "";
    rejectionComment.value = "";
  }

  async function confirmRevert() {
    if (!revertingId.value || isReviewSubmitting.value) return;
    const trimmedReason = (rejectionComment.value || "").trim();
    if (!confirmPassword.value?.trim()) {
      addToast({
        title: "Validation Error",
        message: "Password is required to revert this settlement.",
        type: "danger",
      });
      return;
    }
    if (trimmedReason.length < 10) {
      addToast({
        title: "Validation Error",
        message: "Revert reason must be at least 10 characters.",
        type: "danger",
      });
      return;
    }
    if (trimmedReason.length > 255) {
      addToast({
        title: "Validation Error",
        message: "Revert reason cannot exceed 255 characters.",
        type: "danger",
      });
      return;
    }

    isReviewSubmitting.value = true;
    try {
      await liqStore.revertSettlement(
        revertingId.value,
        trimmedReason,
        confirmPassword.value,
      );
      addToast({
        title: "Settlement Reverted",
        message: "The liquidation settlement was reverted to pending.",
        type: "success",
      });

      if (refreshAllCallback) await refreshAllCallback();
      if (closeReviewCallback) closeReviewCallback();

      cancelRevert();
    } catch (err) {
      addToast({
        title: "Revert Failed",
        message: err.message || "Failed to revert liquidation settlement.",
        type: "danger",
      });
    } finally {
      isReviewSubmitting.value = false;
    }
  }

  return {
    approvingId,
    rejectingId,
    revertingId,
    revisionAction,
    rejectionComment,
    confirmPassword,
    isReviewSubmitting,
    openApproveModal,
    openRejectModal,
    openRevertModal,
    cancelApprove,
    cancelReject,
    cancelRevert,
    confirmApprove,
    confirmReject,
    confirmRevert,
  };
}
