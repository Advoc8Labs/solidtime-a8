// A8: "Don't ask again" for the timezone mismatch modal, remembered per user and timezone pair, so a
// new mismatch (another device timezone or another profile timezone) asks again.

export const TIMEZONE_HELPER_TEXT =
    'Your timezone sets how times are shown and where timesheet weeks start and end.';

export function timezoneMismatchDismissKey(
    userId: string | null | undefined,
    profileTimezone: string,
    deviceTimezone: string
): string {
    return `timezone-mismatch-dismissed:${userId ?? 'guest'}:${profileTimezone}:${deviceTimezone}`;
}

export function isTimezoneMismatchDismissed(
    storage: Pick<Storage, 'getItem'>,
    key: string
): boolean {
    try {
        return storage.getItem(key) === 'true';
    } catch {
        return false;
    }
}

export function dismissTimezoneMismatch(storage: Pick<Storage, 'setItem'>, key: string): void {
    try {
        storage.setItem(key, 'true');
    } catch {
        // Storage can be unavailable (private mode); the session flag still hides the modal.
    }
}
