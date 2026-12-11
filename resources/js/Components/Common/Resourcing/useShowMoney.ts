import { useStorage } from '@vueuse/core';

/** Where the "Show $" choice of the Plan and Tracking tabs is remembered (one setting for both). */
export const SHOW_MONEY_STORAGE_KEY = 'resourcing-plan-show-money';

/** The remembered "Show $" choice, off by default. Callers still check `resourcing:view-costs`. */
export function useShowMoneySetting() {
    return useStorage(SHOW_MONEY_STORAGE_KEY, false);
}
