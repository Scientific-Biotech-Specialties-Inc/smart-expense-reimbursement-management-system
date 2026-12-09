// @vitest-environment happy-dom
import { describe, it, expect } from "vitest";
import { mount } from "@vue/test-utils";
import BaseKpiGrid from "./BaseKpiGrid.vue";

describe("BaseKpiGrid", () => {
  it("formats decimal values to 2 decimal places in KPI cards", () => {
    const kpis = [
      { label: "Total Reimbursement", value: "₱7,510.4", sub: "Approved claims" },
      { label: "Requests Count", value: 7, sub: "All filed requests" },
      { label: "Total Filed Cash Advance", value: 1200.1, sub: "Total amount" },
      { label: "Total Filed Liquidation", value: "₱44,750", sub: "Total amount" },
    ];

    const wrapper = mount(BaseKpiGrid, {
      props: { kpis, isLoading: false },
    });

    const values = wrapper.findAll(".kpi-value").map((el) => el.text());

    expect(values).toEqual([
      "₱7,510.40",
      "7",
      "1,200.10",
      "₱44,750.00",
    ]);
  });

  it("renders plain white KPI cards without top colored border strip", () => {
    const kpis = [
      { label: "Active Advances", value: 8, sub: "To reconcile", accent: "bg-amber-500" },
    ];

    const wrapper = mount(BaseKpiGrid, {
      props: { kpis, isLoading: false },
    });

    expect(wrapper.find(".h-0\\.5").exists()).toBe(false);
  });

  it("omits the top sub label on KPI cards and skeletons while preserving bottom label", () => {
    const kpis = [
      { label: "Total Reimbursement", value: "₱7,510.4", sub: "Approved claims" },
    ];

    const loadedWrapper = mount(BaseKpiGrid, {
      props: { kpis, isLoading: false },
    });

    expect(loadedWrapper.find(".text-eyebrow").exists()).toBe(false);
    expect(loadedWrapper.text()).not.toContain("Approved claims");
    expect(loadedWrapper.find(".kpi-label").text()).toBe("Total Reimbursement");

    const loadingWrapper = mount(BaseKpiGrid, {
      props: { kpis, isLoading: true },
    });

    expect(loadingWrapper.text()).not.toContain("Approved claims");
    expect(loadingWrapper.find(".kpi-label").text()).toBe("Total Reimbursement");
  });

  it("renders a top-right switch button for cards with alternate state and toggles cleanly", async () => {
    const kpis = [
      { key: "employees", label: "Total Employees", value: 4 },
      {
        key: "reimbursements",
        label: "Approved Reimbursements",
        value: "PHP 2,500.50",
        alternate: {
          label: "Total Requested Reimbursements",
          value: "PHP 400.00",
        },
      },
    ];

    const wrapper = mount(BaseKpiGrid, {
      props: { kpis, isLoading: false },
    });

    expect(wrapper.find('[data-testid="kpi-switch-employees"]').exists()).toBe(false);

    const toggleBtn = wrapper.find('[data-testid="kpi-switch-reimbursements"]');
    expect(toggleBtn.exists()).toBe(true);
    expect(toggleBtn.attributes("aria-pressed")).toBe("false");
    expect(wrapper.text()).toContain("Approved Reimbursements");
    expect(wrapper.text()).toContain("PHP 2,500.50");

    await toggleBtn.trigger("click");

    expect(toggleBtn.attributes("aria-pressed")).toBe("true");
    expect(wrapper.text()).toContain("Total Requested Reimbursements");
    expect(wrapper.text()).toContain("PHP 400.00");
    expect(wrapper.text()).not.toContain("Approved Reimbursements");

    await toggleBtn.trigger("click");

    expect(toggleBtn.attributes("aria-pressed")).toBe("false");
    expect(wrapper.text()).toContain("Approved Reimbursements");
    expect(wrapper.text()).toContain("PHP 2,500.50");
  });
});
