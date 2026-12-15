import { describe, expect, it } from 'vitest';
import { memberRoleLockedReason, selectableMemberRoles } from './memberRoles';

const roles = ['owner', 'admin', 'manager', 'employee', 'placeholder'].map((key) => ({
    key,
    name: key,
    description: '',
}));
const keys = (list: { key: string }[]) => list.map((role) => role.key);

describe('selectableMemberRoles', () => {
    it('never offers Placeholder and offers Owner only to someone who can transfer ownership', () => {
        expect(keys(selectableMemberRoles(roles, 'employee', false))).toEqual([
            'admin',
            'manager',
            'employee',
        ]);
        expect(keys(selectableMemberRoles(roles, 'employee', true))).toEqual([
            'owner',
            'admin',
            'manager',
            'employee',
        ]);
    });

    it('keeps the current role so the select can show it', () => {
        expect(keys(selectableMemberRoles(roles, 'placeholder', false))).toContain('placeholder');
        expect(keys(selectableMemberRoles(roles, 'owner', false))).toContain('owner');
    });
});

describe('memberRoleLockedReason', () => {
    it('locks the owner and placeholders only', () => {
        expect(memberRoleLockedReason('owner')).toBe(
            "Transfer ownership first to change the owner's role."
        );
        expect(memberRoleLockedReason('placeholder')).not.toBeNull();
        expect(memberRoleLockedReason('admin')).toBeNull();
        expect(memberRoleLockedReason(undefined)).toBeNull();
    });
});
