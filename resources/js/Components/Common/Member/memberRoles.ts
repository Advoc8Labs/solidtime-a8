import type { Role } from '@/types/jetstream';

/**
 * A8: which roles a member's role can be changed to in the edit modal, mirroring MemberService::changeRole:
 * nobody becomes a placeholder, the owner's role can't change (transfer ownership instead), a placeholder's
 * role can't change, and only someone who can transfer ownership may pick Owner.
 */
export function selectableMemberRoles(
    roles: Role[],
    currentRole: string | undefined,
    canTransferOwnership: boolean
): Role[] {
    return roles.filter((role) => {
        if (role.key === currentRole) {
            return true;
        }
        if (role.key === 'placeholder') {
            return false;
        }
        if (role.key === 'owner') {
            return canTransferOwnership;
        }
        return true;
    });
}

/** Why the role can't be changed, or null if it can. */
export function memberRoleLockedReason(currentRole: string | undefined): string | null {
    if (currentRole === 'owner') {
        return "Transfer ownership first to change the owner's role.";
    }
    if (currentRole === 'placeholder') {
        return "Placeholders can't sign in. Invite them to give them a role.";
    }
    return null;
}
