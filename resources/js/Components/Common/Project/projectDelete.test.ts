import { describe, expect, it } from 'vitest';
import { projectDeleteBlockedReason } from './projectDelete';

describe('projectDeleteBlockedReason', () => {
    it('blocks projects with tracked time, then projects with tasks', () => {
        expect(projectDeleteBlockedReason({ spent_time: 60 }, 2)).toBe(
            'Has time entries. Archive it instead.'
        );
        expect(projectDeleteBlockedReason({ spent_time: 0 }, 2)).toBe(
            'Has tasks. Archive it instead.'
        );
    });

    it('allows deleting an unused project', () => {
        expect(projectDeleteBlockedReason({ spent_time: 0 }, 0)).toBeNull();
    });
});
