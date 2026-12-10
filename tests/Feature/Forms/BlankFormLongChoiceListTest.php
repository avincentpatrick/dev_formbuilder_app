<?php

declare(strict_types=1);

use App\Enums\RequiredMode;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Forms\BlankFormPrintPresenter;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M274 (`R-0c5e4422`, `D160`'s B) — a long choice list on the paper form.
|--------------------------------------------------------------------------
| A Single choice, Multiple choice or Dropdown of more than 30 choices prints the box to write in that a question
| linked to another form gets, instead of a tick box per choice: a list of hundreds ran to pages. The printed row
| carries no options, and that one fact is what the template, the repeat table and the scan all key on
| (`LongChoiceListScanTest` reads the writing back). Hand-built snapshots on unsaved models, as the presenter's own
| test does.
|
| ⚠️ Helpers are prefixed `longListPrint*`: Pest loads every test file into one process.
*/

beforeEach(function (): void {
    TenantContext::flush();
    $this->tenant = Tenant::create(['name' => 'Alpha', 'slug' => 'alpha', 'default_locale' => 'en']);
    $this->user = User::factory()->create();
    enterTenant($this->tenant->id, $this->user->id);
    $this->present = app(BlankFormPrintPresenter::class);
});

/** @return list<array{value: string, label: string}> `$count` choices, each its own word */
function longListPrintChoices(int $count): array
{
    $choices = [];
    for ($i = 1; $i <= $count; $i++) {
        $choices[] = ['value' => 'c'.$i, 'label' => 'Place'.$i];
    }

    return $choices;
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function longListPrintField(string $key, string $type, array $config, array $extra = []): array
{
    return array_merge([
        'key' => $key, 'section_key' => null, 'field_type' => $type, 'config' => $config,
        'label' => ucfirst($key), 'label_translations' => null, 'hint' => null, 'hint_translations' => null,
        'is_required' => RequiredMode::Optional->value, 'relevant_expression' => null,
        'sequence' => 0, 'section_sequence' => 0, 'validations' => [],
    ], $extra);
}

/**
 * @param  list<array<string, mixed>>  $fields
 * @param  list<array<string, mixed>>  $sections
 * @return array<string, mixed> the printed row of each question, by key
 */
function longListPrintRows(object $test, array $fields, array $sections = []): array
{
    $form = new Form(['title' => 'Referral', 'description' => null, 'default_locale' => 'en']);
    $version = new FormVersion(['version_number' => 1, 'schema_snapshot' => ['sections' => $sections, 'fields' => $fields]]);

    $rows = [];
    foreach ($test->present->present($form, $version)['blocks'] as $block) {
        foreach ($block['fields'] as $row) {
            $rows[$row['key']] = $row;
        }
    }

    return $rows;
}

it('prints a box to write in, and no tick box per choice, for a question of more than 30 choices (R-0c5e4422)', function (string $type): void {
    $rows = longListPrintRows($this, [longListPrintField('place', $type, ['options' => longListPrintChoices(31)])]);

    // No options on the printed row: the template's empty branch draws the write-in box, the matcher sets no `ticks`, and the
    // reader reads the writing against the question's own choices.
    expect($rows['place']['area'])->toBe('choices')
        ->and($rows['place']['options'])->toBe([]);
})->with(['single choice' => 'single_select', 'multiple choice' => 'multi_select', 'dropdown' => 'dropdown']);

it('still prints every choice of a list of 30, the builder warning\'s own number', function (string $type): void {
    $rows = longListPrintRows($this, [longListPrintField('place', $type, ['options' => longListPrintChoices(30)])]);

    expect($rows['place']['options'])->toHaveCount(30)
        ->and(BlankFormPrintPresenter::WRITE_IN_ABOVE)->toBe(30);
})->with(['single choice' => 'single_select', 'multiple choice' => 'multi_select', 'dropdown' => 'dropdown']);

it('leaves a yes/no and a Likert scale as they print, however long', function (): void {
    $rows = longListPrintRows($this, [
        longListPrintField('consent', 'yes_no', []),
        longListPrintField('scale', 'likert_scale', ['options' => longListPrintChoices(31)], ['sequence' => 1]),
    ]);

    expect($rows['consent']['options'])->toHaveCount(2)
        ->and($rows['scale']['options'])->toHaveCount(31);
});

it('prints a question whose long list comes from a list file the same way (M184)', function (): void {
    // Publish writes a list file's rows into the version's `config.options` (`ChoiceListMaterializer`), beside the name.
    $rows = longListPrintRows($this, [longListPrintField('place', 'single_select', [
        'options_list' => 'places', 'options' => longListPrintChoices(300),
    ])]);

    expect($rows['place']['options'])->toBe([]);
});

it('gives such a question a line to write on in a repeat table (M185)', function (): void {
    $form = new Form(['title' => 'Referral', 'description' => null, 'default_locale' => 'en']);
    $version = new FormVersion(['version_number' => 1, 'schema_snapshot' => ['sections' => [
        ['key' => 'members', 'label' => 'Member', 'sequence' => 1, 'is_repeatable' => true, 'repeat_layout' => 'table', 'min_instances' => 1],
    ], 'fields' => [
        longListPrintField('member_name', 'short_text', [], ['section_key' => 'members', 'label' => 'Name']),
        longListPrintField('member_place', 'single_select', ['options' => longListPrintChoices(31)], ['section_key' => 'members', 'section_sequence' => 1, 'label' => 'Place']),
        longListPrintField('member_sex', 'single_select', ['options' => [['value' => 'f', 'label' => 'Female'], ['value' => 'm', 'label' => 'Male']]], ['section_key' => 'members', 'section_sequence' => 2, 'label' => 'Sex']),
    ]]]);

    $table = collect($this->present->present($form, $version)['blocks'])->firstWhere('label', 'Member')['table'];

    expect(array_column($table['columns'], 'kind'))->toBe(['write', 'write', 'choices']);
});

it('draws the write-in box on the sheet, and none of the choices', function (): void {
    $form = new Form(['title' => 'Referral', 'description' => null, 'default_locale' => 'en']);
    $version = new FormVersion(['version_number' => 1, 'schema_snapshot' => ['sections' => [], 'fields' => [
        longListPrintField('place', 'single_select', ['options' => longListPrintChoices(31)]),
        longListPrintField('colour', 'single_select', ['options' => [['value' => 'r', 'label' => 'Red'], ['value' => 'b', 'label' => 'Blue']]], ['sequence' => 1]),
    ]]]);

    $html = view('pdf.blank-form', ['model' => $this->present->present($form, $version)])->render();

    expect(substr_count($html, 'class="ruled"'))->toBe(1)
        ->and($html)->not->toContain('Place17')
        ->and($html)->toContain('Red')->and($html)->toContain('Blue');
});

it('keeps the builder\'s long-list note on the number the paper uses (D160)', function (): void {
    // The builder says what a long list means on paper; the presenter decides it. Two languages, one number.
    $vue = (string) file_get_contents(base_path('resources/js/components/builder/LinkedChoicesEditor.vue'));

    expect(preg_match('/const LONG_LIST = (\d+);/', $vue, $m))->toBe(1)
        ->and((int) $m[1])->toBe(BlankFormPrintPresenter::WRITE_IN_ABOVE);
});
