import { describe, expect, it } from 'vitest';
import { billableNotCountedReason } from './billableNotCountedReason';

const projects = [
    { id: 'client-project', is_internal: false },
    { id: 'internal-project', is_internal: true },
];
const tasks = [
    { id: 'client-task', is_internal: false },
    { id: 'internal-task', is_internal: true },
];

describe('billableNotCountedReason', () => {
    it('blocks time without a project (internal under U-D2)', () => {
        expect(
            billableNotCountedReason({ project_id: null, task_id: null }, projects, tasks)
        ).toMatch(/without a project/);
    });

    it('blocks an internal project', () => {
        expect(
            billableNotCountedReason(
                { project_id: 'internal-project', task_id: null },
                projects,
                tasks
            )
        ).toMatch(/project is internal/);
    });

    it('blocks an internal task on a client project', () => {
        expect(
            billableNotCountedReason(
                { project_id: 'client-project', task_id: 'internal-task' },
                projects,
                tasks
            )
        ).toMatch(/task is internal/);
    });

    it('allows a client project and task', () => {
        expect(
            billableNotCountedReason(
                { project_id: 'client-project', task_id: 'client-task' },
                projects,
                tasks
            )
        ).toBeNull();
    });

    it('does not block a project the user cannot see', () => {
        expect(
            billableNotCountedReason({ project_id: 'unknown', task_id: null }, projects, tasks)
        ).toBeNull();
    });
});
