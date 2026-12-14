# A8 Time user guide

> **Not written yet.** This page and the folders next to it were set up by `aidocs`. The guide
> will be generated after the configuration in `docs/aidocs-config.yml` is approved.

A8 Time is ADVOC8's app for tracking time, filling in timesheets, planning work and checking
utilization.

## Planned contents

| Section | What it will cover | Status |
|---------|--------------------|--------|
| Getting started | Signing in, a tour of the sidebar, logging your first hour | 🔜 Pending |
| Features | One page for each screen: what it's for and how to use it | 🔜 Pending |
| Step-by-step guides | Common tasks for employees, managers and admins | 🔜 Pending |
| Roles | What Owners, Admins, Managers and Employees can see and do | 🔜 Pending |
| Troubleshooting | Fixes for common problems | 🔜 Pending |
| FAQ and glossary | Quick answers and plain-English definitions | 🔜 Pending |

## Generating this guide (for maintainers)

Run these in Claude Code from the repository root, once the configuration is approved:

```
/docs:discover --list      # list the app's modules
/docs:plan                 # build docs/user-guide/plan.yml
/docs:execute              # generate the pages and screenshots
/docs:flow "<task>"        # write one step-by-step guide
/docs:update --base main   # refresh pages after code changes
```

Login details for the documentation accounts go in `docs/user-guide/.auth`, which git ignores.
Never commit it.

---

*Generated with [aidocs-cli](https://github.com/binarcode/aidocs-cli). Set up 2026-12-14.*
