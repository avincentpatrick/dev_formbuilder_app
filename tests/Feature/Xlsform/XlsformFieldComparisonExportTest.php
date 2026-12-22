<?php

declare(strict_types=1);

use App\Enums\FieldType;
use App\Models\Form;
use App\Models\FormField;
use App\Models\FormFieldValidation;
use App\Models\FormVersion;
use App\Models\User;
use App\Services\Expressions\EvaluationContext;
use App\Services\Expressions\ExpressionEvaluator;
use App\Services\Forms\PublishService;
use App\Services\Validation\StructuredRuleEvaluator;
use App\Services\Xlsform\XlsformExporter;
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
| M270 (`R-95dffd45`) — a comparison with another question travels to ODK with its blank-answer behaviour.
|--------------------------------------------------------------------------
| Here a "greater than / less than / at least / at most another question" rule lets the answer through while the
| other question is blank (`StructuredRuleEvaluator::passesFieldComparison()`). ODK reads a blank as '' and an
| ordered comparison with it as false, so `. > ${start}` refused every answer there. The export now writes
| `(${start} = '' or . > ${start})` — bracketed, because the export joins a question's rules with `and`, which
| binds tighter than `or`.
|
| Helpers are prefixed `fieldComparisonExport*`: Pest loads every test file into one process, and the export
| test's own `surveyRow()` lives in that file, so this one cannot lean on it when run alone.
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

/** The survey row the exporter wrote for one key. */
function fieldComparisonExportRow(array $sheets, string $key): array
{
    foreach ($sheets['survey']['rows'] as $row) {
        if (($row['name'] ?? null) === $key) {
            return $row;
        }
    }

    throw new RuntimeException("the export wrote no survey row named {$key}");
}

/** An owner signed in to a fresh workspace. */
function fieldComparisonExportOwner(): User
{
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');

    return $owner;
}

/** One structured rule on a question. */
function fieldComparisonExportRule(FormVersion $version, FormField $field, string $type, ?FormField $related = null, ?string $value = null, int $sequence = 0): FormFieldValidation
{
    return FormFieldValidation::create([
        'form_version_id' => $version->id, 'form_field_id' => $field->id, 'rule_type' => $type,
        'related_form_field_id' => $related?->id, 'rule_value' => $value, 'error_message' => 'Out of range', 'sequence' => $sequence,
    ]);
}

/**
 * A draft with `start` and `after` (Integer): `after` must be at least 0 and greater than `start`.
 *
 * @return array{0: Form, 1: FormVersion, 2: FormField, 3: FormField}
 */
function fieldComparisonExportDraft(User $owner): array
{
    $form = makeForm($owner, 'Comparisons');
    $version = makeDraftVersion($form);
    $form->forceFill(['draft_version_id' => $version->id])->save();
    $start = addFormField($version, $owner, 'start', FieldType::Integer, 0);
    $after = addFormField($version, $owner, 'after', FieldType::Integer, 1);
    fieldComparisonExportRule($version, $after, 'min_value', value: '0', sequence: 0);
    fieldComparisonExportRule($version, $after, 'greater_than_field', related: $start, sequence: 1);

    return [$form->refresh(), $version->refresh(), $start, $after];
}

/**
 * Whether this app accepts `$answer` for `after` while `start` holds `$start`: every rule of `after`, as a
 * submission checks it.
 */
function fieldComparisonExportPlatformPasses(FormField $after, array $keysById, mixed $start, mixed $answer): bool
{
    $context = new EvaluationContext(['start' => $start, 'after' => $answer], $answer);

    foreach (FormFieldValidation::query()->where('form_field_id', $after->id)->orderBy('sequence')->get() as $row) {
        if (! app(StructuredRuleEvaluator::class)->passesConstraint($row, 'after', $answer, $context, $keysById)) {
            return false;
        }
    }

    return true;
}

/**
 * start blank (both spellings), answered, or answered below the minimum, against an answer below the minimum,
 * between, and above. The last start is the one that tells a bracketed guard from an unbracketed one when read
 * two-valued: `(. >= 0 and ${start} = '') or . > ${start}` lets -1 through while start is -5.
 */
function fieldComparisonExportCases(): array
{
    $cases = [];
    foreach (['blank' => null, 'empty text' => '', 'five' => 5, 'minus five' => -5] as $startName => $start) {
        foreach ([-1, 3, 7] as $answer) {
            $cases[] = ["start {$startName}, answer {$answer}", $start, $answer];
        }
    }

    return $cases;
}

