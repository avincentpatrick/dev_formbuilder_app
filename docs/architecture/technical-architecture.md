# Technical Architecture Document

**Product**: Form-Builder & Data-Collection SaaS Platform (working name: *the Platform*)
**Document status**: Draft v0.1 — first architecture artifact written against the approved plan, authored before any migration or application code exists
**Owner**: Engineering / Architecture
**Last updated**: 2026-07-03
**Source of truth for product/architecture decisions**: `hi-lets-create-a-federated-meteor.md` (the approved plan). This document expands that plan's §2 (Architecture) into implementation-grade detail; it does not introduce new product direction.
**Related documents** (see plan §4 for the full list; several are referenced throughout and are written alongside or after this one): PRD, Domain Glossary, Data Dictionary, ERD, Architecture Decision Records (ADRs), Multi-Tenancy & RBAC Design Doc, Form Versioning & Schema Migration Design Doc, API Specification (OpenAPI 3.1), Webhook & Integration Design Doc, XLSForm Interop Spec, OCR Pipeline Design Doc, Offline-First Sync Design Doc, Security & Threat Model Doc, Non-Functional Requirements Doc.

> **How to read this document**: Sections 2–4 use the [C4 model](https://c4model.com/) (Context → Container → Component) rendered as Mermaid diagrams. Sections 5–7 are cross-cutting architectural concerns that don't fit cleanly into a single C4 layer but are the highest-blast-radius parts of the system. Section 9 flags known risks explicitly rather than presenting a false picture of certainty. Wherever the approved plan was silent on a fine-grained detail, this document makes a concrete, reasonable choice and marks it with a **Decision** callout; all such decisions are also collected in Appendix A for easy scanning and later ratification via ADR.

---

## Table of Contents

1. [Overview & Scope](#1-overview--scope)
2. [C4 Context Diagram](#2-c4-context-diagram)
3. [C4 Container Diagram](#3-c4-container-diagram)
4. [Component-Level Detail](#4-component-level-detail)
   - 4.1 [Submission Pipeline](#41-submission-pipeline)
   - 4.2 [Offline Sync Engine](#42-offline-sync-engine)
   - 4.3 [Expression Evaluator](#43-expression-evaluator)
5. [Multi-Tenancy Architecture](#5-multi-tenancy-architecture)
6. [Form Versioning Architecture](#6-form-versioning-architecture)
7. [API & Integration Architecture](#7-api--integration-architecture)
8. [Technology Stack Summary](#8-technology-stack-summary)
9. [Key Architectural Risks & Mitigations](#9-key-architectural-risks--mitigations)
- [Appendix A: Decisions Made Where the Plan Was Silent](#appendix-a-decisions-made-where-the-plan-was-silent)

---

## 1. Overview & Scope

### 1.1 Purpose

This document describes the technical architecture of the Platform: a multi-tenant SaaS form-builder and data-collection product that hybridizes KoboToolbox-style research/M&E rigor (repeat groups, an XPath-like expression engine, offline-first collection, XLSForm interoperability) with Fillout-style commercial polish (drag-drop building, conditional logic, embeds, payments). It is the primary reference for engineers making structural decisions — service boundaries, data flow, tenancy enforcement, versioning semantics, and integration contracts — before implementation begins.

### 1.2 Relationship to the Legacy System

The plan is explicit that the legacy system (a Laravel/Inertia app built for public-health data collection) is **inspiration, not inheritance**: it proves the feature set is buildable and supplies verified-good patterns (a unified submission pipeline, a no-`eval()` expression engine, a `morphMany`-based audit trait, separate-table repeat-group storage) alongside confirmed anti-patterns to deliberately avoid (god controllers, magic-number enums, a display-only version string with no FK linkage, ad hoc file-path columns, an app-level switch-statement standing in for a real polymorphic relation). This document uses the legacy schema only as grounding for concrete column/entity choices — table and column names are renamed per the plan's mapping (e.g., `indicators` → `form_fields`, `indicator_groups` → `form_sections`, `form_submissions` → `submissions`) and are never copied verbatim. Full column-level detail lives in the Data Dictionary, not here.

### 1.3 Scope

**In scope for this document:**
- System-level and container-level architecture (C4 Context and Container diagrams).
- Component-level detail for exactly three components explicitly flagged in the plan as the highest-complexity, highest-risk pieces of new engineering: the Submission Pipeline, the Offline Sync Engine, and the Expression Evaluator.
- Multi-tenancy enforcement as a cross-cutting, layer-by-layer architectural concern.
- Form versioning as a cross-cutting architectural concern (it touches the data model, the API, the builder UX, and offline sync simultaneously).
- API and integration architecture at the level of resource shape, auth model per caller type, export modes, and webhook reliability mechanisms.
- A consolidated technology stack summary and its rationale.
- Known architectural risks and their mitigations, stated candidly.

**Out of scope for this document** (owned by other artifacts listed in plan §4):
- Column-by-column schema definitions, types, nullability, and PII classification → **Data Dictionary**.
- Full entity-relationship diagrams → **ERD**.
- The formal, versioned request/response contract → **OpenAPI 3.1 spec**.
- Detailed webhook event catalog and payload schemas → **Webhook & Integration Design Doc**.
- XLSForm column-by-column mapping → **XLSForm Interop Spec**.
- Threat modeling, attack surface enumeration, and OWASP ASVS mapping → **Security & Threat Model Doc**.
- UI/UX component tokens and page-layout rules → **UI/UX Design System Reference**.
- Performance/availability SLOs and compliance targets → **Non-Functional Requirements Doc**.
- Formal build-vs-buy justification for the form-rendering engine → the **Phase 0 spike ADR** (`docs/adr/0004-form-rendering-engine-build-vs-buy.md`, **Accepted 2026-07-09: build custom** — both SurveyJS and Form.io were gate-disqualified on XLSForm expression semantics (C1) + a PHP server-authority path (C2); executed via `docs/spikes/form-engine-spike-plan.md`). This document's "build custom" baseline is now the **ratified decision, no longer contingent** (Risk R7 in §9 resolved).

### 1.4 Architectural Goals / Quality Attributes

These goals, drawn directly from the plan, drive every trade-off made in this document:

| Goal | Why it matters here |
|---|---|
| **Tenant-isolation safety** | Highest blast-radius mistake category for a multi-tenant SaaS product; legacy had zero precedent (it was single-tenant), so there is no institutional muscle memory to lean on — enforcement must be structural, not cultural. |
| **Versioning integrity** | Legacy's single most consequential confirmed gap (`forms.version` is a free-text display string with no FK linkage); this must be structural from day one, not retrofitted. |
| **Offline-first correctness** | Genuinely new engineering (legacy's only "offline" story was print-and-photograph); idempotency and conflict handling must be correct on day one, not iterated into correctness later. |
| **One unified data-entry path** | Legacy's four divergent, drifted validation code paths is a named cautionary tale; the Submission Pipeline must be the *only* way data enters the system, from day one, across all six channels. |
| **Extensibility** | New field types, new submission channels, and new integrations must be addable without touching the pipeline's core stages. |
| **Auditability & compliance-readiness** | GDPR/health-data context (M&E use cases) requires PII classification, audit trails, and export/erasure to be architected in, not bolted on. |
| **Accessibility & responsiveness by default** | WCAG AA and mobile-first are build-time constraints on the public runtime, not later polish. |

---

## 2. C4 Context Diagram

The Platform sits between three classes of human/system actors and four external services. Guest/respondent traffic, tenant-admin traffic, and programmatic integration traffic are architecturally distinct from the very first request — this distinction is what drives the Container-level split in §3.

```mermaid
graph TB
  subgraph Actors
    TA["Tenant Admin / Form Owner / Validator<br/>(builds forms, reviews & manages submissions,<br/>manages tenant, billing, integrations)"]
    RG["Respondent / Guest<br/>(fills forms online or offline,<br/>no account required)"]
    IC["Integration / Webhook Consumer<br/>(external system: Zapier, Slack,<br/>Sheets, a customer's own backend)"]
  end

  SYS(("Form-Builder &<br/>Data-Collection Platform"))

  subgraph "External Systems"
    STRIPE["Stripe<br/>(billing & subscriptions)"]
    S3EXT["S3-Compatible Object Storage<br/>(attachments, exports, OCR source images,<br/>XLSForm files)"]
    OCRSVC["OCR Provider<br/>(Google Cloud Vision or equivalent)"]
    EMAILSVC["Transactional Email Provider<br/>(invites, webhook-failure alerts,<br/>export-ready notices)"]
  end

  TA -->|"Builds/publishes forms, reviews submissions,<br/>manages tenant & billing (session-authenticated)"| SYS
  RG -->|"Fills forms (online or offline),<br/>uploads OCR scans, via share link"| SYS
  SYS -->|"Delivers signed webhook events"| IC
  IC -->|"Calls versioned REST API<br/>(API-key authenticated)"| SYS

  SYS -->|"Checkout, subscription & usage sync"| STRIPE
  STRIPE -->|"Payment & invoice webhooks"| SYS
  SYS -->|"Stores/retrieves files<br/>(signed URLs not built, D38: a private disk,<br/>read only through the app)"| S3EXT
  SYS -->|"Submits scanned form images for extraction"| OCRSVC
  OCRSVC -->|"Returns extracted text + per-field confidence scores"| SYS
  SYS -->|"Sends invites, alerts, notifications"| EMAILSVC
```

**Notes on actors:**
- **Tenant Admin** is a role family, not a single role: it encompasses org owners, form builders/owners, and validators/reviewers (the plan's role-aware dashboard already assumes this spread). Fine-grained role definitions belong to the Multi-Tenancy & RBAC Design Doc.
- **Respondent/Guest** may also be an *authenticated* internal staff member doing manual encoding — the same Public Runtime container serves both; the difference is purely in the auth credential presented (see §7).
- **Integration/Webhook Consumer** is bidirectional: it both *receives* webhook deliveries pushed by the Platform and *calls* the REST API directly (e.g., a Zapier polling trigger, a customer's nightly export puller).
- A **Super-admin** (internal platform operator) actor exists but is intentionally omitted from this customer-facing context diagram; it is covered in §5 as a cross-cutting tenancy concern, not a first-class external actor.

---

## 3. C4 Container Diagram

> **Decision**: the Admin/Builder application and the versioned REST API are **one Laravel deployable** (single codebase, single release train), logically separated by route-group/namespace — a modular monolith, not separate microservices. This is consistent with the plan's recommendation to avoid a second unforced architectural bet and with the self-hosted deployment model (**ADR-0005**): one web process group (nginx + PHP-FPM) + one Horizon worker process group + one scheduler + one Reverb process, all built from the same codebase. The Public Runtime SPA/PWA is the one genuinely separate deployable, per the plan's explicit call-out that it must not be Inertia-coupled.

```mermaid
graph TB
  subgraph "Client Devices"
    ADMINBROWSER["Admin/Builder Browser<br/>Inertia v2 + Vue 3 (Composition API) + TypeScript"]
    PUBLICPWA["Public Runtime SPA/PWA<br/>Vue 3 + TypeScript + Dexie.js/IndexedDB + Workbox"]
  end

  subgraph "Form-Builder Platform — Laravel 11/12 (modular monolith, one codebase)"
    ADMINAPP["Admin/Builder Application<br/>(Inertia controllers + Actions/Services)"]
    RESTAPI["Versioned REST API — /api/v1<br/>(Sanctum-authenticated + guest share-token routes)"]
    QUEUE["Queue Workers<br/>(Laravel Horizon supervisors)"]
    SCHED["Scheduler<br/>(Laravel Task Scheduling, cron-driven)"]
    REVERB["Reverb<br/>(WebSocket / realtime server)"]
  end

  subgraph "Data Stores"
    PG[("PostgreSQL<br/>+ Row-Level Security")]
    REDIS[("Redis<br/>cache, queue broker,<br/>rate limits, idempotency dedupe (not built, D38)")]
  end

  subgraph "External Services"
    OBJSTORE[("S3-Compatible<br/>Object Storage")]
    STRIPESVC["Stripe"]
    OCRSVC2["OCR Provider"]
    EMAILSVC2["Email Provider"]
  end

  ADMINBROWSER -->|"HTTPS, session auth, CSRF"| ADMINAPP
  PUBLICPWA -->|"HTTPS REST JSON,<br/>Sanctum token OR guest share-token"| RESTAPI
  PUBLICPWA <-->|"WebSocket: sync-ready triggers"| REVERB
  ADMINBROWSER <-->|"WebSocket: live dashboards,<br/>builder presence"| REVERB

  ADMINAPP -->|"Eloquent ORM<br/>(RLS session var set per request)"| PG
  RESTAPI -->|"Eloquent ORM<br/>(RLS session var set per request)"| PG
  ADMINAPP -->|"sessions, cache, rate limits"| REDIS
  RESTAPI -->|"cache, rate limits,<br/>webhook idempotency dedupe (not built, D38)"| REDIS
  QUEUE -->|"dequeues jobs"| REDIS
  QUEUE -->|"persists job results"| PG
  SCHED -->|"dispatches scheduled jobs<br/>(retry sweeps, usage rollups, retention purges)"| REDIS
  REVERB -->|"pub/sub backplane"| REDIS

  ADMINAPP -.->|"dispatches: exports, OCR jobs,<br/>notifications"| REDIS
  RESTAPI -.->|"dispatches: async pipeline stages,<br/>sync replay, webhook deliveries"| REDIS

  QUEUE -->|"read/write attachments, exports,<br/>XLSForm files"| OBJSTORE
  QUEUE -->|"submits scanned images"| OCRSVC2
  QUEUE -->|"sends webhook HTTP POSTs, emails"| EMAILSVC2
  ADMINAPP -->|"checkout/portal, plan sync"| STRIPESVC
  STRIPESVC -->|"billing webhooks"| RESTAPI
```

**Container responsibilities:**

| Container | Responsibility | Notes |
|---|---|---|
| Admin/Builder Application | Form builder UI, submission review/inbox, dashboards, tenant/user/role management, billing UI | Inertia server-rendered; same-origin session auth; never consumed cross-domain. |
| Versioned REST API (`/api/v1`) | All programmatic access: Public Runtime, offline sync, integrations, webhooks-in (Stripe) | The *only* Platform-owned surface with an OpenAPI 3.1 contract; embeds and third-party integrations depend on its stability. |
| Queue Workers | Async execution of pipeline post-persist stages, exports, OCR extraction calls, webhook delivery, notification sending | **As of ADR-0007: the `database` queue driver on Postgres, driven by a plain `queue:work` process — Horizon is deferred, not adopted.** Horizon's per-queue observability (depth, throughput, failed jobs) that the Observability doc assumes is therefore **not built**; ADR-0007 §D12's structured `failed()` logging is the interim contract. Tenant-scoped jobs extend `TenantAwareJob`; cross-tenant work is a `MaintenanceJob` (ADR-0007 §D2/§D3). |
| Scheduler | Cron-driven periodic jobs: webhook retry sweep, usage-counter rollups, subscription reconciliation, data-retention purges | ~~**Not yet implemented — specified by ADR-0007.** `routes/console.php` is stock and there is no `withSchedule`;~~ ✅ **Built in H2 (corrected by `M94`):** `routes/console.php` declares seven `Schedule::job(...)` entries — failed-job pruning, the usage-counter rollup, the expired-draft reaper, the scheduled-form sweep, the webhook retry sweep, connector token refresh and custom-domain verification — and deliberately no `withSchedule`; `schedule:run` runs every minute, each scheduled task dispatching to the queue rather than running inline, so a slow task can't block the scheduler tick. Subscription reconciliation and data-retention purges are not among the seven; the purge is the ledger row on NFR §8's soft-delete grace period. |
| Reverb | Realtime channel server for live dashboards, builder presence, and "your queued submissions can now sync" push triggers to the PWA | Treated as a UX enhancement, not a hard dependency — see Risk R10 in §9. |
| PostgreSQL | System of record; RLS-enforced tenant isolation; JSONB for submission payloads **plus the typed `submission_answer_index` projection for queryable fields**; PostGIS for geo field types (Phase 2) | See §5 for RLS mechanics. **Corrected 2026-08-03 (ADR-0011):** this row previously read "JSONB+GIN". No GIN index exists on `submission_answers.answers` — the hybrid model's read path is carried by the typed projection and by whole-document reads. See ADR-0001's implementation-status note. |
| Redis | Cache, rate limiting, webhook idempotency dedupe cache, Reverb pub/sub backplane — the dedupe cache and the Reverb backplane **not built (`D38`)**: webhook deliveries are deduplicated by the `webhook_deliveries` unique key on endpoint and event, and nothing broadcasts | **No longer the queue broker as of ADR-0007 §D1** — the queue runs on Postgres via the `database` driver; Redis+Horizon is the documented upgrade path, not the current state. Single Redis instance is sufficient at MVP scale; can be split (cache vs. pub/sub) later without app changes since each use goes through its own Laravel config connection name. |
| Object Storage (S3-compatible) | Attachments, async export files, OCR source images, XLSForm import/export files | Namespaced `tenants/{tenant_id}/...`; see §5. |

---

## 4. Component-Level Detail

Per the plan's explicit scoping (§4 item 4), component-level diagrams are provided for exactly three components: the Submission Pipeline, the Offline Sync Engine, and the Expression Evaluator. These are the three pieces of new engineering with the highest correctness risk and the least legacy precedent to lean on safely.

### 4.1 Submission Pipeline

The Submission Pipeline is the single, unified code path through which **every** submission enters the system, regardless of channel. This directly reimplements and generalizes legacy's confirmed-good `SubmissionPipeline.php` (validate → integrity → semantic → persist), but — unlike legacy, where this consolidation happened only *after* four divergent per-channel paths had already drifted apart — it is built as the only path from day one, across all six channels: manual encoding, guest link, OCR-single, OCR-linelist, offline-sync replay, and API/bulk import.

```mermaid
flowchart LR
  M["Manual Encoding"] --> ADAPT
  G["Guest Link Submission"] --> ADAPT
  O1["OCR — Single Form"] --> ADAPT
  O2["OCR — Linelist / Batch"] --> ADAPT
  OF["Offline Sync Replay"] --> ADAPT
  AI["API / Bulk Import"] --> ADAPT
  ADAPT["Channel Adapter<br/>(normalizes each channel's input<br/>into one SubmissionPayload DTO)"] --> PIPE
  PIPE["Unified SubmissionPipeline<br/>Validate → Integrity → Semantic → Persist"] --> SUB[("submissions +<br/>submission_answers")]
  PIPE --> EVT["Domain Events<br/>(SubmissionCreated, SubmissionUpdated)"]
  EVT --> WH["Webhook Dispatch"]
  EVT --> RT["Realtime Dashboard Push (Reverb)"]
```

Each channel's adapter is responsible only for translating its native input shape (an HTTP form-encoded request, an OCR extraction result, a batch of queued offline records, a bulk-import row) into the same `SubmissionPayload` DTO (`form_version_id`, `answers`, `attachments`, `source`, `client_submission_uuid`, actor context). The adapter never performs validation itself — that discipline is what prevents the four-divergent-paths failure mode from recurring.

```mermaid
sequenceDiagram
  participant Channel as Channel Adapter
  participant Pipeline as SubmissionPipeline
  participant Val as Stage 1 — Structural Validation
  participant Int as Stage 2 — Integrity Passes
  participant Sem as Stage 3 — Semantic Validation<br/>(Expression Evaluator)
  participant Persist as Stage 4 — Transactional Persist
  participant DB as PostgreSQL
  participant Q as Queue (post-commit)

  Channel->>Pipeline: submit(SubmissionPayload, form_version_id)
  Pipeline->>Val: run(payload) — Laravel Form Request rules,<br/>type coercion, required-field presence
  alt structural failure
    Val-->>Pipeline: ValidationException(field errors)
    Pipeline-->>Channel: 422 + field-level errors
  else structural pass
    Val-->>Pipeline: ok
    Pipeline->>Int: run(payload) — repeat-instance counts vs.<br/>min/max, attachment presence, cross-table consistency
    alt integrity failure
      Int-->>Pipeline: IntegrityException
      Pipeline-->>Channel: 422 + integrity errors
    else integrity pass
      Int-->>Pipeline: ok
      Pipeline->>Sem: evaluate relevant / constraint / calculate<br/>expressions against current answer context
      alt constraint violated or relevant mismatch
        Sem-->>Pipeline: SemanticException(error_message)
        Pipeline-->>Channel: 422 + semantic errors
      else semantic pass
        Sem-->>Pipeline: ok (+ computed calculated-field values)
        Pipeline->>Persist: persist(payload)
        Persist->>DB: BEGIN
        Persist->>DB: INSERT submissions (FK: form_version_id)
        Persist->>DB: INSERT submission_answers (JSONB incl. repeat-group instance arrays + typed projection)
        Persist->>DB: INSERT attachments (linked, if any)
        Persist->>DB: INSERT audit record (Auditable trait)
        Persist->>DB: COMMIT
        Persist->>Q: dispatch SubmissionCreated (post-commit only)
        Persist-->>Pipeline: Submission
        Pipeline-->>Channel: 201 Created + submission_id
      end
    end
  end
```

**Design notes:**
- **Post-commit event dispatch is mandatory, not incidental.** Domain events (which drive webhook delivery and realtime pushes) are raised only after the enclosing transaction commits — never delivering a webhook for a submission that subsequently rolls back.
- **OCR channels never auto-commit low-confidence data.** OCR-single and OCR-linelist route through a confidence-scored review-and-correct screen (owned by the OCR Pipeline Design Doc) *before* the adapter ever calls the pipeline — by the time the pipeline sees the payload, it is being asserted as final, human-reviewed data, and is validated with exactly the same rigor as manual encoding. This is what prevents OCR from becoming a way to bypass semantic validation.
- **Idempotency is a pipeline-level concern, not a channel-level one.** `client_submission_uuid` uniqueness (`tenant_id`, `client_submission_uuid`) is checked as part of Stage 2 (Integrity) for any channel that supplies one (offline-sync replay, and optionally API import) — a duplicate replay is treated as a successful no-op, not an error (see §4.2).
- **Linelist batches fan out to N independent pipeline invocations**, one per detected row, each with its own `client_submission_uuid`; a partial failure (e.g., row 7 of 40 fails semantic validation) does not roll back the other 39 — each row's outcome is tracked independently in the review UI.

### 4.2 Offline Sync Engine

This is the most genuinely greenfield component in the system — legacy's only "offline" story was print-blank-PDF → fill on paper → photograph → OCR extraction, a fundamentally different model from "fill digitally offline, queue, sync." The architecture follows the plan's three-layer design: service worker (cache-first assets, network-first API data), IndexedDB via Dexie.js as the client's source of truth, and the Background Sync API to replay the queue on reconnect.

```mermaid
sequenceDiagram
  participant U as Respondent (Device)
  participant SW as Service Worker
  participant IDB as IndexedDB (Dexie)
  participant API as REST API

  Note over U,API: Online — first visit / periodic refresh
  U->>SW: Open form (share link or installed PWA)
  SW->>API: GET /api/v1/sync/manifest?form_version_id=...
  API-->>SW: pinned form_version schema + choice lists + media refs
  SW->>IDB: cache schema, assets, choice lists (keyed by form_version_id)

  Note over U,IDB: Offline — filling
  U->>IDB: save draft answers per field (autosave)
  U->>IDB: finalize submission → client generates client_submission_uuid
  IDB->>IDB: enqueue in outbox (status = pending)
  SW->>SW: register Background Sync event

  Note over SW,API: Reconnect
  SW->>API: POST /api/v1/sync/submissions (batch, idempotent)
  API->>API: check (tenant_id, client_submission_uuid) uniqueness
  alt new submission
    API->>API: run through SubmissionPipeline (§4.1)
    API-->>SW: 201 Created (server submission id)
    SW->>IDB: mark outbox row synced, remove from queue
  else duplicate replay (e.g., prior ack was lost)
    API-->>SW: 200 OK (already processed — idempotent no-op)
    SW->>IDB: mark outbox row synced
  else genuine concurrent-edit conflict detected
    API-->>SW: 409 Conflict
    SW->>IDB: flag row for manual merge review
    SW-->>U: prompt: resolve conflict
  end
  SW->>API: upload queued media attachments<br/>(resumable, per-file retry)
  API-->>SW: 201 Created (attachment id) or resume token
```

**Design notes:**
- **Versioning and offline sync directly reinforce each other.** Because the manifest pins to a specific `form_version_id`, a device that downloaded version 3 keeps collecting safely against version 3 even after the tenant republishes version 4 on the server — no mid-collection schema surprise is possible. See §6.
- **Server timestamp is authoritative for ordering**; the client-supplied timestamp is stored but treated as informational only, since offline device clocks cannot be trusted for conflict resolution.
- **Conflict policy is deliberately simple for MVP**: last-write-wins via server timestamp for the dominant single-device-per-respondent case; a genuine concurrent edit (same `client_submission_uuid` resubmitted with materially different answers, or an authenticated-encoder edit racing an offline replay of the same record) surfaces a 409 for manual merge rather than silently resolving. CRDT-based merge is explicitly deferred (per the plan) unless concurrent multi-device editing of the same record proves common in practice.
- **Media attachments sync independently of the submission record itself**, using resumable multipart upload with per-chunk retry, and are only linked to the submission once both sides confirm receipt — this avoids a large photo/video upload blocking or corrupting the (much smaller, higher-priority) structured-answer replay.
- > **Decision (not pinned by the plan):** after 5 silent Background-Sync retry cycles without success, the client surfaces a "needs attention" banner rather than retrying invisibly forever — silent indefinite failure is a worse offline UX failure mode than an occasional interruption.
- > **Decision (not pinned by the plan):** client-generated identifiers use a time-sortable format (e.g., UUIDv7/ULID) rather than random UUIDv4, both to minimize collision probability across many offline devices and to make the eventual `client_submission_uuid` useful for coarse chronological ordering during conflict review.

### 4.3 Expression Evaluator

> **Confirmed by ADR-0004 (Accepted 2026-07-09 — build custom).** The build-vs-buy spike chose *custom*: neither SurveyJS nor Form.io offers a **PHP** evaluator behaviorally identical to its JS engine, so the two-engine (TypeScript + PHP) golden-file-locked design below — which is only cleanly achievable when we control both engines — stands as the authoritative approach. (Risk R7 resolved.)
>
> **Implementation status (2026-07-11).** The engine ships and is at **grammar v2.0** (`ExpressionEvaluator::GRAMMAR_VERSION` / `resources/public-runtime/engine` `GRAMMAR_VERSION`, held byte-identical by the shared `tests/golden/**` suite run through both engines — **261 expression + 180 validation vectors** (M131 added six rule-group vectors, `M133` two linked-choice vectors, and `M134` three that pass a field comparison while the compared question is blank, a `temporal` file in each corpus, 37 and 9, and six `whole_number` vectors; `M177` five `visibility` vectors pinning Show to respondents — a question set to Never raises no error nobody could repair, is still pruned, and enforces no repeat minimum, and a calculation set to Always still computes; `M178` six for the two new field comparisons, `at_least_field` / `at_most_field` — equal passes, past the limit fails, a blank compared question passes — seven pinning that an expression rule comparing with a blank answer lets the answer through, and two leak guards pinning that a relevance condition and a `required_if` still read a blank as false; and an 11-vector `constraint.json` in the expression corpus, run in a new `eval: "constraint"` mode both runners now dispatch exhaustively) — the validation suite moved off 106 in H7, the first increment since the corpora were frozen to deliberately EXTEND one (8 vectors pinning that a `hidden` field produces no respondent-facing error in either engine), and `M124` extended both (the yes/no note below); per each suite's own `manifest.json`, which both runners assert per vector; H6a added a third, independently versioned corpus beside them, which H6b took dual-engine and grew to **76 template vectors**). Increment F2/F3 landed v1.0 (`= != > <`, `and`/`or`/`not()`, `selected()`); Increment G1 added repeat-instance scoping; **Increment G3 (PR #29) added the rest of the grammar below**: arithmetic `+ - * /`, the `>=`/`<=` comparators, and the value function library `if()`/`count()` (over G1 repeat instances + multi-select)/`int()`/`today()`/`now()`, plus `calculate` → `SemanticResult.computed` write-back. **One deviation from the design:** `today()`/`now()` read an injected clock on the evaluation context (an ISO-8601 string the caller stamps) so the two engines are deterministic and identical; and comparison (`> < >= <=`) was **numeric-only until `M134`**, which added chronological ordering of ISO dates, times and date-times in both engines (`Temporal` / `engine/temporal.ts`, reached only once an operand is not a number, so every vector pinning "a non-numeric operand → false" still holds for every non-temporal operand) — `${appt} >= today()` now holds, equality stays textual (`'09:00' = '09:00:00'` is false), and a naive answer never orders against the UTC `now()` (`D89`). **Phase 3's answer piping does not change this grammar, and H6a shipped without changing it.** It reuses the `${key}` lexeme inside *text* under a separate, versioned template grammar (Doc #26 §2, `TEMPLATE_VERSION` `1.0`) — a template yields text and participates in no evaluation, so `GRAMMAR_VERSION` stays `2.0` and both existing vector suites are untouched (verified at merge: `grammar_version` still appears at exactly 288 sites and neither corpus has a single changed byte). **The 288 figure moved to 296 in H7** — the expression and template corpora stayed byte-untouched, but H7 added 8 vectors to the *validation* corpus, each carrying `"grammar_version": "2.0"`. Read the invariant as written: the corpora are byte-untouched unless an increment deliberately extends one and says so. A changed count with no such note is drift. **It moved to 350 in `M124`, which says so here:** 33 expression vectors (`yes-no.json`) and 21 validation vectors (`yes_no.json`) pin how a yes/no answer — a boolean on the server, and since `M124` in Stage 3 of both engines whichever form the client sent — compares with what an author wrote: `= 'yes'` holds for a Yes, `= 'no'` for a No, and an unanswered question equals neither (`R-9f296f7e`). No syntax changed, so `GRAMMAR_VERSION` stays `2.0`; every pre-existing vector is byte-identical. **It is 413 after `M134`** — `M131`'s six, `M133`'s two and `M134`'s eighteen validation vectors and `M134`'s 37 expression vectors, each a deliberate extension named beside the totals above. **It is 418 after `M177`**, whose five `visibility` vectors are the deliberate extension named above. **It is 443 after `M178`** — its fourteen validation and eleven expression vectors, named above. **It is 556 after `M180`** (361 expression + 195 validation) — fifteen validation vectors of a calculation read by conditions and rules, a `date-functions` file of 50 and a `math-functions` file of 35, and fifteen parse errors; the template corpus grew by twelve vectors of a calculation shown by its Type. **`M178` is also the first change to what a comparison MEANS since `M134`, and it is confined to one caller:** `ExpressionEvaluator::evaluateConstraint()` (and its TypeScript twin), which only a validation rule's own expression row calls, walks the boolean spine three-valued — an ordering comparison with a blank side (empty, or the NaN arithmetic over a blank yields) is *unknown*, `not`/`and`/`or` follow Kleene's rules, every other node is today's `toBool(eval(node))` — and the rule passes unless the result is definitely false. The result is therefore always either today's verdict or *unknown*, so the change can only remove a refusal, never add one (`. >= 0 and . <= ${q}` still refuses −1 while `q` is blank; `not(. > ${q})` cannot invert the pass). Relevance, skip, Required when, calculations and automations keep `evaluateBoolean()`, and every pre-existing vector is byte-identical (`R-917496f9`). An `if()` needs no arm: the grammar keeps its branches to values, so a comparison can only sit in its condition, which stays two-valued. **Phase 3's workflow branching does not change this grammar either** (Doc #27 §1, ratifying the 2026-07-21 decision): branching is relevance-derived step-skipping over the existing section sequence, not a goto, so there is no `ExpressionKind::Branch`, no new AST node, no evaluator-mirror change and no new vectors — `ExpressionKind` stays at exactly three cases, `GRAMMAR_VERSION` stays `2.0`, and all four corpora stayed byte-untouched by it, at the 296 `grammar_version` sites they held then. ~~**One live deviation Doc #27 §3.4 records against this paragraph:** the injected clock is stamped by the PHP caller on every path, but the guest SPA's `toSemanticInput()` never passes one, so `today()`/`now()` resolve to ABSENT client-side while the server evaluates against a real clock.~~ **CLOSED in H21a**: `toSemanticInput()` gained an optional `now`, and `App.vue` stamps the device clock once per session via `isoClock()` — in PHP's exact `Carbon::toIso8601String()` shape (`2026-08-01T12:34:56+00:00`, seconds precision, explicit offset, never `Z`), **in UTC**, because the server re-validates at submit under its own UTC clock and a local offset would make `today()` disagree across the evening window in every UTC+ zone. The format is itself a mirror surface: both engines return the injected clock verbatim from `now()`, so `new Date().toISOString()` would have opened a fresh divergence. **Doc #27 amendment A1 corrects that section's motivating example in passing** — `${event_date} >= today()` was then always-false in BOTH engines, because ordering was numeric-only and `NUMERIC_RE` rejects an ISO date (until `M134`, above). What the fix actually restores is equality against the clock (`= today()` was true client-side precisely when the operand was EMPTY), `count()`, `if()` and `int()`. **`M180` (`R-39dbce5b`, `D149`) is the next change to what an expression MEANS:** a calculation is worked out in dependency order (`CalculationOrder` / `calculation-order.ts`, one shared fixture) and every condition and rule reads its value — inside the relevance fixed point over the raw repeat instances, as the formula written inline would read them, and by every rule over the final values; a self-reference, a cycle and anything downstream of one is never worked out, and publish refuses the first two (`calculation_cycle`). It adds `date_diff()`, `date_add()`, `age()` (whole completed units, `D155`, on `Temporal`'s integer calendar), `round()` (half away from zero on the shortest decimal — one result on both engines), the variadic `sum()` and `concat()` (`D156`) and `coalesce()`, with no grammar bump (the `M134` precedent). **And `D153` moved the clock:** both sides now stamp the FORM'S zone (`App\Support\Forms\FormClock`, `isoClock(at, zone)`), so `today()` is the form's calendar day — before, it was the UTC day, and yesterday in Manila until 08:00 — and the two still agree, which was the reason for UTC.

Models XLSForm's `relevant`/`constraint`/`calculate` expression grammar (`${field}` references, `if()`, `selected()`, cross-repeat `count()`, `today()`, `now()` — and, since `M180`, `sum()`, `round()`, `coalesce()`, `concat()`, `date_diff()`, `date_add()` and `age()` — arithmetic/comparison/logical operators), carried forward as a first-class engine per the plan — both because it is confirmed valuable in legacy and because it is a concrete Kobo/ODK/SurveyCTO migration lever via bidirectional XLSForm import/export. One grammar and one pair of engines (TypeScript/PHP, below) serves all three expression kinds, but each kind is stored in a different column per the Data Dictionary — **not** all three in `form_field_validations` as a single flat concept: `relevant` lives directly on `form_fields.relevant_expression` (and `form_sections.relevant_expression` for section-level skip logic — which is also, per Doc #27 §3, **the branching primitive**: a Phase-3 "branch" is a predicate on a section node, never an edge between nodes, so it adds no fourth storage location and no fourth expression kind), `constraint` lives in `form_field_validations.expression` (where it supersedes the structured `rule_type`/`operator`/`rule_value` columns when set), and `calculate` lives inside `form_fields.config` as the calculated-type field's formula reference.

```mermaid
flowchart TD
  A["Expression string — three storage locations, one grammar/engine:<br/>relevant → form_fields.relevant_expression (field) / form_sections.relevant_expression (section)<br/>constraint → form_field_validations.expression (supersedes rule_type/operator/rule_value when set)<br/>calculate → form_fields.config.calculated_formula (calculated-type fields only)"] --> B["Parser<br/>(recursive-descent, whitelisted grammar — no eval())"]
  B --> C["AST — cached per form_version<br/>(expressions are immutable once a version is published)"]
  C --> H["Tree-Walking Interpreter"]
  D["Evaluation context"] --> H
  E["Current flat answers"] --> D
  F["Repeat-instance scope<br/>(current + sibling instances, cross-repeat count())"] --> D
  G["Whitelisted function library<br/>if(), selected(), count(), int(), today(), now(),<br/>sum(), round(), coalesce(), concat(),<br/>date_diff(), date_add(), age() (M180)<br/>+ arithmetic / comparison / logical operators"] --> D
  H --> I{"Expression type"}
  I -->|relevant| J["bool → show/hide field or section"]
  I -->|constraint| K["bool → pass/fail + error_message"]
  I -->|calculate| L["computed value written into the answer"]

  subgraph "Client — Vue 3 / TypeScript (non-authoritative UX)"
    B
    C
    H
  end
  subgraph "Server — PHP (authoritative)"
    B2["Parser (PHP)"] --> C2["AST"] --> H2["Tree-Walking Interpreter"]
  end
  H2 --> M["Re-evaluated authoritatively inside<br/>SubmissionPipeline Stage 3 (§4.1)"]
  H -.->|"Shared golden-file test-vector suite<br/>keeps both engines behaviorally identical"| H2
```

**Design notes:**
- > **Decision (not pinned by the plan):** the plan states "server-authoritative validation always — client-side is UX sugar only" as a general principle, and separately specifies the expression engine as first-class; this document makes explicit that the expression engine therefore exists as **two behaviorally-identical implementations** — a TypeScript port for live builder-time and respondent-time UX (instant show/hide-as-you-type, inline constraint hints) and the PHP engine as sole authority at submission time. This is the only architecturally consistent reading of both stated principles together, not an invention of new scope.
- **No `eval()`, no dynamic code execution, on either side** — both engines are hand-rolled recursive-descent parsers producing an AST, executed by a tree-walking interpreter over a closed, whitelisted function set. This directly carries forward legacy's confirmed-good `ExpressionEvaluator.php`/`FormulaEvaluator.php` no-`eval()` discipline (also referenced in the plan's Security & Threat Model scope as "expression-engine sandboxing").
- **ASTs are cached per `form_version_id`**, not re-parsed per submission — a direct consequence of immutable versioning (§6): once a version is published, its expressions never change, so parse results can be cached indefinitely (invalidated only when a new version publishes).
- **Cross-repeat aggregate functions** (`count()` over a repeat group's instances, sum-style calculated fields referencing repeat data) resolve against the specific submission's repeat-instance elements within the `submission_answers` JSONB array, scoped correctly even mid-fill (before a submission is persisted, evaluated against the in-progress client-side answer set).
- **Drift between the two engines is treated as a production defect, not an acceptable UX inconsistency** — see Risk R3 in §9 for the mitigation (shared golden-file test-vector suite consumed by both the PHP and TypeScript test runners in CI).

---

## 5. Multi-Tenancy Architecture

Multi-tenancy is architected as a system-wide constraint enforced independently at every layer a request or job passes through — never relied upon at only one layer — per the plan's explicit instruction. Default posture is a **shared database, shared schema**, with `tenant_id` as the discriminator (right for the large majority of SaaS products at this stage), using **`stancl/tenancy` v4**, with an explicit, non-rewrite escape hatch to isolate specific high-value or compliance-driven tenants later.

| # | Layer | Enforcement Mechanism | Failure Mode It Backstops |
|---|---|---|---|
| 1 | **Routing / DNS** | Tenant resolved from subdomain (`{tenant}.app.<domain>`) by an `IdentifyTenant` middleware that runs before session, auth, or any business logic. | A request being handled under the wrong (or no) tenant context from the very first line of application code. |
| 2 | **Identity & session** | Users belong to tenants via a pivot; Spatie Laravel-Permission's "teams" feature is keyed by `tenant_id`; the active tenant is carried as an explicit claim in the session/token. | A user authenticated against Tenant A silently exercising permissions scoped to Tenant B. |
| 3 | **Application / query (Eloquent)** | A `BelongsToTenant` trait + global `TenantScope` auto-applies `tenant_id = ?` to every query against tenant-owned models. | A developer forgetting a manual `where('tenant_id', ...)` clause on a new query. |
| 4 | **Database (Postgres RLS)** | A Row-Level Security policy on every tenant-scoped table, keyed off `current_setting('app.current_tenant_id')`; the application's DB role has RLS applied to it (explicitly **not** a superuser / `BYPASSRLS` role). | The ultimate defense-in-depth backstop — a raw SQL query, an ORM bug, a forgotten scope, or a compromised application code path still cannot read or write another tenant's rows, because the database itself refuses. Legacy had no equivalent of this layer at all. |
| 5 | **Background jobs / queue** | `tenant_id` is serialized into every queued job's payload; the `TenantAwareJob` base class asserts it is a uuid and re-establishes the RLS session variable inside `DB::transaction` as the first act of `handle()`, and a queue-event listener flushes the process-lifetime tenant statics on **both** edges of every job (ADR-0007 §D2/§D4). *Mechanism corrected 2026-07-21: this row previously described a "job middleware", which was never built — the sole existing job re-established context inline and nothing reset the statics between jobs.* | Queue workers execute outside the HTTP request lifecycle, so without this a job silently runs with no tenant context — or worse, leftover context from a previous job on a reused worker process. **That second failure mode was live until ADR-0007** — see its §Context item 6. |
| 6 | **Object storage** | S3 keys namespaced `tenants/{tenant_id}/...`; every presigned URL is generated per-request and re-validates the requesting user's tenant against the attachment record's own `tenant_id` before signing. ⚠️ **Not built as described (`D38`'s convention; `M261`, `R-77d8bbff`):** nothing is presigned and there is no S3 store. Files sit on the private local disk under the same `tenants/{tenant_id}/...` keys, and the only read is `GET /attachments/{attachment}`, behind session authentication, the workspace's RLS context and `can:view,attachment` — `docs/security-threat-model.md` §6. | A guessable or leaked object key, or a stale cached URL, exposing another tenant's files. |
| 7 | **Cache & rate limiting (Redis)** | Cache keys namespaced `tenant:{tenant_id}:...`. **Rate limiting is two distinct mechanisms, and only the second is per-tenant:** (a) the **HTTP limiters** as built key on token-hash or IP, *not* tenant (`AppServiceProvider:105-127`) — deliberately, since `throttle:api` sorts ahead of auth so `$request->user()` is unresolved at that point; (b) the **per-tenant job-rate ceiling** (ADR-0007 §D9) is job middleware keyed `tenant:{id}:queue:{name}`, counting job executions rather than requests. | Cache-key collisions leaking data between tenants; one noisy tenant exhausting a shared rate-limit budget that starves every other tenant. |
| 8 | **Realtime (Reverb)** | Private/presence channels named `tenant.{tenant_id}.*`; the channel-authorization callback checks tenant membership before permitting a subscribe. | A WebSocket client subscribing to another tenant's live dashboard feed or sync-trigger channel. |
| 9 | **Public / guest endpoints** | Tenant is resolved from the form's signed share token (not session, not subdomain), since guests have no tenant membership; the token embeds `tenant_id` + `form_id` + `form_version_id` and is signature/expiry/revocation-checked before the RLS session variable is set for that request. | A guest link being replayed against a different tenant's data, or a forged/tampered token. |
| 10 | **Super-admin** | An explicit `users.is_super_admin` boolean, gated by a dedicated Gate/Policy; used only for legitimate cross-tenant platform-support tooling; every super-admin action is audited with the acting tenant recorded as platform-level (nullable), never silently inherited. | Legacy's fragile `users.id === 1` convention, duplicated across four code layers, which would silently transfer god-mode privileges if that row were ever deleted and the ID reused. |
| 11 | **Polymorphic associations** | Any "resource belongs to one of several parent types" relationship (e.g., a resource-scoping concept analogous to legacy's catchment-area assignment) uses a real Eloquent `morphTo` (`*_type` + `*_id`), resolved by the framework itself. | A hand-rolled `switch` on a level/type column silently doing the wrong (or nothing at all) for a type nobody added a case for — legacy's confirmed anti-pattern, with no real database FK. |
| 12 | **CI / automated isolation testing** | A dedicated tenant-isolation test pack runs on every PR touching a model or migration: seeds two tenants, attempts every plausible cross-tenant read/write/list operation, and asserts each one fails appropriately (404/403/empty result set). | A regression that passes ordinary feature tests (which typically exercise only one tenant at a time) but silently reintroduces a cross-tenant data leak. |
| 13 | **Isolation tiering (escape hatch)** | Default posture is shared DB/shared schema. **Decided 2026-08-14 by ADR-0017**: should a driver appear, the target is an isolated **schema** in the same instance — a fully separate **database** is rejected for this schema, because login resolves an identity before any tenant exists (`/login` is routed `domain => null`, and `pgsql_auth` exists precisely because the join-shape RLS on `users` fails closed pre-context), and because three RLS policies subquery a neighbouring table, which PostgreSQL cannot express across databases. Not enabled: no bootstrapper runs and no connection is repointed. | Still not a leak-prevention layer. ⚠️ **The escape hatch is narrower than this row implied.** "`stancl/tenancy` supports promoting a tenant" is true of the package and not of this deployment: the stock `PostgreSQLSchemaManager` *replaces* `search_path` rather than prepending `public`, `tenants:migrate` is currently a green no-op pointed at a directory that does not exist, and the app role is `NOCREATEDB` by design. The path is a migration rather than a rewrite, as promised — but it is an increment, not a configuration flag. **P2b / ADR-0018 (2026-08-14) built the FIRST of the three deliverables this hatch depends on** — per-tenant export, as `php artisan tenants:extract`. The other two (import, and a per-tenant migration runner) remain unbuilt, so the hatch is one deliverable less theoretical and is still not reachable. |

> **Decision (not pinned by the plan):** tenant identifiers (`tenants.id`) are **UUIDs**, not auto-incrementing integers, because tenant IDs appear directly in subdomains-adjacent routing metadata, guest share-token payloads, and S3 key prefixes — a UUID avoids enumerability and keeps those surfaces consistent. Internal FK columns elsewhere may still use bigint identity columns for join performance; the definitive primary-key strategy per table is owned by the Data Dictionary.

> **Decision (not pinned by the plan):** the RLS session variable (`app.current_tenant_id`) is set via `SET LOCAL` inside the transaction that wraps each HTTP request/job (via middleware for HTTP, via job middleware for queued work), so it is automatically and safely cleared at transaction/connection-return boundaries rather than leaking across pooled-connection reuse.

---

## 6. Form Versioning Architecture

This is the direct fix for legacy's single most consequential confirmed gap: `forms.version` was a free-text display string, never auto-incremented, never linked to submissions — `form_submissions` FK'd directly to the live, mutable `forms.id`/`indicators.id`, so editing a form after data collection silently corrupted historical meaning. The new model mirrors ODK Central's draft/publish pattern (drafts are free and discardable; only publishing mints a permanent, addressable, immutable version) — an independently confirmed industry pattern for exactly this problem.

### 6.1 Lifecycle

```mermaid
stateDiagram-v2
  [*] --> Draft: Form created
  Draft --> Draft: Autosave builder edits (mutable, in place)
  Draft --> Published: Publish action\n(transactional snapshot + version_number increment)
  Published --> Draft: Edit after publish\n(opens a NEW draft; published row is never touched)
  Draft --> Published: Publish the new draft\n(mints version_number + 1)
  Draft --> Archived: Archive form\n(unpublished draft discarded)
  Published --> Archived: Archive form\n(all published versions retained for FK integrity)
  Archived --> [*]

  note right of Published
    Immutable once published.
    submissions.form_version_id FKs
    here and is never rewritten,
    even across future publishes.
  end note
```

### 6.2 Mechanics

1. **Exactly one mutable draft per form.** A form has at most one `form_versions` row with `status = draft`; builder edits (sections, fields, validations) upsert in place against this row's child records (`form_sections`, `form_fields`, `form_field_validations`, all FK'd to the draft's `version_id`).
2. **Publish is a single transaction** that:
   - Snapshots the draft's full structure into `schema_snapshot` (JSONB) on the version row — a denormalized, fast-to-retrieve copy used for rendering and offline manifests — **while the normalized `form_sections`/`form_fields`/`form_field_validations` rows remain independently queryable**, FK'd to that same `version_id`. Both representations are written together so they can never drift. **This snapshot is also, in full, the Phase-3 step model** (Doc #27 §6): the frozen per-section `relevant_expression`, `sequence`, `is_repeatable`, `min_instances`/`max_instances` and each field's `section_key` and sequences are everything a step projection consumes, so workflow branching adds **no new snapshot key and no new freeze step** — the H-map's "frozen into `schema_snapshot`" line item for H21a is discharged by construction.
   - Sets `status = published`, assigns the next monotonic `version_number`, stamps `published_at`/`published_by`.
   - Updates `forms.current_published_version_id` to point at the newly published version.
   - Clones the just-published structure forward into a **brand-new** draft version row, so builder editing can continue immediately without ever disturbing the version that was just published.
3. **Submissions always FK to `form_version_id`**, never to `form_id` directly — this is the specific structural fix for legacy's confirmed bug. A device or session that started against version 3 keeps submitting safely against version 3's schema and expression definitions even after the tenant publishes version 4 (this is exactly what makes offline sync in §4.2 safe across a republish).
4. **A published version's fields are never mutated in place.** Application-layer service methods refuse any update against a `form_fields`/`form_sections`/`form_field_validations` row whose `version_id` belongs to a non-draft version.
   > **Resolved in `docs/form-versioning-schema-migration.md` §2**: the database-level guard extends the existing RLS `INSERT`/`UPDATE`/`DELETE` policies on `form_sections`/`form_fields`/`form_field_validations` with an additional `EXISTS` predicate requiring the parent `form_versions.status = 'draft'`.
   > **Amended by H25 / ADR-0013 (2026-08-05) — the sentence that used to end this note ("not a separate trigger mechanism, so this schema keeps one single DB-level-guard idiom") was true of the CHILD tables and false as a general claim.** RLS covers the three content child tables, as built. It cannot cover the **`form_versions` row itself**, whose own policy leaves `UPDATE` deliberately status-blind so publish can flip `draft → published → superseded` — so every column of a published version was rewritable, including `status` back to `'draft'`, which re-opens all three child tables because their guard keys on exactly that value. A policy sees only OLD in `USING` and only NEW in `WITH CHECK`, and **no clause can compare them**, while a per-column immutability rule *is* an OLD-vs-NEW comparison; a CHECK cannot see OLD either. The parent row is therefore guarded by `form_versions_published_immutable_trg`, the schema's first trigger. The idiom rule is now stated rather than implied: **row-scoped invariants stay RLS; OLD-vs-NEW invariants get a trigger, and this is the only one that qualifies today** (ADR-0013 §D1).
5. **Cross-version analytics align on a stable `form_fields.key`** (a slug preserved across versions for the same logical question), never by rewriting historical submissions to a new schema — a field can be renamed, restyled, or re-validated in a new version while its `key` keeps old and new submissions comparable in aggregate reporting.
6. **Rollback is forward-only.** "Rolling back" to an earlier version's shape is performed by publishing that old snapshot forward as a *new* `version_number` — old version numbers are never resurrected or reused, which keeps every submission's `form_version_id` reference permanently meaningful.
7. **Forms are soft-deleted only**; hard deletion is blocked while any submission references any of the form's versions, preserving referential and audit integrity.
8. > **Elaborated in `docs/form-versioning-schema-migration.md` §5**: still a Phase 2/3 UX enhancement, not a Phase 1 requirement — but Phase 1 already computes and stores the underlying field/section-level change classification (non-breaking / breaking-but-permitted / fork) on every publish, auto-populating `change_summary` with a plain-text summary even before the interactive diff view exists. **The view was built by `M189` (`D169`, 2026-10-26): the Compare page, from the form hub's Versions panel.**

---

## 7. API & Integration Architecture

A versioned REST API (`/api/v1`) with an OpenAPI 3.1 contract is a first-class deliverable from day one — legacy never had one (Inertia server-rendered pages plus a handful of small JSON endpoints), which cannot support an offline client, third-party embeds, and integrations simultaneously.

### 7.1 REST Resources

| Resource group | Representative endpoints | Purpose | Typical caller(s) |
|---|---|---|---|
| Auth & API keys | `POST /api/v1/auth/tokens` — **implemented**, with `GET` to list and `DELETE /api/v1/auth/tokens/{id}` to revoke | Issue Sanctum personal access tokens (scoped "API keys") | Tenant Admin (issues), Integration Consumer (uses) |
| Tenant | `GET/PATCH /api/v1/tenant` — `GET` **implemented**; `PATCH` **not built (`D38`)**: branding is edited in the tenant-web app's settings | Current tenant profile, branding, locale/settings | Admin App |
| Forms | `GET/POST /api/v1/forms`, `GET/PATCH/DELETE /api/v1/forms/{form}` — the two `GET`s **implemented (Increment E)**; `POST`, `PATCH` and `DELETE` **not built (`D38`)**: the tenant-web app creates, edits and archives forms | CRUD on the durable form record (metadata, guest-access config, capability flags) | Admin App, Integration Consumer |
| Form versions | `GET /api/v1/forms/{form}/versions`, `POST /api/v1/forms/{form}/versions/{version}/publish` — **implemented**, with `GET /api/v1/forms/{form}/versions/{version}` to inspect one | List/inspect immutable versions; publish the current draft | Admin App |
| Form draft | `GET/PATCH /api/v1/forms/{form}/draft`, `.../sections`, `.../fields`, `.../fields/{field}/validations` — **not built (`D38`)**: sections and fields have tenant-web twins only, the draft is read through the builder page, and validations are saved inline with their field rather than as a resource | Builder CRUD against the single mutable draft | Admin App |
| XLSForm interop | `GET /api/v1/forms/{form}/versions/{version}/xlsform`, `POST /api/v1/forms/{form}/draft/xlsform-import` — **implemented** | Bidirectional XLSForm exchange (full mapping in the XLSForm Interop Spec) | Admin App, Integration Consumer |
| Public form schema | `GET /api/v1/public/f/{shareToken}` — **implemented (Increment F5)** | Fetch the pinned `form_version` schema for rendering | Public Runtime (guest) |
| Submissions | `POST /api/v1/public/f/{shareToken}/submissions` (guest — **implemented F5**), `POST /api/v1/forms/{form}/submissions` (manual/API — **not built (`D38`)**: staff encode in the tenant-web app), `GET/PATCH/DELETE /api/v1/submissions/{submission}` (**not built (`D38`)**; only `POST /api/v1/submissions/{submission}/promote` exists) | Create/list/review submissions through the unified pipeline (§4.1) | All caller types |
| Sync | `GET /api/v1/sync/manifest`, `POST /api/v1/sync/submissions` (batch) — **implemented** | Offline-first manifest fetch + idempotent batch replay (§4.2) | Public Runtime (PWA) |
| Attachments | `POST /api/v1/submissions/{submission}/attachments`, `GET /api/v1/attachments/{attachment}` (signed redirect) — **not built (`D38`)**: a guest uploads through `POST /api/v1/public/f/{shareToken}/attachments`, and staff upload and read files in the tenant-web app | Upload/retrieve polymorphic attachments | Public Runtime, Admin App |
| Exports | `POST /api/v1/forms/{form}/exports`, `GET /api/v1/exports/{export}` — **not built (`D38`)**: there is no `exports` job row; the `exports` queue and `export_artifact` storage ship, used only by the single-submission PDF, and the tenant-web app streams a form's CSV/XLSX download | Async chunked export job lifecycle | Admin App, Integration Consumer |
| OCR intake | `POST /api/v1/forms/{form}/ocr/single`, `POST /api/v1/forms/{form}/ocr/linelist`, `GET /api/v1/ocr/jobs/{job}` — **not built (`D38`)**: single-form scans are uploaded and reviewed in the tenant-web app, and the linelist channel is queued as `ocr-linelist` | Submit scans; poll extraction/review status | Admin App |
| Field library & templates | `GET/POST /api/v1/field-library`, `GET/POST /api/v1/form-templates` — **implemented** | Reusable question/form blueprints | Admin App |
| Webhook endpoints | `GET/POST /api/v1/webhooks`, `GET/PATCH/DELETE /api/v1/webhooks/{webhookEndpoint}`, `POST /api/v1/webhooks/{webhookEndpoint}/test`, `POST /api/v1/webhooks/{webhookEndpoint}/rotate-secret` — **implemented (H13a)**; this row named a `/webhooks/endpoints` segment that never existed until `M230` | Tenant-configured webhook subscriptions | Admin App, Integration Consumer |
| Webhook deliveries | `GET /api/v1/webhooks/{webhookEndpoint}/deliveries`, `POST /api/v1/webhooks/{webhookEndpoint}/deliveries/{webhookDelivery}/redeliver` — **implemented, per endpoint** (H13a, H13b): there is no flat listing across endpoints, which `R-c8c8da76` keeps as a question | Delivery observability + manual redelivery | Admin App |
| Users & roles | `GET/POST /api/v1/users`, `/api/v1/roles` — **not built (`D38`)**: members are managed in the tenant-web app; kept because this forward reference is why roles use UUIDv7 keys (`docs/multi-tenancy-rbac-design.md` §4) | Tenant membership + Spatie-permission role assignment | Admin App |
| Subscription | `GET /api/v1/subscription` — **not built (`D38`)**: no `/api/v1` route reads the plan | Read current plan/quota (billing *actions* remain Cashier-driven Admin UI) | Admin App, Integration Consumer |
| Audit log | `GET /api/v1/audits` — **implemented** | Query the audit trail for a given resource | Admin App |

### 7.2 Authentication Per Caller Type

| Caller type | Credential | Notes |
|---|---|---|
| **Admin/Builder App** (tenant admin, in-browser) | Stateful session cookie + CSRF token | Standard Laravel session auth; Inertia is same-origin server-rendered, so Sanctum's SPA cross-domain mode is unnecessary here. Tenant resolved from subdomain + the authenticated user's tenant membership. |
| **Public Runtime — Guest respondent** | A signed, expiring share token scoped to exactly one `form_version_id` (embeds `tenant_id` + `form_id` + `form_version_id`) | No account, no session. Verified on every request: signature, expiry, and tenant/form/version match. Rate-limited per token and per IP. Optional single-use flag for invite-style distribution, configurable per tenant. **Implemented in F5** as an HMAC-SHA256 token minted at `GET /f/{slug}` on the tenant subdomain (`public_slug` is per-tenant); the token then carries tenant context to the subdomain-less `/api/v1/public` endpoints. F5 ships **reusable-until-expiry (24h default)**; the single-use flag needs persistence and is deferred. A republish is rejected at submit with `409 form_updated` (the SPA re-mints), keeping the shared pipeline strict. |
| **Public Runtime — Authenticated respondent** (e.g., internal staff doing offline manual encoding) | Sanctum personal access token, issued at login, stored client-side in the PWA | Scoped to the user's tenant + abilities; distinct from the guest-token path even though both use the same Public Runtime container. |
| **Integration / Webhook Consumer** (calling the API) | Sanctum personal access token ("API key"), scoped by ability (e.g., `read:submissions`, `write:forms`) | One key per integration, tenant-scoped, rotatable/revocable from the Admin UI, rate-limited per token. |
| **Stripe → Platform** (inbound billing webhooks) | Stripe webhook signature verification (Cashier's built-in signing-secret check) | Not a Sanctum-authenticated caller; verified via HMAC signature over the raw payload, per Stripe's standard mechanism. |
| **Platform → Integration Consumer** (outbound webhook deliveries) | HMAC-SHA256 signature (`X-Webhook-Signature` header), computed from a per-endpoint shared secret + timestamp | The inverse trust direction from the rows above — lets the receiving system verify the delivery genuinely originated from the Platform. Secret rotation supported with a dual-secret grace period (no downtime). ⚠️ **During that window the header carries TWO comma-joined `sha256=<hex>` values, current first** — a receiver must split on `,` and accept if any matches, or it will reject every delivery from the moment a tenant first rotates. The wire format and the reasoning are in `docs/webhook-integration-design.md` §5. |

### 7.3 Export Modes

- **Async / queued export** (the default for anything non-trivial) — **not built (`D38`)**: there is no `exports` job row and nothing broadcasts; only the single-submission PDF runs on the `exports` queue, and its link is emailed when ready. As designed: requests create an `exports` job row (`status = queued`); a Horizon worker streams/chunks the query (never loading the full submission set into memory — carrying forward legacy's confirmed-good memory-safe chunked-export pattern) into CSV/XLSX/PDF, writes the result to object storage under `tenants/{tenant}/exports/...`, and returns a signed, expiring download URL. Completion is signaled via email and a realtime (Reverb) push. This is always used for XLSX/PDF (heavier formats) and for any export beyond the cursor-pagination threshold below.
- **Sync / live-connect export** — **not built (`D38`)** on `/api/v1`, which carries no submission export; the tenant-web app streams a form's CSV/XLSX download. As designed: a direct, cursor-paginated JSON/CSV streaming response for small or real-time consumption — e.g., a live Sheets/Airtable connector or a Zapier polling trigger.
  > **Decision (not pinned by the plan; the plan specifies "cursor-based pagination for exports beyond 1000 records" without a hard sync-mode ceiling):** the sync export path is capped at **5,000 rows or 30 seconds of processing, whichever comes first**; beyond that the API returns a structured `422` pointing the caller to the async export endpoint instead. This keeps the sync path bounded and predictable without a separate hard-coded row limit baked into client integrations. **Not built (`D38`)**, like the sync mode itself: no such cap or `422` exists.
- **XLSForm export/import** is treated as a distinct, spec-driven interchange format (not a generic "export mode" alongside CSV/PDF) — `GET .../xlsform` and `POST .../xlsform-import`, fully documented in the XLSForm Interop Spec, and always operating against a specific `form_version` (export) or the current draft (import target).

### 7.4 Webhook Reliability Mechanisms

- **Transactional, post-commit ingestion**: an internal domain event (`SubmissionCreated`, `FormPublished`, etc.) is raised inside the same transaction that persists the triggering write; a transaction-committed listener enqueues one `WebhookDispatch` job per subscribed endpoint — never dispatched pre-commit, so a webhook is never delivered for a write that subsequently rolls back.
- **Idempotency**: every domain event carries a stable `event_id` (UUID, generated once per event, not once per delivery attempt). The `webhook_deliveries` table enforces a unique constraint on `(endpoint_id, event_id)`, preventing duplicate delivery rows even if enqueueing happens twice; the `event_id` is also included in the outbound payload and as a header so the receiving system can dedupe independently. A Redis-backed dedup cache (TTL ~7 days) short-circuits redundant enqueue attempts before they ever reach the durable table.
- **Delivery envelope**: `POST` with the HMAC signature header (§7.2) and a versioned JSON envelope: `{ event_id, event_type, occurred_at, tenant_id, api_version, data }`. A 2xx response within a bounded timeout counts as success; anything else — including a timeout — counts as failure.
  > **Decision (not pinned by the plan):** delivery timeout is set at **10 seconds** (connect + response).
- **Retry with exponential backoff and jitter**: driven by a `next_retry_at` column swept by a scheduled job on the **`scheduled-maintenance`** queue (never a naive immediate re-queue loop). The sweep is a `MaintenanceJob` per ADR-0007 §D3 — it holds no tenant context and fans out per-tenant children — and inherits §D7's `$tries = 1` + `WithoutOverlapping` so a scheduler tick cannot double-sweep. ~~Note the outbound-delivery half is **unbuilt**: there is no first-party outbound HTTP call site in the codebase today (see `docs/webhook-integration-design.md`).~~ ✅ **Corrected by `M94`:** the outbound-delivery half shipped in H13a — `DeliverWebhookJob` re-checks the endpoint against the SSRF blocklist, posts the signed body with redirects off, and records the next retry, and `SweepWebhookRetriesJob` runs every five minutes.
  > **Decision (not pinned by the plan):** starting default retry schedule is **1m → 5m → 30m → 2h → 6h → 12h → 24h → 48h → 72h** (10 attempts total — the initial attempt plus 9 retries, spanning roughly 7 days, matching `webhook_deliveries.max_attempts`'s schema default of 10 in the Data Dictionary), after which the delivery moves to the dead-letter state. This concrete schedule is a starting point to be finalized in the Webhook & Integration Design Doc.
- **Per-endpoint circuit breaker**: after a run of consecutive failures the endpoint is automatically paused, and the tenant admin is notified, preventing a permanently-broken customer endpoint from silently consuming retry/queue capacity indefinitely. Re-enabling is a manual admin action that resets the breaker.
  > **Decision (not pinned by the plan):** the breaker opens after **20 consecutive failures**.
- **Dead-letter queue**: deliveries that exhaust all retries move to a DLQ state, visible in a per-tenant delivery-log UI, with a manual "redeliver" action.
- **Observability**: a per-endpoint delivery log (status, latency, response code/body snippet, attempt count) is surfaced to tenant admins; platform-level metrics (delivery success rate, queue depth, oldest pending delivery) feed the Observability & Incident Response doc's dashboards.
- **SSRF hardening**: endpoint URLs are validated against internal/private IP ranges at creation time (blocked by default; explicitly allow-listable for enterprise/on-prem integration cases).

---

## 8. Technology Stack Summary

| Layer | Technology | Rationale |
|---|---|---|
| Backend framework | **Laravel 11/12, PHP 8.3+** | First-party Horizon (queues), Sanctum (API auth), Cashier (billing), Reverb (realtime) map directly onto this project's hardest problems (multi-tenancy, RBAC, billing, async processing, audit trails) without assembling equivalents from separate packages; matches existing team expertise, avoiding a second unforced bet (new language *and* new domain model) on day one. |
| Multi-tenancy | **stancl/tenancy v4**, single-DB shared schema + `tenant_id` | 2026 production-standard package for exactly this posture; matches consensus guidance to start shared-DB and migrate specific high-value tenants to isolated DBs later without a rewrite. |
| RBAC | **Spatie Laravel-Permission**, tenant-scoped via its "teams" feature | Confirmed-good in legacy; the actual gap was tenant scoping (legacy was single-org) — fixed here, library not replaced. |
| Admin/builder frontend | **Inertia.js v2 + Vue 3 (Composition API) + TypeScript** | Matches existing team skill; TypeScript is a deliberate addition versus legacy (which had none) — nested form-schema data needs typed contracts to stay safe as the builder's data model grows. |
| Public form runtime + offline client | **Separate Vue 3 SPA/PWA on the versioned REST API — deliberately not Inertia** | Inertia has no offline story and cannot be embedded cleanly on third-party domains; this directly fixes legacy's confirmed biggest architectural gap ("no real API, Inertia-only"). |
| Form-rendering engine | **Custom** — decided via **ADR-0004 (Accepted 2026-07-09)** after the Phase-0 spike | Both SurveyJS and Form.io were gate-disqualified: neither natively speaks XLSForm (C1) nor offers a PHP evaluator identical to its JS engine (C2), which server-authoritative validation requires; partial-buy is dominated (the custom builder shipped in Increment D4). See ADR-0004 + `docs/spikes/form-engine-spike-plan.md`; Risk R7 resolved. |
| Database | **PostgreSQL 16+** | Native JSONB + GIN indexing *(the capability the hybrid submission model was chosen for; no GIN index is **built** anywhere — see ADR-0001's implementation-status note, recorded 2026-08-03. J1b added one on each search vector and then **removed both, measured**: on an RLS table PostgreSQL will not promote a non-leakproof clause to an index qual, and `@@`, `LIKE` and `ILIKE` are all non-leakproof, so such an index is unreachable by construction rather than merely unused. This constrains every future indexing decision on an RLS table — see ADR-0001 and `SearchIndexUsageTest`)*, Row-Level Security (tenant-isolation backstop with no MySQL equivalent), PostGIS (legacy only stored geo as unindexed JSON strings). A deliberate departure from legacy's MySQL. |
| Queue / cache | **Queue: the `database` driver on Postgres (ADR-0007 §D1)** · **Cache: Redis** | Legacy ran with "no Redis in active use" — a real gap given webhooks, exports, and sync all need reliable async processing. The original **Redis + Horizon** choice is **superseded in part by ADR-0007**: nothing was ever installed and nothing was CI-verifiable, so the queue lands on the Postgres instance the app already depends on, where it runs identically in local Docker, Linux CI and on the Windows box. Redis+Horizon remains the documented, non-blocking upgrade path (jobs need no edit — it is a connection and supervisor swap); the trade-off accepted is **no queue dashboard** and lower throughput than a Redis broker. |
| Object storage | **S3-compatible**, one polymorphic `attachments` table | Replaces legacy's ad hoc `image_path`/`file_path`/`excel_path`/`pdf_path` column sprawl with one consistent model. |
| Realtime | **Laravel Reverb** | Live dashboards, builder presence, and sync-ready push triggers to the PWA; horizontally scalable via the Redis pub/sub backplane already in the stack. |
| Offline client | **Vue 3 PWA (Workbox)** + **Dexie.js/IndexedDB** + Background Sync API | Targets the genuine Kobo-style "fill offline, queue, sync" model that legacy had no equivalent of (only a print-and-OCR workaround). |
| Billing | **Laravel Cashier (Stripe)** | Subscription tiers mapped to feature flags and usage quotas; first-party integration with the rest of the Laravel stack. |
| CI/CD & infra | **Docker Compose** + GitHub Actions with **Larastan/PHPStan + Pint + Playwright + a real deploy stage** | Legacy shipped no committed Docker (despite Sail being a dependency) and CI that ran PHPUnit only — both are explicit, named fixes here. |
| Hosting | **Self-hosted on the team's own Windows Server 2016** (a web server — **nginx** per ADR-0005, and **Apache 2.4 with `mod_proxy_fcgi`** on the testing site under `D46`, Doc #22 §8.3 — + PHP 8.4 FastCGI + self-managed PostgreSQL — a dedicated instance per site, PostgreSQL 15 on the testing site; no Redis or Memurai, since ADR-0007 put the queue, cache and sessions on the `database` driver; exactly one `queue:work` worker as an NSSM service; scheduler via Task Scheduler; no Reverb service, which is Track B), deployed via a **self-hosted GitHub Actions runner** (a green CI run on main → `deploy.ps1`: build the release in a staging worktree while the site stays up, then swap the code and built assets in, migrate, re-cache and `queue:restart` inside a short maintenance window) — see **ADR-0005** (supersedes ADR-0003), as amended by **ADR-0007** (queue workers are a plain `queue:work` process, not Horizon). | Uses hardware the team already owns, so there is no managed-hosting bill; controlling PostgreSQL directly makes Row-Level Security and PostGIS **guaranteed available** rather than a platform capability to verify, and git-driven deploys keep releases simple. Accepted trade-offs: self-managed ops (patching, backups/WAL, pooling) and single-box availability (a single point of failure — see NFR §2). ⚠️ **Amended 2026-09-19 by `M100`: this row said "nginx" without qualification and claimed the box was not yet stood up. The testing site was built on 2026-09-17 and runs Apache; `deploy.ps1` still provisions no Task Scheduler task, so §8 step 7 registers it by hand** (ADR-0007; Doc #22 §8, §8.3). |
| Mobile | **PWA only** for MVP; native app deferred | Revisit only if enterprise/NGO customers need background GPS/biometrics beyond PWA capability. |

---

## 9. Key Architectural Risks & Mitigations

| # | Risk | Potential Impact | Mitigation |
|---|---|---|---|
| R1 | The hybrid JSONB-payload + typed-projection submission model (`submission_answers` JSONB + `submission_answer_index`) drifts out of sync | Filterable/sortable "hot-path" fields silently return stale or missing results while the JSONB source of truth is actually correct — a subtle, hard-to-detect data-integrity bug | The typed projection is written **transactionally in the same persist step** as the JSONB write (§4.1 Stage 4), never as a separate async job for hot-path fields; covered by pipeline integration tests; the Data Dictionary documents exactly which fields are projected and why. |
| R2 | A new tenant-scoped table is added via migration without an RLS policy and/or without the `BelongsToTenant` trait | A silent cross-tenant data leak that ordinary single-tenant feature tests won't catch | The CI tenant-isolation test pack (§5, layer 12); a migration-review checklist item; an ADR documenting the tenant-scoping pattern so new contributors follow it by default rather than rediscovering it. |
| R3 | The client (TypeScript) and server (PHP) Expression Evaluator implementations drift behaviorally | A field appears relevant/valid client-side but is rejected server-side (confusing respondent-facing errors), or worse, the client hides a field the server doesn't actually skip, risking silent data loss on submit | A shared golden-file test-vector suite run against both engines in CI; a deliberately small, versioned expression grammar; the server remains sole authority at submission time; client/server evaluation mismatches are logged as telemetry to catch drift in production before it accumulates. **Extended by Doc #26 (piping) — SHIPPED in H6a, COMPLETED in H6b:** answer piping added a **sibling** template grammar (`TEMPLATE_VERSION` `1.0`, `tests/golden/templates/` with **76 vectors**, its own PHP⇄TS runner pair) rather than a mode of the expression grammar, so the expression vectors and `GRAMMAR_VERSION` stay at `2.0` and both existing corpora are byte-untouched. **R3's drift inventory is now THREE corpora**: expression, validation and template vectors, each counted by its own `tests/golden/<corpus>/manifest.json` and never restated here, because a count in this sentence was stale within weeks (it read 202 validation vectors when the manifest held 204; `M243` added 27 answer-rule vectors) (H7 grew the validation corpus by 8, `M124` grew the expression corpus by 33 and the validation corpus by 21, `M131`, `M133`, `M134`, `M177`, `M178`, `M180`, `M183` and `M184` grew the validation corpus by 6, 2, 18, 5, 14, 15, 6 and 1, and `M134`, `M178` and `M180` the expression corpus by 37, 11 and 100 — see the §4.3 note; `M180` also made the function lists one list, `FunctionRegistryMirrorTest`, and added twelve template vectors; `M183` one, a multiple-choice grid cell in the summary). The genuinely new drift surface was **not** the hole parser but `SchemaValueFormatter::displayValue()` — H6a pinned its rendering PHP-side (13 `"engines": ["php"]` vectors the TS runner counted but skipped, the first coverage that method ever had), and **H6b built the twin (`engine/display-value.ts`), dropped the `engines` key from the corpus entirely, and grew it 53 → 76**. Building the twin proved `displayValue()` was not mirrorable as written: its bare `(string)` cast produced `'1'`/`''` for a bool and `precision=14` floats, neither reproducible in JavaScript, and both reachable through a `calculated` field. Doc #26 amendment **A7** replaced it with a pinned, ini-independent rule implemented identically on both sides; **A8** added the `?string $locale` that makes a piped choice label resolve into the same language as the sentence around it. **H17 added a FOURTH mirror pair that is not a corpus** — `App\Enums\PdfFieldRole::Omitted` must hold exactly the members of `RENDERS_NOTHING` in `resources/public-runtime/lib/schema-mapping.ts`, because the submission PDF claims to show what the respondent actually saw and the guest SPA decides what they saw. It is pinned by a test that PARSES the TypeScript source rather than comparing against a hand-copied list (`tests/Unit/Forms/PdfFieldRoleTest.php`), since a copied list keeps passing after someone edits the `.ts` file. Recorded here because R3's inventory is drift surfaces, not only golden corpora. **H21a added a FIFTH mirror pair that is also not a corpus, and it is BEHAVIOURAL rather than source-parsing** (Doc #27 §9 as amended by **A6**). It shipped a PHP step projection (`App\Support\Forms\StepProjection`, pure and static, consuming the masks a `SemanticResult` already carries) in H21a rather than waiting for H21c, and pinned it against the guest store's `visibleSteps` with a SHARED FIXTURE — `tests/fixtures/step-projection.json`, sixteen cases (eighteen since `M177` added two for Show to respondents, which also made `FieldVisibility::rendersNothing()` the per-field rule beside the per-type `PdfFieldRole`) of `(sections, sequences, repeat topology, field→section map, answers) → expected step keys`, driven by `tests/Unit/Forms/StepProjectionTest.php` and `resources/public-runtime/__tests__/steps.test.ts`, each through its own engine. The prescribed source-parsing device was **rejected as vacuous**: it works for `PdfFieldRole` because it parses actual DATA (`RENDERS_NOTHING`'s members ARE the rule), whereas a projection's rule is control flow, so parsing it would pin a list of predicate NAMES that either side could implement with inverted polarity and still satisfy. A `tests/golden/steps/` corpus stays rejected for its original reason (the language-neutral vector shape cannot carry a section list, per-section sequences, a repeat topology or a field→section map — Doc #26 amendment A4's argument), and the fixture sits OUTSIDE `tests/golden/` carrying no `grammar_version` key, so **the count stays at exactly 296 and the validation total at 114**. **H21c inherited the primitive rather than inventing one, and then removed the drift surface entirely rather than mirroring it a third time.** The Inertia encode page now mounts `createFormRuntime()` itself, so `visibleSteps` has ONE TypeScript implementation serving both channels — this pair stays PHP-vs-TS and does not become a triangle. The consequence for testing is recorded in Doc #27 amendment C4: a PHP suite that ran both projections and compared them would assert a tautology about one function, so `EncodeStepParityTest` (the fixture’s third consumer, all sixteen cases as real published forms) asserts the INPUT instead — the encode payload’s `version.schema` byte-identical to `PublicFormPresenter`’s, and the taken path rebuilt from that shipped snapshot. The owed cross-check against `SubmissionPdfPresenter` ships as `EncodePdfTakenPathTest`, pinning SECTION-level agreement over three distinct taken paths on the submission’s own pinned clock; the PDF presenter is deliberately NOT refactored onto `StepProjection`, because its "No entries." notice and em-dash blanks are distinctions the step model cannot express. One invariant that H21c found unguarded and now pins: `EncodeFormPresenter::OMITTED` must stay a strict SUBSET of `PdfFieldRole::Omitted`. The two answer different questions ("never a manually-entered answer" vs "the respondent sees nothing"), they overlap only by accident of the current lists, and a mutation exploiting that accident reddened nothing at all. **A SIXTH drift surface H21a had to mirror, recorded because it was nearly missed:** `min_instances` enforcement lives in `SemanticValidator::processRepeats()`, which has a byte-for-byte TypeScript twin that the golden runners also reach, so H21a's narrowing of it (bounds are enforced only on a group the respondent's step list would show — Doc #27 §4.3/A4) had to land identically on both sides; a PHP-only fix would have been an R3 break invisible to CI, because every repeat vector in the corpus uses an ordinary `short_text` member. That mirroring moved `RENDERS_NOTHING` from `lib/schema-mapping.ts` down into `engine/field-roles.ts` (the engine must not import from `lib/`, and a second copy would be a third definition); `schema-mapping.ts` re-exports it and `PdfFieldRoleTest`'s regex was repointed. **Two unpinned coincidences Doc #27 §3.2 makes normative:** the two engines agree on a *cyclic* relevance dependency only because their break predicates happen to coincide (PHP compares whole arrays, TS compares key sets) and because their iteration bounds count the same schema set from different sources (PHP counts Eloquent rows, TS counts snapshot entries). If either count is ever filtered, the engines land on opposite phases of the cycle — a silent R3 break with no vector to catch it, since no cyclic vector exists and H21 adds none. **H21a's own bound-exhaustion fix is exactly this hazard realised** (§3.2/A3): the settle loop returned its section and field masks one iteration apart, and the phase the loop halts on is decided by the field count, so the regression test's fixture size is load-bearing rather than incidental. **H21d1 added NO mirror pair, and the two things that look like one are recorded here so nobody goes hunting for the vectors that would pin them.** The builder's logic canvas parses `relevant_expression` client-side with the TypeScript `ExpressionParser` — the same engine, not a second one — and walks the resulting AST for `${key}` chips. That walk resembles `ExpressionParser::referencedKeys()` and is deliberately not its twin: nothing behavioural rests on it (it drives a chip and a sentence), and whether a reference resolves is still decided by `ExpressionValidationGate` at publish, in PHP. The condition DESCRIBER — AST → plain English — has no PHP counterpart at all and never will: prose is not syntax and cannot be fed back to a parser. What WOULD have been a real sixth pair was deliberately not built: `StepGraphInspector`'s three graph notices stayed on the server behind a read-only `GET /forms/{form}/graph` sidecar rather than being ported to TypeScript, because a hand-written mirror of a cycle detector with no corpus standing over it is precisely the drift this row exists to prevent. The cost is a one-save lag between the live rail and the notices, which the canvas shows on screen rather than hiding. **H21d2 added a THIRD KIND of drift surface — a place where expression syntax is CONSTRUCTED rather than parsed — and it is not a mirror pair either.** The structured condition editor writes `relevant_expression` by PRINTING it (`resources/js/components/builder/condition-model.ts`'s `serialize()`, Doc #27 §8 option (a) / amendment E1), which is the first AST→text path in the repository. There is one printer, in one language, and PHP never prints — so there is nothing to mirror. What IS at risk is that the printer emits text only the TypeScript parser accepts, and that is guarded directly: `tests/fixtures/condition-serializer.json` (27 `(condition, text)` cases, outside `tests/golden/`, no `grammar_version` key, so **the count stays at 296 and the validation total at 114**) is driven by the TypeScript round-trip in both directions AND parsed by PHP's `ExpressionParser` in `tests/Unit/Expressions/ConditionSerializerParityTest.php`. The printer also re-parses its own output before returning it, which turns the lexer's length/token/depth budgets into a refusal at the source rather than three constants that would drift from the lexer the day either moved — load-bearing because **nothing validates a `relevant_expression` on write**, so bad printed text would save cleanly and surface only as a publish refusal. The CLASSIFIER moved in the same increment and is now single by construction: `toCondition()` decides which shapes are representable, and the describer renders its sentence from that model, so the rail's prose and the editor's rows cannot disagree about which expressions are safe to touch (Doc #27 amendment E2). **`M124` closed a live R3 break that every corpus was blind to, because both golden runners call Stage 3 directly and so skip the normalizer.** The browser held a yes/no answer as the string its control emits and the server as the boolean Stage 2 writes, so `${consent} = 'yes'` showed a question in the browser whose answer the server then pruned at submit — this row's own worst case, silent data loss. Stage 3 in both engines now reads a yes/no answer through the server's table, so a vector can carry either form, and `tests/golden/validation/yes_no.json` carries both (`R-9f296f7e`). |
| R4 | Offline sync conflict/idempotency edge cases: device clock skew, `client_submission_uuid` collision, partial media upload | Duplicate or lost submissions; orphaned media; confusing conflict UX for respondents | Server timestamp is authoritative for ordering (client timestamp is informational only); time-sortable client IDs (UUIDv7/ULID) minimize collision risk; media uploads are independent of the submission record with their own resumable retry; the 409-conflict UX is designed as part of the MVP scope, not deferred. |
| R5 | ~~Published-version immutability is enforced only at the application layer~~ — **RESOLVED (2026-08-05)** | — | **Resolved by ADR-0013 (Accepted), built in H25.** The schema's first trigger, `form_versions_published_immutable_trg`: `BEFORE UPDATE … FOR EACH ROW`, gated `WHEN (OLD.status IS DISTINCT FROM 'draft')`, raising SQLSTATE 23001. Four properties are load-bearing rather than stylistic. **(1) Deny by default** — it diffs the WHOLE row via `to_jsonb(OLD)` vs `to_jsonb(NEW)` per key against a four-name lifecycle allowlist (`status`, `superseded_at`, `updated_at`, `published_by`), so a column added by a *future* migration is frozen the moment it exists; a hand-written frozen list would have been fail-open, and nothing in CI would have noticed, since `scripts/migration-lint.php` skips alter-only migrations. **(2) The worst statement in the schema is now refused**: `status = 'draft'` on a published row re-opened every `form_sections`/`form_fields`/`form_field_validations` row beneath it, because the draft-child RLS guard keys on precisely that value; only `published → superseded` is legal, and `superseded` is terminal. **(3) `published_by` may be cleared but never re-pointed** — it is `ON DELETE SET NULL` against `users` and PostgreSQL runs that referential action as an ordinary UPDATE through SPI, which bypasses RLS but *not* a trigger, so freezing it outright would have made user hard-deletion and GDPR erasure permanently impossible. **(4) It binds the superuser**, which RLS cannot: `pgsql_privileged` bypasses row-level security and never bypasses a trigger. **Why this did not stay RLS**: a policy sees only OLD in `USING` and only NEW in `WITH CHECK` and no clause can compare them, while a per-column immutability rule *is* that comparison — so `docs/form-versioning-schema-migration.md` §2's "RLS, not a trigger" resolution stands for the three child tables and is narrowed to them (Doc #14 v1.1 §2.1; ADR-0013 §D1 states the boundary: row-scoped ⇒ RLS, OLD-vs-NEW ⇒ trigger, one member today). **Scope is UPDATE only, and the residual is R12 below.** Honest limits, recorded in ADR-0013 §D12: `meridian_app` owns the table, so `DISABLE TRIGGER` and `session_replication_role` are open to it — this is an integrity guard against application bugs and raw queries (R5's own wording is "accidentally mutates"), not a security boundary. One live defect closed in passing: `FormService::updateMetadata()` wrote `title`/`description` to an in-memory `draft_version_id` with no lock or re-read, so a concurrent publish could make an ordinary form-settings save rewrite a published version — now predicated on `status = 'draft'`. |
| R6 | ~~Webhook/export/OCR async infrastructure becomes a cost or noisy-neighbor surprise at scale (usage-sensitive managed hosting)~~ — **RESOLVED (2026-07-21)** | — | **Resolved by ADR-0007 (Accepted): a per-tenant job-rate ceiling as job middleware.** This risk previously carried three mutually contradictory commitments, all corrected here: the mitigation cited **§7.4**, which is *webhook reliability* and contains **no rate-limit mechanism** (a dangling pointer); §5 layer 7 claimed limiter buckets were already per-tenant, which was untrue of the HTTP limiters as built (they key on token-hash/IP); and `docs/non-functional-requirements.md` deferred per-tenant limiting to "Phase 2–3 … not before". **ADR-0007 §D9** replaces all three with a `RateLimited` job middleware keyed `tenant:{id}:queue:{name}`, counting job executions started per tenant per queue per minute — the only candidate that *defers* excess work rather than rejecting it. Ceilings live in `config/queue-fairness.php` with a plan-tier override hook; **§D10** keeps the state in the cache store so no new table is added (a `tenant_id`-bearing table would trip the migration linter, and both escapes — RLS in the reservation hot path, or an exempt table holding tenant identifiers — are worse). **Residual, tracked in ADR-0007:** the ceiling values are **unvalidated planning assumptions** — nothing has ever consumed this queue, so no throughput data exists; they are labelled as such and carry a revisit trigger on first real traffic. Horizon queue-depth monitoring is **deferred with Horizon** (§D1), leaving §D12's structured `failed()` logging as the interim observability contract. Built in H2. |
| R7 | ~~The build-vs-buy decision for the form-rendering engine is deferred to a Phase 0 spike~~ — **RESOLVED (2026-07-09)** | — | **Resolved by ADR-0004 (Accepted): build custom.** The Phase-0 spike gate-disqualified both SurveyJS and Form.io (no native XLSForm expression semantics / no PHP server-authority path) and found partial-buy dominated (the custom builder shipped in D4); §1.3, §4.3, and §8's custom baseline are confirmed as-is. No longer an open risk. |
| R8 | OCR/linelist extraction accuracy and the complexity of splitting one scanned sheet into many independent submissions | Incorrect data silently entering the system if extraction errors aren't caught, or an overwhelming manual-correction burden if the review UX is poor | A confidence-scored review-and-correct screen is mandatory before any OCR-derived data reaches the pipeline (§4.1); both OCR channels funnel through the exact same validation stages as every other channel, so bad OCR data cannot bypass semantic validation by construction. |
| R9 | Postgres RLS predicate evaluation adds per-query overhead at scale | Query latency regression under heavy multi-tenant load, particularly on high-cardinality tables like `submissions`/`submission_answers` | The RLS predicate is kept deliberately simple (an indexed `tenant_id` equality check only, no complex subqueries in the policy itself); load-tested during Phase 0/1; the isolation-tiering escape hatch (§5, layer 13) is available without a rewrite if a specific tenant's scale genuinely demands a dedicated database. **Still OPEN.** **ADR-0011 (H1e, 2026-08-03) is the first decision to reason about R9 on the *read* side.** H24a is the first feature to issue grouped, date-bucketed aggregates over `submissions` at range under the RLS predicate, and `submissions` carried no time-ordered index, so H24a owned one index addendum. **As built (2026-08-03):** `submissions_analytics_series_idx` on `(tenant_id, submitted_at) INCLUDE (form_id) WHERE status <> 'draft' AND deleted_at IS NULL`, plus H12a's capacity index *widened in place* to `(tenant_id, form_id, submitted_at)` — a strict prefix-superset, so the cap COUNT is unaffected and the net index count is unchanged, which is what keeps this ONE addendum. The `deleted_at IS NULL` clause is what makes an index-only scan possible at all, and its corollary is a standing rule: **no analytics query may use `withTrashed()` on `submissions`**, or the predicate becomes unprovable and the index is silently lost. The index shape is pinned by structural assertions rather than by `EXPLAIN` — `ScopeNodeScaleTest` already established that on a small table the planner tie-breaks unpredictably, so a plan-shape test measures the cost model rather than the property. Two decisions deliberately keep R9's exposure from growing: §D1 declines a `form_events` table, which would have displaced `submissions` as the highest-cardinality table in the system on a single box; and §D7 requires every analytics query to be time-bounded, form-bounded and fixed-cardinality, with materialization as a fallback triggered by a **measured** p95 breach of the `docs/non-functional-requirements.md` §1 dashboard budget — not chosen up front. **ADR-0017 (P2a, 2026-08-14) narrows this row's mitigation clause without closing the row.** "The escape hatch is available without a rewrite if a tenant's scale demands a dedicated database" was the standing answer of last resort; ADR-0017 §D2 replaces *dedicated database* with *isolated schema in the same instance* (the database variant is rejected — login resolves identity pre-tenant, and three RLS policies subquery a neighbouring table, which is inexpressible across databases), and §D2's ⚠️ records that the hatch needs a custom schema manager and a working per-tenant migration runner before it is reachable at all. **The load test this row has always asked for still has not been run**, so R9 stays **OPEN** on its own terms — what changed is that its fallback is now a named topology with known prerequisites rather than an assumption. |
| R10 | Reverb (realtime) scaling and connection limits across many tenants' live dashboards and sync-trigger channels | Degraded or dropped realtime UX at scale, or an outage in Reverb impacting perceived reliability | Channel namespacing per tenant; horizontal Reverb scaling via the existing Redis pub/sub backplane; realtime is architected as a UX enhancement with implicit polling/refresh fallback, never a hard dependency — offline sync in particular does not require a live connection, only a background-sync trigger on reconnect. |
| R11 | ~~Geospatial storage/index model + PostGIS-on-Windows availability + the map-picker/tile-source question were the one *undesigned* Phase-2 surface — PostGIS is called "guaranteed" (ADR-0005) but installed/verified in no environment, and the request-free guest runtime (ADR-0004 C3) conflicts with map tiles~~ — **RESOLVED (2026-07-12)** | — | **Resolved by ADR-0006 (Accepted): hybrid storage** — the GeoJSON envelope is the source of truth in `submission_answers.answers`, with a persist-time GiST-indexed PostGIS `geometry(4326)` projection (`submission_geo_index`) written atomically alongside it (the R1 pattern, extended to geometry); **capture** = a bundled, lazy-loaded Leaflet map over online OSM tiles atop a mandatory offline manual-lat/lon + GPS baseline (the field is never unfillable). The Linux-PostGIS path (extension privilege, `geometry(4326)`, GiST, GeoJSON round-trip, FORCE RLS under the `NOSUPERUSER` app role) is validated (`docs/spikes/geo-storage-spike-plan.md` §5.1). **Residuals, tracked in ADR-0006's Risks table:** PostGIS-on-Windows install is unverifiable from Linux CI (documented deploy-time StackBuilder + extension-owner grant + post-deploy smoke); the request-free posture is knowingly narrowed for the tile layer only (graceful offline degradation + a scoped CSP); offline map tiles are deferred to G8. Built in Increment G5b. |
| R12 | A published version cannot be EDITED (R5), but it can still be DESTROYED: `form_versions.form_id → forms` and `.tenant_id → tenants` are both `ON DELETE CASCADE`, and PostgreSQL runs referential actions **bypassing RLS** | A hard-delete of one `forms` row silently removes its published versions, their frozen `form_sections`/`form_fields`/`form_field_validations` content **and every submission FK'd to them** — the same loss of historical meaning R5 describes, reached through deletion instead of mutation. `TRUNCATE` bypasses row triggers entirely, so no trigger would catch that path either | **OPEN, and opened deliberately by H25 rather than inherited silently.** H25 is scoped to `UPDATE` because a `BEFORE DELETE` row trigger fires on FK cascades too, so adding one would turn tenant hard-delete and form hard-delete into an error — a behaviour change far outside a hardening PR, and one needing a purge seam no document currently specifies (ADR-0013 §D2). What holds today is **application posture, not enforcement**: `Form` uses `SoftDeletes`, `FormController` exposes `archive()` and no `destroy()`, and `docs/form-versioning-schema-migration.md` §9 records that archiving discards only the draft. The `formVersionGuard` DELETE policy (`status = 'draft'`) still blocks *direct* deletion of a non-draft version on every tenant connection — the hole is one level up, at the parent. A feature test asserts the cascade behaviour as it stands, so the gap is executable rather than only written down. **Revisit trigger: the first production hard-delete path** — a tenant purge, a GDPR account-deletion tool, or a retention reaper. At that point the DELETE half and its purge seam must be designed, not deferred. Until then the guarantee published everywhere is worded "a published version cannot be edited", never "cannot be destroyed". ⚠️ **P2b (2026-08-14) does NOT fire this trigger, and the distinction is worth stating because it looks like it might.** `tenants:extract` is the READ half of an offboarding; the write half — the purge — is still unbuilt, so nobody should read the existence of an extract command as evidence that a tenant can be removed. ADR-0018 §D1's no-HTTP-surface decision also means there is no route through which a purge could accidentally be reached. When the purge IS built, this row's DELETE half and its purge seam are its first design questions, and ADR-0018's manifest is where "what did we hold" gets answered before "what did we remove". *(Queued — `R-c8c19908`)* |

---

## Appendix A: Decisions Made Where the Plan Was Silent

The plan is the source of truth for product/architecture direction; the following concrete, fine-grained choices were made in this document to produce a complete, unambiguous architecture, and are called out here collectively for easy scanning and later ratification via ADR:

1. **Tenant identifiers are UUIDs**, not auto-incrementing integers, because they appear in guest share-token payloads and S3 key prefixes and should not be enumerable (§5).
2. **The Admin/Builder Application and the versioned REST API are one Laravel deployable** (one codebase, modular by route namespace), not separate services — consistent with the plan's single-monolith recommendation and its instruction to avoid an unforced second architectural bet (§3).
3. **The RLS session variable is set via `SET LOCAL`** scoped to each request/job's transaction, so it cannot leak across pooled-connection reuse (§5).
4. **The Expression Evaluator exists as two behaviorally-identical implementations** (TypeScript for live UX, PHP as sole submission-time authority), kept in sync via a shared golden-file test-vector suite — the only architecturally consistent reading of the plan's "expression engine is first-class" and "client-side is UX sugar only" principles taken together (§4.3).
5. **A database-level guard is recommended, in addition to application-layer enforcement**, to make published-version immutability defense-in-depth rather than single-layer (§6.2). ~~Still open; owned by increment H25.~~ — **CLOSED 2026-08-05 by H25 → ADR-0013** (promoted to a formal ADR, exactly as this appendix's closing line anticipated). Built as `form_versions_published_immutable_trg`: `BEFORE UPDATE … FOR EACH ROW`, gated on the row not being a draft, deny-by-default over a whole-row `to_jsonb` diff, `published → superseded` the only legal transition. **UPDATE only** — the delete half is deliberately not built and is now risk **R12**.
6. **The sync/live-connect export mode is capped at 5,000 rows or 30 seconds of processing**, whichever comes first, before requiring the async export path; the plan specifies cursor pagination "beyond 1000 records" but does not pin an exact sync-mode ceiling (§7.3). **Not built (`D38`)**, like the sync mode itself.
7. **Webhook retry schedule** (1m → 5m → 30m → 2h → 6h → 12h → 24h → 48h → 72h, 10 attempts total, matching the Data Dictionary's `max_attempts` default) **and circuit-breaker threshold** (20 consecutive failures) are concrete starting defaults, explicitly flagged as pending finalization in the Webhook & Integration Design Doc (§7.4).
8. **Webhook delivery timeout is set at 10 seconds** (connect + response) (§7.4).
9. **Guest share-tokens are signed, scoped to exactly one `form_version_id`**, with tenant/form/version embedded and verified per request; expiry and a single-use flag are configurable per tenant rather than globally fixed (§7.2).
10. **Offline sync surfaces a "needs attention" banner after 5 silent Background-Sync retry cycles**, rather than retrying invisibly forever or failing loudly on the first attempt (§4.2).
11. **Client-generated submission identifiers use a time-sortable format (UUIDv7/ULID)** rather than random UUIDv4, to minimize collision risk across many offline devices and support chronological conflict review (§4.2).
12. **A version-diff (draft vs. published) builder view** is flagged as a natural low-cost UX addition consistent with the plan's "intuitive by default" principle, but is not treated as load-bearing architecture (§6.2). **Built by `M189` as the hub's Compare page rather than a builder view (`D169`: the builder's action bar is held at six buttons for phone width, and Publish stays one click).**

All twelve are candidates for promotion to formal ADRs as implementation begins; none contradicts or extends the plan's product direction — each fills in a level of detail the plan intentionally left to implementation-time judgment.
