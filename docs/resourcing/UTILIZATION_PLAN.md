# Utilization: build plan

Billable utilization targets per person, and a monthly report of how each person performs against their target, what they were resourced (planned) on, and what they actually logged.

This builds on the resourcing feature (`BUILD_PLAN.md`): capacity, leave, holidays and plan lines come from there. Read `BUILD_PLAN.md` §2 (ground rules) and §3 (data model) first. **Spelling: "utilization" / "utilized" (US), never "utilisation".**

---

## 1. Product decisions (settled)

| # | Decision |
|---|---|
| U-D1 | **Utilization = billable client hours ÷ available capacity.** Billable = time entries with `billable = true` that are not internal (U-D2). Internal and non-billable client time are shown, but they are secondary. |
| U-D2 | **Internal work** is marked on the project (`projects.is_internal`) or on a task (`tasks.is_internal`). A time entry is internal if its project or its task is internal. Internal time never counts as billable utilization, even if the entry is billable. Time without a project counts as internal. |
| U-D3 | **Available capacity** of a month = the member's capacity on the days of that month: weekly capacity spread over their working days, minus leave days, minus organization holidays (FTE only), zero outside `available_from` / `available_until`. Same rules as `CapacityService`, counted per day instead of per ISO week. |
| U-D4 | **Targets** are a percentage of available capacity. Resolution order: the member's own `utilization_target` → organization default for their **job title** → default for their **department** → default for their **employment type** → no target. Matching is case-insensitive and trims whitespace. The report shows where the target came from. |
| U-D5 | **Freelancers and crew are included.** They can have a target like anyone. They can also have a **contract cap** (`contract_cap_seconds` per `contract_cap_period`: `month` or `contract`, where contract = their availability window). The cap is measured against **all** their tracked hours, not only billable ones, and against planned hours for future months. |
| U-D6 | **Monthly is the main view.** Months are calendar months in the organization's timezone (fall back to UTC). The default range is the last 3 months, the current month and the next 2 months. Past months compare actuals; the current month shows both actual-to-date and planned; future months show planned only (forecast/bench). |
| U-D7 | **Planned hours per month**: plan lines store hours per ISO week. A week that crosses a month boundary is split by the member's working days that fall in each month (not by leave). Firm and tentative are kept apart; tentative never counts towards planned utilization but is shown as "+x h tentative". Planned billable = lines on projects that are billable and not internal; planned internal = lines on internal projects. Role-only lines have no person and are not in this report. |
| U-D8 | **Plan accuracy** per person over the completed weeks of the range: `1 − Σ|actual − planned| ÷ Σ planned` over every (project, week) where either is non-zero, floored at 0, shown as %. Null when nothing was planned. |
| U-D9 | **Money** (only with `resourcing:view-costs`, omitted from responses otherwise): revenue = billable hours × the billable rate stored on each time entry (`time_entries.billable_rate`, cents/hour); cost = all tracked hours × the member's `cost_rate`; margin = revenue − cost. Null parts when rates are missing. |
| U-D10 | **Flags** (per person per month): `under_target` (actual utilization more than 10 points under target in a completed month), `over_capacity` (all tracked hours over 100% of capacity), `off_plan` (more than 20% of tracked hours on projects the person has no plan line on), `bench` (future or current month: firm planned billable under target by more than 10 points), `cap_near` (≥ 90% of a contract cap used or planned), `cap_over` (> 100%). Thresholds are constants in one place. |
| U-D11 | **Weekly digest** email, Mondays 08:00 in the organization timezone, to owners and admins, only if `organizations.utilization_digest_enabled` (default off). Content: last week's utilization vs target per person (billable hours, %), people under target, bench next 4 weeks, contract caps near or over. Plain, linkable to the report. |
| U-D12 | **Dashboard**: managers and up get a "Team utilization · this month" card; employees get "My utilization · this month" (own target, own hours, no money). The Team view shows a small flag chip next to a person with an active flag. |

## 2. Data model (done in U0)

- `projects.is_internal` bool default false; `tasks.is_internal` bool default false.
- `members.utilization_target` smallint unsigned nullable (percent, 0–200); `members.contract_cap_seconds` uint nullable; `members.contract_cap_period` string nullable (`ContractCapPeriod`: `month` | `contract`).
- `utilization_target_defaults`: `id` uuid, `organization_id` (restrict, deleted by `DeletionService`), `kind` (`UtilizationTargetKind`: `job_title` | `department` | `employment_type`), `value` string, `target` smallint, timestamps. Unique `(organization_id, kind, LOWER(value))`. Model `UtilizationTargetDefault`, morph `utilization-target-default`, factory with `forJobTitle/forDepartment/forEmploymentType`.
- `organizations.utilization_digest_enabled` bool default false.

