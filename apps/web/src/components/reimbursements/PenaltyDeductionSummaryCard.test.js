// @vitest-environment happy-dom
import { describe, it, expect } from "vitest";
import { mount } from "@vue/test-utils";
import PenaltyDeductionSummaryCard from "./PenaltyDeductionSummaryCard.vue";

describe("PenaltyDeductionSummaryCard", () => {
  it("does not render when deduction and unpaid penalty are both zero", () => {
    const wrapper = mount(PenaltyDeductionSummaryCard, {
      props: {
        grossAmount: 1000,
        deductionAmount: 0,
        netPayoutAmount: 1000,
        unpaidPenaltyTotal: 0,
        isLocked: false,
      },
    });

    expect(wrapper.find('[data-testid="penalty-deduction-summary"]').exists()).toBe(false);
  });

  it("renders estimated preview with FIFO allocations and carry-forward note", () => {
    const wrapper = mount(PenaltyDeductionSummaryCard, {
      props: {
        grossAmount: 300,
        deductionAmount: 300,
        netPayoutAmount: 0,
        unpaidPenaltyTotal: 500,
        remainingPenaltyAfter: 200,
        allocations: [
          {
            cash_advance_id: 1,
            reference_no: "CA-2026-00001",
            purpose: "Client Visit",
            allocated_amount: 300,
          },
        ],
        isLocked: false,
      },
    });

    expect(wrapper.find('[data-testid="penalty-deduction-summary"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="penalty-offset-badge"]').text()).toContain("Penalty offset");
    expect(wrapper.find('[data-testid="penalty-gross-amount"]').text()).toContain("300.00");
    expect(wrapper.find('[data-testid="penalty-deducted-amount"]').text()).toContain("300.00");
    expect(wrapper.find('[data-testid="penalty-net-amount"]').text()).toContain("0.00");
    expect(wrapper.find('[data-testid="penalty-overdue-left"]').text()).toContain("Overdue left");
    expect(wrapper.find('[data-testid="penalty-overdue-left-amount"]').text()).toContain("200.00");
    expect(wrapper.find('[data-testid="penalty-allocations-list"]').text()).toContain("CA-2026-00001");
  });

  it("shows overdue left as PHP 0.00 when the deduction fully covers the unpaid penalty", () => {
    const wrapper = mount(PenaltyDeductionSummaryCard, {
      props: {
        grossAmount: 1000,
        deductionAmount: 500,
        netPayoutAmount: 500,
        unpaidPenaltyTotal: 500,
        remainingPenaltyAfter: 0,
        isLocked: false,
      },
    });

    expect(wrapper.find('[data-testid="penalty-overdue-left-amount"]').text()).toContain("0.00");
  });

  it("renders locked applied state with overdue left remaining", () => {
    const wrapper = mount(PenaltyDeductionSummaryCard, {
      props: {
        grossAmount: 1000,
        deductionAmount: 200,
        netPayoutAmount: 800,
        unpaidPenaltyTotal: 500,
        remainingPenaltyAfter: 300,
        allocations: [
          {
            id: 7,
            cash_advance_id: 2,
            reference_no: "CA-2026-00002",
            amount: 200,
          },
        ],
        isLocked: true,
      },
    });

    expect(wrapper.text()).toContain("Penalty deducted");
    expect(wrapper.find('[data-testid="penalty-offset-badge"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="penalty-overdue-left-amount"]').text()).toContain("300.00");
    expect(wrapper.find('[data-testid="penalty-net-amount"]').text()).toContain("800.00");
  });
});
