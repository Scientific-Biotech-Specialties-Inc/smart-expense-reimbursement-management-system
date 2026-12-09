// @vitest-environment happy-dom
import { describe, it, expect } from "vitest";
import { mount } from "@vue/test-utils";
import StatusBadge from "./StatusBadge.vue";

describe("StatusBadge — Payout Verification & Dispute Tokens", () => {
  it.each([
    { status: "pending_proof", label: "Pending Proof", mediumClass: "bg-amber-50", highClass: "bg-amber-500" },
    { status: "verifying", label: "Verifying", mediumClass: "bg-blue-50", highClass: "bg-blue-600" },
    { status: "confirmed", label: "Confirmed", mediumClass: "bg-emerald-50", highClass: "bg-emerald-600" },
    { status: "disputed", label: "Disputed", mediumClass: "bg-red-50", highClass: "bg-red-600" },
    { status: "awaiting_official_pdf", label: "Awaiting Official PDF", mediumClass: "bg-amber-50", highClass: "bg-amber-600" },
  ])("renders canonical label and semantic classes for $status", ({ status, label, mediumClass, highClass }) => {
    const mediumWrapper = mount(StatusBadge, {
      props: { status, tier: "medium" },
    });
    expect(mediumWrapper.text()).toBe(label);
    expect(mediumWrapper.classes()).toContain(mediumClass);

    const highWrapper = mount(StatusBadge, {
      props: { status, tier: "high" },
    });
    expect(highWrapper.text()).toBe(label);
    expect(highWrapper.classes()).toContain(highClass);
  });

  it("handles uppercase or hyphenated payout status variants gracefully", () => {
    const upper = mount(StatusBadge, { props: { status: "PENDING_PROOF" } });
    expect(upper.text()).toBe("Pending Proof");
    expect(upper.classes()).toContain("bg-amber-50");

    const hyphenated = mount(StatusBadge, { props: { status: "awaiting-official-pdf" } });
    expect(hyphenated.text()).toBe("Awaiting Official PDF");
    expect(hyphenated.classes()).toContain("bg-amber-50");
  });
});
