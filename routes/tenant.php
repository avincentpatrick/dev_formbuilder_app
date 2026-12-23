<?php

declare(strict_types=1);

use App\Http\Controllers\Public\GuestFormController;
use App\Http\Controllers\Public\PwaManifestController;
use App\Http\Controllers\Public\ServiceWorkerController;
use App\Http\Controllers\Tenant\AchievementsController;
use App\Http\Controllers\Tenant\AnalyticsController;
use App\Http\Controllers\Tenant\AnalyticsViewController;
use App\Http\Controllers\Tenant\AttachmentController;
use App\Http\Controllers\Tenant\AuditLogController;
use App\Http\Controllers\Tenant\BrandingController;
use App\Http\Controllers\Tenant\BrandingLogoController;
use App\Http\Controllers\Tenant\ConnectionController;
use App\Http\Controllers\Tenant\ConnectionRuleController;
use App\Http\Controllers\Tenant\ConnectorAuthController;
use App\Http\Controllers\Tenant\DashboardController;
use App\Http\Controllers\Tenant\DomainController;
use App\Http\Controllers\Tenant\FeedbackController;
use App\Http\Controllers\Tenant\FeedbackThreadController;
use App\Http\Controllers\Tenant\FormAfterSubmitController;
use App\Http\Controllers\Tenant\FormAnalyticsController;
use App\Http\Controllers\Tenant\FormBuilderController;
use App\Http\Controllers\Tenant\FormConfirmationMessageController;
use App\Http\Controllers\Tenant\FormController;
use App\Http\Controllers\Tenant\FormFieldConversionController;
use App\Http\Controllers\Tenant\FormFieldOtherSpecifyController;
use App\Http\Controllers\Tenant\FormFolderAssignmentController;
use App\Http\Controllers\Tenant\FormFolderController;
use App\Http\Controllers\Tenant\FormHubController;
use App\Http\Controllers\Tenant\FormPageModeController;
use App\Http\Controllers\Tenant\FormPrintController;
use App\Http\Controllers\Tenant\FormPublishController;
use App\Http\Controllers\Tenant\FormSaveResumeController;
use App\Http\Controllers\Tenant\FormScheduleController;
use App\Http\Controllers\Tenant\FormScopeController;
use App\Http\Controllers\Tenant\FormShareController;
use App\Http\Controllers\Tenant\FormShareQrController;
use App\Http\Controllers\Tenant\FormTemplateController;
use App\Http\Controllers\Tenant\FormThemeController;
use App\Http\Controllers\Tenant\FormVersionCompareController;
use App\Http\Controllers\Tenant\FormVersionViewController;
use App\Http\Controllers\Tenant\FormXlsformController;
use App\Http\Controllers\Tenant\GoogleCompleteController;
use App\Http\Controllers\Tenant\HelpController;
use App\Http\Controllers\Tenant\ImpersonationSessionController;
use App\Http\Controllers\Tenant\InvitationController;
use App\Http\Controllers\Tenant\MemberController;
use App\Http\Controllers\Tenant\NotificationController;
use App\Http\Controllers\Tenant\OcrScanController;
use App\Http\Controllers\Tenant\OnboardingController;
use App\Http\Controllers\Tenant\PreferencesController;
use App\Http\Controllers\Tenant\ResourceGrantController;
use App\Http\Controllers\Tenant\ScopeNodeController;
use App\Http\Controllers\Tenant\SearchController;
use App\Http\Controllers\Tenant\SignOutPageController;
use App\Http\Controllers\Tenant\Sso\SsoAcsController;
use App\Http\Controllers\Tenant\Sso\SsoLoginCompletionController;
use App\Http\Controllers\Tenant\Sso\SsoLoginController;
use App\Http\Controllers\Tenant\Sso\SsoMetadataController;
use App\Http\Controllers\Tenant\Sso\SsoSettingsController;
use App\Http\Controllers\Tenant\Sso\SsoStepUpCompletionController;
use App\Http\Controllers\Tenant\Sso\SsoStepUpController;
use App\Http\Controllers\Tenant\SubmissionController;
use App\Http\Controllers\Tenant\SubmissionDraftController;
use App\Http\Controllers\Tenant\SubmissionEditController;
use App\Http\Controllers\Tenant\SubmissionInboxController;
use App\Http\Controllers\Tenant\SubmissionReviewController;
use App\Http\Controllers\Tenant\TenantSettingsController;
use App\Http\Controllers\Tenant\TwoFactorRequiredController;
use App\Http\Controllers\Tenant\WebhookController;
use App\Http\Controllers\Tenant\WhatsNewController;
use App\Http\Middleware\AppSecurityHeaders;
use App\Http\Middleware\EnforceImpersonationTimeout;
use App\Http\Middleware\EnforceTenantMaintenance;
use App\Http\Middleware\EnforceTenantTwoFactor;
use App\Http\Middleware\EstablishTenantDatabaseContext;
use App\Http\Middleware\InitializeTenancyByPublicHost;
use App\Http\Middleware\IssueSignInPass;
use App\Http\Middleware\PublicRuntimeSecurityHeaders;
use App\Models\Audit;
use App\Models\Connection;
use App\Models\Form;
use App\Models\FormFolder;
use App\Models\ResourceGrant;
use App\Models\SavedReportView;
use App\Models\ScopeNode;
use App\Models\Submission;
use App\Models\WebhookEndpoint;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyBySubdomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

