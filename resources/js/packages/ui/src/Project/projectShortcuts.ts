import type { InjectionKey, Ref } from 'vue';

/**
 * A group of projects shown at the top of the project picker, such as "Scheduled on this week",
 * "Pinned" or "Recently tracked". The app builds the groups, the picker only renders them.
 */
export type ProjectShortcutGroup = {
    /** Stable ID of the group, without ":" */
    id: string;
    name: string;
    /** Projects in display order; projects that are archived or not in the picker are left out */
    items: ProjectShortcutItem[];
};

export type ProjectShortcutItem = {
    projectId: string;
    /** Short text at the end of the row, such as "4h left" */
    hint?: string;
};

/**
 * Provided once by the app (see useProjectShortcuts). Every project picker below it shows the groups
 * and a pin button on each project. Without a provider the picker shows no shortcuts and no pin buttons.
 */
export type ProjectShortcutsContext = {
    groups: Ref<ProjectShortcutGroup[]>;
    pinnedProjectIds: Ref<string[]>;
    togglePin: (projectId: string) => void;
};

export const projectShortcutsKey: InjectionKey<ProjectShortcutsContext> =
    Symbol('projectShortcuts');
