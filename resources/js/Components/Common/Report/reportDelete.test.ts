import { describe, expect, it } from 'vitest';
import { reportDeleteMessage } from './reportDelete';

describe('reportDeleteMessage', () => {
    it('warns that a public link stops working', () => {
        expect(reportDeleteMessage({ name: 'Q4 hours', is_public: true })).toBe(
            "Delete 'Q4 hours'? Its public link stops working immediately."
        );
    });

    it('only asks for a private report', () => {
        expect(reportDeleteMessage({ name: 'Q4 hours', is_public: false })).toBe(
            "Delete 'Q4 hours'?"
        );
    });
});