/*
|--------------------------------------------------------------------------
| Tenant routes (loaded by App\Providers\TenancyServiceProvider::mapRoutes)
|--------------------------------------------------------------------------
| The authenticated app, served on tenant subdomains. Middleware order matters:
|   1. InitializeTenancyBySubdomain — resolve the tenant from the subdomain (binds it).
|   2. PreventAccessFromCentralDomains — 404 tenant routes on the central domain.
|   3. EstablishTenantDatabaseContext — set the RLS session vars (app.current_tenant_id +
|      app.current_user_id) now that both the tenant and the authenticated user are known.
|   4. auth — require a logged-in user.
|
| Correction (H22a, from ADR-0012's PreventAccessFromCentralDomains/central_domains audit): step 4 used to
| read "session established centrally; SESSION_DOMAIN spans subdomains". That was never true here.
| SESSION_DOMAIN is null in both .env and .env.example, so the session cookie is HOST-ONLY — a login on
| acme.meridian.test is not visible on beta.meridian.test. It works because Fortify's routes carry no domain
| constraint, so a user logs in on the tenant host itself, not because a cookie spans hosts. That property is
| what makes the guest group below safe to serve on a second host: there is no ambient authenticated session
| to carry across origins.
|
| EstablishTenantDatabaseContext also sets Spatie's permissions team id to this tenant (Increment B2a),
| so RBAC resolves roles against the same tenant RLS isolates by. Real authenticated pages (dashboard,
| builder, inbox, settings) land inside the design-system app shell in Increment C — this is a
| placeholder to prove the pipeline.
*/
Route::middleware([
    'web',
    InitializeTenancyBySubdomain::class,
    PreventAccessFromCentralDomains::class,
    EstablishTenantDatabaseContext::class,
    'auth',
    // verified (J3a) — PRD Feature #14's verification half, which had been built end-to-end and enforced on
    // ZERO routes since Phase 0. The alias resolves to App\Http\Middleware\EnsureVerifiedEmail, which
    // OVERRIDES the framework default (bootstrap/app.php) to exempt impersonated sessions and to answer a
    // JSON caller in kind. Its own interstitial is Fortify's `/email/verify`, outside this group.
    //
    // ⚠️ ITS POSITION RELATIVE TO `auth` IS NOT WHAT ORDERS THEM, AND WRITING IT HERE IS NOT THE GUARANTEE
    // IT LOOKS LIKE. `AuthenticatesRequests` is in bootstrap/app.php's `$middleware->priority()` list and
    // `EnsureVerifiedEmail` is not, so `auth` is pulled ahead of this wherever either is written — moving
    // this line above `auth` changes nothing, which is why no test can catch that edit. It is written after
    // `auth` because that is what the pipeline does, not because the line enforces it.
    //
    // WHAT THIS POSITION *DOES* CONTROL is the order against the two gates BELOW, which are likewise absent
    // from the priority list and therefore run in written order. Both matter:
    //  · before EnforceTenantTwoFactor — so an unverified member under org-2FA enforcement proves the
    //    mailbox BEFORE being asked to enrol a second factor against an address nobody has confirmed they
    //    own. Reversed, they enrol first and verify second, which is the wrong way round.
    //  · it is also the cheapest check here: `email_verified_at` rides along on the row
    //    RlsAwareUserProvider already loaded, so unlike the 2FA gate's tenant-scoped settings read this
    //    needs no query and no RLS GUC.
    'verified',
    // AppSecurityHeaders (I1) — frame-ancestors 'none' + nosniff + Referrer-Policy on every authenticated
    // page. Named here rather than globally on `web` on purpose: the guest runtime below also uses `web`,
    // and a global mount would set frame-ancestors 'none' on it and break every embed in the product.
    AppSecurityHeaders::class,
    // EnforceTenantTwoFactor (I8a) — PRD Feature #14's org-level enforcement policy. LAST in the array
    // deliberately: it reads a tenant-scoped setting, so EstablishTenantDatabaseContext must already have
    // set the RLS GUC, and `auth` must already have resolved the user. The enrollment interstitial it
    // redirects to is registered in its OWN group below, outside this one — see that group's header for
    // why the exemption is structural rather than a path allow-list.
    EnforceTenantTwoFactor::class,
    // EnforceImpersonationTimeout (I11b) — the 30-minute hard cap. AFTER `auth` (it logs out the user it
    // finds) and after EstablishTenantDatabaseContext (the closing audit row is tenant-scoped and needs the
    // RLS GUC), so it is named last for the same reason EnforceTenantTwoFactor is. Deliberately absent from
    // the ARRIVAL group above: the deadline is written by that request, so a gate reading "no stamp yet"
    // there would end every session in the act of creating it.
    EnforceImpersonationTimeout::class,
    // IssueSignInPass (M253, `D236`) — the shared sign-in pass that lets iConnect Analytics, on its own host,
    // ask `whoami` who is signed in. LAST, so it issues only to a request every gate above admitted; it adds a
    // cookie and nothing else, and none at all unless SIGNIN_PASS_DOMAIN is set (App\Support\Auth\SignInPass).
    IssueSignInPass::class,
])->group(function (): void {
    // The authenticated landing page (H11) — real, visibility-scoped KPI counts from DashboardMetricsService.
    // No `can:` gate: every role lands here after login; the per-role scoping is the service's job.
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    // ── The onboarding block (Increment J5b) — LANE A's, claimed in PROGRESS.md before it was written ──
    //
    // "Stop showing me the getting-started checklist", on the caller's OWN membership row. No `can:` gate
    // and no `feature:` gate, and neither is an omission: there is no instance to authorize (the WHERE
    // clause is the authorization — the /notifications/read-all posture below), and the checklist is not a
    // paid capability, it is how a brand-new workspace finds its feet.
    //
    // ⚠️ NOT under /settings, though it is a per-user preference and `user_ui_preferences` lives there.
    // The flag is per MEMBERSHIP, not per person (a dismissal in one workspace must not silence the card in
    // another), so it belongs beside the surface that owns it rather than beside the cross-tenant
    // preferences a settings route implies.
    Route::post('/onboarding/dismiss', OnboardingController::class)->name('onboarding.dismiss');

    /*
    | The notification centre (Increment I4, PRD Feature #13b) — a BELL, not a page. There is deliberately
    | no /notifications Inertia page: the popover shows the latest rows and every deep link goes to the
    | thing itself, so a full-page list would be a second surface with no second job.
    |
    | ⚠️ ALL THREE ROUTES ARE JSON, AND BOTH HALVES OF THAT ARE DELIBERATE.
    |
    | The READ is a sidecar (the /scopes/{n}/impact + /integrations/.../channels precedent), polled on ~60s
    | and refetched on Inertia navigation. It is NOT an Inertia::optional() shared prop, which is what the
    | I-map originally called for: a partial reload RE-DISPATCHES THE CURRENT PAGE'S CONTROLLER — Inertia
    | filters what it SERIALIZES, not what it COMPUTES — so a tick with /audit-log open would pay for a full
    | ledger paginate plus a count(*) and throw the result away (AuditLogPresenter's docblock accepts that
    | cost once per navigation, not once per minute). Nothing about notifications enters
    | HandleInertiaRequests::share(), which renders on every page in the application.
    |
    | The two WRITES are also JSON, which is a NAMED EXCEPTION to the rule scopesClient/integrationsClient
    | state ("every mutation on this surface is an Inertia visit"). That rule was made when bootstrap/app.php
    | answered a DomainException on a web route with a 302 even to a fetch expecting JSON; since M90 it
    | answers a JSON caller in JSON. Neither route here raises one — they stamp a timestamp on a row
    | the caller owns — and framework exceptions already negotiate (bootstrap/app.php's
    | shouldRenderJsonWhen covers 401/403/404/419). The reason it MUST be a fetch is Inertia's own request
    | stream: it is `maxConcurrent: 1, interruptible: true`, so a router.post() fired in the same tick as
    | the row's <Link> navigation is silently ABORTED — click-to-read is unimplementable as an Inertia visit
    | without a wasted second round trip. A 204 also avoids re-rendering the page under the user on every
    | click, which back() would do.
    |
    | ⚠️ NO `can:` GATE ON THE COLLECTION AND NO `feature:` GATE ANYWHERE, AND BOTH ABSENCES ARE DELIBERATE.
    |  · No permission: the RBAC catalog is closed, and a notification is addressed to ONE person by
    |    notifications.user_id — so "may I read this?" is answered by Notification::scopeForUser(), never by
    |    a role. Coining `notifications.view` would invent a permission whose audience is "every
    |    authenticated user" (the closed-catalog argument AuditLogPresenter makes for `audit_log.export`).
    |    This is PATCH /settings/appearance's posture: a user reads and edits only their own account.
    |  · No plan feature: PlanCatalog defines no notifications key on any tier, and PRD Feature #13's own
    |    acceptance criterion is that notifications are "available on EVERY tier — a Free tenant with no
    |    webhook access still gets submission notifications". Adding one would be MAKING a pricing decision
    |    rather than enforcing one (the /audit-log "baseline obligation, not an upsell" argument).
    |    NotificationRouteGuardsTest asserts both, so neither can be "tidied" into symmetry with the
    |    neighbours below.
    |
    | The per-row write DOES carry a gate, on the BOUND INSTANCE: `notifications` is strict RLS, so binding
    | resolves any co-tenant's row and NotificationPolicy::markRead is the only thing standing between a
    | member and a colleague's read state. Same shape, same reason, as analytics.views.update below.
    |
    | Static segment before any binding (the H14 rule): /notifications/read-all is declared BEFORE
    | /notifications/{notification}/read, or the bare binding would capture "read-all" as a uuid.
    */
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])
        ->name('notifications.read-all');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])
        ->middleware('can:markRead,notification')->name('notifications.read');

    /*
    | The achievements surface (Increment K1e, gamification-design.md §10) — the gamification engine's web
    | half, and the ONLY half a Free tenant can reach: the whole /api/v1 group sits behind
    | `feature:api_access`, which Free does not carry, while ADR-0020 §D6 grants `gamification` on every
    | tier (§D11(e), measured rather than assumed).
    |
    | ⛔ `module:gamification`, NEVER `feature:gamification`, AND THE DIFFERENCE IS THE SENTENCE THE REFUSAL
    | SAYS. RequireFeature raises "Your plan doesn't include X. Upgrade your plan to use it." — but §D6
    | grants this key on every tier, so the plan half can NEVER be what refuses it, and the only thing that
    | can is a tenant that switched the module off in Settings. For that reader "upgrade your plan" points
    | at a purchase which would change nothing. RequireModule reads the toggle directly and refuses 403
    | `module_disabled` with copy naming something somebody inside the workspace can undo. doc #28 §9
    | forbids the other gate by name; K1d built this one.
    |
    | ⚠️ THESE ARE THE FIRST `module:` GATES ON A WEB ROUTE — K1d mounted the middleware on /api/v1 only, so
    | bootstrap/app.php's WEB arm for ModuleDisabledException (a `back()` with a toast) had never run until
    | now. It is the same shape the five `feature:`-gated web GETs already use (see /analytics below, whose
    | own note records that a direct visit "still bounces off `feature:` with a toast").
    |
    | NO `can:` GATE ON EITHER ROUTE, and that is ADR-0020 §D7 rather than an omission: every member may see
    | their OWN points, badges, streak and standing with no permission at all. The one payload that needs a
    | permission — the NAMED ladder, plus the workspace totals that travel with it — is resolved INSIDE the
    | controller against `viewAny,PointAward` (= dashboard.org.view) and arrives as a null prop. Gating the
    | door instead would 403 a Form Editor out of their own achievements, which is the opposite of the
    | decision. The `kpis.members` posture on /dashboard, one surface over.
    |
    | NO `feature:` GATE EITHER, for the reason above: no plan withholds this key, so a plan gate here could
    | only ever fire with the wrong message. AchievementsPageTest pins all four absences so none of them
    | can be "tidied" into symmetry with the neighbours. M92 corrected that name; it never existed.
    |
    | ⚠️ /achievements/streak IS A JSON SIDECAR, NOT A SHARED INERTIA PROP, and it is the /notifications
    | block above's mechanism for the same reason: an Inertia partial reload RE-DISPATCHES the current
    | page's controller — Inertia filters what it SERIALIZES, not what it COMPUTES — so putting the count in
    | HandleInertiaRequests::share() would pay for this read on every page in the application, including
    | /audit-log and /submissions, which already carry a paginate plus a count(*) per navigation. doc #28
    | §10 states the requirement; this is it. The composable that reads it refetches on NAVIGATION ONLY and
    | holds no interval — useNotificationFeed's idle-stop records why a second poller would be a security
    | regression, not merely a cost: every poll touches the session, and config/session.php expires on 120
    | minutes of INACTIVITY.
    |
    | Static segment before any binding (the H14 rule) — there is no binding here today, but /achievements
    | is a collection root and the next route added under it would be the one that breaks it.
    */
    Route::get('/achievements', AchievementsController::class)
        ->middleware('module:gamification')->name('achievements');
    Route::get('/achievements/streak', [AchievementsController::class, 'streak'])
        ->middleware('module:gamification')->name('achievements.streak');

    // The user manual (M162, `D114`) — every signed-in member, no gate and no props; see HelpController.
    Route::get('/help', HelpController::class)->name('help');
    // What's new (M181, `R-c7247dbf`) — every signed-in member, no gate; the prompt's any-close posts `seen`, HERE, where
    // the request's own user GUC is set (`users` is FORCE RLS). See WhatsNewController.
    Route::get('/whats-new', [WhatsNewController::class, 'index'])->name('whats-new');
    Route::post('/whats-new/seen', [WhatsNewController::class, 'seen'])->name('whats-new.seen');

    // Settings — the current appearance reaches the page via the shared `ui.theme` prop (no controller
    // needed for the read). The appearance write persists the four personalization axes to
    // user_ui_preferences; it lives here (not central) so app.current_user_id is set and the
    // belongs-to-user RLS write succeeds. Partial by design — see UpdateAppearanceRequest.
    Route::get('/settings', [PreferencesController::class, 'show'])->name('settings');
    Route::patch('/settings/appearance', [PreferencesController::class, 'updateAppearance'])
        ->name('settings.appearance.update');
    // Per-user notification preferences (I4, data-dictionary §23) — the same posture as the appearance
    // write directly above, and for the same reason: a user edits only their own account, and
    // notification_preferences is strict-RLS keyed on user_id. ONE type per request, BOTH booleans always
    // (see UpdateNotificationPreferenceRequest — the deliberate opposite of UpdateAppearanceRequest's
    // all-`sometimes` axes, because §23's unit is a row rather than a field). An Inertia visit rather than
    // a sidecar write, unlike /notifications above: this one has a rendered page to redirect back to, and
    // a validation failure has somewhere to put its errors.
    Route::patch('/settings/notifications', [PreferencesController::class, 'updateNotifications'])
        ->name('settings.notifications.update');
    // Tenant-level (org-wide) settings — Owner/Admin only (H10 draft-expiry window). Distinct from the
    // per-user appearance write above; gated on the Spatie permission, not just `auth`.
    Route::patch('/settings/drafts', [TenantSettingsController::class, 'updateDrafts'])
        ->middleware('can:tenant.settings.manage')->name('settings.drafts.update');

    // App Settings (I5, PRD Feature #10) — the same org-wide posture and the same gate as /settings/drafts
    // above. Deliberately NOT `feature:`-gated: these are not paid capabilities, they are how a tenant
    // configures the product it already has, and the Modules write in particular must stay reachable on
    // every plan (it is how a tenant switches a capability back ON after switching it off).
    Route::patch('/settings/access', [TenantSettingsController::class, 'updateAccess'])
        ->middleware('can:tenant.settings.manage')->name('settings.access.update');
    Route::patch('/settings/maintenance', [TenantSettingsController::class, 'updateMaintenance'])
        ->middleware('can:tenant.settings.manage')->name('settings.maintenance.update');
    Route::patch('/settings/modules', [TenantSettingsController::class, 'updateModules'])
        ->middleware('can:tenant.settings.manage')->name('settings.modules.update');

    // Tenant branding (H23a2, ADR-0014). Rendered inside /settings; no page of its own.
    //
    // ⚠️ THE GATING ASYMMETRY BELOW IS DELIBERATE AND MUST NOT BE "TIDIED UP" INTO CONSISTENCY.
    // The two WRITES carry `feature:branding` (Starter+, ADR-0008 §D7). The two REMOVALS do not.
    // This is ADR-0012 §D9 applied: a tenant that brands on Starter and downgrades to Free keeps its
    // stored ramp, stops rendering branded, and must retain a path to delete what a paid tier let them
    // create. Gate the removals and that tenant is stranded with a brand they can neither use nor
    // remove. BrandingRoutesTest asserts both directions, precisely because making all four match looks
    // like a cleanup.
    Route::patch('/settings/branding', [BrandingController::class, 'update'])
        ->middleware(['can:tenant.settings.manage', 'feature:branding'])->name('settings.branding.update');
    Route::delete('/settings/branding', [BrandingController::class, 'destroy'])
        ->middleware('can:tenant.settings.manage')->name('settings.branding.destroy');
    Route::post('/settings/branding/logo', [BrandingController::class, 'storeLogo'])
        ->middleware(['can:tenant.settings.manage', 'feature:branding'])->name('settings.branding.logo.store');
    Route::delete('/settings/branding/logo', [BrandingController::class, 'destroyLogo'])
        ->middleware('can:tenant.settings.manage')->name('settings.branding.logo.destroy');

    // Single sign-on — the TENANT CONFIGURATION surface (Phase 4, P1a, ADR-0016). The protocol surface is a
    // different route group entirely, mounted without `auth` further down this file; these four are ordinary
    // authenticated settings routes and share nothing with it but a feature name.
    //
    // NO `{connection}` SEGMENT, AND NOT BY OMISSION: `sso_connections` is UNIQUE on `tenant_id` (§D2), so
    // the resource is a singleton and the row is reached by RLS rather than by an id. A future multi-IdP
    // row would change the LOGIN surface (which provider does the login page offer?), not just this path.
    //
    // ⚠️ THE GATING ASYMMETRY IS DELIBERATE AND MUST NOT BE "TIDIED UP" INTO CONSISTENCY — the third
    // instance of ADR-0012 §D9 in this file, after /domains below and branding above. Only the two writes
    // that can CREATE or WIDEN carry `feature:sso_saml`; the read, the on/off switch and the removal do not,
    // because a tenant downgraded off Enterprise still has an identity provider pointed at this SP and must
    // retain a path to undo what a paid tier let them create.
    //
    // ⚠️ THE STATUS TOGGLE IS ON THE UNGATED SIDE, AND THE FIRST DRAFT OF THIS BLOCK HAD IT ON THE OTHER —
    // which left a downgraded tenant able to DELETE the trust anchor but not DISABLE it. "Destroy or
    // nothing" is the inverse of an escape hatch, and against SsoConnectionStatus::Disabled's own contract
    // (retained so the anchor and its audit history survive a suspension). Enabling is still gated, in
    // SsoConnectionService::changeStatus() rather than here, because one route serves both directions:
    // a tenant may always undo, never redo.
    //
    // ⚠️ `step-up` GUARDS THE IMPORT AND ONLY THE IMPORT. Rewriting idp_certificates is a complete
    // authentication takeover for the tenant — a larger blast radius than members.role or members.remove,
    // both of which already carry it (I8a, PRD #14). It is NOT on the read (a password prompt to look at a
    // page devalues the prompt where it means something), nor on the status toggle or the delete, which must
    // stay reachable per the asymmetry above. Safe here because the import is a plain Inertia visit, which
    // gets RequirePassword's redirect — never mount `step-up` on a JSON sidecar, which gets a bare 423.
    //
    // ⚠️ THE IMPORT IS A `PUT` BECAUSE ITS PAYLOAD IS A STRING. @inertiajs/core does NOT method-spoof, and
    // PHP populates $_FILES only for a multipart POST — so a PUT carrying an upload arrives EMPTY. The page
    // reads any chosen file client-side into the same textarea to keep the wire JSON. If a real file input
    // is ever added, this becomes a POST (the /settings/branding/logo precedent).
    Route::get('/settings/sso', [SsoSettingsController::class, 'show'])
        ->middleware('can:tenant.settings.manage')->name('settings.sso');
    Route::put('/settings/sso/idp-metadata', [SsoSettingsController::class, 'importMetadata'])
        ->middleware(['can:tenant.settings.manage', 'feature:sso_saml', 'step-up'])->name('settings.sso.metadata');
    Route::patch('/settings/sso', [SsoSettingsController::class, 'update'])
        ->middleware(['can:tenant.settings.manage', 'feature:sso_saml'])->name('settings.sso.update');
    Route::patch('/settings/sso/status', [SsoSettingsController::class, 'updateStatus'])
        ->middleware('can:tenant.settings.manage')->name('settings.sso.status');
    Route::delete('/settings/sso', [SsoSettingsController::class, 'destroy'])
        ->middleware('can:tenant.settings.manage')->name('settings.sso.destroy');

    // M293 (`R-387dd26e`, ADR-0016 §D34) — the workspace's own email domains, which the `sso:domains` command alone
    // could manage before. The same asymmetry as above: claiming and checking CREATE or WIDEN what single sign-on
    // may admit, so they carry `feature:sso_saml`; the release does not, so a downgraded workspace can give a
    // domain up. No `step-up`: that guards the import alone, which replaces the identity provider outright. A
    // domain is proven by a DNS record only its controller can publish, and is a policy change like the one above.
    // `{domain}` is a string the controller looks up in this workspace, never a bound model.
    Route::post('/settings/sso/domains', [SsoSettingsController::class, 'claimDomain'])
        ->middleware(['can:tenant.settings.manage', 'feature:sso_saml'])->name('settings.sso.domains.store');
    Route::post('/settings/sso/domains/{domain}/verify', [SsoSettingsController::class, 'verifyDomain'])
        ->where('domain', '[A-Za-z0-9.-]+')
        ->middleware(['can:tenant.settings.manage', 'feature:sso_saml'])->name('settings.sso.domains.verify');
    Route::delete('/settings/sso/domains/{domain}', [SsoSettingsController::class, 'releaseDomain'])
        ->where('domain', '[A-Za-z0-9.-]+')
        ->middleware('can:tenant.settings.manage')->name('settings.sso.domains.destroy');

    /*
    | SSO STEP-UP (Phase 4, P1c, ADR-0016 §D22–§D24) — the protocol answer to `step-up`, and the reason two
    | SAML routes live in the AUTHENTICATED group while the other three sit in the unauthenticated protocol
    | group far below.
    |
    | Both of these are about a session that already exists: the first asks the tenant's IdP to re-prove the
    | member currently signed in, and the second is where that proof is finally converted into
    | `auth.password_confirmed_at`. Neither is reachable by an identity provider, and neither is part of the
    | metadata this SP publishes.
    |
    | ⚠️ NEITHER MAY EVER CARRY `step-up` ITSELF. RequireRecentPassword redirects INTO the first and out of
    | the second, so gating either is an infinite redirect between two routes that each look correct in
    | isolation. There is no test that would read as "this route is missing a middleware", which is why the
    | warning is here rather than in a comment beside an assertion.
    |
    | ⚠️ NO `can:` GATE, AND THAT IS NOT AN OMISSION. Step-up is not a permission — it is how ANY member
    | proves they are still at the keyboard. The four surfaces it guards carry their own `can:` (settings
    | manage, roles.assign, members.remove, ownership.transfer), so authorising the proof as well would mean
    | a member who is refused permission gets a 403 from a route whose only job is to say "yes, it is me".
    |
    | ⚠️ NOT `feature:sso_saml` EITHER — SsoGate answers inside the controller, so an unentitled or
    | unconfigured workspace gets the same 404 the rest of the SAML surface gives rather than
    | RequireFeature's back()-with-a-toast, which would bounce a member into a redirect loop with the gate.
    |
    | The completion hop takes the `request_id` as a path segment because a row must NEVER be identified by
    | being the newest one — two step-ups begun inside one second are a tie, and PostgreSQL breaks ties by
    | physical order. The id alone stamps nothing: the session must also be the one the row names.
    */
    Route::get('/sso/saml/step-up', SsoStepUpController::class)
        ->middleware('throttle:saml-step-up')->name('sso.step-up');
    //
    // ⚠️ THE SEGMENT IS PINNED AT THE ROUTER AND THROTTLED (P1d), MATCHING THE GOOGLE HANDOFF'S POSTURE.
    // `SsoAuthRequest::mintRequestId()` produces `_` plus 32 hex characters, so a value that cannot be one
    // now 404s before `redeem()` runs a lookup at all — the shape `->where('handoff', ...)` already gives
    // the sibling flow. Neither the constraint nor the limiter is the security boundary (the session must
    // still be the one the row names); what they remove is a free, unbounded guessing surface behind
    // `auth`, which is the one thing this route offered that its sibling did not.
    Route::get('/sso/saml/step-up/complete/{requestId}', SsoStepUpCompletionController::class)
        ->where('requestId', '_[0-9a-f]{32}')
        ->middleware('throttle:saml-step-up-complete')
        ->name('sso.step-up.complete');

    // Member administration (Owner/Admin) — authorization is the Spatie permission on each route
    // (B2b). Owner is never invitable; it changes hands only via the ownership-transfer route (§5, §7).
    // The roster page is gated on the same manage ability (the permission catalog is closed — there is no
    // separate members.view — so viewing the roster is an Owner/Admin management surface).
    //
    // ⚠️ THE THREE MUTATIONS CARRY `step-up`, THE READ DOES NOT (I8a, PRD Feature #14). Removing someone,
    // changing what they may do, and handing over the workspace are the tenant-side high-blast-radius
    // actions the PRD names; each requires a password confirmation from the last 15 minutes rather than
    // merely a live session. `members.index` is a read and is deliberately left alone — gating it would
    // put a password prompt in front of simply looking at the roster, which trains people to type their
    // password on reflex and devalues the prompt on the three routes where it means something.
    Route::get('/members', [MemberController::class, 'index'])
        ->middleware('can:tenant.members.invite')->name('members.index');
    Route::post('/members/invitations', [MemberController::class, 'invite'])
        ->middleware('can:tenant.members.invite')->name('members.invite');
    // `tenant.roles.assign` has been seeded to Owner/Admin and documented in RBAC §5 since Phase 0 with
    // ZERO code behind it — the same dormant-key situation I7a found on `feedback.view`. I8a consumes it
    // rather than minting a `tenant.members.role`: the catalog is closed by design, and a second key for
    // the same capability is how a matrix comes to disagree with itself.
    Route::patch('/members/{user}/role', [MemberController::class, 'changeRole'])
        ->middleware(['can:tenant.roles.assign', 'step-up'])->name('members.role');
    Route::delete('/members/{user}', [MemberController::class, 'remove'])
        ->middleware(['can:tenant.members.remove', 'step-up'])->name('members.remove');
    Route::post('/members/ownership', [MemberController::class, 'transferOwnership'])
        ->middleware(['can:tenant.ownership.transfer', 'step-up'])->name('members.ownership');
    // ⚠️ A FOURTH MUTATION, AND THE COMMENT ABOVE NOW UNDERSTATES ITSELF BY ONE (M107, `D37`). Clearing
    // somebody's two-factor enrolment carries `step-up` for the same reason the other three do, and one
    // sharper: it is the only member action whose effect reaches OUTSIDE this workspace, because the 2FA
    // columns live on the global `users` table.
    //
    // `tenant.members.two_factor_reset` is a NEW key rather than a reuse. I8a's precedent — consume the
    // dormant `tenant.roles.assign` rather than mint one — does not reach here: `tenant.members.remove` is
    // seeded to Owner AND Admin, which is wider than `D37`'s "a workspace owner", and nothing else in the
    // closed catalog describes this act. It is the first permission minted since Phase 0, which is why it
    // needed a backfill migration as well as a seeder line.
    Route::post('/members/{user}/two-factor-reset', [MemberController::class, 'resetTwoFactor'])
        ->middleware(['can:tenant.members.two_factor_reset', 'step-up'])->name('members.two-factor-reset');

    // In-app feedback (Feature #11). Every role may SUBMIT (can:feedback.submit); Owner/Admin may VIEW
    // the workspace's own reports (can:feedback.view — seeded since Phase 0, first consumed in I7a). The
    // SUPPORT side of the lifecycle — triage, Resolved, Declined — belongs to the platform support console and
    // the support API; since M179 (`D151`) the testers have a door of their own, below.
    Route::get('/feedback', [FeedbackController::class, 'index'])
        ->middleware('can:feedback.view')->name('feedback.index');
    // M175 (`R-9bfd832e`, `D139`) — every member's OWN reports, with the status and the support team's reply.
    // No `can:` gate, on the `/achievements` and `/notifications` precedent (above): the reporter reads their
    // own record. The narrowing is the presenter's `user_id` predicate — RLS on this table is tenant-wide.
    Route::get('/feedback/mine', [FeedbackController::class, 'mine'])->name('feedback.mine');
    Route::get('/feedback/{feedbackReport}/screenshot', [FeedbackController::class, 'screenshot'])
        ->middleware('can:feedback.view')->name('feedback.screenshot');
    Route::post('/feedback', [FeedbackController::class, 'store'])
        ->middleware('can:feedback.submit')->name('feedback.store');

    // M179 (`R-129c44c3`, `D151`) — the testers' door: It works, Still a problem, and a comment. Who may act is
    // FeedbackReportPolicy::participate() (the reporter, any member on a relayed report, Owner/Admin), on top of
    // `feedback.submit`, which every role holds. The report binds under the request's tenant context, so another
    // workspace's report is a 404 before the policy runs. Throttled: each POST writes to a thread others read.
    Route::middleware(['can:feedback.submit', 'can:participate,feedbackReport', 'throttle:feedback-thread'])->group(function (): void {
        Route::post('/feedback/{feedbackReport}/confirm', [FeedbackThreadController::class, 'confirm'])->name('feedback.confirm');
        Route::post('/feedback/{feedbackReport}/reopen', [FeedbackThreadController::class, 'reopen'])->name('feedback.reopen');
        Route::post('/feedback/{feedbackReport}/comments', [FeedbackThreadController::class, 'comment'])->name('feedback.comments.store');
    });
    // A comment's picture, under `feedback.view` like every feedback screenshot (ADR-0015 §D9); the comment binds
    // scoped to its report.
    Route::get('/feedback/{feedbackReport}/comments/{comment}/screenshot', [FeedbackThreadController::class, 'commentScreenshot'])
        ->middleware('can:feedback.view')->scopeBindings()->name('feedback.comments.screenshot');

    // Scoping hierarchy (Increment G10b2) — the UI over the G10b1 backend, and the surface that makes the
    // Reviewer role assignable. Gates mirror ScopeNodePolicy (every method = `scopes.manage`) and
    // ResourceGrantPolicy (`forms.collaborators.manage`). Those two permissions travel together under today's
    // 5-role matrix but are DISTINCT catalog entries, so the grant routes carry their own gate rather than
    // riding the hierarchy one — the same separation `routes/api.php` relies on to make one coarse ability safe.
    //
    // No `ability:` middleware here, unlike the /api/v1 twins: that is Sanctum token-scope middleware and a
    // session request carries no access token. The policy gate IS the authorization on this surface.
    //
    // /scopes/grants would collide with the {scopeNode} pattern, so grants live at their own top-level path
    // (mirroring api.v1.resource-grants.*). Static `impact`/`grants`/`move` segments are declared before the
    // bare PATCH/DELETE {scopeNode} routes.
    Route::get('/scopes', [ScopeNodeController::class, 'index'])
        ->middleware('can:viewAny,'.ScopeNode::class)->name('scopes.index');
    Route::post('/scopes', [ScopeNodeController::class, 'store'])
        ->middleware('can:create,'.ScopeNode::class)->name('scopes.store');
    // The two read-only JSON sidecars (consumed by builderClient, not Inertia): the blast-radius preview the
    // grant modal blocks its confirm on, and the selected node's grant list. Reads only — every mutation on
    // this page is an Inertia visit, because a domain exception on a web route redirects rather than
    // returning JSON (see ScopeNodeController's class docblock).
    Route::get('/scopes/{scopeNode}/impact', [ScopeNodeController::class, 'impact'])
        ->middleware('can:view,scopeNode')->name('scopes.impact');
    Route::get('/scopes/{scopeNode}/grants', [ScopeNodeController::class, 'grants'])
        ->middleware('can:view,scopeNode')->name('scopes.grants');
    Route::post('/scopes/{scopeNode}/move', [ScopeNodeController::class, 'move'])
        ->middleware('can:update,scopeNode')->name('scopes.move');
    Route::patch('/scopes/{scopeNode}', [ScopeNodeController::class, 'update'])
        ->middleware('can:update,scopeNode')->name('scopes.update');
    Route::delete('/scopes/{scopeNode}', [ScopeNodeController::class, 'destroy'])
        ->middleware('can:delete,scopeNode')->name('scopes.destroy');

    // Grants on a scope node. `create` is the base gate; the per-grant escalation rules (no self-grant, no
    // granting wider than your own capacity) are ResourceGrantPolicy::grantCapacity, authorized in the
    // controller because they depend on the capacity and recipient. Revoke gates on `delete`, not
    // grantCapacity — de-escalation is always safe, including revoking a grant you did not issue.
    Route::post('/resource-grants', [ResourceGrantController::class, 'store'])
        ->middleware('can:create,'.ResourceGrant::class)->name('resource-grants.store');
    Route::delete('/resource-grants/{resourceGrant}', [ResourceGrantController::class, 'destroy'])
        ->middleware('can:delete,resourceGrant')->name('resource-grants.destroy');

    // Forms — the durable form record + draft/publish lifecycle (Increment D3). Authorization is the
    // FormPolicy .any/.own composition, resolved by the `can:<ability>,<model>` middleware. The
    // interactive section/field builder is Increment D4; D3 delivers list + metadata + publish/restore.
    Route::get('/forms', [FormController::class, 'index'])
        ->middleware('can:viewAny,'.Form::class)->name('forms.index');
    Route::post('/forms', [FormController::class, 'store'])
        ->middleware('can:create,'.Form::class)->name('forms.store');

    // Forms-list folders (M131, `R-9e634897`, `D78`/`D79`): anyone who may create forms creates one; only
    // `forms.edit.any` renames or deletes one (FormFolderPolicy). `/form-folders`, not `/forms/folders`, so the
    // static segment can never be captured as a {form} binding. Deleting unfiles the folder's forms, at the FK.
    Route::post('/form-folders', [FormFolderController::class, 'store'])
        ->middleware('can:create,'.FormFolder::class)->name('form-folders.store');
    Route::patch('/form-folders/{formFolder}', [FormFolderController::class, 'update'])
        ->middleware('can:update,formFolder')->name('form-folders.update');
    Route::delete('/form-folders/{formFolder}', [FormFolderController::class, 'destroy'])
        ->middleware('can:delete,formFolder')->name('form-folders.destroy');

    // Form templates (Increment G9a) — the onboarding gallery + instantiate. Registered before the
    // /forms/{form} patterns so the static `templates` segment is never captured as a {form} binding.
    // Both gate on can:create,Form (the gallery exists to create a form from a template); instantiate
    // clones the template's schema_blueprint into a brand-new form's draft (never a live reference).
    Route::get('/forms/templates', [FormTemplateController::class, 'index'])
        ->middleware(['can:create,'.Form::class, 'feature:form_templates'])->name('forms.templates.index');
    Route::post('/forms/templates/{template}/instantiate', [FormTemplateController::class, 'instantiate'])
        ->middleware(['can:create,'.Form::class, 'feature:form_templates'])->name('forms.templates.instantiate');

    // The form hub (Increment J2b, PRD §3.7 "a form is a hub … rather than a row that fans out into
    // unlinked screens"). ⚠️ REGISTERED AFTER /forms/templates ABOVE — the H14 static-segment rule; a
    // {form} pattern declared first would capture `templates` as a form id.
    //
    // ⚠️ `can:viewOverview,form`, NOT `can:view,form`. FormPolicy::view delegates to canEdit, so it admits
    // the same set as `update` and refuses a Reviewer and a Viewer — the two roles that arrive here from
    // the inbox, the audit ledger and global search, and the whole reason this page exists. The analytics
    // route below keeps `can:view,form` deliberately unchanged; FormAnalyticsGateTest pins its refusals.
    //
    // Until J2b a GET here matched the URI but not the method, so it answered 405 rather than 404 — which
    // is why nothing in the product could link to a form and every such link went to /forms or the builder.
    Route::get('/forms/{form}', FormHubController::class)
        ->middleware('can:viewOverview,form')->name('forms.show');
    Route::patch('/forms/{form}', [FormController::class, 'update'])
        ->middleware('can:update,form')->name('forms.update');
    Route::post('/forms/{form}/archive', [FormController::class, 'archive'])
        ->middleware('can:delete,form')->name('forms.archive');
    Route::post('/forms/{form}/publish', [FormPublishController::class, 'store'])
        ->middleware('can:publish,form')->name('forms.publish');
    Route::post('/forms/{form}/versions/{version}/restore', [FormPublishController::class, 'restore'])
        ->middleware('can:update,form')->name('forms.restore');

    // Save a form as a tenant-owned private template (Increment G9a) — snapshots the current draft's live
    // rows into a new form_templates row. A read/derive of the form → gated can:view,form (mirrors export).
    Route::post('/forms/{form}/save-as-template', [FormTemplateController::class, 'storeFromForm'])
        ->middleware(['can:view,form', 'feature:form_templates'])->name('forms.templates.store-from-form');

    // XLSForm export (Increment G7a) — download any version (draft or published) as an .xlsx workbook, the
    // browser-facing twin of the doc-pinned /api/v1 endpoint. {version} is scope-bound to {form}; gated
    // can:view,form (read access), mirroring the submissions-export download.
    Route::get('/forms/{form}/versions/{version}/xlsform', [FormXlsformController::class, 'export'])
        ->scopeBindings()
        ->middleware(['can:view,form', 'feature:xlsform_export'])->name('forms.xlsform.export');

    // XLSForm import (Increment G7b) — destructively replace the form's current DRAFT with an uploaded .xlsx
    // (docs/xlsform-interop-spec.md §5, mirroring "restore version"). A write → gated can:update,form (not the
    // export's read gate); parse failures reject the file UPFRONT, before the draft is touched.
    Route::post('/forms/{form}/draft/xlsform-import', [FormXlsformController::class, 'import'])
        ->middleware(['can:update,form', 'feature:xlsform_export'])->name('forms.xlsform.import');

    // Printable blank form (Increment I12) — a published version typeset for a pen, and the artifact
    // the OCR chain's filled scans are produced FROM (`docs/ocr-pipeline-design.md` §2.5). Shaped
    // after the XLSForm export directly above it: {version} scope-bound to {form}, gated `can:view,form`
    // (a read/derive of the form's own structure), delivered as a file rather than an Inertia visit.
    //
    // UNGATED by plan, deliberately. The obvious-looking `feature:ocr_single` would be wrong twice:
    // that key is Professional+ in PlanCatalog, and printing a blank form is useful with no OCR
    // anywhere in the picture — a field team printing forms to fill by hand and key in later needs
    // nothing from the OCR pipeline. Same posture as I1's share surface and the submission PDF.
    //
    // A DRAFT version 404s, in the controller rather than here: a route middleware cannot read the
    // bound row's status without a query, and the reasoning belongs next to the abort.
    Route::get('/forms/{form}/versions/{version}/print', FormPrintController::class)
        ->scopeBindings()
        ->middleware('can:view,form')->name('forms.print');

    // M172 (`R-52f5ad93`, `D133`): an old version opened read-only from the hub's Versions panel — Print blank's shape and
    // gate, the draft refused in the controller for the same reason.
    Route::get('/forms/{form}/versions/{version}/view', FormVersionViewController::class)
        ->scopeBindings()
        ->middleware('can:view,form')->name('forms.versions.view');

    // M189 (`version-diff-ui`, `D169`): two versions compared — View's gate. NOT `scopeBindings`: with two version
    // parameters it scopes `{to}` to `{from}`; the controller checks both against the form. `whereUuid` keeps a malformed
    // id a 404 rather than a Postgres 22P02.
    Route::get('/forms/{form}/compare/{from}/{to}', FormVersionCompareController::class)
        ->whereUuid(['from', 'to'])
        ->middleware('can:view,form')->name('forms.versions.compare');

    // Interactive builder (Increment D4a) — the three-pane workspace + its fine-grained mutation surface.
    // `show` renders the page; the rest are JSON edits the builder's CSRF fetch sidecar calls directly
    // (not Inertia visits, so the client keeps its undo/redo state). All gated by can:update,form; every
    // mutation edits the form's DRAFT version only (the draft_child RLS guard is the DB backstop, and
    // FormBuilderService adds a clean refusal). Content edits carry an updated_at token → 409 on drift.
    // M172 (`R-81756e95`): every WRITE also carries the draft the page was loaded with — `builder.draft` answers a
    // page left open across a publish 409 `draft_superseded` before any FormRequest validates it. Never on a GET.
    Route::get('/forms/{form}/builder', [FormBuilderController::class, 'show'])
        ->middleware('can:update,form')->name('forms.builder');
    Route::post('/forms/{form}/sections', [FormBuilderController::class, 'storeSection'])
        ->middleware(['can:update,form', 'builder.draft'])->name('forms.sections.store');
    Route::patch('/forms/{form}/sections/{section}', [FormBuilderController::class, 'updateSection'])
        ->middleware(['can:update,form', 'builder.draft'])->name('forms.sections.update');
    Route::delete('/forms/{form}/sections/{section}', [FormBuilderController::class, 'destroySection'])
        ->middleware(['can:update,form', 'builder.draft'])->name('forms.sections.destroy');
    Route::post('/forms/{form}/fields', [FormBuilderController::class, 'storeField'])
        ->middleware(['can:update,form', 'builder.draft'])->name('forms.fields.store');
    Route::patch('/forms/{form}/fields/{field}', [FormBuilderController::class, 'updateField'])
        ->middleware(['can:update,form', 'builder.draft'])->name('forms.fields.update');
    Route::delete('/forms/{form}/fields/{field}', [FormBuilderController::class, 'destroyField'])
        ->middleware(['can:update,form', 'builder.draft'])->name('forms.fields.destroy');
    // M172 (`R-a44638b6`, `D133`): how many responses hold an answer to a question; M188 (`R-3894369d`): its history. Reads.
    Route::get('/forms/{form}/fields/{field}/answers', [FormBuilderController::class, 'answeredCount'])
        ->middleware('can:update,form')->name('forms.fields.answers');
    Route::get('/forms/{form}/fields/{field}/history', [FormBuilderController::class, 'history'])
        ->middleware('can:update,form')->name('forms.fields.history');
    // M281 (`R-ed3b1699`): a section's history. A read, as a question's is.
    Route::get('/forms/{form}/sections/{section}/history', [FormBuilderController::class, 'sectionHistory'])
        ->middleware('can:update,form')->name('forms.sections.history');
    Route::post('/forms/{form}/fields/{field}/duplicate', [FormBuilderController::class, 'duplicateField'])
        ->middleware(['can:update,form', 'builder.draft'])->name('forms.fields.duplicate');
    // M240 (`builder-copy-section`, `D224`): copy ticked questions, or a section with its questions, every link inside the
    // copy pointing at the copies; and delete several questions at once, the builder's undo of a copy. `duplicate` and
    // `delete-many` are literal segments with no `{field}`, so they never collide with the fields/{field} routes.
    Route::post('/forms/{form}/fields/duplicate', [FormBuilderController::class, 'duplicateFields'])
        ->middleware(['can:update,form', 'builder.draft'])->name('forms.fields.duplicate-many');
    Route::post('/forms/{form}/fields/delete-many', [FormBuilderController::class, 'destroyFields'])
        ->middleware(['can:update,form', 'builder.draft'])->name('forms.fields.destroy-many');
    Route::post('/forms/{form}/sections/{section}/duplicate', [FormBuilderController::class, 'duplicateSection'])
        ->middleware(['can:update,form', 'builder.draft'])->name('forms.sections.duplicate');
    // Type conversion (Increment M122): its own controller and endpoint, never the autosave PATCH, whose
    // configRules() dispatch on the field's CURRENT type. GET reads every plan with its cross-field census;
    // POST applies one under the token and the confirmed plan's fingerprint.
    Route::get('/forms/{form}/fields/{field}/conversions', [FormFieldConversionController::class, 'index'])
        ->middleware('can:update,form')->name('forms.fields.conversions');
    Route::post('/forms/{form}/fields/{field}/convert', [FormFieldConversionController::class, 'store'])
        ->middleware(['can:update,form', 'builder.draft'])->name('forms.fields.convert');
    // M177 (`R-71509975`): "Other, please specify" on (the choice and the Please specify question, one transaction) and off.
    Route::post('/forms/{form}/fields/{field}/other-specify', [FormFieldOtherSpecifyController::class, 'store'])
        ->middleware(['can:update,form', 'builder.draft'])->name('forms.fields.other-specify.store');
    Route::delete('/forms/{form}/fields/{field}/other-specify', [FormFieldOtherSpecifyController::class, 'destroy'])
        ->middleware(['can:update,form', 'builder.draft'])->name('forms.fields.other-specify.destroy');
    Route::post('/forms/{form}/reorder', [FormBuilderController::class, 'reorder'])
        ->middleware(['can:update,form', 'builder.draft'])->name('forms.reorder');

    // Question library (Increment G9b) — insert a reusable question into the draft, save a draft field back to
    // the library, and refetch the picker list. Draft writes → gated can:update,form like the other builder
    // mutations; insert delegates to SchemaBlueprintMaterializer::materializeField, save to FieldLibrary::fromField.
    // `from-library` is a literal segment (no {field}) so it never collides with the fields/{field} routes above.
    Route::post('/forms/{form}/fields/from-library', [FormBuilderController::class, 'storeFieldFromLibrary'])
        ->middleware(['can:update,form', 'feature:field_library', 'builder.draft'])->name('forms.fields.from-library');
    Route::post('/forms/{form}/fields/{field}/save-to-library', [FormBuilderController::class, 'saveFieldToLibrary'])
        ->middleware(['can:update,form', 'feature:field_library', 'builder.draft'])->name('forms.fields.save-to-library');
    Route::get('/forms/{form}/library-items', [FormBuilderController::class, 'libraryItems'])
        ->middleware(['can:update,form', 'feature:field_library'])->name('forms.library-items');

    // The builder's relevance-graph sidecar (Increment H21d1, Doc #27 §8) — the Logic view's read-only JSON
    // feed of the DRAFT's branching notices, consumed by builderClient like the ScopeNode impact/grants
    // reads above. A read that WRITES NOTHING, so no 409 and no `respond()` mapping; gated `can:update,form`
    // like every other builder route, not `can:view` — this surface exists only inside the editor.
    Route::get('/forms/{form}/graph', [FormBuilderController::class, 'graph'])
        ->middleware('can:update,form')->name('forms.graph');

    // Per-form response statistics (Increment I10c) — docs/PRD.md:198's "Form Owner/Editor view shows:
    // submissions over time for that form … and a breakdown by submission channel".
    //
    // ⚠️ THE ABSENCE OF `feature:advanced_analytics` IS THE DECISION, NOT AN OVERSIGHT. PRD.md:198 is a
    // PHASE-1 acceptance criterion, and ADR-0011 §D9 gates the genuinely Phase-3 surface — arbitrary axis
    // selection, scope-subtree selection, saved views, answer-value aggregation and the streamed export, all
    // of which stay behind the gate on /analytics below. ToggleableModules' own hint for that key already
    // names per-form statistics alongside the dashboard; this page is dashboard family, scoped to one form. The page is
    // built so it CANNOT drift into a second /analytics — five structural mechanisms, listed in
    // FormAnalyticsPresenter's docblock, starting with a one-dependency constructor and no FormRequest.
    // There is deliberately NO /forms/{form}/analytics/export.
    //
    // `can:view,form` is FormPolicy::view — the same read gate save-as-template and the XLSForm export use
    // for a per-form derive, and no new permission key. It resolves to Owner/Admin (forms.edit.any) and to a
    // Form Editor holding an editor grant on THIS form, which is exactly PRD.md:198's stated audience. A
    // Reviewer and a tenant Viewer are refused, and that too is a decision rather than an accident: a
    // Viewer's org-wide surface is /dashboard and a Reviewer's is the inbox, and both already answer "how
    // many responses" for everything they can reach. FormAnalyticsGateTest pins those refusals so a later
    // "tidy-up" to can:viewAny,Submission is visible rather than silent.
    Route::get('/forms/{form}/analytics', FormAnalyticsController::class)
        ->middleware('can:view,form')->name('forms.analytics');

    // Assign a form to the scoping hierarchy (Increment G10b2). Deliberately NOT part of PATCH /forms/{form}:
    // writing scope_node_id confers capacity on the form — and via SubmissionPolicy on its whole submission
    // history — to every holder of a grant on that node and on any includes_descendants ancestor. `can:update,form`
    // alone is held by a plain Form Editor on any form they created, so the hierarchy-authoring permission is
    // stacked on top. Both gates must pass; the write itself is FormService::assignScope (never mass-assignment).
    Route::patch('/forms/{form}/scope', [FormScopeController::class, 'update'])
        ->middleware(['can:update,form', 'can:viewAny,'.ScopeNode::class])->name('forms.scope');

    // File a form into a forms-list folder (M131). Unlike the scope route above this grants nothing, so
    // `can:update,form` alone gates it; the write is still FormService::assignFolder, never mass-assignment.
    Route::patch('/forms/{form}/folder', [FormFolderAssignmentController::class, 'update'])
        ->middleware('can:update,form')->name('forms.folder');

    // Per-form save-and-resume opt-in (Increment H10, UX §5.2). Like the scope route, its own endpoint with a
    // guarded FormService write. `feature:save_and_resume` stacks on `can:update,form` so a form owner can only
    // enable a feature the tenant plan includes; the guest runtime + draft channel both consult the flag.
    Route::patch('/forms/{form}/save-resume', [FormSaveResumeController::class, 'update'])
        ->middleware(['can:update,form', 'feature:save_and_resume'])->name('forms.save-resume');

    // Presentation mode (`D35`, row `R-f1332829`) — one page, or one section at a time. Same shape as the
    // schedule route below: its own endpoint and a guarded FormService::setSinglePageMode write, never
    // mass-assignment — which matters more here than for its siblings, because this column IS fillable.
    //
    // ⚠️ `can:update,form` ALONE, AND THE MISSING SECOND GATE IS THE DECISION RATHER THAN A COPY ERROR. The
    // save-resume route above stacks `feature:save_and_resume` because the entitlement catalog holds a key
    // for it. It holds none for presentation mode, and minting one here would be a pricing decision rather
    // than the enforcement of one — the argument the share route below already makes in full.
    //
    // ⛔ Until this route existed the column had NO writer outside the seeders, so the single-page branch of
    // both readers — the guest runtime and manual encoding — was unreachable for a real tenant despite
    // being built and tested. That is the whole of `R-f1332829`.
    Route::patch('/forms/{form}/page-mode', [FormPageModeController::class, 'update'])
        ->middleware('can:update,form')->name('forms.page-mode');

    // What a form offers after Submit (M248, `D232`) — another response, "Change my answers" until the form closes, or one
    // response. `can:update,form` alone, like page mode: no plan feature covers it. Its own endpoint and a guarded
    // FormService::setAfterSubmit write, because the column is not fillable.
    Route::patch('/forms/{form}/after-submit', [FormAfterSubmitController::class, 'update'])
        ->middleware('can:update,form')->name('forms.after-submit');

    // A form's preset theme (M131, `R-6017d6d8`). `can:update,form` alone, like page mode: `D81` puts presets
    // on every plan, so there is no `feature:` gate — the workspace's own brand colour stays Starter+.
    Route::patch('/forms/{form}/theme', [FormThemeController::class, 'update'])
        ->middleware('can:update,form')->name('forms.theme');

    // Scheduled forms (Increment H12a) — set/clear a form's open/close window + response cap. Its own route +
    // guarded FormService::setSchedule write. Ungated (all tiers): scheduled forms carry no plan feature, so
    // only can:update,form gates it (schedule config is an editor's job, like save-resume/scope above).
    Route::patch('/forms/{form}/schedule', [FormScheduleController::class, 'update'])
        ->middleware('can:update,form')->name('forms.schedule');

    // The confirmation message (Increment H6a, Doc #26 §6.2) — the thank-you copy the guest runtime shows
    // after a submit, and the first author-editable text that may carry `${key}` piping holes. Same shape
    // as the schedule route above: its own endpoint, a guarded FormService::setConfirmationMessage write,
    // ungated by plan (confirmation copy carries no tier feature). The request rule checks grammar; the
    // publish gate resolves the references.
    Route::patch('/forms/{form}/confirmation', [FormConfirmationMessageController::class, 'update'])
        ->middleware('can:update,form')->name('forms.confirmation');

    // The share surface (Increment I1, PRD Feature #3) — the public link name + the guest-access toggle, the
    // two columns the guest runtime resolves on and that until now had no writer outside the XLSForm importer
    // and the e2e seeder. Same shape as the four routes above: its own endpoint, a guarded
    // FormService::setShareSettings write, never mass-assignment (both columns ARE fillable, and together they
    // are the difference between a private draft and an open collection endpoint).
    //
    // Ungated by plan, deliberately: no entitlement in the catalog covers guest forms, and inventing one here
    // would be a pricing decision rather than the enforcement of one. What IS tiered — reaching the form on a
    // custom domain — is gated on the domains surface, where that was decided.
    //
    // The QR is a GET on the same gate rather than a data URI in the page props, so "download the QR" is a
    // plain browser navigation (the XLSForm-export precedent) instead of a canvas round-trip.
    Route::patch('/forms/{form}/share', [FormShareController::class, 'update'])
        ->middleware('can:update,form')->name('forms.share');
    Route::get('/forms/{form}/share/qr.svg', FormShareQrController::class)
        ->middleware('can:update,form')->name('forms.share.qr');

    // Manual encoding (Increment F4b) — the first Submission Pipeline channel with a UI. Authorization is
    // SubmissionPolicy::create (submissions.create + per-form collaborator scope + the form is published),
    // resolved by `can:create,<Submission>,form`: the Authorize middleware passes the Submission class-string
    // (which selects the policy) plus the route-bound {form} as the extra policy argument. `store` funnels
    // the raw answers into the single SubmissionPipeline (structural → integrity → semantic → persist).
    Route::get('/forms/{form}/submissions/create', [SubmissionController::class, 'create'])
        // The encode page renders the G5b2 geo control's Leaflet map → scope the OSM tile-origin CSP here
        // (ADR-0006 D3). Only the GET page needs it; the POST store returns a redirect/JSON.
        ->middleware(['can:create,'.Submission::class.',form', PublicRuntimeSecurityHeaders::class])
        ->name('forms.submissions.create');
    Route::post('/forms/{form}/submissions', [SubmissionController::class, 'store'])
        ->middleware('can:create,'.Submission::class.',form')->name('forms.submissions.store');

    // Save-as-draft for manual encoding (Increment I9b) — PRD Feature #7's last gap. UNGATED twice over, and
    // both omissions are deliberate: no `feature:save_and_resume` (docs/ux/form-filling-ux-flow.md pins this
    // as "the one channel never gated behind a paid plan" — losing an hour of transcription is data loss, not
    // a missing convenience) and no `$form->save_and_resume` check (that column is the author's decision about
    // RESPONDENTS parking a response, a different question from whether staff may avoid retyping).
    // Same `can:create` gate as submitting: a draft IS a submissions row, and promoting it is the submission.
    Route::post('/forms/{form}/submissions/draft', [SubmissionDraftController::class, 'store'])
        ->middleware('can:create,'.Submission::class.',form')->name('forms.submissions.draft');

    // Resume a saved draft — the encode page hydrated with its stored answers. Bound on the SUBMISSION, so
    // the gate is the bound-model form against a Submission-argument policy method; `promote` is reused
    // rather than minting a third ability, because "may resume this draft" and "may finalize this draft" are
    // the same claim. Carries the same OSM tile CSP as the create page — it renders the same geo control.
    Route::get('/submissions/{submission}/resume', [SubmissionDraftController::class, 'edit'])
        ->middleware(['can:promote,submission', PublicRuntimeSecurityHeaders::class])
        ->name('submissions.resume');

    // Submissions inbox (Increment F7) — the authenticated read + review + export surface over every pipeline
    // channel. `viewAny`/`view` gate the pages (SubmissionPolicy); row-level visibility (tenant-wide for
    // Owner/Admin/Viewer, own-forms for Editor/Reviewer) is the presenter's `visibleTo` scope. Review
    // transitions gate on submissions.review.*; export is per-form (its columns are form-specific) and gates on
    // submissions.export via the bound {form}. All bind under RLS context (tenancy runs before SubstituteBindings).
    Route::get('/submissions', [SubmissionInboxController::class, 'index'])
        ->middleware('can:viewAny,'.Submission::class)->name('submissions.index');
    Route::get('/submissions/{submission}', [SubmissionInboxController::class, 'show'])
        ->middleware('can:view,submission')->name('submissions.show');
    Route::patch('/submissions/{submission}/review', [SubmissionReviewController::class, 'update'])
        ->middleware('can:review,submission')->name('submissions.review');
    Route::get('/forms/{form}/submissions/export', [SubmissionInboxController::class, 'export'])
        ->middleware('can:export,'.Submission::class.',form')->name('forms.submissions.export');
    // One form's responses (Increment J2c) — the Responses tab of the form hub's strip, and the destination
    // `FormTabSet` pointed at the filtered global inbox for until this route existed.
    //
    // ⚠️ DECLARED AFTER `/submissions/create` (above) AND `/submissions/export` (immediately above), the
    // H14 static-segment rule: those are more specific URIs on the same prefix, and a bare `{form}/submissions`
    // registered first is fine for THESE two (their extra segment disambiguates) but the ordering is kept
    // uniform so the next author adding a `/forms/{form}/submissions/{something}` does not have to notice.
    // Note a GET here answered **405** rather than 404 before J2c — `forms.submissions.store` already owns
    // this exact URI on POST — which is the same "the URI matched but the method did not" shape that hid the
    // missing form hub until J2b.
    //
    // ⚠️ TWO GATES, the `forms.scope` precedent above. `can:viewAny,Submission` is the inbox's own gate and
    // is what `FormTabSet` keys the Responses tab on; `can:viewOverview,form` is what bounds the {form}
    // binding, without which any member holding `submissions.view` could read ANY form's title above an
    // empty list. Together they admit all five roles, scoped — which `FormTabSetReachabilityTest` requires,
    // since it drives this URL as a plain Viewer.
    Route::get('/forms/{form}/submissions', [SubmissionInboxController::class, 'forForm'])
        ->middleware(['can:viewOverview,form', 'can:viewAny,'.Submission::class])
        ->name('forms.submissions.index');
    // Queued single-submission PDF (Increment H17). POST, not GET: it has side effects (an audit row, a
    // metered export, a queued job). Gates on `can:view` rather than the per-form `can:export` used
    // above — the file contains exactly the one submission the user is already permitted to read on
    // this page, so requiring the form-wide export capability would be a stricter gate than the data
    // warrants. Returns a redirect + toast; the artifact arrives by email and on the detail page.
    Route::post('/submissions/{submission}/pdf', [SubmissionInboxController::class, 'generatePdf'])
        ->middleware('can:view,submission')->name('submissions.pdf');

    // Post-submission answer editing (Increment I9c, PRD Feature #12) — correcting a FINALIZED submission's
    // answers. `can:update,submission` is SubmissionPolicy::update, the first code to consume
    // `submissions.edit.any/.own` (seeded to Owner/Admin and Form Editor since Phase 0 with nothing behind
    // them). Note the gate is NOT `can:review`: a Reviewer may decide a submission's outcome and may not
    // rewrite its answers, which are different powers held by different roles.
    //
    // The GET carries the OSM tile CSP for the same reason the create and resume pages do — it renders the
    // same G5b2 geo control (ADR-0006 D3). The PATCH returns a redirect and needs none.
    //
    // Which STATES are editable is not expressed here: a route middleware cannot read the row's status
    // without a query, and the answer has to be re-asserted under a lock anyway (a reviewer can archive the
    // row between the page loading and Save). SubmissionAnswerEditService::EDITABLE owns it.
    Route::get('/submissions/{submission}/edit', [SubmissionEditController::class, 'edit'])
        ->middleware(['can:update,submission', PublicRuntimeSecurityHeaders::class])
        ->name('submissions.edit');
    Route::patch('/submissions/{submission}/answers', [SubmissionEditController::class, 'update'])
        ->middleware('can:update,submission')->name('submissions.answers.update');

    // Attachments (Increment G6) — the shared polymorphic media write path. `store` stages an uploaded file
    // against the form's published version (SubmissionPipeline re-points it to the submission at persist),
    // gated by the same create policy as manual encoding. `show` streams a stored file back for the inbox/
    // encode preview, gated on AttachmentPolicy::view and withheld until its scan status is servable. RLS
    // scopes both to the tenant (a cross-tenant {attachment} id 404s at binding).
    Route::post('/forms/{form}/attachments', [AttachmentController::class, 'store'])
        ->middleware('can:create,'.Submission::class.',form')->name('forms.attachments.store');
    Route::get('/attachments/{attachment}', [AttachmentController::class, 'show'])
        ->middleware('can:view,attachment')->name('attachments.show');

    // Webhook management + delivery-log UI (Increment H14) — the session-authed Inertia surface over the
    // H13a/H13b engine, delegating to the SAME WebhookEndpointService as the /api/v1 twins (routes/api.php).
    // Gates mirror the API MINUS `ability:` (Sanctum token-scope only; a session carries no token, so the
    // WebhookEndpointPolicy `can:` gate IS the authorization here). `feature:webhooks` stacks the Starter+ plan
    // gate — the nav item is hidden for tiers without it, and a direct visit bounces with an upgrade toast.
    // Static action segments (/test, /rotate-secret, /deliveries) are declared before the bare
    // GET/PATCH/DELETE {webhookEndpoint} routes so they are never captured as a binding. Every mutation is an
    // Inertia visit → redirect + flash; there is no JSON sidecar (test.ping flashes its synchronous result).
    Route::get('/webhooks', [WebhookController::class, 'index'])
        ->middleware(['can:viewAny,'.WebhookEndpoint::class, 'feature:webhooks'])->name('webhooks.index');
    Route::post('/webhooks', [WebhookController::class, 'store'])
        ->middleware(['can:create,'.WebhookEndpoint::class, 'feature:webhooks'])->name('webhooks.store');
    Route::post('/webhooks/{webhookEndpoint}/test', [WebhookController::class, 'test'])
        ->middleware(['can:update,webhookEndpoint', 'feature:webhooks'])->name('webhooks.test');
    Route::post('/webhooks/{webhookEndpoint}/rotate-secret', [WebhookController::class, 'rotateSecret'])
        ->middleware(['can:update,webhookEndpoint', 'feature:webhooks'])->name('webhooks.rotate-secret');
    Route::post('/webhooks/{webhookEndpoint}/deliveries/{webhookDelivery}/redeliver', [WebhookController::class, 'redeliver'])
        ->middleware(['can:update,webhookEndpoint', 'feature:webhooks'])->name('webhooks.deliveries.redeliver');
    Route::get('/webhooks/{webhookEndpoint}', [WebhookController::class, 'show'])
        ->middleware(['can:view,webhookEndpoint', 'feature:webhooks'])->name('webhooks.show');
    Route::patch('/webhooks/{webhookEndpoint}', [WebhookController::class, 'update'])
        ->middleware(['can:update,webhookEndpoint', 'feature:webhooks'])->name('webhooks.update');
    Route::delete('/webhooks/{webhookEndpoint}', [WebhookController::class, 'destroy'])
        ->middleware(['can:delete,webhookEndpoint', 'feature:webhooks'])->name('webhooks.destroy');

    // Custom-domain admin UI (Increment H22b / ADR-0012) — the session-authed Inertia surface over the H22a
    // lifecycle, delegating to the SAME CustomDomainService as the /api/v1 twins (routes/api.php). Gates
    // mirror those twins MINUS `ability:manage:domains`, which is Sanctum token-scope middleware a session
    // request cannot carry; `can:tenant.settings.manage` IS the authorization here (the H14 convention). It
    // is a bare permission rather than a policy because there is no per-instance authorization question —
    // and the resource deliberately has no policy at all (see the API block for why).
    //
    // ⚠️ index AND destroy CARRY NO `feature:` GATE, AND THAT IS NOT AN OVERSIGHT. ADR-0012 §D9: a tenant
    // downgraded off Business keeps a LIVE, resolving hostname, so gating the read would strand it with a
    // domain it can see nowhere and remove nowhere. The nav item still requires the feature, so an
    // unentitled tenant does not see a destination — it reaches this page from the Settings link that
    // appears only once it actually holds a domain.
    //
    // {domain} IS NOT A BOUND MODEL — `domains` is RLS-exempt, so implicit binding would resolve any
    // tenant's row with no database backstop; the controller filters by tenant_id explicitly. Static action
    // segments precede the bare DELETE {domain} route (the H14 rule).
    //
    // THERE IS DELIBERATELY NO ACTIVATE ROUTE. /primary is not one: it refuses any domain that is not
    // already live, so it chooses among hosts an operator activated and can never produce one.
    Route::get('/domains', [DomainController::class, 'index'])
        ->middleware('can:tenant.settings.manage')->name('domains.index');
    Route::post('/domains', [DomainController::class, 'store'])
        ->middleware(['can:tenant.settings.manage', 'feature:custom_domain'])->name('domains.store');
    Route::post('/domains/{domain}/verify', [DomainController::class, 'verify'])
        ->where('domain', '[A-Za-z0-9.-]+')
        ->middleware(['can:tenant.settings.manage', 'feature:custom_domain'])->name('domains.verify');
    Route::post('/domains/{domain}/primary', [DomainController::class, 'primary'])
        ->where('domain', '[A-Za-z0-9.-]+')
        ->middleware(['can:tenant.settings.manage', 'feature:custom_domain'])->name('domains.primary');
    Route::delete('/domains/{domain}', [DomainController::class, 'destroy'])
        ->where('domain', '[A-Za-z0-9.-]+')
        ->middleware('can:tenant.settings.manage')->name('domains.destroy');

    // Native-connector management UI (Increment H15b) — the session-authed Inertia surface over the H15a
    // framework, delegating to the SAME ConnectionService / ConnectionSubscriptionService as the /api/v1 twins
    // (routes/api.php). Gates mirror the API MINUS `ability:` (Sanctum token-scope only; a session carries no
    // token, so the policy `can:` gate IS the authorization here) plus the `feature:native_connectors` Starter+
    // plan gate — the nav item is hidden for tiers without it, and a direct visit bounces with an upgrade toast.
    //
    // SHALLOW NESTING: only `store` binds a {connection}, because a rule is created ON a grant but thereafter
    // has its own page. The rest are flat and gated by ConnectionSubscriptionPolicy — a nested {connection}
    // binding would 404 after a disconnect, which soft-deletes the grant while KEEPING its rules (paused).
    // Nothing here can shadow /integrations/{provider}/connect below: that pattern's third segment must be the
    // literal string `connect`. Static `/test` precedes the bare {connectionSubscription} verbs (the H14 rule).
    Route::get('/integrations', [ConnectionController::class, 'index'])
        ->middleware(['can:viewAny,'.Connection::class, 'feature:native_connectors'])->name('integrations.index');
    Route::get('/integrations/rules/{connectionSubscription}', [ConnectionRuleController::class, 'show'])
        ->middleware(['can:view,connectionSubscription', 'feature:native_connectors'])->name('integrations.rules.show');
    Route::post('/integrations/rules/{connectionSubscription}/test', [ConnectionRuleController::class, 'test'])
        ->middleware(['can:update,connectionSubscription', 'feature:native_connectors'])->name('integrations.rules.test');
    Route::patch('/integrations/rules/{connectionSubscription}', [ConnectionRuleController::class, 'update'])
        ->middleware(['can:update,connectionSubscription', 'feature:native_connectors'])->name('integrations.rules.update');
    Route::delete('/integrations/rules/{connectionSubscription}', [ConnectionRuleController::class, 'destroy'])
        ->middleware(['can:delete,connectionSubscription', 'feature:native_connectors'])->name('integrations.rules.destroy');
    Route::post('/integrations/connections/{connection}/rules', [ConnectionRuleController::class, 'store'])
        ->middleware(['can:update,connection', 'feature:native_connectors'])->name('integrations.rules.store');
    // The one read-only JSON sidecar on this surface (the scopes.impact/scopes.grants precedent) — the channel
    // picker must load without navigating. Every MUTATION above is an Inertia visit, chosen when a domain
    // exception on a web route redirected even a fetch (it has answered a JSON caller in JSON since M90).
    Route::get('/integrations/connections/{connection}/channels', [ConnectionController::class, 'channels'])
        ->middleware(['can:view,connection', 'feature:native_connectors'])->name('integrations.connections.channels');
    // H16b — the tabular-destination sidecars, the Sheets counterpart to the channel picker above. The read
    // is `can:view` like `channels`; the CREATE is `can:update,connection` because it writes a document into
    // the tenant's Drive using their grant, which is not something a reader may do with it.
    //
    // ⚠️ The create is a POST behind a fetch, which the comment above says this surface does not do. The
    // reason that rule was made — a domain exception on a web route became a 302 a fetch client followed into
    // HTML — no longer holds since M90, and TabularDestinationDirectory never throws anyway: it answers 200 with
    // a nullable `error`. See ConnectionController::createDestination() for why an Inertia visit is wrong.
    //
    // H16c renamed these from `/sheets`: Airtable goes through the same pair, and a base picker calling
    // `/sheets?reference=appXXXX` reads as a bug. Safe to rename — both are internal sidecars with no consumer
    // outside this app's own client.
    // The mappable-column catalog depends on a choice made INSIDE the open modal (which form the rule is
    // scoped to), so it cannot be an index prop without discarding the half-written rule to learn it.
    Route::get('/integrations/connections/{connection}/columns', [ConnectionController::class, 'mappableColumns'])
        ->middleware(['can:view,connection', 'feature:native_connectors'])->name('integrations.connections.columns');
    Route::get('/integrations/connections/{connection}/destinations', [ConnectionController::class, 'inspectDestination'])
        ->middleware(['can:view,connection', 'feature:native_connectors'])->name('integrations.connections.destinations.inspect');
    Route::post('/integrations/connections/{connection}/destinations', [ConnectionController::class, 'createDestination'])
        ->middleware(['can:update,connection', 'feature:native_connectors'])->name('integrations.connections.destinations.store');
    Route::delete('/integrations/connections/{connection}', [ConnectionController::class, 'destroy'])
        ->middleware(['can:delete,connection', 'feature:native_connectors'])->name('integrations.connections.destroy');

    // Native-connector OAuth start (H15a / ADR-0009). The ONLY half of the flow with a session: it mints the
    // signed `state` that carries tenant + user identity to the central-domain callback (routes/connectors.php),
    // which has no session to read them from, and redirects away to the provider's consent screen.
    //
    // Gates mirror the API MINUS `ability:` — a session carries no token, so the ConnectionPolicy `can:` gate
    // IS the authorization here (the H14 convention) — plus the `feature:native_connectors` Starter+ plan gate.
    // No page is rendered: H15a is backend+api, and H15b builds the Integrations UI that links here.
    Route::get('/integrations/{provider}/connect', [ConnectorAuthController::class, 'redirect'])
        ->middleware(['can:create,'.Connection::class, 'feature:native_connectors'])
        ->name('integrations.connect');

    // Cross-form analytics (ADR-0011, Increment H24b2) — the Business-gated page over H24a's substrate.
    // Gates mirror the /api/v1 twins (routes/api.php) key for key MINUS `ability:read:analytics`, which is
    // Sanctum token-scope middleware a session request cannot carry; the policy `can:` gate IS the
    // authorization here. `viewAny` is doing real work on the read routes: SavedReportViewPolicy's docblock
    // records that it doubles as the gate for the report/question surfaces, which have no model of their own.
    //
    // §D9: the surface is HIDDEN for a tenant without `advanced_analytics`, never locked-with-upsell —
    // Business is seeded is_active:false, so an upgrade CTA would point at a plan nobody can buy. A direct
    // visit still bounces off `feature:` with a toast.
    //
    // Filters are QUERY PARAMS on the index route, re-fetched as Inertia partial reloads — there is no JSON
    // sidecar here. The question aggregate would be the obvious candidate; it can raise a domain exception,
    // which before M90 was a 302 with a flash even to an XHR (since M90, JSON for a JSON caller), and it is
    // a function of the whole declaration, which already lives in the URL.
    //
    // Static segments precede the binding (the H14 rule): /analytics/export and /analytics/views are declared
    // before /analytics/views/{savedReportView}, and there is no /analytics/{binding} route at all.
    Route::get('/analytics', [AnalyticsController::class, 'index'])
        ->middleware(['can:viewAny,'.SavedReportView::class, 'feature:advanced_analytics'])->name('analytics.index');
    Route::get('/analytics/export', [AnalyticsController::class, 'export'])
        ->middleware(['can:viewAny,'.SavedReportView::class, 'feature:advanced_analytics'])->name('analytics.export');
    Route::post('/analytics/views', [AnalyticsViewController::class, 'store'])
        ->middleware(['can:create,'.SavedReportView::class, 'feature:advanced_analytics'])->name('analytics.views.store');
    // update/delete gate on the BOUND INSTANCE, where the policy's owner check runs: saved_report_views is
    // `strict` RLS, which scopes to the tenant only, so without it any co-tenant could edit a colleague's view.
    Route::patch('/analytics/views/{savedReportView}', [AnalyticsViewController::class, 'update'])
        ->middleware(['can:update,savedReportView', 'feature:advanced_analytics'])->name('analytics.views.update');
    Route::delete('/analytics/views/{savedReportView}', [AnalyticsViewController::class, 'destroy'])
        ->middleware(['can:delete,savedReportView', 'feature:advanced_analytics'])->name('analytics.views.destroy');

    // The data explorer (ADR-0025, M236) — a member's own charts, in a route file of its own. It is mounted
    // here, inside this group, so its routes carry exactly the middleware every route above carries.
    require __DIR__.'/explorer.php';

    /*
    | The audit log (Increment I2, PRD Feature #12) — the Owner/Admin compliance ledger, the first surface
    | that lets a human READ what H4 has been writing since July.
    |
    | `can:viewAny,Audit` IS the authorization: AuditPolicy resolves exactly the `audit_log.view`
    | permission, seeded to Owner and Admin only and explicitly withheld from Viewer. No `ability:` — that
    | is Sanctum token-scope middleware and a session carries no token (the H14 convention).
    |
    | NO `feature:` GATE, AND THE ABSENCE IS DELIBERATE. `PlanCatalog` defines no audit key on any tier,
    | because accountability is a baseline obligation rather than an upsell — so unlike Analytics, Webhooks,
    | Integrations and Domains, this destination turns on a permission alone. Adding a feature key here
    | would be MAKING a pricing decision rather than enforcing one (the I1 forms.share precedent).
    |
    | Static segment before any binding (the H14 rule): /audit-log/export is declared here, and there is
    | deliberately NO /audit-log/{audit} route. An audit row has no detail page — the before/after diff is
    | rendered from props the list already carries, so the row IS the detail — and a bare {audit} pattern
    | would be the first thing able to shadow /export.
    */
    /*
    | Global search (Increment J1b — PRD §3.7, "global search is non-negotiable").
    |
    | ⚠️ NO `can:` GATE, AND THAT IS THE DESIGN RATHER THAN AN OMISSION. There is no `search` permission and
    | none is coined: the RBAC catalog is closed at 29 keys, and a key whose audience is "every authenticated
    | user" is the dormant-seeded-key anti-pattern this repo has already been bitten by three times.
    | `ApiAbilities` records the same choice for `read:analytics` — map onto existing permissions instead of
    | coining a thirtieth. Authorization is ENTIRELY PER-ARM inside SearchService: each arm answers
    | `allowed()` from an existing key and then applies its own row predicate. A route-level gate would be
    | either too wide (letting a Reviewer's request reach an arm they may not use) or too narrow (refusing a
    | Viewer the submissions arm they legitimately hold).
    |
    | ⚠️ NO `feature:` GATE EITHER. `PlanCatalog` defines no search key on any tier, so adding one would be
    | MAKING a pricing decision rather than enforcing one — the I1 share-surface argument.
    |
    | A WEB route, never /api/v1: `config/scramble.php` documents only the `api/v1` path, so `openapi.json`
    | stays byte-identical and the contract-tests job is untouched.
    */
    Route::get('/search', [SearchController::class, 'index'])->name('search.index');

    /*
    | The ⌘K palette's type-ahead (J1d). Same group, same absence of `can:`/`feature:` gates, same reasoning
    | as the page above — authorization is entirely per-arm, and this endpoint adds no surface the page does
    | not already expose.
    |
    | ⚠️ THROTTLED, AND THE PAGE IS NOT. This one fires on a debounce tick rather than on a navigation, so
    | it is the only search route where a stuck client can loop. 120/min leaves comfortable headroom over a
    | fast typist behind a 250 ms debounce (~4/s peak), while still bounding a runaway.
    */
    Route::get('/search/suggest', [SearchController::class, 'suggest'])
        ->middleware('throttle:120,1')->name('search.suggest');

    Route::get('/audit-log', [AuditLogController::class, 'index'])
        ->middleware('can:viewAny,'.Audit::class)->name('audit-log.index');
    Route::get('/audit-log/export', [AuditLogController::class, 'export'])
        ->middleware('can:viewAny,'.Audit::class)->name('audit-log.export');

    /*
    | End an impersonated session (I11b). Inside the authenticated group, and no `can:` gate — the caller
    | IS the impersonated member as far as authorization is concerned, and there is no permission that
    | means "may stop being impersonated". What actually gates it is the session marker: the controller
    | writes the closing ledger row only when one is present, so a member who POSTs here on an ordinary
    | session simply gets logged out, which is a thing they could already do.
    */
    Route::post('/impersonate/exit', [ImpersonationSessionController::class, 'destroy'])
        ->name('impersonate.exit');

    // Single-form OCR (M128, groundwork 1 — docs/ocr-pipeline-design.md): upload one scan, and read how reading
    // it went. The manual-encoding gate decides WHO, since OCR is a way of entering responses; then the module
    // toggle BEFORE the plan, so a workspace that switched scanning off is told so rather than told to upgrade.
    // The literal throttle bounds a runaway client — every page is a paid provider call, and metering is a row.
    Route::post('/forms/{form}/ocr/scans', [OcrScanController::class, 'store'])
        ->middleware(['can:create,'.Submission::class.',form', 'module:ocr_single', 'feature:ocr_single', 'throttle:20,1'])
        ->name('forms.ocr.scans.store');
    Route::get('/forms/{form}/ocr/scans/{scan}', [OcrScanController::class, 'show'])
        ->middleware(['can:create,'.Submission::class.',form', 'module:ocr_single', 'feature:ocr_single'])
        ->whereUuid('scan')
        ->name('forms.ocr.scans.show');
    // M129 (groundwork 2): the scans page, one scan's review, its page files, and saving it as a response. The
    // same gates as the two above. `{scan}` is a uuid by constraint, so a malformed id is a 404 rather than a
    // Postgres error, and `{page}` is the page's position on the scan, never an attachment id.
    Route::get('/forms/{form}/ocr/scans', [OcrScanController::class, 'index'])
        ->middleware(['can:create,'.Submission::class.',form', 'module:ocr_single', 'feature:ocr_single'])
        ->name('forms.ocr.scans.index');
    Route::get('/forms/{form}/ocr/scans/{scan}/review', [OcrScanController::class, 'review'])
        ->middleware(['can:create,'.Submission::class.',form', 'module:ocr_single', 'feature:ocr_single'])
        ->whereUuid('scan')
        ->name('forms.ocr.scans.review');
    Route::get('/forms/{form}/ocr/scans/{scan}/pages/{page}', [OcrScanController::class, 'page'])
        ->middleware(['can:create,'.Submission::class.',form', 'module:ocr_single', 'feature:ocr_single'])
        ->whereUuid('scan')
        ->whereNumber('page')
        ->name('forms.ocr.scans.page');
    Route::post('/forms/{form}/ocr/scans/{scan}/confirm', [OcrScanController::class, 'confirm'])
        ->middleware(['can:create,'.Submission::class.',form', 'module:ocr_single', 'feature:ocr_single'])
        ->whereUuid('scan')
        ->name('forms.ocr.scans.confirm');
    // M129: the form hub's Settings tab (`D63`'s hub half), gated like every settings section's own route; and
    // the Scanning section's write, the module toggle BEFORE the plan, as the scan routes order them. Both sit
    // on already-imported controllers, because a new `use` line here shifts every line a document cites.
    Route::get('/forms/{form}/settings', [FormHubController::class, 'settings'])
        ->middleware('can:update,form')
        ->name('forms.settings');
    Route::patch('/forms/{form}/ocr-scanning', [FormController::class, 'updateOcrScanning'])
        ->middleware(['can:update,form', 'module:ocr_single', 'feature:ocr_single'])
        ->name('forms.ocr-scanning');
    // M129, `R-f0c5b682`: an image for a note's content. Whoever may edit the form may illustrate it, and the
    // image belongs to the form (`D58` = B). Throttled like an upload, because each one is stored and scanned.
    Route::post('/forms/{form}/content-images', [AttachmentController::class, 'storeFormContentImage'])
        ->middleware(['can:update,form', 'throttle:30,1'])
        ->name('forms.content-images.store');
    // M132, `R-bf49e4c1`: the reference files a form shows its respondents, kept on the draft and frozen into each
    // published version (`D61` = B). Whoever may edit the form may attach to it; the upload is throttled like an
    // upload. A file is addressed by its attachment id, which a publish never changes.
    Route::get('/forms/{form}/reference-files', [AttachmentController::class, 'indexReferenceFiles'])
        ->middleware('can:update,form')
        ->name('forms.reference-files.index');
    Route::post('/forms/{form}/reference-files', [AttachmentController::class, 'storeReferenceFile'])
        ->middleware(['can:update,form', 'throttle:30,1'])
        ->name('forms.reference-files.store');
    Route::patch('/forms/{form}/reference-files/{file}', [AttachmentController::class, 'updateReferenceFile'])
        ->middleware('can:update,form')
        ->whereUuid('file')
        ->name('forms.reference-files.update');
    Route::delete('/forms/{form}/reference-files/{file}', [AttachmentController::class, 'destroyReferenceFile'])
        ->middleware('can:update,form')
        ->whereUuid('file')
        ->name('forms.reference-files.destroy');
    // M141, `R-f69aab42` (`D92` = A, `D95`): a form's choice lists, uploaded as CSV files in Kobo's format — one per
    // cascade level — kept on the draft and frozen into each published version. Uploading a list's file again
    // replaces it. A list is addressed by its name, the file's name without `.csv`.
    Route::get('/forms/{form}/choice-lists', [AttachmentController::class, 'indexChoiceLists'])
        ->middleware('can:update,form')
        ->name('forms.choice-lists.index');
    Route::post('/forms/{form}/choice-lists', [AttachmentController::class, 'storeChoiceList'])
        ->middleware(['can:update,form', 'throttle:30,1'])
        ->name('forms.choice-lists.store');
    Route::delete('/forms/{form}/choice-lists/{list}', [AttachmentController::class, 'destroyChoiceList'])
        ->middleware('can:update,form')
        ->where('list', '[a-z0-9_-]{1,64}')
        ->name('forms.choice-lists.destroy');
    // M184, `R-d8c2ce84`: the choices the builder's Preview shows — of the draft for whoever may edit the form, and of a
    // published version for whoever may view it (the version view's gate). Reads that write nothing.
    Route::get('/forms/{form}/choices', [AttachmentController::class, 'previewChoices'])
        ->middleware('can:update,form')
        ->name('forms.choices.preview');
    Route::get('/forms/{form}/versions/{version}/choices', [AttachmentController::class, 'previewVersionChoices'])
        ->scopeBindings()
        ->middleware('can:view,form')
        ->name('forms.versions.choices');
    // M186, `R-7a2f4a13`: a version's whole cascade lists for manual entry, fetched beside the page by whoever can open it
    // (`SubmissionPolicy::readEncodeLists`) — never in its props.
    Route::get('/forms/{form}/versions/{version}/choice-lists', [AttachmentController::class, 'encodeChoiceLists'])
        ->scopeBindings()
        ->middleware('can:readEncodeLists,'.Submission::class.',form')
        ->name('forms.versions.choice-lists');
    // M132, `R-b7bc5149`: a form's automations — "when a response is submitted, send an email or the answers to a web
    // address" (`D82`, `D83`), run on the queue only (`D62`). On the already-imported FormController, for the `use`-line
    // reason above. A change is `can:manage,automation` too: a web-address automation is `webhooks.manage`'s alone. The
    // test send is the webhooks plan feature's, and throttled because each one is a real outbound request.
    Route::post('/forms/{form}/automations', [FormController::class, 'storeAutomation'])
        ->middleware(['can:update,form', 'throttle:30,1'])
        ->name('forms.automations.store');
    Route::patch('/forms/{form}/automations/{automation}', [FormController::class, 'updateAutomation'])
        ->middleware(['can:update,form', 'can:manage,automation'])
        ->scopeBindings()
        ->name('forms.automations.update');
    Route::delete('/forms/{form}/automations/{automation}', [FormController::class, 'destroyAutomation'])
        ->middleware(['can:update,form', 'can:manage,automation'])
        ->scopeBindings()
        ->name('forms.automations.destroy');
    Route::post('/forms/{form}/automations/{automation}/test', [FormController::class, 'testAutomation'])
        ->middleware(['can:update,form', 'can:manage,automation', 'feature:webhooks', 'throttle:6,1'])
        ->scopeBindings()
        ->name('forms.automations.test');
    // M245, `R-d0bbb7bb`: a form's glossary — terms and their definitions on the draft, frozen into each published
    // version. On the already-imported FormController, for the `use`-line reason above. An entry is addressed by its id.
    Route::get('/forms/{form}/glossary', [FormController::class, 'indexGlossary'])
        ->middleware('can:update,form')
        ->name('forms.glossary.index');
    // Throttled at a whole glossary (`Glossary::MAX_ENTRIES`) a minute, under its OWN key: a bare `throttle:N,1` counts
    // every such route of the user together, so NHETE's 62 terms spent the picture upload's budget and it answered 429.
    Route::post('/forms/{form}/glossary', [FormController::class, 'storeGlossaryEntry'])
        ->middleware(['can:update,form', 'throttle:200,1,glossary'])
        ->name('forms.glossary.store');
    Route::patch('/forms/{form}/glossary/{entry}', [FormController::class, 'updateGlossaryEntry'])
        ->middleware('can:update,form')
        ->whereUuid('entry')
        ->name('forms.glossary.update');
    Route::delete('/forms/{form}/glossary/{entry}', [FormController::class, 'destroyGlossaryEntry'])
        ->middleware('can:update,form')
        ->whereUuid('entry')
        ->name('forms.glossary.destroy');
    // M133, `R-5da4a30f`: whether other forms may use this form's answers as their choices — Connect project's source
    // key. `D87`: whoever may edit the form AND read its responses, the hub responses route's own two gates, because
    // nobody shares what they cannot see. On the already-imported FormController, for the `use`-line reason above.
    Route::patch('/forms/{form}/data-sharing', [FormController::class, 'updateDataSharing'])
        ->middleware(['can:update,form', 'can:viewOverview,form', 'can:viewAny,'.Submission::class])
        ->name('forms.data-sharing');
});

