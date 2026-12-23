# Deployment & Infrastructure Doc

**Project:** Form-Builder SaaS (`dev_formbuilder_app`)
**Status:** Draft v2.0 — operationalizes **`docs/adr/0005-hosting-self-hosted-windows-server.md`** (self-hosted on Windows Server 2016), which **supersedes ADR-0003** (Laravel Cloud). This document fills in the platform-specific operational detail: environments, the git-driven deploy pipeline, secrets, the self-managed Postgres backup/DR runbook, queue/worker supervision, and the Windows service topology. It also operationalizes `docs/non-functional-requirements.md` §2/§8's availability & durability targets — now self-managed.

---

## 1. What's Already Decided (not repeated in full)

Per **ADR-0005**, production runs on the owner's **Windows Server 2016**: a **web server** — ADR-0005 decided **nginx**, and the testing site behind `iconnect.com.de` runs **Apache 2.4 with `mod_proxy_fcgi`** under `D46` (§8.3) — → PHP 8.4 FastCGI, **self-managed PostgreSQL for Windows** (a dedicated instance per site; the testing site runs PostgreSQL 15, §8 step 2), **no Redis** (ADR-0007 moved the queue to the `database` driver and cache and sessions use it too, so ADR-0005's Memurai is not installed — it returns only with Redis + Horizon), exactly one `queue:work` worker as a Windows service, the scheduler via Windows Task Scheduler, TLS by **ACME** (win-acme on an nginx host, Apache's own `mod_md` on the testing site — §8 step 8), and **git-driven deploys through a self-hosted GitHub Actions runner**. ⚠️ **This sentence listed "Horizon/Reverb as Windows services" until Increment M46 (2026-08-29): neither is built.** Horizon was declined by ADR-0007 §D1 in favour of a plain worker; Reverb is Track B and ships no artisan command in this tree, so a service pointing at it cannot start. ⚠️ **And it said "TLS via win-acme" without qualification until `M100` (2026-09-19), which is the web-server half of the same defect.** Docker Compose remains the source of truth for local-dev/CI parity regardless of the production host; the CI pipeline stages are in `docs/testing-strategy.md` §6.

**No open hosting due-diligence item.** Because Postgres is now self-managed, Row-Level Security and PostGIS are **guaranteed** available — but the PostGIS binaries must be installed **before the first migrate**, because a migration already runs `CREATE EXTENSION postgis` (§8 step 2) — and the ADR-0003 "confirm the managed platform supports RLS/PostGIS" question is eliminated, not deferred.

**Honest posture note (ADR-0005).** A single self-hosted box is a single point of failure, and the team owns all ops (patching, backups, TLS, service supervision). The 99.5% Phase-1 uptime target is self-managed; revisit redundancy before committing SLAs to paying customers, and plan a Server-OS upgrade before Windows Server 2016 end-of-support (~Jan 2027).

---

## 2. Environments

| Environment | Purpose | Infrastructure |
|---|---|---|
| **Local development** | Individual dev machines | Docker Compose (Laravel, Postgres, Redis, Mailpit) — the committed parity source. Native PHP + Postgres on Windows/Laragon is an accepted alternative for developers who don't run Docker. |
| **CI** | Automated tests (`docs/testing-strategy.md`) | GitHub-hosted **Linux** runners with PostgreSQL 17 + PostGIS 3.5 and Redis service containers. (Note the Linux-CI vs Windows-prod parity gap, ADR-0005, and a version gap too: the testing site runs PostgreSQL 15, §8 step 2.) |
| **Staging** — **built, and it is the testing site** | Pre-production validation and tester access | **`iconnect.com.de` on the owner's Windows Server 2016, built 2026-09-17 under `D46` as `staging.pitahc.gov.ph` and moved to its own name under `D216`** — one workspace at the root, served by **Apache** (not a second nginx server block), its own **PostgreSQL 15** instance, worker service `meridian-test-worker` and scheduler task, app at `C:\meridian\test-app`. Isolated synthetic/seeded data, never real respondent PII (`docs/data-privacy-gdpr-compliance.md`). §8.3 is its runbook; §8 step 2 says why a separate database on a shared instance is not enough. A second application, BHW Connect, is served at `/bhw-connect` from the same box, with its own service and database (ADR-0024, §8.4). |
| **Production** | Live tenant traffic | **Self-hosted Windows Server 2016**, per ADR-0005. |

**Promotion path**: `main` is the deployable branch. A green CI run on `main` triggers the deploy workflow (self-hosted runner) → production. If a staging site is configured, validate there first and promote to production as a deliberate act, given the blast radius against live tenant data.

---

## 3. CI/CD — the git-driven Deploy Pipeline

CI (test/build) is unchanged (`docs/testing-strategy.md` §6, Linux runners). **Deployment** is a separate workflow (`.github/workflows/deploy.yml`) that runs on the **self-hosted GitHub Actions runner installed on the Windows Server**:

1. **Trigger**: `on: workflow_run` after the **CI** workflow completes **successfully** on `main` (nothing deploys unless every gate is green, or, for a push that changes only BHW Connect, unless every Meridian file it carries is one a green run on `main` already judged: `scripts/ci-scope.php`, since `M284`). `runs-on: self-hosted` — the Windows Server's runner is the only self-hosted one, so the workflow deploys exactly **one** site.
2. **Action**: the workflow invokes **`deploy.ps1`** (committed at the repo root) against the live application directory. Every native step **fails fast**: a non-zero exit stops the script and turns the run red. It first refuses a host where the worker service named by `MERIDIAN_WORKER_SERVICE` (default `meridian-worker`) is not installed, or where `<app path>\.deploy-stage` exists but is not its own git worktree, then:
   - `git fetch`, then `-Ref`, which defaults to `origin/<branch>` (`main`), resolved to one commit — and **nothing more** when that commit is already live, the site is up and `storage\framework\deployed-sha` names it, so a CI run that changed nothing opens no window,
   - **and no window either when every path changed since the deployed commit is one the site does not load** — `docs/`, `tests/`, `scripts/`, `.github/` and the four top-level markdown files — in which case the checkout is fast-forwarded, `storage\framework\deployed-sha` is rewritten, and the site is never taken down. This is what stops an increment's close-out push, which regenerates `docs/pipeline.md`, from interrupting testers to ship a markdown file. It denies by default: one unrecognised path, one unreadable diff, a live build that is missing or a checkout that is not where `deployed-sha` says, and the full deploy runs. `tests/Feature/Deploy/DeploySkipAllowlistTest.php` pins the list's shape from both sides,
   - **with the site still up**, `git worktree prune` and that commit checked out into `<app path>\.deploy-stage` (created on the first run, inside the tree), the live `.env` copied in because the build reads `ASSET_URL` (and read `VITE_APP_NAME` until `M252` took the name from the page data), and there `composer install --no-dev --optimize-autoloader`,
   - `npm ci` + design-system deps + `npm run ds:tokens` + `npm run build` (compiled assets), still in the stage, so live traffic keeps the old `vendor\` and `public\build`; then a half-done swap left by an earlier run is moved back and stale `.prev` copies are deleted,
   - `php artisan down --render=deploy-window` (the maintenance window — see §3.1; the page is prerendered, so a browser gets it without PHP loading `vendor\`, and since M99 `public/maintenance-guard.php` answers the requests the framework's stub hands onwards — anything expecting JSON, and Inertia visits — above the autoloader, because those used to fall through and boot the framework mid-swap), then `git reset --hard` to the commit and the renames: live `vendor\` and `public\build` aside to `.prev` and the staged ones in, each retried for about ten seconds while a process holds a file open inside, and — **once the site is down and before anything is replaced — the data guard (M176, `R-a11cc78a`, `D137`):** `php artisan deploy:backup` (a custom-format `pg_dump` with the privileged connection, the password in the child's environment only, into `MERIDIAN_DEPLOY_BACKUP_DIR`, default `storage\app\deploy-backups` in the live checkout, keeping its newest 10) and `php artisan deploy:census --write=…` (every base table's row count). If either fails nothing has changed yet: the site is brought back **up on the old code** and the run stops red with *"Refused to migrate"*,
   - the old `bootstrap\cache` config, services, packages, routes and events caches deleted and `php artisan package:discover`, then `php artisan migrate --force` (backward-compatible / additive-first migrations, so old code tolerates the new schema), then `php artisan psgc:sync` (M186, `R-70c7673a`, `D131`: the committed Philippine places in `database/data/psgc/` copied into `psgc_places` — places added and corrected, none ever deleted, a quarter older than the one loaded refused — BEFORE the count, so the count measures it too; a release older than the command skips it with a warning, and ⚠️ a changed `deploy.ps1` runs one deploy late, so the first copy on the testing server is the deploy after M186's), then `php artisan deploy:census --compare=…`: **a table holding fewer rows than before the migration, or gone, fails the window and the site is LEFT DOWN on purpose** (`D144`), the backup's path printed above it in the run's log — restore from it (§5) before bringing the site up (the tables that empty themselves by design, such as `jobs` and `sessions`, are listed with their reasons in `config/deploy.php`),
   - `php artisan releases:sync` (M181, `R-c7247dbf`, `D125` C): the committed What's new notes (`database/data/releases.json`) copied into the central `releases` table — a new release added, a corrected note taken, nothing ever deleted, and the date a release went live stamped by the first copy and never rewritten. After the row comparison, so that measures the migration alone; inside the window, so a malformed notes file leaves the site down like any failed step. A release older than the command (a `-Ref` rollback to it) skips it with a warning. ⚠️ A changed `deploy.ps1` runs one deploy late, so the first copy on the testing server is the deploy after M181's,
   - `php artisan config:cache route:cache view:cache event:cache`,
   - `php artisan queue:restart`, **last inside the window** — the graceful signal for a plain `queue:work` worker, which finishes its current job and exits so NSSM relaunches it on the new code. There is no `Restart-Service`: Windows PHP has no `pcntl`, so a service stop kills the job in flight. ⛔ **A failure anywhere inside the window leaves the site DOWN on purpose** — the script warns, skips `up` and exits red, because new code over an unmigrated schema is worse than a maintenance page; fix the cause and re-run (the re-run moves a half-done swap back first), or roll back (item 3). ⚠️ **A change to `deploy.ps1` itself takes effect one deploy late**: the runner starts the copy already on disk, and PowerShell reads a script whole before running it, so the script's own `git reset` cannot swap the body that is running. *(Until M95 this bullet described a `horizon:terminate` call and a Horizon/Reverb restart loop; neither ever ran — ADR-0007 §D1, and Increment M46 for Reverb.)*
   - `php artisan up`, only when every step inside the window succeeded, and the commit recorded in `storage\framework\deployed-sha` — then, if the worker service is **Stopped**, it is started (also on a run with nothing to deploy). That is a Stopped-only guard: NSSM reports a crash-looping worker as Paused, which it cannot see. Last, warnings only: the old `vendor\` moves into the stage so the next `composer install` is incremental, and `public\build.prev` and the stage's `.env` copy are deleted.
3. **Rollback**: `deploy.ps1 -AppPath <app path> -Ref <previous-good-sha>` (stages, swaps and re-caches that commit like any other deploy). A bare `git reset --hard <sha>` followed by a re-run does **not** roll back, because the script's own reset returns to `origin/main`; and the next green CI run on `main` redeploys `main`, so revert the bad commit there as well. Because migrations are additive-first, a code rollback does not require a down-migration in the incident hot path; a schema reversal, if ever needed, is a separate deliberate step.

### 3.1 On zero-downtime (an honest limitation)
Single-box Windows self-hosting has **no managed zero-downtime deploy**. `deploy.ps1` builds each release in `.deploy-stage` while the site stays up, then uses a short `artisan down`/`up` window around the code reset, two directory renames, `package:discover`, migrate and the caches (**measured at 7.9 seconds** on the Windows testing server on 2026-09-17, in that site's first automatic deploy: `artisan down` at 22:50:09.57Z, `artisan up` returning at 22:50:17.48Z, with nothing to migrate and no refused directory move. The whole run took 4 min 43 s, so the build and the npm install sat outside the window where they belong. A run with migrations to apply, or one whose renames are refused while a handle is open, is longer). A junction-swapped release directory does not rescue this on either web server: nginx for Windows does not resolve `$realpath_root`, Apache needs the `ProxyFCGISetEnvIf` form in §8.3 for the same class of reason, and a long-lived php-cgi keeps a junction's old target in its realpath cache. True zero-downtime (atomic release-swap, opcache priming) is a future enhancement — or a reason to move to Forge+VPS / Laravel Cloud (ADR-0005 revisit triggers) — not something a single Windows box provides out of the box.

### 3.2 The Philippine places, once a quarter (M186, `R-70c7673a`, `D131`)
The built-in Philippine places (`psgc_places`, data-dictionary §41) come from the Philippine Statistics Authority's **PSGC Publication Datafile**, which the PSA publishes each quarter at https://psa.gov.ph/classification/psgc. The site sits behind a bot check that refuses scripts — and the Internet Archive's Save Page Now too (520 on every psa.gov.ph address, measured 2026-10-26) — so the workbook is downloaded **in a browser**, saved as it came (never re-saved from Excel); a phone hotspot usually gets past a check that refuses the office network. Then, on a development checkout — never on the server:

1. `php artisan psgc:build <the downloaded .xlsx> --publication=2026Q4 --released=<the day the PSA released it>` — the quarter as `YYYYQn`. It reads the sheet named `PSGC` (its columns found by their headers, wherever the table starts), finds every place's parent from its code, and writes `database/data/psgc/places.csv` and `manifest.json` (which credits the PSA and holds the file's SHA-256 and each level's count).
2. It refuses to write unless the workbook's count at each of the PSA's levels (regions, provinces, cities, municipalities, barangays) equals the PSA's own summary sheet: **exit 1** names a count that differs; **exit 2** means the summary sheet could not be read at all — type the totals from the PSA's summary page with `--expect=regions=18,provinces=82,cities=149,municipalities=1493,barangays=42010` (the 3Q 2026 figures, from that page) and run it again. A level code it does not know (the PSA adds one) is refused by name: teach `App\Services\Psgc\PsgcTiers` what it is before anything is written. A place with **no** level is placed only when its code is a province's (the special geographic area and the City of Isabela's special province code, `D166`); any other is refused by name. **Read what it prints before committing:** every footnote row it skipped (*Not a place, skipped: …*) and every footnote mark it took off a name (*Footnote mark a/ taken off …* — 3Q 2026 marked the City of Lucena) — a new quarter's footnote is read there first.
3. Commit the two files in a pull request; the deploy after it merges copies them in (`psgc:sync`, §3). Forms already published keep their quarter; each one picks up the new places when it is next published.

---

## 4. Secrets Management
- **Environment secrets** (DB credentials, Stripe keys, the OCR-provider key, mail credentials, `APP_KEY`) live in the server's **`.env` file on the Windows Server**, git-ignored — created and maintained on the server by hand, never committed. `deploy.ps1` never overwrites `.env`. On the testing server the OCR key (`OCR_GOOGLE_VISION_KEY`) is a key of its own, restricted to the Cloud Vision API, in a Google Cloud project with billing on, and a monthly budget on it, `OCR Vision monthly`, emails the billing admins at 50%, 90% and 100% of its amount (set by the user, `M283`, 2026-12-15; an alert only, no spend cap); the laptop keeps a separate key (`M135`, 2026-10-05).
- **Committed-secret prevention**: `gitleaks` runs in CI (stage 1) as a backstop against a credential ever reaching the repository.
- **Per-tenant secrets** (webhook signing secrets) are application data — encrypted in the database (Laravel encrypted cast, `docs/data-dictionary.md` §14), a distinct concern from the server `.env`.
- **Rotation**: server secrets rotated annually at minimum and immediately on suspected compromise (a manual runbook step; no automated rotation in Phase 1).

### 4.1 Third-party OAuth clients that must be registered by hand

Two Google clients exist and they are **not** interchangeable. Registering one set of credentials in both
places is the mistake this section exists to prevent — they have different consent screens, different
scopes and very different blast radii.

| Purpose | `.env` keys | Redirect URI to register | If unset |
|---|---|---|---|
| **First-party sign-in** (J3c2 / ADR-0019) | `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` | `https://<CENTRAL_DOMAIN>/auth/google/callback` | "Continue with Google" does not render and the flow cannot be started — a **supported** state, see the note below |
| **Google Sheets connector** (H16a / ADR-0009) | `GOOGLE_CONNECTOR_CLIENT_ID`, `GOOGLE_CONNECTOR_CLIENT_SECRET` | `https://<CENTRAL_DOMAIN>/oauth/google_sheets/callback` | the connector cannot be connected; the consent screen refuses |

⚠️ **"Unconfigured" closes the DOOR, not all three routes, and an earlier draft of this table said
otherwise.** Only `GET /auth/google/redirect` consults `GoogleSignInGate` and 404s. The callback and the
completion hop stay **registered and reachable**, and answer the same closed `?google=failed` bounce every
other refusal produces — the callback because its `state` cannot verify, the completion hop because its
handoff matches no row. That is harmless (neither can mint a session without a row this deployment never
wrote) but it is not absence, and an operator auditing the surface deserves the true statement rather than
the reassuring one. The distinction was found by an adversarial review after CI was green.

**Sign-in client — the console settings this app cannot detect the absence of.**

- Publish exactly `openid`, `email` and `profile`. Nothing else is requested: a sign-in asking for Drive
  scopes would *be* a connector and would fall under ADR-0009's token-custody rules in full.
- Set the user type to **External** unless every expected user is inside your own Workspace organisation.
- ⚠️ **ONE redirect URI serves every workspace.** Google rejects wildcard redirect URIs for an identity
  client exactly as it does for an API one, which is why the callback lands on the central host and
  carries the workspace inside a signed `state` rather than in a session. Do not attempt to register
  per-tenant subdomains.
- ⚠️ **The URI is DERIVED from `APP_URL`, not configured separately.** Google matches it byte for byte
  between the authorize step and the token exchange, so a third environment variable would be a third
  chance to get it wrong — and wrong only in production, where the host differs from a developer's. If
  `APP_URL` is not the central host with the correct scheme and port, sign-in fails with
  `redirect_uri_mismatch` and nothing else.

**Key rotation, and the one difference from the connector lane.** The sign-in `state` is signed with a key
derived from `APP_KEY` with a domain separator, so an `APP_KEY` rotation invalidates every consent screen
currently open — a **~10-minute** window, and the person simply presses the button again. That is a far
milder consequence than the connector lane's, where §4's `APP_PREVIOUS_KEYS` gap means a rotation would
make stored connector tokens undecryptable (still open, recorded in the threat model §9.8). Nothing about
Google sign-in is stored encrypted, because nothing about it is retained: the flow reads an identity once
and discards the token. `GOOGLE_SIGNIN_STATE_KEY` exists only to rotate that one family independently.

---

## 5. PostgreSQL Backup & Disaster-Recovery Runbook (self-managed)

Operationalizes `docs/non-functional-requirements.md` §2 (RTO 4h / RPO 15min Phase 1) and §8 (continuous WAL + daily snapshot, 30-day retention) — now on the self-managed Windows Postgres:

1. **Daily full backup**: `pg_dump` (custom format) of each database via a **Windows Task Scheduler** job, written to a backup volume and **copied off-box** (a second disk / NAS / offsite target — a backup on the same box is not disaster recovery). On the testing site that job is `scripts/nightly-backup.ps1` (§8.2 step 12, §8.3; `M216`, `D212`). **Besides it, every deploy that migrates takes its own** (M176, §3 step 2): `deploy-<UTC>.dump` in the deploy's backup folder, the newest 10 kept. ✅ **Proven on the testing server at merge point 2 (`D143`, run 39190622862, 2026-10-19)** — the runner (NETWORK SERVICE) ran `pg_dump` and wrote the folder with no rights changed (a 439,736-byte dump; 66 tables counted before `migrate` and held after). **It replaced the user's pre-merge backup block, which is retired (`R-2d921bbe`, `M178`):** a merge point now runs between the user's data census before and after, and reads the backup's path and both counts from each deploy's log. The nightly task (§8.3) stays. To restore after the guard leaves the site down: `pg_restore --clean --if-exists --no-owner --dbname=<db> <the dump>` as the privileged role, then `php artisan up`. Set `MERIDIAN_PG_DUMP` when `pg_dump` is not on the runner's `PATH` (otherwise the newest `C:\Program Files\PostgreSQL\<n>\bin\pg_dump.exe` is used).
2. **Continuous WAL archiving for PITR — production's, not the testing site's (`D212`, `R-139b1662`)**: `archive_mode = on` with an `archive_command` that copies WAL segments to the off-box target, an `archive_timeout` no longer than the RPO, and a **physical base backup** (`pg_basebackup`) for them to replay onto — this gives point-in-time recovery within the retention window and is what makes the 15-min RPO achievable (fully under our control now). ⛔ **A `pg_dump` cannot be that base:** PostgreSQL's manual says such dumps *"do not contain enough information to be used by WAL replay"*. `archive_mode` takes a server restart, and on the testing site's instance that restart would also stop `bhw_connect` (§8.4).
3. **Retention**: 30 days rolling (prune old dumps/WAL in the same scheduled job).
4. **Restore drills**: a full restore to a fresh instance **quarterly** — a backup never test-restored is not a verified backup. **On the testing site (`M258`, `R-38ba2f94`):**
   - Each drill is logged in `docs/claims/restore-drills.md`: its date, the database, what it was restored from, and the result.
   - `scripts/restore-drill.php` dates the next drill from the newest passed one, and `scripts/preflight.php` runs it at every session start. It warns ahead of the due date and never blocks.
   - **The user runs it on the box**, step by step in chat, guided by the session that saw the warning. The procedure is §8.2 step 12's restore block. That session then logs the result on the trunk.
   - A failed drill does not reset the clock. It is a finding, filed as a row at once (item 6).
   - If no session runs, nothing reminds anyone.
5. **Incident procedure** (skeleton; full runbook is Doc #23): declare → assess scope → restore from the latest clean dump, which loses whatever came after it, or, where item 2 runs, from the latest physical base backup + replay WAL to the target PITR point → verify integrity against the audit trail (`docs/audit-compliance-logging-spec.md`) → post-incident review.
6. **RTO/RPO ownership**: if a drill shows the achievable RTO/RPO misses the NFR targets, that's a finding to feed back into the NFR doc or this runbook — not a silent gap. **The testing site's answer (`D212`):** it runs items 1, 3 and 4 and not item 2, so it can lose up to a day of data, not fifteen minutes. Production owes the NFR's numbers (`R-139b1662`).

---

## 6. Queue & Worker Supervision (Windows services)

> **Revised by [ADR-0007](adr/0007-async-execution-substrate.md) (2026-07-21).** The queue runs on the **`database` driver over PostgreSQL**, not Redis/Memurai, and is drained by a plain **`queue:work`** process, not Horizon (ADR-0005's queue rows are superseded in part). Nothing in this section is provisioned on the box today.

- **Queue names — now binding on code, not just prose.** The six names are `submissions` and `webhooks` highest (user-facing / near-real-time); `mail` (transactional email — a person is waiting on an invite/reset, H3); `exports` and `ocr-processing` medium (a pending state is shown); `scheduled-maintenance` (usage rollups, retention purges) lowest. Per **ADR-0007 §D6** every job MUST declare `$queue` from this set, `default` is only the un-annotated fallback, and priority is expressed as the `--queue=` ordering string in the `queue:work` invocation until a supervisor with real per-queue weighting exists. *(Before ADR-0007 this catalog was documented as binding while `onQueue(` had zero hits repo-wide.)*
- **Process supervision**: `php artisan queue:work --queue=submissions,webhooks,mail,exports,ocr-processing,scheduled-maintenance` as **one** Windows service via NSSM, relaunched whenever it exits (§8 step 6). Scaling is **manual**, and on Windows it means **a bigger box, not more worker processes**: PHP there has no `pcntl`, so `--timeout` cannot stop a hung job, and a second process would run that job again once `retry_after` passes. There is no managed autoscaling; capacity is a deliberate operational choice, and a scale-out need is one of ADR-0005's revisit triggers *and* ADR-0007 §D1's trigger for adopting Redis + Horizon.
- **Per-tenant fairness** (closes `docs/architecture/technical-architecture.md` Risk R6, **now RESOLVED**): jobs are tagged with `tenant_id` (required on every job payload, ADR-0002 §D3, asserted at runtime by ADR-0007 §D2); the per-tenant job-rate ceiling is **`RateLimited` job middleware** keyed `tenant:{id}:queue:{name}` (**ADR-0007 §D9**), counting job executions started per tenant per queue per minute, so one tenant's bulk OCR/export burst is *deferred* rather than rejected and cannot starve other tenants' queued work. Ceilings live in `config/queue-fairness.php` and are **unvalidated planning assumptions** until real traffic exists.
- **Not provisioned by the script.** `deploy.ps1` creates no worker service — §8 step 6 installs it by hand. The script refuses a host where the service named by `MERIDIAN_WORKER_SERVICE` (default `meridian-worker`) is missing, signals `queue:restart` last inside its maintenance window, and starts the service after `up` if it is Stopped (§3).

---

## 7. Object Storage
- **Backing store**: **local disk** on the Windows Server initially (a dedicated data volume), addressed through Laravel's filesystem/`attachments` abstraction so an S3-compatible target (MinIO on the box, or external S3) is a config-only swap later — no code change.
- **Layout**: `tenants/{tenant_id}/{category}/...` where `{category}` mirrors `docs/data-dictionary.md` §10's `AttachmentKind` values — a predictable, auditable layout that makes per-tenant storage accounting (`usage_counters.storage_bytes`) a prefix query.
- **Lifecycle**: `export_artifact` objects auto-deleted **7 days** after generation (a convenience download, not a durable record); every other kind persists per the ordinary retention rules. On local disk this is a scheduled cleanup task; on S3 it's a bucket lifecycle rule.

---

## 8. Windows Server Setup Runbook (one-time topology)

The concrete pieces to stand one site up (companion to `deploy.ps1`). Each step says what a piece is and how to configure it; **§8.2 says in what order to bring them up the first time — follow that order, not this list's.** The examples name the testing site: app path `C:\meridian\test-app`, worker service `meridian-test-worker`.

1. **PHP 8.4** x64, the Non Thread Safe build (it ships `php-cgi.exe`) — install the VC++ 2015–2022 runtime first. In `php.ini` enable `pdo_pgsql`, `zip`, `mbstring`, `openssl`, `fileinfo`, `curl` and `intl`, plus `zend_extension=opcache`, then confirm with `php -m` that `dom`, `xmlreader`, `libxml`, `iconv`, `ctype`, `filter` and `tokenizer` are listed as well. **Not `redis`** — cache, queue and sessions all use the `database` driver and no code calls Redis — ⛔ **And never `gd` in `php.ini`:** with `opcache.enable=1` it took the testing site down on 2026-10-12 the moment php-cgi restarted — every page a PHP fatal in Carbon (*CarbonPeriod::getIterator(): Generator must be compatible with DatePeriod::getIterator()*), cured by restoring the file. Only the OCR worker uses `gd` (the ink in a printed box, `D113`, `M160`), so it gets it on its own command line (step 6), and the reading job raises its own `memory_limit` to 512M while it measures; without `gd` the job reads on and missed ticks stay blank for the reviewer. Production values: `display_errors=Off`, `opcache.enable=1`, `upload_max_filesize=25M` and `post_max_size=30M`; the stock 2M/8M rejects every attachment over 2 MB, while `config/attachments.php` allows 25 MB. Leave `memory_limit` at its 128M default unless you also change step 6's `--memory`. ⚠️ Windows PHP has no `pcntl`; step 6 says why that matters.
2. **PostgreSQL 15 for Windows (EDB), as a dedicated instance for this site**, plus **PostGIS 3.5** from Stack Builder (Spatial Extensions), or the newest 3.x Stack Builder offers for 15. Dev and CI run PostgreSQL 17 with PostGIS 3.5; the testing site runs 15 because EDB tests its 17 installer only on Windows Server 2019 and 2022, and its 15 installer on 2016 (the user's choice, recorded in `docs/claims/decisions.md`).
   - **Dedicated** means its own Windows service, port and data directory, shared with no other site. The role names `meridian_auth` and `meridian_superadmin` are cluster-wide and hard-coded in their migrations, so on a shared instance the first site to migrate would fix their passwords for every database — and §8.2's privileged login is the instance's superuser, which reaches every database on it. A later production site gets its own instance. ⚠️ **Amended by ADR-0024 (`D173`):** on the testing site this instance also holds `bhw_connect`, BHW Connect's database, whose roles collide with none of Meridian's; §8.4 says how the two are kept apart (CONNECT revoked from PUBLIC on both, separate roles and dumps). It is another application on the same box, not a second Meridian site, so the reasons above do not reach it.
   - Bind it to this box only: `listen_addresses = 'localhost'` in `postgresql.conf`, only `127.0.0.1/32` and `::1/128` in `pg_hba.conf`, and no firewall rule for its port.
   - A migration runs `CREATE EXTENSION IF NOT EXISTS postgis` over the privileged connection, and it fails without the PostGIS binaries.
   - As the installer superuser: `CREATE ROLE meridian_app LOGIN PASSWORD '<new password>' NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE;` then `CREATE DATABASE meridian OWNER meridian_app;`, then `ALTER DATABASE meridian SET timezone TO 'UTC';`. ⛔ **`meridian_app` must own the database.** From PostgreSQL 15 a non-owner has no `CREATE` on schema `public`, so the first `CREATE TABLE` would fail, and FORCE row-level security relies on the app role owning every table (ADR-0013's trigger function needs the same privilege).
   - **Do not create `meridian_auth` or `meridian_superadmin` yourself, and never rename them.** The migrations create them with the passwords `.env` holds at the first migrate, then grant to the usernames `.env` names.
   - ⚠️ **The `ALTER DATABASE … SET timezone` above is belt-and-braces, not the guard.** The guard is `'timezone' => 'UTC'` on all four connections in `config/database.php`, which makes each session set its own zone. The `ALTER` is worth running anyway, for `psql` and for `pg_dump`/restore work done by hand — but it survives a restore only with `--create`, and a fresh `initdb` takes this box's zone (Asia/Manila here), which is how every PHP-bound timestamp landed eight hours early on the testing server until `M98`. If you are rebuilding a database that already holds data written under a non-UTC session, the skew is per COLUMN, not per row: values written by SQL `now()` are correct and values bound from PHP are not, and both kinds appear in one row — so never repair it with a blanket interval shift.
   - RLS does **not** apply to superusers, so the app must NOT connect as one — this is a hard requirement for the tenancy/RLS work (Increment A). Backups come later: §8.2 step 12 sets up §5 item 1, and `archive_mode`/`archive_command` (§5 item 2) are production's (`R-139b1662`).
3. **Redis / Memurai — not required.** *(ADR-0007 moved the queue to the `database` driver, and cache and sessions use it too, so nothing on this box needs a Redis server or the `redis` extension. Memurai returns only if ADR-0007 §D1's trigger brings Redis + Horizon.)*
4. **The web server** — **two arms, and the testing site uses the second.**
   - **nginx for Windows** (ADR-0005's decision, and what a wildcard-subdomain production host should use) —
     server block: `root` → the app's `public/`; `try_files $uri $uri/ /index.php?$query_string`; a PHP
     `location` with `fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;` and
     `include fastcgi_params;` that passes to step 5's `upstream` (the shape of `docker/nginx/default.conf`);
     run nginx as a Windows service via **NSSM**. *(A WebSocket `location` proxying to Reverb was listed here
     until Increment M46 (2026-08-29) measured that no Reverb service exists to proxy to — it returns with
     the stack, Track B.)*
   - **Apache 2.4 with `mod_proxy_fcgi`** — what the testing site actually runs, already on the box when
     `D46` chose it. ⛔ **The vhost MUST carry
     `ProxyFCGISetEnvIf "true" SCRIPT_FILENAME "%{DOCUMENT_ROOT}%{reqenv:SCRIPT_NAME}"`.** On Windows a
     balancer handler hands `php-cgi` a path whose drive prefix has been stripped to a bare leading slash, and
     every PHP request then answers *"No input file specified"* — a 404 for the whole site. Switching to a
     direct `fcgi://` handler does not avoid it. Full vhost shape, the setup lock and the certificate
     arrangement are in **§8.3**.
   Step 8 adds TLS, the host name and the body-size limit.
5. **php-cgi FastCGI backend** — two or more `php-cgi.exe` instances as NSSM services, **each on its own port** (`php-cgi.exe -b 127.0.0.1:9000`, `-b 127.0.0.1:9001`, …), listed as `server` lines in an nginx `upstream` block that `fastcgi_pass` names. One instance serves one request at a time, and two cannot share a port. In each service's environment set `PHP_FCGI_MAX_REQUESTS=0` (`nssm set <service> AppEnvironmentExtra PHP_FCGI_MAX_REQUESTS=0`): php-cgi otherwise exits after 500 requests, which testers see as intermittent 502s while NSSM restarts it. *If php-cgi supervision proves fragile under load, switch to **IIS + the PHP FastCGI module** — the documented fallback (ADR-0005).*
6. **Queue worker** — exactly **one** `php artisan queue:work` process (with the §6 `--queue=` ordering; **not** Horizon, per ADR-0007 §D1) as an NSSM Windows service, **installed but left Stopped** until §8.2's priming deploy starts it:
   `nssm install meridian-test-worker C:\php\php.exe -d extension=gd artisan queue:work --queue=submissions,webhooks,mail,exports,ocr-processing,scheduled-maintenance --sleep=3 --max-time=3600 --memory=112` (`-d extension=gd` is the OCR ink reader's — here, never in `php.ini`, step 1; on the testing site it was added 2026-10-12 with `nssm set … AppParameters`, and a deploy keeps it), then `nssm set meridian-test-worker AppDirectory C:\meridian\test-app`. `nssm install` does not start the service, but its start type is automatic, so do not reboot before the priming deploy. Leave `AppExit` at its `Restart` default: `--max-time` and `queue:restart` both end the process cleanly, and NSSM relaunching it is how new code loads. `--memory=112` sits below the 128M `memory_limit`, as the compose worker's does, so the graceful recycle fires before PHP's hard limit. Do **not** start it by hand: the worker reads the database cache at boot, and that table does not exist before the first migrate.
   ⚠️ **One process, never more.** Windows PHP has no `pcntl`, so `--timeout` can never stop a hung job; a second process would take the same job again once `DB_QUEUE_RETRY_AFTER` (120 s) passes and run it twice.
   The service name is per site. Set the machine environment variable `MERIDIAN_WORKER_SERVICE` to it (`setx /M MERIDIAN_WORKER_SERVICE meridian-test-worker`), because `deploy.ps1` reads the name from there and otherwise looks for `meridian-worker`. **`deploy.ps1` still does not create this worker service**: it refuses to deploy onto a host where the named service is not installed, runs `php artisan queue:restart` last inside its maintenance window, and starts the service after `up` if it is Stopped (§3). Mail, the upload scan that makes an attached file openable, and every scheduled sweep run only while this worker does.
   ⛔ **Correction (Increment M46, 2026-08-29) — this step previously also prescribed `php artisan reverb:start` as a second NSSM service, and that command does not exist.** Measured on this tree: `laravel/reverb` is absent from `composer.json`, `reverb` appears in no `artisan list` output, and `php artisan reverb:start --help` exits **1**. An operator following this runbook would have created a Windows service whose executable fails on every start, and NSSM's auto-restart would have retried it forever. **Reverb is Track B by explicit user decision** — see ADR-0002 §D3's Realtime row, corrected in the same increment. The realtime service returns to this step when the stack does, and not before.
7. **Scheduler** — a Windows Task Scheduler task running `php artisan schedule:run` every minute (Windows has no cron), one per site, registered **after** §8.2's first deploy has migrated: `schtasks /Create /TN meridian-test-scheduler /SC MINUTE /MO 1 /RU SYSTEM /TR "C:\php\php.exe C:\meridian\test-app\artisan schedule:run"`, which runs whether or not anyone is signed in. `routes/console.php` declares **eight** jobs: the failed-job prune (daily 03:10), the usage roll-up (02:40), the draft reaper (03:40), the scheduled-form and webhook-retry sweeps (every 5 minutes), the connector-token refresh (hourly), custom-domain verification (every 15 minutes) and the nightly backup watch (daily 01:00 UTC, §8.2 step 12). All times are UTC. Every entry is a queued job, so nothing happens unless step 6's worker is Running, and none is due while the site is in maintenance mode. `deploy.ps1` provisions no Task Scheduler task; until this one exists, nothing periodic runs. *Never create `app/Console/Kernel.php`*: `Kernel::shouldDiscoverCommands()` is `get_class($this) === __CLASS__`, so any console-kernel subclass silently stops `routes/console.php` loading and every schedule disappears with no error.
8. **DNS and TLS** — **two arms, because the challenge type follows from which ports are open.**
   - **A wildcard host (ADR-0005's production shape).** DNS `A` records for `<CENTRAL_DOMAIN>` and
     `*.<CENTRAL_DOMAIN>` (every workspace is a subdomain), **published last**, per §8.2. Let's Encrypt issues a
     wildcard only through **DNS-01** validation, which needs only a TXT record. Use **win-acme** with the DNS
     plugin for your provider, the **PEM-files store** (nginx cannot read the Windows certificate store) and a
     script installation that reloads nginx — for example `wacs.exe --source manual --host
     <CENTRAL_DOMAIN>,*.<CENTRAL_DOMAIN> --validationmode dns-01 --validation <plugin> --store pemfiles
     --pemfilespath C:\nginx\certs --installation script --script <nginx reload script>`; check the argument
     names against `wacs.exe --help` for the version you install. win-acme registers its own renewal task.
     Terminate TLS at nginx: `listen 443 ssl;`, `ssl_certificate` and `ssl_certificate_key` pointing at the files
     it writes, `server_name <CENTRAL_DOMAIN> *.<CENTRAL_DOMAIN>;` and `client_max_body_size 30m;`
     (step 1's `post_max_size`).
   - **A single named host on Apache (the testing site, `D46`/`D49`).** One `A` record, no wildcard, and the
     certificate is issued and renewed by Apache's own **`mod_md`** over **`tls-alpn-01`** on port 443. Under
     `D46` there was no DNS plugin for the zone — DICT ran the name servers for `pitahc.gov.ph` and offered no
     API. Since `D216` the name is `iconnect.com.de`, whose zone is on Cloudflare, which has one, and nothing
     uses it: its record is **DNS only** (the grey cloud). ⛔ **Never switch that record to Proxied** without
     replanning both halves: Cloudflare's proxy would end TLS before the box, so `tls-alpn-01` could not
     validate, and it would put its own address on every request, which the app does not trust (§8.2 step 1).
     **Inbound 80 is closed**, so `http-01` is unavailable. `D49` answered this:
     inbound **443 is open**, measured from outside the agency network, and `tls-alpn-01` is the challenge.
     ⛔ **Do not count a win-acme installation on this box as a working renewal** — its `http-01` could
     never validate through a closed port 80. The directives, the three traps and the **activation task Windows
     requires** are in **§8.3**; read it before touching the certificate.
   **HTTPS is required even for testing**: the form runtime's service worker, which carries offline drafts and
   background sync, registers only in a secure context. **Tenant custom domains are NOT covered by this step and
   are not automated — see §8.1.**
9. **GitHub Actions self-hosted runner** — register against the repo and install as a Windows service (`config.cmd` → run as service), under an account that has Modify on the app path and is allowed to start step 6's service. Confirm both: a refused start turns a good deploy red after `up`. Restart the runner service after setting `MERIDIAN_WORKER_SERVICE`, so its jobs inherit the variable. It executes the deploy workflow (§3). Set the repo **Variables** (Settings → Secrets and variables → Actions → Variables): **`MERIDIAN_APP_PATH`** (e.g. `C:\meridian\test-app`) when you register it, and **`DEPLOY_ENABLED=true` only as the last step of §8.2**. Until `DEPLOY_ENABLED` is `true`, `.github/workflows/deploy.yml` stays dormant (skipped); once it is, every green CI run on `main` runs `deploy.ps1` — a scheduled run included, although a run whose commit is already live opens no maintenance window — and a first migrate against an unfinished `.env` fixes the role passwords permanently. ⛔ **Never approve an unknown contributor's run.** The repository is public through testing (`D48`), a fork's workflows run from its own head and can name `runs-on: self-hosted`, and an approval puts that run's code on this box where the runner's account holds Modify on the app tree. The approval policy is set to `all_external_contributors`, so every user who is neither a member nor an owner waits for the owner — and the owner is the whole control. This sentence was assigned disjunctively by a struck ledger row and carried by neither of its named rows until `M100` wrote it here (`R-ceb66cb8`).
10. **App directory** — install **Git for Windows** (2.31 or later, for `git rev-parse --path-format`), **Composer 2** and **Node.js 24 LTS** (CI's version; Vite needs 20.19 or later), and put them and `php` on the PATH of both your admin account and the runner's service account, because `deploy.ps1` calls `git`, `composer`, `npm` and `php` by bare name. Clone the repository at a fixed path (e.g. `C:\meridian\test-app`) whose `public/` is nginx's root. Grant the php-cgi, worker and runner service accounts Modify on `storage\` and `bootstrap\cache\`, and the runner Modify on the whole tree, which is where `deploy.ps1` builds each release (`.deploy-stage`) and renames `vendor\` and `public\build` in from, so it needs no other directory. Then follow **§8.2**, which creates the server `.env` (§4) and runs `deploy.ps1` once, by hand, to prime the site.

### 8.1 Custom-domain certificates — the manual runbook (H22a / ADR-0012)

A tenant on the Business tier can point its own hostname (`forms.acme.com`) at this box. **Per-domain
certificate issuance is not automated, and until it is, nothing a tenant does can put its hostname into
service.** That is enforced in the application, not by convention: `activated_at` on `domains` can only
be set by the artisan command below, and until it is set the host resolves to no tenant and appears in no
link a respondent receives.

The ordering below is the whole point of choosing a TXT record as the proof of control rather than a
CNAME: the tenant proves ownership **out of band**, we install the certificate, and the tenant repoints
live traffic **last** — so there is no window in which their traffic arrives here and we cannot serve it.

1. **The tenant claims the domain** — on the **`/domains` page** (H22b), or `POST /api/v1/domains` — and
   publishes the TXT record it is shown: `_meridian-challenge.forms.acme.com` →
   `meridian-domain-verification=<token>`. The page shows that record on every state, so a tenant who lost
   it at the registrar can copy it again without a support conversation.
2. **Verification happens on its own** — on demand via the page's **Check DNS** button or
   `POST /api/v1/domains/{domain}/verify`, or within fifteen minutes from `VerifyCustomDomainsJob`. The
   domain reaches `verified`. **It still serves nothing.** An unverified or verified-but-not-activated
   domain is invisible to tenant resolution. The page labels this state **"Awaiting setup"** rather than
   "Verified", and says in words that the next step is ours — so a tenant does not repoint live traffic
   here on the strength of a green tick.
3. **Add the hostname to the web server**, for the app's `public/` root.
   - **nginx:** a `server_name` on the same block that serves tenant subdomains — the application
     distinguishes hosts, nginx does not need to.
   - **Apache (this box):** a `ServerAlias` on the existing vhost, which already carries the
     `ProxyFCGISetEnvIf` line §8 step 4 requires. Do not add a second vhost.
4. **Issue the certificate by hand**, for that hostname only.
   - **nginx / win-acme:** `wacs.exe --target manual --host forms.acme.com --installation iis` (or the
     nginx/script installer this box uses). win-acme registers its own renewal task for it. **The tenant's
     DNS must already point here for the HTTP-01 challenge to succeed** — so in practice steps 3-4 are
     done together with the tenant, in a scheduled window.
   - ⛔ **Apache (this box): `http-01` CANNOT WORK HERE, because inbound 80 is closed.** Add the host to
     `MDomain` as a further member and let `mod_md` take it over `tls-alpn-01` on 443, or obtain it out of
     band and install it as a static pair. Either way **the tenant's DNS must already point here** before the
     challenge can validate, and ⚠️ **a renewal still needs §8.3's activation task to be served**, so
     do not treat issuance as the end of the job.
5. **Reload the web server** and confirm the certificate serves: `curl -sSI https://forms.acme.com/` .
6. **Only now, activate:** `php artisan domains:activate forms.acme.com`. The command refuses a domain
   that is not verified, and prints the TXT record still needed if so. `--deactivate` takes a host back
   out of service without losing its verification, so re-activating later needs no new DNS record.
   **If this is the tenant's first live custom domain the command also makes it primary**, so respondent
   links move to it without the tenant having to choose between one host and none; a second activation
   leaves the existing primary alone, because repointing outstanding links is the tenant's call to make on
   `/domains` (H22b).
7. **Removing a domain**: `php artisan domains:activate <host> --deactivate` first (routing stops
   immediately, and the primary flag is cleared — `domains_primary_requires_live_chk` requires that, and
   respondent links fall back to the next-oldest live domain or to the tenant's subdomain), then let the
   tenant release it from `/domains` or through the API. Retire the win-acme renewal and the nginx
   `server_name` afterwards, in that order.

**Fail-closed properties worth knowing before you deviate.** A domain whose DNS later lapses keeps
serving — the sweep records the failure but does not withdraw routing, because a transient resolver
outage must not take a paying tenant's forms offline, and the globally-unique `domains.domain` prevents a
new owner of the lapsed name from claiming the row. A domain that has never been activated is unreachable
no matter what nginx is configured to do, because tenant resolution will not match it.

**When Track B automates issuance**, this section is what gets deleted, and ADR-0012's *When to Revisit*
records what else changes with it (the operator gate can become an API action, and an
N-consecutive-failures demotion becomes worth building).

### 8.2 First boot — before anyone signs in

Steps 1–10 say what each piece is. This is the **order** for bringing a new site up the first time, and the order
matters: until sign-up is closed (item 7) anyone who reaches the site can register, and a deploy that runs before
`.env` is finished fixes its mistakes into the database. Run the commands in an elevated Windows PowerShell, in the
app path, over an interactive (RDP) console: the two account commands ask for a password with hidden input, and
refuse to create an account without a console.

1. **Before you install anything.**
   - Choose `<CENTRAL_DOMAIN>` (for example `test.example.com`) at a DNS provider that win-acme has a DNS-01
     plugin for, and get SMTP credentials that work from this server.
   - Allow **outbound** access from the server to:
     - `api.pwnedpasswords.com` over HTTPS. Every password that is set or reset is checked against it; without
       it, each one stalls for about 30 seconds and the breach check is skipped silently.
     - your SMTP host and port;
     - your DNS provider's API and `acme-v02.api.letsencrypt.org` (step 8);
     - `github.com`, `api.github.com`, `codeload.github.com`, `repo.packagist.org` and `registry.npmjs.org`,
       which `deploy.ps1` fetches from on every run, plus the hosts GitHub lists for self-hosted runners;
     - a connector provider's API (Slack, Google, Airtable) only if you configure that connector (§4.1); `vision.googleapis.com` over HTTPS reads scanned forms (OCR) — reachable from the testing server, measured 2026-10-05.
   - The app trusts no proxy. If a proxy or tunnel ever fronts nginx, every guest shares the proxy's address in
     the per-address limits of item 3.

2. **Install steps 1–5 and 8**: PHP, the dedicated PostgreSQL 15 instance with PostGIS and the `meridian_app`
   role and database, nginx, php-cgi and the certificate. DNS-01 needs only the TXT record, so **publish no `A`
   record yet, and keep inbound 80 and 443 closed until step 10.** ⚠️ **On an Apache host renewing through
   `mod_md`/`tls-alpn-01` this ordering is different and matters:** that challenge needs inbound 443 reachable from
   the internet, so the certificate cannot be issued during this step at all. Install the web server here, publish
   the `A` record and open 443 at step 10, and let `mod_md` obtain the certificate on the restart after that —
   §8.3 gives the order. The testing site's first eleven renewal attempts all failed for exactly this reason,
   and the cause was the firewall rather than the configuration.

3. **Clone the app and write `.env`** (step 10). Copy `.env.example` to `.env`, then set:
   - `APP_ENV=production` and `APP_DEBUG=false`. ⛔ **`production` is mandatory on a testing site too.**
     `DatabaseSeeder` calls `DemoSeeder` last, and `DemoSeeder` returns early only in `production`. In any other
     environment a seed creates `admin@meridian.test` as platform super-admin — with the demo password this
     repository's guides publish, and no second factor — plus the demo accounts. The first stranger to sign in
     as it enrols their own authenticator and owns the platform console. The only visible cost of `production`
     is that Settings → About says "production", which is expected.
   - `APP_URL=https://<CENTRAL_DOMAIN>`: the central origin, never a workspace host. `TenantUrl` takes the host
     and scheme of every emailed link from it, and Google sign-in derives its redirect URI from it (§4.1).
   - `CENTRAL_DOMAIN=<host, no port>`. A wrong value 404s `/admin` and every workspace.
   - `SESSION_DOMAIN=null`. ⛔ Keep it. Host-only cookies keep one workspace's session off every other
     workspace's host; widening the domain to fix a sign-in problem exposes every tenant's session to every
     other tenant.
   - `SESSION_SECURE_COOKIE=true`, since HTTPS serves from step 8.
   - `DB_HOST=127.0.0.1`, `DB_PORT=<this instance's port>`, `DB_DATABASE=meridian`, `DB_USERNAME=meridian_app`
     and `DB_PASSWORD=<step 2's password>`.
   - `DB_PRIVILEGED_USERNAME` and `DB_PRIVILEGED_PASSWORD`: this instance's installer superuser (EDB names it
     `postgres`). **It is a permanent runtime secret**, not a migrate-only one: `PlatformRowCounter` uses that
     connection during requests, and so does every seeder.
   - `DB_AUTH_PASSWORD` and `DB_SUPERADMIN_PASSWORD`: new, strong values. Leave `DB_AUTH_USERNAME` and
     `DB_SUPERADMIN_USERNAME` as they are (step 2).
   - ⛔ **Replace every `secret` in the file before the first migrate.** The role migrations create
     `meridian_auth` and `meridian_superadmin` only if they do not exist yet, with whatever password `.env`
     holds at that moment. The published `secret` would become permanent, because a later migrate never
     corrects it; the only repair is `ALTER ROLE meridian_auth PASSWORD '…'` (and the same for
     `meridian_superadmin`), run by hand as the superuser.
   - `MAIL_MAILER=smtp` with a **real** `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`,
     `MAIL_FROM_ADDRESS` and `MAIL_FROM_NAME`. `.env.example` points at `mailpit`, which does not exist here:
     every verification, password-reset and invitation mail would look sent while its job failed into
     `failed_jobs`. With sign-up closed (item 7), an emailed invitation is the **only** way a tester gets an
     account.
   - Leave `QUEUE_CONNECTION`, `CACHE_STORE` and `SESSION_DRIVER` at `database`, and `FILESYSTEM_DISK` at `local`.
   - **On a testing site only** (decision D32): raise `GUEST_MINT_PER_IP` (default 30), `GUEST_SUBMIT_PER_IP`
     (60) and `GUEST_CHALLENGE_PER_IP` (90). They are requests per minute per client address, and a room of
     testers on one network shares one address. `.env.example` ends with them commented out. A production site
     keeps the defaults.
   - `LOG_STACK=daily` and `LOG_LEVEL=info`. `.env.example` carries `single` and `debug`, which suit a
     developer's machine and nothing else: one `laravel.log` that never rotates (Windows has no logrotate and
     nothing here prunes it), filled with every debug line. `daily` writes one file a day and keeps 14
     (`LOG_DAILY_DAYS`, left at its default). The app itself writes no debug line, so `info` loses only the
     framework's. If debug output is ever wanted while testers are on the site, cap the days, not the level
     (`R-6f7cc72f`).
   - Optional: the Google sign-in and connector client ids (§4.1). Left empty, those features are unreachable,
     which is a supported state.

   Then run `composer install --no-dev --optimize-autoloader --no-interaction` and `php artisan key:generate`,
   before anything caches the config.

4. **Install the worker service and leave it Stopped** (step 6), and set `MERIDIAN_WORKER_SERVICE` to its name.

5. **Prime the site by hand**, in the elevated console: `& C:\meridian\test-app\deploy.ps1 -AppPath C:\meridian\test-app`.
   It refuses to start if the worker service is missing. It fetches, installs the Composer and npm dependencies and
   builds the assets in `.deploy-stage`, then opens the maintenance window: it renames the built `vendor\` and
   `public\build` in, runs `migrate --force` (which creates the PostGIS extension and both roles from `.env`),
   copies the Philippine places into `psgc_places` (`psgc:sync`) and the What's new notes into `releases`
   (`releases:sync`), the config, route, view and event caches, and
   `queue:restart`. Only if all of that succeeds does it run `up` and
   start the Stopped worker. Confirm with `nssm status meridian-test-worker` that the service reads `SERVICE_RUNNING`.
   If the run fails inside its window, the site stays down on purpose (§3); either way, fix the cause and run it again.

6. **Seed the catalogs by class, never with a bare `db:seed`.** Run
   `php artisan db:seed --class=RolePermissionSeeder --force`, then the same for `PlatformTemplateSeeder`,
   `PlatformFieldLibrarySeeder` and `PlanSeeder`. They create the roles and permissions, the template gallery,
   the question library and the plan catalog, and naming them means a mistyped `APP_ENV` can never reach
   `DemoSeeder`.

   ⛔ **Never run the tenancy package's `tenants:migrate`, `tenants:migrate-fresh`, `tenants:rollback`,
   `tenants:seed` or `tenants:run`.** `artisan list` shows them because stancl/tenancy registers them, but they
   assume a database per tenant and this app has one shared database, so none of them does here what its name
   says. The operator's commands are `migrate --force`, inside `deploy.ps1`, and the four seeders above;
   `tenants:create` and `tenants:extract` are this app's own.

   Then register the scheduler task (step 7).

7. **Create the first platform operator, while there is still no `A` record.**
   - In the interactive console: `php artisan platform:super-admin <ops-email> --name="<your name>"`, then type
     the password at the two hidden prompts.
   - On the server itself, add a hosts-file entry pointing `<CENTRAL_DOMAIN>` at `127.0.0.1`. Sign in at
     `https://<CENTRAL_DOMAIN>/login`, then go straight to `https://<CENTRAL_DOMAIN>/admin/tenants`: a direct
     sign-in lands on `/dashboard`, which exists only on workspace hosts. The console sends you to
     `/admin/two-factor`; enrol an authenticator app there.
   - ⛔ **Then, immediately, open `/admin/settings` and turn off Open signup** (decision D31: invite-only). It is
     on by default and only an enrolled super-admin can reach the switch, so until it is off anyone who reaches
     the site can register. Invitations do not depend on the switch.

8. **Create the first workspace.** Run `php artisan tenants:create <slug> "<Workspace name>" <owner-email> --plan=<tier>`,
   adding `--owner-name="<name>"` for a new owner, who types a password at the hidden prompts.
   - The owner must be a different address from the operator's: the command refuses a platform super-admin as
     an owner. A plus-address is fine.
   - Choose a tier whose seats cover every tester plus the owner: `starter` (10 seats) or above, **never
     `free`**, which has 2 seats and no offline sync or save-and-resume.
   - The command prints the workspace's sign-in address, `https://<slug>.<CENTRAL_DOMAIN>/login`. Testers always
     use that address, never the central one.

9. **After any later `.env` edit** (the guest limits included), run `php artisan config:cache` and then
   `php artisan queue:restart`. Re-running `deploy.ps1` is NOT enough: when nothing new is deployed it returns before
   its cache step (`M135`). A cached config ignores `.env`, so an edit without both commands changes nothing.

10. **Expose the site.** Publish the `A` record for the site's host name — and `*.<CENTRAL_DOMAIN>` too **only**
    if the site serves workspaces as subdomains. **Open inbound 443.**
    - ✅ **On the testing site this is DONE, and it is what `D49` answered.** Inbound 443 to `121.58.210.237`
      was open, measured from **outside the agency network** on 2026-09-18 and again on 2026-09-19: TLS 1.3
      completes, `/up` and `/login` answer 200. **It must stay open**, because `mod_md` renews over it
      (§8 step 8, §8.3). **Inbound 80 stays closed.**
    - **Since `D216` the site answers on a public address of its own, `121.58.210.233`**, which the network
      team gave `iconnect.com.de` and forwards to the box's 443. `121.58.210.237` stays with `staging.pitahc.gov.ph`,
      which no longer serves Meridian. ⛔ **The forward must carry no source NAT**, as the network team made
      the first one on 2026-09-18: every per-address limit, the login lockout and the audit trail read the
      client address Apache sees.
    - ⛔ **DO NOT remove the on-box `hosts` entries.** `M100` measured it: a TCP connect from the server to
      its own public address `121.58.210.237:443` gets **no connection within 8 seconds**, so **this network
      does not hairpin**. The two entries — `127.0.0.1 com.de` and `127.0.0.1 iconnect.com.de` since `D216`
      (`pitahc.gov.ph` and `staging.pitahc.gov.ph` before it) — are the only route by which the certificate
      check, the `/up` check, `Require local`, BHW's sign-in call and the operator's own browser reach the
      site from the box. Removing them breaks every check they protect.
      *(This was a conditional instruction resting on an unmeasured fact until `R-98682188` was closed on the
      measurement above.)*
    - Testers' devices must resolve the name themselves: on a private office network, check the DNS those
      devices use, because a hosts file cannot hold a wildcard.

11. **Test mail before inviting anyone.** Sign in as the owner at the workspace address, invite a second address
    you control from Members, and confirm that the email arrives and that `php artisan queue:failed` lists
    nothing. Accepting an invitation verifies the address, so testers need no separate verification email, but
    the invitation link exists only in that email. A form's share link answers 404 until the form is published
    **and** its owner turns on guest submissions in Share, which is off by default.

12. **Set up the nightly backup, before there is anything to lose.** `scripts/nightly-backup.ps1` takes the dump with
    `deploy:backup`, copies it to a target off this box and compares SHA-256 on both sides, keeping 30 on each (§5;
    `M216`, `D212`). It covers the database `meridian` only, and BHW Connect has its own (§8.4). As with the
    certificate script (§8.3), the operational copy sits outside the app tree, so a rollback cannot take it away.

    ```powershell
    Copy-Item C:\meridian\test-app\scripts\nightly-backup.ps1 C:\meridian\nightly-backup.ps1 -Force
    $run = '-NoProfile -ExecutionPolicy Bypass -File C:\meridian\nightly-backup.ps1 -OffBoxDir "<target>"'
    $action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument $run
    $trigger = New-ScheduledTaskTrigger -Daily -At '01:30'
    $settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Hours 1)
    Register-ScheduledTask -TaskName 'meridian-test-db-backup' -Action $action -Trigger $trigger -Settings $settings -User 'SYSTEM' -RunLevel Highest
    ```

    - **`<target>` is a folder that already exists, on another physical disk, a NAS or another machine.** The script
      refuses to create it, because a folder made on the wrong disk after a drive went missing would look like a
      working backup. Restrict it to SYSTEM and the operator: it holds every tester's account.
    - ⚠️ **SYSTEM has no identity on another machine, so a share needs a credential saved in SYSTEM's own vault.** On
      the target, make a local account with Change on the share and Modify on the folder. On the box, have a one-shot
      task running as SYSTEM run `cmdkey /add:<target host> /user:<TARGET>\<account> /pass:<password>`, check
      `Test-Path` on the share in the same task, and delete the task at once, because its argument holds the password.
      This ran on the testing site on 2026-11-09 (`M216`). SYSTEM then wrote to the share, read the file back and
      deleted it. If a host refuses the saved credential, run the task as an account with rights on the share instead.
      The host is matched exactly as written, so the credential and `-OffBoxDir` must name it the same way.
    - **Read the task's `LastTaskResult`:** `0` copied and checked · `1` no dump was taken · `2` the dump is on the box
      and the copy failed or did not match · `3` no target is set, so nothing is off the box. Its log is
      `C:\meridian\backups\backup.log`, and the app reads that log every morning (next bullet).
    - **Have a bad night mailed to you (`M268`, `D240`).** At 01:00 UTC, 09:00 on the box, `WatchNightlyBackupJob`
      reads the log's newest `result=` line. It mails one address about anything but a good night within 26 hours: a
      failed copy, no run at all, or a log it cannot read. It mails again every morning until a good night.
      - Put the address in the app's `.env` as `MERIDIAN_BACKUP_ALERT_MAIL=<address>`, then run `php artisan config:cache`
        and `php artisan queue:restart`. A deploy does not apply an `.env` edit.
      - The log's path is the script's own default. Set `MERIDIAN_NIGHTLY_BACKUP_LOG` only if the task passes `-LogFile`.
      - **Prove it:** `php artisan backup:nightly-status` exits 0 after a good night, and
        `php artisan backup:nightly-status --test-mail` sends one alert marked as a test, which must arrive.
      - The job runs on step 6's worker, which must be able to read the log. If it cannot, the morning mail says so.
    - **Prove it before trusting it.** Run the task once, then restore the newest dump into a scratch database, never
      the live one: `pg_restore --no-owner --dbname=meridian_restoretest <the dump>` as the privileged role, and compare
      its row counts with the live tables (§5 item 4).

13. **Turn on automatic deploys, last.** Register the runner (step 9), set `MERIDIAN_APP_PATH`, and only now set
    `DEPLOY_ENABLED=true`. From then on:
    - **Every merge to `main` redeploys this site** once CI is green. The release builds while the site is still
      up, then a short maintenance window swaps it in, and testers mid-session will notice it.
    - **A deploy that fails inside its maintenance window leaves the site down on purpose**, because new code
      over an unmigrated schema is worse than a maintenance page. It shows as a red run of the Deploy workflow,
      and nothing alerts anyone (§9). Fix the cause and re-run `deploy.ps1`, or roll back with
      `deploy.ps1 -AppPath C:\meridian\test-app -Ref <good-sha>` and revert the bad commit on `main` (§3).
    - A change to `deploy.ps1` itself takes effect one deploy late (§3).

### 8.3 The testing site as built — Apache, `mod_md`, and the activation task Windows requires

⚠️ **At the switch to three addresses (`D236`) this layout changes: see §8.5.** Until that switch runs, this
section is what is on the box.

**This is the runbook for the testing site, `iconnect.com.de` since `D216` and `staging.pitahc.gov.ph`
before it (`D46`, `D49`), and until `M100` none of it was written down anywhere in this repository.** It lived as configuration on the box and as chat history, which is why
`§8` described a server that does not exist for four increments. Everything below was read off the box or
measured against it, and the measurement is named wherever one was taken.

**The layout.** One workspace at the root of `iconnect.com.de`, served by
**Apache 2.4.66 (Win64)**, service name **`Apache2.4`**, root `C:\Apache24`, site config
`conf\extra\meridian.conf`. Since `D216`, `CENTRAL_DOMAIN=com.de` and `APP_URL=https://com.de`, and the
workspace's `domains` row reads `iconnect` while its slug stays `staging`. So `iconnect.com.de` is the
workspace, and `com.de`, someone else's website from outside, is the operator console, reached only on the
box through its hosts file. That is `D46`'s arrangement kept, where `CENTRAL_DOMAIN=pitahc.gov.ph` and that
name was the agency website on a different machine — so **no wildcard, no subdomain workspaces, and no
path-prefixed deploy**. ⚠️ Every outbound workspace link takes its host from the `domains` label, never the
slug (`TenantUrl`), so the label and the slug may differ, and on this box they do.
App at `C:\meridian\test-app`, PHP 8.4.27 x64 NTS at `C:\php` (8.4.25 until 2026-10-22, when the box was patched by swapping that folder, every path unchanged) behind `php-cgi-9000`/`9001`, PostgreSQL 15
+ PostGIS, worker `meridian-test-worker`, scheduler `meridian-test-scheduler` (every minute). Nightly database backup `meridian-test-db-backup` (Task Scheduler, SYSTEM, 01:30), rebuilt per §8.2 step 12 on 2026-11-09 (`M216`, `D212`, `D213`). It runs `C:\meridian\nightly-backup.ps1`, a copy of `scripts/nightly-backup.ps1` kept outside the app tree, with `-OffBoxDir "\\192.168.1.119\MeridianBackup$"`. That is a hidden, encrypted share on `D:\MeridianBackup`, the user's always-on office desktop's own hard disk. The task keeps 30 dumps in `C:\meridian\backups\nightly\` and 30 on the share, and SYSTEM reaches the share with a credential saved in its own vault. The first run returned 0, and the copy's SHA-256 matched on both machines. It restored into a scratch database with no messages, and all 70 tables matched the live counts except the sessions that had expired since. The old task's definition is kept in `C:\meridian\meridian-test-db-backup.pre-M216.xml`. Its 14 `staging-*.dump` files stay in that folder: the new script prunes only its own `deploy-*.dump`. ⚠️ The desktop's address comes from DHCP (`backup-target-dhcp`), and a failed copy alerts no one (`R-91237328`).
Main `ErrorLog` is `logs\error_log` — **no extension** — and the vhost writes
`logs\meridian-{access,error}.log`. `openssl.exe` ships at `C:\Apache24\bin\`.

**The certificate directives, as they stand and as they must stay.** In `conf\extra\meridian.conf`:

```apache
MDContactEmail        <operator address>
MDCertificateAgreement accepted
MDCAChallenges        tls-alpn-01
MDPrivateKeys         secp256r1
<MDomain iconnect.com.de>
    MDMembers  manual
    MDRenewMode always
</MDomain>
...
SSLCertificateFile    "C:/Apache24/conf/certs/iconnect.com.de-chain.pem"
SSLCertificateKeyFile "C:/Apache24/conf/certs/iconnect.com.de-key.pem"
```

Until `D216` the `<MDomain>` and the floor's files named `staging.pitahc.gov.ph`. **How the move was made**
is the last subsection of §8.3; repeat it for any later change of name.

⛔ **Four traps govern this arrangement. Three of them take the site down or silently stop renewing, and
each was paid for once already.**

1. ⛔ **`MDPrivateKeys secp256r1` is load-bearing, and its absence cost a day.** The served leaf is
   **EC P-256**; `mod_md`'s default challenge certificate is **RSA**. Apache holds **one certificate slot
   per key type**, and `mod_md`'s `tls-alpn-01` swap replaces **only the RSA slot** — so Let's Encrypt,
   which resolves to ECDSA, is handed the untouched ordinary certificate and answers *"Received
   certificate which is not self-signed."* `mod_md`'s own source comment predicts it: *"we cannot override
   all fallback certificates present, just a single one … Bit of a mess."* The `.secp256r1` filename suffix
   `mod_md` then writes is harmless; it finds its own files.
2. ⛔ **Never pin `MDCertificateFile`/`MDCertificateKeyFile` inside `<MDomain>`.** In httpd 2.4.66
   `get_certificates()` takes the static branch *unconditionally* whenever they are set, and
   `md_reg_renew_at` computes renewal from that static pair — so a certificate `mod_md` renews is **never
   served**, and renewal re-triggers on every check into Let's Encrypt's duplicate-certificate limit.
   Nothing in the module ever clears `md->cert_files`.
3. ⛔ **Keep the vhost `SSLCertificateFile` pair permanently, and never remove it to "let `mod_md` take
   over".** With no certificate in the vhost, `mod_ssl`'s list goes empty, the fallback hook installs a
   self-signed *"Apache Managed Domain Fallback"* certificate and `mod_ssl` sets `service_unavailable`
   (`AH10085`) — **503 on every request, behind a browser trust error, until a human notices.**
   `md_add_cert_files` *appends* `mod_md`'s files after yours (`AH10084` warns and proceeds), so the
   managed certificate still wins and `pks->cert_files` can never be empty at a future restart.
4. ⛔ **ON WINDOWS `mod_md` CAN NEVER ACTIVATE A RENEWED CERTIFICATE BY ITSELF.**
   `md_server_graceful()` is `APR_ENOTIMPL` on WIN32 and **has no caller anywhere in the module**.
   Staged-to-live promotion happens only in `md_reg_load_stagings()`, called from exactly one place,
   `md_post_config_before_ssl()` — **an Apache restart**. A renewed certificate therefore sits in
   `md\staging\<domain>\` for ever while the served one expires.

**The activation task, which is the answer to trap 4.**
`scripts/activate-staged-cert.ps1` in this repository is the source of truth; it is installed on the box at
`C:\meridian\activate-staged-cert.ps1` and registered as the scheduled task **`meridian-certificate-activate`**,
daily at **03:20**, as **SYSTEM** at `runlevel=Highest`, `StartWhenAvailable`, ten-minute limit. Since `D216`
the task's arguments name the domain, `-Domain iconnect.com.de`, so a change of name never depends on which
copy of the script's default is installed.

```powershell
# install/refresh the operational copy from the repository, then re-register if the task is absent
Copy-Item C:\meridian\test-app\scripts\activate-staged-cert.ps1 C:\meridian\activate-staged-cert.ps1 -Force
```

⚠️ **The operational copy deliberately sits OUTSIDE the app directory.** `deploy.ps1` hard-resets the app
checkout, and a rollback with `-Ref <older-sha>` would take the script with it — certificate activation must
not depend on the app tree's state. The repository copy is the source; this is the one place that says so.

It restarts Apache **only** when a certificate is actually staged, **refuses** when `httpd -t` does not
exit 0, and **proves** the activation by re-reading the served certificate rather than trusting the
restart's exit code. Its log is `C:\meridian\certificate-activation.log`.

⛔ **The glob `pubcert*.pem` in that script is load-bearing — do not narrow it to an exact filename.** Its
predecessor, `check-certificate.ps1`, tested `Test-Path "$stage\pubcert.pem"`; with `MDPrivateKeys
secp256r1` in force `mod_md` writes **`pubcert.secp256r1.pem`**, so that arm became unreachable the moment
trap 1's fix landed — **while the daily task still exited 0 and logged success every day.** The fix for one
defect silently disarmed the mitigation for another and every signal stayed green. It is now unregistered,
its definition backed up to `C:\meridian\meridian-certificate-check.task.xml`, and the script parked as
`check-certificate.ps1.superseded`.

**Read the task's `LastTaskResult`, which is the monitoring surface:** `0` nothing staged or activation
proved · `1` unexpected error · `2` a certificate was staged but `httpd -t` failed, so the restart was
refused · `3` Apache restarted but the activation could not be proved — **check the site immediately.**

**What a renewal looks like when it works.** `mod_md` renews at roughly 30 days before expiry. The staged
certificate lands in `md\staging\<domain>\`, the error log records
`AH10059 … activated on next (graceful) server restart`, and the **next 03:20 task run** performs that
restart and logs the new serial and expiry. The old name's leaf (as of 2026-09-19, serial `05F10E…53AE`, valid
**2026-09-18 → 2026-12-17**) stopped mattering when `D216` removed its `<MDomain>`. `iconnect.com.de`'s first
leaf was issued at the move (2026-11-12, serial `05C594…D6E0`, EC P-256 from Let's Encrypt `YE1`, valid until
**2027-02-10**); `mod_md` renews it about 30 days before it expires.

⚠️ **`httpd -t` on this box no longer prints `AH00558`, and that is a change `M102` made rather than a fact
it found.** `httpd.conf` now carries a global `ServerName localhost`, appended with a six-line comment giving
its reason. ⛔ **Do not change that value to this site's own name without a supervised Apache restart** — that
name is the `<MDomain>` above, and `httpd -t` never starts `mod_md`'s watchdog. An Apache reinstall brings it back.

**Recovering a failed renewal by hand.** Delete `md\staging\<domain>\job.json`, `order.json` and
`md\challenges\<domain>\*` so the retry backoff is skipped and the challenge certificate is regenerated
with the right key type, then restart Apache **twice**: the first restart obtains and stages, the second
activates. ⚠️ **Rate limit to respect: five failed validations per account per hostname per hour**, resetting
on the hour. Failed orders issue nothing, so the five-per-week duplicate-certificate limit stays untouched.

✅ **The free diagnostic for a key-type mismatch — reuse it, it needs no CA and burns no rate limit.**
While challenge files exist in `md\challenges\<domain>\`, probe from anywhere:

```
openssl s_client -connect <ip>:443 -servername <domain> -alpn acme-tls/1
openssl s_client -connect <ip>:443 -servername <domain> -alpn acme-tls/1 -sigalgs rsa_pss_rsae_sha256:rsa_pkcs1_sha256
```

**Interleave the two over at least five rounds** — a single pass cannot distinguish a sigalg effect from the
two-second challenge window. If the default run returns the ordinary certificate while the RSA-restricted
run returns `CN=tls-alpn-01-challenge`, the mismatch is proven.

⛔ **`md-status` IS NOT THE CERTIFICATE CHECK AND NO STEP MAY LEAN ON IT.** It is swallowed by
`public/.htaccess`'s front-controller rewrite (`RewriteCond %{REQUEST_FILENAME} !-f` sends it to
`index.php`, and `mod_rewrite` has no handler exemption), so it returns a Laravel page rather than
`mod_md`'s status — measured from outside on 2026-09-19, `/md-status` answers a Laravel **404** carrying
`X-Powered-By: PHP`. ✅ **The activation task's read-back is the check, and it is the design rather than a
stopgap**: `LastTaskResult` plus `C:\meridian\certificate-activation.log` report what Apache is *serving*,
read over the loopback with SNI, which is a stronger fact than `mod_md`'s own opinion of its store.
⚠️ **The Testing Server Checklist is the record of the September 2026 build, and this runbook makes no claim
about what it says** (`R-e6e340c0`, `M251`). It is a claude.ai page
(`claude.ai/code/artifact/f49fc4a0-3b24-4938-b4aa-3230510fe838`, read on 2026-11-23 at version `1794203935-cdf8`)
that no gate can read, and it still names `staging.pitahc.gov.ph`, the address before `D216`; `M251` put a dated
banner at its top saying so and pointing here. Every operator fact about the box belongs in this section, where a
row can be filed against it.
`public/.htaccess` is the **stock Laravel file plus one header** (`X-Content-Type-Options`, `M217`) — routing
unknown paths to the front controller is its purpose, not a defect — and it is **inert in every environment
except this box**, since the local stack is nginx and there is no Apache in CI. A rewrite exemption added there
could not be proved by any gate this repository has, which is the same reason `R-4ff3e848` declined its own
`.htaccess` arm. A response header can be: `scripts/staging-headers-judge.php` reads that one from outside, on
the two static probes, every night. Why that header is there and the other three are not is in `AppSecurityHeaders`.

**The `*:80` vhost, in `conf\extra\httpd-vhosts.conf`.** It answers the site's name with a bare
`Redirect permanent / https://iconnect.com.de/`, and since `M251` (2026-11-25, `R-5e9f620f`) it carries the same
`Header always set X-Robots-Tag "noindex, nofollow, noarchive"` line as the `*:443` vhost, so the 301 itself tells
a crawler not to index it. Measured on the box right after the edit: `http://iconnect.com.de/` answered `301`, the
`https://` location and the header. The file as it was before is
`conf\extra\httpd-vhosts.conf.before-m251.20261125-085402`. `httpd.conf` carries an uncommented `Listen 80`, so
there *is* a listener: the 21-second timeout measured from outside on 2026-09-19 was the agency firewall, not an
absent server. Inbound 80 is still closed and the network does not hairpin, so today only the box itself reaches
this vhost; the line is there for the day the firewall opens. Its `ServerAlias www.iconnect.com.de` is inert:
that name has no DNS record (measured 2026-11-25), and neither the `*:443` vhost nor the certificate covers it.

#### The crawl protection, and which copy is authoritative

⛔ **ONE LINE OF CONFIGURATION ON THIS BOX IS THE ONLY THING KEEPING THIS SITE OUT OF SEARCH RESULTS.**

```apache
Header always set X-Robots-Tag "noindex, nofollow, noarchive"
```

Measured from outside on 2026-09-19, it is served on **every** response — `/`, `/login`, `/up`,
`/robots.txt`, `/favicon.ico`, a hashed build asset and a 404 alike. `public/robots.txt` ships from the
repository with an empty `Disallow:`, which permits everything, and **must stay that way so production is
not blocked**; crawlers do fetch it, Googlebot included.

- **The vhost is authoritative for SERVING the header.** It cannot move into the application, and that is
  measured rather than preferred: `/robots.txt` and `/favicon.ico` are static files Apache serves
  **without invoking PHP at all**, and `/up` is a PHP route outside every group `AppSecurityHeaders` is
  mounted on. All three carry `X-Robots-Tag` and none of them gets a header from that middleware. Moving it
  would lose the header on the one URL crawlers actually fetch.
- **`scripts/staging-headers-judge.php` is authoritative for its SURVIVAL.** It runs from
  `.github/workflows/ci.yml` on the **nightly schedule** and on any **manual re-verification** run,
  probes six paths spanning both mechanisms, and blocks if the header is absent or its directives are
  weakened. Since `M283` it also probes four paths on each of the two names BHW Connect answers (§8.5), each
  proving it is this box by what our configuration puts there, and a name it cannot measure is reported on its
  own without hiding a finding on another. An unreachable box, or a response it cannot attribute to this site, is **exit 2 — not
  measured** — and renders as a warning rather than a red, so an outage and a deleted vhost line are
  never the same signal. ⚠️ **It deliberately does NOT run per-push**: a vhost edit is not a deploy, so
  a push adds nothing but the chance of a pull request going amber because this box happened to be down.
- ⚠️ **Its floor is the Pest control, `tests/Feature/Docs/StagingHeadersJudgeTest.php`, and deliberately
  NOT `docs/gate-baselines.md`.** `scripts/gate-baselines.php`'s metric list is *declared, not derived*,
  and a metric whose pattern is absent writes `NOT FOUND` **and exits 1** — so declaring a `schedule`-only
  gate there would fail every close-out regeneration, which runs from a `push`.
- ✅ **Where the line lives is checked, not recalled** (`M251`). It must sit in each vhost that `httpd -S` says
  answers the site: the `*:443` vhost in `conf\extra\meridian.conf` and the `*:80` vhost in
  `conf\extra\httpd-vhosts.conf`. It must cover the whole vhost, not one `<Location>` inside it. Copies in backup
  files that no `Include` names are reported as inert and never counted. *Checking the configuration*, below, is
  how; both listings of `meridian.conf` in this section are excerpts.

#### HSTS, and why the number is deliberately small

```apache
Header always set Strict-Transport-Security "max-age=300"
```

**`D54` decided this: `max-age=300`, in the vhost, no `includeSubDomains`, no `preload`.** It sits beside
the `X-Robots-Tag` line in the same `*:443` vhost, and it is served on every response because HSTS is
**host**-scoped rather than response-scoped — one response carrying it covers the origin, which is the
property that separates it from the crawl header above and the reason it needed no per-path argument.

⚠️ **THE SHORT `max-age` IS THE WHOLE POINT AND IS NOT A PLACEHOLDER TO BE TIDIED UP LATER.** On this
name HSTS is a promise made to the **browser**, not to us: once sent, a failed certificate
renewal becomes a hard block with **no click-through**, for as long as the `max-age` says. This box's
renewal has already failed eleven times in one day (`D49`) and rests on a scheduled task that has still
never activated a genuinely renewed certificate. Five minutes buys the posture while bounding the blast
radius to five minutes. **A future session that "upgrades" this to `31536000` is trading a five-minute
outage for a year-long one on the exact address the testers use.**

⛔ **`preload` MUST NEVER BE SENT WHILE THIS NAME IS A STAGING HOST.** A preload submission is effectively
irreversible on browser timescales, and it would outlive the testing server itself.

**There IS a plaintext request for it to close, which an earlier record denied.** `httpd.conf` carries an
uncommented `Listen 80` and a `*:80` vhost answers with a `Redirect permanent`, so an internal tester who
types the bare hostname makes exactly the cleartext round-trip HSTS removes. The 21-second timeout measured
from outside on 2026-09-19 was the **agency firewall**, not an absent listener.

- **`scripts/staging-headers-judge.php` is authoritative for its survival**, on the same `schedule` and
  `workflow_dispatch` triggers as the crawl header, and for the same reason: a vhost edit is not a deploy.
- ⛔ **ARMING IT WAS NOT "ONE ENTRY", WHICH `D54` AND THE JUDGE'S OWN DOCBLOCK BOTH PREDICTED IT WOULD BE.**
  The policy map modelled **required** tokens only, so *"no `includeSubDomains`, no `preload`"* — half of
  what `D54` decided — could not be expressed at all; and the tokeniser split on `,`, while HSTS is
  **semicolon**-delimited, so `max-age=300; includeSubDomains` was reported as *missing* `max-age=300`
  while carrying it. `M106` replaced the map's values with a `separator` / `require` / `forbid` policy.
  **Read this before pricing any future header as one line.**
- `scripts/staging-config-judge.php` holds the same policy for the file, so a weakened value is caught by the
  next run of the probe, not only by the next night's response. A change to `D54` edits both judges.

#### Checking the configuration

**Run the probe after any edit to Apache's configuration on the box, and before trusting any sentence in this
section about what the files say.** Nothing else checks them: the nightly headers judge sees only what 443 sends,
it cannot reach the `*:80` vhost, and it cannot see a certificate trap until the certificate has already failed.

- **The probe, `scripts/staging-config-probe.ps1`, runs on the box and changes nothing.** It walks `httpd.conf`
  and every file an `Include` names, prints the directives the judge reads and every section line, hashes each
  file, lists `X-Robots-Tag` lines in files no `Include` names, and adds `httpd -S`'s map. It prints
  `MDContactEmail` as `<redacted>`. In an administrator PowerShell:

  ```powershell
  powershell -NoProfile -ExecutionPolicy Bypass -File C:\meridian\test-app\scripts\staging-config-probe.ps1 |
      Out-File -FilePath C:\meridian\config-probe.txt -Encoding utf8; notepad C:\meridian\config-probe.txt
  ```

  Until `M251` is deployed, the copy is `C:\meridian\config-probe.ps1`. ⚠️ **Copy the report out of Notepad.**
  On 2026-11-24 `| Set-Clipboard` returned nothing at all, and console text wraps long lines, which the judge
  refuses.
- **The judge, `scripts/staging-config-judge.php`, runs here**: save the paste to a file in the session's
  scratchpad and run `php scripts/staging-config-judge.php --report=<file>`. `0` every expectation holds; `1` one
  does not, named with its file and line; `2` the report was not recognised, so **nothing** was judged. It holds
  the crawl header on both vhosts, `D54`'s HSTS, traps 1–3, the `<MDomain>` with `tls-alpn-01`, the global
  `ServerName localhost`, `Include` lines that each name one file, the port-80 redirect target, and exactly one
  vhost per port claiming the site's name. It rules by the vhost `httpd -S` names, never by line number.
- ⚠️ **Its floor is the Pest control, `tests/Feature/Docs/StagingConfigJudgeTest.php`, and not
  `docs/gate-baselines.md`**, for the same reason as the headers judge's. It has no CI step, because CI cannot
  reach the box.
- **Measured:** on 2026-11-24 the first report failed only on the `*:80` vhost's missing crawl header; on
  2026-11-25, after `M251`'s edit, the judge reported every expectation holding (`0`) and the nightly headers
  judge still passed on all six probes.

#### Moving the testing site to a new name (`D216`)

`D216` moved the site from `staging.pitahc.gov.ph` to `iconnect.com.de` on the same box. The order is what
keeps it safe: the new name gets its certificate while the old one still serves, the switch is one `.env`
edit and one `domains` value, and the old name goes last.

1. **Outside the box.** The network team gives the new name a public address and forwards its 443 to the box,
   with no source NAT. One `A` record for the name, DNS only. From outside, `nslookup <name>` returns that
   address.
2. **Alongside, with testers unaffected.**
   - Hosts entries `127.0.0.1 <name>` and `127.0.0.1 <its central domain>`.
   - A second `*:443` vhost, copied from the first, with `ServerName <name>` and the same `X-Robots-Tag`,
     HSTS and BHW proxy lines. Its floor `SSLCertificateFile` points at the CURRENT certificate's files,
     because a vhost with no floor serves a 503 (trap 3).
   - A `<MDomain <name>>` beside the first.
   - `httpd -t`, restart, wait for `AH10059`, then restart again (trap 4). At `D216` the line came ten
     seconds after the first restart, and the second restart served the new leaf.
   - ⚠️ Wrap any guarded block pasted into the box's console in `& { … }`. Pasted bare, it runs line by
     line, so a `throw` prints and the next line still runs: at `D216` a block pasted twice restarted
     Apache after every one of its guards had fired.
   - From outside, `openssl s_client -connect <name>:443 -servername <name>` must show Let's Encrypt and the
     new name.
3. **The switch, inside one `artisan down --render=deploy-window` window.**
   - Back up `.env`, then set `CENTRAL_DOMAIN` and `APP_URL`.
   - Change the workspace's `domains` value.
   - Run `config:cache`, `route:cache` (the console's `Route::domain` is baked into it), `view:cache`,
     `event:cache` and `queue:restart`, then `artisan up`.
   - BHW: set `NEXT_PUBLIC_SITE_URL` and `MERIDIAN_INTERNAL_URL` in `C:\meridian\bhw\.env`. Run
     `deploy-bhw.ps1 -BuildOnly`, because a `NEXT_PUBLIC_` value is compiled in, then `deploy-bhw.ps1`.
   - The activation task gets `-Domain <name>`.
4. **The old name goes last.**
   - Remove its vhost and `<MDomain>`.
   - Copy the new certificate into `conf\certs\<name>-{chain,key}.pem` and point the floor there.
   - Point the `*:80` vhost's redirect at the new name.
   - Drop the old hosts entries.
5. **Check it.** Change `CONFIG_SITE` in `scripts/staging-config-judge.php` and `STAGING_HOST` in
   `scripts/staging-headers-judge.php`, then run the probe and the judge (*Checking the configuration*, above).

**Rollback before step 4:** restore the `.env` backup and run the same cache commands, set the `domains`
value back, and run `deploy-bhw.ps1 -Rollback`. **Everyone signs in again after a move**, because the session
cookie is host-only (`SESSION_DOMAIN=null`, §8.2 step 3). A guest's offline queue stays with the old origin, so
testers send it before the switch.

### 8.4 A second application under the same host — BHW Connect (ADR-0024)

⚠️ **At the switch to three addresses (`D236`) BHW leaves `/bhw-connect` for the root of
`analytics.iconnect.com.de`: see §8.5.** Until that switch runs, this section is what is on the box.

**MEASURED ON THE BOX.** `M192` wrote this as a design, before anything was on the box. Each part has since
been built, measured, and rewritten from what was measured, by the phase named in brackets:
- `bhw-p1-box`: the app and Apache (`M194`), then the wired deploy and the scheduled jobs (`M209`);
- `bhw-p2-db`: the database (`M206`);
- `bhw-p3-identity`: sign-in, screenshots and keys (`M207`);
- `bhw-deploy-db-tools`: the dump tools (`M208`).

The decisions are `D172`–`D206` in `docs/claims/decisions.md`. The working agreement between the two
developers is `docs/working-agreement.md`.

**What it is.** BHW Connect — a second developer's Next.js 16 application — lives in this repository at
`apps/bhw-connect/` and is served at **`https://iconnect.com.de/bhw-connect`** (`D172`; the host is `D216`'s). Meridian
stays at the root and is unchanged by it. The trade that one address carries — BHW's pages share
Meridian's origin, so Meridian's session cookie reaches them — is ADR-0024's, with its mitigations: a
strict Content-Security-Policy on every BHW page (`apps/bhw-connect/lib/csp.ts`) and Meridian's API-key
mint behind a password re-check (`bhw-p3-identity`).

**Where it lives on the box — all outside the git checkout** `C:\meridian\test-app`, which every Meridian
deploy resets:

| Path | What |
|---|---|
| `C:\meridian\bhw\.env` | BHW's configuration and secrets, written by the operator, never in git or chat. The build and `ops\start.ps1` both read it. |
| `C:\meridian\bhw\releases\<sha>\` | One standalone build each (`server.js`, `.next\static`, `public\`); the newest three kept. |
| `C:\meridian\bhw\current` | A directory junction to the live release — the swap and the rollback. |
| `C:\meridian\bhw\deployed-sha`, `previous-release` | BHW's own deploy record, separate from Meridian's `storage\framework\deployed-sha`. |
| `C:\meridian\bhw\logs\`, `storage\`, `data\`, `postgrest\` | Service and task logs; feedback screenshots (`bhw-p3-identity`); source data (`D181`); the PostgREST binary and config (`bhw-p2-db`). |
| `C:\meridian\backups\bhw\` | `bhw_connect`'s dumps. ⛔ ACL'd to the operator account only: `fact_bhw_raw` holds personal records. |

**Services** (NSSM, both loopback-only, both running as NetworkService):
- **The runner may stop and start `bhw-connect`.** NETWORK SERVICE carries the worker's own service entry,
  `(A;;CCLCSWRPWPDTLOCRRC;;;NS)`, added by `M209`'s E1 with `sc.exe sdset`. The old descriptor is kept in
  `C:\meridian\bhw\bhw-connect.sddl.pre-m209.txt`; set that back to undo it.
- As for the worker, the right belongs to every NETWORK SERVICE process, BHW's own included. That is the
  before-launch row about the runner's account.
- `bhw-postgrest` has no such entry: no deploy touches it.

The two services:

- `bhw-connect` — `powershell -File C:\meridian\test-app\apps\bhw-connect\ops\start.ps1`: loads `.env`,
  serves `current\server.js` on `127.0.0.1:3100`. Node 24 (the version the builds already use). [`bhw-p1-box`]
- `bhw-postgrest` — the official PostgREST v16.4 Windows binary on **`[::1]:3001`**, logging in as
  `authenticator` to `bhw_connect`. Not `127.0.0.1`: Server 2016 refuses the IPv4 socket option PostgREST's
  network library sets, so BHW's `.env` names `SUPABASE_REST_URL=http://[::1]:3001` (measured, `M206`). [`bhw-p2-db`]

**Sign-in** (`D178`, ADR-0024 §D5). BHW has no password of its own. Its server forwards the browser's
`meridian-session` cookie to Meridian's `GET /api/v1/auth/whoami` at
`MERIDIAN_INTERNAL_URL=https://iconnect.com.de`. ⛔ That call relies on the box's hosts entry sending
`iconnect.com.de` to `127.0.0.1` (the box has no route back to its own public address), so the entry
stays. Meridian answers only for an active, verified member of the workspace; BHW's `admin_users` decides who
administers BHW. **Adding a BHW admin:** the person signs in to Meridian and opens
`/api/v1/auth/whoami`, which shows their id; the operator then runs, as `bhw_app` on `bhw_connect`,
`insert into admin_users (user_id, role) values ('<id>', 'admin') on conflict do nothing;`. [`bhw-p3-identity`]

**Feedback screenshots** are files under `C:\meridian\bhw\storage\feedback-screenshots\<session>\<uuid>.jpg`
(`BHW_STORAGE_DIR`), shown to admins only, through `/bhw-connect/api/admin/screenshot`. They sit inside
`C:\meridian\bhw`, so NETWORK SERVICE's Modify there covers the service's writes. `bhw_connect`'s nightly
backup task copies the folder beside each dump, kept as long as the dumps, and a restore was drilled on
2026-11-06: 34 files of 34, none different (`bhw-screenshot-backup`). [`bhw-p3-identity`]

**Keys.** PostgREST verifies a secret of the box's own, kept in `C:\meridian\bhw\postgrest\jwt-secret.txt`
(the config's ACL). `apps/bhw-connect/db/mint-jwt.mjs` mints the anon and service keys in `.env` from it.
**To rotate:**
1. Write a new secret.
2. Mint both keys into `.env`.
3. Run `deploy-bhw.ps1 -BuildOnly`: the build compiles the keys in, and a release already built for a sha is
   reused, so it must be built fresh.
4. Swap the secret in the PostgREST config and restart `bhw-postgrest`.
5. Run `deploy-bhw.ps1`.

Between steps 4 and 5 the running build's keys are refused, for seconds. [`bhw-p3-identity`]

**Apache** — three lines in `meridian.conf`'s `*:443` vhost, **before** the PHP handler; back up the file
and run `httpd -t` before any restart, then re-check `/up` and `/login` at once (§8.3's outage rule):

```
ProxyPreserveHost On
ProxyPass        /bhw-connect http://127.0.0.1:3100/bhw-connect retry=0 timeout=120
ProxyPassReverse /bhw-connect http://127.0.0.1:3100/bhw-connect
```

`mod_proxy_http` must be loaded (`httpd -M | findstr proxy_http`). `ProxyPass` resolves before
`.htaccess`, so `artisan down` never covers `/bhw-connect`, and a stopped BHW answers 503 from Apache
while Meridian is untouched. The vhost's `X-Robots-Tag` and HSTS headers cover it too. ⛔ A bad line
stops Apache and takes **both** applications down — the reason `httpd -t` comes first. [`bhw-p1-box`]

**The database** (`D173`) — a second database `bhw_connect` on **this** PostgreSQL 15 instance (§8 step
2's "dedicated" sentence is amended accordingly), with its own roles — `bhw_app` (owner), `anon`,
`authenticated`, `service_role` (BYPASSRLS), `authenticator` — none of which collide with Meridian's,
created by `apps/bhw-connect/db/bootstrap-roles.sql`. `ALTER DATABASE bhw_connect SET timezone = 'UTC'`.
⛔ **`REVOKE CONNECT ON DATABASE … FROM PUBLIC` on BOTH databases, then `GRANT CONNECT` to each one's own
roles:** PostgreSQL grants every login CONNECT to every database by default, so without it BHW's
`authenticator` could open a connection to `meridian`. pgvector is built off the box against the EDB
PostgreSQL 15 headers and three files copied in (`D180`). Migrations: `apps/bhw-connect/db/migrate.mjs`,
additive only. Data loads: a file sent privately and loaded by the operator with `psql \copy` (`D181`).
Meridian's `deploy:backup`, `deploy:census` and nightly task are scoped to `meridian` and never see it. [`bhw-p2-db`]

**Deploying it.** `apps/bhw-connect/ops/deploy-bhw.ps1`, run by the same Deploy job right after
`deploy.ps1`, as its second step since `M209`. That step has no `if:`, so it runs only when Meridian's deploy
succeeded, and `tests/Feature/Deploy/DeployWorkflowTest.php` pins the order. The script keeps its own
deployed sha, diffs `apps/bhw-connect` only, builds aside into `releases\<sha>`, and runs migrations with a
census before and after (refusing on a lost row), then a
junction swap with a 60-second health check and an automatic swap back. `pg_dump` is found by `ops/pg-tools.ps1` (`BHW_PG_DUMP`, else the newest PostgreSQL under Program Files, else PATH), because the box's PATH has none; the echo of every step masks a URL password; the newest 10 pre-deploy dumps are kept. ⛔ The runner (NETWORK SERVICE) needs Modify on `C:\meridian\backups\bhw` to write the pre-migration dump (`M208`), which exposes nothing new: it already reads BHW's `.env`. `deploy.ps1` treats `apps/` as
site-safe, so **a BHW-only push opens no Meridian window** — unless the previous Meridian deploy did not
finish cleanly, in which case any push takes the full path. **Rollback:** `ops\deploy-bhw.ps1
-AppPath C:\meridian\test-app -Rollback` — seconds, no git, no build.

**Measured at `M209` (2026-11-04):**
- The runner's first BHW deploy (run 41785500136) built a release as NETWORK SERVICE in 51 s and swapped it live.
- A BHW-only push (run 41789678833) opened no Meridian window, built in 50 s, and swapped.
- `-Rollback` went back one release in 2.5 s and, run again, forward in 2.4 s, health 200 both times.
- `-Rollback` leaves `deployed-sha` as it was, so a second `-Rollback` is the way back. Otherwise the next push redeploys.

**Scheduled tasks** (`apps/bhw-connect/ops/register-cron-tasks.ps1`, from the versioned
`ops/cron-schedule.json`): `bhw-connect-precompute` and `bhw-connect-regression-replay`, daily, each a
local call to `/bhw-connect/api/cron/…` with the bearer read from `.env` when it runs; and
`bhw-connect-db-backup` at 01:45 (`ops/nightly-dump.ps1`: `pg_dump` custom format, keep 14, and since `M214` a
copy of the feedback screenshots' folder beside each dump, keep 14, because the dump holds only their rows). A restore
drill into `bhw_connect_restoretest` is part of `bhw-p2-db`; the screenshots' restore drill is recorded in `M214`'s release.
- **Registered at `M209`'s E1** (2026-11-04), all three as SYSTEM. The regression replay, run once by hand,
  answered 200.
- `CRON_SECRET` was empty, so E1 made one on the box (32 random bytes) and restarted `bhw-connect` to load it.
- `GEMINI_API_KEY` is set. The Groq, OpenRouter and Mistral fallbacks and `USAGE_EVENTS_IP_SALT` are empty.
  These six now come from GitHub (`M210`, `D199`), as described next.

**BHW's own settings from GitHub (`M210`, `D199`).**
- **What:** `GEMINI_API_KEY`, `GROQ_API_KEY`, `OPENROUTER_API_KEY`, `MISTRAL_API_KEY`, `CRON_SECRET` and
  `USAGE_EVENTS_IP_SALT`, each a repository secret named `BHW_<NAME>`.
- **How they get there:** `apps/bhw-connect/ops/write-settings.ps1` writes them into `C:\meridian\bhw\.env`,
  as the runner, before `deploy-bhw.ps1` runs. That happens in `deploy.yml`'s second step, and on demand in
  `.github/workflows/bhw-settings.yml`, which deploys nothing.
- **An unset secret keeps the box's value.** Only those six names are ever written, never the database URL,
  PostgREST's keys or a `NEXT_PUBLIC_` value. The log names what changed and never a value.
- **A changed setting restarts `bhw-connect`** (`-RestartIfSkipped`) when no new release is swapped in.
- **Before a change,** `.env` is copied into `C:\meridian\backups\bhw\env` (newest 10), which, unlike the BHW
  folder, local users cannot read.
- ⛔ `.env` carries its own ACL, with inheritance off, so the runner needs Modify on the file itself
  (`M210`'s G1). Without it the step fails before BHW deploys, and Meridian is untouched.

**Room** (`M209`'s E0, 2026-11-04):
- The box: 63.5 GB of memory with 57.9 GB free, and 32 logical CPUs at 1%.
- BHW's node: 132 MB; PostgREST: 71 MB.
- PostgreSQL, serving both databases: 358 MB; php-cgi: 380 MB.

**The load check** (`M209`'s E2), right after a restart had emptied BHW's caches:
- Twelve BHW drill-down views ran at once, all 200, in 0.4 to 30.4 s.
- Meridian's `/up` stayed at 35 ms median and 66 ms worst. CPU peaked at 2.5%, and BHW's node at 134 MB.
- BHW's slow first views wait rather than compute, and they do not slow Meridian. `M214` measured what on: the
  page arrives at once, and only its AI insight card fills in later, from a provider (`bhw-drilldown-cold-render`).

**The development copy** (`M211`, `D207`). CI and BHW's local stack build its database from a copy taken
on the box, never from the box itself.
- **What it is:**
  - `apps/bhw-connect/db/baseline/schema.sql`: the live schema, dumped and cleaned of the lines a plain
    PostgreSQL 15 rejects;
  - `db/baseline/version.txt`: the newest migration it holds;
  - `supabase/seed.sql`: `dim_*` and `ref_fhsis_indicator` copied, and every `agg_*` and `fact_*` row
    generated, so nothing real reaches this public repository.
- **How it is taken:** `.github/workflows/bhw-dev-snapshot.yml` runs `ops/dev-snapshot.ps1` as the runner,
  by dispatch only, and uploads the three files for a day. It reads the database and changes nothing.
  The first run (41867222568, 2026-11-05) gave 298,038, 16 and 7,636,239 bytes. Its seed was byte-identical
  to one made from Supabase's data at the move.
- **How it is used:** `db/load-dev.mjs` builds an empty database from it. CI does this for every BHW pull
  request, in a second database `bhw_seeded`, then builds the app against PostgREST over it and renders five
  pages.

**What can take which down.** BHW cannot take Meridian down through a deploy: it runs outside the
checkout, from its own database, behind its own service. Only a bad Apache line can, which `httpd -t`
prevents. Meridian cannot take BHW down through a deploy either; a PostgreSQL restart affects both.

### 8.5 Three addresses — the portal, iConnect Analytics, iConnect Collection (`D236`, `M253`)

**NOT YET ON THE BOX.** This is the switch the user decided on 2026-11-26 (`D236`), written before it is run.
It changes §8.3's layout and §8.4's prefix. It runs at a merge point, after `M252` (#644) and `M253` are live,
between the user's census before and after, one guarded block per step as `D216`'s move did. A bad line stops
Apache and takes all three addresses down, so `httpd -t` comes before every restart.

✅ **The Apache half was rehearsed on the PC on 2026-12-01.** It ran on Laragon's httpd 2.4.65 (the box runs
2.4.66) under a configuration shaped like the box's, with:
- this app at `CENTRAL_DOMAIN=iconnect.com.de` and the label `collection`, behind two `php-cgi` backends;
- BHW built with an empty base path on 3100;
- a certificate for the three names from a local CA, and `mod_md` pointed at a CA address nothing answers, so
  nothing reached Let's Encrypt.

Each name was sent to 127.0.0.1 or to the PC's LAN address with `curl --resolve`. A hosts file gives a name only
one address, and the layout below needs two. **The configuration at the end of this section is the text that
ran.** The PC's copy differed from it only by three path prefixes and the contact address, a difference a
script checked line by line. The rehearsal found five defects in this section's first draft, which are listed at
the end and fixed in the steps.

**The layout after it.**

| Host | Serves | Vhost |
|---|---|---|
| `iconnect.com.de` | **the portal**, BHW's home page (`apps/bhw-connect/app/page.tsx`) | public `*:443`: the block `php artisan portal:redirects` prints, then the proxy to 3100 |
| `analytics.iconnect.com.de` | **iConnect Analytics** (BHW Connect), at the root; `/` goes to the portal | public `*:443`: a proxy to 3100 |
| `collection.iconnect.com.de` | **iConnect Collection** (this app's workspace) | public `*:443`: today's `iconnect.com.de` vhost, renamed |
| `iconnect.com.de` (from the box only) | this app's central host: the console `/admin`, sign-in for it | **loopback** `127.0.0.1:443`, reached through the hosts file |

A workspace host is one label plus `CENTRAL_DOMAIN` (`SubdomainLabel`, `PlatformHost`), so Collection on
`collection.iconnect.com.de` means `CENTRAL_DOMAIN=iconnect.com.de`. The central host is then the portal's
name. From outside, the public vhost serves no page of this app: every old path of it redirects to
`collection.`. On the box, the loopback vhost serves this app whole on that name, so the console and its
sign-in work exactly as `com.de` did. Apache picks the `127.0.0.1:443` vhost for a connection to that
address before any `*:443` one, **whatever name the connection asks for**. The rehearsal measured this:
- `collection.` and `analytics.` sent to 127.0.0.1 were both answered by the loopback vhost, according to its
  own access log.
- So BHW's server, whose `whoami` call reaches `collection.` through the hosts entry, is answered by the
  loopback copy. That copy serves this app whole and finds the workspace from the `Host` header; `whoami` with
  the pass alone answered 200.
- Nothing on the box reaches `analytics.` through 127.0.0.1, and nothing should.

`CollectionLayoutTest` pins this app's half.

**The sign-in pass.** Collection's session cookie stays host-only (§8.2 step 3, unchanged). Collection also
sets `iconnect-signin` for `iconnect.com.de` when `SIGNIN_PASS_DOMAIN` is set, and `whoami` alone honours
it (ADR-0024 §D5 as amended, `App\Support\Auth\SignInPass`). BHW reads it once jongsky25 changes one cookie
name (the message the user sends him). Until then, Analytics' admin sign-in is down after the switch; its
public pages are not affected.

**The steps.** Each runs on the box unless it says otherwise.
1. **DNS (the user, Cloudflare):** `A analytics` and `A collection` to `121.58.210.233`, **DNS only**
   (grey), as `D216`'s record. Check each with `nslookup` before going on.
2. **Hosts file:** add `127.0.0.1 collection.iconnect.com.de`, which BHW's server uses for `whoami`. The
   loopback vhost answers it (see *The layout after it*). Keep `127.0.0.1 iconnect.com.de` for the console.
   `com.de` goes last (step 7).
3. **The certificate, alongside, before the window. Testers are unaffected.**
   - Back up `conf\extra\meridian.conf` and `conf\extra\httpd-vhosts.conf`.
   - In `meridian.conf`:
     - replace the `<MDomain>` line with the three-name one from *The configuration, as rehearsed* below;
     - keep today's `*:443` vhost **exactly as it is and first**, because it stays the default server and is
       what the testers reach;
     - add the `analytics.` and `collection.` vhosts from below after it.
   - In `httpd-vhosts.conf`, add the two new `*:80` vhosts after today's.
   - Keep §8.3's three traps: `MDPrivateKeys secp256r1`, no `MDCertificateFile` inside `<MDomain>`, and the
     certificate pair in every vhost.
   - ⛔ **The two vhosts go in with the `<MDomain>` change, in the same restart.**
     - The rehearsal measured why. `mod_md` decides name by name whether tls-alpn-01 is possible, by finding
       a vhost for the name that allows `acme-tls/1`. It drops a name with no vhost (`AH10168`) or without
       the protocol (`AH10169`), and both messages appear only at `LogLevel md:debug`.
     - The three names are one order, so with either message the order never completes and `AH10059`
       never comes.
     - `mod_md` can also be satisfied by the loopback vhost for `iconnect.com.de` while Let's Encrypt
       reaches the public one. That is why every vhost below carries `Protocols http/1.1 acme-tls/1`, and
       why the probe from outside is the check that counts.
   - Run `httpd -t`, restart, wait for `AH10059`, then restart again.
   - Run the activation task with `-Domain iconnect.com.de` (its default). The managed domain keeps that
     name, as the rehearsal measured.
   - **Check from outside, before going on:**
     - `openssl s_client -connect 121.58.210.233:443 -servername <each name> -alpn acme-tls/1` prints
       `ALPN protocol: acme-tls/1` for all three names;
     - after the second restart, `-servername <each name>` shows Let's Encrypt and the three names in the
       certificate's alternative names.
   - Until the window, nobody is sent to either new address:
     - `analytics.` answers BHW's 404s, because its build still has the `/bhw-connect` base path;
     - `collection.` is this app under a name it does not yet know.
4. **The switch window** (`artisan down --render=deploy-window`). Back up `.env`, then set:
   - `CENTRAL_DOMAIN=iconnect.com.de`
   - `APP_URL=https://iconnect.com.de`
   - `APP_NAME="iConnect Collection"`
   - `SIGNIN_PASS_DOMAIN=iconnect.com.de`
   - `ANALYTICS_URL=https://analytics.iconnect.com.de/`
   - `MAIL_EHLO_DOMAIN=iconnect.com.de`

   Change the workspace's `domains` value `iconnect` to `collection`, the way `D216` changed `staging` to
   `iconnect`. Then `config:cache`, `route:cache`, `view:cache`, `event:cache` and `queue:restart`.

   **Then Apache, still inside the window:**
   - Run `php artisan portal:redirects`. It runs after `route:cache`, so it reads the live route table.
   - In `meridian.conf`, replace today's `*:443` vhost with the portal vhost from below, pasting the command's
     output at its marker, and add the loopback vhost.
   - Run `httpd -t`, restart once, then `artisan up`.
5. **BHW (§8.4):** until its new build swaps in, about a minute (§8.4's measurement), the portal and Analytics
   answer the old build's 404s.
   - In `C:\meridian\bhw\.env`, set `NEXT_PUBLIC_BASE_PATH=` (empty),
     `NEXT_PUBLIC_SITE_URL=https://analytics.iconnect.com.de`,
     `MERIDIAN_INTERNAL_URL=https://collection.iconnect.com.de` and
     `BHW_ANALYSIS_WORKER_URL=http://127.0.0.1:3100/api/analysis/worker`.
   - Move `deployed-sha` aside: a release already built for a commit is reused, and `NEXT_PUBLIC_` values
     are compiled in. Then run `deploy-bhw.ps1 -AppPath <app> -HealthUrl http://127.0.0.1:3100/`. The
     workflows read the base path themselves from now on (`M253`).
   - Re-register `bhw-connect-precompute` and `bhw-connect-regression-replay` against
     `http://127.0.0.1:3100`: `register-cron-tasks.ps1` still defaults to the old prefix until jongsky25
     changes it.
6. **Check.** Each of these passed in the rehearsal:
   - `openssl s_client` lists the three names.
   - The headers judge's six probes pass on `collection.` (its host since `M253`).
   - The portal answers `/sw.js` with 200 and the bytes of `public/sw-retire.js`.
   - An old `iconnect.com.de/api/v1/…` path answers 308.
   - **The clicks:**
     - the portal, and every link on it (the rehearsal followed all 27 on the portal's own name);
     - `analytics.iconnect.com.de/ask-the-data`;
     - an old `iconnect.com.de/f/<form>` link and an old `iconnect.com.de/bhw-connect/explore` link, each
       landing on its new address;
     - signing in on `collection.` and then opening Analytics' admin, once BHW reads the pass;
     - the console from the box.
   - Then the census after, which must equal the census before.
7. **After.**
   - Point `%USERPROFILE%\.meridian\feedback-pull.json` at `https://collection.iconnect.com.de`.
   - Refresh the floor: copy the three-name certificate from `md\domains\iconnect.com.de\` into
     `conf\certs\iconnect.com.de-{chain,key}.pem` (§8.3's move, its step 4). That way the pair every vhost
     falls back to covers all three names. Then `httpd -t` and restart.
   - Send the tester notice the user approves: the new addresses, sign in again, send any offline answers
     BEFORE the switch, and reinstall a form added to a home screen.
   - Remove the `com.de` hosts entry last.

**Rollback.**
- **Before the window (step 3):** restore `meridian.conf` and `httpd-vhosts.conf` from their backups, run
  `httpd -t` and restart.
- **From the window until step 7:**
  - restore the `.env` backup and the `domains` value;
  - put §8.3's and §8.4's vhost back from the step-3 backup;
  - restore BHW's `.env`, and run `deploy-bhw.ps1 -Rollback`.

**Owed after the switch, filed as rows:**
- The configuration probe and judge (`M251`, #640) know one site name; they are extended to three from the
  box's real report, as `M251` built its fixtures. The headers judge reads all three since `M283`: the portal
  is identified by its `/sw.js`, which is `public/sw-retire.js` byte for byte, and iConnect Analytics by its
  vhost's own 302 from `/` to the portal.
- Google sign-in's and the connectors' callbacks on the central host reach BHW from outside (`R-64a5c6e2`,
  latent unless the box sets their client ids).

**The configuration, as rehearsed** (box paths). `conf\extra\meridian.conf` in full:
- `MDContactEmail` keeps the box's own line.
- The portal's routing is pasted at its marker from `php artisan portal:redirects`, run on the box, never
  copied from here.
- The vhosts come in this order, and the order is load-bearing: the first `*:443` vhost is the default
  for a name no vhost carries, and it is the portal.

```apache
# Certificate: Apache's mod_md renews it over port 443 (tls-alpn-01). Port 80 is closed from the internet.
# The vhost's SSLCertificateFile pair is a permanent floor: mod_md appends its own certificate after it
# and wins once it has one, but the site can never be left with no certificate at a restart.
MDContactEmail <the box's own line, unchanged>
MDCertificateAgreement accepted
MDCAChallenges tls-alpn-01
MDPrivateKeys secp256r1
<MDomain iconnect.com.de analytics.iconnect.com.de collection.iconnect.com.de>
    MDMembers manual
    MDRenewMode always
</MDomain>

# The portal (iconnect.com.de from outside): BHW Connect's home page, and a redirect for every old address (runbook 8.5).
<VirtualHost *:443>
    ServerName iconnect.com.de
    DocumentRoot "C:/meridian/test-app/public"

    SSLEngine on
    SSLCertificateFile    "C:/Apache24/conf/certs/iconnect.com.de-chain.pem"
    SSLCertificateKeyFile "C:/Apache24/conf/certs/iconnect.com.de-key.pem"
    Protocols http/1.1 acme-tls/1

    Header always set X-Robots-Tag "noindex, nofollow, noarchive"
    Header always set Strict-Transport-Security "max-age=300"

    # Only the retiring service worker is served from this folder; no PHP runs in this vhost.
    <Directory "C:/meridian/test-app/public">
        Options -Indexes
        AllowOverride None
        Require all granted
    </Directory>

    # >>> the output of `php artisan portal:redirects`, run on the box after the deploy (regenerate, never edit)
    # <<< end of `php artisan portal:redirects`

    ErrorLog "logs/portal-error.log"
    CustomLog "logs/portal-access.log" common
</VirtualHost>

# iConnect Analytics (BHW Connect at the root, served by the bhw-connect service on 127.0.0.1:3100).
<VirtualHost *:443>
    ServerName analytics.iconnect.com.de

    SSLEngine on
    SSLCertificateFile    "C:/Apache24/conf/certs/iconnect.com.de-chain.pem"
    SSLCertificateKeyFile "C:/Apache24/conf/certs/iconnect.com.de-key.pem"
    Protocols http/1.1 acme-tls/1

    Header always set X-Robots-Tag "noindex, nofollow, noarchive"
    Header always set Strict-Transport-Security "max-age=300"

    RewriteEngine On
    RewriteRule "^/$" "https://iconnect.com.de/" [R=302,L]
    RewriteRule "^/login$" "https://collection.iconnect.com.de/login" [R=302,L]

    ProxyPass /maps !
    Alias /maps/ "C:/meridian/bhw/maps/"
    <Directory "C:/meridian/bhw/maps/">
        Options -Indexes
        AllowOverride None
        Require all granted
        Header set Cache-Control "public, max-age=31536000, immutable"
        SetEnv no-gzip 1
    </Directory>
    ProxyPreserveHost On
    ProxyPass / http://127.0.0.1:3100/ retry=0 timeout=120
    ProxyPassReverse / http://127.0.0.1:3100/
    RequestHeader set X-Forwarded-Proto "https"

    ErrorLog "logs/analytics-error.log"
    CustomLog "logs/analytics-access.log" common
</VirtualHost>

# iConnect Collection: today's vhost with its name changed and without its BHW lines.
<VirtualHost *:443>
    ServerName collection.iconnect.com.de
    DocumentRoot "C:/meridian/test-app/public"

    SSLEngine on
    SSLCertificateFile    "C:/Apache24/conf/certs/iconnect.com.de-chain.pem"
    SSLCertificateKeyFile "C:/Apache24/conf/certs/iconnect.com.de-key.pem"
    Protocols http/1.1 acme-tls/1

    Header always set X-Robots-Tag "noindex, nofollow, noarchive"
    Header always set Strict-Transport-Security "max-age=300"

    <Directory "C:/meridian/test-app/public">
        Options -Indexes +FollowSymLinks
        AllowOverride All
        CGIPassAuth On
        DirectoryIndex index.php
        Require all granted
    </Directory>

    <Proxy "balancer://meridian-php/">
        BalancerMember "fcgi://127.0.0.1:9000"
        BalancerMember "fcgi://127.0.0.1:9001"
    </Proxy>
    <FilesMatch "[.]php$">
        SetHandler "proxy:balancer://meridian-php/"
    </FilesMatch>
    ProxyFCGIBackendType GENERIC
    # Windows: mod_proxy_fcgi sends a balancer's script path as /C:/..., which php-cgi cannot open.
    ProxyFCGISetEnvIf "true" SCRIPT_FILENAME "%{DOCUMENT_ROOT}%{reqenv:SCRIPT_NAME}"

    LimitRequestBody 31457280

    ErrorLog "logs/meridian-error.log"
    CustomLog "logs/meridian-access.log" common
</VirtualHost>

# The loopback copy: this app whole on iconnect.com.de, for the box alone (the console). Every connection to
# 127.0.0.1:443 lands here, whatever name it asks for, because an exact address beats *:443.
<VirtualHost 127.0.0.1:443>
    ServerName iconnect.com.de
    DocumentRoot "C:/meridian/test-app/public"

    SSLEngine on
    SSLCertificateFile    "C:/Apache24/conf/certs/iconnect.com.de-chain.pem"
    SSLCertificateKeyFile "C:/Apache24/conf/certs/iconnect.com.de-key.pem"
    Protocols http/1.1 acme-tls/1

    Header always set X-Robots-Tag "noindex, nofollow, noarchive"
    Header always set Strict-Transport-Security "max-age=300"

    <Directory "C:/meridian/test-app/public">
        Options -Indexes +FollowSymLinks
        AllowOverride All
        CGIPassAuth On
        DirectoryIndex index.php
        Require all granted
    </Directory>

    <Proxy "balancer://meridian-php/">
        BalancerMember "fcgi://127.0.0.1:9000"
        BalancerMember "fcgi://127.0.0.1:9001"
    </Proxy>
    <FilesMatch "[.]php$">
        SetHandler "proxy:balancer://meridian-php/"
    </FilesMatch>
    ProxyFCGIBackendType GENERIC
    # Windows: mod_proxy_fcgi sends a balancer's script path as /C:/..., which php-cgi cannot open.
    ProxyFCGISetEnvIf "true" SCRIPT_FILENAME "%{DOCUMENT_ROOT}%{reqenv:SCRIPT_NAME}"

    LimitRequestBody 31457280

    ErrorLog "logs/loopback-error.log"
    CustomLog "logs/loopback-access.log" common
</VirtualHost>
```

`conf\extra\httpd-vhosts.conf`: today's `*:80` vhost stays as it is, with the two new ones after it.

```apache
<VirtualHost *:80>
ServerName analytics.iconnect.com.de
Redirect permanent / https://analytics.iconnect.com.de/
Header always set X-Robots-Tag "noindex, nofollow, noarchive"
</VirtualHost>

<VirtualHost *:80>
ServerName collection.iconnect.com.de
Redirect permanent / https://collection.iconnect.com.de/
Header always set X-Robots-Tag "noindex, nofollow, noarchive"
</VirtualHost>
```

**What the rehearsal found in this section's first draft.** Each item was measured on the first draft as
written, then on the text above.

1. **`Protocols http/1.1 acme-tls/1` was missing** on the analytics, portal and loopback vhosts.
   - From outside, `iconnect.com.de` and `analytics.` negotiated no ALPN, so Let's Encrypt's tls-alpn-01
     check would have failed for both.
   - `mod_md` logged `AH10169` for `analytics.`, so the three-name certificate would never have been issued.
2. **The `<MDomain>` change came one restart before the vhosts it needs** (`AH10168` for `analytics.` and
   `collection.`), so step 3's wait for `AH10059` would not have ended. Step 3 now adds both together,
   alongside today's vhost.
3. **The portal had a `DocumentRoot` but no `<Directory>` grant,** so `/sw.js` and `/sw-retire.js`
   answered 403 and no old form page's worker could retire.
4. **The loopback "copy of today's" carried the `/bhw-connect` proxy and alias,** dead once BHW's base path
   is empty: `/bhw-connect/explore` there reached BHW's 404. They are dropped.
5. **Step 2 said BHW's `whoami` goes to `collection.`'s vhost.** It goes to the loopback one, as *The layout
   after it* now says. It works because both serve this app.

What held as written:
- `portal:redirects`' block: every old path reached its new address, `/api/v1` with 308.
- The bare `/explore` and `/feedback` stayed the portal's.
- Analytics' root and `/login` redirects, and its `/maps/` alias with its long cache.
- Each `*:80` redirect, which keeps the path and query and carries `X-Robots-Tag`.
- `X-Robots-Tag` and `max-age=300` on every response of every vhost.
- Two vhosts each defining `balancer://meridian-php/`.
- A three-name `<MDomain>` over four vhosts with no 503 from any of them while it had no certificate (§8.3's
  trap 3).
- The sign-in pass: `Domain=iconnect.com.de; Secure; HttpOnly; SameSite=Lax`; `whoami` accepts it alone and
  `/dashboard` does not.

---

## 8b. Per-Tenant Extract Runbook (P2b — ADR-0018)

`php artisan tenants:extract <id|slug|hostname> [--path=…]` writes one workspace's record as one NDJSON
file per table plus a `manifest.json`, into `storage/app/tenant-extracts/<slug>-<timestamp>/` by default.
Used for offboarding, an isolation-clause customer, or answering "what exactly do you hold for us".

**Before you run it**

1. **Run as the application role.** The command refuses a SUPERUSER/BYPASSRLS connection and writes nothing
   — that refusal is the guard working, *not* a misconfiguration to route around by pointing `DB_USERNAME`
   at `meridian`. On that role every RLS policy is ignored and the artefact would be **every** tenant's rows
   in a directory bearing one tenant's name.
2. **Pick an empty destination.** It refuses a directory that already has files in it; merging two
   point-in-time artefacts produces a manifest that describes neither.
3. **Expect it to hold a read transaction** for the duration (REPEATABLE READ, for a consistent snapshot
   across all 43 tables). On a large tenant, run it in the maintenance window you would use for a backup.

**After it finishes — read the manifest, not just the row count**

- `snapshot.isolation_level` and `snapshot.role` are **read back from the session**, so they say what
  actually happened. `repeatable read` + the app role is the expected pair.
- `unresolved_user_references` lists ids that extracted rows point at and the extract does not contain.
  **This is normal**, and the command warns about it on the console: the `users` policy admits only the
  workspace's ACTIVE members, so an outstanding invitation, a removed or suspended member whose forms
  remain, and the platform operator on an `impersonation_tokens` row all land here. Read it before handing
  the artefact over — it is the list you will be asked about.
- `not_extracted` states, in the file itself, what was deliberately left out and why.

**⚠️ Choose the destination for its ACL, because the command's own permissions do nothing on this host.**
The writer asks for `0700`, which is a POSIX control: **on this Windows Server box PHP ignores `mkdir()`'s
mode and `chmod()` only toggles the read-only attribute**, so the extract directory simply inherits the ACL
of whatever it is created under. Pass `--path` pointing inside a directory you have already restricted —
the same location §5 puts database dumps in — rather than accepting the `storage/app/tenant-extracts/`
default, which inherits the web application's own tree. Confirm with `icacls <path>` before you run it, not
after.

**⚠️ What the artefact is, for retention purposes.** One workspace's entire record in plaintext — every
submission answer, every respondent email the forms collected. It carries **no credentials** (ADR-0018 §D3
withholds them), but nothing in the command encrypts, transfers or expires it. Treat it as you would a
database dump under §5: move it to the same protected location, and delete the working copy when the
transfer is confirmed. **It is NOT a GDPR subject-access response** — see
`docs/data-privacy-gdpr-compliance.md` §3, which explains why using it as one would over- and
under-disclose at the same time.

---

## 9. Out of Scope / Deferred
- Metrics, dashboards, alerting, on-call → Doc #23 (this doc's §5.5 incident skeleton points there). *(Queued — `R-7ed05f6d`)*
- Automated zero-downtime release-swap on Windows → future enhancement (§3.1). *(Not planned — owed only on ADR-0005's revisit trigger, deploy downtime becoming a recurring cost)*
- A second node / managed failover for higher availability → revisit before paid-customer SLAs (ADR-0005). *(Queued — `R-a34bdb93`)*
- Plan-tier-specific infrastructure quotas → Doc #24. *(Built — the quotas in docs/pricing-feature-gating-matrix.md §2 (QuotaGuard))*

<!-- The pipeline markers below are DELIBERATELY at end-of-file. A marker inserted mid-document
     shifts every line beneath it, and this repository cites documents as `path:N` — 25 such
     citations point into the files that carry markers. End-of-file shifts nothing. -->
<!-- pipeline: id=track-b-deployment title="Track B — stand up the ADR-0005 self-hosted production host" phase=4 state=held size=XL blocker="user: deferred until app development is done, and needs the host itself" tier=before-launch -->
<!-- pipeline: id=staging-smoke-test title="Smoke-test the 19 builder comments and one OCR scan on the testing server before the Oct 12 session, from the db-backed checklist M135 published; each failure is fixed under D90 or filed" phase=n/a state=done size=M tier=early-testing done="M137 — the user finished it on 2026-10-06: 16 of 21 passed, 4 failed (comments 11, 12, 17, 18) and the OCR scan was not checked; read with ArtifactData, each failure and each request riding on a pass filed in docs/feature-backlog.md by M137, with D91, D92 and D93 answered in chat" -->
<!-- pipeline: id=ocr-staging-scan title="One real scan through the testing server's scans page — the smoke test's OCR check, which the user marked can't-check on 2026-10-06 — then delete C:\meridian\env.pre-M135.bak, which holds every secret and was kept only until that scan is proved" phase=n/a state=done size=S tier=early-testing done="M152 — 2026-10-09: the user uploaded Round 1's form 14 (two phone photos) on staging after M152 deployed, it was read and saved as a response; then, in a guarded block on the server, C:\meridian\env.pre-M135.bak was listed, deleted and confirmed gone (Test-Path False). The response page showing no scanned pages was filed early-testing; recorded in docs/claims/lane-a.md's M152 release" -->
