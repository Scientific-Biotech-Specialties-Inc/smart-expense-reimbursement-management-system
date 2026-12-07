// @vitest-environment happy-dom
import { describe, it, expect } from "vitest";
import { mount } from "@vue/test-utils";
import BaseDropdownOptionList from "@/components/base/BaseDropdownOptionList.vue";

describe("BaseDropdownOptionList", () => {
  it("renders string options, marks the active option with aria-pressed, and emits update:modelValue", async () => {
    const wrapper = mount(BaseDropdownOptionList, {
      props: {
        title: "Status",
        options: ["All", "Pending", "Liquidated"],
        modelValue: "All",
        keyPrefix: "status",
      },
    });

    expect(wrapper.text()).toContain("Status");
    expect(wrapper.find(".bg-slate-50\\/70").exists()).toBe(false);
    expect(wrapper.find(".scrollbar-thin").exists()).toBe(false);
    expect(wrapper.find(".overflow-y-auto.scrollbar-none").exists()).toBe(true);

    const buttons = wrapper.findAll("button");
    expect(buttons).toHaveLength(3);
    expect(buttons[0].attributes("aria-pressed")).toBe("true");
    expect(buttons[1].attributes("aria-pressed")).toBe("false");

    await buttons[2].trigger("click");
    expect(wrapper.emitted("update:modelValue")).toEqual([["Liquidated"]]);
  });

  it("normalizes { value, label } option objects", async () => {
    const wrapper = mount(BaseDropdownOptionList, {
      props: {
        title: "Sort by",
        options: [
          { value: "newest", label: "Newest First" },
          { value: "oldest", label: "Oldest First" },
        ],
        modelValue: "newest",
        keyPrefix: "sort",
      },
    });

    const buttons = wrapper.findAll("button");
    expect(buttons[0].text()).toContain("Newest First");
    await buttons[1].trigger("click");
    expect(wrapper.emitted("update:modelValue")).toEqual([["oldest"]]);
  });
});
