<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\AnalyticsQuestionController;
use App\Http\Controllers\Api\V1\AnalyticsReportController;
use App\Http\Controllers\Api\V1\ApiTokenController;
use App\Http\Controllers\Api\V1\AuditApiController;
use App\Http\Controllers\Api\V1\ConnectionController;
use App\Http\Controllers\Api\V1\ConnectionSubscriptionController;
use App\Http\Controllers\Api\V1\DomainApiController;
use App\Http\Controllers\Api\V1\FieldLibraryApiController;
use App\Http\Controllers\Api\V1\FormApiController;
use App\Http\Controllers\Api\V1\FormTemplateApiController;
use App\Http\Controllers\Api\V1\FormVersionApiController;
use App\Http\Controllers\Api\V1\FormVersionContentImageController;
use App\Http\Controllers\Api\V1\FormXlsformApiController;
use App\Http\Controllers\Api\V1\GamificationController;
use App\Http\Controllers\Api\V1\ResourceGrantApiController;
use App\Http\Controllers\Api\V1\SavedReportViewController;
use App\Http\Controllers\Api\V1\ScopeNodeApiController;
use App\Http\Controllers\Api\V1\SubmissionPromoteController;
use App\Http\Controllers\Api\V1\SyncManifestController;
use App\Http\Controllers\Api\V1\SyncSubmissionController;
use App\Http\Controllers\Api\V1\TenantApiController;
use App\Http\Controllers\Api\V1\WebhookDeliveryController;
use App\Http\Controllers\Api\V1\WebhookEndpointController;
use App\Http\Controllers\Api\V1\WhoamiController;
use App\Http\Controllers\Public\GuestAmendController;
use App\Http\Controllers\Public\GuestAttachmentController;
use App\Http\Controllers\Public\GuestChallengeController;
use App\Http\Controllers\Public\GuestContentImageController;
use App\Http\Controllers\Public\GuestDraftController;
use App\Http\Controllers\Public\GuestDraftResumeController;
use App\Http\Controllers\Public\GuestSubmissionController;
use App\Http\Controllers\Public\PublicFormSchemaController;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\EnforceApiRequestQuota;
use App\Http\Middleware\EnforceGuestFormRateLimit;
use App\Http\Middleware\EnforceTenantMaintenance;
use App\Http\Middleware\EnforceTenantTwoFactor;
use App\Http\Middleware\EstablishGuestAmendContext;
use App\Http\Middleware\EstablishGuestDraftContext;
use App\Http\Middleware\EstablishGuestTenantContext;
use App\Http\Middleware\EstablishTenantDatabaseContext;
use App\Http\Middleware\MeterApiUsage;
use App\Http\Middleware\VerifyGuestBotChallenge;
use App\Models\Audit;
use App\Models\Connection;
use App\Models\Form;
use App\Models\PointAward;
use App\Models\ResourceGrant;
use App\Models\SavedReportView;
use App\Models\ScopeNode;
use App\Models\WebhookEndpoint;
use App\Support\Api\ApiAbilities;
use App\Support\Auth\SignInPass;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

/*
|--------------------------------------------------------------------------
| API routes — the versioned REST surface /api/v1 (Increment E)
|--------------------------------------------------------------------------
| Loaded by bootstrap/app.php withRouting(then:). Served on the tenant subdomain
| (acme.meridian.test/api/v1/...) — subdomain identification resolves the tenant, and RLS enforces
| isolation, exactly like routes/tenant.php. Two groups with different auth:
|   A. Token issuance — SESSION auth (a logged-in member mints an API key from the app).
|   B. Token-consumed resources — Sanctum bearer-token auth (AuthenticateApiToken) + `ability:` gates,
|      composed with the FormPolicy `can:` gate. See docs/api-specification.md.
| The {error:{code,message,details}} envelope + the `api` rate limit + the priority slot for
| AuthenticateApiToken all live in bootstrap/app.php / AppServiceProvider.
*/

// ── Group A: token issuance (session-authenticated; the mint/list/revoke surface) ─────────────
Route::prefix('api/v1')
    ->name('api.v1.')
    ->middleware([
        'web',
        InitializeTenancyBySubdomain::class,
        PreventAccessFromCentralDomains::class,
        EstablishTenantDatabaseContext::class,
        'auth',
        // verified (J3a) — the ONLY place a bearer token's verification status can ever be established.
        // Group B below authenticates by TOKEN, so `$request->user()` there is resolved from the token and
        // there is no session, no browser, and nowhere to send someone to verify: a gate on that group could
        // only 403 a key that already works. Gating the MINT instead makes every token issued from here
        // transitively the property of a verified account, which is the durable version of the same rule.
        //
        // The JSON arm matters here and nowhere else: this group is `web`-session-authenticated but its
        // clients send `Accept: application/json`, so EnsureVerifiedEmail answers with the documented
        // `forbidden` envelope rather than a 302 to an HTML notice page an API client cannot follow.
        'verified',
        // EnforceTenantTwoFactor (M66) — the same argument as `verified` directly above, one policy over,
        // and it is placed after it deliberately: an unverified member under org-2FA enforcement proves the
        // mailbox before being asked to enrol a second factor against an address nobody has confirmed they
        // own. Both are absent from bootstrap/app.php's priority list, so written order is real order here.
        //
        // WHAT THIS CLOSES: a member bounced from every page of the workspace for not enrolling could still
        // POST here from the same session and walk away with a bearer token — and Group B carries no 2FA
        // gate either, for the reason stated above. It is defence in depth rather than a hole (the token
        // trims to the issuer's own RBAC, and Fortify's enrolment routes sit outside this gate by design),
        // which is why the row that filed it was downgraded from `blocker` to `minor` on verification.
        //
        // ⛔ MOUNTING IT REQUIRED GIVING THE MIDDLEWARE A JSON ARM FIRST. It ended in a bare
        // `redirect()->route('two-factor.required')`, so mounted as-is it would have answered this group
        // with precisely the HTML 302 the comment above says the group exists to avoid. The class mirrors
        // EnsureVerifiedEmail now; see its docblock for what that changed on the tenant sidecars.
        EnforceTenantTwoFactor::class,
    ])
    ->group(function (): void {
        // A key is minted scoped to the issuer's own RBAC (requested abilities are intersected against
        // the issuer's permissions server-side), so it can never exceed its issuer; any active member may
        // mint one (a non-member's key trims to no abilities and its tokenable is hidden by RLS on use).
        // The plaintext secret is returned exactly once, on create.
        // Minting a key requires api_access (H5c) — a plan without the REST API cannot issue one. List/revoke
        // stay ungated so a downgraded tenant can still see and revoke its now-unusable keys.
        Route::post('auth/tokens', [ApiTokenController::class, 'store'])
            ->middleware('feature:api_access')->name('tokens.store');
        Route::get('auth/tokens', [ApiTokenController::class, 'index'])->name('tokens.index');
        // {id} constrained to digits — personal_access_tokens.id is a bigint; a non-numeric id would
        // otherwise reach the query and 500 on a bad cast instead of a clean 404.
        Route::delete('auth/tokens/{id}', [ApiTokenController::class, 'destroy'])
            ->whereNumber('id')->name('tokens.destroy');
    });

