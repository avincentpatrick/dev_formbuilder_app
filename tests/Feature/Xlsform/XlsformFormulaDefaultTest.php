<?php

declare(strict_types=1);

use App\Enums\FieldType;
use App\Enums\FormVersionStatus;
use App\Models\FormField;
use App\Models\User;
use App\Services\Forms\PublishService;
use App\Services\Xlsform\Dto\RawWorkbook;
use App\Services\Xlsform\XlsformExporter;
use App\Services\Xlsform\XlsformImporter;
use App\Services\Xlsform\XlsformImportParser;
use App\Services\Xlsform\XlsformWorkbookWriter;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M273 (`R-ddbf337d`) — a formula Default value is worked out once, when the form opens (`D154`). ODK Collect
| recomputes a visible question's `calculation` whenever an answer changes, overwriting what the respondent typed, so
| the export writes a formula default to `default` — ODK's dynamic default, a setvalue at first load — and the import
| reads a `default` ODK would work out as a formula. A literal ODK would misread as one is written as `concat('…')`.
|--------------------------------------------------------------------------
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

/** A draft whose questions carry each kind of Default value. Returns [Form, FormVersion]. */
function formulaDefaultForm(User $owner): array
{
    $form = makeForm($owner, 'Formula Defaults');
    $version = makeDraftVersion($form);

    addFormField($version, $owner, 'age', FieldType::Integer, 0);
    addFormField($version, $owner, 'next_age', FieldType::Integer, 1, ['default_value' => '${age} + 1', 'default_value_is_expression' => true]);
    addFormField($version, $owner, 'visit', FieldType::Date, 2, ['default_value' => 'today()', 'default_value_is_expression' => true]);
    addFormField($version, $owner, 'five', FieldType::Integer, 3, ['default_value' => '5', 'default_value_is_expression' => true]);
    addFormField($version, $owner, 'word', FieldType::ShortText, 4, ['default_value' => "'abc'", 'default_value_is_expression' => true]);
    addFormField($version, $owner, 'days', FieldType::ShortText, 5, ['default_value' => 'Mon - Fri', 'default_value_is_expression' => false]);
    addFormField($version, $owner, 'greeting', FieldType::ShortText, 6, ['default_value' => 'hello', 'default_value_is_expression' => false]);
    addFormField($version, $owner, 'since', FieldType::Date, 7, ['default_value' => '2020-01-01', 'default_value_is_expression' => false]);

    return [$form, $version->refresh()];
}

/** The survey row named $name in an exported workbook. */
function formulaDefaultRow(array $sheets, string $name): array
{
    foreach ($sheets['survey']['rows'] as $row) {
        if (($row['name'] ?? null) === $name) {
            return $row;
        }
    }

    throw new RuntimeException("no survey row named {$name}");
}

it('exports a formula default to `default`, never to `calculation`, in a shape ODK works out', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');

    [$form, $version] = formulaDefaultForm($owner);
    $sheets = app(XlsformExporter::class)->build($form, $version);

    foreach (['next_age', 'visit', 'five', 'word', 'days', 'greeting', 'since'] as $name) {
        expect(formulaDefaultRow($sheets, $name)['calculation'] ?? '')->toBe('', "{$name} has no calculation");
    }

    expect(formulaDefaultRow($sheets, 'next_age')['default'])->toBe('${age} + 1')
        ->and(formulaDefaultRow($sheets, 'visit')['default'])->toBe('today()')
        ->and(formulaDefaultRow($sheets, 'five')['default'])->toBe('5')
        // A quoted string written as it is would be filled in by ODK with its quote marks.
        ->and(formulaDefaultRow($sheets, 'word')['default'])->toBe("concat('abc')")
        // A literal ODK would read as a formula (a spaced dash) goes as text it works out to the same words.
        ->and(formulaDefaultRow($sheets, 'days')['default'])->toBe("concat('Mon - Fri')")
        ->and(formulaDefaultRow($sheets, 'greeting')['default'])->toBe('hello')
        ->and(formulaDefaultRow($sheets, 'since')['default'])->toBe('2020-01-01');
});

