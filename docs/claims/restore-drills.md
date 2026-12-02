# Restore drills — the testing site's database

**Why this file exists.** `docs/deployment-infrastructure.md` §5 item 4 asks for a restore drill every quarter, because
a backup never test-restored is not a verified backup. Until `M258` nothing said when the next one was due
(`R-38ba2f94`). `scripts/restore-drill.php` dates it from the table below, and `scripts/preflight.php` runs that at every
session start: it warns ahead of the due date, and never blocks.

**How a drill is run and logged.**
- **The user runs it on the box**, step by step in chat, guided by the session whose preflight warned. The procedure is
  the restore block of the runbook's first-boot backup step (§8.2 step 12): the newest dump goes into a scratch
  database, never the live one, and its row counts are compared with the live tables.
- **That session adds one row below and pushes it to `main`** as one commit that touches only this file.
  `docs/claims/**` runs no CI and no deploy, so a drill is recorded the day it runs, never at a merge point.
- **Date** is the day the drill ran, written `YYYY-MM-DD`. **Result** starts with `Passed` or `Failed`.
- **Only a passed drill dates the next one.** A failed drill keeps the warning up until a drill passes, and it is filed
  as a row the moment it is found.
- BHW Connect's own drill belongs to its owner (`D210`) and is not logged here.

| Date | Database | Restored from | Result | Record |
|---|---|---|---|---|
| 2026-11-09 | `meridian` | The nightly task's first run, `deploy-20261109-050547.dump`, into the scratch database `meridian_restoretest` on the same instance, not a fresh one | Passed — 70 of 70 tables, `pg_restore --no-owner` exit 0 with no messages; the scratch database dropped after | `M216` |