// ── Who is signed in: Group A's pipeline, with the shared sign-in pass as a second way in ──────────
// M207 (ADR-0024 §D5): read by BHW Connect's server, which forwards the browser's cookie. M253 (`D236`, §D5 as
// amended): iConnect Analytics moves to its own host, where Collection's host-only session cookie never arrives,
// so this route — and ONLY this route — also takes the `iconnect-signin` pass (App\Support\Auth\SignInPass),
// through a second guard. Everything else in Group A stays session-only, which is why this is its own group
// rather than a second guard on Group A: a pass must never mint a key.
//
// Named `session.*`, not `auth.*`: every `api.v1.*` name outside `public.`, `tokens.` and `session.` is read as a
// Group B route by the route-group tests (tests/Pest.php groupBRoutes()), and this one carries a session or a
// pass, never a token. Its own limiter is keyed by the member, because every call arrives from 127.0.0.1 and the
// `api` limiter keys on IP. `verified` and the workspace's two-factor gate apply to a pass exactly as to a
// session; a pass is issued only after both, too (IssueSignInPass).
Route::prefix('api/v1')
    ->name('api.v1.')
    ->middleware([
        'web',
        InitializeTenancyBySubdomain::class,
        PreventAccessFromCentralDomains::class,
        EstablishTenantDatabaseContext::class,
        'auth:web,'.SignInPass::GUARD,
        'verified',
        EnforceTenantTwoFactor::class,
    ])
    ->group(function (): void {
        Route::get('auth/whoami', WhoamiController::class)
            ->middleware('throttle:whoami')->name('session.whoami');
    });

