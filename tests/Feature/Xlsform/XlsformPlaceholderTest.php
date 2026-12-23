<?php

declare(strict_types=1);

use App\Enums\FieldType;
use App\Enums\FormVersionStatus;
use App\Exceptions\Xlsform\XlsformImportException;
use App\Models\Form;
use App\Models\FormField;
use App\Models\User;
use App\Services\Forms\PublishService;
use App\Services\Xlsform\XlsformExporter;
use App\Services\Xlsform\XlsformImporter;
use App\Services\Xlsform\XlsformWorkbookWriter;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M292 (`R-af7bd1e0`, `xlsform-placeholder`) — a question's placeholder through XLSForm (docs/xlsform-interop-spec.md §2).
|--------------------------------------------------------------------------
| ODK and Kobo have no placeholder, and pyxform 5.0.0 passes a bare `placeholder` survey column over without a warning
| (measured on a workbook with a text, a minimal select_one and an integer piping `${q1}`). So the export writes one, only
| when a question that shows a placeholder has one, and the import reads it back: plain text, at most the 255 characters the
| builder saves, in the form's own language only, and only on a type that shows one (`FieldType::takesPlaceholder()`).
|
| ⚠️ Helpers are prefixed `placeholder*`: Pest loads every test file into one process.
*/

beforeEach(function (): void {
    TenantContext::flush();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    (new RolePermissionSeeder)->run();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $tenant = inboxTenant();
    $this->owner = User::factory()->create();
    enterTenant($tenant->id, $this->owner->id);
    makeActiveMember($this->owner, 'owner');
});

afterEach(function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

/** @param  array<string, array{headers: list<string>, rows: list<array<string, mixed>>}>  $sheets */
function placeholderUpload(array $sheets): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'm292').'.xlsx';
    file_put_contents($path, app(XlsformWorkbookWriter::class)->writeToString($sheets));

    return new UploadedFile($path, 'form.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
}

/**
 * Import sheets into a fresh form, and return its draft's questions by key, the import's warnings and the form.
 *
 * @param  array<string, array{headers: list<string>, rows: list<array<string, mixed>>}>  $sheets
 * @return array{0: Collection<string, FormField>, 1: list<string>, 2: Form}
 */
function placeholderImport(User $owner, array $sheets): array
{
    $form = makeForm($owner, 'Target');
    $draft = makeDraftVersion($form);
    $form->forceFill(['draft_version_id' => $draft->id])->save();

    $result = app(XlsformImporter::class)->import($form->refresh(), placeholderUpload($sheets), $owner);

    return [FormField::query()->where('form_version_id', $draft->id)->get()->keyBy('key'), $result->warnings, $form->refresh()];
}

/**
 * A workbook of the given survey rows, with one yes/no list for its choice questions.
 *
 * @param  list<string>  $headers
 * @param  list<array<string, string>>  $rows
 * @return array<string, array{headers: list<string>, rows: list<array<string, mixed>>}>
 */
function placeholderSheets(array $headers, array $rows): array
{
    return [
        'survey' => ['headers' => $headers, 'rows' => $rows],
        'choices' => ['headers' => ['list_name', 'name', 'label'], 'rows' => [
            ['list_name' => 'yn', 'name' => 'yes', 'label' => 'Yes'],
            ['list_name' => 'yn', 'name' => 'no', 'label' => 'No'],
        ]],
        'settings' => ['headers' => ['form_title'], 'rows' => [['form_title' => 'Placeholders']]],
    ];
}

/** @return list<array{value: string, label: string}> */
function placeholderOptions(): array
{
    return [['value' => 'yes', 'label' => 'Yes'], ['value' => 'no', 'label' => 'No']];
}

