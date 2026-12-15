import type { Project } from '@/packages/api/src';

/**
 * A8: why a project can't be deleted, or null if it can. The server refuses to delete a project that has time
 * entries or tasks (ProjectController::destroy); the list knows the tracked time and the tasks.
 */
export function projectDeleteBlockedReason(
    project: Pick<Project, 'spent_time'>,
    taskCount: number
): string | null {
    if (project.spent_time > 0) {
        return 'Has time entries. Archive it instead.';
    }
    if (taskCount > 0) {
        return 'Has tasks. Archive it instead.';
    }
    return null;
}