// ── Group B: token-consumed resources (Sanctum bearer auth + ability + policy) ────────────────
Route::prefix('api/v1')
    ->name('api.v1.')
    ->middleware([
        InitializeTenancyBySubdomain::class,
        PreventAccessFromCentralDomains::class,
        EstablishTenantDatabaseContext::class,
        AuthenticateApiToken::class,
        // api_access feature-gate (H5c) — gates the WHOLE token-consumed REST API. Declared after auth, so
        // a 401 for no-token precedes a 402 for no-feature and the tenant context is already set. A
        // grandfathered tenant's override passes.
        //
        // ⛔ THIS COMMENT USED TO CLAIM THE GATE RAN *"BEFORE THROTTLE, SO A NO-FEATURE TENANT IS REFUSED
        // BEFORE CONSUMING A BURST SLOT"*, AND THAT PROTECTION HAS NEVER EXISTED (M34 filed it, M67 struck
        // it). `ThrottleRequests` is named in bootstrap/app.php's priority array and `RequireFeature` is
        // not, and SortedMiddleware hoists the LISTED classes past the unlisted ones — so the limiter
        // resolves FIRST, ahead of tenancy, auth and this gate alike. A no-feature tenant does consume a
        // slot. Harmless (the slot is a rate-limit bucket, not data), which is exactly why nothing caught it.
        //
        // ⚠️ STRUCK RATHER THAN MADE TRUE, AND THE REASON IS IN THE ARRAY IT WOULD HAVE TO MOVE. Making the
        // old claim true means hoisting this gate ABOVE the limiter, which puts a tenancy-resolving,
        // database-backed lookup in front of it — so an unauthenticated flood pays for that lookup before
        // being limited. bootstrap/app.php's ThrottleFortifyEndpoints entry already argues the principle:
        // what a limiter's slot buys is BOUNDING THE WORK. The claim was the defect, not the ordering.
        //
        // The resolved order is asserted by TenancyMiddlewarePriorityTest, because a comment describing a
        // control that is not there is worse than no comment — it is what the next reader checks instead of
        // the middleware.
        'feature:api_access',
        'throttle:api',
        // Monthly api_requests quota (H5c) — 429 when the metered current-period usage has reached the plan
        // quota. After the burst throttle; before MeterApiUsage so a 429'd request is not itself metered. A
        // quota of null (unlimited) or 0 (the Free "no API" sentinel, reached only via a grandfather override)
        // never 429s. See EnforceApiRequestQuota.
        EnforceApiRequestQuota::class,
        // Meters api_requests (H5b) — AFTER auth + burst throttle + the quota gate, so an unauthenticated 401,
        // a rate-limited 429, or an over-quota 429 is not counted toward the tenant's monthly volume.
        MeterApiUsage::class,
        SubstituteBindings::class,
    ])
    ->group(function (): void {
        Route::get('tenant', [TenantApiController::class, 'show'])
            ->middleware('ability:'.ApiAbilities::READ_FORMS)
            ->name('tenant.show');

        Route::get('forms', [FormApiController::class, 'index'])
            ->middleware(['ability:'.ApiAbilities::READ_FORMS, 'can:viewAny,'.Form::class])
            ->name('forms.index');

        Route::get('forms/{form}', [FormApiController::class, 'show'])
            ->middleware(['ability:'.ApiAbilities::READ_FORMS, 'can:view,form'])
            ->name('forms.show');

        Route::get('forms/{form}/versions', [FormVersionApiController::class, 'index'])
            ->middleware(['ability:'.ApiAbilities::READ_FORMS, 'can:view,form'])
            ->name('forms.versions.index');

        Route::get('forms/{form}/versions/{version}', [FormVersionApiController::class, 'show'])
            ->scopeBindings()
            ->middleware(['ability:'.ApiAbilities::READ_FORMS, 'can:view,form'])
            ->name('forms.versions.show');

        // A note's image in this version (M297, `R-0924ab3b`) — the address each sync-manifest `media_refs` entry names,
        // read with the manifest's own token (the guest route needs a share token a sync client does not hold). Served
        // only when `VersionContentImages` lists it. Regenerate openapi.json after touching this route.
        Route::get('forms/{form}/versions/{version}/content-images/{image}', [FormVersionContentImageController::class, 'show'])
            ->scopeBindings()
            ->middleware(['ability:'.ApiAbilities::READ_FORMS, 'can:view,form'])
            ->name('forms.versions.content-images.show');

        // XLSForm export (Increment G7a / docs/xlsform-interop-spec.md) — stream a version as an .xlsx
        // workbook for the Kobo/ODK migration path. Scope-bound {version}; read ability + can:view,form.
        Route::get('forms/{form}/versions/{version}/xlsform', [FormXlsformApiController::class, 'export'])
            ->scopeBindings()
            ->middleware(['ability:'.ApiAbilities::READ_FORMS, 'can:view,form', 'feature:xlsform_export'])
            ->name('forms.versions.xlsform');

        // XLSForm import (Increment G7b / docs/xlsform-interop-spec.md §5) — destructively replace the form's
        // current draft with the uploaded .xlsx. A write → WRITE_FORMS + can:update,form (mirroring publish).
        Route::post('forms/{form}/draft/xlsform-import', [FormXlsformApiController::class, 'import'])
            ->middleware(['ability:'.ApiAbilities::WRITE_FORMS, 'can:update,form', 'feature:xlsform_export'])
            ->name('forms.xlsform.import');

        // Publish the form's current draft (docs/form-versioning-schema-migration.md §3.2). The URL names
        // the draft version; the controller rejects a non-draft {version} before delegating to PublishService.
        Route::post('forms/{form}/versions/{version}/publish', [FormVersionApiController::class, 'publish'])
            ->scopeBindings()
            ->middleware(['ability:'.ApiAbilities::WRITE_FORMS, 'can:publish,form'])
            ->name('forms.versions.publish');

        // Form templates (Increment G9a / architecture §7.1) — reusable whole-form blueprints. `index` lists
        // the gallery RLS returns (platform + own); `store` saves a version as a tenant-owned private template.
        // Read gates on read:forms; write on write:forms + an in-controller can:view on the source form (the
        // version is a body param, not a bound model). Regenerate openapi.json after adding these.
        Route::get('form-templates', [FormTemplateApiController::class, 'index'])
            ->middleware(['ability:'.ApiAbilities::READ_FORMS, 'feature:form_templates'])
            ->name('form-templates.index');
        Route::post('form-templates', [FormTemplateApiController::class, 'store'])
            ->middleware(['ability:'.ApiAbilities::WRITE_FORMS, 'feature:form_templates'])
            ->name('form-templates.store');

        // Question library (Increment G9b / architecture §7.1) — reusable single questions. `index` lists the
        // items RLS returns (platform + own, active); `store` authors a tenant-owned reusable question. Read
        // gates on read:forms, write on write:forms (a library item is authoring metadata, not a bound model —
        // no can: gate, mirroring form-templates). Regenerate openapi.json after adding these.
        Route::get('field-library', [FieldLibraryApiController::class, 'index'])
            ->middleware(['ability:'.ApiAbilities::READ_FORMS, 'feature:field_library'])
            ->name('field-library.index');
        Route::post('field-library', [FieldLibraryApiController::class, 'store'])
            ->middleware(['ability:'.ApiAbilities::WRITE_FORMS, 'feature:field_library'])
            ->name('field-library.store');

        // Scoping hierarchy (Increment G10b / multi-tenancy-rbac-design.md §8) — the tenant's own node tree.
        // Every route pairs `ability:manage:scopes` with a ScopeNodePolicy `can:` gate: the ability scopes the
        // TOKEN, the policy re-checks the acting user's real permissions. `move` is a separate endpoint rather
        // than part of PATCH because it is a locked, subtree-wide operation with its own refusals (cycle,
        // depth cap). Static segments precede the {scopeNode} patterns. Regenerate openapi.json after adding.
        Route::get('scopes', [ScopeNodeApiController::class, 'index'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_SCOPES, 'can:viewAny,'.ScopeNode::class])
            ->name('scopes.index');
        Route::post('scopes', [ScopeNodeApiController::class, 'store'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_SCOPES, 'can:create,'.ScopeNode::class])
            ->name('scopes.store');
        Route::get('scopes/{scopeNode}/impact', [ScopeNodeApiController::class, 'impact'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_SCOPES, 'can:view,scopeNode'])
            ->name('scopes.impact');
        Route::post('scopes/{scopeNode}/move', [ScopeNodeApiController::class, 'move'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_SCOPES, 'can:update,scopeNode'])
            ->name('scopes.move');
        Route::patch('scopes/{scopeNode}', [ScopeNodeApiController::class, 'update'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_SCOPES, 'can:update,scopeNode'])
            ->name('scopes.update');
        Route::delete('scopes/{scopeNode}', [ScopeNodeApiController::class, 'destroy'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_SCOPES, 'can:delete,scopeNode'])
            ->name('scopes.destroy');

        // Access grants (Increment G10b / RBAC §8) — the write surface that makes the Reviewer role
        // assignable, and the first consumer of `forms.collaborators.manage` since it was defined. `store`
        // adds an in-controller `grantCapacity` authorize on top of the route gate: the no-self-grant and
        // anti-amplification rules depend on the capacity and recipient, which middleware cannot bind.
        Route::get('resource-grants', [ResourceGrantApiController::class, 'index'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_SCOPES, 'can:viewAny,'.ResourceGrant::class])
            ->name('resource-grants.index');
        Route::post('resource-grants', [ResourceGrantApiController::class, 'store'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_SCOPES, 'can:create,'.ResourceGrant::class])
            ->name('resource-grants.store');
        Route::delete('resource-grants/{resourceGrant}', [ResourceGrantApiController::class, 'destroy'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_SCOPES, 'can:delete,resourceGrant'])
            ->name('resource-grants.destroy');

        // Audit log (H4 / audit-compliance-logging-spec.md §3) — read-only. Pairs `ability:read:audit_log`
        // (scopes the TOKEN) with `can:viewAny,Audit` (re-checks the acting user's Owner/Admin permission);
        // RLS scopes every row to the tenant. Append-only, so there is no write route. Regenerate openapi.json.
        Route::get('audits', [AuditApiController::class, 'index'])
            ->middleware(['ability:'.ApiAbilities::READ_AUDIT_LOG, 'can:viewAny,'.Audit::class])
            ->name('audits.index');

        // Offline sync (Increment G8b / docs/offline-first-sync-design.md) — the authenticated Group-B channel
        // for future encoder clients that collect offline (the guest PWA uses the public guest endpoints).
        // offline_sync gates the offline-collection ENTRY (the schema/manifest fetch). The replay endpoint
        // below is NOT gated on offline_sync — already-collected data is always accepted (never-block, §D4);
        // both remain behind the Group-B api_access gate.
        //
        // ⛔ NEITHER ROUTE IS RESOURCE-BOUND, AND BOTH CARRY THEIR POLICY GATE IN THE CONTROLLER (M13).
        // These two lines used to read "`form_version_id` is a query/body param, not a bound model, so
        // authorization is `ability:` + RLS" — a true observation about the ROUTER recorded as if it were a
        // sufficient authorization design. It is not: `ability:` scopes the TOKEN and RLS scopes the TENANT,
        // and neither answers "may THIS member touch THIS form". So the manifest served any form's complete
        // authored schema to anyone holding `read:forms`, and the replay below created submissions against
        // any form in the tenant to anyone holding `write:submissions` — while the bound-model routes onto
        // the same artefacts (`forms/{form}/versions/{version}` and `forms/{form}/submissions`) required a
        // per-form grant. See the standing rule stated on SubmissionPromoteController two rows down, and its
        // second half: WHEN A ROUTE IS NOT RESOURCE-BOUND, THE GATE MOVES INTO THE CONTROLLER RATHER THAN
        // BEING DROPPED. `POST /form-templates` above is the precedent — its version arrives in the body and
        // FormTemplateApiController runs `Gate::forUser()->authorize('view', $version->form)` itself.
        // tests/Feature/Api/GroupBPolicyGateTest.php enumerates every route in this group and fails on a new
        // one that carries neither a `can:` middleware nor a documented reason it needs none.
        Route::get('sync/manifest', [SyncManifestController::class, 'show'])
            ->middleware(['ability:'.ApiAbilities::READ_FORMS, 'feature:offline_sync'])
            ->name('sync.manifest');

        // Idempotent batch replay of queued submissions (per-item results; a partial failure never rolls back
        // its siblings). source = offline_sync; `client_submission_uuid` dedupes a duplicate replay to a no-op.
        // The per-form `SubmissionPolicy::create` gate runs per ITEM inside the controller — a batch may name
        // several forms, and one refusal must not discard its siblings' results.
        Route::post('sync/submissions', [SyncSubmissionController::class, 'store'])
            ->middleware('ability:'.ApiAbilities::WRITE_SUBMISSIONS)
            ->name('sync.submissions');

        // Draft promotion (Increment H9b) — finalize a saved draft (an OCR-staged or manually-saved partial)
        // to `submitted`, recording the acting encoder. A write → write:submissions ability + a SubmissionPolicy
        // can:promote gate on the bound {submission} (the standing rule: a resource-bound Group-B route carries
        // BOTH). RLS scopes the binding to the tenant. Regenerate openapi.json after adding this.
        Route::post('submissions/{submission}/promote', [SubmissionPromoteController::class, 'store'])
            ->middleware(['ability:'.ApiAbilities::WRITE_SUBMISSIONS, 'can:promote,submission'])
            ->name('submissions.promote');

        // Webhook endpoints (H13a / webhook-integration-design.md) — the tenant's outbound delivery targets.
        // Every route carries the standing triplet: `ability:manage:webhooks` (scopes the TOKEN) + a
        // WebhookEndpointPolicy `can:` gate (re-checks the acting user's Owner/Admin permission) + the
        // `feature:webhooks` plan gate (Starter+). RLS scopes every query and {webhookEndpoint} binding to the
        // tenant. Static + more-specific segments precede the {webhookEndpoint} patterns. Regenerate openapi.json.
        Route::get('webhooks', [WebhookEndpointController::class, 'index'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_WEBHOOKS, 'can:viewAny,'.WebhookEndpoint::class, 'feature:webhooks'])
            ->name('webhooks.index');
        Route::post('webhooks', [WebhookEndpointController::class, 'store'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_WEBHOOKS, 'can:create,'.WebhookEndpoint::class, 'feature:webhooks'])
            ->name('webhooks.store');
        Route::get('webhooks/{webhookEndpoint}/deliveries', [WebhookDeliveryController::class, 'index'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_WEBHOOKS, 'can:view,webhookEndpoint', 'feature:webhooks'])
            ->name('webhooks.deliveries.index');
        // H13b: manual redeliver re-enters the pipeline (re-runs SSRF; exempt from re-metering). Nested under
        // {webhookEndpoint} + {webhookDelivery}, both RLS-scoped; gated on the parent endpoint's update ability.
        Route::post('webhooks/{webhookEndpoint}/deliveries/{webhookDelivery}/redeliver', [WebhookDeliveryController::class, 'redeliver'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_WEBHOOKS, 'can:update,webhookEndpoint', 'feature:webhooks'])
            ->name('webhooks.deliveries.redeliver');
        // H13b: send a synthetic test.ping (synchronous, inline result, persists nothing).
        Route::post('webhooks/{webhookEndpoint}/test', [WebhookEndpointController::class, 'test'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_WEBHOOKS, 'can:update,webhookEndpoint', 'feature:webhooks'])
            ->name('webhooks.test');
        // H13b: rotate the signing secret (new plaintext returned once; old valid during the grace window).
        Route::post('webhooks/{webhookEndpoint}/rotate-secret', [WebhookEndpointController::class, 'rotateSecret'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_WEBHOOKS, 'can:update,webhookEndpoint', 'feature:webhooks'])
            ->name('webhooks.rotate-secret');
        Route::get('webhooks/{webhookEndpoint}', [WebhookEndpointController::class, 'show'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_WEBHOOKS, 'can:view,webhookEndpoint', 'feature:webhooks'])
            ->name('webhooks.show');
        Route::patch('webhooks/{webhookEndpoint}', [WebhookEndpointController::class, 'update'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_WEBHOOKS, 'can:update,webhookEndpoint', 'feature:webhooks'])
            ->name('webhooks.update');
        Route::delete('webhooks/{webhookEndpoint}', [WebhookEndpointController::class, 'destroy'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_WEBHOOKS, 'can:delete,webhookEndpoint', 'feature:webhooks'])
            ->name('webhooks.destroy');

        // Native connectors (H15a / ADR-0009) — the tenant's OAuth grants and the delivery rules on them.
        // Standing triplet on every route: `ability:manage:integrations` (scopes the TOKEN) + a
        // ConnectionPolicy `can:` gate (re-checks the acting user's Owner/Admin permission) + the
        // `feature:native_connectors` plan gate (Starter+, ADR-0008 §D7).
        //
        // There is deliberately no POST/PATCH for a CONNECTION: a grant can only be created by the
        // interactive OAuth flow (GET /integrations/{provider}/connect on the tenant host → the provider's
        // consent screen → the central-domain callback), so a bearer API can start nothing and never accepts
        // a token as input. Subscription routes are nested under {connection} so authorization is decided on
        // the grant that owns the rule. Static + more-specific segments precede the {subscription} patterns.
        // Regenerate openapi.json.
        Route::get('connections', [ConnectionController::class, 'index'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_INTEGRATIONS, 'can:viewAny,'.Connection::class, 'feature:native_connectors'])
            ->name('connections.index');
        Route::get('connections/{connection}/subscriptions', [ConnectionSubscriptionController::class, 'index'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_INTEGRATIONS, 'can:view,connection', 'feature:native_connectors'])
            ->name('connections.subscriptions.index');
        Route::post('connections/{connection}/subscriptions', [ConnectionSubscriptionController::class, 'store'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_INTEGRATIONS, 'can:update,connection', 'feature:native_connectors'])
            ->name('connections.subscriptions.store');
        Route::get('connections/{connection}/subscriptions/{subscription}/deliveries', [ConnectionSubscriptionController::class, 'deliveries'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_INTEGRATIONS, 'can:view,connection', 'feature:native_connectors'])
            ->name('connections.subscriptions.deliveries');
        Route::get('connections/{connection}/subscriptions/{subscription}', [ConnectionSubscriptionController::class, 'show'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_INTEGRATIONS, 'can:view,connection', 'feature:native_connectors'])
            ->name('connections.subscriptions.show');
        Route::patch('connections/{connection}/subscriptions/{subscription}', [ConnectionSubscriptionController::class, 'update'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_INTEGRATIONS, 'can:update,connection', 'feature:native_connectors'])
            ->name('connections.subscriptions.update');
        Route::delete('connections/{connection}/subscriptions/{subscription}', [ConnectionSubscriptionController::class, 'destroy'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_INTEGRATIONS, 'can:update,connection', 'feature:native_connectors'])
            ->name('connections.subscriptions.destroy');
        Route::get('connections/{connection}', [ConnectionController::class, 'show'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_INTEGRATIONS, 'can:view,connection', 'feature:native_connectors'])
            ->name('connections.show');
        Route::delete('connections/{connection}', [ConnectionController::class, 'destroy'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_INTEGRATIONS, 'can:delete,connection', 'feature:native_connectors'])
            ->name('connections.destroy');

        // Cross-form analytics (H24a / ADR-0011). Standing triplet on every route: `ability:read:analytics`
        // (scopes the TOKEN — a NEW ability, never a widening, so no already-minted token gains analytics
        // access) + a SavedReportViewPolicy `can:` gate (re-checks the acting user's real permission) + the
        // `feature:advanced_analytics` plan gate (Business+, held from sale per ADR-0008 §D6).
        //
        // The report and question routes have NO model of their own, so they gate on
        // `can:viewAny,SavedReportView` — whose predicate is exactly the read:analytics ability map, so the
        // token scope and the permission check agree by construction. `can:viewAny,Submission::class` was
        // rejected: it authorizes on `submissions.view`, a widening of a different capability.
        //
        // Static + more-specific segments precede the {savedReportView} patterns. Regenerate openapi.json.
        Route::get('analytics/report', [AnalyticsReportController::class, 'show'])
            ->middleware(['ability:'.ApiAbilities::READ_ANALYTICS, 'can:viewAny,'.SavedReportView::class, 'feature:advanced_analytics'])
            ->name('analytics.report');
        Route::get('analytics/report/export', [AnalyticsReportController::class, 'export'])
            ->middleware(['ability:'.ApiAbilities::READ_ANALYTICS, 'can:viewAny,'.SavedReportView::class, 'feature:advanced_analytics'])
            ->name('analytics.report.export');
        Route::get('analytics/questions', [AnalyticsQuestionController::class, 'index'])
            ->middleware(['ability:'.ApiAbilities::READ_ANALYTICS, 'can:viewAny,'.SavedReportView::class, 'feature:advanced_analytics'])
            ->name('analytics.questions.index');
        Route::get('analytics/questions/{key}', [AnalyticsQuestionController::class, 'show'])
            ->middleware(['ability:'.ApiAbilities::READ_ANALYTICS, 'can:viewAny,'.SavedReportView::class, 'feature:advanced_analytics'])
            ->name('analytics.questions.show');

        Route::get('analytics/views', [SavedReportViewController::class, 'index'])
            ->middleware(['ability:'.ApiAbilities::READ_ANALYTICS, 'can:viewAny,'.SavedReportView::class, 'feature:advanced_analytics'])
            ->name('analytics.views.index');
        Route::post('analytics/views', [SavedReportViewController::class, 'store'])
            ->middleware(['ability:'.ApiAbilities::READ_ANALYTICS, 'can:create,'.SavedReportView::class, 'feature:advanced_analytics'])
            ->name('analytics.views.store');
        // The bound-model gates below are load-bearing rather than ceremonial: saved_report_views carries
        // `strict` RLS, which scopes to the TENANT only, so the policy's owner check is the ONLY thing
        // stopping one member reading or deleting a colleague's view.
        Route::get('analytics/views/{savedReportView}', [SavedReportViewController::class, 'show'])
            ->middleware(['ability:'.ApiAbilities::READ_ANALYTICS, 'can:view,savedReportView', 'feature:advanced_analytics'])
            ->name('analytics.views.show');
        Route::patch('analytics/views/{savedReportView}', [SavedReportViewController::class, 'update'])
            ->middleware(['ability:'.ApiAbilities::READ_ANALYTICS, 'can:update,savedReportView', 'feature:advanced_analytics'])
            ->name('analytics.views.update');
        Route::delete('analytics/views/{savedReportView}', [SavedReportViewController::class, 'destroy'])
            ->middleware(['ability:'.ApiAbilities::READ_ANALYTICS, 'can:delete,savedReportView', 'feature:advanced_analytics'])
            ->name('analytics.views.destroy');

        // Custom domains (H22a / ADR-0012). `manage:domains` is a NEW ability — an already-minted
        // `manage:settings` token must not retroactively gain the power to point the hostname a tenant's
        // respondents visit somewhere else — mapped onto the EXISTING `tenant.settings.manage` permission,
        // whose audience (Owner + Admin) is already exactly right. The `can:` gate is that bare permission
        // rather than a policy: there is no per-instance authorization question here, and the resource has
        // no policy (see below).
        //
        // `feature:custom_domain` (Business+) gates the WRITES ONLY. index/destroy stay ungated, verbatim
        // the api_access precedent above — and it matters more here: a tenant downgraded off Business keeps
        // a LIVE, resolving hostname, so it must still be able to see it and take it down.
        //
        // {domain} IS NOT A BOUND MODEL. `domains` is RLS-exempt, so implicit binding would resolve any
        // tenant's row with no database backstop under the policy; the controller resolves the hostname
        // with an explicit tenant_id filter instead. The parameter is constrained to a hostname shape so a
        // path segment carrying a slash or a scheme 404s at the router rather than reaching the query.
        //
        // THERE IS DELIBERATELY NO ACTIVATE ROUTE — putting a verified domain into service is
        // `php artisan domains:activate`, run by whoever installed the TLS certificate (ADR-0012).
        Route::get('domains', [DomainApiController::class, 'index'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_DOMAINS, 'can:tenant.settings.manage'])
            ->name('domains.index');
        Route::post('domains', [DomainApiController::class, 'store'])
            ->middleware(['ability:'.ApiAbilities::MANAGE_DOMAINS, 'can:tenant.settings.manage', 'feature:custom_domain'])
            ->name('domains.store');
        Route::post('domains/{domain}/verify', [DomainApiController::class, 'verify'])
            ->where('domain', '[A-Za-z0-9.-]+')
            ->middleware(['ability:'.ApiAbilities::MANAGE_DOMAINS, 'can:tenant.settings.manage', 'feature:custom_domain'])
            ->name('domains.verify');
        // H22b — choose which LIVE host respondent links are built on. Read the paragraph above before
        // reading this as the activate endpoint that deliberately does not exist: it refuses anything not
        // already live, so it selects among hosts an operator put into service and cannot produce one.
        Route::post('domains/{domain}/primary', [DomainApiController::class, 'primary'])
            ->where('domain', '[A-Za-z0-9.-]+')
            ->middleware(['ability:'.ApiAbilities::MANAGE_DOMAINS, 'can:tenant.settings.manage', 'feature:custom_domain'])
            ->name('domains.primary');
        Route::delete('domains/{domain}', [DomainApiController::class, 'destroy'])
            ->where('domain', '[A-Za-z0-9.-]+')
            ->middleware(['ability:'.ApiAbilities::MANAGE_DOMAINS, 'can:tenant.settings.manage'])
            ->name('domains.destroy');

        // Gamification (K1d / ADR-0020). `read:gamification` is a NEW ability — folding the ladder into
        // `read:analytics` would retroactively hand every already-minted analytics token a NAMED,
        // per-person ranking of the tenant's staff, which no issuer of those tokens agreed to — mapped onto
        // the EXISTING dashboard permissions, so no thirtieth RBAC key is coined (§D7).
        //
        // ⚠️ THE TWO ROUTES ARE GATED DIFFERENTLY AND THAT IS §D7's SPLIT, NOT AN OVERSIGHT. `me` carries no
        // `can:` gate because every member may see their OWN points, streak and standing — it names nobody
        // else. `leaderboard` carries `can:viewAny,PointAward` (= `dashboard.org.view`), because it is the
        // one payload here that puts a colleague's name beside a number. The ability maps to EITHER
        // dashboard permission so all five roles can mint a token for `me`; the policy is what withholds
        // the named list from a Form Editor or Reviewer. See GamificationController's docblock for why the
        // `manage:scopes` "every Group-B route needs a can: gate" rule does not reach `me`.
        //
        // ⛔ AND NEITHER ROUTE MOUNTS `feature:gamification`, WHICH IS A REQUIREMENT RATHER THAN A CHOICE.
        // §D6 grants that key on every plan tier, so RequireFeature could only ever fire on a tenant that
        // switched the module off itself — and it would answer with "Upgrade your plan to use it", which is
        // the wrong sentence and points at a purchase that would change nothing. `module:gamification`
        // refuses the same case with copy naming something somebody inside the workspace can undo. See
        // gamification-design.md §9 and RequireModule.
        Route::get('gamification/me', [GamificationController::class, 'me'])
            ->middleware(['ability:'.ApiAbilities::READ_GAMIFICATION, 'module:gamification'])
            ->name('gamification.me');
        Route::get('gamification/leaderboard', [GamificationController::class, 'leaderboard'])
            ->middleware(['ability:'.ApiAbilities::READ_GAMIFICATION, 'can:viewAny,'.PointAward::class, 'module:gamification'])
            ->name('gamification.leaderboard');
    });

