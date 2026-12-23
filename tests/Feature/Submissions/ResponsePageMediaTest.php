<?php

declare(strict_types=1);

use App\Enums\FieldType;
use App\Enums\ScanStatus;
use App\Enums\SubmissionSource;
use App\Models\Attachment;
use App\Models\FormVersion;
use App\Models\Submission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Attachments\AttachmentStorageService;
use App\Services\Forms\FormService;
use App\Services\Forms\PublishService;
use App\Services\Submissions\SubmissionInboxPresenter;
use App\Services\Submissions\SubmissionPayload;
use App\Services\Submissions\SubmissionPipeline;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M299 (`R-ceb7c76e`) — a photo, video or file answer on the response page.
|--------------------------------------------------------------------------
|
| Until M299 only a signature was a picture (M187); every other media answer was its file name. Each file now carries
| its address and what it is, so the page draws a picture, a video's first frame or a link — and the address only once
| the scan lets the attachment route serve it.
*/

beforeEach(function (): void {
    TenantContext::flush();
    Storage::fake('local');
    Queue::fake(); // no scan job runs: each test sets the scan status it needs
    $this->tenant = Tenant::create(['name' => 'Alpha', 'slug' => 'alpha', 'default_locale' => 'en']);
    $this->user = User::factory()->create();
    enterTenant($this->tenant->id, $this->user->id);
});

function m299Png(string $name): UploadedFile
{
    return UploadedFile::fake()->createWithContent(
        $name,
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='),
    );
}

function m299Version(Tenant $tenant, User $user): FormVersion
{
    $form = app(FormService::class)->create($tenant, $user, 'Site visit');
    addFormField($form->draftVersion, $user, 'photo', FieldType::ImageCapture, 0);
    addFormField($form->draftVersion, $user, 'papers', FieldType::FileUpload, 1, ['config' => ['max_count' => 5]]);
    addFormField($form->draftVersion, $user, 'note', FieldType::ShortText, 2);

    return app(PublishService::class)->publish($form->refresh(), $user);
}

/**
 * A submitted response: a photo, and four papers whose stored type is set after the upload (the scan job is faked, so
 * the bytes are a PNG throughout — only the recorded type and scan status decide what the page is told).
 *
 * @param  array<string, array{mime: string, scan: ScanStatus}>  $papers
 * @return array<string, array<string, mixed>> the response page's answer rows, by question key
 */
function m299Rows(Tenant $tenant, User $user, ScanStatus $photoScan, array $papers): array
{
    $version = m299Version($tenant, $user);
    $storage = app(AttachmentStorageService::class);

    $photo = $storage->store(m299Png('door.png'), $version, 'photo', $user->id);
    $stored = [];
    foreach (array_keys($papers) as $name) {
        $stored[$name] = $storage->store(m299Png($name), $version, 'papers', $user->id);
    }

    $result = app(SubmissionPipeline::class)->submit(new SubmissionPayload(
        version: $version,
        answers: [
            'photo' => [$photo->toAnswerRef()],
            'papers' => array_values(array_map(fn (Attachment $a): array => $a->toAnswerRef(), $stored)),
            'note' => 'Front door',
        ],
        source: SubmissionSource::Manual,
        respondentUserId: $user->id,
    ));

    $photo->forceFill(['virus_scan_status' => $photoScan])->save();
    foreach ($papers as $name => $paper) {
        $stored[$name]->forceFill(['mime_type' => $paper['mime'], 'virus_scan_status' => $paper['scan']])->save();
    }

    /** @var Submission $submission */
    $submission = $result->submission->refresh();

    return collect(app(SubmissionInboxPresenter::class)->detail($user, $submission)['blocks'])
        ->flatMap(fn (array $b): array => $b['fields'])
        ->keyBy('key')
        ->all();
}

it('gives a photo its picture, a video its frame and any other file a link, each by the route that serves it', function (): void {
    $rows = m299Rows($this->tenant, $this->user, ScanStatus::Clean, [
        'id.pdf' => ['mime' => 'application/pdf', 'scan' => ScanStatus::Clean],
        'walk.mp4' => ['mime' => 'video/mp4', 'scan' => ScanStatus::Clean],
        'logo.svg' => ['mime' => 'image/svg+xml', 'scan' => ScanStatus::Skipped],
    ]);

    $photo = $rows['photo']['files'];
    expect($photo)->toHaveCount(1)
        ->and($photo[0]['name'])->toBe('door.png')
        ->and($photo[0]['kind'])->toBe('image')
        ->and($photo[0]['url'])->toContain('/attachments/');

    expect(array_column($rows['papers']['files'], 'kind', 'name'))->toBe([
        'id.pdf' => 'file',
        'walk.mp4' => 'video',
        // The route forces an SVG to download (it runs script inline), so it is a link, never a picture.
        'logo.svg' => 'file',
    ]);
    expect(array_filter(array_column($rows['papers']['files'], 'url')))->toHaveCount(3);
});

it('gives a file the scan has not let through its name alone', function (ScanStatus $scan): void {
    $rows = m299Rows($this->tenant, $this->user, $scan, [
        'id.pdf' => ['mime' => 'application/pdf', 'scan' => $scan],
    ]);

    expect($rows['photo']['files'])->toBe([['name' => 'door.png', 'url' => null, 'kind' => 'file']])
        ->and($rows['papers']['files'])->toBe([['name' => 'id.pdf', 'url' => null, 'kind' => 'file']]);
})->with([
    'not yet scanned' => [ScanStatus::Pending],
    'refused by the scan' => [ScanStatus::Infected],
]);

it('keeps the text every other surface writes, and gives a question that holds no file no files', function (): void {
    $rows = m299Rows($this->tenant, $this->user, ScanStatus::Clean, [
        'id.pdf' => ['mime' => 'application/pdf', 'scan' => ScanStatus::Clean],
    ]);

    expect($rows['photo']['value'])->toBe('door.png')
        ->and($rows['papers']['value'])->toBe('id.pdf')
        ->and($rows['note']['files'])->toBeNull()
        ->and($rows['note']['image'])->toBeNull();

    // The signature's picture is its own arm (M187): a photo is never sent as one.
    expect($rows['photo']['image'])->toBeNull();
});

it('names an answer that holds no file as having none', function (): void {
    $version = m299Version($this->tenant, $this->user);
    $result = app(SubmissionPipeline::class)->submit(new SubmissionPayload(
        version: $version,
        answers: ['note' => 'Nobody home'],
        source: SubmissionSource::Manual,
        respondentUserId: $this->user->id,
    ));

    $rows = collect(app(SubmissionInboxPresenter::class)->detail($this->user, $result->submission->refresh())['blocks'])
        ->flatMap(fn (array $b): array => $b['fields'])
        ->keyBy('key');

    expect($rows['photo']['files'])->toBeNull()
        ->and($rows['papers']['files'])->toBeNull();
});
