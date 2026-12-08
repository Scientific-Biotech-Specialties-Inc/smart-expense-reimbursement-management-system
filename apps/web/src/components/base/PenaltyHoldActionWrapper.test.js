// @vitest-environment happy-dom
import { describe, it, expect } from "vitest";
import { mount } from "@vue/test-utils";
import PenaltyHoldActionWrapper from "@/components/base/PenaltyHoldActionWrapper.vue";

describe("PenaltyHoldActionWrapper", () => {
  it("renders slot cleanly without red dot or title when not penalized", () => {
    const wrapper = mount(PenaltyHoldActionWrapper, {
      props: { isPenalized: false, activeStrikesCount: 0 },
      slots: {
        default: '<button id="test-btn">New Request</button>',
      },
    });

    expect(wrapper.find('[data-testid="penalty-hold-indicator"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="penalty-hold-tooltip"]').exists()).toBe(false);
    expect(wrapper.attributes("title")).toBeUndefined();
  });

  it("renders red dot with native title tooltip and screen-reader label when penalized", () => {
    const wrapper = mount(PenaltyHoldActionWrapper, {
      props: { isPenalized: true, activeStrikesCount: 2 },
      slots: {
        default: '<button id="test-btn" disabled>New Request</button>',
      },
    });

    const dot = wrapper.find('[data-testid="penalty-hold-indicator"]');
    expect(dot.exists()).toBe(true);
    expect(dot.attributes("title")).toContain("2 active strikes");
    expect(wrapper.attributes("title")).toContain("2 active strikes");
    expect(wrapper.find('[data-testid="penalty-hold-tooltip"]').exists()).toBe(false);
  });
});