/*
| The 2FA enrollment interstitial (Increment I8a, PRD Feature #14) — one route, and the ONLY reason it is
| a group of its own is that it must sit OUTSIDE EnforceTenantTwoFactor.
|
| ⚠️ A GATE THAT REDIRECTS EVERYWHERE REDIRECTS TO ITSELF. This is the same carve-out routes/admin.php has
| given `admin.mfa.setup` since B2c, drawn the same way — STRUCTURALLY, by living outside the guarded
| group, rather than as a path allow-list inside EnforceTenantTwoFactor. The difference matters: an
| allow-list would also have to name `/settings` (the personal 2FA panel lives there), and every future
| `/settings/*` route would then inherit an exemption nobody decided to grant. One route out, visible here.
|
| Everything else in the pipeline is identical to the authenticated group above — this page needs the same
| tenant context, the same session, and the same security headers. Only the enforcement gate is absent.
| Sign-out is reachable from it because POST /logout is a Fortify route in its own group; that is the
| second door "enroll or leave" requires, and it must not be tidied inside this gate.
*/
Route::middleware([
    'web',
    InitializeTenancyBySubdomain::class,
    PreventAccessFromCentralDomains::class,
    EstablishTenantDatabaseContext::class,
    'auth',
    AppSecurityHeaders::class,
])->group(function (): void {
    Route::get('/two-factor/required', TwoFactorRequiredController::class)->name('two-factor.required');

    // M277 (`R-57dc6d64`, `D242` A): the log-out page iConnect Analytics links to, since a POST from its own host
    // carries no Collection CSRF token. The GET only asks; its button sends Fortify's `POST /logout`. Here, not in
    // the main group, for the reason above: a member held at the email or two-factor gate must still be able to
    // leave. `SignOutPageTest` asserts both, by request and by the route table.
    Route::get('/logout', SignOutPageController::class)->name('logout.page');
});

