import { beforeEach, describe, expect, it, vi } from "vitest";
import { createPinia, setActivePinia } from "pinia";

const mockApiFetch = vi.fn();
const mockWithEncryptedPassword = vi.fn();

vi.mock("../utils/apiFetch", () => ({
  apiFetch: (...args) => mockApiFetch(...args),
}));

vi.mock("../utils/crypto", () => ({
  withEncryptedPassword: (...args) => mockWithEncryptedPassword(...args),
  encryptPayload: vi.fn(),
}));

import { useReimbursementStore } from "./reimbursement";

describe("reimbursement store fetchOne loading behavior", () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    mockApiFetch.mockReset();
  });

  it("silent fetchOne does not toggle isLoading (background polling must not flash page skeletons)", async () => {
    const store = useReimbursementStore();
    let loadingDuringFetch = null;
    mockApiFetch.mockImplementation(async () => {
      loadingDuringFetch = store.isLoading;
      return { ok: true, json: async () => ({ id: 10, status: "approved" }) };
    });

    const data = await store.fetchOne(10, { silent: true });

    expect(loadingDuringFetch).toBe(false);
    expect(store.isLoading).toBe(false);
    expect(data.status).toBe("approved");
    expect(store.currentItem.id).toBe(10);
  });

  it("default fetchOne still toggles isLoading for foreground loads", async () => {
    const store = useReimbursementStore();
    let loadingDuringFetch = null;
    mockApiFetch.mockImplementation(async () => {
      loadingDuringFetch = store.isLoading;
      return { ok: true, json: async () => ({ id: 10, status: "approved" }) };
    });

    await store.fetchOne(10);

    expect(loadingDuringFetch).toBe(true);
    expect(store.isLoading).toBe(false);
  });

  it("proof upload/override actions do not toggle global isLoading (modal owns its spinner)", async () => {
    const store = useReimbursementStore();
    const loadingDuringCalls = [];
    mockWithEncryptedPassword.mockImplementation(async (_pw, payload = {}) => payload);
    mockApiFetch.mockImplementation(async () => {
      loadingDuringCalls.push(store.isLoading);
      return {
        ok: true,
        json: async () => ({ data: { proof: { id: 1 }, payout: { id: 2 } } }),
      };
    });

    const file = new File(["x"], "proof.jpg", { type: "image/jpeg" });
    await store.uploadPreGrantProof(10, file);
    await store.uploadPayoutProof(10, file);
    await store.overridePayoutProof(10, { proof_id: 1, reason: "fee differed", password: "pw" });

    expect(loadingDuringCalls).toEqual([false, false, false]);
    expect(store.isLoading).toBe(false);
  });
});
