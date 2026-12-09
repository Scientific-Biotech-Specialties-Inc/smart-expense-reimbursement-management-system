// @vitest-environment happy-dom
import { describe, it, expect, beforeEach, vi } from "vitest";
import { createPinia, setActivePinia } from "pinia";
import { useCashAdvanceStore } from "./cashAdvance";
import { apiFetch } from "../utils/apiFetch";

vi.mock("../utils/apiFetch", () => ({
  apiFetch: vi.fn(),
}));

describe("useCashAdvanceStore reviewer note normalization", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  it("shows the latest approval action comment as reviewer note for reverted (pending) advances", async () => {
    apiFetch.mockResolvedValue({
      ok: true,
      json: async () => [
        {
          id: 1,
          status: "pending",
          amount: 1000,
          approval_actions: [
            { action: "approved", comment: "Approved earlier" },
            { action: "revised", comment: "Revert reason saved as note" },
          ],
        },
      ],
    });

    const store = useCashAdvanceStore();
    await store.fetchAll();

    expect(store.items[0].adminNotes).toBe("Revert reason saved as note");
  });
});
