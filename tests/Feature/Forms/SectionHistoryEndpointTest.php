<?php

declare(strict_types=1);

use App\Models\Form;
use App\Models\FormSection;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Forms\BuilderPresenter;
use App\Services\Forms\FormBuilderService;
use App\Services\Forms\FormService;
use App\Services\Forms\SectionHistoryPresenter;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M281 (`R-ed3b1699`) — GET /forms/{form}/sections/{section}/history, a section's History tab
|--------------------------------------------------------------------------
| The question's read (M188) for a section, in the same shape: newest first; one person's saves to the same settings under
| two minutes apart read as one change, from the first value to the last (`D167`); a Put back says which change it put
| back. Every entry can be put back. `can:update,form`, and a section of another form is not this form's. Through the
| real route, so the save that writes the history is the builder's own PATCH.
|
| ⚠️ Helpers are prefixed `sectionApi*`: Pest loads every test file into one process.
*/

beforeEach(function (): void {
    TenantContext::flush();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    (new RolePermissionSeeder)->run();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

/** @return array{tenant: Tenant, user: User, form: Form, section: FormSection} */
function sectionApiSetup(): array
{
    $tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'default_locale' => 'en']);
    $tenant->domains()->create(['domain' => 'acme']);
    $user = User::factory()->create(['name' => 'Ana Reyes']);
    enterTenant($tenant->id, $user->id);
    makeActiveMember($user, 'admin');
    $form = app(FormService::class)->create($tenant, $user, 'Household survey')->refresh();
    $section = app(FormBuilderService::class)->addSection($form)->refresh();

    return ['tenant' => $tenant, 'user' => $user, 'form' => $form, 'section' => $section];
}

/** The builder's PATCH, built from the section as the builder holds it, with these settings changed. */
function sectionApiSave(Form $form, FormSection $section, User $user, array $changes): TestResponse
{
    enterTenant($form->tenant_id, $user->id); // an HTTP request leaves no tenant context behind
    $row = app(BuilderPresenter::class)->section($section->refresh());

    return test()->actingAs($user)->withHeaders(builderHeaders($form->refresh()))
        ->patchJson("http://acme.meridian.test/forms/{$form->id}/sections/{$section->id}", [...$row, ...$changes]);
}

function sectionApiGet(Form $form, FormSection $section, User $user, string $query = ''): TestResponse
{
    return test()->actingAs($user)->getJson("http://acme.meridian.test/forms/{$form->id}/sections/{$section->id}/history{$query}");
}

it('lists the changes newest first, a typing burst as one change, each saved by the builder’s own request', function (): void {
    ['user' => $user, 'form' => $form, 'section' => $section] = sectionApiSetup();

    sectionApiSave($form, $section, $user, ['label' => 'Hou'])->assertOk();
    $this->travel(30)->seconds();
    sectionApiSave($form, $section, $user, ['label' => 'Household'])->assertOk();
    $this->travel(10)->seconds();
    sectionApiSave($form, $section, $user, ['description' => 'Everyone who sleeps here'])->assertOk(); // another setting
    $this->travel(3)->minutes();
    sectionApiSave($form, $section, $user, ['is_repeatable' => true])->assertOk(); // too long after: its own

    $data = sectionApiGet($form, $section, $user)->assertOk()->json('data');

    expect(array_column($data, 'kind'))->toBe(['edited', 'edited', 'edited'])
        ->and($data[0]['changes'])->toEqual([['setting' => 'is_repeatable', 'before' => false, 'after' => true]])
        ->and($data[1]['changes'])->toEqual([['setting' => 'description', 'before' => null, 'after' => 'Everyone who sleeps here']])
        ->and($data[2]['changes'])->toEqual([['setting' => 'label', 'before' => 'New section', 'after' => 'Household']])
        ->and($data[2]['by'])->toBe('Ana Reyes')
        ->and($data[2]['section_key'])->toBe($section->key)
        ->and($data[2]['from'])->not->toBe($data[2]['at'])
        ->and($data[2]['can_put_back'])->toBeTrue()
        ->and($data[2]['reason'])->toBeNull();
});

it('records a Put back sent with the save, and says which change it put back', function (): void {
    ['user' => $user, 'form' => $form, 'section' => $section] = sectionApiSetup();

    sectionApiSave($form, $section, $user, ['label' => 'Household'])->assertOk();
    $entry = sectionApiGet($form, $section, $user)->json('data.0');
    $this->travel(5)->minutes();
    sectionApiSave($form, $section, $user, ['label' => 'New section', 'put_back_of' => $entry['id']])->assertOk();

    $newest = sectionApiGet($form, $section, $user)->assertOk()->json('data.0');
    expect($newest['kind'])->toBe('put_back')
        ->and($newest['put_back_of_at'])->toBe($entry['at'])
        ->and($newest['changes'])->toEqual([['setting' => 'label', 'before' => 'Household', 'after' => 'New section']]);

    // Not an id at all: refused before the save, as any malformed setting is.
    sectionApiSave($form, $section, $user, ['label' => 'Home', 'put_back_of' => 'not-an-id'])->assertUnprocessable();
});

it('pages fifty changes at a time, older ones behind a cursor', function (): void {
    ['user' => $user, 'form' => $form, 'section' => $section] = sectionApiSetup();

    foreach (range(1, SectionHistoryPresenter::PAGE + 1) as $i) {
        sectionApiSave($form, $section, $user, ['label' => "Section {$i}"])->assertOk();
        $this->travel(3)->minutes(); // never merged
    }

    $first = sectionApiGet($form, $section, $user)->assertOk();
    expect($first->json('data'))->toHaveCount(SectionHistoryPresenter::PAGE)
        ->and($first->json('data.0.changes.0.after'))->toBe('Section 51')
        ->and($first->json('next'))->toBeString();

    $second = sectionApiGet($form, $section, $user, '?before='.$first->json('next'))->assertOk();
    expect($second->json('data'))->toHaveCount(1)
        ->and($second->json('data.0.changes.0.after'))->toBe('Section 1')
        ->and($second->json('next'))->toBeNull();
});

it('answers only for a section of this form, and only to someone who may edit it', function (): void {
    ['tenant' => $tenant, 'user' => $user, 'form' => $form, 'section' => $section] = sectionApiSetup();
    $elsewhere = app(FormService::class)->create($tenant, $user, 'Another form')->refresh();

    sectionApiGet($elsewhere, $section, $user)->assertNotFound();

    $viewer = User::factory()->create();
    enterTenant($tenant->id, $viewer->id);
    makeActiveMember($viewer, 'viewer');
    sectionApiGet($form, $section, $viewer)->assertForbidden();
});