it('round-trips each placeholder a question shows, after the hints, and the import publishes', function (): void {
    $form = makeForm($this->owner, 'Placeholders');
    $v = makeDraftVersion($form);
    addFormField($v, $this->owner, 'name', FieldType::ShortText, 0, ['placeholder' => 'e.g. Ana', 'hint' => 'As on the ID']);
    addFormField($v, $this->owner, 'notes', FieldType::LongText, 1, ['placeholder' => 'About ${name}']);
    addFormField($v, $this->owner, 'mail', FieldType::Email, 2, ['placeholder' => 'you@example.com']);
    addFormField($v, $this->owner, 'count', FieldType::Integer, 3, ['placeholder' => 'e.g. 4']);
    addFormField($v, $this->owner, 'sex', FieldType::Dropdown, 4, ['placeholder' => 'Choose one', 'config' => ['options' => placeholderOptions()]]);
    // Stored but never shown (round buttons, the browser's date box): not exported.
    addFormField($v, $this->owner, 'agree', FieldType::SingleSelect, 5, ['placeholder' => 'Never shown', 'config' => ['options' => placeholderOptions()]]);
    addFormField($v, $this->owner, 'seen', FieldType::Date, 6, ['placeholder' => 'Never shown either']);
    addFormField($v, $this->owner, 'plain', FieldType::ShortText, 7);

    $sheets = app(XlsformExporter::class)->build($form, $v->refresh());
    $headers = $sheets['survey']['headers'];
    $written = collect($sheets['survey']['rows'])->keyBy('name');

    expect(array_search('placeholder', $headers, true))->toBe(array_search('hint', $headers, true) + 1)
        ->and($written['name']['placeholder'])->toBe('e.g. Ana')
        ->and($written['notes']['placeholder'])->toBe('About ${name}')
        ->and($written['sex']['placeholder'])->toBe('Choose one')
        ->and($written['agree'])->not->toHaveKey('placeholder')
        ->and($written['seen'])->not->toHaveKey('placeholder')
        ->and($written['plain'])->not->toHaveKey('placeholder');

    [$fields, $warnings, $target] = placeholderImport($this->owner, $sheets);

    expect($warnings)->toBe([])
        ->and($fields->map(fn (FormField $field): ?string => $field->placeholder)->all())->toBe([
            'name' => 'e.g. Ana', 'notes' => 'About ${name}', 'mail' => 'you@example.com', 'count' => 'e.g. 4',
            'sex' => 'Choose one', 'agree' => null, 'seen' => null, 'plain' => null,
        ])
        ->and($fields['sex']->field_type)->toBe(FieldType::Dropdown);

    expect(app(PublishService::class)->publish($target, $this->owner)->status)->toBe(FormVersionStatus::Published);
});

it('opens no placeholder column when no question that shows one has one', function (): void {
    $form = makeForm($this->owner, 'None');
    $v = makeDraftVersion($form);
    addFormField($v, $this->owner, 'name', FieldType::ShortText, 0);
    addFormField($v, $this->owner, 'agree', FieldType::SingleSelect, 1, ['placeholder' => 'Never shown', 'config' => ['options' => placeholderOptions()]]);

    expect(app(XlsformExporter::class)->build($form, $v->refresh())['survey']['headers'])->not->toContain('placeholder');
});

it('drops a placeholder on a type that shows none, and in any other language, saying so', function (): void {
    [$fields, $warnings] = placeholderImport($this->owner, placeholderSheets(
        ['type', 'name', 'label', 'appearance', 'placeholder', 'placeholder::Filipino (fil)'],
        [
            ['type' => 'text', 'name' => 'phone', 'label' => 'Phone', 'appearance' => '', 'placeholder' => '09XX XXX XXXX', 'placeholder::Filipino (fil)' => 'Halimbawa'],
            ['type' => 'select_one yn', 'name' => 'sex', 'label' => 'Sex', 'appearance' => 'minimal', 'placeholder' => 'Choose one', 'placeholder::Filipino (fil)' => ''],
            // Dropped before it is measured, so a long one cannot refuse the file.
            ['type' => 'select_one yn', 'name' => 'agree', 'label' => 'Agree?', 'appearance' => '', 'placeholder' => str_repeat('p', 300), 'placeholder::Filipino (fil)' => ''],
        ],
    ));

    expect($fields['phone']->placeholder)->toBe('09XX XXX XXXX')
        ->and($fields['sex']->placeholder)->toBe('Choose one')
        ->and($fields['agree']->placeholder)->toBeNull()
        ->and($warnings)->toBe([
            'The placeholder of “phone” in other languages was not imported: this app shows a placeholder in the form\'s own language only.',
            'The placeholder of “agree” was not imported: a Single choice question shows none.',
        ]);
});

it('refuses a placeholder longer than the builder saves, naming the cell, and takes its formatting out', function (): void {
    expect(fn () => placeholderImport($this->owner, placeholderSheets(
        ['type', 'name', 'label', 'placeholder'],
        [['type' => 'text', 'name' => 'phone', 'label' => 'Phone', 'placeholder' => str_repeat('p', 256)]],
    )))->toThrow(XlsformImportException::class, 'survey row 2, placeholder (256 of 255 characters)');

    [$fields, $warnings] = placeholderImport($this->owner, placeholderSheets(
        ['type', 'name', 'label', 'placeholder'],
        [['type' => 'text', 'name' => 'phone', 'label' => 'Phone', 'placeholder' => '**09XX** XXX XXXX']],
    ));

    expect($fields['phone']->placeholder)->toBe('09XX XXX XXXX')
        ->and($warnings)->toBe(['Row 2: the placeholder of “phone” had formatting, which was removed; it is plain text in this app.']);
});
