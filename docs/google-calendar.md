# Google Calendar on Advoc8 Solidtime

Each user connects their own Google account from the Google Calendar toolbar.
Select a calendar to see timed events for the dates currently shown in Solidtime.
Unlogged events appear as grey, dashed **Not logged** blocks in the calendar grid.
Use the searchable calendar picker to switch calendars, Refresh to fetch updates,
and Show events to hide or reveal previews without disconnecting. Account controls
and privacy details are inside the picker. Click a grey block, review the description
and times, choose a project/task, and save.

Events remain private to the connected user until saved as normal time entries.
Managers cannot list another user's calendars or events, including during administrator
impersonation. Only the approved description, times, project, tags and billing choice
are saved to the time entry. Notes, attendees and Google credentials are not included.

## Google setup

1. In your Google Cloud project, enable the Google Calendar API.
2. Configure the OAuth consent screen. Use an Internal audience if this is restricted
   to your Google Workspace organization. For External testing, add your testers;
   Google's testing restrictions and token expiry apply until the app is published.
3. Create an OAuth client of type **Web application** with this exact redirect URI:
   `https://time.teamadvoc8.com/integrations/google-calendar/callback`
4. Allow these read-only scopes:
   - `https://www.googleapis.com/auth/calendar.events.readonly`
   - `https://www.googleapis.com/auth/calendar.calendarlist.readonly`
5. Set these Railway variables on the app (and consistently on worker/scheduler):
   - `GOOGLE_CALENDAR_ENABLED=true`
   - `GOOGLE_CALENDAR_CLIENT_ID=<client ID>`
   - `GOOGLE_CALENDAR_CLIENT_SECRET=<client secret>`
6. Deploy the reviewed branch and run the normal migrations. The existing Railway
   entrypoint handles migrations. Keep `APP_URL=https://time.teamadvoc8.com` and the
   existing `APP_KEY`; token encryption uses that key. Never commit OAuth credentials.

The feature defaults to disabled; no calendar routes or panel are available until enabled.

## Behavior and privacy

- Preview blocks have no project or tags and never count toward day totals, reports,
  or timesheets. They cannot be dragged, resized, or deleted as time entries. After
  saving, the preview disappears and the normal logged entry appears. Disconnecting
  or changing calendars clears the old previews.
- Google access is read-only. This is import on demand, not automatic time logging or
  bidirectional sync. Viewing events never creates time entries.
- Tokens are encrypted at rest and hidden from model serialization. Events are fetched
  on demand without persisting their details or putting them in shared frontend caches.
- OAuth state is single-use, user-bound, expires after ten minutes, and uses PKCE.
- Calendar responses prohibit caching; Telescope recording is disabled for these routes.
- Disconnect deletes stored credentials and pending OAuth state. Existing time entries
  remain. Users can also revoke the app's grant in Google Account → Third-party access.
- Recurring meetings are expanded. All-day, cancelled, and declined events are excluded.
- Imports retain normal Solidtime permission, project/task, and overlap validation.
- A private hashed UID/occurrence marker prevents duplicate imports per user across
  calendars and organizations, including concurrent requests. Deleting the time entry
  removes its marker, allowing reimport. Switching Google accounts preserves markers.
- Import tokens expire after an hour; refresh the panel if an old tab cannot import.
- Infrastructure/database administrators with the application encryption key remain
  trusted operators; application-level privacy is not end-to-end encryption.
- Leave production debug logging disabled. Do not add request/response capture for
  these endpoints to reverse proxies, analytics, error reporting, or tracing tools.

## Validation

Backend: `php artisan test --filter=GoogleCalendarEndpointTest`, `composer analyse`,
`vendor/bin/pint --test`.
Frontend: `npm run type-check`, `npm run lint`, `npm run build`, `npm run test:unit`.

Before production rollout, connect a test Google account, choose a calendar, log a
meeting, check the Logged marker after refresh, and verify that another team member
cannot see unlogged events. Disconnect and verify that calendar access is removed.

Google reference:
- https://developers.google.com/identity/protocols/oauth2/web-server
- https://developers.google.com/workspace/calendar/api/v3/reference/events/list
