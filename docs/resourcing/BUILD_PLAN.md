# Resourcing: build plan

Plan people's hours on projects, week by week, and track actual time against that plan.

- Wireframes (9 screens, numbered notes explain each interaction): https://claude.ai/artifact/RVSFPmZ4uPoMwZ8NsTCHtL
- This file is the single source of truth for whoever builds it, human or agent. Update the **Status** column in §9 as tasks land.

---

## 1. Product decisions (settled, don't re-open)

| # | Decision |
|---|----------|
| D1 | A plan is **time per person per project**. No tasks or tags in the plan. Each plan line has an optional free-text note. |
| D2 | **Weekly is the smallest unit.** A month view exists, but editing a month spreads its hours evenly over the weeks inside it. |
| D3 | A plan line is either a **person** or a **role only** ("Designer", not yet assigned). A role line can later be assigned to a person. |
| D4 | Every line has a **Total**. Typing a total spreads it evenly across the line's weeks. Editing a week updates the total. No mode switch. |
| D5 | **Actual hours** for a line = all hours that member logs to that project, whatever the task or tag. |
| D6 | Plan stages: **Estimate → Approved → Changes**. Approving saves a baseline (version 0). Edits after approval are grouped into numbered **changes**, each with a reason and a client sign-off state. |
| D7 | **Tentative** bookings: every line on a project in *Estimate* is tentative. A line can also be marked tentative individually on an approved project. Tentative hours are shown separately on the Team view. |
| D8 | **Capacity is set per person** (hours per week + working days). Leave and org public holidays reduce it. |
| D9 | Member **type**: FTE, Freelance, Crew. Freelancers and crew have an availability window and a **cost rate**. |
| D10 | **Money** (bill rate, cost, margin) is visible to people with `resourcing:view-costs` (owner, admin, manager) only. Off by default in the UI even for them ("Show $" toggle). |
| D11 | Internal projects and projects without a plan still count toward a person's load, from their **actual** hours. |
| D12 | **No alerts or notifications** in this version. Problems show inline and in the "Needs attention" list. |
| D13 | Weeks are **ISO weeks, starting Monday**, stored as the Monday's date. Display can respect the user's `week_start` later; storage does not change. |

## 2. Ground rules for building

This is a fork of `solidtime-io/solidtime`. Keep upstream merges cheap:

- **Put new code in new files.** New models, controllers, services, requests, resources, Vue components and pages. Edits to existing files should be small, additive, and listed in §8.
- **Copy the Goals feature's patterns.** It is the newest feature and shows the house style end to end:
  - `app/Models/Goal.php`, `database/migrations/2026_09_02_000001_create_goals_table.php`
  - `app/Http/Controllers/Api/V1/GoalController.php` (permission checks, org ownership checks, `@operationId` docblocks)
  - `app/Http/Requests/V1/Goal/*`, `app/Http/Resources/V1/Goal/*`
  - `app/Service/GoalProgressService.php`, `app/Service/Dto/*`
  - `tests/Unit/Endpoint/Api/V1/GoalEndpointTest.php`, `database/factories/GoalFactory.php`
  - Frontend: `resources/js/Pages/Goals.vue`, `resources/js/Components/Common/Goal/*`
- PHP: `declare(strict_types=1)`, UUID keys (`HasUuids`), `@property` docblocks on models, enums in `app/Enums`.
- Every write route gets the `check-organization-blocked` middleware, like the existing project routes.
- Durations are **seconds** (int), like `time_entries` and `projects.estimated_time`. Money is **cents** (int), like `billable_rate`.
- Plan tables use `CustomAuditable`, like `ProjectMember`, so changes show in the audit log.
- Checks before a task counts as done:
  - `composer test` (or a narrower `php artisan test --filter=...`)
  - `composer analyse` (PHPStan)
  - `./vendor/bin/pint --test`
  - `npm run type-check`, `npm run lint`, `npm run test:unit`
- **API client:** after adding endpoints, regenerate the client with `npm run zod:generate`. It needs the app running at `localhost:80`. If that isn't possible in your environment, hand-write the matching entries in `resources/js/packages/api/src/openapi.json.client.ts`, following the existing pattern, and flag it in your PR.

## 3. Data model

New migrations go in `database/migrations/2026_12_xx_...`.

### 3.1 `members`: new columns

| column | type | notes |
|---|---|---|
| `employment_type` | string, default `fte` | enum `EmploymentType`: `fte`, `freelance`, `crew` |
| `job_title` | string, nullable | free text ("Video Editor"). Used by role search on the Team view. |
| `department` | string, nullable | free text, used as a filter |
| `weekly_capacity` | int, nullable | seconds. Null means the organization default (40h). |
| `working_days` | jsonb, nullable | array of `Weekday` values. Null means Mon–Fri. |
| `cost_rate` | int, nullable | cents per hour. Shown only with `resourcing:view-costs`. |
| `available_from`, `available_until` | date, nullable | mostly for freelancers and crew. Capacity is 0 outside the window. |

### 3.2 `member_leaves`
`id`, `organization_id`, `member_id` (restrict on delete, like `time_entries`), `starts_on` date, `ends_on` date, `kind` (`LeaveKind`: `holiday`, `sick`, `other`), `note` nullable, timestamps. Index on (`member_id`, `starts_on`).

### 3.3 `organization_holidays`
`id`, `organization_id`, `date`, `name`, timestamps. Unique on (`organization_id`, `date`). Holidays apply to FTE members only; freelancers and crew set their own availability.

### 3.4 `projects`: new columns

| column | type | notes |
|---|---|---|
| `starts_on`, `ends_on` | date, nullable | the plan's window |
| `plan_status` | string, default `none` | enum `PlanStatus`: `none`, `estimate`, `approved` |
| `approved_at` | timestamp, nullable | |

### 3.5 `project_allocations` (plan lines)

| column | type | notes |
|---|---|---|
| `id`, `organization_id`, `project_id` | uuid | cascade on project delete |
| `member_id` | uuid, nullable | null means a role-only line |
| `role_label` | string, nullable | required when `member_id` is null. Check constraint: one of the two is set. |
| `is_tentative` | bool, default false | see D7 |
| `note` | text, nullable | |
| `sort_order` | int | |
| timestamps | | |

Unique on (`project_id`, `member_id`) where `member_id` is not null: one line per person per project.

Adding an allocation for a member who is not a `project_member` also creates the `ProjectMember`. This merges "members" and "plan" into one table in the UI. Removing an allocation does **not** remove the project member.

### 3.6 `allocation_weeks`
`id`, `allocation_id` (cascade), `week_start` date (always a Monday), `seconds` int ≥ 0. Unique on (`allocation_id`, `week_start`). Rows with 0 seconds are deleted rather than stored.

### 3.7 `plan_versions`

| column | type | notes |
|---|---|---|
| `id`, `organization_id`, `project_id` | uuid | |
| `number` | int | 0 is the approved baseline; 1, 2, … are changes |
| `kind` | `PlanVersionKind` | `baseline`, `change` |
| `reason` | text, nullable | required for changes |
| `client_signoff` | `ClientSignoff` | `not_needed`, `pending`, `approved` |
| `snapshot` | jsonb | all allocations with their weeks at save time |
| `total_seconds`, `total_billable`, `total_cost` | int | cached totals, money nullable |
| `created_by_member_id` | uuid | |
| timestamps | | |

Unique on (`project_id`, `number`).

"Unsaved changes since approval" isn't stored. It is the diff between the live allocations and the latest version's snapshot. That gives the "4 changes since approval" banner in the wireframes for free.

## 4. Core services

These go in `app/Service/Resourcing/`. Each is unit-tested without HTTP.

