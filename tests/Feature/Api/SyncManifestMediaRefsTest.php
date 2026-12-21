<?php

declare(strict_types=1);

use App\Enums\AttachmentKind;
use App\Enums\FieldType;
use App\Enums\ScanStatus;
use App\Models\Attachment;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Forms\FormService;
use App\Services\Forms\PublishService;
use App\Support\Api\ApiAbilities;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M297 — the sync manifest's `media_refs` (R-0924ab3b), and the signed-in read each one points at.
|--------------------------------------------------------------------------
| `docs/offline-first-sync-design.md` §2 defines `media_refs` as the static media a schema needs offline,
| `{ field_key, url, checksum }`; a note's image is that media since M130. The `url` is
| `GET /api/v1/forms/{form}/versions/{version}/content-images/{image}`, read with the same token as the manifest:
| the guest route needs a share token a sync client does not hold.
|
| ⚠️ EVERY REFUSAL RUNS ITS POSITIVE CONTROL FIRST, in the same test, and then changes ONE fact: a route that does
| not exist answers 404 too (M122), so a 404 alone proves nothing.
|
| ⚠️ Helpers are prefixed `mediaRefs*`: Pest loads every test file into one process.
*/

beforeEach(function (): void {
    TenantContext::flush();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    (new RolePermissionSeeder)->run();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Storage::fake(config('filesystems.default'));

    $this->tenant = guestTenant();
    $this->owner = User::factory()->create();
    enterTenant($this->tenant->id, $this->owner->id);
    makeActiveMember($this->owner, 'admin');
    $this->token = $this->owner->createToken('sync', [ApiAbilities::READ_FORMS])->plainTextToken;
});

