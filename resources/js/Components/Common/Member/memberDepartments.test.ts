import { describe, expect, it } from 'vitest';
import { departmentSuggestions } from './memberDepartments';

describe('departmentSuggestions', () => {
    it('lists each department once, sorted, without empty values', () => {
        expect(
            departmentSuggestions([
                { department: 'Content' },
                { department: null },
                { department: '  ' },
                { department: 'content' },
                { department: ' Design ' },
                { department: 'Accounts' },
            ])
        ).toEqual(['Accounts', 'Content', 'Design']);
    });
});