## 3. Permissions (done in U0)

| permission | owner | admin | manager | employee |
|---|---|---|---|---|
| `utilization:view:all` (report for everyone, team card) | ✓ | ✓ | ✓ | |
| `utilization:view:own` (own row, "My utilization" card) | ✓ | ✓ | ✓ | ✓ |
| member target and contract cap: `members:update` (existing) | | | | |
| target defaults and digest setting: `organizations:update` (existing) | | | | |
| money figures: `resourcing:view-costs` (existing) | | | | |

TS helpers in `resources/js/utils/permissions.ts`: `canViewOwnUtilization()`, `canViewAllUtilization()`.

## 4. Services (U1)

- `UtilizationTargetService::targetsFor(Organization, iterable<Member>): array<memberId, {target: int|null, source: 'member'|'job_title'|'department'|'employment_type'|null}>`, one query for the defaults.
- `CapacityService::capacityByDay(...)` or a new `MonthCapacityService`: available seconds per member per month (U-D3), with the leave and holiday queries batched like `capacitiesFor`. Do not change the results of the existing weekly methods.
- `UtilizationService::report(Organization, Member $viewer, string $fromMonth, string $toMonth, UtilizationFiltersDto, bool $withCosts): UtilizationReportDto`. Fixed number of queries regardless of people or months (test with the query log, like `PlanTrackingEndpointTest`). Actuals with one grouped SQL over `time_entries` joined to projects and tasks, grouped by member, month (org timezone), billable/internal/non-billable-client, and project for off-plan detection.
- `UtilizationService::memberDetail(Organization, Member, string $month, bool $withCosts)`: per project, planned firm/tentative vs actual billable/non-billable/internal for the month, plus plan accuracy for the month.

## 5. API (U1 and U2)

All under `/api/v1/organizations/{organization}`. Hours are **seconds**, money is **cents**, percentages are **integers or null**, months are `YYYY-MM`.

### U1: `GET /utilization`
Query: `from` (YYYY-MM, default current − 3), `to` (default current + 2, at most 24 months after `from`), `department`, `type` (employment type), `member_id`, `include_placeholders` (`true|false`, default `true`). Needs `utilization:view:all`, except with `member_id` equal to the viewer's own member, which only needs `:view:own`.

```jsonc
{
  "data": {
    "months": ["2026-09", "2026-10", ...],
    "current_month": "2026-12",
    "people": [
      {
        "member_id": "uuid", "name": "Sam Carter", "job_title": "Senior Designer", "department": "Creative",
        "employment_type": "fte", "is_placeholder": false,
        "target": 80, "target_source": "job_title",            // null, null when no target
        "contract_cap": { "seconds": 288000, "period": "month" }, // or null
        "plan_accuracy": 87,                                   // U-D8 over completed weeks of the range, or null
        "months": {
          "2026-11": {
            "capacity_seconds": 576000,
            "target_seconds": 460800,                          // null without target
            "planned_billable_seconds": 450000, "planned_internal_seconds": 0, "planned_tentative_seconds": 36000,
            "actual_billable_seconds": 470000, "actual_non_billable_seconds": 20000, "actual_internal_seconds": 30000,
            "utilization": 82,                                 // actual billable ÷ capacity, null if capacity 0 or future month
            "planned_utilization": 78,                         // planned billable ÷ capacity
            "variance": 2,                                     // utilization − target (points); planned_utilization − target for future months; null without target
            "contract_cap_used_seconds": null,                 // month caps: tracked (past) or planned (future) in the month; contract caps: cumulative to the end of this month
            "flags": ["off_plan"],
            "money": { "revenue": 1234500, "cost": 900000, "margin": 334500 } // omitted without view-costs
          }
        }
      }
    ],
    "totals": { "2026-11": { /* same month shape summed over the people shown (utilization = Σbillable ÷ Σcapacity), without flags */ } }
  }
}
```
People sorted by department (nulls last), then name.

