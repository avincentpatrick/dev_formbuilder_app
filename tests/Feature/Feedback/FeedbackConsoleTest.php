<?php

declare(strict_types=1);

use App\Enums\AuditEvent;
use App\Enums\FeedbackParty;
use App\Enums\FeedbackSource;
use App\Enums\FeedbackStatus;
use App\Enums\NotificationType;
use App\Enums\ScanStatus;
use App\Models\Audit;
use App\Models\FeedbackComment;
use App\Models\FeedbackReport;
use App\Models\Notification as NotificationRecord;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\EventNotification;
use App\Services\Admin\SuperAdminService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| Increment I7a — the platform feedback support console (PRD Feature #11 / RBAC §9).
|--------------------------------------------------------------------------
| Covers the console's four gate arms, the cross-tenant list, the transitions and the audit row they
| leave, and the two negatives that matter: an illegal transition is refused, and an unknown id 404s.
|
| ── HARNESS SUBTLETY, AND IT IS THE REASON THIS FILE LOOKS UNUSUAL ────────────────────────────────────
| `listFeedback()` reads on the `pgsql_superadmin` connection, which is SEPARATE from the default one —
| so it cannot see rows written inside RefreshDatabase's uncommitted transaction. Ordinary factory rows
| are therefore invisible to the very code under test, and a naive version of this file would assert an
| empty list and pass. The fixtures are seeded COMMITTED on the privileged connection with recognisable
| `@feedbackconsoletest.local` markers, following SuperAdminBypassTest.
|
| ⚠️ **BUT THEY ARE CLEANED UP, AND THAT IS WHERE THIS FILE DEPARTS FROM ITS OWN PRECEDENT.**
| SuperAdminBypassTest leaves its rows behind, reasoning that a privileged DELETE would deadlock against
| a test's own open transaction. That held only because it commits `users` and nothing else. This file
| commits **TENANTS**, which are global state other suites legitimately assert over — and leaving them
| behind turned NINE unrelated tests red in CI on a locally-green tree (`DemoSeederIdempotencyTest` pins
| the exact slug list; three sweep-command tests iterate every tenant). The deadlock objection is
| answered by WHEN rather than by giving up: the purge is registered through
| `beforeApplicationDestroyed()`, which Laravel runs in registration order AFTER RefreshDatabase's own
| rollback (registered during `setUp`) — so by then the test transaction is gone and no locks remain.
|
| ⚠️ **ONE TRANSITION PER TEST — DO NOT CHAIN THEM.** The consequence of the above runs in both
| directions: a transition's UPDATE lands on the DEFAULT connection inside the uncommitted transaction, so
| a SECOND PATCH in the same test re-reads the report through `findFeedback()` on the elevated connection
| and sees the ORIGINAL committed status. The second transition is then validated against the wrong `from`
| and is usually refused — silently, because a refusal is also a redirect-back. Each test therefore starts
| from a committed fixture already in the state it needs. This is a harness artifact and not a product
| behaviour; in production both writes are committed.
*/

beforeEach(function (): void {
    TenantContext::flush();

    // Registered here, not in afterEach: RefreshDatabase registers its rollback the same way during
    // setUp — earlier — and Laravel runs these in order, so this fires once the transaction is gone.
    $this->beforeApplicationDestroyed(purgeCommittedFeedbackFixtures(...));

    // I8a — the console carries `step-up`; without a fresh confirmation every request here 302s to
    // /user/confirm-password instead of rendering. See tests/Pest.php.
    confirmPasswordNow();
});

it('renders the console for an enrolled super-admin', function (): void {
    $this->withoutVite();

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $this->actingAs($admin)->get(adminUrl('/feedback'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/Feedback', false)
            ->has('data')
            ->where('meta.per_page', 25)
            ->has('filters.statuses', 5)
            ->has('filters.tenants'));
});

it('redirects a super-admin who has not enrolled in 2FA', function (): void {
    $admin = User::factory()->superAdmin()->create();

    $this->actingAs($admin)->get(adminUrl('/feedback'))->assertRedirect(route('admin.mfa.setup'));
});

it('404s the console for a non-super-admin', function (): void {
    // 404 rather than 403: the console does not disclose its own existence (EnsureSuperAdmin).
    $this->actingAs(User::factory()->create())->get(adminUrl('/feedback'))->assertNotFound();
});

it('redirects a guest', function (): void {
    $this->get(adminUrl('/feedback'))->assertRedirect();
});

it('reads feedback across every tenant through the elevated carve-out', function (): void {
    $this->withoutVite();

    $tenantA = consoleTenant('Console Alpha', 'console-alpha-'.Str::random(6));
    $tenantB = consoleTenant('Console Beta', 'console-beta-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');

    consoleReport($tenantA, $reporter, FeedbackStatus::New, 'Alpha says the exports are slow.');
    consoleReport($tenantB, $reporter, FeedbackStatus::Resolved, 'Beta says the map is fixed now.');

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $response = $this->actingAs($admin)->get(adminUrl('/feedback'))->assertOk();

    /** @var array<string, mixed> $props */
    $props = $response->viewData('page')['props'];
    /** @var list<array<string, mixed>> $rows */
    $rows = $props['data'];

    $byRemarks = array_column($rows, null, 'remarks');

    // Both workspaces in one list — this is the whole point of the carve-out.
    expect($byRemarks)->toHaveKey('Alpha says the exports are slow.')
        ->and($byRemarks)->toHaveKey('Beta says the map is fixed now.')
        ->and($byRemarks['Alpha says the exports are slow.']['tenant_name'])->toBe('Console Alpha')
        ->and($byRemarks['Beta says the map is fixed now.']['tenant_name'])->toBe('Console Beta')
        // The reporter's name comes from `users`, read through ITS bypass in the same transaction.
        ->and($byRemarks['Alpha says the exports are slow.']['reporter']['name'])->toBe('Console Reporter');

    // Each row carries the verbs the server will actually accept — never a client-side re-derivation.
    expect(array_column($byRemarks['Alpha says the exports are slow.']['transitions'], 'value'))
        // M175: new may go straight to resolved — a fix that landed before anyone marked it Ongoing.
        ->toBe(['reviewed', 'resolved', 'wont_fix'])
        ->and(array_column($byRemarks['Beta says the map is fixed now.']['transitions'], 'value'))
        ->toBe(['reviewed']);
});

it('filters the console by status', function (): void {
    $this->withoutVite();

    $tenant = consoleTenant('Console Filter', 'console-filter-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    $marker = 'Filter marker '.Str::random(10);

    consoleReport($tenant, $reporter, FeedbackStatus::Declined, $marker);

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $response = $this->actingAs($admin)->get(adminUrl('/feedback').'?status=wont_fix')->assertOk();

    /** @var list<array<string, mixed>> $rows */
    $rows = $response->viewData('page')['props']['data'];
    $statuses = array_unique(array_column($rows, 'status'));

    expect($statuses)->toBe(['wont_fix'])
        ->and(array_column($rows, 'remarks'))->toContain($marker);
});

it('transitions a report and audits it into the affected tenant own ledger', function (): void {
    $tenant = consoleTenant('Console Audit', 'console-audit-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    $report = consoleReport($tenant, $reporter, FeedbackStatus::New, 'Audit me '.Str::random(8));

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $this->actingAs($admin)
        ->patch(adminUrl("/feedback/{$report->id}"), ['status' => FeedbackStatus::Ongoing->value])
        // Without this a REFUSED transition would also pass `assertRedirect()` — the error path is a
        // redirect-back too, which is how a silently-rejected transition looks like a successful one.
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    // Read the row back under the affected tenant's own context — the write went through the app
    // connection with that context adopted, not through an elevated bypass.
    enterTenant($tenant->id, $reporter->id);

    $fresh = FeedbackReport::query()->findOrFail($report->id);
    expect($fresh->status)->toBe(FeedbackStatus::Ongoing)
        // `reviewed` is not terminal, so nothing is stamped yet.
        ->and($fresh->resolved_at)->toBeNull()
        ->and($fresh->resolved_by)->toBeNull();

    /** @var Audit $audit */
    $audit = Audit::query()->where('auditable_type', 'feedback_reports')->latest('id')->firstOrFail();

    expect($audit->tenant_id)->toBe($tenant->id)
        ->and($audit->event)->toBe(AuditEvent::Updated)
        ->and($audit->auditable_id)->toBe($report->id)
        ->and($audit->user_id)->toBe($admin->id)
        ->and($audit->old_values)->toMatchArray(['status' => 'new'])
        ->and($audit->new_values)->toMatchArray(['status' => 'reviewed']);
});

it('stamps the resolution when a report closes', function (): void {
    $tenant = consoleTenant('Console Close', 'console-close-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    $report = consoleReport($tenant, $reporter, FeedbackStatus::Ongoing, 'Close me '.Str::random(8));

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $this->actingAs($admin)
        ->patch(adminUrl("/feedback/{$report->id}"), ['status' => FeedbackStatus::Resolved->value])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    enterTenant($tenant->id, $reporter->id);
    $closed = FeedbackReport::query()->findOrFail($report->id);
    expect($closed->status)->toBe(FeedbackStatus::Resolved)
        ->and($closed->resolved_at)->not->toBeNull()
        ->and($closed->resolved_by)->toBe($admin->id);
});

it('clears the resolution when a closed report is re-opened', function (): void {
    // Starts from a COMMITTED `resolved` fixture rather than chaining onto the test above — see the
    // one-transition-per-test note in this file's header. Also the `wont_fix` arm, so the decline path
    // is proved to stamp and clear exactly as `resolved` does (FeedbackStatus::stampsResolution(), `isTerminal()` before M179).
    $tenant = consoleTenant('Console Reopen', 'console-reopen-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    $closer = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    $report = consoleReport($tenant, $reporter, FeedbackStatus::Declined, 'Reopen me '.Str::random(8));

    // Give it a resolution to clear, committed alongside the row itself.
    DB::connection('pgsql_privileged')->table('feedback_reports')->where('id', $report->id)->update([
        'resolved_at' => now(),
        'resolved_by' => $closer->id,
    ]);

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $this->actingAs($admin)
        ->patch(adminUrl("/feedback/{$report->id}"), ['status' => FeedbackStatus::Ongoing->value])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    // Re-opening CLEARS the stamp: those columns mean "when and by whom was this CLOSED", and it is not.
    enterTenant($tenant->id, $reporter->id);
    $reopened = FeedbackReport::query()->findOrFail($report->id);
    expect($reopened->status)->toBe(FeedbackStatus::Ongoing)
        ->and($reopened->resolved_at)->toBeNull()
        ->and($reopened->resolved_by)->toBeNull();
});

it('refuses a transition the lifecycle does not offer', function (): void {
    $tenant = consoleTenant('Console Illegal', 'console-illegal-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    // M175: `new` → `resolved` is legal now, so the illegal step is resolved → declined: a closed report is
    // re-opened (Ongoing) before it is closed the other way, and reaching it means a hand-made request.
    $report = consoleReport($tenant, $reporter, FeedbackStatus::Resolved, 'Illegal '.Str::random(8));

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $this->actingAs($admin)
        ->patch(adminUrl("/feedback/{$report->id}"), ['status' => FeedbackStatus::Declined->value])
        ->assertSessionHasErrors('admin');

    enterTenant($tenant->id, $reporter->id);
    expect(FeedbackReport::query()->findOrFail($report->id)->status)->toBe(FeedbackStatus::Resolved);
});

it('404s an unknown report id rather than 500ing', function (): void {
    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $this->actingAs($admin)
        ->patch(adminUrl('/feedback/'.Uuid::uuid7()->toString()), ['status' => FeedbackStatus::Ongoing->value])
        ->assertNotFound();
});

it('rejects a status that is not in the enum', function (): void {
    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $this->actingAs($admin)
        ->patch(adminUrl('/feedback/'.Uuid::uuid7()->toString()), ['status' => 'archived'])
        ->assertSessionHasErrors('status');
});

it('reads a screenshot through adopted tenant context, without an attachments bypass', function (): void {
    // The negative half of this is structural and lives in FeedbackRlsTest: `attachments` has NO
    // super-admin policy, so if this passes, it passed by adopting the tenant's context.
    $tenant = consoleTenant('Console Shot', 'console-shot-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    $report = consoleReport($tenant, $reporter, FeedbackStatus::New, 'No picture '.Str::random(8));

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    // This report has no screenshot, so 404 is the correct answer — and proves the lookup itself resolved.
    $this->actingAs($admin)->get(adminUrl("/feedback/{$report->id}/screenshot"))->assertNotFound();

    expect(app(SuperAdminService::class)->feedbackScreenshot($report))->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Increment M35 — the four gate arms of the screenshot route itself.
|--------------------------------------------------------------------------
| The console INDEX has carried all three denials since I7a (above). The screenshot route carried none of
| them, and it is the one that streams bytes: every tenant's feedback screenshots, `is_pii = true`, on the
| central host. The three routes do inherit their middleware from one group, so the index's denials pin the
| group transitively — but they cannot see a route DECLARED IN THE WRONG GROUP, which is the cheap
| mutation, and `AdminConsoleGateTest` is the structural half that can. These are the behavioural half:
| what a refused caller actually receives at this URI.
|
| ⛔ THE 404 ARM NEEDS A REAL SCREENSHOT AND THAT IS NOT BELT-AND-BRACES. `EnsureSuperAdmin` answers 404
| for non-disclosure and the controller answers 404 for a report it cannot resolve — the same status from
| two different decisions. A non-super-admin case written against a random id, or against a report with no
| screenshot (the only fixture this file could build before now), PASSES WITH THE MIDDLEWARE DELETED. The
| tenant-side twin states the identical trap in its own words at `tests/Feature/Tenant/FeedbackTest.php`.
| So that one case builds a report that a super-admin really does get 200 bytes from — which is the
| positive control immediately below it, and is also the first test in this repository ever to drive this
| route to a success.
|
| The other three arms answer with a REDIRECT, which no 404 can be confused with, so they use a random id
| and never pay for a committed fixture. Stated rather than left to be re-derived by the next reader.
*/

it('streams a cross-tenant screenshot to an enrolled super-admin', function (): void {
    Storage::fake('local');

    $tenant = consoleTenant('Console Shutter', 'console-shutter-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    $report = consoleReport($tenant, $reporter, FeedbackStatus::New, 'A picture of the problem '.Str::random(8));
    consoleScreenshot($report);

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $response = $this->actingAs($admin)->get(adminUrl("/feedback/{$report->id}/screenshot"))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    // The bytes, not just the status: the console reads them by ADOPTING the reporting tenant's context
    // (there is no super-admin carve-out on `attachments`, which FeedbackRlsTest pins from the other side),
    // so a 200 with an empty body would mean the adoption silently failed.
    expect($response->streamedContent())->toBe(CONSOLE_SCREENSHOT_BYTES);
});

it('404s a screenshot for a non-super-admin, on a report that streams for a super-admin', function (): void {
    // ⚠️ THE POSITIVE CONTROL IS THE CASE DIRECTLY ABOVE, and this test is worthless without it: the same
    // URI, the same fixture, 200 for the right caller. Delete `superadmin` from the group and this request
    // reaches the controller, which resolves the report AND the screenshot and streams it — so the 404
    // below can only have come from the gate.
    Storage::fake('local');

    $tenant = consoleTenant('Console Shutter', 'console-shutter-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    $report = consoleReport($tenant, $reporter, FeedbackStatus::New, 'A picture of the problem '.Str::random(8));
    consoleScreenshot($report);

    // 404 rather than 403, like the index: the console does not disclose its own existence.
    $this->actingAs(User::factory()->create())
        ->get(adminUrl("/feedback/{$report->id}/screenshot"))
        ->assertNotFound();
});

it('409s a console screenshot whose scan has not cleared', function (): void {
    // ⛔ NOT AN AUTHORIZATION ARM, AND IN SCOPE FOR EXACTLY THAT REASON. M34 pinned this guard on the two
    // routes it was looking at — `FeedbackController.php:75` and `AttachmentController.php:43` — and the
    // console's own copy at `FeedbackConsoleController.php:78` was the third, asserted by nothing. Deleting
    // that line served quarantined bytes to the one principal who reads across every tenant, with the whole
    // repository green. The rule M34 leaves behind is to ask the question of EVERY gate on a route you
    // touch rather than only the ones the row names, and this is that question answered here.
    //
    // The positive control is the streaming case above: same URI, same caller, same fixture, one column
    // apart. Infected rather than Pending, because Phase-1's own pipeline lands screenshots on `skipped`
    // — which IS servable — so `pending` would be a state the product never reaches.
    Storage::fake('local');

    $tenant = consoleTenant('Console Quarantine', 'console-quarantine-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    $report = consoleReport($tenant, $reporter, FeedbackStatus::New, 'A picture that failed a scan '.Str::random(8));
    consoleScreenshot($report, ScanStatus::Infected);

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $this->actingAs($admin)
        ->get(adminUrl("/feedback/{$report->id}/screenshot"))
        ->assertStatus(409);
});

it('sends a super-admin who has not enrolled in 2FA to enrollment rather than to the bytes', function (): void {
    $admin = User::factory()->superAdmin()->create();

    $this->actingAs($admin)
        ->get(adminUrl('/feedback/'.Uuid::uuid7()->toString().'/screenshot'))
        ->assertRedirect(route('admin.mfa.setup'));
});

it('bounces a super-admin whose password confirmation has gone stale', function (): void {
    // Overrides this file's beforeEach, which confirms at 0 seconds ago. `auth.step_up_timeout` is 900.
    confirmPasswordNow(20 * 60);

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $this->actingAs($admin)
        ->get(adminUrl('/feedback/'.Uuid::uuid7()->toString().'/screenshot'))
        ->assertRedirect('http://'.config('tenancy.central_domain').'/user/confirm-password');
});

it('redirects a guest away from a screenshot', function (): void {
    $this->get(adminUrl('/feedback/'.Uuid::uuid7()->toString().'/screenshot'))->assertRedirect();
});

it('shows each report kind and page, and filters the console by kind (M175, R-2ce2f274)', function (): void {
    $this->withoutVite();

    $tenant = consoleTenant('Console Kinds', 'console-kinds-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    $marker = 'Kind marker '.Str::random(10);

    consoleReport($tenant, $reporter, FeedbackStatus::New, "{$marker} question", [
        'type' => 'question',
        'page_title' => 'Analytics — Household survey',
        'page_url' => 'https://console-kinds.meridian.test/forms/1/analytics',
    ]);
    consoleReport($tenant, $reporter, FeedbackStatus::New, "{$marker} bug", ['type' => 'bug']);

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $response = $this->actingAs($admin)->get(adminUrl('/feedback').'?type=question')->assertOk();

    /** @var array<string, mixed> $props */
    $props = $response->viewData('page')['props'];
    /** @var list<array<string, mixed>> $rows */
    $rows = $props['data'];
    $byRemarks = array_column($rows, null, 'remarks');

    expect($byRemarks)->toHaveKey("{$marker} question")
        ->and($byRemarks)->not->toHaveKey("{$marker} bug")
        ->and(array_values(array_unique(array_column($rows, 'type'))))->toBe(['question'])
        ->and($byRemarks["{$marker} question"])->toMatchArray([
            'type_label' => 'Question',
            'page_title' => 'Analytics — Household survey',
            'page_url' => 'https://console-kinds.meridian.test/forms/1/analytics',
        ])
        ->and(array_column($props['filters']['types'], 'value'))->toBe(['bug', 'suggestion', 'question'])
        ->and($props['filters']['applied']['type'])->toBe('question');
});

/*
| M265 (`R-08513868`) — the console narrows by where a report came from, as `/feedback` has since M179: the Feedback
| button, or a comment relayed through the support API. The page shows a relayed row by its reference and title.
*/
it('filters the console by where a report came from, and offers the two places (M265, R-08513868)', function (string $from, string $kept, string $dropped): void {
    $this->withoutVite();

    $tenant = consoleTenant('Console From', 'console-from-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    $marker = 'From marker '.Str::random(10);

    consoleReport($tenant, $reporter, FeedbackStatus::New, "{$marker} button");
    consoleReport($tenant, $reporter, FeedbackStatus::New, "{$marker} relayed", [
        'source' => FeedbackSource::Relayed->value,
        'reference' => 'U'.random_int(100, 999),
        'title' => 'Larger label box',
        'source_label' => 'Your items, Oct 16',
    ]);

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $response = $this->actingAs($admin)->get(adminUrl('/feedback').'?source='.$from)->assertOk();

    /** @var array<string, mixed> $props */
    $props = $response->viewData('page')['props'];
    /** @var list<array<string, mixed>> $rows */
    $rows = $props['data'];
    $byRemarks = array_column($rows, null, 'remarks');

    expect($byRemarks)->toHaveKey("{$marker} {$kept}")
        ->and($byRemarks)->not->toHaveKey("{$marker} {$dropped}")
        ->and(array_values(array_unique(array_column($rows, 'source'))))->toBe([$from])
        ->and($props['filters']['sources'])->toBe([
            ['value' => 'button', 'label' => 'Feedback button'],
            ['value' => 'relayed', 'label' => 'Testing-round comment'],
        ])
        ->and($props['filters']['applied']['source'])->toBe($from);
})->with([
    'relayed comments' => ['relayed', 'relayed', 'button'],
    'the Feedback button' => ['button', 'button', 'relayed'],
]);

it('reads an unknown From as no filter, and calls an empty narrowed list "no matches"', function (): void {
    $this->withoutVite();

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $props = $this->actingAs($admin)->get(adminUrl('/feedback').'?source=carrier-pigeon')->assertOk()->viewData('page')['props'];

    expect($props['filters']['applied']['source'])->toBeNull();

    // Nothing relayed in a fresh database: the narrowed list is empty, and says so as a filter's empty, not "no feedback yet".
    $narrowed = $this->actingAs($admin)->get(adminUrl('/feedback').'?source=relayed')->assertOk()->viewData('page')['props'];

    expect($narrowed['data'])->toBe([])
        ->and($narrowed['empty_reason'])->toBe('no_matches');
});

/*
| M175 (`R-9bfd832e`, `D139`) — the status reads New · Ongoing · Resolved · Declined, the operator may write a
| reply, and the reporter is TOLD: Resolved and Declined send the reporter a bell row and an email. The reply
| is the operator's free text, and `notifications.data` is readable by every member at the database level, so
| the reply reaches the reporter by email and on My reports — never through `data`.
|
| The reporter must be a COMMITTED, active member: the mailer finds their address through the `users`
| visibility policy, which admits a user only through an active membership of the adopted workspace.
*/

it('names the statuses New, Ongoing, Resolved, Confirmed working and Declined in the filter and on every row', function (): void {
    $this->withoutVite();

    $tenant = consoleTenant('Console Labels', 'console-labels-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    $marker = 'Labels marker '.Str::random(10);
    consoleReport($tenant, $reporter, FeedbackStatus::Ongoing, $marker, ['reporter_role' => 'form_editor']);

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();
    $props = $this->actingAs($admin)->get(adminUrl('/feedback'))->assertOk()->viewData('page')['props'];
    $row = collect($props['data'])->firstWhere('remarks', $marker);

    expect(array_column($props['filters']['statuses'], 'label'))->toBe(['New', 'Ongoing', 'Resolved', 'Confirmed working', 'Declined'])
        ->and($row['status'])->toBe('reviewed')
        ->and($row['status_label'])->toBe('Ongoing')
        ->and(array_column($row['transitions'], 'label'))->toBe(['Resolved', 'Declined'])
        ->and($row['reporter_role_label'])->toBe('Form Editor')
        ->and($row['reporter']['email'])->toBe($reporter->email);
});

it('lets a new report be resolved straight away, and keeps the reply on the report and out of the audit', function (): void {
    Notification::fake();

    $tenant = consoleTenant('Console Reply', 'console-reply-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    consoleMember($tenant, $reporter);
    $report = consoleReport($tenant, $reporter, FeedbackStatus::New, 'Reply to me '.Str::random(8));

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $this->actingAs($admin)
        ->patch(adminUrl("/feedback/{$report->id}"), [
            'status' => FeedbackStatus::Resolved->value,
            'note' => 'Fixed in version abc1234, live on staging.',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    enterTenant($tenant->id, $reporter->id);
    $fresh = FeedbackReport::query()->findOrFail($report->id);
    expect($fresh->status)->toBe(FeedbackStatus::Resolved)
        ->and($fresh->resolution_note)->toBe('Fixed in version abc1234, live on staging.');

    // The reply is the operator's free text written TO a person: the tenant's audit log records that one was
    // written, never its words (AuditRedactor::PII).
    /** @var Audit $audit */
    $audit = Audit::query()->where('auditable_type', 'feedback_reports')->latest('id')->firstOrFail();
    expect(json_encode($audit->new_values))->not->toContain('Fixed in version abc1234');
});

it('tells the reporter by bell and by email when their report is resolved, with the reply in the email only', function (): void {
    Notification::fake();

    $tenant = consoleTenant('Console Told', 'console-told-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    consoleMember($tenant, $reporter);
    $report = consoleReport($tenant, $reporter, FeedbackStatus::Ongoing, 'Tell me '.Str::random(8), ['page_title' => 'Dashboard']);

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $this->actingAs($admin)
        ->patch(adminUrl("/feedback/{$report->id}"), [
            'status' => FeedbackStatus::Resolved->value,
            'note' => 'Fixed in version abc1234, live on staging.',
        ])
        ->assertSessionHasNoErrors();

    enterTenant($tenant->id, $reporter->id);

    /** @var NotificationRecord $bell */
    $bell = NotificationRecord::query()->where('user_id', $reporter->id)->sole();
    expect($bell->type)->toBe(NotificationType::FeedbackClosed)
        ->and($bell->data)->toMatchArray(['feedback_report_id' => $report->id, 'status' => 'resolved'])
        ->and(json_encode($bell->data))->not->toContain('Fixed in version abc1234');

    Notification::assertSentOnDemand(
        EventNotification::class,
        fn (EventNotification $mail, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === $reporter->email
            && $mail->type === NotificationType::FeedbackClosed
            && str_contains($mail->body, 'Fixed in version abc1234, live on staging.'),
    );
});

it('tells the reporter when their report is declined, and nobody when it is only marked Ongoing', function (string $from, string $to, int $told): void {
    Notification::fake();

    $tenant = consoleTenant('Console Quiet', 'console-quiet-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    consoleMember($tenant, $reporter);
    $report = consoleReport($tenant, $reporter, FeedbackStatus::from($from), 'Quiet or told '.Str::random(8));

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    $this->actingAs($admin)
        ->patch(adminUrl("/feedback/{$report->id}"), ['status' => $to, 'note' => 'Out of scope for the pilot.'])
        ->assertSessionHasNoErrors();

    enterTenant($tenant->id, $reporter->id);
    expect(NotificationRecord::query()->where('user_id', $reporter->id)->count())->toBe($told);
    Notification::assertSentOnDemandTimes(EventNotification::class, $told);
})->with([
    // Stored values, not cases: the dataset is built when the file loads.
    'declined' => ['new', 'wont_fix', 1],
    'ongoing' => ['new', 'reviewed', 0],
]);

it('lets the console reply in a report\'s thread as the support team, and tells the reporter', function (): void {
    Notification::fake();

    $tenant = consoleTenant('Console Thread', 'console-thread-'.Str::random(6));
    $reporter = consoleUser(Str::random(8).'@feedbackconsoletest.local');
    consoleMember($tenant, $reporter);
    $report = consoleReport($tenant, $reporter, FeedbackStatus::Ongoing, 'Reply in the thread '.Str::random(8));

    $admin = User::factory()->superAdmin()->confirmedTwoFactor()->create();

    // M179 (`D151`): an empty reply is refused before anything is written.
    $this->actingAs($admin)->post(adminUrl("/feedback/{$report->id}/comments"), ['body' => ''])
        ->assertSessionHasErrors('body');

    $this->actingAs($admin)->post(adminUrl("/feedback/{$report->id}/comments"), ['body' => 'Which browser are you on?'])
        ->assertSessionHasNoErrors();

    enterTenant($tenant->id, $reporter->id);

    /** @var FeedbackComment $reply */
    $reply = FeedbackComment::query()->where('feedback_report_id', $report->id)->sole();
    expect($reply->author_kind)->toBe(FeedbackParty::Support)
        ->and($reply->user_id)->toBeNull()
        ->and($reply->body)->toBe('Which browser are you on?')
        ->and($report->fresh()->status)->toBe(FeedbackStatus::Ongoing)
        ->and(NotificationRecord::query()->where('user_id', $reporter->id)->sole()->type)->toBe(NotificationType::FeedbackReply);
});
