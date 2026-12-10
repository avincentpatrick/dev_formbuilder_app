<?php

declare(strict_types=1);

use App\Enums\FieldType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Forms\BlankFormPrintPresenter;
use App\Services\Forms\FormService;
use App\Services\Forms\PublishService;
use App\Services\Ocr\Bakeoff\OcrBakeoffLayout;
use App\Services\Ocr\OcrAnswerCarry;
use App\Services\Ocr\PrintedFormMatcher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Ocr\Support\PrintedPageTypesetter;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M274 (`R-0c5e4422`, `D160`'s B) — reading the box a long choice list prints.
|--------------------------------------------------------------------------
| Past 30 choices the paper prints a box to write in (`BlankFormLongChoiceListTest`). What is written there is matched to
| the question's own choices: exactly, else the nearest one, filled in and marked to check (`D117`), else unreadable with
| what was seen. A sheet printed before, with a box per choice, still reads as ticks, because every label is found on it.
| The form is really published, so the snapshot carries what the serializer writes.
|
| ⚠️ Helpers are prefixed `longListScan*`: Pest loads every test file into one process.
*/

/** Thirty-one provinces, each one word, the value distinct from the label so a case sees which one it got. */
const LONG_LIST_SCAN_PLACES = [
    'Abra', 'Aklan', 'Albay', 'Antique', 'Apayao', 'Aurora', 'Basilan', 'Bataan', 'Batanes', 'Benguet', 'Biliran',
    'Bohol', 'Bukidnon', 'Bulacan', 'Cagayan', 'Camiguin', 'Capiz', 'Cavite', 'Cebu', 'Cotabato', 'Davao', 'Guimaras',
    'Ifugao', 'Iloilo', 'Isabela', 'Kalinga', 'Laguna', 'Leyte', 'Manila', 'Masbate', 'Quezon',
];

beforeEach(function (): void {
    TenantContext::flush();
    $this->tenant = Tenant::create(['name' => 'Alpha', 'slug' => 'alpha', 'default_locale' => 'en']);
    $this->user = User::factory()->create();
    enterTenant($this->tenant->id, $this->user->id);

    $choices = array_map(static fn (string $p): array => ['value' => 'ph_'.strtolower($p), 'label' => $p], LONG_LIST_SCAN_PLACES);
    $form = app(FormService::class)->create($this->tenant, $this->user, 'Referral');
    $draft = $form->draftVersion;
    addFormField($draft, $this->user, 'patient_name', FieldType::ShortText, 1, ['label' => 'Patient name']);
    addFormField($draft, $this->user, 'province', FieldType::SingleSelect, 2, ['label' => 'Province of residence', 'config' => ['options' => $choices]]);
    addFormField($draft, $this->user, 'visited', FieldType::MultiSelect, 3, ['label' => 'Provinces visited', 'config' => ['options' => $choices]]);
    addFormField($draft, $this->user, 'remarks', FieldType::ShortText, 4, ['label' => 'Remarks']);

    $this->version = app(PublishService::class)->publish($form->refresh(), $this->user);
    $this->form = $form->refresh();
    $this->matcher = app(PrintedFormMatcher::class);
});

/**
 * The sheet as the paper prints it now: the long lists' rows carry no options, and the test typesetter draws their
 * write-in box as the open box it is.
 *
 * @return array<string, mixed>
 */
function longListScanPrinted(object $test): array
{
    $model = app(BlankFormPrintPresenter::class)->present($test->form, $test->version);
    foreach ($model['blocks'] as $b => $block) {
        foreach ($block['fields'] as $i => $row) {
            if (in_array($row['key'], ['province', 'visited'], true)) {
                expect($row['options'])->toBe([]);
                $model['blocks'][$b]['fields'][$i] = [...$row, 'area' => 'ruled'];
            }
        }
    }

    return $model;
}

/**
 * @param  array<string, mixed>  $model
 * @param  array<string, string|list<string>>  $answers
 * @return array<string, array<string, mixed>>
 */
function longListScanRead(object $test, array $model, array $answers): array
{
    $page = PrintedPageTypesetter::fromModel($model, ['patient_name' => 'ANA REYES', 'remarks' => 'NONE', ...$answers])->page();

    return $test->matcher->match($test->form, $test->version, [$page])['fields'];
}

it('reads what was written in a long list\'s box as the choice it names (R-0c5e4422)', function (): void {
    $fields = longListScanRead($this, longListScanPrinted($this), ['province' => 'MANILA', 'visited' => 'CEBU, DAVAO']);

    expect($fields['province'])->toMatchArray(['state' => 'read', 'value' => 'ph_manila', 'text' => 'MANILA', 'ticks' => false])
        ->and($fields['province'])->not->toHaveKey('repaired')
        ->and($fields['visited'])->toMatchArray(['state' => 'read', 'value' => ['ph_cebu', 'ph_davao'], 'ticks' => false])
        ->and($fields['visited'])->not->toHaveKey('repaired');
});

it('fills in the nearest choice for writing a letter or two off, and marks it to check (D117)', function (): void {
    $fields = longListScanRead($this, longListScanPrinted($this), ['province' => 'MANLIA']);

    expect($fields['province'])->toMatchArray(['state' => 'read', 'value' => 'ph_manila', 'text' => 'MANLIA', 'repaired' => true])
        ->and($fields['province']['confidence'])->toBeLessThanOrEqual(89);
});

it('leaves writing near no choice unreadable, keeping what was seen', function (): void {
    $fields = longListScanRead($this, longListScanPrinted($this), ['province' => 'ZZQX']);

    expect($fields['province'])->toMatchArray(['state' => 'unreadable', 'value' => null, 'text' => 'ZZQX']);
});

it('keeps the choices a multiple choice names and drops a piece that names none, marked to check', function (): void {
    // A piece is never kept as written: the carry refuses a whole multiple-choice answer for one value that is not a choice.
    $fields = longListScanRead($this, longListScanPrinted($this), ['visited' => 'CEBU, ZZQX']);

    expect($fields['visited'])->toMatchArray(['state' => 'read', 'value' => ['ph_cebu'], 'repaired' => true]);
});

it('carries the nearest choice into the response, where the writing as seen would be refused', function (): void {
    $fields = longListScanRead($this, longListScanPrinted($this), ['province' => 'MANLIA', 'visited' => 'CEBU, DAVAO']);

    $carried = (new OcrAnswerCarry)->carry(['fields' => $fields], $this->version->schema_snapshot, $this->version->schema_snapshot);

    expect($carried['answers']['province'] ?? null)->toBe('ph_manila')
        ->and($carried['answers']['visited'] ?? null)->toBe(['ph_cebu', 'ph_davao'])
        ->and($carried['dropped'])->toBe([]);
});

it('reads a sheet printed before, with a box per choice, as the tick it carries', function (): void {
    // Paper outlives a release: a sheet printed while every choice had its box is still read as ticks, because every label
    // is found on it. Writing never finds them all, so a write-in box is never read as an unmarked tick list.
    $model = app(BlankFormPrintPresenter::class)->present($this->form, $this->version);
    $choices = array_map(static fn (string $p): array => ['value' => 'ph_'.strtolower($p), 'label' => $p], LONG_LIST_SCAN_PLACES);
    foreach ($model['blocks'] as $b => $block) {
        foreach ($block['fields'] as $i => $row) {
            if (in_array($row['key'], ['province', 'visited'], true)) {
                $model['blocks'][$b]['fields'][$i]['options'] = $choices;
            }
        }
    }

    $fields = longListScanRead($this, $model, ['province' => ['Cebu'], 'visited' => ['Albay', 'Quezon']]);

    expect($fields['province'])->toMatchArray(['state' => 'read', 'value' => 'ph_cebu'])
        ->and($fields['visited'])->toMatchArray(['state' => 'read', 'value' => ['ph_albay', 'ph_quezon']]);
});

it('gives the bake-off a long list\'s choices, so a typed answer is scored against the same choices the reader reads', function (): void {
    $layout = OcrBakeoffLayout::fromArray(OcrBakeoffLayout::export($this->form, [$this->version]));

    $questions = collect($layout->questions($layout->current(), app(BlankFormPrintPresenter::class)))->keyBy('key');

    expect($questions['province']->options)->toHaveCount(31)
        ->and($questions['province']->options[28])->toBe(['value' => 'ph_manila', 'label' => 'Manila'])
        ->and($questions['visited']->options)->toHaveCount(31);
});
