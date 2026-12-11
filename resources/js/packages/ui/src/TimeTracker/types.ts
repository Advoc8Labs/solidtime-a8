/**
 * How the time tracker presents its controls. `project` shows the full
 * project/task/tag/billable controls; `simple` hides them for plain
 * description-only tracking. Persisted client-side as a UI preference.
 */
export type TimeTrackerMode = 'project' | 'simple';

/**
 * A project to show in the optional "Planned for you this week" group of the
 * project dropdown, with a short hint such as "4h left". The app passes these in.
 */
export type PlannedProjectHint = {
    projectId: string;
    hint: string;
};
