// @vitest-environment happy-dom
import { describe, it, expect, vi } from "vitest";
import { mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import DecisionConfirmationModal from "./DecisionConfirmationModal.vue";

vi.mock("@/stores/auth", () => ({
  useAuthStore: () => ({ user: { email: "approver@example.com" } }),
}));

describe("DecisionConfirmationModal", () => {
  const stubs = {
    BaseModal: { template: "<div><slot /></div>" },
  };

  it("renders plain confirmation step without yellow/amber background on reject", async () => {
    setActivePinia(createPinia());
    const wrapper = mount(DecisionConfirmationModal, {
      props: {
        isOpen: true,
        mode: "reject",
        comment: "Receipt amount does not match invoice",
        password: "",
      },
      global: { stubs },
    });

    const nextBtn = wrapper.findAll("button").find((b) => b.text().includes("Continue"));
    await nextBtn.trigger("click");

    expect(wrapper.text()).toContain("Confirm Rejection");
    expect(wrapper.text()).toContain("Rejection reason");
    expect(wrapper.text()).toContain("Receipt amount does not match invoice");
    expect(wrapper.html()).not.toContain("bg-amber-50");
    expect(wrapper.html()).not.toContain("border-amber-200");

    const backBtn = wrapper.findAll("button").find((b) => b.text().includes("Back"));
    expect(backBtn).toBeDefined();

    await wrapper.setProps({ password: "secret" });
    const confirmBtn = wrapper.findAll("button").find((b) => b.text().trim() === "Reject");
    await confirmBtn.trigger("click");
    expect(wrapper.emitted("confirm")).toHaveLength(1);
  });

  it("renders plain confirmation layout for approve mode", async () => {
    setActivePinia(createPinia());
    const wrapper = mount(DecisionConfirmationModal, {
      props: {
        isOpen: true,
        mode: "approve",
        password: "secret",
      },
      global: { stubs },
    });

    expect(wrapper.text()).toContain("Approve Request");
    expect(wrapper.find("h3").classes()).toContain("text-lg");
    expect(wrapper.html()).not.toContain("bg-amber-50");
    const cancelBtn = wrapper.findAll("button").find((b) => b.text().includes("Cancel"));
    expect(cancelBtn).toBeDefined();

    const approveBtn = wrapper.findAll("button").find((b) => b.text().trim() === "Approve");
    await approveBtn.trigger("click");
    expect(wrapper.emitted("confirm")).toHaveLength(1);
  });

  it("renders inline Fast-Track Eligible indicator below the password field without bracketed alert box", () => {
    setActivePinia(createPinia());
    const wrapper = mount(DecisionConfirmationModal, {
      props: {
        isOpen: true,
        mode: "approve",
        fastTrackEligible: true,
      },
      global: { stubs },
    });

    const indicator = wrapper.find('[data-testid="fast-track-indicator"]');
    expect(indicator.exists()).toBe(true);
    expect(indicator.text()).toBe("Fast-Track Eligible");
    expect(indicator.find("svg").exists()).toBe(true);
    expect(wrapper.text()).not.toContain("[Fast-Track Eligible]");

    // Verify Fast-Track Eligible appears after the password input in DOM order
    const html = wrapper.html();
    expect(html.indexOf('type="password"')).toBeLessThan(
      html.indexOf('data-testid="fast-track-indicator"'),
    );
  });

  it.each([
    ["reject", "bg-red-50/80", "text-red-700"],
    ["revise", "bg-yellow-50/80", "text-yellow-700"],
    ["revert", "bg-amber-50/80", "text-amber-700"],
    ["approve", "bg-emerald-50/80", "text-emerald-700"],
    ["grant", "bg-emerald-50/80", "text-emerald-700"],
    ["disburse", "bg-slate-50/80", "text-slate-700"],
  ])("applies %s header background and matching title color class", (mode, expectedBgClass, expectedTitleClass) => {
    setActivePinia(createPinia());
    const wrapper = mount(DecisionConfirmationModal, {
      props: {
        isOpen: true,
        mode,
      },
      global: { stubs },
    });

    const header = wrapper.find(".border-b.border-slate-200");
    expect(header.classes()).toContain(expectedBgClass);
    expect(wrapper.find("h3").classes()).toContain(expectedTitleClass);
  });

  it("enforces 2-step reason (10-255 chars) and password flow for revert mode", async () => {
    setActivePinia(createPinia());
    const wrapper = mount(DecisionConfirmationModal, {
      props: {
        isOpen: true,
        mode: "revert",
        comment: "  short  ",
        password: "",
      },
      global: { stubs },
    });

    expect(wrapper.text()).toContain("Revert Request to Pending");
    const nextBtn = wrapper.findAll("button").find((b) => b.text().includes("Continue"));
    expect(nextBtn).toBeDefined();
    expect(nextBtn.attributes("disabled")).toBeDefined();

    await wrapper.setProps({ comment: "Reverting approved claim to inspect VAT breakdown" });
    expect(nextBtn.attributes("disabled")).toBeUndefined();

    await nextBtn.trigger("click");
    expect(wrapper.text()).toContain("Confirm Revert to Pending");
    expect(wrapper.text()).not.toContain("Revert reason");
    expect(wrapper.text()).not.toContain("Reverting approved claim to inspect VAT breakdown");

    const revertBtn = wrapper.findAll("button").find((b) => b.text().trim() === "Revert");
    expect(revertBtn.attributes("disabled")).toBeDefined();

    await wrapper.setProps({ password: "secret-password" });
    expect(revertBtn.attributes("disabled")).toBeUndefined();

    await revertBtn.trigger("click");
    expect(wrapper.emitted("confirm")).toHaveLength(1);
  });

  it("keeps reject icon and title while closing even if parent resets mode to revise", async () => {
    setActivePinia(createPinia());
    const wrapper = mount(DecisionConfirmationModal, {
      props: {
        isOpen: true,
        mode: "reject",
      },
      global: { stubs },
    });

    expect(wrapper.text()).toContain("Reject Request");

    await wrapper.setProps({ isOpen: false, mode: "revise" });
    expect(wrapper.text()).toContain("Reject Request");
    expect(wrapper.text()).not.toContain("Request Revision");
  });

  it("shows a 2-step counter in the header for revise mode and keeps password description on step 2 only", async () => {
    setActivePinia(createPinia());
    const wrapper = mount(DecisionConfirmationModal, {
      props: {
        isOpen: true,
        mode: "revise",
        description: "Enter your password to request revision for this liquidation.",
        comment: "Please re-upload the itemized hotel receipt.",
        password: "",
      },
      global: { stubs },
    });

    // Step 1: shows Step 1 of 2 and revision instructions copy, NOT the password prompt
    expect(wrapper.find('[data-testid="decision-step-counter"]').text()).toBe("Step 1 of 2");
    expect(wrapper.text()).toContain("Provide revision instructions for the applicant.");
    expect(wrapper.text()).not.toContain("Enter your password to request revision");

    // Advance to Step 2
    const nextBtn = wrapper.findAll("button").find((b) => b.text().includes("Continue"));
    await nextBtn.trigger("click");

    expect(wrapper.find('[data-testid="decision-step-counter"]').text()).toBe("Step 2 of 2");
    expect(wrapper.text()).toContain("Confirm Revision Request");
    expect(wrapper.text()).toContain("Enter your password to request revision for this liquidation.");
    expect(wrapper.text()).not.toContain("Revision instructions");
    expect(wrapper.text()).not.toContain("Please re-upload the itemized hotel receipt.");
  });

  it("hides the 2-step counter for single-step flows (approve or passwordless reject)", () => {
    setActivePinia(createPinia());
    const approveWrapper = mount(DecisionConfirmationModal, {
      props: { isOpen: true, mode: "approve" },
      global: { stubs },
    });
    expect(approveWrapper.find('[data-testid="decision-step-counter"]').exists()).toBe(false);

    const passwordlessReject = mount(DecisionConfirmationModal, {
      props: { isOpen: true, mode: "reject", requirePassword: false },
      global: { stubs },
    });
    expect(passwordlessReject.find('[data-testid="decision-step-counter"]').exists()).toBe(false);
  });
});
