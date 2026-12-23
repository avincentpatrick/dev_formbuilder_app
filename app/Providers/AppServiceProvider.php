<?php

namespace App\Providers;

use App\Enums\ResourceScopeable;
use App\Models\Attachment;
use App\Models\Audit;
use App\Models\Connection;
use App\Models\ConnectionSubscription;
use App\Models\ExplorerChart;
use App\Models\FeedbackReport;
use App\Models\Form;
use App\Models\FormField;
use App\Models\FormFolder;
use App\Models\Notification;
use App\Models\PersonalAccessToken;
use App\Models\PointAward;
use App\Models\ResourceGrant;
use App\Models\SavedReportView;
use App\Models\ScopeNode;
use App\Models\Submission;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Policies\AttachmentPolicy;
use App\Policies\AuditPolicy;
use App\Policies\ConnectionPolicy;
use App\Policies\ConnectionSubscriptionPolicy;
use App\Policies\ExplorerChartPolicy;
use App\Policies\FeedbackReportPolicy;
use App\Policies\FormFolderPolicy;
use App\Policies\FormPolicy;
use App\Policies\NotificationPolicy;
use App\Policies\PointAwardPolicy;
use App\Policies\ResourceGrantPolicy;
use App\Policies\SavedReportViewPolicy;
use App\Policies\ScopeNodePolicy;
use App\Policies\SubmissionPolicy;
use App\Policies\WebhookEndpointPolicy;
use App\Services\Analytics\AnalyticsFormSet;
use App\Services\Analytics\AnalyticsMetricsService;
use App\Services\Authorization\ResourceGrantResolver;
use App\Services\Dashboard\DashboardMetricsService;
use App\Services\Entitlements\EntitlementService;
use App\Services\Entitlements\QuotaGuard;
use App\Services\Search\Arms\DestinationSearchArm;
use App\Services\Search\Arms\FormSearchArm;
use App\Services\Search\Arms\MemberSearchArm;
use App\Services\Search\Arms\SubmissionSearchArm;
use App\Services\Search\SearchPresenter;
use App\Services\Search\SearchService;
use App\Services\Settings\PlatformSettings;
use App\Services\Settings\TenantSettingRegistry;
use App\Support\Auth\GoogleAuthStateService;
use App\Support\Auth\GoogleIdentityProvider;
use App\Support\Auth\SocialiteGoogleIdentityProvider;
use App\Support\Connectors\ConnectorOAuthStateService;
use App\Support\Guest\GuestChallengeService;
use App\Support\Guest\GuestShareTokenService;
use App\Support\OpenApi\ApiAuthenticationErrorResponse;
use App\Support\OpenApi\ApiAuthorizationErrorResponse;
use App\Support\OpenApi\ApiHttpErrorResponse;
use App\Support\OpenApi\ApiNotFoundErrorResponse;
use App\Support\OpenApi\ApiValidationErrorResponse;
use App\Support\OpenApi\ModuleDisabledResponseExtension;
use App\Support\OpenApi\SubmissionRefusalResponseExtension;
use App\Support\Submissions\RandomSubmissionReferenceIssuer;
use App\Support\Submissions\SubmissionReferenceIssuer;
use App\Support\Tenancy\DnsTxtResolver;
use App\Support\Tenancy\SystemDnsTxtResolver;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Path;
use Dedoc\Scramble\Support\Generator\Response as OpenApiResponse;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\Generator\Server;
use Dedoc\Scramble\Support\Generator\ServerVariable;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The stateless guest share-token signer (Increment F5). Singleton so the derived key + configured TTL
        // are resolved once. The signing key is derived from APP_KEY with domain separation unless an explicit
        // GUEST_SHARE_TOKEN_KEY is set (for independent rotation); either way it is never a persisted secret.
        $this->app->singleton(GuestShareTokenService::class, function (): GuestShareTokenService {
            $configuredKey = config('guest.share_token.key');
            $key = is_string($configuredKey) && $configuredKey !== ''
                ? $configuredKey
                : hash_hmac('sha256', 'guest-share-token.v1', (string) config('app.key'));

            // The resume token (H9b) is signed with an independently domain-separated key so a share token
            // and a resume token can never validate as each other, even before the claim-layer typ/sid checks.
            $configuredResumeKey = config('guest.resume_token.key');
            $resumeKey = is_string($configuredResumeKey) && $configuredResumeKey !== ''
                ? $configuredResumeKey
                : hash_hmac('sha256', 'guest-resume-token.v1', (string) config('app.key'));

            return new GuestShareTokenService(
                $key,
                (int) config('guest.share_token.ttl'),
                $resumeKey,
                (int) config('guest.resume_token.ttl'),
            );
        });

        // The guest proof-of-work challenge signer (I8b) — the FOURTH member of this key family, minted
        // here beside the other three and domain-separated the same way, so a share, resume, state or
        // challenge value can never validate as another. Set GUEST_CHALLENGE_KEY to rotate it independently.
        $this->app->singleton(GuestChallengeService::class, function (): GuestChallengeService {
            $configuredKey = config('guest.challenge.key');
            $key = is_string($configuredKey) && $configuredKey !== ''
                ? $configuredKey
                : hash_hmac('sha256', 'guest-challenge.v1', (string) config('app.key'));

            return new GuestChallengeService(
                $this->app->make(CacheRepository::class),
                $key,
                (int) config('guest.challenge.ttl'),
                (int) config('guest.challenge.max_number'),
            );
        });

        // The native-connector OAuth `state` signer (H15a / ADR-0009 §D3) — the third token family, and the
        // only carrier of tenant + user identity across the host boundary to the central-domain callback
        // (the session cookie is host-only, so a tenant session is unreadable there). Singleton so the
        // derived key + TTL resolve once. The key is domain-separated from the two guest keys above, so a
        // share, resume or state token can never validate as another; set CONNECTOR_STATE_KEY to rotate it
        // independently of APP_KEY.
        $this->app->singleton(ConnectorOAuthStateService::class, function (): ConnectorOAuthStateService {
            $configuredKey = config('connectors.state.key');
            $key = is_string($configuredKey) && $configuredKey !== ''
                ? $configuredKey
                : hash_hmac('sha256', 'connector-oauth-state.v1', (string) config('app.key'));

            return new ConnectorOAuthStateService($key, (int) config('connectors.state.ttl', 600));
        });

        // The Google sign-in `state` signer (J3c2 / ADR-0019 §D6) — the FOURTH token family. Same wire
        // format and the same reason as the connector state above: the session cookie is host-only, so a
        // tenant session is unreadable at the central callback.
        //
        // ⚠️ THE DOMAIN SEPARATOR IS WHAT KEEPS THE TWO FAMILIES APART, AND IT REPLACES A CLAIM. The
        // connector state carries a `prov` claim so a token minted for one provider cannot be replayed at
        // another's callback; this one has a single provider, and a connector token presented here simply
        // fails the MAC check because the key differs. That is a stronger guarantee than a comparison and
        // needs no code to enforce — but it means changing this separator invalidates every in-flight
        // consent, exactly as it would for the three above.
        $this->app->singleton(GoogleAuthStateService::class, function (): GoogleAuthStateService {
            $configuredKey = config('google-auth.state.key');
            $key = is_string($configuredKey) && $configuredKey !== ''
                ? $configuredKey
                : hash_hmac('sha256', 'google-signin-state.v1', (string) config('app.key'));

            return new GoogleAuthStateService($key, (int) config('google-auth.state.ttl_seconds', 600));
        });

        // The per-instance authorization resolver (Increment G10a). `scoped`, NOT `singleton`: it memoizes
        // a user's grants per (user, tenant) for the life of one request, and under Octane a singleton
        // would carry that memo — an authorization cache — across requests.
        $this->app->scoped(ResourceGrantResolver::class);

        // The single entitlement resolver (H5a / ADR-0008). Same reasoning as above: it memoizes the
        // current tenant's plan + usage per request, so `scoped` (reset per request under Octane), never
        // `singleton` (which would leak one tenant's plan into another's request).
        $this->app->scoped(EntitlementService::class);

        // The two halves of the `settings` store (I5 / PRD Feature #10). `scoped` for the same reason as
        // everything above AND for one more that is specific to settings: a `singleton` memo would mean an
        // operator switching platform maintenance ON does not take effect on a long-lived worker until it
        // restarts — a toggle that appears to do nothing. EntitlementService takes the tenant registry as a
        // constructor dependency, so scoping both is what keeps them the SAME instance (and therefore one
        // query) within a request.
        $this->app->scoped(TenantSettingRegistry::class);
        $this->app->scoped(PlatformSettings::class);

        // The hard-block quota guard (H5b). `scoped` so it shares the request's one EntitlementService
        // instance (its live-gauge memo), the same reason the resolvers above are scoped.
        $this->app->scoped(QuotaGuard::class);

        // The dashboard KPI aggregator (H11). `scoped` so it shares the request's one ResourceGrantResolver
        // (its per-user grant memo, used to scope a Form Editor/Reviewer's counts), the same reason the
        // resolvers above are scoped — never `singleton`, which would leak that memo across requests.
        $this->app->scoped(DashboardMetricsService::class);

        // The cross-form analytics aggregators (H24a, ADR-0011). Scoped for exactly the reason above —
        // AnalyticsFormSet resolves every query through the request's one ResourceGrantResolver memo, so a
        // singleton would leak one user's grant set into the next request.
        $this->app->scoped(AnalyticsFormSet::class);
        $this->app->scoped(AnalyticsMetricsService::class);

        // Global search (J1b + J1c, PRD §3.7). The arm LIST is the display order, and it is assembled here
        // rather than discovered so that adding an arm is a deliberate edit in one reviewable place.
        //
        // The order is PRD §3.7's own — "forms, submissions, members, and settings" — which is also the
        // useful order: the two content arms a user searches all day come first, and the navigation arm
        // last, where it acts as the fallback when nothing matched by content.
        //
        // `scoped` for the same reason as everything above it: each arm resolves visibility through the
        // request's one ResourceGrantResolver memo, so a singleton would leak one user's grant set into the
        // next request.
        $this->app->scoped(SearchService::class, fn ($app): SearchService => new SearchService([
            $app->make(FormSearchArm::class),
            $app->make(SubmissionSearchArm::class),
            $app->make(MemberSearchArm::class),
            $app->make(DestinationSearchArm::class),
        ]));
        $this->app->scoped(SearchPresenter::class);

        // Custom-domain TXT lookup (H22a / ADR-0012). `singleton`, NOT `scoped`, and the difference is
        // deliberate rather than incidental: every `scoped` binding above is scoped BECAUSE it memoizes
        // per-request state (a user's grants, a tenant's plan) that must not leak across requests under
        // Octane. This one is stateless — it holds no tenant, no user and no cache — so a singleton is
        // correct and cheaper.
        //
        // An interface at all because DNS is not HTTP: Http::fake() cannot reach dns_get_record(), so
        // this seam is the only way the verification sweep is testable. It is also the swap point if the
        // Windows host's DNS_TXT support proves inadequate — see SystemDnsTxtResolver.
        $this->app->singleton(DnsTxtResolver::class, SystemDnsTxtResolver::class);

        // The submission reference generator (J2e). `singleton` for the same reason as the resolver above:
        // it is stateless, holding no tenant and no counter, so there is nothing to leak across requests.
        //
        // An interface at all because a COLLISION IS OTHERWISE UNTESTABLE: at 32^8 codes no test can make two
        // draws agree by chance, so the transaction-retry path that recovers from one would ship unexercised.
        // Binding a scripted issuer is what makes it deterministic — see SubmissionReferenceIssuer.
        $this->app->singleton(SubmissionReferenceIssuer::class, RandomSubmissionReferenceIssuer::class);

        // Google sign-in's one piece of third-party I/O (J3c2, ADR-0019 §D10). `singleton` for the same
        // reason as the two above: it holds no tenant, no user and no token, so there is nothing to leak
        // across requests — the identity it returns is handed straight to the caller.
        //
        // An interface at all because live Google credentials are an input only the product owner can
        // supply, and the build was not allowed to wait on them. Everything downstream — provisioning,
        // membership, the two-factor fork, the handoff — is exercised against
        // Tests\Support\Auth\FakeGoogleIdentityProvider via the `fakeGoogle()` helper.
        //
        // ⚠️ ADR-0009 rejects Socialite BY NAME for the connector lane, and this binding stands on an
        // explicit carve-out written into that ADR rather than in spite of it. ConnectorProvider does not
        // adopt Socialite and must not.
        $this->app->singleton(GoogleIdentityProvider::class, SocialiteGoogleIdentityProvider::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // ── Markdown-mail output encoding (H23a4) — closes a LIVE defect, not a hardening nicety ───────
        // security-threat-model.md §5 carried this as "Open — a live defect, assigned" to H3/H23: Laravel's
        // markdown mailer runs `{{ }}` values through htmlspecialchars before CommonMark sees them, so
        // SCRIPT is already blocked — but `[` is not, which makes markdown LINK and IMAGE syntax live in
        // every interpolated tenant name, form name and webhook label. A tenant named
        // `[Reset your password](https://evil.example)` would have rendered a working phishing link inside
        // a platform-branded email, and `![x](https://evil.example/px.gif)` a remote tracking pixel.
        //
        // H23a4 is the increment that owns this surface (it builds the mail template layer the row was
        // waiting on), so it closes it here rather than inheriting it. Enabling secured encoding escapes
        // `[`, `<` and `>` in every markdown-mail interpolation.
        //
        // RESIDUAL, stated rather than implied: `*`, `_` and backticks stay live, so an adversarial name
        // can still render italic or as a code span. That is typography, not a security control — both
        // vectors the threat model names need `[`, and both are closed.
        //
        // ⛔ THE RESIDUAL THAT MATTERED WAS NOT LISTED HERE, AND IT COST M57 A DEFECT. This call does not
        // ADD escaping — it REPLACES it. `Markdown::render()` swaps `EncodedHtmlString`'s encoder for the
        // whole render with the three-character map above, so for the duration of a markdown-mail render
        // `{{ }}` no longer escapes `"`, `'` or `&`, and `{{ }}` and `{!! !!}` become identical. In TEXT
        // context that is the intended, safe trade. In an HTML ATTRIBUTE it is a break-out: the published
        // mail header interpolated a tenant name into an `alt` and a name carrying a quote appended a live
        // event handler to the <img>, surviving the CssToInlineStyles DOM round-trip because the break-out
        // happens before any parser sees the markup.
        //
        // So: any Blade echo inside a quoted attribute in a mail view must go through
        // `App\Support\Mail\MailAttribute::escape()`, which is this map's missing half.
        // `scripts/mail-attribute-lint.php` enforces it as a merge-blocking CI step; Doc #26 §5.2 carries
        // the reasoning. ⚠️ Nothing outside the markdown-mail render is affected — every other Blade view
        // still gets the framework default, and using that escaper there would be a second escape.
        Markdown::withSecuredEncoding();

        // Per-form `.any`/`.own` authorization (Increment D2). Registered explicitly rather than relying
        // on auto-discovery so the mapping is greppable alongside the other RBAC wiring.
        Gate::policy(Form::class, FormPolicy::class);

        // Forms-list folders (M131, `D79`): create on `forms.create`, rename and delete on `forms.edit.any`.
        Gate::policy(FormFolder::class, FormFolderPolicy::class);

        // Manual-encoding authorization (Increment F4b): `create` is gated per-form (permission + collaborator
        // scope + published) — the `can:create,<Submission>,form` route middleware resolves this policy from
        // the Submission class-string and passes the bound Form as the extra argument.
        Gate::policy(Submission::class, SubmissionPolicy::class);

        // Attachment read authorization (Increment G6): `view` gates the tenant-side signed serving of a
        // stored file behind the same per-form visibility the inbox uses. RLS already scopes to the tenant.
        Gate::policy(Attachment::class, AttachmentPolicy::class);

        // Who may take part in a feedback report's thread (M179, `D151`): the reporter, any member on a relayed
        // report, Owner/Admin. The routes add `feedback.submit`; the binding adds the workspace.
        Gate::policy(FeedbackReport::class, FeedbackReportPolicy::class);

        // The tenant's scoping hierarchy (Increment G10a). Authoring a node IS authoring authorization
        // structure — a grant can be made against one — so it is Owner/Admin only, via `scopes.manage`.
        Gate::policy(ScopeNode::class, ScopeNodePolicy::class);

        // Granting access (Increment G10b) — the escalation surface itself, gated on
        // `forms.collaborators.manage` plus the no-self-grant and anti-amplification rules. Registration
        // is not optional decoration here: an unmapped model class falls through to Gate closures and
        // `before`, i.e. it fails OPEN rather than closed.
        Gate::policy(ResourceGrant::class, ResourceGrantPolicy::class);

        // Read-only access to the audit log (H4). Owner/Admin only, via `audit_log.view`. Registered
        // explicitly for the same fail-OPEN reason as the policies above.
        Gate::policy(Audit::class, AuditPolicy::class);

        // Webhook endpoints (H13a). Owner/Admin only, via `webhooks.manage`. Registered explicitly for the
        // same fail-OPEN reason as the policies above.
        Gate::policy(WebhookEndpoint::class, WebhookEndpointPolicy::class);

        // Saved analytics reports (H24a, ADR-0011 §D8/§D9). Registered explicitly for the same fail-OPEN
        // reason. This policy does double duty: its `viewAny` is also the `can:` gate on the analytics report
        // and question routes, which have no model of their own — see SavedReportViewPolicy's docblock for
        // why `can:viewAny,Submission::class` was rejected there.
        Gate::policy(SavedReportView::class, SavedReportViewPolicy::class);

        // Saved explorer charts (M236, ADR-0025 §D8). Registered explicitly for the same fail-OPEN reason,
        // and it does the same double duty: `viewAny` is the `can:` gate on the explorer's query routes.
        Gate::policy(ExplorerChart::class, ExplorerChartPolicy::class);

        // Native-connector OAuth grants (H15a). Owner/Admin only, via the new `integrations.manage`
        // permission. Registered explicitly for the same fail-OPEN reason as the policies above. The /api/v1
        // subscription routes are all nested under a bound Connection, so authorization there is decided on
        // the grant that owns the rule.
        Gate::policy(Connection::class, ConnectionPolicy::class);

        // Delivery rules on a connection (H15b). The SAME `integrations.manage` check, split out because the
        // Integrations UI gives a rule its own page and therefore flat routes with no {connection} binding to
        // gate on — and a nested one would 404 after a disconnect, which soft-deletes the grant but keeps its
        // rules. See ConnectionSubscriptionPolicy's docblock.
        Gate::policy(ConnectionSubscription::class, ConnectionSubscriptionPolicy::class);

        // In-app notifications (I4). No permission is consulted — the single `markRead` ability is an
        // OWNERSHIP check, because `notifications` is strict-RLS and therefore tenant-scoped rather than
        // user-scoped, exactly as SavedReportView is. Registered explicitly for the same fail-OPEN reason as
        // the policies above; without the mapping `can:markRead,notification` would fall through to Gate
        // closures and allow a co-tenant to mark a colleague's notification read.
        Gate::policy(Notification::class, NotificationPolicy::class);

        // The gamification ladder (K1d, ADR-0020 §D7). `viewAny` gates ONLY the NAMED list — a member's own
        // standing needs no permission and its route carries no `can:` gate at all, which is where §D7's
        // org/own split actually lives. No thirtieth permission key is minted; this reuses
        // `dashboard.org.view`. Registered explicitly for the same fail-OPEN reason as the policies above.
        Gate::policy(PointAward::class, PointAwardPolicy::class);

        // Polymorphic morph map — `attachments.attachable` (Increment G6, the repo's first `morphTo`) plus
        // `resource_grants.scopeable` (Increment G10a, the second). Store stable short aliases in the
        // *_type column (data-dictionary §10) instead of fully-qualified class names, so a namespace move
        // never rewrites persisted rows. NON-enforcing (morphMap, not enforceMorphMap): unmapped morphs
        // (Spatie's role/permission pivots, Sanctum's tokenable) keep resolving by their stored FQCN —
        // enforcing it broke exactly those and cost 90 test failures.
        //
        // The G10a aliases come from ResourceScopeable rather than being spelled again here: that enum is
        // also the source for the `scopeable_type` CHECK constraint and the RLS guard's per-alias EXISTS
        // branches, and the three must never disagree.
        //
        // H4's `audits.auditable_type` is DELIBERATELY not registered here. Its aliases include `users` and
        // `tenant`; adding those to the global map would rewrite how Sanctum's `tokenable_type` and Spatie's
        // `model_type` morphs serialize (User/Tenant), splitting old and new rows between alias and FQCN —
        // the same class of break enforceMorphMap caused. Audit rows store the spec §1 alias as a plain
        // string via AuditLogger and the read API surfaces it opaque, so no morph resolution is needed.
        Relation::morphMap(array_merge([
            'submission' => Submission::class,
            'form_field' => FormField::class,
            // H13b: an oversized webhook delivery envelope archived to attachment storage is owned by its
            // delivery row (WebhookPayloadArchive), so `attachments.attachable_type` stores this short alias.
            'webhook_delivery' => WebhookDelivery::class,
        ], ResourceScopeable::morphMap()));

        // The tenant-scoped API-key model (Increment E) — auto-fills tenant_id at mint so the strict RLS
        // WITH CHECK on personal_access_tokens passes, and scopes lookups to the current tenant.
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Per-token API rate limit (api-specification.md §2.5 — 600/min per API key). The `throttle:api`
        // middleware is priority-sorted AHEAD of authentication, so $request->user() is not yet resolved
        // here; key on the bearer-token hash (falling back to IP for a tokenless request, e.g. a 401).
        RateLimiter::for('api', fn (Request $request): Limit => Limit::perMinute(600)->by(
            $request->bearerToken() !== null
                ? 'tok:'.hash('sha256', $request->bearerToken())
                : 'ip:'.$request->ip(),
        ));

        // Who is signed in (M207, ADR-0024 §D5). Every call comes from BHW Connect's server on 127.0.0.1, so an
        // IP key would put every visitor in one bucket. ThrottleRequests is sorted after authentication in
        // bootstrap/app.php's priority list, so the member is resolved here; BHW caches each answer for 30 s,
        // which makes two calls a minute per visitor the normal rate.
        RateLimiter::for('whoami', fn (Request $request): Limit => Limit::perMinute(120)->by(
            $request->user() !== null
                ? 'user:'.$request->user()->getAuthIdentifier()
                : 'ip:'.$request->ip(),
        ));

        // The platform support API (M175, ADR-0023) — one caller, the dev session's feedback pull, which makes a
        // handful of requests per session. 60 a minute per token is ample for a pull with screenshots; the
        // per-address limit bounds guessing, since this throttle runs BEFORE the token is looked up. Keyed on a
        // hash, never the token itself, so the cache never holds a usable credential.
        // The testers' door into a feedback thread (M179) — It works, Still a problem, a comment. A tester checks
        // a handful of fixes at a sitting; 30 a minute per member is ample and stops a stuck button from filling a
        // thread everyone in the workspace reads.
        RateLimiter::for('feedback-thread', fn (Request $request): Limit => Limit::perMinute(30)->by(
            'feedback-thread:'.($request->user()?->getAuthIdentifier() ?? $request->ip()),
        ));

        RateLimiter::for('platform-api', fn (Request $request): array => [
            Limit::perMinute(60)->by('platform-tok:'.hash('sha256', (string) $request->bearerToken())),
            Limit::perMinute(120)->by('platform-ip:'.$request->ip()),
        ]);

        // Guest runtime limits (Increment F5). The submit/schema surface is limited per token AND per IP
        // (technical-architecture.md §7.2), so a single leaked link and a single enumerating IP are both
        // bounded; the mint surface is limited per IP. Keyed on the raw token string (no verification
        // needed — this is velocity, not authenticity — so `throttle:guest` may run before the token middleware).
        //
        // ⚠️ THE PER-TOKEN KEY IS A CONTRACT WITH THE ROUTE'S PARAMETER NAMES, AND UNTIL M30 IT NAMED ONLY ONE
        // OF THE TWO SHAPES THIS LIMITER GUARDS. F5 keyed on `{shareToken}` when every route here carried
        // that segment; the draft-resume route (`routes/api.php:549`) later reused `throttle:guest` — rightly,
        // it is the same gate as the draft-save channel — but declares `{resumeToken}`. A parameter the route
        // does not have reads back null, `(string) null` is '', and `hash('sha256', '')` is a CONSTANT, so
        // every draft-resume request in the deployment shared ONE bucket. The throttle also sits ahead of
        // `EstablishGuestDraftContext`, so a garbage token spent that budget before anything verified it.
        //
        // The fallback arm keys on the IP so that the worst case of a future mismatch is per-caller rather
        // than deployment-wide. It is a floor, not the design: `RateLimiterBindingTest` invokes this closure
        // for every live route bound to `throttle:guest` and fails if any of them cannot tell two tokens
        // apart — which is the question, and which no list of parameter names in a test could keep answering.
        RateLimiter::for('guest', function (Request $request): array {
            // M248 — and `{amendToken}`, the respondent's amend link (`routes/api.php`'s amend group).
            $token = $request->route('shareToken') ?? $request->route('resumeToken') ?? $request->route('amendToken');

            return [
                Limit::perMinute((int) config('guest.rate_limit.submit_per_token'))
                    ->by(is_string($token) && $token !== ''
                        ? 'gtok:'.hash('sha256', $token)
                        : 'gtok-ip:'.$request->ip()),
                Limit::perMinute((int) config('guest.rate_limit.submit_per_ip'))
                    ->by('gip:'.$request->ip()),
            ];
        });

        RateLimiter::for('guest-mint', fn (Request $request): Limit => Limit::perMinute(
            (int) config('guest.rate_limit.mint_per_ip'),
        )->by('gmint:'.$request->ip()));

        // The proof-of-work challenge endpoint (I8b). ⚠️ ITS OWN LIMITER, NOT `guest`: sharing that bucket
        // would make every submission cost TWO requests against `submit_per_token`, silently halving the
        // documented 30/min submit ceiling to 15/min — a limit the operator set for one thing quietly
        // enforcing something else. Ceilings sit above the submit ones because a client may legitimately
        // re-solve after a 403 (the api-client's retry-once), and because issuing costs one HMAC.
        RateLimiter::for('guest-challenge', fn (Request $request): array => [
            Limit::perMinute((int) config('guest.rate_limit.challenge_per_token'))
                ->by('gch:'.hash('sha256', (string) $request->route('shareToken'))),
            Limit::perMinute((int) config('guest.rate_limit.challenge_per_ip'))
                ->by('gchip:'.$request->ip()),
        ]);

        // A note's images on the guest page (M130, `R-c9f50df2`). ⚠️ ITS OWN LIMITER, NOT `guest`, for the
        // challenge's reason one step further: a form can show dozens of images and the page warms every one for
        // offline use, so on `throttle:guest` a respondent would spend the budget they submit with on pictures.
        // Keyed per token like `guest`, and per IP for the clinic network many tablets share one address behind.
        RateLimiter::for('guest-content-image', fn (Request $request): array => [
            Limit::perMinute((int) config('guest.rate_limit.content_image_per_token'))
                ->by('gci:'.hash('sha256', (string) $request->route('shareToken'))),
            Limit::perMinute((int) config('guest.rate_limit.content_image_per_ip'))
                ->by('gciip:'.$request->ip()),
        ]);

        // Native-connector OAuth callback (H15a / ADR-0009). An unauthenticated public endpoint on the
        // central domain: a real tenant reaches it once per connection, so a per-IP ceiling this low costs
        // nothing legitimate while bounding an attacker grinding forged `state` values against it.
        RateLimiter::for('connector-oauth', fn (Request $request): Limit => Limit::perMinute(20)
            ->by('coauth:'.$request->ip()));

        // SAML protocol endpoints (P1b / ADR-0016). Both are unauthenticated by necessity — the caller is a
        // browser with no session yet, or an identity provider — so there is no token, no user and no
        // tenant claim in the request worth trusting.
        //
        // ⚠️ KEYED ON IP **AND HOST**, AND THE HOST HALF IS WHAT MAKES THIS SAFE TO DEPLOY. A per-IP-only
        // bucket is the obvious first answer and it is wrong for exactly the customer this feature exists
        // for: an enterprise reaches us from a handful of NAT egress addresses, so ONE workspace's 09:00
        // sign-in surge would exhaust the budget for every OTHER workspace behind the same corporate
        // gateway. The host is the tenant (identification is by subdomain), so adding it confines a surge —
        // or a grinder — to the workspace it belongs to. The IP half stays because the host is
        // attacker-chosen and would otherwise be a free way to mint fresh buckets.
        //
        // ⚠️ SEPARATE BUCKETS, NOT ONE SHARED "saml". A completed sign-in costs exactly one hit of each, so
        // sharing would halve whichever ceiling an operator thought they were setting — the
        // `guest-challenge` lesson.
        //
        // 60/minute rather than the connector callback's 20: that endpoint is reached ONCE per connection
        // by one admin, while these are reached by every member of a workspace every morning. The bound is
        // against grinding forged assertions (each costs an XML signature validation), and 60/min/tenant/IP
        // still refuses that while clearing a real login surge — a limit that locks out a legitimate
        // workforce is not a security control, it is an outage with a security-shaped justification.
        $samlKey = static fn (string $bucket, Request $request): string => $bucket.':'
            .$request->ip().':'.$request->getHost();

        RateLimiter::for('saml-login', fn (Request $request): Limit => Limit::perMinute(60)
            ->by($samlKey('samllogin', $request)));

        RateLimiter::for('saml-acs', fn (Request $request): Limit => Limit::perMinute(60)
            ->by($samlKey('samlacs', $request)));

        // ⚠️ THE THIRD PROTOCOL ENDPOINT HAD NO LIMITER AT ALL UNTIL P1d, AND THE OMISSION LOOKS LIKE AN
        // OVERSIGHT RATHER THAN A DECISION: the comment above justifies limiters for "both halves" of the
        // login round trip and simply does not mention metadata, which is unauthenticated, reachable by
        // anyone holding a hostname, and builds a DOM document per request. Same key and same ceiling as
        // its siblings — deliberately not tighter, because an identity provider legitimately re-fetches SP
        // metadata on a schedule and a bound that breaks a refresh is an outage wearing a control's name.
        RateLimiter::for('saml-metadata', fn (Request $request): Limit => Limit::perMinute(60)
            ->by($samlKey('samlmetadata', $request)));

        // The login completion hop (P1e). A SEPARATE bucket for the reason its siblings state — one completed
        // sign-in costs exactly one hit of each, so sharing would halve whichever ceiling an operator thought
        // they were setting. ⚠️ IP+host rather than user-keyed, unlike the two step-up buckets below: nobody
        // is signed in on this route, which is the whole point of it. 60/min matches `google-auth-complete`,
        // the endpoint of the same shape, and is generous against a browser that retries a redirect.
        RateLimiter::for('saml-login-complete', fn (Request $request): Limit => Limit::perMinute(60)
            ->by($samlKey('samllogindone', $request)));

        // Step-up (P1c) — the third SAML bucket, and the only one KEYED ON THE USER rather than on IP+host.
        // It can be, because unlike the two above this route is inside the authenticated group, and it
        // should be: a shared NAT egress is precisely the enterprise shape the comment above worries about,
        // and per-user is the tightest key that cannot punish a colleague. 20/minute is far above anyone
        // clicking through a role change and far below a script minting `sso_auth_requests` rows in bulk —
        // which is the actual cost of this endpoint, one INSERT per hit.
        RateLimiter::for('saml-step-up', fn (Request $request): Limit => Limit::perMinute(20)
            ->by('samlstepup:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // The completion hop (P1c), unlimited until P1d. A SEPARATE bucket for the reason stated above —
        // one completed step-up costs exactly one hit of each, so sharing would halve whichever ceiling an
        // operator thought they were setting. User-keyed like its sibling, since the route is inside the
        // authenticated group. What it bounds is guessing: `redeem()` looks a `request_id` up before it can
        // refuse one, so an authenticated member could otherwise grind a `char(33)` id at no cost.
        RateLimiter::for('saml-step-up-complete', fn (Request $request): Limit => Limit::perMinute(20)
            ->by('samlstepupdone:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // First-party Google sign-in (J3c2 / ADR-0019). All three endpoints are unauthenticated by
        // necessity — a sign-in has no session yet — so, as with SAML, there is no user and no tenant claim
        // in the request worth keying on.
        //
        // ⚠️ KEYED ON IP **AND HOST**, THE SAML ARGUMENT UNCHANGED: a workspace behind a corporate NAT must
        // not be able to exhaust another workspace's budget from the same egress address. The host half is
        // attacker-chosen, which is why the IP half stays.
        //
        // ⚠️ THREE BUCKETS, NEVER ONE SHARED "google". A completed sign-in costs exactly one hit of each, so
        // a shared bucket would silently enforce a third of whatever ceiling an operator set — the
        // `guest-challenge` lesson, which cost a documented 30/min becoming 15/min.
        //
        // The mint is the tightest at 20/minute because it is the only one that WRITES a row per hit, and
        // `google_auth_requests` is bounded on the write path precisely because this endpoint is open to
        // anyone. The callback and the completion hop sit at 60 for the SAML reason: they are reached by
        // every member of a workspace, and a limit that locks out a legitimate workforce is an outage with
        // a security-shaped justification. Note the callback's real cost is an outbound HTTPS round trip to
        // Google, so its ceiling also bounds what an anonymous caller can make this server spend.
        $googleKey = static fn (string $bucket, Request $request): string => $bucket.':'
            .$request->ip().':'.$request->getHost();

        RateLimiter::for('google-auth', fn (Request $request): Limit => Limit::perMinute(20)
            ->by($googleKey('gauth', $request)));

        RateLimiter::for('google-auth-callback', fn (Request $request): Limit => Limit::perMinute(60)
            ->by($googleKey('gauthcb', $request)));

        RateLimiter::for('google-auth-complete', fn (Request $request): Limit => Limit::perMinute(60)
            ->by($googleKey('gauthdone', $request)));

        // OpenAPI 3.1 security scheme (Increment E). Scramble is a dev dependency; guard so a production
        // (`--no-dev`) install never touches its classes. The bearer scheme documents the Sanctum
        // personal-access-token auth used by the /api/v1 surface (api-specification.md §2.6 / §3).
        if (class_exists(Scramble::class)) {
            // M54. `module:`-gated routes answer 403 and Scramble cannot see it: its 403 inference keys
            // on `can:` / `Authorize::` middleware alone (ErrorResponsesExtension:60, v0.13.30). General
            // rather than a per-route patch — see ModuleDisabledResponseExtension for why the annotation
            // route cannot work when the gate lives on the route and not in the action.
            Scramble::configure()->withOperationTransformers(ModuleDisabledResponseExtension::class);

            // M56. The four error COMPONENTS and every inline `abort()` body documented Laravel's
            // default `{ message }`, which this surface has never returned: `bootstrap/app.php` renders
            // /api/v1 through ApiErrorResponse's `{ error: { code, message, details? } }` envelope, and
            // a final Throwable arm means nothing escapes it. Each class below extends its Scramble
            // counterpart and overrides `toResponse()` alone, so `shouldHandle()` and `reference()` stay
            // the vendor's — which is what holds all 113 `$ref` strings byte-identical.
            //
            // ⛔ THE ORDER IS LOAD-BEARING AND IS THE VENDOR'S OWN. TypeTransformer picks the matching
            //    extension with `->reverse()->first()` (its comment: "latter registered extensions
            //    have a higher priority"), so precedence is this list read BACKWARDS. Registered in
            //    ScrambleServiceProvider's order — Validation, Authorization, Authentication, Http,
            //    NotFound — the generic Http arm sits before NotFound and therefore loses to it, exactly
            //    as it does among the defaults. Sort this list alphabetically and the 34 documented 404s
            //    silently re-route through the generic arm.
            Scramble::registerExtensions([
                ApiValidationErrorResponse::class,
                ApiAuthorizationErrorResponse::class,
                ApiAuthenticationErrorResponse::class,
                ApiHttpErrorResponse::class,
                ApiNotFoundErrorResponse::class,
                // M67. Neither submission refusal is an HttpException, an AuthorizationException or any
                // other class the five above claim, so appending cannot steal a response from them —
                // `shouldHandle()` is exclusive by construction. Appended rather than inserted for the
                // reason the comment above gives: precedence is this list read backwards, and a class
                // with no competitor does not care where it sits.
                SubmissionRefusalResponseExtension::class,
            ]);

            Scramble::extendOpenApi(function (OpenApi $openApi): void {
                $openApi->secure(SecurityScheme::http('bearer')->as('sanctumToken'));

                // Deterministic title + server so the committed openapi.json does not drift with APP_NAME /
                // APP_URL between environments (the CI contract job diffs a fresh export against the commit).
                $openApi->info->title = 'Form-Builder SaaS API';
                $openApi->servers = [
                    Server::make('https://{tenant}.meridian.test/api/v1')
                        ->setDescription('Per-tenant API base — replace {tenant} with your workspace subdomain slug.')
                        ->variables(['tenant' => new ServerVariable('acme')]),
                ];

                // M130 (`R-c9f50df2`) — a note's image is BYTES, and Scramble cannot see that: the controller returns a
                // `Storage::response()` stream, an object it does not know, so it documents a JSON object. The 200 is
                // rewritten to what the route sends. ⛔ LOUDLY: a renamed route must not leave a JSON 200 behind
                // unseen, so a missing path throws (`OpenApiContractTest` pins the result).
                $imagePath = collect($openApi->paths)
                    ->first(static fn (Path $path): bool => $path->path === 'public/content-images/{shareToken}/{image}');
                $imageRead = $imagePath?->operations['get'] ?? null;

                if ($imageRead === null) {
                    throw new \LogicException('openapi: the guest content-image read is gone; update AppServiceProvider.');
                }

                // M297 (`R-0924ab3b`): the signed-in read each sync-manifest `media_refs` entry names serves the same bytes,
                // so its 200 is rewritten the same way, and as loudly.
                $versionImageRead = collect($openApi->paths)
                    ->first(static fn (Path $path): bool => $path->path === 'forms/{form}/versions/{version}/content-images/{image}')
                    ?->operations['get'] ?? null;

                if ($versionImageRead === null) {
                    throw new \LogicException('openapi: the form version content-image read is gone; update AppServiceProvider.');
                }

                foreach ([...($imageRead->responses ?? []), ...($versionImageRead->responses ?? [])] as $response) {
                    if ($response instanceof OpenApiResponse && (int) $response->code === 200) {
                        $response->content = [
                            'image/*' => Schema::fromType((new StringType)->format('binary')->contentMediaType('image/*')),
                        ];
                        $response->setDescription('The image as stored: a PNG, JPEG or WebP the virus check has passed.');
                    }
                }

                // M132 (`R-bf49e4c1`) — a form's reference file, as loud when its path moves. Since M138 (`D92`) it answers only
                // 404, so there is no 200 to rewrite until the Kobo-style rebuild serves form media through it again.
                $filePath = collect($openApi->paths)
                    ->first(static fn (Path $path): bool => $path->path === 'public/reference-files/{shareToken}/{file}');
                $fileRead = $filePath?->operations['get'] ?? null;

                if ($fileRead === null) {
                    throw new \LogicException('openapi: the guest reference-file read is gone; update AppServiceProvider.');
                }

                foreach ($fileRead->responses ?? [] as $response) {
                    if ($response instanceof OpenApiResponse && (int) $response->code === 200) {
                        $response->content = [
                            'application/pdf' => Schema::fromType((new StringType)->format('binary')->contentMediaType('application/pdf')),
                            'image/*' => Schema::fromType((new StringType)->format('binary')->contentMediaType('image/*')),
                        ];
                        $response->setDescription('The file as stored: a PDF (sent as a download) or a PNG, JPEG or WebP image, past its virus check.');
                    }
                }
            });
        }
    }
}
