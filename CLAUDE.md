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