/*
| Impersonation ARRIVAL (Increment I11b, RBAC §9 resolved decision 1) — the cross-host handoff the console
| minted. Its own group for the same structural reason the invitation group below has one: it runs the
| subdomain tenant-context pipeline WITHOUT `auth`.
|
| `SESSION_DOMAIN` is null, so the session cookie is HOST-ONLY — a super-admin authenticated on the central
| console has NO session here, and requiring one would be circular in exactly the way it is for an invitee
| who is not a member yet. Tenant context IS established, which is what makes the strict-RLS token row
| visible and what scopes the lookup: a token minted for another workspace does not resolve on this host.
|
| ⚠️ THE 2FA EXEMPTION IS NOT DRAWN HERE, and that is the one carve-out in this file that is deliberately
| NOT structural. `EnforceTenantTwoFactor` is absent from this group because the group has no `auth` — but
| the operator's NEXT request lands on /dashboard inside the authenticated group above, where the gate does
| apply. It has to recognise an impersonated session from the SESSION, not from a path, so the exemption
| lives in that middleware. See its docblock for why bouncing an operator to a member's enrollment page is
| worse than letting them through.
|
| No `throttle` beyond the global web limiter: the token is single-use, 60-second, 256 bits of CSPRNG
| output looked up by sha256 digest. There is nothing here to guess at a rate that matters, and a limiter
| keyed on IP would be a denial-of-service surface against the operator rather than a defence.
*/
Route::middleware([
    'web',
    InitializeTenancyBySubdomain::class,
    PreventAccessFromCentralDomains::class,
    EstablishTenantDatabaseContext::class,
    // AppSecurityHeaders (I1): frame-ancestors 'none' on the request that mints an authenticated session
    // for platform staff — precisely the shape of act that must not happen inside somebody's iframe.
    AppSecurityHeaders::class,
])->group(function (): void {
    Route::get('/impersonate/{token}', [ImpersonationSessionController::class, 'show'])
        ->name('impersonate.consume');
});

