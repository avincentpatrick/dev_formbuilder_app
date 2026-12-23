<?php

declare(strict_types=1);

use App\Enums\FieldType;
use App\Enums\FormVersionStatus;
use App\Models\Form;
use App\Models\FormField;
use App\Models\FormFieldValidation;
use App\Models\FormSection;
use App\Models\FormVersion;
use App\Models\User;
use App\Services\Forms\KeyReferenceRewriter;
use App\Services\Forms\PublishService;
use App\Services\Xlsform\Dto\FieldSpec;
use App\Services\Xlsform\Dto\SectionSpec;
use App\Services\Xlsform\Dto\ValidationSpec;
use App\Services\Xlsform\XlsformImporter;
use App\Services\Xlsform\XlsformKeyRenames;
use App\Services\Xlsform\XlsformWorkbookWriter;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M282 (`R-c260bb0b`) — an imported form whose names had to change publishes as it is.
|--------------------------------------------------------------------------
| Before M282 the import renamed `Age` to `age` and left every `${Age}` behind, and both publish gates refused
| the dangling references. The second case pins the import's list of reference sites to the builder's
| (`KeyReferenceRewriter`), so a site added to one and not the other reddens here instead of drifting.
| Helpers are prefixed `renamedKey*`: Pest loads every test file into one process.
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

