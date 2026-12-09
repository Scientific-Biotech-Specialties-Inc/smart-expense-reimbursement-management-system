// @vitest-environment happy-dom
import { describe, it, expect, vi, beforeEach } from "vitest";
import { mount } from "@vue/test-utils";
import { nextTick } from "vue";
import { createPinia, setActivePinia } from "pinia";
import { useAuthStore } from "@/stores/auth";
import PayoutDetailsModal from "./PayoutDetailsModal.vue";

describe("PayoutDetailsModal — Masked Proof, 1-Click Confirm & Dispute Controls", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  const baseDisbursedReimbursement = {
    id: 50,
    rawId: 50,
    type: "reimbursement",
    user_id: 9,
    amount: 3200,
    currency: "PHP",
    description: "Hotel Accommodation",
    payoutMethod: "Bank Transfer",
    requestDate: "2026-12-01",
    approvedDate: "2026-12-02",
    grantedDate: "2026-12-05",
    approvedBy: "Approver Dan",
    grantedBy: "Finance Jane",
    acknowledged: false,
    payout: {
      id: 12,
      status: "disbursed",
      payout_method: "Bank Transfer",
      disbursed_at: "2026-12-05T10:00:00Z",
      response_due_at: "2026-12-10T10:00:00Z",
      latest_disbursement_proof: {
        id: 88,
        content_match_status: "passed",
        masked_file_path: "payout-proofs/masked/88.png",
      },
    },
    audit_trail: [],
  };

  it("shows Medium Date response_due_at deadline and View Proof button", () => {
    const auth = useAuthStore();
    auth.user = { id: 9, name: "Employee Juan" };

    const wrapper = mount(PayoutDetailsModal, {
      props: {
        record: baseDisbursedReimbursement,
        isAdmin: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseButton: false,
          BaseSignaturePad: true,
          ConfirmModal: true,
        },
      },
    });

    const deadline = wrapper.find('[data-testid="payout-response-deadline"]');
    expect(deadline.exists()).toBe(true);
    expect(deadline.text()).toContain("Dec 10, 2026");
    expect(deadline.text()).not.toContain("2026-12-10");

    const viewProofBtn = wrapper.find('[data-testid="view-payout-proof-btn"]');
    expect(viewProofBtn.exists()).toBe(true);
  });

  it("triggers ConfirmModal on 1-click Confirm Receipt and emits confirm-receipt", async () => {
    const auth = useAuthStore();
    auth.user = { id: 9, name: "Employee Juan" };

    const wrapper = mount(PayoutDetailsModal, {
      props: {
        record: baseDisbursedReimbursement,
        isAdmin: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseSignaturePad: true,
          ConfirmModal: {
            template: '<div data-testid="confirm-receipt-modal"><button data-testid="confirm-modal-ok" @click="$emit(\'confirm\')">OK</button></div>',
            props: ["isOpen", "title", "message"],
          },
        },
      },
    });

    const confirmBtn = wrapper.find('[data-testid="confirm-receipt-btn"]');
    expect(confirmBtn.exists()).toBe(true);
    await confirmBtn.trigger("click");
    await nextTick();

    const okBtn = wrapper.find('[data-testid="confirm-modal-ok"]');
    expect(okBtn.exists()).toBe(true);
    await okBtn.trigger("click");
    await nextTick();

    expect(wrapper.emitted("confirm-receipt")).toBeTruthy();
  });

  it("emits open-dispute when employee clicks Funds Not Received", async () => {
    const auth = useAuthStore();
    auth.user = { id: 9, name: "Employee Juan" };

    const wrapper = mount(PayoutDetailsModal, {
      props: {
        record: baseDisbursedReimbursement,
        isAdmin: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseSignaturePad: true,
          ConfirmModal: true,
        },
      },
    });

    const disputeBtn = wrapper.find('[data-testid="funds-not-received-btn"]');
    expect(disputeBtn.exists()).toBe(true);
    await disputeBtn.trigger("click");
    await nextTick();

    expect(wrapper.emitted("open-dispute")).toBeTruthy();
  });

  it("shows PDF-only Official Statement upload control when active dispute is awaiting_official_pdf", () => {
    const auth = useAuthStore();
    auth.user = { id: 9, name: "Employee Juan" };

    const awaitingPdfRecord = {
      ...baseDisbursedReimbursement,
      payout: {
        ...baseDisbursedReimbursement.payout,
        status: "disputed",
        active_dispute: {
          id: 33,
          status: "awaiting_official_pdf",
          reason: "No funds in BDO account",
        },
      },
    };

    const wrapper = mount(PayoutDetailsModal, {
      props: {
        record: awaitingPdfRecord,
        isAdmin: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseSignaturePad: true,
          ConfirmModal: true,
        },
      },
    });

    const pdfInput = wrapper.find('[data-testid="official-pdf-file-input"]');
    expect(pdfInput.exists()).toBe(true);
    expect(pdfInput.attributes("accept")).toContain(".pdf");
  });

  it("shows Review Dispute button for Finance/Admin when active_dispute exists", async () => {
    const auth = useAuthStore();
    auth.user = { id: 1, name: "Finance Admin" };

    const disputedRecord = {
      ...baseDisbursedReimbursement,
      payout: {
        ...baseDisbursedReimbursement.payout,
        status: "disputed",
        active_dispute: {
          id: 33,
          status: "open",
          reason: "Funds not credited",
        },
      },
    };

    const wrapper = mount(PayoutDetailsModal, {
      props: {
        record: disputedRecord,
        isAdmin: true,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseSignaturePad: true,
          ConfirmModal: true,
        },
      },
    });

    const reviewBtn = wrapper.find('[data-testid="review-dispute-btn"]');
    expect(reviewBtn.exists()).toBe(true);
    await reviewBtn.trigger("click");
    expect(wrapper.emitted("review-dispute")?.[0]).toEqual([33]);
  });

  it("hides Acknowledge Payout button for pending_proof, verifying, and disputed payouts", () => {
    const auth = useAuthStore();
    auth.user = { id: 9, name: "Employee Juan" };

    for (const status of ["pending_proof", "verifying", "disputed"]) {
      const wrapper = mount(PayoutDetailsModal, {
        props: {
          record: {
            ...baseDisbursedReimbursement,
            payout: {
              ...baseDisbursedReimbursement.payout,
              status,
              active_dispute: status === "disputed" ? { id: 33, status: "open" } : null,
            },
          },
          isAdmin: false,
        },
        global: {
          stubs: {
            StatusBadge: true,
            BaseSignaturePad: true,
            ConfirmModal: true,
          },
        },
      });

      expect(wrapper.find('[data-testid="acknowledge-payout-btn"]').exists()).toBe(false);
    }
  });

  it("hides Funds Not Received button on PHP 0.00 Penalty Offset payouts while keeping Confirm Receipt visible", () => {
    const auth = useAuthStore();
    auth.user = { id: 9, name: "Employee Juan" };

    const wrapper = mount(PayoutDetailsModal, {
      props: {
        record: {
          ...baseDisbursedReimbursement,
          amount: 0,
          payoutMethod: "Penalty Offset",
          payout: {
            ...baseDisbursedReimbursement.payout,
            payout_method: "Penalty Offset",
            amount: "0.00",
          },
        },
        isAdmin: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseSignaturePad: true,
          ConfirmModal: true,
        },
      },
    });

    expect(wrapper.find('[data-testid="confirm-receipt-btn"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="funds-not-received-btn"]').exists()).toBe(false);
  });

  it("shows Revert to Disbursed only to non-owner admins on dispute-closed confirmed payouts and emits revert-to-disbursed", async () => {
    const auth = useAuthStore();
    auth.user = { id: 1, name: "Finance Admin" };

    const disputeClosedRecord = {
      ...baseDisbursedReimbursement,
      acknowledged: true,
      payout: {
        ...baseDisbursedReimbursement.payout,
        status: "confirmed",
        confirmed_at: "2026-12-09T07:46:50Z",
        acknowledged_at: "2026-12-09T07:46:50Z",
        active_dispute: null,
        latest_resolved_dispute: {
          id: 22,
          status: "resolved_confirmed",
        },
      },
    };

    const adminWrapper = mount(PayoutDetailsModal, {
      props: {
        record: disputeClosedRecord,
        isAdmin: true,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseSignaturePad: true,
          ConfirmModal: true,
        },
      },
    });

    const revertBtn = adminWrapper.find('[data-testid="revert-to-disbursed-btn"]');
    expect(revertBtn.exists()).toBe(true);
    await revertBtn.trigger("click");
    await nextTick();
    expect(adminWrapper.emitted("revert-to-disbursed")).toBeTruthy();

    // Hidden for direct confirmed payout with no closed dispute
    const directConfirmedWrapper = mount(PayoutDetailsModal, {
      props: {
        record: {
          ...disputeClosedRecord,
          payout: {
            ...disputeClosedRecord.payout,
            latest_resolved_dispute: null,
          },
        },
        isAdmin: true,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseSignaturePad: true,
          ConfirmModal: true,
        },
      },
    });
    expect(directConfirmedWrapper.find('[data-testid="revert-to-disbursed-btn"]').exists()).toBe(false);

    // Hidden for employee / non-admin
    auth.user = { id: 9, name: "Employee Juan" };
    const employeeWrapper = mount(PayoutDetailsModal, {
      props: {
        record: disputeClosedRecord,
        isAdmin: false,
      },
      global: {
        stubs: {
          StatusBadge: true,
          BaseSignaturePad: true,
          ConfirmModal: true,
        },
      },
    });
    expect(employeeWrapper.find('[data-testid="revert-to-disbursed-btn"]').exists()).toBe(false);
  });
});