### U1: `GET /utilization/members/{member}?month=YYYY-MM`
`utilization:view:all`, or `:view:own` for oneself. Returns the person header (as above, without `months`), the month figures, and `projects`: `[{ project_id, name, color, client_name, is_internal, is_billable, planned_firm_seconds, planned_tentative_seconds, actual_billable_seconds, actual_non_billable_seconds, actual_internal_seconds, on_plan: bool }]`, sorted by actual + planned descending, plus `no_project_seconds`.

### U2: writes
- `PUT /members/{member}`: add `utilization_target` (nullable int 0–200), `contract_cap_seconds` (nullable int ≥ 0), `contract_cap_period` (nullable, `month|contract`, required with `contract_cap_seconds`). Add all three to `MemberResource`.
- `GET|POST /utilization-target-defaults`, `PUT|DELETE /utilization-target-defaults/{default}`: `kind`, `value` (max 255, trimmed; for `employment_type` must be a valid `EmploymentType`), `target` (0–200). Unique per kind ignoring case (422 on `value`). Index: `organizations:view`; writes: `organizations:update`. Resource `UtilizationTargetDefaultResource`.
- `PUT /organizations/{organization}`: add `utilization_digest_enabled` bool; add to `OrganizationResource`.
- Projects: `is_internal` on store/update request and `ProjectResource`. Tasks: `is_internal` on store/update request and `TaskResource`. Default false.

All new endpoints get hand-written entries in `resources/js/packages/api/src/openapi.json.client.ts` and types exported from `index.ts`, following the resourcing entries.

## 6. Frontend

- **U3, settings and flags:** project create/edit modal "Internal work (pitches, admin…)" toggle; task create/edit "Internal" toggle; internal chip on the projects table and task list. Member edit modal: "Utilization target %" (placeholder shows the inherited default and its source, e.g. "80% from Designer"), "Contract cap" hours + period (shown for any type, hint for freelancers and crew). Teams page: a "Utilization targets" card listing defaults grouped by kind with add/edit/delete, and the "Weekly utilization email" toggle.
- **U4, report page** `/reporting/utilization` (`Pages/ReportingUtilization.vue`, web route, Reporting sidebar sub-item "Utilization", shown with `utilization:view:all`; employees with only `:view:own` get the page with just their own row):
  - Header: month range picker (default U-D6), filters (department, type, placeholders), "Show $" toggle (with view-costs, reuse `ShowMoneyToggle`).
  - KPI row for the selected month (default current): team utilization vs blended target, billable hours, internal hours, people under target, people on the bench next month.
  - Main table: one row per person grouped by department, columns = months. Each cell shows utilization % (actual for past, planned for future in a lighter style) coloured against target (≥ target green, within 10 points amber, below red, no target neutral), with "+x h tent." when tentative exists and flag icons. Sticky first column with name, job title, type chip, target (and source on hover), contract cap usage bar. A totals row.
  - Clicking a cell opens a side panel: the month figures (capacity, target h, planned billable/internal/tentative, actual billable/non-billable/internal, utilization, variance, money), the per-project breakdown from the detail endpoint (planned vs actual, off-plan projects highlighted), and plan accuracy.
  - Per-person trend sparkline (utilization by month, target line) in the sticky column.
  - Empty states: no targets set (link to Teams settings), no capacity.
- **U5:** dashboard cards (U-D12), Team view flag chip (needs a small `flags` addition to the Team endpoint for the current month only, or a separate light query), weekly digest (command + scheduled task + mailable + test).

Copy the look of `Resourcing.vue` and `PlanTracking.vue`. Pure logic in `.ts` files with Vitest tests.

## 7. Work breakdown

| ID | Task | Needs | Done when | Status |
|---|---|---|---|---|
| **U0** | Migrations, enums, `UtilizationTargetDefault` model/factory, model fields, permissions, TS permission helpers, this doc | – | model and permission tests written | review |
| **U1** | Target resolution, month capacity, `UtilizationService`, `GET /utilization` and member detail endpoints, tests (each flag, target resolution order, week split across months, internal precedence, timezone month boundary, view:own restriction, money omitted, fixed query count) | U0 | tests green, phpstan clean | review |
| **U2** | Write APIs: member target/cap fields, target defaults CRUD, digest setting, `is_internal` on projects and tasks, API client entries, endpoint tests | U0 | tests green | review |
| **U3** | Settings UI: internal toggles and chips, member target/cap fields, Teams targets card and digest toggle | U2 | set everything in the UI; type-check, lint, vitest pass | review |
| **U4** | Report page + sidebar + side panel + KPIs + sparkline, API client entries for U1, Playwright e2e for opening the report and the side panel | U1 | report renders seeded data correctly | todo |
| **U5** | Dashboard cards, Team view flags, weekly digest email (scheduled, opt-in) + tests | U1, U2 | card and digest tested | todo |

