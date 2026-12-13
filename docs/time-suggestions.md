# Time suggestions (A8)

A suggestions panel next to the calendar and the timesheet, modeled on Productive's "My Time".

| Section   | Source                                                              |
|-----------|---------------------------------------------------------------------|
| Pinned    | `pinned_projects` (per member; pin icon on hover), shared with the project picker |
| Scheduled | the member's `project_allocations` with time in `allocation_weeks` for the week |
| Recent    | project + task combinations the member tracked in the last 30 days  |
| Calendar  | unlogged Google Calendar events of the visible dates                |

A pinned project + task is never repeated under Scheduled or Recent (exact project + task match; a
scheduled line is a project without a task). Calendar events are not affected by pins. Picking a
suggestion sets project and task; the client always comes from the project.

Pins live in one table, `pinned_projects`, shared with the project picker's "Pinned" group. A pin
without a task is a project pin: it shows in both the picker and the panel, and either one can unpin it.
A pin with a task (`task_id`) only shows in the panel, since the picker lists projects; unpinning the
project in the picker leaves its task pins alone.

## Calendar auto-suggest (no AI)

When a Google Calendar event is opened, the project and task the member most recently logged an event
with a **similar title** (at least half of the title words in common, ignoring case, punctuation,
numbers and filler words) or the **same attendees** (same set of other attendees) to is preselected.
Click the event, check the preselection, save.

Every import teaches the matcher (`calendar_event_mappings`, per member). Only keyed hashes
(HMAC with `APP_KEY`) of the title words and of the attendee list are stored, never the text. Rotating
`APP_KEY` resets what was learned. Attendee emails never reach the browser: the events endpoint returns
an opaque `match_signature` (hashes only) that the client passes to the match endpoint.

### Swapping in another matcher

The matcher is the `App\Service\TimeSuggestions\CalendarEventMatcher` interface, bound to
`HistoryCalendarEventMatcher` in `AppServiceProvider`. An AI matcher implements the same two methods
(`match`, `remember`), must only suggest project IDs that `$usableProjectIds` returns, and is bound in
its place. Note that it only receives hashes; an AI matcher that needs the plain title would have to be
given it explicitly.

## API (v1)

- `GET  /organizations/{org}/time-suggestions?week=Y-m-d`
- `POST /organizations/{org}/time-suggestions/pins` `{project_id, task_id?}`
- `DELETE /organizations/{org}/time-suggestions/pins/{pin}`
- `POST /organizations/{org}/time-suggestions/calendar-matches` `{events: [{key, title, attendees[]} | {key, signature}]}`
- `POST /organizations/{org}/time-suggestions/calendar-mappings` `{title, attendees[], project_id, task_id?}`

Permission: `time-suggestions:use` (owner, admin, manager, employee).
