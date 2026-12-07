// @vitest-environment happy-dom
import { describe, it, expect } from "vitest";
import { mount } from "@vue/test-utils";
import BaseUtilityToolbar from "@/components/base/BaseUtilityToolbar.vue";

describe("BaseUtilityToolbar — Sort By functionality", () => {
  const sampleSortOptions = [
    { value: "newest", label: "Newest First" },
    { value: "oldest", label: "Oldest First" },
    { value: "name-asc", label: "Name: A to Z" },
    { value: "name-desc", label: "Name: Z to A" },
    { value: "price-desc", label: "Price: High to Low" },
    { value: "price-asc", label: "Price: Low to High" },
    { value: "category-asc", label: "Category: A to Z" },
    { value: "status-asc", label: "Status: A to Z" },
  ];

  it("does not render the Sort By button when sortOptions is empty", () => {
    const wrapper = mount(BaseUtilityToolbar, {
      props: {
        statuses: ["All", "Pending"],
        sortOptions: [],
      },
    });

    const buttons = wrapper.findAll("button");
    const sortButton = buttons.find((btn) => btn.text().includes("Sort"));
    expect(sortButton).toBeUndefined();
  });

  it("renders the Sort By button when sortOptions are provided", () => {
    const wrapper = mount(BaseUtilityToolbar, {
      props: {
        statuses: ["All", "Pending"],
        sortOptions: sampleSortOptions,
        sortValue: "newest",
      },
    });

    const buttons = wrapper.findAll("button");
    const sortButton = buttons.find((btn) => btn.text().includes("Sort"));
    expect(sortButton).toBeDefined();
    expect(sortButton.text()).toBe("Sort by");
  });

  it("dynamically shows 'Sort: [Label]' when non-default sort is active", () => {
    const wrapper = mount(BaseUtilityToolbar, {
      props: {
        statuses: ["All", "Pending"],
        sortOptions: sampleSortOptions,
        sortValue: "price-desc",
      },
    });

    const buttons = wrapper.findAll("button");
    const sortButton = buttons.find((btn) => btn.text().includes("Sort"));
    expect(sortButton.text()).toBe("Sort: Price: High to Low");
  });

  it("toggles the sort dropdown and emits update:sortValue when an option is clicked", async () => {
    const wrapper = mount(BaseUtilityToolbar, {
      props: {
        statuses: ["All", "Pending"],
        sortOptions: sampleSortOptions,
        sortValue: "newest",
      },
    });

    // Find sort button
    const buttons = wrapper.findAll("button");
    const sortButton = buttons.find((btn) => btn.text().includes("Sort"));
    
    // Open dropdown
    await sortButton.trigger("click");

    // Check options rendered
    const optionButtons = wrapper.findAll("div.origin-top-left button");
    expect(optionButtons.length).toBe(sampleSortOptions.length);

    // Click 'Name: A to Z'
    const nameAscOption = optionButtons.find((btn) => btn.text().includes("Name: A to Z"));
    expect(nameAscOption).toBeDefined();
    await nameAscOption.trigger("click");

    expect(wrapper.emitted("update:sortValue")).toBeTruthy();
    expect(wrapper.emitted("update:sortValue")[0]).toEqual(["name-asc"]);
  });

  it("renders extra-filters slot inside the filter popover", async () => {
    const wrapper = mount(BaseUtilityToolbar, {
      slots: {
        "extra-filters": '<div data-testid="custom-filter">Custom Filter Content</div>',
      },
    });

    const filterButton = wrapper.findAll("button").find((btn) => btn.text().includes("Filters"));
    expect(filterButton).toBeDefined();

    await filterButton.trigger("click");
    expect(wrapper.find('[data-testid="custom-filter"]').exists()).toBe(true);
    expect(wrapper.text()).toContain("Custom Filter Content");
  });

  it("renders a flat single-surface Status & Category menu without outer p-3 or nested grey boxes, and emits updates", async () => {
    const wrapper = mount(BaseUtilityToolbar, {
      props: {
        statuses: ["All", "Pending", "Under Review", "Liquidated"],
        statusValue: "All",
        categories: ["All", "Meals", "Travel"],
        categoryValue: "All",
      },
    });

    const filterButton = wrapper
      .findAll("button")
      .find((btn) => btn.text().includes("Filters"));
    expect(filterButton.attributes("aria-expanded")).toBe("false");

    await filterButton.trigger("click");
    expect(filterButton.attributes("aria-expanded")).toBe("true");

    const popover = wrapper.find("div.origin-top-left");
    expect(popover.exists()).toBe(true);
    expect(popover.classes()).toContain("p-1.5");
    expect(popover.classes()).toContain("overflow-y-auto");
    expect(popover.classes()).toContain("scrollbar-none");
    expect(popover.classes()).not.toContain("p-3");
    expect(popover.find(".bg-slate-50\\/70").exists()).toBe(false);

    const pendingBtn = popover
      .findAll("button")
      .find((btn) => btn.text().trim() === "Pending");
    await pendingBtn.trigger("click");
    expect(wrapper.emitted("update:statusValue")).toEqual([["Pending"]]);

    const mealsBtn = popover
      .findAll("button")
      .find((btn) => btn.text().trim() === "Meals");
    await mealsBtn.trigger("click");
    expect(wrapper.emitted("update:categoryValue")).toEqual([["Meals"]]);

    await wrapper.trigger("keydown.escape");
    expect(filterButton.attributes("aria-expanded")).toBe("false");
    expect(wrapper.find("div.origin-top-left").exists()).toBe(false);
  });
});