afterEach(function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

/** A form's own image, written to the table and the disk. */
function mediaRefsImage(Form $form, array $state = []): Attachment
{
    $attachment = Attachment::factory()->create([
        'attachable_type' => 'form',
        'attachable_id' => $form->id,
        'kind' => AttachmentKind::FormContentImage,
        'mime_type' => 'image/png',
        'original_filename' => 'entrance.png',
        'virus_scan_status' => ScanStatus::Clean,
        'checksum_sha256' => hash('sha256', 'PNGBYTES'),
        ...$state,
    ]);
    Storage::disk($attachment->disk)->put($attachment->path, 'PNGBYTES');

    return $attachment;
}

/**
 * A published form whose `welcome` note shows `$top` and whose `directions` note holds `$nested` inside a details
 * block (M245).
 *
 * @param  list<string>  $top
 * @param  list<string>  $nested
 */
function mediaRefsForm(Tenant $tenant, User $owner, Form $form, array $top, array $nested = []): FormVersion
{
    addFormField($form->draftVersion, $owner, 'welcome', FieldType::Note, 0, [
        'config' => ['content' => [
            ['type' => 'paragraph', 'spans' => [['text' => 'Find us here:']]],
            ...array_map(static fn (string $id): array => ['type' => 'image', 'attachment_id' => $id, 'alt' => 'A picture'], $top),
        ]],
    ]);
    if ($nested !== []) {
        addFormField($form->draftVersion, $owner, 'directions', FieldType::Note, 1, [
            'config' => ['content' => [
                ['type' => 'details', 'summary' => 'How to find us', 'blocks' => array_map(
                    static fn (string $id): array => ['type' => 'image', 'attachment_id' => $id, 'alt' => 'A picture'],
                    $nested,
                )],
            ]],
        ]);
    }
    app(PublishService::class)->publish($form->refresh(), $owner);

    return FormVersion::query()->findOrFail($form->refresh()->current_published_version_id);
}

function mediaRefsImageUrl(Form $form, FormVersion $version, string $image): string
{
    return "http://acme.meridian.test/api/v1/forms/{$form->id}/versions/{$version->id}/content-images/{$image}";
}

function mediaRefsManifestUrl(FormVersion $version): string
{
    return "http://acme.meridian.test/api/v1/sync/manifest?form_version_id={$version->id}";
}

it('lists every image the version’s notes show, a details block’s included, each with its field, address and checksum', function (): void {
    $form = app(FormService::class)->create($this->tenant, $this->owner, 'Clinic Intake');
    $entrance = mediaRefsImage($form);
    $map = mediaRefsImage($form, ['checksum_sha256' => null]);
    $version = mediaRefsForm($this->tenant, $this->owner, $form, [$entrance->id], [$map->id]);

    $refs = $this->withToken($this->token)->getJson(mediaRefsManifestUrl($version))
        ->assertOk()
        ->json('data.media_refs');

    expect($refs)->toEqualCanonicalizing([
        ['field_key' => 'welcome', 'url' => mediaRefsImageUrl($form, $version, $entrance->id), 'checksum' => hash('sha256', 'PNGBYTES')],
        ['field_key' => 'directions', 'url' => mediaRefsImageUrl($form, $version, $map->id), 'checksum' => null],
    ]);
});

it('lists an image once for each note that shows it, and nothing for a version with no image', function (): void {
    $form = app(FormService::class)->create($this->tenant, $this->owner, 'Clinic Intake');
    $entrance = mediaRefsImage($form);
    $version = mediaRefsForm($this->tenant, $this->owner, $form, [$entrance->id, $entrance->id], [$entrance->id]);

    $refs = $this->withToken($this->token)->getJson(mediaRefsManifestUrl($version))->assertOk()->json('data.media_refs');
    expect(array_column($refs, 'field_key'))->toEqualCanonicalizing(['welcome', 'directions']);
    enterTenant($this->tenant->id, $this->owner->id);

    $plain = app(FormService::class)->create($this->tenant, $this->owner, 'No pictures');
    $plainVersion = mediaRefsForm($this->tenant, $this->owner, $plain, []);
    $this->withToken($this->token)->getJson(mediaRefsManifestUrl($plainVersion))
        ->assertOk()
        ->assertJsonPath('data.media_refs', []);
});

it('leaves out an image its address would refuse, beside one it lists', function (string $case): void {
    $form = app(FormService::class)->create($this->tenant, $this->owner, 'Clinic Intake');
    $good = mediaRefsImage($form);
    $bad = mediaRefsImage($form);
    $version = mediaRefsForm($this->tenant, $this->owner, $form, [$good->id, $bad->id]);
    $manifest = fn (): array => array_column(
        $this->withToken($this->token)->getJson(mediaRefsManifestUrl($version))->assertOk()->json('data.media_refs'),
        'url',
    );

    // The positive control: both are listed before the one fact changes. Publish refuses an infected, deleted or
    // foreign image (`ContentImageOwnership`), so each of these happens to an image AFTER the version was published.
    expect($manifest())->toHaveCount(2);
    enterTenant($this->tenant->id, $this->owner->id);

    match ($case) {
        'one whose virus check has not run' => $bad->update(['virus_scan_status' => ScanStatus::Pending]),
        'one whose virus check found something' => $bad->update(['virus_scan_status' => ScanStatus::Infected]),
        'one moved to another form' => $bad->update(['attachable_id' => app(FormService::class)->create($this->tenant, $this->owner, 'Another form')->id]),
        'a deleted image' => $bad->delete(),
    };

    expect($manifest())->toBe([mediaRefsImageUrl($form, $version, $good->id)]);
})->with([
    'one whose virus check has not run',
    'one whose virus check found something',
    'one moved to another form',
    'a deleted image',
]);

it('serves each listed image to the token that read the manifest, inline and never sniffed', function (): void {
    $form = app(FormService::class)->create($this->tenant, $this->owner, 'Clinic Intake');
    $entrance = mediaRefsImage($form);
    $map = mediaRefsImage($form);
    $version = mediaRefsForm($this->tenant, $this->owner, $form, [$entrance->id], [$map->id]);

    $refs = $this->withToken($this->token)->getJson(mediaRefsManifestUrl($version))->assertOk()->json('data.media_refs');
    expect($refs)->toHaveCount(2);

    foreach ($refs as $ref) {
        $response = $this->withToken($this->token)->get($ref['url']);
        $response->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        expect($response->streamedContent())->toBe('PNGBYTES')
            ->and(hash('sha256', $response->streamedContent()))->toBe($ref['checksum'])
            ->and($response->headers->get('Content-Disposition'))->toStartWith('inline')
            ->and($response->headers->getCacheControlDirective('private'))->toBeTrue();
    }
});

it('refuses with one enveloped 404 each image the version does not show, after serving the one it does', function (string $case): void {
    $form = app(FormService::class)->create($this->tenant, $this->owner, 'Clinic Intake');
    $image = mediaRefsImage($form);
    $version = mediaRefsForm($this->tenant, $this->owner, $form, [$image->id]);

    // The positive control: this exact request is served before the one fact under test changes.
    $this->withToken($this->token)->get(mediaRefsImageUrl($form, $version, $image->id))->assertOk();
    enterTenant($this->tenant->id, $this->owner->id);

    $requested = match ($case) {
        'an image the form owns that no note in the version names' => mediaRefsImage($form)->id,
        'an image whose virus check has not run' => tap($image)->update(['virus_scan_status' => ScanStatus::Pending])->id,
        'a deleted image' => tap($image)->delete()->id,
        'an id that is not a uuid' => 'not-a-uuid',
    };

    $this->withToken($this->token)->getJson(mediaRefsImageUrl($form, $version, $requested))
        ->assertStatus(404)
        ->assertJsonPath('error.code', 'image_not_found');
})->with([
    'an image the form owns that no note in the version names',
    'an image whose virus check has not run',
    'a deleted image',
    'an id that is not a uuid',
]);

it('refuses an image through a draft version, whose snapshot is not written yet, after serving it through the published one', function (): void {
    $form = app(FormService::class)->create($this->tenant, $this->owner, 'Clinic Intake');
    $image = mediaRefsImage($form);
    $version = mediaRefsForm($this->tenant, $this->owner, $form, [$image->id]);
    $draft = $form->refresh()->draftVersion;

    $this->withToken($this->token)->get(mediaRefsImageUrl($form, $version, $image->id))->assertOk();

    expect($draft)->not->toBeNull();
    $this->withToken($this->token)->getJson(mediaRefsImageUrl($form, $draft, $image->id))
        ->assertStatus(404)
        ->assertJsonPath('error.code', 'image_not_found');
});

it('refuses another form’s image named by that form’s version, through this form’s version', function (): void {
    $form = app(FormService::class)->create($this->tenant, $this->owner, 'Clinic Intake');
    $version = mediaRefsForm($this->tenant, $this->owner, $form, [mediaRefsImage($form)->id]);
    $other = app(FormService::class)->create($this->tenant, $this->owner, 'Another form');
    $otherImage = mediaRefsImage($other);
    $otherVersion = mediaRefsForm($this->tenant, $this->owner, $other, [$otherImage->id]);

    // The positive control: the same image through its own form's version.
    $this->withToken($this->token)->get(mediaRefsImageUrl($other, $otherVersion, $otherImage->id))->assertOk();

    $this->withToken($this->token)->getJson(mediaRefsImageUrl($form, $version, $otherImage->id))->assertStatus(404);
    // A version is scope-bound to its form, so another form's version under this form is not found either.
    $this->withToken($this->token)->getJson(mediaRefsImageUrl($form, $otherVersion, $otherImage->id))->assertStatus(404);
});

it('refuses a token without read:forms, after serving one with it', function (): void {
    $form = app(FormService::class)->create($this->tenant, $this->owner, 'Clinic Intake');
    $image = mediaRefsImage($form);
    $version = mediaRefsForm($this->tenant, $this->owner, $form, [$image->id]);

    $this->withToken($this->token)->get(mediaRefsImageUrl($form, $version, $image->id))->assertOk();
    enterTenant($this->tenant->id, $this->owner->id);

    $writeOnly = $this->owner->createToken('write-only', [ApiAbilities::WRITE_SUBMISSIONS])->plainTextToken;
    $this->app['auth']->forgetGuards();
    $this->withToken($writeOnly)->getJson(mediaRefsImageUrl($form, $version, $image->id))
        ->assertStatus(403)
        ->assertJsonPath('error.code', 'insufficient_ability');
});
