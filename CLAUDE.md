## A8 fork context
- This is a fork of solidtime: Laravel 11, Vue 3 + Inertia, Railway Postgres.
  There is NO Supabase. Access control lives in PermissionStore, org-scoped
  queries, and policies — new features must add permissions there.
- Work on a feature branch. Never push or merge to main without my explicit OK.
  Deploy to the Railway `staging` environment to test.
- Every migration must be reversible. Add feature tests for new behavior.
- Anything new in the web UI also needs a REST API v1 endpoint.
- Keep A8 changes isolated and clearly named so upstream merges stay manageable.
- Roles/"services" are free text today. Do not create a services table unless
  a prompt asks for it.

## Deploys (Railway project `solidtime`)
- `staging` environment auto-deploys from `main`: merging to main is a staging deploy
  (it runs migrations on the staging DB).
- `production` environment deploys only from the `production` branch. Move it with the
  "Promote to production" GitHub Actions workflow (fast-forward to a green commit on main).
  Never push to `production` directly.
- Production URL: https://time.teamadvoc8.com. Staging: https://solidtime-staging.up.railway.app
- There is no `staging` git branch. Do not create one or point Railway at any branch
  other than `main` (staging) and `production` (production).

## Change process (follow every time)
1. Branch from the latest `main`. Never commit to `main` or `production`.
2. Before pushing, run the checks on what changed: `vendor/bin/pint`, `vendor/bin/phpstan`,
   the related PHPUnit tests, and for frontend changes `npm run type-check`, `npm run lint`,
   `npm run test:unit`. Locally, PHP tests need `php artisan passport:keys --force` and
   `npm run build` (Vite manifest). The TimeEntry export tests need Gotenberg and fail
   without it; CI has it.
3. Push the branch and open a draft PR. Wait for CI to be green.
4. Ask before merging: merging to `main` deploys staging and runs migrations on the
   staging DB. Squash-merge only after an explicit OK.
5. After the merge, confirm staging: the Railway solidtime, worker and scheduler
   deployments for the merge commit are SUCCESS, the deploy logs show the migrations ran,
   and `/login` returns 200.
6. Production is promoted by Ben with Actions → "Promote to production" (it checks that
   the commit is on `main` with green checks, then fast-forwards `production`). Do not run
   it unless asked.
7. Railway settings: never change the production environment without an explicit OK.
   Source/branch changes through the Railway MCP apply to every environment unless made
   with `staged: true` and an `environmentId`; review with `get-staged-changes` before
   `accept-deploy`.
8. Scheduled emails are off in both environments for now: the staging and production
   schedulers have `SCHEDULING_TASK_UTILIZATION_SEND_DIGEST=false` (weekly utilization
   digest) and `SCHEDULING_TASK_TIMESHEET_SEND_REMINDERS=false` (Friday/Monday timesheet
   reminders), because both environments send real email. Keep them off until Ben asks to
   turn them on; test with `php artisan utilization:send-digest --dry-run` (or `--force` on
   purpose) and `php artisan timesheet:send-reminders --dry-run`.
9. Cloud sessions can push only to their own branch. Deleting branches or other
   repository admin needs Ben in the GitHub UI: ask instead of working around it.
