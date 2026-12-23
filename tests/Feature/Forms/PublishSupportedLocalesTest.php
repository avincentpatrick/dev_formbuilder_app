<?php

declare(strict_types=1);

use App\Enums\FieldType;
use App\Models\Form;
use App\Models\User;
use App\Services\Forms\FormService;
use App\Services\Forms\PublishService;
use App\Services\Xlsform\XlsformImporter;
use App\Services\Xlsform\XlsformWorkbookWriter;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M296 (`R-21e88dd1`, `D249` A) — Publish sets a form's languages from the version it publishes.
|--------------------------------------------------------------------------
| Nothing wrote `forms.supported_locales`, so an XLSForm's translations reached the questions and never the
| respondent's language menu: the guest form offered the default language alone. The user chose "on Publish"
| (2026-12-21): the list is the default plus every language the published version has text in
| (`LocaleVariant::languagesIn()`, the rule print already reads), so the menu offers only what a respondent
| can actually read, and a later version without a language takes it back out. A form already live picks
| its languages up at its next Publish; nothing fills them in by hand.
|
| Helpers are prefixed `publishLocales*`: Pest loads every test file into one process.
*/

beforeEach(function (): void {
    TenantContext::flush();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    (new RolePermissionSeeder)->run();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->tenant = guestTenant();
    $this->owner = User::factory()->create();
    enterTenant($this->tenant->id, $this->owner->id);
    makeActiveMember($this->owner, 'admin');
});

afterEach(function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

/** A two-question workbook in English, with Filipino beside it when asked: Kobo's `label::Name (code)` columns. */
function publishLocalesWorkbook(bool $withFilipino): UploadedFile
{
    $labels = ['label::English (en)', ...($withFilipino ? ['label::Filipino (fil)'] : [])];
    $text = static fn (string $en, string $fil): array => ['label::English (en)' => $en, ...($withFilipino ? ['label::Filipino (fil)' => $fil] : [])];

    $bytes = app(XlsformWorkbookWriter::class)->writeToString([
        'survey' => ['headers' => ['type', 'name', ...$labels], 'rows' => [
            ['type' => 'text', 'name' => 'full_name', ...$text('Full name', 'Buong pangalan')],
            ['type' => 'select_one yn', 'name' => 'consent', ...$text('Do you agree?', 'Pumapayag ka ba?')],
        ]],
        'choices' => ['headers' => ['list_name', 'name', ...$labels], 'rows' => [
            ['list_name' => 'yn', 'name' => 'yes', ...$text('Yes', 'Oo')],
            ['list_name' => 'yn', 'name' => 'no', ...$text('No', 'Hindi')],
        ]],
        'settings' => ['headers' => ['form_title', 'default_language'], 'rows' => [['form_title' => 'Household', 'default_language' => 'English (en)']]],
    ]);
    $path = tempnam(sys_get_temp_dir(), 'm296').'.xlsx';
    file_put_contents($path, $bytes);

    return new UploadedFile($path, 'form.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
}

/** Import a workbook into the form's draft and publish it, as the builder's Import and Publish buttons do. */
function publishLocalesImportAndPublish(Form $form, User $owner, bool $withFilipino): Form
{
    test()->withHeaders(builderHeaders($form));
    app(XlsformImporter::class)->import($form->refresh(), publishLocalesWorkbook($withFilipino), $owner);
    app(PublishService::class)->publish($form->refresh(), $owner);

    return $form->refresh();
}

/** The languages the guest form's menu offers, read the way the runtime reads them. */
function publishLocalesGuestMenu(Form $form): array
{
    $form->update(['public_slug' => 'household', 'allow_guest_submissions' => true]);

    return test()->getJson('http://acme.meridian.test/api/v1/public/f/'.shareTokenFor($form->refresh()))
        ->assertOk()
        ->json('data.form.supported_locales');
}

it('offers an imported translation in the guest language menu once the form is published', function (): void {
    $form = app(FormService::class)->create($this->tenant, $this->owner, 'Household');

    $form = publishLocalesImportAndPublish($form, $this->owner, withFilipino: true);

    expect($form->supported_locales)->toBe(['en', 'fil'])
        ->and(publishLocalesGuestMenu($form))->toBe(['en', 'fil']);
});

it('takes a language back out when the next published version has no text in it', function (): void {
    $form = app(FormService::class)->create($this->tenant, $this->owner, 'Household');
    $form = publishLocalesImportAndPublish($form, $this->owner, withFilipino: true);
    expect($form->supported_locales)->toBe(['en', 'fil']);

    $form = publishLocalesImportAndPublish($form, $this->owner, withFilipino: false);

    expect($form->supported_locales)->toBe(['en'])
        ->and(publishLocalesGuestMenu($form))->toBe(['en']);
});

it('lists only the languages the published text is in, whatever the column said before', function (): void {
    // A seeded or older list naming a language the version has no text in would offer respondents an empty choice.
    $form = app(FormService::class)->create($this->tenant, $this->owner, 'Household');
    addFormField($form->draftVersion, $this->owner, 'full_name', FieldType::ShortText, 0, [
        'label_translations' => ['es' => 'Nombre completo', 'fr' => ''],
    ]);
    $form->refresh()->forceFill(['supported_locales' => ['en', 'fil']])->save();

    app(PublishService::class)->publish($form->refresh(), $this->owner);

    // `fr` is blank, so it is no translation at all (`LocaleVariant::from()`); `fil` has no text anywhere.
    expect($form->refresh()->supported_locales)->toBe(['en', 'es']);
});

it('puts the form\'s own default language first when it is not English', function (): void {
    $form = app(FormService::class)->create($this->tenant, $this->owner, 'Sambahayan');
    $form->forceFill(['default_locale' => 'fil'])->save();
    addFormField($form->refresh()->draftVersion, $this->owner, 'full_name', FieldType::ShortText, 0, [
        'label_translations' => ['en' => 'Full name', 'ceb' => 'Tibuok ngalan'],
    ]);

    app(PublishService::class)->publish($form->refresh(), $this->owner);

    expect($form->refresh()->supported_locales)->toBe(['fil', 'ceb', 'en']);
});