/*
| Invitation accept/decline — the invitee side (B2b). Same subdomain tenant-context pipeline as above
| but WITHOUT `auth`: the invitee is not a member yet, so requiring auth would be circular. Tenant
| context is still established, which is exactly what makes the strict-RLS invite row visible (only
| within its own tenant) and lets accept materialize the reserved role. Styled pages land in Increment C.
|
| H23a4 adds the brand logo to this group for the same structural reason and a different audience: the
| caller is an EMAIL CLIENT, which carries no session and often fetches through a proxy days after the
| message was sent. It stays on the APP host (this group identifies by subdomain) because ADR-0009 §D2 and
| ADR-0012 scope a custom domain to the guest runtime only — so the logo URL in every branded email is
| composed by TenantUrl's app arm, and this is the group that serves it. Deliberately NOT signed: an
| expiry on an image inside an inbox is a broken image on a timer. See BrandingLogoController.
*/
Route::middleware([
    'web',
    InitializeTenancyBySubdomain::class,
    PreventAccessFromCentralDomains::class,
    EstablishTenantDatabaseContext::class,
    // AppSecurityHeaders (I1): the invitation pages accept a role-granting POST from a link in an email —
    // exactly the shape of act that must not be framed. The branding logo shares this group and is served to
    // email clients, which the header does not affect (frame-ancestors governs framing, not <img> fetching).
    AppSecurityHeaders::class,
])->group(function (): void {
    Route::get('/invitations/{token}', [InvitationController::class, 'show'])->name('invitations.show');
    Route::post('/invitations/{token}', [InvitationController::class, 'accept'])->name('invitations.accept');
    Route::delete('/invitations/{token}', [InvitationController::class, 'decline'])->name('invitations.decline');

    // No `feature:branding` middleware: the gate is inside the controller, via
    // TenantBrandingService::isActive(), because an unentitled tenant must answer 404 (an image that is
    // not there) and not the middleware's 403 (an image that exists and is being withheld).
    Route::get('/branding/logo', BrandingLogoController::class)->name('branding.logo');
});

