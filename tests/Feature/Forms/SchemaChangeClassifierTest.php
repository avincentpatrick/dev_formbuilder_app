<?php

declare(strict_types=1);

use App\Enums\FieldType;
use App\Enums\RequiredMode;
use App\Models\FormField;
use App\Models\FormFieldValidation;
use App\Models\FormVersion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Forms\SchemaChangeClassifier;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    TenantContext::flush();
    $this->tenant = Tenant::create(['name' => 'Alpha', 'slug' => 'alpha', 'default_locale' => 'en']);
    $this->user = User::factory()->create();
    enterTenant($this->tenant->id, $this->user->id);
    $this->classifier = new SchemaChangeClassifier;
    $this->form = makeForm($this->user);
});

it('classifies a first publish as the initial version', function (): void {
    $draft = makeDraftVersion($this->form, 1);
    addFormField($draft, $this->user, 'name');

    $result = $this->classifier->classify($draft->refresh(), null);

    expect($result->isFirstPublish)->toBeTrue()
        ->and($result->hasBreakingChanges())->toBeFalse()
        ->and($result->changeSummary())->toBe('Initial version.');
});

it('detects added, removed, and breaking field changes by key', function (): void {
    // Prior version: name, age (integer), email.
    $prev = makeDraftVersion($this->form, 1);
    addFormField($prev, $this->user, 'name');
    addFormField($prev, $this->user, 'age', FieldType::Integer);
    addFormField($prev, $this->user, 'email', FieldType::Email);

    // New draft: name (unchanged), age now short_text (BREAKING), email removed, phone added.
    $draft = makeDraftVersion($this->form, 2);
    addFormField($draft, $this->user, 'name');
    addFormField($draft, $this->user, 'age', FieldType::ShortText);
    addFormField($draft, $this->user, 'phone', FieldType::Phone);

    $result = $this->classifier->classify($draft->refresh(), $prev->refresh());

    expect($result->addedFieldKeys)->toBe(['phone'])
        ->and($result->removedFieldKeys)->toBe(['email'])
        ->and($result->hasBreakingChanges())->toBeTrue()
        ->and($result->breakingChanges)->toHaveCount(1)
        ->and($result->breakingChanges[0]['key'])->toBe('age');

    $summary = $result->changeSummary();
    expect($summary)->toContain('Added field: phone')
        ->and($summary)->toContain('Removed field: email')
        ->and($summary)->toContain('Changed field age: type integer → short_text');
});

it('treats making an optional field required as a breaking change', function (): void {
    $prev = makeDraftVersion($this->form, 1);
    addFormField($prev, $this->user, 'age', FieldType::Integer, 0, ['is_required' => RequiredMode::Optional]);

    $draft = makeDraftVersion($this->form, 2);
    addFormField($draft, $this->user, 'age', FieldType::Integer, 0, ['is_required' => RequiredMode::Required]);

    $result = $this->classifier->classify($draft->refresh(), $prev->refresh());

    expect($result->hasBreakingChanges())->toBeTrue()
        ->and($result->breakingChanges[0]['change'])->toBe('became required');
});

/*
| M264 (`R-f789ed9c`) — §5 lists "narrowing a constraint" as breaking-but-permitted, and nothing detected it: a
| lowered maximum published with no line in the summary and no mark on the Compare page.
*/

/** One bound rule on a question. Named apart from every other spec's helpers: Pest loads them into one process. */
function boundRule(FormVersion $version, FormField $field, string $type, string $value, ?string $group = null): void
{
    FormFieldValidation::create([
        'form_version_id' => $version->id,
        'form_field_id' => $field->id,
        'rule_type' => $type,
        'rule_value' => $value,
        'error_message' => 'Out of range.',
        'logic_group' => $group,
        'logic_operator' => $group === null ? null : 'or',
        'sequence' => 0,
    ]);
}

it('marks a lowered maximum and a raised minimum as narrowed', function (string $type, string $before, string $after): void {
    $prev = makeDraftVersion($this->form, 1);
    boundRule($prev, addFormField($prev, $this->user, 'notes', FieldType::Integer), $type, $before);

    $draft = makeDraftVersion($this->form, 2);
    boundRule($draft, addFormField($draft, $this->user, 'notes', FieldType::Integer), $type, $after);

    $result = $this->classifier->classify($draft->refresh(), $prev->refresh());

    expect($result->breakingChanges)->toBe([['key' => 'notes', 'change' => 'narrowed a rule']])
        ->and($result->changeSummary())->toContain('Changed field notes: narrowed a rule');
})->with([
    'max length lowered' => ['max_length', '50', '20'],
    'max value lowered' => ['max_value', '120', '99.5'],
    'min length raised' => ['min_length', '2', '5'],
    'min value raised' => ['min_value', '0', '18'],
]);

it('does not mark a widened bound, a rule added where there was none, or one bound inside a group', function (string $case): void {
    $prev = makeDraftVersion($this->form, 1);
    $prevField = addFormField($prev, $this->user, 'notes', FieldType::Integer);
    $draft = makeDraftVersion($this->form, 2);
    $draftField = addFormField($draft, $this->user, 'notes', FieldType::Integer);

    match ($case) {
        'widened' => [boundRule($prev, $prevField, 'max_length', '20'), boundRule($draft, $draftField, 'max_length', '50'),
            boundRule($prev, $prevField, 'min_value', '18'), boundRule($draft, $draftField, 'min_value', '0')],
        'added' => boundRule($draft, $draftField, 'max_length', '20'),
        // An `or` beside it can relax the limit, so a grouped bound read alone would mark a rule that never binds.
        'grouped' => [boundRule($prev, $prevField, 'max_length', '50', '0192e2e0-0000-7000-8000-00000000aaaa'),
            boundRule($draft, $draftField, 'max_length', '20', '0192e2e0-0000-7000-8000-00000000bbbb')],
    };

    expect($this->classifier->classify($draft->refresh(), $prev->refresh())->breakingChanges)->toBe([]);
})->with(['widened', 'added', 'grouped']);

it('reads every question\'s rules in one query per side, not one per question', function (): void {
    $queriesFor = function (int $questions): int {
        $form = makeForm($this->user);
        $prev = makeDraftVersion($form, 1);
        $draft = makeDraftVersion($form, 2);
        foreach (range(1, $questions) as $i) {
            boundRule($prev, addFormField($prev, $this->user, "q{$i}", FieldType::Integer, $i), 'max_value', '9');
            boundRule($draft, addFormField($draft, $this->user, "q{$i}", FieldType::Integer, $i), 'max_value', '9');
        }
        $prev->refresh();
        $draft->refresh();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->classifier->classify($draft, $prev);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($queriesFor(5))->toBe($queriesFor(1));
});
