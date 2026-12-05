<?php

declare(strict_types=1);

use App\Enums\AuditEvent;
use App\Enums\FieldType;
use App\Enums\SubmissionStatus;
use App\Enums\UsageMetric;
use App\Jobs\Submissions\GeneratePdfJob;
use App\Models\Audit;
use App\Models\Form;
use App\Models\Submission;
use App\Models\Tenant;
use App\Models\UsageCounter;
use App\Models\User;
use App\Services\Forms\FormService;
use App\Services\Forms\PublishService;
use App\Services\Submissions\SubmissionPdfRequestService;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

// M264 (`R-463a1768`) — a PDF asked for again while the first is still being made is made once.
//
// Before this, every request queued its own render: two emails, two in-app notifications, two
// `exported` audit rows and two meter ticks for one document. The helpers are named apart from
// GeneratePdfJobTest's: Pest loads every spec into one process, and a repeated top-level function
// is a fatal redeclare.

beforeEach(function (): void {
    TenantContext::flush();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    (new RolePermissionSeeder)->run();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->tenant = Tenant::create(['name' => 'Alpha', 'slug' => 'alpha', 'default_locale' => 'en']);
    $this->tenant->domains()->create(['domain' => 'alpha']);
    $this->owner = User::factory()->create();
    enterTenant($this->tenant->id, $this->owner->id);
    makeActiveMember($this->owner, 'owner');

    Storage::fake(config('filesystems.default'));
    Queue::fake();

    $form = pdfOnceForm($this->tenant, $this->owner);
    $this->submission = seedInboxSubmission($form, $this->owner, SubmissionStatus::Submitted, ['applicant' => 'Ana']);
});

afterEach(function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

function pdfOnceForm(Tenant $tenant, User $owner): Form
{
    $form = app(FormService::class)->create($tenant, $owner, 'Intake');
    addFormField($form->draftVersion, $owner, 'applicant', FieldType::ShortText, 1);
    app(PublishService::class)->publish($form->refresh(), $owner);

    return $form->refresh();
}

/** The tenant-subdomain URL; a bare path has no subdomain to resolve the tenant from. */
function pdfOnceUrl(Submission $submission): string
{
    return "http://alpha.meridian.test/submissions/{$submission->getKey()}/pdf";
}

/** Exported audit rows and the export meter, read under the tenant the request left behind. */
function pdfOnceTally(Tenant $tenant, User $user): array
{
    enterTenant($tenant->id, $user->id);

    return [
        'audits' => Audit::query()->where('event', AuditEvent::Exported)->count(),
        'meter' => (int) UsageCounter::query()->where('metric', UsageMetric::ExportsCount)->value('value'),
    ];
}

it('queues one render when the same person asks twice, and says the PDF is already being made', function (): void {
    $this->actingAs($this->owner)->post(pdfOnceUrl($this->submission))
        ->assertRedirect()
        ->assertSessionHas('toast.type', 'success');

    $this->actingAs($this->owner)->post(pdfOnceUrl($this->submission))
        ->assertRedirect()
        ->assertSessionHas('toast', [
            'type' => 'info',
            'message' => 'This PDF is already being made. We will email you a link when it is ready.',
        ]);

    Queue::assertPushed(GeneratePdfJob::class, 1);
    expect(pdfOnceTally($this->tenant, $this->owner))->toBe(['audits' => 1, 'meter' => 1]);
});

it('takes a new request once the render has finished', function (): void {
    Notification::fake();

    $this->actingAs($this->owner)->post(pdfOnceUrl($this->submission))->assertRedirect();

    $job = Queue::pushed(GeneratePdfJob::class)->sole();
    enterTenant($this->tenant->id, $this->owner->id);
    $job->handle();

    expect(Cache::has(SubmissionPdfRequestService::pendingKey((string) $this->submission->getKey(), (string) $this->owner->getKey())))
        ->toBeFalse();

    $this->actingAs($this->owner)->post(pdfOnceUrl($this->submission))
        ->assertRedirect()
        ->assertSessionHas('toast.type', 'success');

    Queue::assertPushed(GeneratePdfJob::class, 2);
    expect(pdfOnceTally($this->tenant, $this->owner))->toBe(['audits' => 2, 'meter' => 2]);
});

it('clears the mark even when the submission has gone before the render', function (): void {
    // The job's one silent exit. Without the mark cleared here, the person could not ask again
    // for the full five minutes — for a document that no longer exists, which is harmless, but the
    // `finally` is what makes every exit equal and this is the exit easiest to forget.
    $this->actingAs($this->owner)->post(pdfOnceUrl($this->submission))->assertRedirect();

    $job = Queue::pushed(GeneratePdfJob::class)->sole();
    enterTenant($this->tenant->id, $this->owner->id);
    Submission::query()->whereKey($this->submission->getKey())->forceDelete();
    $job->handle();

    expect(Cache::has(SubmissionPdfRequestService::pendingKey((string) $this->submission->getKey(), (string) $this->owner->getKey())))
        ->toBeFalse();
});

it('still makes a colleague their own copy, because the link is emailed to whoever asked', function (): void {
    $colleague = User::factory()->create();
    enterTenant($this->tenant->id, $this->owner->id);
    makeActiveMember($colleague, 'admin');

    $this->actingAs($this->owner)->post(pdfOnceUrl($this->submission))->assertRedirect();
    $this->actingAs($colleague)->post(pdfOnceUrl($this->submission))
        ->assertRedirect()
        ->assertSessionHas('toast.type', 'success');

    Queue::assertPushed(GeneratePdfJob::class, 2);
    Queue::assertPushed(GeneratePdfJob::class, fn (GeneratePdfJob $job): bool => $job->requestedByUserId === (string) $colleague->getKey());
    expect(pdfOnceTally($this->tenant, $this->owner))->toBe(['audits' => 2, 'meter' => 2]);
});