/*
| SAML 2.0 Service Provider — the PROTOCOL surface (Phase 4, P1a, ADR-0016). Same subdomain pipeline as the
| invitation group and WITHOUT `auth`, for the same structural reason one step further out: the caller is an
| identity provider, or a browser being bounced through one, and on the login path there is by definition no
| session yet — requiring auth would be circular. Tenant context is still established BEFORE any query, which
| is what makes the strict-RLS `sso_connections` row visible and confines it to its own tenant.
|
| ⚠️ THE TENANT COMES FROM THE HOST, NEVER FROM THE REQUEST BODY. An attacker choosing which tenant to
| address chooses only which public subdomain to visit; the assertion's audience is then checked against THAT
| tenant's SP entity id, so a response minted for another tenant dies on the audience check.
|
| ⚠️ NOT `feature:sso_saml` — the gate is inside the controller, via SsoGate. RequireFeature answers a web
| request with back() plus a toast, which is meaningless for a cross-origin POST from an IdP, and any answer
| other than 404 discloses another organisation's plan to an unauthenticated caller. Unentitled, unconfigured,
| draft and disabled must all be indistinguishable — the BrandingLogoController posture above, on a surface
| where the disclosure matters more.
|
| AppSecurityHeaders is mandatory here rather than incidental: `frame-ancestors 'none'` on a request that
| mints a session is what stops the whole flow being driven inside an attacker's iframe.
*/
Route::middleware([
    'web',
    InitializeTenancyBySubdomain::class,
    PreventAccessFromCentralDomains::class,
    EstablishTenantDatabaseContext::class,
    AppSecurityHeaders::class,
])->group(function (): void {
    // ⚠️ THIS ENDPOINT CARRIED NO LIMITER UNTIL P1d, WHILE THE COMMENT BELOW JUSTIFIED ONE FOR "BOTH
    // HALVES" OF THE ROUND TRIP AND NEVER MENTIONED IT — an asymmetry that reads as an oversight rather
    // than a decision. It is unauthenticated, reachable by anyone holding a hostname, and composes a DOM
    // document per request. Same ceiling as its siblings on purpose: an identity provider legitimately
    // re-fetches SP metadata on a schedule.
    Route::get('/sso/saml/metadata', SsoMetadataController::class)
        ->middleware('throttle:saml-metadata')->name('sso.metadata');

    // P1b — the login round trip. Both halves are unauthenticated and both carry their own per-IP limiter:
    // the login path mints a database row on every hit, and the ACS runs XML signature validation over an
    // attacker-supplied document, so each is work an anonymous caller can ask for repeatedly. Ceilings are
    // generous against a human clicking "sign in" twice and tight against a script.
    Route::get('/sso/saml/login', SsoLoginController::class)
        ->middleware('throttle:saml-login')->name('sso.login');

    // P1e — the same-site hop that finishes a sign-in. It belongs in THIS group rather than the authenticated
    // one for the reason the whole group exists: it is how a person becomes authenticated, so `auth` here
    // would be circular. It needs `web` (unlike the ACS beside it) because reading the browser's session is
    // its entire job, and it needs `AppSecurityHeaders` most of all — `frame-ancestors 'none'` on the request
    // that mints a session is what stops the flow being driven inside an attacker's iframe.
    //
    // ⚠️ THE SEGMENT IS PINNED AT THE ROUTER AND THROTTLED, the posture P1d gave the step-up hop and J3c2 gave
    // the Google handoff. A value that cannot be one `SsoAuthRequest::mintRequestId()` produced 404s before
    // `redeem()` performs a lookup at all. Neither the pattern nor the limiter is the security boundary — the
    // session must still be one that minted the row — what they remove is a free, unbounded guessing surface
    // on an unauthenticated route.
    Route::get('/sso/saml/login/complete/{requestId}', SsoLoginCompletionController::class)
        ->where('requestId', '_[0-9a-f]{32}')
        ->middleware('throttle:saml-login-complete')
        ->name('sso.login.complete');
});

