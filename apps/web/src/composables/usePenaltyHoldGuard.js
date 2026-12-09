import { computed } from "vue";
import { usePenaltyStore } from "@/stores/penalty";

/**
 * Safely read and refresh the employee's penalty hold state without throwing when Pinia
 * is uninitialized in isolated unit tests.
 */
export function usePenaltyHoldGuard() {
  let store = null;
  try {
    store = usePenaltyStore();
  } catch {
    store = null;
  }

  const isPenalized = computed(() => Boolean(store?.isPenalized));
  const hasMonetaryHold = computed(() => Boolean(store?.hasMonetaryHold));
  const isCashAdvanceBlocked = computed(
    () => Boolean(store?.isCashAdvanceBlocked ?? (isPenalized.value || hasMonetaryHold.value)),
  );
  const activeStrikesCount = computed(() => Number(store?.activeStrikesCount ?? 0));

  function refreshPenaltyHold() {
    if (!store?.fetchMyPenalties) {
      return Promise.resolve(null);
    }
    return store.fetchMyPenalties().catch(() => null);
  }

  return {
    penaltyStore: store,
    isPenalized,
    hasMonetaryHold,
    isCashAdvanceBlocked,
    activeStrikesCount,
    refreshPenaltyHold,
  };
}