// ── Group C: public guest runtime (Increment F5) — UNAUTHENTICATED; tenant resolved from the signed ──────
//    share token, not a subdomain or session. No `web` (so no session/CSRF — the guest SPA is a separate
//    cross-origin app, architecture §8) and no PreventAccessFromCentralDomains (reachable host-agnostically
//    for embeds). EstablishGuestTenantContext verifies the token → sets the RLS tenant → stashes the decoded
//    payload; the controllers resolve the pinned form/version from it and funnel a `source=guest` submission
//    into the same SubmissionPipeline (Group B's ordering dance is unnecessary — {shareToken} is a plain
//    string, not a bound model, so nothing depends on running before SubstituteBindings).
Route::prefix('api/v1/public')
    ->name('api.v1.public.')
    ->middleware([
        'throttle:guest',
        EstablishGuestTenantContext::class,
        // Tenant maintenance (I5 / PRD #10) — AFTER the context middleware, which is what makes the tenant
        // knowable at all here. Unlike the shell path in routes/tenant.php there is no bound Tenant MODEL
        // on this surface (the token sets only the RLS GUC), so this costs ONE pk lookup on the RLS-exempt
        // `tenants` table. It guards the whole group, not just the submit route: an already-mounted offline
        // SPA would otherwise keep fetching schema and queueing responses against a paused form.
        EnforceTenantMaintenance::class,
        SubstituteBindings::class,
    ])
    ->group(function (): void {
        Route::get('f/{shareToken}', [PublicFormSchemaController::class, 'show'])->name('forms.schema');

        /*
        | Submit (F5) + the two I8b anti-abuse layers, in route order and therefore in cost order:
        | rate limit (one cache read) → challenge (one HMAC) → FormRequest validation → pipeline.
        |
        | ⚠️ PER-ROUTE, NOT ON THE GROUP, AND THAT IS WHAT MAKES THE ORDERING STRUCTURAL. Route middleware is
        | appended after group middleware, and neither class is in bootstrap/app.php's priority list — so
        | both land AFTER EstablishGuestTenantContext, which they must: `forms` is FORCE ROW LEVEL SECURITY
        | and a read before the tenant GUC is set returns zero rows rather than failing loudly. See
        | EnforceGuestFormRateLimit's docblock for why this cannot instead live in the `guest` limiter.
        */
        Route::post('f/{shareToken}/submissions', [GuestSubmissionController::class, 'store'])
            ->middleware([EnforceGuestFormRateLimit::class, VerifyGuestBotChallenge::class])
            ->name('submissions.store');

        /*
        | Mint a spam-check challenge (I8b). ⚠️ POST, NOT GET: sw.ts registers a NetworkFirst strategy for
        | GET on this path prefix, so a GET here would be SERVICE-WORKER CACHED and re-served, and the
        | replay guard would then reject every reuse — a bug that appears only after the SW activates.
        |
        | ⚠️ ITS OWN LIMITER. `throttle:guest` is replaced rather than added to: sharing that bucket would
        | make every submission cost two requests against `submit_per_token` and silently halve the
        | documented 30/min submit ceiling. Regenerate openapi.json after touching this route.
        */
        Route::post('f/{shareToken}/challenge', GuestChallengeController::class)
            ->withoutMiddleware('throttle:guest')
            ->middleware('throttle:guest-challenge')
            ->name('challenges.store');

        // Media upload (Increment G6) — a respondent stages a file mid-form (before submit) against the
        // pinned version's media field; the returned AttachmentRef rides the answer document at submit.
        // Carries the per-form ceiling but NOT the challenge: one puzzle per uploaded file is a hostile
        // experience for a field worker photographing three documents, and an attachment finalizes nothing.
        Route::post('f/{shareToken}/attachments', [GuestAttachmentController::class, 'store'])
            ->middleware(EnforceGuestFormRateLimit::class)
            ->name('attachments.store');

        // Save-and-resume draft upsert (Increment H9b) — create/overwrite a durable server draft and return a
        // resume token scoped to its submissions.id. Gated on save_and_resume (Starter+): a paid convenience,
        // not the respondent's final answer, so this does not breach never-block (submit above stays ungated).
        // The feature middleware runs after EstablishGuestTenantContext, so tenant context is set. Regenerate
        // openapi.json after adding this.
        // Per-form ceiling but no challenge: draft autosave fires repeatedly while someone types, so a
        // challenge here would be one puzzle every few seconds. Never-block still holds — submit is what
        // must not be obstructed, and a rate-limited draft save degrades to a local-only draft.
        Route::post('f/{shareToken}/draft', [GuestDraftController::class, 'store'])
            ->middleware(['feature:save_and_resume', EnforceGuestFormRateLimit::class])->name('drafts.store');

        // A note's image (M130, `R-c9f50df2`) — the one guest read of a stored file, served only when the token's own
        // published version shows it (`GuestContentImageController`). ⚠️ NOT UNDER `f/`: sw.ts caches every GET
        // under `/api/v1/public/f/` as a schema, so an image there would evict cached schemas, and
        // `ServiceWorkerCachePrefixRouteTest` holds that prefix to the schema route alone. ⚠️ ITS OWN LIMITER, for
        // the challenge route's reason (`config/guest.php`). Regenerate openapi.json after touching this route.
        Route::get('content-images/{shareToken}/{image}', [GuestContentImageController::class, 'show'])
            ->withoutMiddleware('throttle:guest')
            ->middleware('throttle:guest-content-image')
            ->name('content-images.show');

        // A form's reference files (M132, `R-bf49e4c1`), on the image read's boundary and for its reasons: off `f/`
        // (the schema cache's prefix) and off `throttle:guest` (the budget a respondent submits with). It shares the
        // image limiter — a form's own material, read by the same page. Regenerate openapi.json after touching it.
        Route::get('reference-files/{shareToken}/{file}', [GuestContentImageController::class, 'referenceFile'])
            ->withoutMiddleware('throttle:guest')
            ->middleware('throttle:guest-content-image')
            ->name('reference-files.show');

        // The choices a form takes from another form's answers (M133, `R-5da4a30f` — Connect project v1), BESIDE the
        // schema and never inside it (`D60` = A): its own response, its own stamp, its own service-worker cache, keyed
        // by `{version}` with the token stripped. Off `f/` and off `throttle:guest` for the reference files' reasons,
        // sharing their limiter — one read per page load, by the same page. Regenerate openapi.json after touching it.
        Route::get('linked-choices/{shareToken}/{version}', [PublicFormSchemaController::class, 'linkedChoices'])
            ->withoutMiddleware('throttle:guest')
            ->middleware('throttle:guest-content-image')
            ->name('linked-choices.show');

        // The choice lists a form's cascading questions take from uploaded CSV files (M141, `R-f69aab42`, `D95`), beside
        // the schema for linked choices' reasons — a barangay list is about 42,000 rows — and frozen per version, so the
        // service worker keeps them by `{version}` with the token stripped. Off `f/` and off `throttle:guest`, sharing the
        // same limiter. Regenerate openapi.json after touching it.
        Route::get('choice-lists/{shareToken}/{version}', [PublicFormSchemaController::class, 'choiceLists'])
            ->withoutMiddleware('throttle:guest')
            ->middleware('throttle:guest-content-image')
            ->name('choice-lists.show');

        // A filled paper copy (M165, `R-7173c02c`, `D106`): photos or a scan of the printed form, read by the same job as a
        // staff scan and saved as a response only by a staff reviewer. The module before the plan, as on the staff scan
        // routes; then the user's spend guard, cheapest first — the device's window (one cache read), then a spam check
        // required whatever the form's own setting. Regenerate openapi.json after touching this route.
        Route::post('f/{shareToken}/scans', [GuestAttachmentController::class, 'storePaperCopy'])
            ->middleware([
                'module:ocr_single',
                'feature:ocr_single',
                EnforceGuestFormRateLimit::class.':'.EnforceGuestFormRateLimit::PAPER,
                VerifyGuestBotChallenge::class.':'.VerifyGuestBotChallenge::ALWAYS,
            ])
            ->name('scans.store');

        // The sender's own paper copy (M166, `R-309e4dfa`, `D116`): whether it has been read, then the answers as read and
        // the pages, for the guest to check and submit — reached only with the paper token the upload returned. Off `f/`
        // (the schema cache's prefix: a respondent's handwriting is never cached) and off `throttle:guest` (a wait screen
        // polls), sharing the image limiter a page's own pictures use. Regenerate openapi.json after touching these.
        Route::get('paper/{shareToken}/{paperToken}', [GuestAttachmentController::class, 'paperStatus'])
            ->withoutMiddleware('throttle:guest')
            ->middleware('throttle:guest-content-image')
            ->name('paper.show');
        Route::get('paper/{shareToken}/{paperToken}/pages/{page}', [GuestAttachmentController::class, 'paperPage'])
            ->withoutMiddleware('throttle:guest')
            ->middleware('throttle:guest-content-image')
            ->whereNumber('page')
            ->name('paper.page');
    });