/*
| The Assertion Consumer Service — the SAME pipeline as the group above, MINUS `web` (Phase 4, P1e).
|
| ⚠️ THIS SPLIT IS A BUG FIX, NOT A TIDY-UP, AND THE BUG WAS MEASURED RATHER THAN REASONED. Inside `web`,
| `StartSession` runs on this request. The request carries no session cookie — `SameSite=Lax` withholds it
| from a cross-site POST, which is the premise the whole SSO seam is built on — so `Store::setId(null)`
| generates a FRESH id, and `StartSession::addCookieToResponse()` emits it UNCONDITIONALLY (its only guard
| is `! is_null(session.driver)`). Measured against a running stack: `POST /sso/saml/acs` with no cookie
| answers with `Set-Cookie: <app>-session=<a new, empty session>; path=/` and a regenerated `XSRF-TOKEN`.
|
| Host-only, same name, same path as the member's real cookie — so a browser REPLACES it. The identity
| provider's POST is a top-level navigation, so the response is first-party to us and the cookie is stored.
| The browser then follows our 302 to the completion hop carrying the ACS's empty session instead of the one
| that started the flow.
|
| ⚠️ THAT MEANS P1c's STEP-UP HOP HAS NEVER WORKED IN A REAL BROWSER: the member arrives with no session,
| `auth` bounces them to the sign-in page, their original session is gone, and the regenerated `XSRF-TOKEN`
| would 419 their next write. And it would have made P1e's login hop 404 for everybody — an outage wearing
| the exact same 404 that the security refusal wears, which is why no acceptance test could have told them
| apart. No test in this repository can see it at all: the Pest client never feeds `Set-Cookie` into the
| next request, and `Store::loadSession()` merges onto a memoised store, so attributes survive an id change
| in-process. The harness models the session as a process global; a browser models it as a cookie.
|
| The fix is to stop starting a session here, which is what this endpoint's docblock has claimed since P1b:
| "there is no session to require". Removing `web` also drops `VerifyCsrfToken` — so the exemption in
| `bootstrap/app.php` is now belt AND braces rather than the only thing standing between this route and a
| 419, and it stays exactly where it is for the day somebody moves this route back.
|
| ⚠️ WHAT IT COSTS, STATED RATHER THAN DISCOVERED: nothing in this pipeline may touch `$request->session()`
| — and "this pipeline" includes the EXCEPTION RENDERERS, which is the half a middleware list does not
| show you. An exception escaping this controller is rendered by the global handler, and the one that can
| (`MembershipException`, from a connection naming a role absent from the catalog) renders as
| `back()->withErrors()` — a flash into a store nothing saves, and a 302 to the identity provider's own
| Referer instead of the uniform 404 §D4 promises. Pre-existing, recorded as §9 item 27's neighbour.
| `EstablishTenantDatabaseContext` reads `$request->user()`, which resolves through the container's session
| store rather than the request's and answers null here exactly as it did before. If a future ACS arm needs
| the session, it needs the completion hop instead — that is the whole shape of P1c and P1e.
*/
Route::middleware([
    InitializeTenancyBySubdomain::class,
    PreventAccessFromCentralDomains::class,
    EstablishTenantDatabaseContext::class,
    AppSecurityHeaders::class,
])->group(function (): void {
    // ⚠️ CSRF-EXEMPT by exact path in bootstrap/app.php, and now also CSRF-UNREACHABLE: a cross-origin form
    // POST from an identity provider carries no token, and with SameSite=Lax no session cookie arrives
    // either. That is not a gap — what replaces the token is the `InResponseTo` binding to a row this SP
    // minted, plus the assertion's signature. Since P1e it creates no session either: it marks the row and
    // hands the browser back to a same-site hop on this workspace's own host.
    Route::post('/sso/saml/acs', SsoAcsController::class)
        ->middleware('throttle:saml-acs')->name('sso.acs');
});