it('writes all four comparisons with another question so a blank other question lets the answer through', function (): void {
    $owner = fieldComparisonExportOwner();
    $form = makeForm($owner, 'Comparisons');
    $version = makeDraftVersion($form);
    $start = addFormField($version, $owner, 'start', FieldType::Integer, 0);

    $cases = [
        'after' => ['greater_than_field', "(\${start} = '' or . > \${start})"],
        'before' => ['less_than_field', "(\${start} = '' or . < \${start})"],
        'from' => ['at_least_field', "(\${start} = '' or . >= \${start})"],
        'upto' => ['at_most_field', "(\${start} = '' or . <= \${start})"],
    ];

    $sequence = 1;
    foreach ($cases as $key => [$rule]) {
        fieldComparisonExportRule($version, addFormField($version, $owner, $key, FieldType::Integer, $sequence++), $rule, related: $start);
    }

    $sheets = app(XlsformExporter::class)->build($form, $version->refresh());

    foreach ($cases as $key => [$rule, $constraint]) {
        expect(fieldComparisonExportRow($sheets, $key)['constraint'] ?? null)->toBe($constraint, $rule);
    }

    // A rule that compares with a number is left as it was: only the other question can be blank.
    expect(fieldComparisonExportRow($sheets, 'start')['constraint'] ?? '')->toBe('');
});

it('brackets the guard, so a Minimum value beside it still refuses while the other question is blank', function (): void {
    $owner = fieldComparisonExportOwner();
    [$form, $version] = fieldComparisonExportDraft($owner);

    $sheets = app(XlsformExporter::class)->build($form, $version);

    // Unbracketed, `. >= 0 and ${start} = '' or . > ${start}` reads as `(. >= 0 and ${start} = '') or . > ${start}`.
    expect(fieldComparisonExportRow($sheets, 'after')['constraint'])->toBe(". >= 0 and (\${start} = '' or . > \${start})");
});

it('means in ODK what the rules mean here: the export read two-valued agrees with every verdict this app gives', function (string $case, mixed $start, int $answer): void {
    $owner = fieldComparisonExportOwner();
    [$form, $version, $startField, $after] = fieldComparisonExportDraft($owner);
    $keysById = [$startField->id => 'start', $after->id => 'after'];

    $exported = fieldComparisonExportRow(app(XlsformExporter::class)->build($form, $version), 'after')['constraint'];

    // ODK's reading: a blank compares false, `= ''` is true of a blank — `evaluateBoolean()`, two-valued.
    $odk = app(ExpressionEvaluator::class)->evaluateBoolean($exported, new EvaluationContext(['start' => $start, 'after' => $answer], $answer));

    expect($odk)->toBe(fieldComparisonExportPlatformPasses($after, $keysById, $start, $answer), $case);
})->with(fieldComparisonExportCases());

it('lets the guarded comparison choose: refusals and passes on both sides of a blank other question', function (): void {
    // Anti-vacuity for the case above: the grid holds a refusal and a pass with `start` blank and with it answered,
    // so agreement there is not agreement on one constant verdict.
    $owner = fieldComparisonExportOwner();
    [, , $startField, $after] = fieldComparisonExportDraft($owner);
    $keysById = [$startField->id => 'start', $after->id => 'after'];

    expect(fieldComparisonExportPlatformPasses($after, $keysById, null, -1))->toBeFalse()
        ->and(fieldComparisonExportPlatformPasses($after, $keysById, null, 3))->toBeTrue()
        ->and(fieldComparisonExportPlatformPasses($after, $keysById, 5, 3))->toBeFalse()
        ->and(fieldComparisonExportPlatformPasses($after, $keysById, 5, 7))->toBeTrue()
        ->and(fieldComparisonExportPlatformPasses($after, $keysById, -5, -1))->toBeFalse();
});

it('comes back from its own export as one expression rule that publishes and gives the same verdicts', function (): void {
    $owner = fieldComparisonExportOwner();
    [$source, $version, $startField, $after] = fieldComparisonExportDraft($owner);
    $keysById = [$startField->id => 'start', $after->id => 'after'];

    $sheets = app(XlsformExporter::class)->build($source, $version);
    $bytes = app(XlsformWorkbookWriter::class)->writeToString($sheets);
    $path = tempnam(sys_get_temp_dir(), 'fce').'.xlsx';
    file_put_contents($path, $bytes);

    $target = makeForm($owner, 'Target');
    $draft = makeDraftVersion($target);
    $target->forceFill(['draft_version_id' => $draft->id])->save();
    test()->withHeaders(builderHeaders($target->refresh()));
    app(XlsformImporter::class)->import($target, new UploadedFile($path, 'form.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true), $owner);

    $imported = FormField::query()->where('form_version_id', $draft->id)->where('key', 'after')->firstOrFail();
    $rows = FormFieldValidation::query()->where('form_field_id', $imported->id)->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->expression)->toBe(". >= 0 and (\${start} = '' or . > \${start})");

    app(PublishService::class)->publish($target->refresh(), $owner);

    // This app's own reading of the imported rule (three-valued, `evaluateConstraint()`) keeps every verdict.
    foreach (fieldComparisonExportCases() as [$case, $start, $answer]) {
        $context = new EvaluationContext(['start' => $start, 'after' => $answer], $answer);

        expect(app(ExpressionEvaluator::class)->evaluateConstraint($rows->first()->expression, $context))
            ->toBe(fieldComparisonExportPlatformPasses($after, $keysById, $start, $answer), $case);
    }
});