/** @param list<string> $headers */
function renamedKeyUpload(array $headers, array $surveyRows, array $choiceRows): UploadedFile
{
    $bytes = app(XlsformWorkbookWriter::class)->writeToString([
        'survey' => ['headers' => $headers, 'rows' => $surveyRows],
        'choices' => ['headers' => ['list_name', 'name', 'label'], 'rows' => $choiceRows],
        'settings' => ['headers' => ['form_title'], 'rows' => [['form_title' => 'Renamed']]],
    ]);
    $path = tempnam(sys_get_temp_dir(), 'm282').'.xlsx';
    file_put_contents($path, $bytes);

    return new UploadedFile($path, 'form.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
}

/** @return array{0: User, 1: Form, 2: FormVersion} */
function renamedKeyTarget(): array
{
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');

    $form = makeForm($owner, 'Renamed Target');
    $draft = makeDraftVersion($form);
    $form->forceFill(['draft_version_id' => $draft->id])->save();

    return [$owner, $form->refresh(), $draft];
}

it('imports a workbook whose names had to change, and publishes it without a reference fixed by hand', function (): void {
    [$owner, $form, $draft] = renamedKeyTarget();

    $upload = renamedKeyUpload(
        ['type', 'name', 'label', 'hint', 'relevant', 'constraint', 'calculation'],
        [
            ['type' => 'integer', 'name' => 'Age', 'label' => 'Age'],
            ['type' => 'select_one yn', 'name' => 'Has-Phone', 'label' => 'Has a phone?'],
            ['type' => 'begin group', 'name' => 'Contact Info', 'label' => 'Contact at ${Age}', 'relevant' => "\${Has-Phone} = 'yes'"],
            ['type' => 'text', 'name' => 'Phone.Number', 'label' => 'Phone at age ${Age}', 'hint' => 'Asked as ${Has-Phone}', 'relevant' => '${Age} >= 18'],
            ['type' => 'end group', 'name' => 'Contact Info'],
            ['type' => 'integer', 'name' => 'Years-Here', 'label' => 'Years here', 'constraint' => '. <= ${Age}'],
            ['type' => 'calculate', 'name' => 'Months', 'label' => 'Months', 'calculation' => '${Age} * 12'],
            ['type' => 'integer', 'name' => 'Next-Age', 'label' => 'Next year', 'calculation' => '${Age} + 1'],
        ],
        [
            ['list_name' => 'yn', 'name' => 'yes', 'label' => 'Yes'],
            ['list_name' => 'yn', 'name' => 'no', 'label' => 'No'],
        ],
    );

    $result = app(XlsformImporter::class)->import($form, $upload, $owner);

    $fields = FormField::query()->where('form_version_id', $draft->id)->get()->keyBy('key');
    $section = FormSection::query()->where('form_version_id', $draft->id)->sole();

    expect($section->key)->toBe('contact_info')
        ->and($section->label)->toBe('Contact at ${age}')
        ->and($section->relevant_expression)->toBe("\${has_phone} = 'yes'")
        ->and($fields['phone_number']->label)->toBe('Phone at age ${age}')
        ->and($fields['phone_number']->hint)->toBe('Asked as ${has_phone}')
        ->and($fields['phone_number']->relevant_expression)->toBe('${age} >= 18')
        ->and($fields['months']->config['calculated_formula'])->toBe('${age} * 12')
        ->and($fields['months']->field_type)->toBe(FieldType::Calculated)
        ->and($fields['next_age']->default_value)->toBe('${age} + 1')
        ->and(FormFieldValidation::query()->where('form_field_id', $fields['years_here']->id)->sole()->expression)->toBe('. <= ${age}');

    expect($result->warnings)
        ->toContain('The field name “Age” is not a valid key; imported as “age”, and its 6 references were changed to match.')
        ->toContain('The field name “Has-Phone” is not a valid key; imported as “has_phone”, and its 2 references were changed to match.');

    // The row's whole point: both publish gates accept the imported draft as it stands.
    $published = app(PublishService::class)->publish($form->refresh(), $owner);
    expect($published->status)->toBe(FormVersionStatus::Published);
});

/**
 * Point every public text property of `$spec` that is also a column of its table at `old` — text `${old}`,
 * translations `{fil: ${old}}`, anything in `$extra` as given — and the same columns of `$model`.
 *
 * @param  list<string>  $columns
 * @param  array<string, mixed>  $extra  column ⇒ value, for a flag or a config the reflection cannot guess
 * @return array<string, mixed> column ⇒ the value set
 */
function renamedKeySeed(object $spec, Model $model, array $columns, array $extra = []): array
{
    $seeded = [];
    foreach ((new ReflectionClass($spec))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
        $column = Str::snake($property->getName());
        $type = $property->getType();
        if (! in_array($column, $columns, true) || ! $type instanceof ReflectionNamedType) {
            continue;
        }

        $value = match (true) {
            array_key_exists($column, $extra) => $extra[$column],
            $type->getName() === 'string' => '${old}',
            $type->getName() === 'array' && str_ends_with($column, '_translations') => ['fil' => '${old}'],
            default => null,
        };
        if ($value !== null) {
            $property->setValue($spec, $value);
            $seeded[$column] = $value;
        }
    }
    $model->forceFill($seeded);

    return $seeded;
}

/**
 * The seeded columns whose value `$read` now gives differently, sorted.
 *
 * @param  array<string, mixed>  $seeded
 * @return list<string>
 */
function renamedKeyChanged(array $seeded, callable $read): array
{
    $changed = array_keys(array_filter(
        $seeded,
        static fn (mixed $before, string $column): bool => $read($column) != $before,
        ARRAY_FILTER_USE_BOTH,
    ));
    sort($changed);

    return $changed;
}

it('rewrites on a parsed form exactly the columns the builder rewrites on a stored one', function (): void {
    $map = ['old' => 'new'];
    $carrier = new XlsformKeyRenames;
    $builder = app(KeyReferenceRewriter::class);

    // A question. The flag and the config are given: an expression default is rewritten only as an expression,
    // and `calculated_formula` is the config site the import carries (`other_specify_key` is relinked by the
    // parser itself once the keys are final, so it is left out of both). The row has the spec's type: a held
    // change (#597) has the builder read a grid's own rules by type, and an import never makes a grid.
    $field = new FieldSpec(key: 'q', fieldType: FieldType::ShortText);
    $fieldRow = (new FormField)->forceFill(['field_type' => $field->fieldType]);
    $seeded = renamedKeySeed($field, $fieldRow, Schema::getColumnListing('form_fields'), [
        'default_value_is_expression' => true,
        'config' => ['calculated_formula' => '${old}'],
    ]);

    $carrier->carry([], [$field], $map);
    $builder->field($fieldRow, $map);

    $byImport = renamedKeyChanged($seeded, fn (string $column): mixed => $field->{Str::camel($column)});
    expect($byImport)->toBe(renamedKeyChanged($seeded, fn (string $column): mixed => $fieldRow->{$column}))
        ->and($byImport)->toContain('relevant_expression', 'default_value', 'label', 'hint', 'placeholder', 'config', 'label_translations', 'hint_translations');

    // A section.
    $section = new SectionSpec(key: 's');
    $sectionRow = new FormSection;
    $seeded = renamedKeySeed($section, $sectionRow, Schema::getColumnListing('form_sections'));

    $carrier->carry([$section], [], $map);
    $builder->section($sectionRow, $map);

    $byImport = renamedKeyChanged($seeded, fn (string $column): mixed => $section->{Str::camel($column)});
    expect($byImport)->toBe(renamedKeyChanged($seeded, fn (string $column): mixed => $sectionRow->{$column}))
        ->and($byImport)->toContain('relevant_expression', 'label', 'description', 'label_translations', 'description_translations');

    // A validation row. Its properties are read-only, so it is built with every text one naming `old`.
    $columns = Schema::getColumnListing('form_field_validations');
    $arguments = [];
    $seeded = [];
    foreach ((new ReflectionClass(ValidationSpec::class))->getConstructor()?->getParameters() ?? [] as $parameter) {
        $column = Str::snake($parameter->getName());
        $type = $parameter->getType();
        if (! in_array($column, $columns, true) || ! $type instanceof ReflectionNamedType || ! in_array($type->getName(), ['string', 'array'], true)) {
            continue;
        }
        $arguments[$parameter->getName()] = $seeded[$column] = $type->getName() === 'string' ? '${old}' : ['fil' => '${old}'];
    }
    $holder = new FieldSpec(key: 'v', fieldType: FieldType::ShortText, validations: [new ValidationSpec(...$arguments)]);
    $ruleRow = (new FormFieldValidation)->forceFill($seeded);

    $carrier->carry([], [$holder], $map);
    $builder->validation($ruleRow, $map);

    $byImport = renamedKeyChanged($seeded, fn (string $column): mixed => $holder->validations[0]->{Str::camel($column)});
    expect($byImport)->toBe(renamedKeyChanged($seeded, fn (string $column): mixed => $ruleRow->{$column}))
        ->and($byImport)->toBe(['expression']);
});