U1 and U2 run in parallel; then U3, U4 and U5 in parallel.

## 8. Decisions made while building

(Agents: add entries here, prefixed with the task ID.)

- U1: code layout: `app/Http/Controllers/Api/V1/Utilization/UtilizationController.php` (`index` = `getUtilizationReport`, `showMember` = `getMemberUtilization`; the action is not called `member` because the base controller has a `member()` helper), routes `api.v1.utilization.index` and `api.v1.utilization.members.show` in a new `utilization.` group right after the resourcing group. Requests in `app/Http/Requests/V1/Utilization/` (they reuse `ResourcingRules::memberInOrganizationRule()`), resources in `app/Http/Resources/V1/Utilization/` (`UtilizationReportResource`, `UtilizationPersonResource`, `UtilizationMonthResource`, `UtilizationMemberResource`, each wrapping a DTO), services `app/Service/Utilization/UtilizationTargetService.php` and `UtilizationService.php`, DTOs in `app/Service/Dto/Utilization/`. Month capacity is a new method `CapacityService::capacitiesByMonth(members, monthKeys)` (same day rules and the same two batched queries as `capacitiesFor`; the weekly methods are unchanged). Each available day is worth weekly capacity ÷ working days per week, summed per month and rounded down once.
- U1: **timezone**: organizations have no timezone column, so tracked time is grouped like `LoadService` (R4): by the month (and ISO week) of the entry's start in the timezone of the **member's** user, with one `VALUES` list of member timezones in the query. "Current month" and "current week" (past / current / future month, completed weeks) use the **viewer's** user timezone, like the other resourcing endpoints. Capacity, leave, holidays and plan weeks are dates and need no timezone. If an organization timezone is added later, only `UtilizationService::memberTimezoneValues()` has to change. Break entries never count; a running entry counts until now (like `LoadService`).
- U1: months: `from`/`to` are `YYYY-MM`. Defaults: current − 3 and current + 2. With only one of them given, a default on the wrong side of it is replaced by a 6-month window from (or to) the given month. `to` before `from` → 422 on `to`; `to` more than 24 months after `from` → 422 on `to` (so at most 25 months: `2025-01`–`2027-01` is allowed, `2025-01`–`2027-02` is not). A range made from defaults is cut to 24 months after `from`. The detail endpoint's `month` defaults to the current month.
- U1: `include_placeholders` defaults to **true** here (the Team view defaults to false). `department` is case-insensitive and exact, like the Team view. A `member_id` of another organization is a 422; an employee (`utilization:view:own` only) gets 403 without `member_id` or with someone else's; the detail of a member of another organization is a 403.
- U1: planned time: a line counts as tentative when it is marked tentative or the project's plan is an estimate (the `LoadService` rule); everything else is firm. `planned_billable_seconds` = firm lines on projects with `is_billable` and not `is_internal`; `planned_internal_seconds` = firm lines on internal projects; firm time on non-billable client projects is in neither (it shows as `planned_firm_seconds` in the detail and counts for contract caps); `planned_tentative_seconds` = all tentative time. Weeks across a month boundary are split by the member's working days in each month (U-D7, leave ignored); a week without any working day of the member is split by calendar days; the last month gets the remainder so the sum is exact.
- U1: tracked time categories (U-D2): internal if the entry has no project, or its project or its task is internal (internal wins even for billable entries); else billable if `billable`, else non-billable. `utilization` for the current month is actual to date ÷ the full month's capacity (no pro-rating), as §5 says. Percentages are rounded half up.
- U1: flags (constants on `UtilizationService`): `under_target` only in past months; `over_capacity` in past and current months when tracked time (all categories) > capacity and > 0 (so any time in a month with 0 capacity); `off_plan` in past and current months when more than 20% of the tracked time is on projects where the person has **no plan line at all** (any weeks) or without a project — the same "unplanned" rule as D11/`LoadService`; `on_plan` in the detail uses the same rule; `bench` in the current and future months when there is a target, capacity > 0 and planned utilization < target − 10; `cap_over` when used > cap, else `cap_near` when used ≥ 90% of a cap > 0.
- U1: contract caps: `contract_cap` (and its flags) only when both `contract_cap_seconds` and `contract_cap_period` are set. Used per month = tracked time in past months, firm planned time in future months, the larger of both in the current month. Month caps show that month's amount. Contract caps show the cumulative amount to the end of the month: tracked time from `available_from` (all time if null) up to the start of the range (one extra query, always run so the query count stays fixed) plus the monthly amounts of the range up to that month. `available_until` does not cut anything.
- U1: plan accuracy (U-D8): over the weeks whose monday is inside the range and before the current week (in the detail: the weeks of that month). Planned = **firm** time per (project, week); actual = all tracked time of the person on that project that week, any category; time without a project is left out. Null when nothing firm was planned in those weeks; floored at 0.
- U1: money (U-D9), the `money` key is absent without `resourcing:view-costs` (also for employees looking at themselves): `revenue` = Σ billable (non-internal) seconds × `time_entries.billable_rate` ÷ 3600, 0 without billable time, null when there is billable time but none of it has a rate (entries without a rate add nothing when others have one); `cost` = all tracked seconds × member `cost_rate` ÷ 3600, null without a cost rate; `margin` null if either is null. Money is from tracked time only, so future months are 0 (or null cost). Totals sum the known parts and are null only when every person's part is null.
- U1: totals: sums over the people shown; `target_seconds` sums the people with a target (null if nobody has one); `variance` = utilization (planned utilization in future months) − the blended target (Σ target seconds ÷ Σ capacity of the people with a target); `contract_cap_used_seconds` sums the people with a cap (null if nobody has one); `flags` is always `[]`.
- U1: **detail response shape** (§5 left it open): `data: { month, current_month, person: { …the report's person header without months, plan_accuracy for the month… }, figures: { …the report's month shape… }, projects: [ { project_id, name, color, client_name, is_internal, is_billable, planned_firm_seconds, planned_tentative_seconds, actual_billable_seconds, actual_non_billable_seconds, actual_internal_seconds, on_plan } ], no_project_seconds }`. Projects are those with planned (firm or tentative) or tracked time in the month, sorted by actual + planned seconds descending, then name. The report itself follows §5 exactly; people are sorted by department (case-insensitive, nulls last), then name.
- U1: queries: the report needs a fixed number of queries whatever the people and months (members, users, target defaults, leaves, holidays (only when someone is FTE), plan lines, planned weeks, tracked time, tracked time before the range for contract caps); the detail adds one for the projects and their clients. Covered by a test comparing 1 person × 1 month with 8 people × 24 months.
- U1: not run locally (no `vendor/` in the agent container): PHPUnit, PHPStan and Pint only run in CI; the code was checked with `php -l`.
- U2: **Contract cap validation.** `contract_cap_period` is required (non-null) whenever the request sends a non-null `contract_cap_seconds` (0 counts as a cap). Without `contract_cap_seconds` in the request the stored cap decides: with a stored cap the period may be changed but not set to null; without a stored cap a period is rejected (`prohibited`). Sending `contract_cap_seconds: null` clears the cap and its period, a period sent alongside is ignored.
- U2: **Target defaults route** is `/utilization-target-defaults/{utilizationTargetDefault}` (route names `api.v1.utilization-target-defaults.index|store|update|destroy`), controller `Api\V1\Utilization\UtilizationTargetDefaultController`. `POST` and `PUT` have `check-organization-blocked`; `DELETE` does not, like the other delete routes (holidays, projects), so a blocked organization can still clean up.
- U2: **Target default update is partial**: fields that are not sent keep their value. The (kind, value) pair after the update is validated as a whole, so changing only the kind re-checks the stored value (e.g. job title "Designer" cannot become kind `employment_type`); errors are reported on `value`.
- U2: **Value normalization**: values are trimmed; `employment_type` values are accepted case-insensitively and stored lower case (the enum value). Uniqueness uses `LOWER(value) = LOWER(?)` in the request (after-validation hook) and a `UniqueConstraintViolationException` on save is turned into the same 422 on `value`.
- U2: **Index order** is `kind` alphabetically (department, employment_type, job_title), then `LOWER(value)`. The UI groups by kind anyway. Index needs `organizations:view`, so employees can read the defaults (they are not sensitive).
- U2: **Model defaults**: `Task` got `$attributes = ['is_internal' => false]` and `Organization` got `'utilization_digest_enabled' => false`, so freshly created models (e.g. the store responses) return `false` instead of `null` before a refresh. Project already had it from U0.
- U2: **Other places that create projects/tasks** (importers via `ImportDatabaseHelper`, placeholders) do not set `is_internal` and rely on the column default `false`. There is no project/task duplicate feature.
- U2: Edits to existing files (small, additive): `MemberUpdateRequest`, `MemberController::fillResourcingFields` (calls the new `fillUtilizationFields`), `MemberResource`, `OrganizationUpdateRequest`, `OrganizationController::update`, `OrganizationResource`, `Project{Store,Update}Request`, `Task{Store,Update}Request`, `ProjectController`, `TaskController`, `ProjectResource`, `TaskResource`, `Task` and `Organization` model defaults, `routes/api.php`, `lang/en/validation.php`. Frontend: hand-written zodios entries in `openapi.json.client.ts`, types in `packages/api/src/index.ts`, plus `is_internal: false` on the synthetic "No Project" entry in `TimeTrackerProjectTaskDropdown.vue` and the new member fields in the `memberResourcingForm.test.ts` fixture (both needed for type-check).
- U3: **Pure logic** lives in `Components/Common/Utilization/utilizationSettings.ts` (tested in `utilizationSettings.test.ts`): `resolveInheritedTarget` (job title → department → employment type, trimmed and case-insensitive, same as U-D4), the placeholder text ("80% from Designer (job title)", employment types by label, e.g. "70% from FTE (employment type)"), target parsing (whole number, clamped 0–200, empty = inherit), contract cap hours ↔ seconds (whole minutes, clamped to the uint range, not to 168 h like weekly capacity), form ↔ API mapping, grouping of defaults and value suggestions. Queries and mutations in `utils/useUtilizationSettings.ts`.
- U3: **Query keys**: `['utilization-target-defaults', organizationId]`. Default mutations invalidate it and the `['utilization']` prefix (for U4/U5 report queries). The digest toggle goes through `useOrganizationStore().updateOrganization` (its notifications, refetch of the store) and invalidates `['organization']`. Errors use `handleApiRequestNotifications`.
- U3: **Member modal**: a "Utilization" section between Resourcing and Leave (`MemberUtilizationFields.vue`), saved with the rest of the member. The inherited placeholder follows the unsaved job title, department and type typed in the Resourcing section. The defaults are only fetched while the modal is open (every member row mounts a modal). Empty cap hours send `contract_cap_seconds: null` and `contract_cap_period: null`; the period defaults to "Per month" in the form.
- U3: **Cap period is a segmented radio group, not a Select**: `e2e/members.spec.ts` finds the billable rate select as `getByRole('dialog').getByRole('combobox').last()`, a new combobox after it would break those tests. It is disabled while the cap hours are empty. The freelancer/crew hint shows for those types, a short generic hint for FTE.
- U3: **Internal checkbox** is a new shared `packages/ui/src/InternalWorkField.vue` (checkbox + label + description), used by the project create/edit modals ("Internal work", with the requested helper text) and the task create/edit modals ("Internal", "Not counted as client work in utilization, even on a client project."). Chips: plain `Badge` "Internal" next to the project name in the projects table, after the Public/Private badge in the project page header and next to the task name in the task table, only when internal (`data-testid` `project_internal_chip` / `task_internal_chip`).
- U3: **Teams page card** `Pages/Teams/Partials/OrganizationUtilizationTargets.vue` is shown to everyone who can open the settings page and is read-only without `organizations:update` (`canUpdateOrganization()`, same check that gates `OrganizationHolidays`): no add form, no edit/delete buttons, digest checkbox disabled. Holidays are hidden entirely for those users; targets are shown because the index endpoint allows `organizations:view`. Value suggestions use a native `<datalist>` from the members' job titles/departments (members query only enabled with `members:view` and update permission), excluding values that already have a default. Inline edit changes value and target, not the kind. The digest checkbox saves immediately and reverts on error.
- U3: Existing files touched (small, additive): `packages/ui/src/Project/ProjectCreateModal.vue`, `Components/Common/Project/ProjectEditModal.vue`, `Components/Common/Project/ProjectTableRow.vue`, `Pages/ProjectShow.vue`, `Components/Common/Task/TaskCreateModal.vue`, `TaskEditModal.vue`, `TaskTableRow.vue`, `Components/Common/Member/MemberEditModal.vue`, `Pages/Teams/Show.vue`. New e2e: `e2e/utilization-settings.spec.ts` (not run here). Existing project/task/member/organization e2e specs were read: none select by the new labels or depend on the new elements.
