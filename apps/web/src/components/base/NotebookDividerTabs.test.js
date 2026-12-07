// @vitest-environment happy-dom
import { describe, it, expect } from "vitest";
import { mount } from "@vue/test-utils";
import { Receipt, Wallet, FilePieChart, History } from "lucide-vue-next";
import NotebookDividerTabs from "@/components/base/NotebookDividerTabs.vue";

const sampleTabs = [
  { key: "reimbursements", label: "Reimbursements", count: 1, icon: Receipt, color: "sky" },
  { key: "cash_advances", label: "Cash Advances", count: 5, icon: Wallet, color: "violet" },
  { key: "liquidations", label: "Liquidations", count: 1, icon: FilePieChart, color: "emerald" },
  { key: "audit", label: "Activity Log", count: 128, icon: History, color: "amber" },
];

describe("NotebookDividerTabs", () => {
  it("renders accessible non-shifting divider tabs with roving tabindex and keyboard navigation", async () => {
    const wrapper = mount(NotebookDividerTabs, {
      attachTo: document.body,
      props: {
        tabs: sampleTabs,
        modelValue: "reimbursements",
        idPrefix: "overview",
      },
    });

    expect(wrapper.find('[role="tablist"]').exists()).toBe(true);

    const activeTab = wrapper.find('[data-testid="modal-tab-reimbursements"]');
    expect(activeTab.attributes("aria-selected")).toBe("true");
    expect(activeTab.attributes("tabindex")).toBe("0");
    expect(activeTab.attributes("aria-controls")).toBe("overview-panel-reimbursements");
    expect(activeTab.attributes("id")).toBe("overview-tab-reimbursements");
    expect(activeTab.text()).toContain("Reimbursements");
    expect(activeTab.text()).toContain("1");

    const inactiveTab = wrapper.find('[data-testid="modal-tab-cash_advances"]');
    expect(inactiveTab.attributes("aria-selected")).toBe("false");
    expect(inactiveTab.attributes("tabindex")).toBe("-1");
    expect(inactiveTab.attributes("aria-controls")).toBe("overview-panel-cash_advances");
    expect(inactiveTab.classes()).toContain("notebook-divider-tab");
    expect(inactiveTab.classes()).not.toContain("hover:w-44");
    expect(inactiveTab.text()).toContain("Cash Advances");

    await activeTab.trigger("keydown", { key: "ArrowRight" });
    expect(wrapper.emitted("update:modelValue")?.[0]).toEqual(["cash_advances"]);

    await activeTab.trigger("keydown", { key: "End" });
    expect(wrapper.emitted("update:modelValue")?.[1]).toEqual(["audit"]);

    await inactiveTab.trigger("keydown", { key: "Home" });
    expect(wrapper.emitted("update:modelValue")?.[2]).toEqual(["reimbursements"]);

    await inactiveTab.trigger("click");
    expect(wrapper.emitted("update:modelValue")?.[3]).toEqual(["cash_advances"]);

    wrapper.unmount();
  });
});
