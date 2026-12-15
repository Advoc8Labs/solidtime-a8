import { describe, expect, it } from 'vitest';
import {
    dismissTimezoneMismatch,
    isTimezoneMismatchDismissed,
    timezoneMismatchDismissKey,
} from './timezoneMismatch';

function memoryStorage() {
    const values = new Map<string, string>();
    return {
        getItem: (key: string) => values.get(key) ?? null,
        setItem: (key: string, value: string) => {
            values.set(key, value);
        },
    };
}

describe('timezone mismatch "Don\'t ask again"', () => {
    it('is remembered for the same user and timezone pair', () => {
        const storage = memoryStorage();
        const key = timezoneMismatchDismissKey('u1', 'America/New_York', 'Europe/Vienna');
        expect(isTimezoneMismatchDismissed(storage, key)).toBe(false);
        dismissTimezoneMismatch(storage, key);
        expect(isTimezoneMismatchDismissed(storage, key)).toBe(true);
    });

    it('asks again for another user or another timezone pair', () => {
        const storage = memoryStorage();
        dismissTimezoneMismatch(
            storage,
            timezoneMismatchDismissKey('u1', 'America/New_York', 'Europe/Vienna')
        );
        expect(
            isTimezoneMismatchDismissed(
                storage,
                timezoneMismatchDismissKey('u2', 'America/New_York', 'Europe/Vienna')
            )
        ).toBe(false);
        expect(
            isTimezoneMismatchDismissed(
                storage,
                timezoneMismatchDismissKey('u1', 'America/New_York', 'Asia/Tokyo')
            )
        ).toBe(false);
    });

    it('treats unavailable storage as not dismissed', () => {
        const broken = {
            getItem: () => {
                throw new Error('denied');
            },
            setItem: () => {
                throw new Error('denied');
            },
        };
        expect(() => dismissTimezoneMismatch(broken, 'k')).not.toThrow();
        expect(isTimezoneMismatchDismissed(broken, 'k')).toBe(false);
    });
});