/*
| Google sign-in — the completion hop (Increment J3c2 — ADR-0019 §D7). The same unauthenticated
| tenant-context pipeline as the SAML protocol group above, and for the same reason: this request CREATES a
| session rather than acting on one, so `auth` here would be circular.
|
| ⚠️ ONLY THE COMPLETION HOP LIVES HERE. The mint and the callback are in `routes/google-auth.php`, because
| both must also serve the CENTRAL host and this file declares no `->domain()` — a central-host request
| would match a route registered here and then die in `InitializeTenancyBySubdomain`. This one is
| tenant-only by construction: it exists precisely because the session cookie is host-only and the browser
| has to come back to the workspace's own host to be given one.
|
| ⚠️ THE `{handoff}` PATTERN IS PART OF THE CONTROL, NOT A TIDY-UP. Constraining it to 64 hex characters
| means a malformed token 404s at the router, before it reaches a `hash('sha256', …)` lookup — the
| `SsoAuthRequest::isMintedShape()` discipline, which exists because unvalidated text on its way to a
| fixed-width column is how an endpoint gets a suppression primitive.
|
| Its own limiter, never shared with the mint route: a completed sign-in costs exactly one hit of each, so
| a shared bucket would halve whichever ceiling an operator thought they were setting.
|
| AppSecurityHeaders is mandatory rather than incidental here: `frame-ancestors 'none'` on a request that
| mints a session is what stops the whole flow being driven inside an attacker's iframe.
*/
Route::middleware([
    'web',
    InitializeTenancyBySubdomain::class,
    PreventAccessFromCentralDomains::class,
    EstablishTenantDatabaseContext::class,
    AppSecurityHeaders::class,
])->group(function (): void {
    Route::get('/auth/google/complete/{handoff}', GoogleCompleteController::class)
        ->where('handoff', '[0-9a-f]{64}')
        ->middleware('throttle:google-auth-complete')
        ->name('auth.google.complete');
});

/*
| Guest form runtime — mint (Increment F5). The public share-link entry: resolve the form by its per-tenant
| public_slug (RLS-scoped to the subdomain tenant), gate on guest access + a live published version, and mint
| a stateless HMAC-signed share token. Same subdomain tenant-context pipeline as the invitation group, WITHOUT
| `auth`: guests are not members. Tenant context is resolved from the SUBDOMAIN here (not the token) because
| public_slug is unique only per tenant; the minted token then carries the tenant to the subdomain-less
| /api/v1/public schema + submit endpoints (routes/api.php). Serving the guest SPA shell at this URL is
| Increment F6 — F5 returns the token as JSON.
*/
// Increment G8a — re-serve the Vite-built guest PWA service worker from the root so its scope can cover
// /f/ (a /build/ static can't carry Service-Worker-Allowed under artisan serve). Deliberately outside the
// tenancy group: it streams a tenant-agnostic build artifact and needs no tenant/session context.
Route::get('/sw.js', ServiceWorkerController::class)->name('pwa.sw');

// H22a — THE ONLY GROUP A TENANT'S OWN CUSTOM DOMAIN MAY SERVE. ADR-0009 §D2 already fixed the scope:
// "Business-tier `custom_domain` covers public forms, not the admin app", with moving the app itself onto
// custom domains recorded there as a future revisit trigger. So identification here is
// InitializeTenancyByPublicHost (subdomain arm for platform hosts, full-host lookup for a verified custom
// domain) while every other group below and in routes/api.php keeps InitializeTenancyBySubdomain — a custom
// host on those throws NotASubdomainException, which bootstrap/app.php renders as a redirect to the central
// app. That is what keeps the authenticated app a single origin, and it is why this increment has no
// cross-host session, CSRF, OAuth-return or bearer-token surface to defend.
//
// A custom domain reaches this group only once it is `live` (verified by DNS TXT *and* activated by an
// operator after a certificate was installed by hand) — enforced by the ResolvableDomainScope on
// App\Models\Domain, so stancl's own resolver query cannot see any other row.
Route::middleware([
    'web',
    InitializeTenancyByPublicHost::class,
    PreventAccessFromCentralDomains::class,
    EstablishTenantDatabaseContext::class,
    // The guest SPA shell hosts the G5b2 geo control's Leaflet map → allow the OSM tile origin (ADR-0006 D3).
    PublicRuntimeSecurityHeaders::class,
    // Tenant maintenance mode (I5 / PRD Feature #10). LISTED AFTER the identification middleware above, and
    // that position is load-bearing: it reads the flag off the tenant they have already resolved and bound,
    // which is the whole reason `maintenance_mode` is a `tenants` column and not a `settings` row. Sorted
    // ahead of them it would find no tenant, pass everything through, and leave the feature dead with a
    // green build — TenancyMiddlewarePriorityTest asserts the resolved order.
    EnforceTenantMaintenance::class,
])->group(function (): void {
    Route::get('/f/{slug}', [GuestFormController::class, 'mint'])
        ->middleware('throttle:guest-mint')->name('guest.form.mint');

    // Increment H9b — the save-and-resume entry. Opens the guest SPA shell from an emailed resume link
    // (a static "resume" segment, so it never collides with a `public_slug` at `/f/{slug}`). The token is
    // verified in the controller (404 on bad/expired); the SPA then restores the draft (restore itself is H10).
    Route::get('/f/resume/{resumeToken}', [GuestFormController::class, 'resume'])
        ->middleware('throttle:guest-mint')->name('guest.form.resume');

    // M248 (`D232`) — "Change my answers": the page a respondent's amend link opens. A static "amend" segment, reserved in
    // FormSlug like "resume", and the token pattern (`v1.<payload>.<signature>`) keeps `/f/amend/manifest.webmanifest`
    // — the manifest of any form named "amend" before the reservation — on the manifest route below.
    Route::get('/f/amend/{amendToken}', [GuestFormController::class, 'amend'])
        ->where('amendToken', 'v1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+')
        ->middleware('throttle:guest-mint')->name('guest.form.amend');

    // Increment G8a — per-form web manifest linked from the guest shell (installability). Same slug
    // resolution + 404 gates as the mint route; no share token needed.
    Route::get('/f/{slug}/manifest.webmanifest', PwaManifestController::class)->name('guest.form.manifest');
});
