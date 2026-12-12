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
