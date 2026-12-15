// A8: the departments already used in the organization, offered as suggestions so everyone spells
// them the same (the Departments report groups by the exact text).
export function departmentSuggestions(members: { department: string | null }[]): string[] {
    const seen = new Map<string, string>();
    for (const member of members) {
        const department = member.department?.trim();
        if (department && !seen.has(department.toLowerCase())) {
            seen.set(department.toLowerCase(), department);
        }
    }
    return [...seen.values()].sort((a, b) => a.localeCompare(b));
}