it('imports a default ODK works out as a formula, and every other default as written', function (): void {
    $plan = app(XlsformImportParser::class)->parse(new RawWorkbook([
        'survey' => ['headers' => [], 'rows' => [
            ['type' => 'integer', 'name' => 'a', 'label' => 'A'],
            ['type' => 'date', 'name' => 'visit', 'label' => 'Visit', 'default' => 'today()'],
            ['type' => 'integer', 'name' => 'next', 'label' => 'Next', 'default' => '${a} + 1'],
            ['type' => 'date', 'name' => 'since', 'label' => 'Since', 'default' => '2020-01-01'],
            ['type' => 'text', 'name' => 'greeting', 'label' => 'Greeting', 'default' => 'hello'],
            ['type' => 'text', 'name' => 'aside', 'label' => 'Aside', 'default' => '(none)'],
            ['type' => 'select_one yn', 'name' => 'ok', 'label' => 'OK', 'default' => 'yes'],
            ['type' => 'text', 'name' => 'days', 'label' => 'Days', 'default' => "concat('Mon - Fri')"],
            // A workbook this app wrote before M273 carries a formula default in `calculation`.
            ['type' => 'text', 'name' => 'old', 'label' => 'Old', 'calculation' => 'concat("hi")'],
        ]],
        'choices' => ['headers' => [], 'rows' => [
            ['list_name' => 'yn', 'name' => 'yes', 'label' => 'Yes'],
            ['list_name' => 'yn', 'name' => 'no', 'label' => 'No'],
        ]],
        'settings' => ['headers' => [], 'rows' => []],
    ]));

    $read = [];
    foreach ($plan->fields as $field) {
        $read[$field->key] = [$field->defaultValue, $field->defaultValueIsExpression];
    }

    expect($read['visit'])->toBe(['today()', true])
        ->and($read['next'])->toBe(['${a} + 1', true])
        ->and($read['since'])->toBe(['2020-01-01', false])
        ->and($read['greeting'])->toBe(['hello', false])
        ->and($read['aside'])->toBe(['(none)', false])
        ->and($read['ok'])->toBe(['yes', false])
        ->and($read['days'])->toBe(['Mon - Fri', false])
        ->and($read['old'])->toBe(['concat("hi")', true]);
});

it('reads a formula default in ODK’s spelling and warns on a function this app does not have, as a calculation (M244)', function (): void {
    // At the merge point M273 took M244 (#580): a dynamic default goes through the parser's formula(), as `calculation` does.
    $plan = app(XlsformImportParser::class)->parse(new RawWorkbook([
        'survey' => ['headers' => [], 'rows' => [
            ['type' => 'select_multiple yn', 'name' => 'picks', 'label' => 'Picks'],
            ['type' => 'integer', 'name' => 'ticked', 'label' => 'Ticked', 'default' => 'count-selected(${picks})'],
            ['type' => 'text', 'name' => 'code', 'label' => 'Code', 'default' => "regex(\${picks}, 'y')"],
        ]],
        'choices' => ['headers' => [], 'rows' => [
            ['list_name' => 'yn', 'name' => 'yes', 'label' => 'Yes'],
            ['list_name' => 'yn', 'name' => 'no', 'label' => 'No'],
        ]],
        'settings' => ['headers' => [], 'rows' => []],
    ]));

    $read = [];
    foreach ($plan->fields as $field) {
        $read[$field->key] = [$field->defaultValue, $field->defaultValueIsExpression];
    }

    expect($read['ticked'])->toBe(['count(${picks})', true])
        ->and($read['code'])->toBe(["regex(\${picks}, 'y')", true])
        ->and(implode("\n", $plan->warnings))->toContain('The default of “code” uses “regex”, which this app does not have.')
        ->and(implode("\n", $plan->warnings))->not->toContain('“ticked”');
});

it('keeps each default and its kind through export, import and publish', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');

    [$source, $sourceVersion] = formulaDefaultForm($owner);
    $bytes = app(XlsformWorkbookWriter::class)->writeToString(app(XlsformExporter::class)->build($source, $sourceVersion));
    $path = tempnam(sys_get_temp_dir(), 'm273').'.xlsx';
    file_put_contents($path, $bytes);
    $upload = new UploadedFile($path, 'form.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

    $target = makeForm($owner, 'Target');
    $draft = makeDraftVersion($target);
    $target->forceFill(['draft_version_id' => $draft->id])->save();

    app(XlsformImporter::class)->import($target->refresh(), $upload, $owner);

    $fields = FormField::query()->where('form_version_id', $draft->id)->get()->keyBy('key');
    $kept = $fields->map(fn (FormField $field): array => [$field->default_value, $field->default_value_is_expression])->all();

    expect($kept['next_age'])->toBe(['${age} + 1', true])
        ->and($kept['visit'])->toBe(['today()', true])
        ->and($kept['days'])->toBe(['Mon - Fri', false])
        ->and($kept['greeting'])->toBe(['hello', false])
        ->and($kept['since'])->toBe(['2020-01-01', false])
        // A number works out to itself, so ODK and the import read it as written.
        ->and($kept['five'])->toBe(['5', false])
        // A constant string comes back as the formula ODK was given, which works out to the same words.
        ->and($kept['word'])->toBe(["concat('abc')", true]);

    $published = app(PublishService::class)->publish($target->refresh(), $owner);
    expect($published->status)->toBe(FormVersionStatus::Published);
});