// ── Group C (resume): guest draft RESUME — UNAUTHENTICATED; tenant + the target draft submissions.id resolved ─
//    from the signed resume token (not a share token), verified pre-RLS by EstablishGuestDraftContext. Same
//    gate as the draft-save channel; the finalize path stays on the share-token submit route above.
Route::prefix('api/v1/public')
    ->name('api.v1.public.')
    ->middleware([
        'throttle:guest',
        EstablishGuestDraftContext::class,
        // Same guard, same reason, same slot as the share-token group above (I5 / PRD #10).
        EnforceTenantMaintenance::class,
        SubstituteBindings::class,
        'feature:save_and_resume',
    ])
    ->group(function (): void {
        // ⛔ THE `drafts/` PREFIX IS LOAD-BEARING AND IS THE ONLY THING KEEPING THIS OUT OF CACHE STORAGE.
        // This is a GET answering with the respondent's FULL answer map — plus a freshly minted share
        // token, so the URL segment is a WRITE credential and not only a read — and sw.ts caches GETs
        // under `/api/v1/public/f/`. Moving this route under `f/`, or consolidating this group with the
        // share-token group above, would put a complete answer document into `guest-schema` for seven
        // days. Same hazard the POST-not-GET note on the challenge route records, reached from the other
        // side: there the verb is what saves it, here it is the path.
        // ⛔ THIS COMMENT NAMED `guest-shell-html` UNTIL M78 AND THAT WAS WRONG — that cache requires
        // `request.mode === 'navigate'`, which an `Accept: application/json` GET never is. The harm was
        // stated correctly and the destination was not, in the one place a reader would check it.
        // ✅ THE WARNING IS NOW A GATE, not prose: `__tests__/sw.test.ts` invokes the real matchers and
        // asserts this path is claimed by NONE of the three caches. Widening the schema prefix by one
        // path segment reddens that arm alone — measured, not assumed.
        // ⚠️ The resume PAGE (`/f/resume/{resumeToken}`, routes/tenant.php) is a different matter and IS
        // cached — its HTML carries `data-resume-token`. lib/brand-cache.ts's `isResumeShell()` stops the
        // brand sweep renewing that entry; nothing stops the initial cache write.
        // ⛔ THE REASON THAT USED TO BE GIVEN HERE — "purging it would cost offline access to a primed
        // form" — IS FALSE, AND M78 MEASURED IT. `App.vue`'s `loadResume()` opens with a bare fetch to
        // THIS endpoint, which no service-worker route matches, so offline it rejects and the IndexedDB
        // read two calls downstream is unreachable: a cached resume shell has never rendered the form
        // offline. What the entry does carry is the app shell, the offline pill and the always-visible
        // "Sync now" — which for a respondent who only ever opened an emailed link is their ONLY cached
        // navigation. That is the real trade, and it is an open decision rather than a settled rationale.
        Route::get('drafts/{resumeToken}', [GuestDraftResumeController::class, 'show'])->name('drafts.resume');
    });

