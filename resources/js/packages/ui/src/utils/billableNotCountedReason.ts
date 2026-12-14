import type { Project, Task } from '@/packages/api/src';

type BillableContext = {
    project_id: string | null;
    task_id: string | null;
};

/**
 * A8: why a time entry's billable time won't count as billable on Utilization, or null if it will.
 *
 * Utilization rule U-D2 (docs/resourcing/UTILIZATION_PLAN.md): time without a project, or on an
 * internal project or task, is internal and never counts as billable, even if the entry is billable.
 * The billable toggle is greyed out with this reason. A project or task that isn't in the lists
 * (not loaded, or not visible to the user) gets no reason.
 */
export function billableNotCountedReason(
    entry: BillableContext,
    projects: Pick<Project, 'id' | 'is_internal'>[],
    tasks: Pick<Task, 'id' | 'is_internal'>[]
): string | null {
    if (entry.project_id === null) {
        return 'Time without a project counts as internal on Utilization, even when billable. Pick a client project for it to count.';
    }
    const project = projects.find((p) => p.id === entry.project_id);
    if (project?.is_internal) {
        return "This project is internal: its time doesn't count as billable on Utilization.";
    }
    if (entry.task_id !== null) {
        const task = tasks.find((t) => t.id === entry.task_id);
        if (task?.is_internal) {
            return "This task is internal: its time doesn't count as billable on Utilization.";
        }
    }
    return null;
}