| Service | Responsibility |
|---|---|
| `WeekService` | Monday-of-week helpers, a week range from start/end dates, the weeks in a month, an even split of N seconds over K weeks (whole minutes; the remainder goes to the last week so the total is exact). |
| `CapacityService` | `capacityFor(Member, week): int`. It works from weekly capacity × (working days in that week, minus leave days, minus org holidays for FTE, outside the availability window = 0) ÷ working-day count. It also has a batch version for many members × many weeks, without N+1 queries. |
| `AllocationService` | Upsert cells (batch). Set a total (spread evenly over the line's current weeks, or over the project window if empty). Actions: **shift** (n weeks), **stretch** (new end, same total), **spread** (even out), **split** (copy part of the hours to a new line or role). **Shift everyone** (all lines on the project by n weeks, plus the project dates). Assign a role line to a person. All of it runs in one DB transaction and returns the changed lines. |
| `LoadService` | Per member per week: firm planned seconds, tentative planned seconds, and actual seconds on *unplanned* projects (D11). Used by capacity warnings and the Team view. |
| `PlanVersionService` | Approve (snapshot to version 0, set `plan_status=approved`). Save a change (snapshot to version n+1, with reason and sign-off). Diff live against any version (lines added, removed or changed, per-week deltas, total delta). |
| `PlanTrackingService` | For a project and a compare target (latest version, baseline, or live): plan to date, actual to date, total plan, projected finish, per-person rows, the weekly series, the status sentence and the attention list (§6). Actual hours are grouped by week in the member's user timezone. Use `TimeEntryAggregationService` as the reference for the SQL. |
| `PlanImportService` | Parse a CSV or XLSX export of the "People Time - Hours Calculator" sheet (person or role, then weekly hours columns) into a preview, then commit it. Copy a plan from another project, with a week offset. |

## 5. Permissions

Add to `app/Service/PermissionStore.php`:

| permission | owner | admin | manager | employee |
|---|---|---|---|---|
| `resourcing:view:own` (own lines, own dashboard card) | ✓ | ✓ | ✓ | ✓ |
| `resourcing:view:all` (any project's plan, the Team view) | ✓ | ✓ | ✓ | |
| `resourcing:plan` (edit allocations, shift, import) | ✓ | ✓ | ✓ | |
| `resourcing:approve` (approve, save change) | ✓ | ✓ | ✓ | |
| `resourcing:view-costs` (cost rate, bill and margin figures) | ✓ | ✓ | ✓ | |
| `members:update` already covers capacity, type and leave fields | (existing) | | | |
| `organizations:update` already covers holidays | (existing) | | | |

API resources must **omit** money fields entirely, not null them, when the viewer lacks `resourcing:view-costs`.

Placeholder members (`users.is_placeholder`) can be planned like anyone else. Show them with a "placeholder" chip.

## 6. Tracking rules

Status sentence, worked out in this order:
1. **"Not started"**: today is before `starts_on`, or there is no actual time yet.
2. **"Over budget"**: actual to date is more than the total plan.
3. **"Behind"**: actual to date is less than 85% of plan to date.
4. **"Ahead"**: actual to date is more than 115% of plan to date.
5. Otherwise **"On track"**. Append "· N things need attention" when the attention list isn't empty.

Attention items. Each one has a type, the affected member or line, the weeks involved, and a **suggested fix**: an API action the UI can call in one click.

| type | rule | suggested fix |
|---|---|---|
| `over_capacity` | the member's firm load in a week is over 100% of capacity | move the excess to the next free week (shift part), or open "Find someone" |
| `unplanned_time` | the member logged time on the project but has no allocation | add them to the plan with their actual hours so far |
| `under_burn` | the member's actual is under 50% of plan for 2 or more finished weeks in a row | open the line menu (spread, or reduce the total) |
| `past_end` | hours are planned after `ends_on` | shift or stretch to fit |
| `unassigned_role` | a role line has hours within the next 2 weeks | "Pick a person" (opens Find someone, pre-filtered by role and weeks) |
| `leave_conflict` | hours are planned in a week where the member has 0 capacity | move them to the next week |

The same capacity rule (over 100%) drives the red cell warnings in the Plan grid, so the grid and the attention list always agree.

## 7. API

All routes go under `/api/v1/organizations/{organization}`, in a new route group added to `routes/api.php` next to `goals.`, with a new `ResourcingController` family in `app/Http/Controllers/Api/V1/Resourcing/`.

| Method & path | Purpose | Permission |
|---|---|---|
| `GET /members/{member}/leaves`, `POST`, `PUT /member-leaves/{leave}`, `DELETE` | leave | `members:update`, or own member for view |
| `GET/POST/DELETE /holidays` | org holidays | `organizations:update` (view: any member) |
| `GET /projects/{project}/plan` | lines with weeks, project window, status, latest version summary, unsaved diff count, capacity per member per visible week, actual hours per line per week | `resourcing:view:all` (employees: `:own`, only their line) |
| `PUT /projects/{project}/plan` | project window and status (`estimate` / `none`) | `resourcing:plan` |
| `POST /projects/{project}/allocations` | add a person or role line (optionally with total, from, to, spread) | `resourcing:plan` |
| `PUT /allocations/{allocation}` | note, tentative, assign member, set total | `resourcing:plan` |
| `DELETE /allocations/{allocation}` | remove a line | `resourcing:plan` |
| `PUT /projects/{project}/plan/cells` | **batch** upsert `[{allocation_id, week_start, seconds}]`. Used for typing, multi-select fill and undo. Returns the changed lines and new totals. | `resourcing:plan` |
| `POST /allocations/{allocation}/shift`, `/stretch`, `/spread`, `/split` | row menu actions | `resourcing:plan` |
| `POST /projects/{project}/plan/shift` | shift everyone by n weeks (plus the project dates) | `resourcing:plan` |
| `POST /projects/{project}/plan/approve` | baseline | `resourcing:approve` |
| `POST /projects/{project}/plan/versions` | save as change `{reason, client_signoff}` | `resourcing:approve` |
| `GET /projects/{project}/plan/versions`, `GET .../versions/{version}` | history and one snapshot with its diff against the previous version | `resourcing:view:all` |
| `POST /projects/{project}/plan/revert` | discard unsaved changes, back to the latest version | `resourcing:plan` |
| `GET /projects/{project}/plan/tracking?compare=latest\|baseline\|live` | §6 output plus KPIs and series | `resourcing:view:all` |
| `POST /projects/{project}/plan/import` (preview with `?dry_run=1`), `POST .../copy-from/{source}` | start options from the empty state | `resourcing:plan` |
| `GET /resourcing/team?from&to&mine&role&department&type&min_free_seconds` | people × weeks: capacity, firm, tentative, leave, and the projects behind each cell. Sorted most free first. | `resourcing:view:all` |
| `GET /resourcing/me?week=` | my lines this week: planned, logged so far, hours left, per project; plus the next 4 weeks | `resourcing:view:own` |

Member endpoints: add the §3.1 fields to `MemberUpdateRequest` and `MemberResource`. Hide `cost_rate` without `resourcing:view-costs`.

Every controller method needs an `@operationId` docblock (scribe/openapi naming, e.g. `getProjectPlan`, `upsertPlanCells`) so `zod:generate` produces readable client names.

## 8. Frontend

Components go in `resources/js/Components/Common/Resourcing/`. API calls go through the generated client in `resources/js/packages/api`. Use vue-query patterns as in `Goals.vue`.

| Screen (wireframe) | Where | Notes |
|---|---|---|
| **Plan tab** (Main) | `ProjectShow.vue` gets a tab bar: **Plan · Tracking · Tasks**. The existing Project Members card moves inside the Plan tab (the plan *is* the member list). | `PlanGrid.vue` reuses the keyboard and cell model of `Components/Timesheet/TimesheetGrid.vue` and `TimesheetCell.vue`: arrow keys, type to edit, Enter commits. Shift-click or drag selects a range; typing then fills it. Edits are optimistic and batched to `PUT plan/cells` with about 400ms debounce. **Undo** keeps a local stack of cell batches and shows a toast. Weeks/Months toggle; ‹ › pages through weeks. Red cells for over capacity open a popover with the fixes from §6. Grey hatched cells mark leave. |
| Row menu | `PlanRowMenu.vue` | Shift, Stretch, Spread evenly, Split, Mark tentative, Note, Assign person (role lines), Remove |
| **Add to plan** (AddPerson) | `PlanAddModal.vue` | Person or Role-only toggle. Candidate list shows each person's free weeks (from `/resourcing/team`). Total, From, To and Spread fields, with a live "fits" or "over in W3" preview. |
| **Empty state** (EmptyPlan) | `PlanEmptyState.vue` | Import the estimate sheet · Copy from a past project · Add people |
| **Dates moved** (ShiftDates) | `PlanShiftDialog.vue` | Opens when the project window changes and lines exist: Shift everyone, Keep hours where they are, or Fit (stretch) |
| **Save as change** (SaveChange) | `PlanChangeDialog.vue` + `PlanHistoryPanel.vue` | A banner on the Plan tab when the diff count is above 0 offers "Save as change" and "Discard". Before approval it offers "Approve plan" instead. |
| **Tracking tab** (Tracking) | `PlanTracking.vue` | Read top to bottom: status sentence → 4 KPI cards (Plan to date, Actual to date, Projected finish, Remaining) → Needs attention (inline fix buttons) → weekly bar chart → by-person table. Compare select: Latest version / Baseline / Live. For charts, follow the patterns in `Components/Dashboard`. |
| **Team** (Team) | new page `Pages/Resourcing.vue`, sidebar link "Resourcing" next to Goals in `Layouts/AppLayout.vue`, web route in `routes/web.php` | "Find someone" bar (role, hours/week, from, to) highlights matching rows. Filters: My projects (default), type, department. A people × weeks % table where a cell shows firm %, plus "+x% tent." and leave. Clicking a cell opens a popover listing that week's projects, with "Book onto project…". |
| **Dashboard card** (Dashboard) | `Components/Dashboard/MyPlanCard.vue`, added to `Pages/Dashboard.vue` | This week's planned, logged and left per project, plus a "Coming up" mini-bar for the next 4 weeks |
| **Timer picker** (Dashboard) | small change to the project dropdown used by `TimeTracker.vue` | "Planned for you this week" group first, with hours left; the other projects below as today |
| **Edit member** (MemberModal) | extend the existing member edit modal used by `Pages/Members.vue` | Type segmented control, job title, department, capacity, working days, cost rate (costs permission only), available from/until, leave list with "+ Add leave" |
| Holidays | organization settings page (`Pages/Teams/…`) | Simple list: date and name |

Money in the UI: a "Show $" checkbox on the Plan and Tracking tabs, rendered only with `resourcing:view-costs`, off by default, remembered in local storage.

**Existing files touched** (keep this list complete):
- `app/Models/Member.php`, `app/Models/Project.php`
- `app/Service/PermissionStore.php`
- `app/Http/Requests/V1/Member/MemberUpdateRequest.php`, `app/Http/Resources/V1/Member/MemberResource.php`, `app/Http/Resources/V1/Member/MemberCollection.php`, `app/Http/Controllers/Api/V1/MemberController.php`
- `app/Service/MemberService.php`, `app/Service/DeletionService.php` (leaves, holidays, plan lines and plan versions on member removal, merge and organization deletion)
- `lang/en/validation.php` (`holiday_date_already_exists`)
- `routes/api.php`, `routes/web.php`
- `resources/js/Pages/ProjectShow.vue`, `resources/js/Pages/Dashboard.vue`, `resources/js/Layouts/AppLayout.vue`
- `resources/js/utils/notification.ts`, `resources/js/Components/NotificationContainer.vue`, `resources/js/Components/Common/Notification/Notification.vue` (optional action button on a notification, used for Undo)
- e2e: `e2e/tasks.spec.ts`, `e2e/projects.spec.ts`, `e2e/utils/reporting.ts` (open the Tasks tab, since the project page now opens on Plan)
- the member edit modal (`resources/js/Components/Common/Member/MemberEditModal.vue`), the timer project dropdown (`resources/js/Components/TimeTracker.vue`, `packages/ui/src/TimeTracker/TimeTrackerControls.vue`, `TimeTrackerProjectControls.vue`, `TimeTrackerProjectTaskDropdown.vue`, `types.ts`: optional `plannedProjects` prop), organization settings (`resources/js/Pages/Teams/Show.vue`, new partial `Pages/Teams/Partials/OrganizationHolidays.vue`)
- `resources/js/packages/api/src/index.ts` (type aliases for the new endpoints)
- `resources/js/packages/api/src/openapi.json.client.ts` (generated)

## 9. Work breakdown

Tasks are sized for one agent or PR each. "Needs" lists the tasks that must be merged first. Tasks with the same needs can run in parallel.

| ID | Task | Needs | Done when | Status |
|---|---|---|---|---|
| **R0** | Migrations §3.1–3.7, enums (`EmploymentType`, `LeaveKind`, `PlanStatus`, `PlanVersionKind`, `ClientSignoff`), models with relations and casts, factories, permissions §5 | – | migrations run up and down; factories make valid rows; PermissionStore test updated | review |
| **R1** | `WeekService` + `CapacityService` + unit tests (leave across a week boundary, holiday for FTE but not freelancer, availability window, custom working days, even split keeps the exact total) | R0 | tests green | review |
| **R2** | Member capacity API: member fields, leaves, holidays endpoints + endpoint tests (incl. cost_rate hidden for employee) | R0 | tests green | review |
| **R3** | Edit member modal + holidays settings UI | R2 | can set type, capacity and leave in the UI; type-check and lint pass | review |
| **R4** | `AllocationService` + `LoadService` + allocation, cells and actions endpoints + `GET plan` + tests (batch upsert is idempotent, shift keeps the total, split adds up, auto-creates ProjectMember, one line per member) | R1 | tests green | review |
| **R5** | Plan tab UI: tab bar, `PlanGrid` (view, edit, multi-select fill, undo), add modal, row menu, capacity warnings, empty state (Add people only) | R4 | full flow in the browser; Playwright e2e covers adding a person, typing a total, editing a week and undo | review |
| **R6** | `PlanVersionService` + approve, change, versions, revert endpoints + tests (diff counts, snapshot is immutable, version numbering) | R4 | tests green | review |
| **R7** | Versions UI: status chip, banner, change dialog, history panel, shift-dates dialog | R5, R6 | approve → edit → save change works end to end | review |
| **R8** | `PlanTrackingService` + tracking endpoint + tests for each §6 status and attention rule (timezone week grouping included) | R4 | tests green | review |
| **R9** | Tracking tab UI with inline fixes calling the R4 actions | R5, R8 | fixes update both tabs | review |
| **R10** | Team endpoint + `Pages/Resourcing.vue` + sidebar link + "Book onto project" | R4 | role, hours and date search sorts most free first | review |
| **R11** | `/resourcing/me` + dashboard card + timer picker ordering | R4 | employee sees only their own lines; picker shows planned projects first | review |
| **R12** | Import (CSV/XLSX preview → commit) + copy from project + full empty state | R4 | the team's existing sheet imports without manual cleanup; see §11 Q1 | review |
| **R13** | Hardening: N+1 checks on plan, team and tracking (use the query log in tests), PHPStan clean, Filament read-only resources for allocations and versions (optional), docs | all | `composer analyse` clean; plan of 30 lines × 26 weeks loads in under 300ms locally | review |

Parallel tracks once R0 is in:
- **Track A:** R1 → R4 → (R5, R6, R8, R10, R11, R12 in parallel) → R7, R9 → R13
- **Track B:** R2 → R3, alongside Track A

Suggested first milestone, usable internally: **R0–R5 + R2/R3**. That's planning with capacity, and no versions or tracking yet. Second milestone: R6–R9. Third: R10–R12.

## 10. Agent brief (paste into each task)

> You are building task **R?** of `docs/resourcing/BUILD_PLAN.md` in this repo (a solidtime fork: Laravel 13, Vue 3 + Inertia, Postgres).
>
> - Read §1–§8 first. Copy the Goals feature's file layout and style.
> - Stay in scope of your task row. Put new code in new files, and keep edits to existing files to the §8 list.
> - Write tests alongside, then run the §2 checks and include their output in your summary.
> - Don't change product decisions in §1. If something is ambiguous, pick the simplest option that matches the wireframes, write it under §11 "Decisions made while building", and carry on.
> - Commit on your task branch, and mark the task's Status in §9 as `review`.

## 11. Open questions and decisions made while building

- Q1: Which tabs and columns of the "People Time - Hours Calculator" sheet are the import format? Get a sample export before R12. **Answered (2026-12-11):** the tab has week blocks (Weekly %, Weekly HRS, Weekly $$$, spacer) with dates in a row above, sections with ROLE and TEAM MEMBER, subtotal rows and onsite rows in days. `PlanImportService::parseHoursCalculator()` reads that layout as it is (detected by the "Weekly HRS" cells; days × FTE weekly hours ÷ 5, default 8 h; "Casey (EP)" matches "Casey"; "Freelance"/empty team member becomes a role line), XLSX uploads use the hours calculator tab of a whole workbook, and the upload limit is 5 MB. Before that, R12 shipped a flexible reader (see the R12 entries below); check it against a real export of the sheet and adjust `PlanImportService` if the sheet has, e.g., several header rows, a tab per project, or hours as days.
- Q2: Should bill amounts in Tracking use the project-member rate chain from `BillableRateService`? (Assumed yes.)
- Q3: Holidays per office or region? (Assumed one list per organization for now.)
- R0: `allocation_weeks` is **not audited** (cells change constantly; plan versions keep the history). Allocations, leaves, holidays and versions are audited via `CustomAuditable`, with morph-map aliases `project-allocation`, `member-leave`, `organization-holiday`, `plan-version` added in `AppServiceProvider`.
- R0: DB-level guards: check constraint "member or role" on `project_allocations`, partial unique index (one line per member per project), check constraint "`week_start` is a Monday" on `allocation_weeks`.
- R0: `Member::effectiveWeeklyCapacity()` (default 40h) and `Member::effectiveWorkingDays()` (default Mon–Fri) are the only places defaults live; services must use them.
- R0: frontend permission helpers added to `resources/js/utils/permissions.ts` (`canPlanResourcing()` etc.).
- Environment: the Claude cloud container cannot download PHP packages (GitHub zip downloads are blocked by its proxy), so PHP tests can't run there. GitHub Actions is enabled on the fork (2026-12-11): phpunit, phpstan, pint, type-check, lint and unit tests run on every push. Upstream-only workflows (extensions, private/on-premise builds, vouch, npm publishing) need solidtime's secrets and can be disabled in the Actions tab.
- R2: leave and holiday routes are in their own group `resourcing-people.` (route names `api.v1.resourcing-people.leaves.*` and `.holidays.*`). Store and update routes get `check-organization-blocked`; delete routes don't, like the existing project, tag and client routes, so a blocked organization can still clean up.
- R2: `GET /members/{member}/leaves` and `GET /holidays` are not paginated: they return every leave of the member (latest start first) and every holiday of the organization (by date). Both lists stay small.
- R2: a member can view, add, edit and delete their **own** leaves without any permission; `members:update` is needed for anyone else's. The member must belong to the organization in the URL (403 otherwise), also for the user's own membership in another organization.
- R2: setting `cost_rate` (to any value, null included) without `resourcing:view-costs` is rejected with 403 before anything is saved. That is stricter than `billable_rate`, which is silently ignored when the organization can't use billable rates; a missing permission is the `ChartController` 403 pattern. `MemberResource`/`MemberCollection` take a `showCostRate` flag, like `ProjectResource`'s `showBillableRate`, and leave the key out entirely without the permission.
- R2: `working_days` must have 1–7 distinct Weekday values (an empty array is rejected, send null for the default); it is stored sorted Monday→Sunday. `weekly_capacity` is 0..604800 seconds. When only one of `available_from`/`available_until` (or `starts_on`/`ends_on` on a leave update) is sent, it is checked against the stored other date. Empty strings for `job_title`/`department` are stored as null.
- R2: a holiday on a date the organization already has gives 422 (`date` error, `validation.holiday_date_already_exists`); a concurrent insert that hits the unique index is turned into the same 422. There is no update endpoint for holidays: delete and add again.
- R2: removing a member deletes their leaves; merging a placeholder moves its leaves to the target member; deleting an organization deletes its leaves and holidays. Without this the restrict foreign keys from R0 made those actions fail. **R4 must do the same for `project_allocations.member_id`** (restrict on delete).
- R2: the API client entries were hand-written (no running app for `zod:generate`). `Weekday` moved up in `openapi.json.client.ts` because `MemberUpdateRequest` uses it now. New types in `packages/api/src/index.ts`: `MemberLeave`, `MemberLeaveKind`, `MemberEmploymentType`, `Holiday`, `Create/UpdateMemberLeaveBody`, `CreateHolidayBody`.
- R3: the resourcing fields sit in a "Resourcing" section of the existing Update Member modal and are saved with its one "Update Member" button. Leave is a separate "Leave" section that saves each add and remove right away (its own endpoints), with no edit-in-place; to change a leave, remove it and add it again. Holidays are a "Public Holidays" card on the organization settings page, shown with `organizations:update` (`canUpdateOrganization()`).
- R3: capacity is typed in hours per week (empty = the 40h default, sent as null) and stored as whole minutes in seconds; the cost rate is typed as an amount per hour and sent in cents, only when `canViewResourcingCosts()`. Working days are toggles; the last day can't be turned off, and Mon–Fri is sent as null (the default). The form helpers are in `Components/Common/Resourcing/memberResourcingForm.ts` with vitest coverage.
- R3: `DatePicker` edits timestamps, so a date-only picker `Components/Common/Resourcing/ResourcingDateInput.vue` (same Popover + Calendar, `YYYY-MM-DD` model) is used for availability, leave and holiday dates. Data access is in `resources/js/utils/useResourcingPeople.ts` (vue-query queries `['member-leaves', org, member]` and `['holidays', org]`, plus mutations).
- R1: a week belongs to the month its **monday** is in (`WeekService::weeksInMonth`), so every week belongs to exactly one month in the month view.
- R1: capacity of a week = `intdiv(weekly_capacity × available working days, working days per week)`. A day outside the availability window is neither leave nor holiday; a leave day that is also a holiday counts as leave. `CapacityService::capacitiesFor()` returns a `WeekCapacityDto` (seconds, working/available/leave/holiday days) per member per week, so the grid can hatch leave weeks; it needs 2 queries (leaves, holidays), 1 if no member is FTE.
- R4: controllers are `PlanController` (`GET/PUT plan`, `PUT plan/cells`, `POST plan/shift`) and `AllocationController` (lines and row actions) on a shared abstract `ResourcingController` (org-ownership checks, `canSeeCosts()`, line loading). Routes are in the `resourcing.` group (`api.v1.resourcing.plan.*`, `api.v1.resourcing.allocations.*`); every write route, deletes included, has `check-organization-blocked`.
- R4: `GET plan` returns every line with **all** its weeks, but capacity, load and actuals only for the visible weeks: `from`/`to` query params (any day of a week), default the project window, else 12 weeks from the current week; at most 104 weeks. Capacity/load are in `members[]` (one per planned person, `weeks` keyed by monday), actuals in `actuals[]` (one per person line). `unsaved_change_count` is always `null` until R6 fills it; `latest_version` is a summary of the highest-numbered `plan_versions` row.
- R4: employees (`resourcing:view:own` only) get `GET plan` only for projects visible to them (public, or they are a project member) and see only their own line, capacity and actuals; 403 otherwise. All writes need `resourcing:plan`.
- R4: money fields (`bill_rate`, `cost_rate`, `total_billable`, `total_cost` per line; `planned_billable`, `planned_cost` in totals; `total_billable`/`total_cost` of the latest version) are left out without `resourcing:view-costs`. The bill rate uses the time-entry chain project member → project → member → organization, and is null for non-billable projects and role lines (Q2 assumed yes).
- R4: tentative: `is_tentative` is the stored flag, `counts_as_tentative` adds D7 (the plan is an estimate). `LoadService` counts a line's hours as tentative when either is true. Unplanned actual load (D11) is tracked time of the member on projects where they have no plan line, or without a project; break entries never count. Actual time is grouped by ISO week in the timezone of the **member's** user (one query with a `VALUES` list of member timezones); a running entry counts until now.
- R4: adding a person line auto-creates the `ProjectMember` (billable rate null) except for **placeholder** members, which `ProjectMemberController` refuses too; placeholders can still be planned. Removing a line never touches the project member. A second line for the same person gives 422 on `member_id` (checked first, and a unique-index race is turned into the same 422). Many role-only lines are allowed.
- R4: `PUT plan` can set the window and switch the status between `none` and `estimate`; on an approved plan a `plan_status` change is a 422 (R6 owns approval). `ends_on` before `starts_on` (after merging with the stored value) is a 422.
- R4: cells: `week_start` must be a monday (422), `seconds` 0..604800, at most 2000 cells; duplicates in one batch: the last wins; cells of lines of another project give 422 and nothing is written. Upsert + delete need a fixed number of queries. Setting a total spreads over the line's weeks that have time, or the project window if it has none (422 without a window).
- R4: actions: **shift** n weeks (±520, not 0); **stretch** `{ends_on, starts_on?}` spreads the total from `starts_on` (default first planned week, else project start) to `ends_on`; **spread** evens the total out from the first to the last planned week (gaps filled); **split** `{percent 1–99, member_id | role_label}` moves `floor(seconds × percent / 100)` rounded down to whole minutes per week, into the person's existing line if they have one (else a new line, auto `ProjectMember`) or a new role line; the new line inherits `is_tentative`. Split to the same person is a 422. **Shift everyone** moves all lines and `starts_on`/`ends_on`. Shifts and stretches rewrite a line's rows (delete + insert) to avoid unique-index clashes, so `allocation_weeks.id` values change.
- R4: member removal deletes the member's plan lines; a placeholder merge moves them to the target member, and if the target already has a line on that project the weeks are summed into it (the note is kept if the target has none) and the placeholder's line is deleted; organization deletion deletes plan lines and plan versions before members.
- R4: API client entries were hand-written (aliases `getProjectPlan`, `updateProjectPlan`, `upsertPlanCells`, `shiftProjectPlan`, `createAllocation`, `updateAllocation`, `deleteAllocation`, `shiftAllocation`, `stretchAllocation`, `spreadAllocation`, `splitAllocation`), with type aliases in `packages/api/src/index.ts` (`ProjectPlan`, `PlanLine`, `PlanMember`, `PlanMemberWeek`, `PlanCell`, request bodies, …).
- R6: `PlanVersionService` (approve, saveChange, revert, snapshotOf/snapshotOfLines, diff, unsavedChanges) and `PlanVersionController` (`approveProjectPlan`, `createPlanVersion`, `getPlanVersions`, `getPlanVersion`, `updatePlanVersion`, `revertProjectPlan`). Routes in the `resourcing.` group: `api.v1.resourcing.plan.approve`, `.plan.revert`, `.plan-versions.index|store|show|update`; every write route has `check-organization-blocked`. `ensureProjectMember` in `AllocationService` is now public (revert reuses it).
- R6: snapshots are stored as `[{id, member_id, role_label, is_tentative, note, sort_order, weeks: {Y-m-d: seconds}}]`, weeks sorted, 0-second weeks left out, lines in plan order. `PlanVersion` refuses (LogicException) any update of `organization_id`, `project_id`, `number`, `kind`, `reason`, `snapshot` and the totals; only `client_signoff` can change (`PUT /plan-versions/{version}`, other body fields are ignored).
- R6: diff matches lines **by id**. A line counts as changed when its member, role, tentative flag, note or any week differs; **`sort_order` does not count** (no API changes it yet; revert still restores it). `change_count` = changed + added + removed lines. Per-line `weeks` are the deltas (newer minus older), weeks without change left out. `GET plan` fills `unsaved_change_count` from the lines it already loaded (0 extra queries for planners; employees, who only get their own line, cost 2 extra queries so the count is still about the whole plan). It is null until the plan has a version.
- R6: approve works from `none` or `estimate` (an empty plan can be approved), 422 on `plan_status` if the plan is approved or already has a version; it sets `approved_at`. Baseline sign-off is `not_needed`. Saving a change: 422 on `plan_status` before approval, 422 on `plan` without unsaved changes; `client_signoff` defaults to `not_needed`. Approve, save and revert lock the project row, so concurrent saves get consecutive numbers.
- R6: version totals use the R4 rate chain (`AllocationService::billRates`, member `cost_rate`), rounded per line like `PlanLineResource`. `total_billable`/`total_cost` are **null** when no line has a rate (e.g. a non-billable project), unlike the plan totals which show 0. Money fields are left out without `resourcing:view-costs`.
- R6: revert (`POST plan/revert`, `resourcing:plan`, 422 on `plan` without a version) restores lines and weeks of the latest version in one transaction: lines added since are deleted, removed lines come back **with their old ids**, kept lines keep their ids (so the diff is 0 afterwards). Week rows are rewritten (new `allocation_weeks.id`). People swapped between lines are handled (the line that holds a person gives them up first). A line whose member was removed from the organization comes back as a role line "Former member". A person who gets a line back becomes a project member again (not placeholders). The project window and status are not touched (snapshots don't hold them). Response: all lines (`data`) plus the version in `version`.
- R6: `GET plan/versions` returns summaries newest first without snapshots: `{id, number, kind, reason, client_signoff, total_seconds, [total_billable, total_cost], created_by_member_id, created_by_name, created_at}` (`latest_version` in `GET plan` is the same shape). `GET plan/versions/{version}` adds `previous_version {id, number} | null`, `compared_to`, `lines` (snapshot with `member_name` and `total_seconds`, weeks as a `{Y-m-d: seconds}` map) and `diff {change_count, added_count, removed_count, changed_count, total_seconds_before/after/delta, lines: [{id, change, member_id, member_name, role_label, changed_fields, seconds_before/after/delta, weeks: {Y-m-d: delta}, before, after}]}`. Extra query param `compare=live` diffs the version against the live plan instead (for the "Save as change" dialog). A version of another project in the same organization gives 404, of another organization 403.
- R6: API client entries hand-written: aliases `approveProjectPlan`, `revertProjectPlan`, `getPlanVersions`, `createPlanVersion`, `getPlanVersion`, `updatePlanVersion`; types in `packages/api/src/index.ts`: `PlanVersion`, `PlanVersionKind`, `ClientSignoff`, `PlanVersionDetail`, `PlanVersionLine`, `PlanDiff`, `PlanDiffLine`, `PlanDiffLineChange`, `CreatePlanVersionBody`, `UpdatePlanVersionBody`, `RevertProjectPlanResponse` (`PlanVersionSummary` still works).
- R8: `GET /projects/{project}/plan/tracking?compare=latest|baseline|live` (`PlanTrackingController`, route `api.v1.resourcing.plan.tracking`, alias `getProjectPlanTracking`) needs `resourcing:view:all`; employees get 403. Default compare is `latest`. A missing version (no approval yet) falls back to the live plan; the response has `compare` (asked) and `compared_to` (used), plus `version` (summary of the compared version, null for live) and `has_baseline`. Versions are read straight from `plan_versions.snapshot`; snapshot weeks may be a map `{Y-m-d: seconds}` or a list of `{week_start, seconds}`, and the line id may be `id` or `allocation_id`.
- R8: KPIs, the weekly series and the per-person rows use the **compared** plan; the **attention list always uses the live plan**, because its fixes change live lines. "To date" = every week up to and including the current week (the week of today in the viewer's timezone), the current week counts in full (no pro-rating). `remaining_seconds` = total plan − actual to date (negative when over budget). `projected_finish_seconds` = actual to date + planned seconds of the weeks after the current week (no burn-rate extrapolation). Actual time is all time on the project (any member, D5), via `LoadService::actualSecondsOnProject` (the same query `GET plan` uses, so no copy): ISO week in the member's timezone, no breaks, running entries until now.
- R8: status per §6 in order; "not started" says "starts 4 Jan 2027" before the window, else "no time logged yet". The sentence appends "· N thing(s) need(s) attention" for every status. People rows use the same rules with the person's own numbers (`not_started` without actual time); people who logged time without a line in the compared plan get status `unplanned`; role lines are rows named after the role. `variance` = actual to date − planned to date. `allocation_id` of a row is the live line (snapshot id if it still exists, else the member's live line), so the UI can act on it.
- R8: weekly series covers the project window, the compared plan's weeks and the weeks with actual time, at most 260 weeks (the last ones). `baseline_seconds` is in every week only when a baseline exists.
- R8: attention rules (from the current week on unless noted): `over_capacity` = firm load (LoadService) > capacity (CapacityService) in a week where this firm line has hours, exactly the grid rule; weeks with 0 capacity are reported as `leave_conflict` instead, and lines that count as tentative are skipped (their hours are not firm load). Fix `upsert_cells` moves the excess (at most the line's hours) to the next week whose spare capacity fits it, within the project window and up to 12 weeks after the plan (max 104); if no week fits, `find_someone` `{role_label: member job title, from, to}`. `under_burn` = 2+ consecutive finished weeks (before the current week) with plan > 0 and actual < 50%, fix `open_row_menu {allocation_id}`. `past_end` = hours in weeks whose monday is after `ends_on`, fix `stretch {ends_on, starts_on?}` (`starts_on` = project start only when the whole line is after the end). `unassigned_role` = a role line with hours in a week from the current week to today + 14 days, fix `find_someone {role_label, from: first such week, to: sunday of the line's last week}`. `leave_conflict` = hours in a week with 0 capacity (leave, holidays, availability), fix `upsert_cells` moving them to the next week with capacity (else `open_row_menu`). `unplanned_time` = time on the project without a live line, fix `create_allocation {member_id, total_seconds: actual so far, starts_on, ends_on}` spread over the weeks with time. One item per line (or member) per type, listing all its weeks; `upsert_cells` params are the **absolute** new seconds of every touched cell, computed together for that item, so the UI must refetch tracking after applying any fix. `fix.params` is the request body of the action; path ids come from the item's `allocation_id`.
- R8: money (with `resourcing:view-costs` only, keys left out otherwise): `money {planned_billable, actual_billable, planned_cost, actual_cost, margin, planned_margin}` and the same four amounts per person row. `margin` = actual billable − actual cost, `planned_margin` the same for the planned total. Bill rates use R4's chain, extracted to `AllocationService::billRatesOfMembers()` (`billRates()` now delegates to it); amounts are seconds × rate, not the rates stored on time entries.
- R8: the endpoint needs a fixed number of queries, independent of lines and people (tested with the query log). API client entries and types (`ProjectPlanTracking`, `PlanTrackingAttentionItem`, `PlanTrackingFix`, …) were hand-written.
- R10: `GET /resourcing/team` (`getResourcingTeam`, route `api.v1.resourcing.team.index`, `TeamController` + `TeamService`) needs `resourcing:view:all`. Weeks: `from`/`to` (any day, normalised to mondays), default the current week and the 9 weeks after it (only `to` given: the 10 weeks up to it), at most 52 weeks. Response: `data` (people), `weeks` (the mondays), `unassigned_roles`. No money fields at all, so nothing depends on `resourcing:view-costs`.
- R10: **filters exclude, search criteria highlight.** Filters: `mine=true` (people with a plan line on a project where the viewer has a plan line or is a project member, plus the viewer), `department` (case-insensitive, exact), `type`, `include_placeholders` (default false; placeholder = `users.is_placeholder`). Search: `role` (case-insensitive part of `job_title`, or of the `role_label` of any plan line of the person; `%`/`_` are literal) and `min_free_seconds`; they only set `matches` per person (true without a search). The search's date range **is** the requested `from`/`to`: hours are checked in every week of it, so paging the Team view re-checks the search against the new weeks.
- R10: free time of a week = capacity − firm load, at least 0 (tentative and unplanned tracked load don't reduce it; an overbooked week doesn't take free time away from other weeks). `free_total_seconds` sums it over the weeks; people are sorted by it descending, then by name. Each week has `capacity_seconds`, `firm_seconds`, `tentative_seconds`, `unplanned_actual_seconds`, `leave_days`, `holiday_days` and `projects` (planned lines that week, most hours first, `is_tentative` per D7).
- R10: `unassigned_roles` lists role-only lines with planned time in the weeks on projects that are not archived (with `mine`, only on the viewer's projects), sorted by first week, then project; `weeks` only has the weeks in range. Query count is fixed (members, users, leaves, holidays, planned load, tracked load, projects per week, role labels, role lines + projects + weeks), covered by a test.
- R10: the page `/resourcing` (`Pages/Resourcing.vue`) reads an optional search from the URL: `?role=Designer&hours=15&from=2027-01-04&to=2027-02-01&mine=false` (all optional, dates `YYYY-MM-DD`, any day of the week). With any of role/hours/from/to, "My projects" starts **off** (unless `mine=true`), and the visible weeks are `from`–`to`. Matching rows float to the top and are highlighted, the others are dimmed. Cells: firm % of capacity (under 80% light green, 80–100% green, over 100% red), "+x% tent." in purple, leave/holiday hatched with a tooltip; without capacity "Leave"/"Holiday"/"–".
- R10: "Book onto project…" (with `resourcing:plan`) creates a line with `createAllocation` (`total_seconds` = hours × weeks, `starts_on` monday, `ends_on` sunday of the last week). If the person already has a line (422 on `member_id`), it loads `getProjectPlan` for those weeks and **adds** the hours to the line's existing cells with `upsertPlanCells`. It invalidates the vue-query keys `['resourcing-team']` and `['project-plan']` (R5: use `'project-plan'` as the first key of the plan query to get refreshed). Pure logic is in `Components/Common/Resourcing/teamView.ts` (vitest), data access in `utils/useResourcingTeam.ts`.
- R10: API client entries hand-written: alias `getResourcingTeam`, schemas `TeamProject`, `TeamWeek`, `TeamPerson`, `TeamUnassignedRole`; types `ResourcingTeamResponse`, `ResourcingTeamQuery`, `TeamPerson`, `TeamWeek`, `TeamProject`, `TeamUnassignedRole` in `packages/api/src/index.ts`.
- R5: `ProjectShow.vue` has a tab bar **Plan · Tracking · Tasks**, kept in the URL as `?tab=plan|tracking|tasks`. Plan is shown with `resourcing:view:all` or `:own` and is the default tab; Tracking (placeholder "coming soon" for R9) only with `:all`; Tasks always. The Project Members card sits under the plan on the Plan tab (or under Tasks for someone without the Plan tab). The project page now opens on Plan, so e2e tests that use tasks open the Tasks tab first.
- R5: components in `Components/Common/Resourcing/`: `PlanTab.vue` (container: toolbar, paging, modals, undo shortcut), `PlanGrid.vue`, `PlanRowMenu.vue`, `PlanAddModal.vue`, `PlanEmptyState.vue`, `PlanProjectWindow.vue` (dates + Estimate checkbox in a popover, via `updateProjectPlan`). Pure logic is in `planGrid.ts` (vitest), data access and the editor (optimistic cells, 400 ms debounce, undo) in `useProjectPlan.ts`. The plan query key is `['project-plan', org, project, from, to]`; mutations merge returned lines into every cached range of the project, then invalidate `['project-plan', org, project]` so capacity/load catch up.
- R5: grid model: cells are focusable `td`s (roving tabindex) rather than always-on inputs. Arrows/Tab move, Shift+arrows or Shift-click or drag select a range, typing a digit (or Enter/F2/double-click) opens an editor in the cell, Enter commits and moves down, Esc cancels, Delete clears the selection. Typing with a range selected fills every selected cell. Cell values are hours ("7.5", "7:30", "7h 30m"); stored in whole minutes.
- R5: Weeks shows 12 weeks per page, Months 6 months per page (a week belongs to the month of its monday, as in R1); ‹ › page by that amount and refetch `GET plan?from&to` for the visible range. Editing a month spreads the value evenly over its weeks client-side (same whole-minute rule as `WeekService::evenSplit`) and sends cells. On first load the page starts at the first week the server returns (the project window); it is then pinned to an explicit 12-week range.
- R5: undo: every cell edit, fill, total and row action (shift, stretch, spread) pushes the previous cell values to a local stack (50 entries); Ctrl/⌘+Z (outside text fields) undoes the latest through `upsertPlanCells`. Removing a line is undone by re-creating it (same person/role, tentative flag, note) and re-sending its cells, so the allocation id changes. Split, tentative, note and assign aren't undoable. Fills, totals, row actions, month edits and removals show a notification with an **Undo** button (the notification store got an optional action); single-week edits don't, to keep typing quiet. The toast only undoes its own change while it is the latest one.
- R5: red cell = the line has hours in a week where the member's firm load is over capacity (the member's `firm_seconds`, adjusted client-side for pending edits of a firm line). Its popover offers "Move excess to next week" (cells call) and "Find someone" (link to the Team view with `role`, `hours` = the excess, `from`/`to` = that week). Role lines also get a "Find someone" link (average planned hours per week, planned span). Hatched cell = leave or 0 capacity for every week of the period, with the leave/holiday detail as a native tooltip. Tentative lines (`counts_as_tentative`) are lighter, italic and striped.
- R5: "Show $" (only with `resourcing:view-costs`, off by default, localStorage key `resourcing-plan-show-money`) adds Bill and Cost columns per line and their sums in the footer.
- R5: add modal: Person / Role only toggle, a searchable member list (`useMembersQuery`; placeholders included, people already on the plan disabled), Total hours, From/To (default the project window), Spread (only "Evenly" for now). The "fits" preview can only use `members[].weeks` of `GET plan`, which only has people already on the plan, so for new people it shows "≈ x h a week for n weeks" without a verdict; a real per-candidate check needs the Team endpoint (R10) and is left for later. Assign mode (role line → person) uses `updateAllocation {member_id}`.
- R5: without `resourcing:plan` the grid is read-only (no editing, no row menu, no add buttons, no window popover).
- R11: `GET /resourcing/me?week=` (`getMyResourcing`, route `api.v1.resourcing.me`, `MyPlanController` + `MyPlanService`) needs `resourcing:view:own` (every role has it) and only ever returns the **current member's** lines of the organization in the URL; no money fields. `week` is any day (`Y-m-d`), default today in the user's timezone, normalised to the monday. Response `data`: `week_start`, `capacity_seconds`, `lines[]` `{allocation_id, project_id, project_name, project_color, client_name, planned_seconds, logged_seconds, left_seconds, is_tentative}`, `unplanned_logged_seconds`, `coming_up[]` (4 weeks) `{week_start, planned_seconds, capacity_seconds}`.
- R11: a line is listed when it has planned time in the week (lines without time that week are left out, archived projects are not filtered). `logged_seconds` = all the member's time on the line's project that week (D5); `left_seconds` = max(0, planned − logged); `is_tentative` = `counts_as_tentative` (line tentative or plan an estimate). Lines are sorted by time left, then planned time, then project name. `unplanned_logged_seconds` = time that week **not on the project of a listed line** (other projects, no project, and projects whose line has no time that week). `coming_up.planned_seconds` includes tentative hours. Logged time uses the same ISO-week-in-the-member's-timezone grouping, without breaks, running entry until now: `LoadService::actualSecondsByProject()` (new, one query), which shares its SQL with the existing `trackedSeconds` through a private `trackedRows()`; no copy of the query. Fixed number of queries, covered by a test.
- R11: dashboard: `Components/Dashboard/MyPlanCard.vue` (two cards in one row under the timer: "My plan · this week" with a summary line, per-project rows "12h of 16h · 4h left" with a slim bar in the project colour, an "Other time · no plan" row; "Coming up" bars of planned hours against a dashed capacity line). Shown only with `resourcing:view:own` **and** lines this week or planned hours in the coming 4 weeks. "Book leave" from the wireframe is left out. Data via `utils/useMyResourcing.ts` (vue-query key `['myResourcing', org]`, staleTime 5 min, disabled without permission); the dashboard's refresh after a timer change invalidates it. Pure helpers in `Components/Dashboard/myPlan.ts` (vitest).
- R11: timer picker: `TimeTrackerProjectTaskDropdown` takes an optional `plannedProjects: {projectId, hint}[]` (type `PlannedProjectHint` in `packages/ui/src/TimeTracker/types.ts`, passed down through `TimeTrackerControls` and `TimeTrackerProjectControls`, default `[]`). With entries, and only while the search box is empty, a "Planned for you this week" group comes first (above "No Project") with the hint ("4h left") on the right; the normal list below is unchanged, so planned projects appear twice. Planned rows use the id `planned:<project id>` for highlight/keyboard navigation and select the real project; they have no task expander. Archived or unknown projects are skipped. The ui package doesn't import any app code; `TimeTracker.vue` builds the hints from `getMyResourcing`.
- R11: API client entries hand-written: alias `getMyResourcing`, schema `MyPlanResource`; types `MyResourcingResponse`, `MyResourcing`, `MyResourcingLine`, `MyResourcingWeek`.
- R9: `PlanTracking.vue` replaces the Tracking placeholder in `ProjectShow.vue`, with children `PlanTrackingAttention.vue`, `PlanTrackingChart.vue` and `PlanTrackingPeople.vue`. Pure logic (formatting, KPI cards, variance and status colours, fix labels, fix → API call mapping, people rows, the echarts option) is in `planTracking.ts`; data access in `usePlanTracking.ts` (query key `['project-plan-tracking', org, project, compare]`, plus the fix runner). The compare select starts on Latest version; a fallback shows "No approved version yet, comparing with the live plan" (or "No baseline yet, …"), otherwise a line names the compared version.
- R9: fixes call the API directly (not through `usePlanEditor`, so they are not on the Plan tab's undo stack): `upsert_cells` → `upsertPlanCells`, `stretch` → `stretchAllocation` on the item's `allocation_id`, `create_allocation` → `createAllocation` (also refreshes `['projectMembers']`). Each button has its own pending state; success shows a toast, and success or failure invalidates `['project-plan-tracking', org, project]`, `['project-plan', org, project]` and `['resourcing-team']`. Malformed `params` hide the button. `find_someone` is a link to `/resourcing?role&from&to` (`findSomeoneQueryString`; no `hours`, the API doesn't send it). Without `resourcing:plan` the list stays, without buttons.
- R9: "Move 6h to next week": the tracking response only has the **new** cell values, so the tab also loads the live plan (`useProjectPlanQuery` without a range, only for planners) and compares with the line's current weeks to say how many hours move and where ("to next week", "to week of Jan 4", "to later weeks"). Without the line it says "Move excess to a free week" / "Move to the next week".
- R9: "Open in plan" (`open_row_menu`) emits `open-plan`; `ProjectShow.vue` sets `?line=<allocation id>` and switches to Plan. `PlanTab.vue` reads `line` once, removes it from the URL, scrolls to the row (`PlanGrid` rows now have `data-line-id`), outlines it for 4 s and focuses its row-menu button (Enter opens the menu).
- R9: "Show $" is now the shared `ShowMoneyToggle.vue` + `useShowMoneySetting()` (`useShowMoney.ts`, key `resourcing-plan-show-money`), used by both tabs, so the choice is shared. On Tracking it renders only with `resourcing:view-costs` **and** `money` in the response, and adds Billable / Cost / Margin to date cards (planned figure below, margin % of billable) and Bill (plan), Bill to date and Cost to date columns.
- R9: variance colour per person: amber when actual > 115% of planned to date (or time without plan), red under 85%, neutral otherwise, the §6 thresholds (computed in whole-number percent, so exactly 115% is neutral). Status chips: on track green, ahead / not on plan amber, behind / over budget red, not started grey. The chart (echarts, as on the dashboard): grey planned bars, accent actual bars (none after the current week), a dashed step line for the baseline only when `has_baseline`, and the current week shaded and labelled "This week".
- R9: KPI cards: Plan to date (of the total), Actual to date (± % vs plan to date), Projected finish (x h over/under the total plan), Remaining (% of the plan used, or "over the plan" in red when negative). Hours are shown as "1,195 h" with one decimal at most.
- R9: not verified in a browser (the PHP app can't boot in this environment); covered by vitest (pure module, fix runner, component test with mocked queries).
- R7: components in `Components/Common/Resourcing/`: `PlanVersionBanner.vue` (approve / unsaved changes banner with its confirm dialogs), `PlanChangeDialog.vue`, `PlanDiffList.vue` (diff rows, shared by the dialog and the history), `PlanHistoryPanel.vue` (a "History" button plus a right-side drawer built on reka-ui's Dialog), `PlanShiftDialog.vue`. Pure logic is in `planVersions.ts` (vitest), data access in `usePlanVersions.ts` (versions query `['project-plan-versions', org, project]`, version detail under the same prefix, actions, and `usePlanShiftFlow`). `usePlanEditor` got `shiftAll(weeks)` and `fitAll(lines, starts_on, ends_on)`, both undoable (undo of shift everyone shifts back, which also moves the window back). Approve, save, discard and sign-off invalidate `['project-plan']` and `['project-plan-versions']`.
- R7: status chip (in `PlanProjectWindow`): Draft (`none`), Estimate, "Approved · v{n}" with the latest version number. The banner sits between the dates row and the toolbar (also above the empty state). Before the first version it offers "Approve plan" to people with `resourcing:approve`, only once the plan has lines ("This plan is an estimate." or "… a draft."); after approval it shows "{n} changes since v{x} · ±h" (plus ±bill amount with "Show $") while `unsaved_change_count > 0`: "Save as change" needs `resourcing:approve`, "Discard" `resourcing:plan` (the endpoints' permissions); without either the banner is hidden. Approve, save and discard flush queued cell edits first. The local undo stack is not cleared by a discard.
- R7: the change dialog loads `getPlanVersion(latest, {compare: 'live'})` each time it opens (not cached). Rows: added first, then changed, then removed; name ("Designer → Sam" when a role got a person), what changed (hours, hours moved, marked tentative/firm, note, person, role), hours before → after, up to 3 week deltas and the line delta. The diff has no money, so the dialog's money delta is live `totals.planned_billable` − the latest version's `total_billable` (only with "Show $", and only when both are numbers). Reason is required (trimmed, max 2000); sign-off defaults to **Not needed** (the API default), not "Pending" as in the wireframe.
- R7: history: versions newest first with "Baseline · v0" / "Change n · vn", sign-off (a select on change versions for people with `resourcing:approve`; the baseline's stays a chip), reason, total hours, bill and cost (only with `resourcing:view-costs` **and** "Show $", D10), date and author. Clicking a version shows its diff against the previous one (`compare=previous`, cached forever: snapshots are immutable). The History button shows once a version exists and only with `resourcing:view:all` (the versions endpoints need it). The wireframe's "Compare two versions" and the pre-approval "Estimate" entry are not built (no API for either).
- R7: dates moved: saving new dates from the window popover on a plan with lines opens `PlanShiftDialog` when the start or end changed; otherwise the dates are saved as before. Week delta = weeks between the mondays of the old and new start (null when either is empty). **Shift everyone** is offered only when that delta isn't 0 and is the default when the start moved; it calls `shiftProjectPlan`, then saves the typed dates (and the Estimate flag) only if they differ from the window the server shifted by whole weeks. **Keep hours where they are** just saves the dates (the default otherwise). **Fit to new dates** needs both dates: it saves them, then calls `stretchAllocation {starts_on, ends_on}` for every line with hours, **role lines included**, one at a time (one undo entry for all). Cancel saves nothing. If the first call fails the dialog stays open; if a later one fails it closes (what succeeded stays).
- R12: `PlanImportService` (`parse`, `parseSpreadsheet`, `parseTable`, `commit`, `copyFrom`) and `PlanImportController` (`previewPlanImport`, `commitPlanImport`, `copyProjectPlan`). Routes in the `resourcing.` group: `api.v1.resourcing.plan.import.preview` (`POST projects/{project}/plan/import/preview`), `.plan.import` (`POST …/plan/import`), `.plan.copy-from` (`POST …/plan/copy-from/{source}`); all three have `check-organization-blocked` and need `resourcing:plan`. The §7 `?dry_run=1` idea became the separate preview route.
- R12: **supported sheet format (Q1 still open).** A CSV (comma, semicolon or tab, detected from the header row; UTF-8 or Windows-1252) or an `.xlsx` file (first worksheet; date cells and formulas are read, via PhpSpreadsheet that `maatwebsite/excel` already pulls in). The header row is the first of the first 30 rows with a name column and at least one week-like column; title rows above it are skipped. Name column: a header whose words include person, people, name, who, member, staff, resource or team; a separate "Role"/"Position"/"Discipline" column is used for rows without a person (a "Role" column alone is the name column). Week columns: `2027-01-04`, `2027/1/4`, `1/4/2027` or `4/1/2027` (by `date_format` `mdy`, default, or `dmy`; also with `-` or `.` and 2-digit years), `Jan 4`, `January 4, 2027`, `4 Jan 2027`, `4-Jan-27`, with optional prefixes like "w/c", "Week of", "Mon"; any day counts for its week. Dates without a year take the year closest to `first_week` (or today) and roll into the next year after December. `W1`, `Wk 2`, `Week 3` count from `first_week`, which defaults to the project start (an error without both). Columns whose header mentions total, sum, rate, cost, price, amount, fee, budget, margin, value, note, comment, bill, or a currency or % sign are ignored silently; any other non-week header is reported and ignored. Two columns in the same week are added up (and reported).
- R12: cells: `7.5`, `7,5`, `1.234,5`, `7:30`, `7h`, `7.5 hrs`; empty, `-` and `0` are skipped; text and negative numbers are reported per cell and skipped; hours are rounded to whole minutes per cell, so a row's total is the sum of the stored weeks exactly. Rows without hours, empty rows and rows named Total/Subtotal/Sum are skipped; a row with hours but no name is reported. Errors never block: the preview returns the usable rows plus `errors: [{row, message}]` (row numbers as in the sheet, null for file-level problems).
- R12: matching (case-insensitive, whitespace collapsed, members of the organization incl. placeholders): full name, then job title, then first name (only for one-word names). One hit is `matched` (`matched_by: name|job_title|first_name`), several are `ambiguous` with `candidates`, none is `unmatched`. Preview rows also carry `role` (the role column) and `role_label` (suggested label for a role line: the role column, else the name). The UI starts matched rows on their person and unmatched and ambiguous rows as role lines (highlighted), so nobody is booked on a guess; each row can be mapped to any member, a role line or "Don't import".
- R12: commit (`{rows: [{name?, member_id | role_label, weeks: {monday: seconds}}], mode: add|replace}`, at most 500 rows × 260 weeks, week keys must be mondays, 0..604800 per week) runs in one transaction with the project row locked. Rows for the same person are summed into one line, into the person's existing line if any (new people become project members via `AllocationService::addLine`). Role rows go into existing role lines with the same label in order (the nth "Designer" row into the nth "Designer" line), so re-importing a sheet doesn't duplicate role lines; the rest become new lines. `add` sums with the existing weeks, `replace` replaces **all** weeks of the touched lines; lines not in the import are never touched. A week over 168 h after summing is a 422 and nothing is saved. Only when both `starts_on` and `ends_on` are empty, the window is set to the first imported monday – last sunday. Plan status is not changed. Response: all lines (`data`) plus `project`.
- R12: copy (`{first_week?, include_roles? = true, scale_percent? 1–1000, mode? = add}`): the source's first planned week (of the copied lines) lands on the week of `first_week`, default the target's `starts_on` (422 on `first_week` without both); every week moves by the same offset. Scaling rounds each week to whole minutes (`null`/100 keeps the seconds as they are). Note, tentative flag and role label are copied; merging into existing lines and the empty-window rule are the same as for an import. Source checks: same organization (403 otherwise), `resourcing:view:all`, and visible to the user (`projects:view:all` or `visibleByEmployee`), 403 otherwise; the same project, or a source without planned hours, is a 422 on `source`.
- R12: UI: the empty state's three options all work. "Import CSV" opens `PlanImportModal` (step 1: file `.csv/.tsv/.txt/.xlsx` up to 1 MB, or pasted CSV, date format, week of W1, defaulting to the project start; step 2: problems, week range, total hours, one row per sheet row with a mapping select and hours, and the add/replace choice when the plan has lines; Import invalidates `['project-plan']`, `['resourcing-team']` and `['projectMembers']`). "Copy a plan" opens `PlanCopyModal` (searchable list of the projects the user can see, active first; first week; role lines on/off; scale %; a summary of the source plan from `getProjectPlan`). For plans with lines, `PlanImportMenu.vue` adds a "⋯" button after "Add person" in the Plan toolbar with the same two dialogs (the only change to `PlanTab.vue`: one import and one tag). Pure helpers are in `planImport.ts` (vitest), requests in `usePlanImport.ts`.
- R12: API client entries hand-written: `previewPlanImport` uses `requestFormat: 'form-data'` (zodios turns the body into `FormData`; `file` is a `Blob`, the other fields strings), `commitPlanImport`, `copyProjectPlan`; schemas `PlanImportPreview`, `PlanImportPreviewRow`, `PlanImportMatch`, `PlanImportCandidate`, `PlanImportCommitRequest`, `PlanCopyRequest`; types in `packages/api/src/index.ts` (`PlanImportPreview`, `PlanImportPreviewRow`, `PlanImportMatch`, `PlanImportCandidate`, `PlanImportError`, `PlanImportDateFormat`, `PlanImportMode`, `PlanImportPreviewBody`, `CommitPlanImportBody`, `PlanImportCommitRow`, `CopyProjectPlanBody`, …). The preview response is wrapped in `data` like other endpoints: `{data: {header_row, rows, weeks, errors}}`.
- R13: `tests/Unit/Endpoint/Api/V1/Resourcing/QueryCountTest.php` builds an organization at two sizes (3 people / 3 lines / 10 weeks, and the R13 target: 30 people / 30 lines × 26 weeks, each with leave and tracked time, two tracking without a line, holidays, an approved plan with a change version and an unsaved change) and checks that every read endpoint behind the resourcing and utilization pages needs the same number of queries at both sizes and at most 40. No N+1 was left to fix (the per-endpoint "same number of queries" tests from R4–R10 and U1 had already caught them), so before = after. `A8_QUERY_COUNT_REPORT=1 php artisan test --filter=QueryCountTest` prints the counts and the big organization's response times (local, warm):

  | Endpoint | Queries (small) | Queries (big) | Big, ms |
  |---|---|---|---|
  | `GET plan` | 15 | 15 | 83 |
  | `GET plan/tracking` | 16 | 16 | 109 |
  | `GET plan/versions` | 5 | 5 | 3 |
  | `GET plan/versions/{version}` | 8 | 8 | 7 |
  | `GET resourcing/team` (26 weeks) | 11 | 11 | 52 |
  | `GET resourcing/me` | 8 | 8 | 6 |
  | `GET utilization` (6 months) | 10 | 10 | 59 |
  | `GET utilization` (dashboard card, current month) | 10 | 10 | 62 |
  | `GET utilization/members/{member}` | 10 | 10 | 8 |
  | `GET members/{member}/leaves` | 3 | 3 | 3 |
  | `GET holidays` | 2 | 2 | 2 |

  The plan of 30 lines × 26 weeks loads in 83 ms locally (target 300 ms).
- R13: indexes (`2026_12_13_000001_add_resourcing_query_indexes`, created concurrently, reversible): `project_allocations (member_id, project_id)`, because team, load, my plan and utilization look plan lines up by `member_id` without `organization_id`, which the existing `(organization_id, member_id)` index can't serve (on 200k synthetic rows a 3-member lookup went from a 13.5 ms sequential scan to a 0.3 ms index scan); it also covers the member foreign key. `plan_versions (created_by_member_id)`, the unindexed foreign key of the version author. Everything else these endpoints filter on was already indexed (`allocation_weeks (allocation_id, week_start)`, `member_leaves (member_id, starts_on)`, `organization_holidays (organization_id, date)`, `plan_versions (project_id, number)`, `time_entries (member_id, start)` and `(project_id)`). Not added: a `time_entries (project_id, member_id, start)` index for the tracking aggregates; the `project_id` index keeps that to one project's entries, so it isn't worth the write cost on the largest table yet. The optional Filament resources were skipped.
- _(add entries here)_