// ── Group D (amend): a respondent changes the response they SENT — M248 (`D232`). UNAUTHENTICATED; tenant + the target
//    submissions.id resolved from the signed amend token, verified pre-RLS by EstablishGuestAmendContext. No plan feature:
//    the form's own "After submitting" setting is the gate, judged live by RespondentAmendService.
//
//    ⛔ THE `submissions/amend/` PREFIX KEEPS THIS OUT OF THE SERVICE WORKER'S CACHE, as `drafts/` does for the resume
//    read above: the GET answers with the respondent's full answers and a fresh share token, and sw.ts caches GETs under
//    `/api/v1/public/f/` only. `ServiceWorkerCachePrefixRouteTest` and `__tests__/sw.test.ts` hold it.
Route::prefix('api/v1/public')
    ->name('api.v1.public.')
    ->middleware([
        'throttle:guest',
        EstablishGuestAmendContext::class,
        // Same guard, same slot as the groups above (I5 / PRD #10).
        EnforceTenantMaintenance::class,
        SubstituteBindings::class,
    ])
    ->group(function (): void {
        Route::get('submissions/amend/{amendToken}', [GuestAmendController::class, 'show'])->name('submissions.amend.show');
        Route::put('submissions/amend/{amendToken}', [GuestAmendController::class, 'update'])->name('submissions.amend.update');
    });
