<?php

declare(strict_types=1);

use App\Enums\FieldType;
use App\Enums\RequiredMode;
use App\Models\Form;
use App\Models\FormFieldValidation;
use App\Models\FormVersion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Forms\BlankFormPrintPresenter;
use App\Services\Forms\FormService;
use App\Services\Forms\PublishService;
use App\Services\Ocr\OcrPage;
use App\Services\Ocr\OcrText;
use App\Services\Ocr\OcrWord;
use App\Services\Ocr\PrintedFormMatcher;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Ocr\Support\PrintedPageTypesetter;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M128 — matching a read page back onto the printed form it came from.
|--------------------------------------------------------------------------
| Every case lays a page out from the SAME render model the PDF is typeset from (`PrintedPageTypesetter`
| over `BlankFormPrintPresenter::present()`), so a case cannot pass by describing a layout the paper does not
| have. The form is really published, so the snapshot carries the key names the serializer actually writes.
|
| ⚠️ Helpers are prefixed `ocrMatch*`: Pest loads every test file into one process.
*/

beforeEach(function (): void {
    TenantContext::flush();
    $this->tenant = Tenant::create(['name' => 'Alpha', 'slug' => 'alpha', 'default_locale' => 'en']);
    $this->user = User::factory()->create();
    enterTenant($this->tenant->id, $this->user->id);

    $form = app(FormService::class)->create($this->tenant, $this->user, 'Patient Intake');
    $draft = $form->draftVersion;
    addFormField($draft, $this->user, 'patient_name', FieldType::ShortText, 1, ['label' => 'Patient name']);
    addFormField($draft, $this->user, 'age', FieldType::Integer, 2, ['label' => 'Age']);
    addFormField($draft, $this->user, 'visit_date', FieldType::Date, 3, ['label' => 'Visit date']);
    addFormField($draft, $this->user, 'visit_time', FieldType::Time, 4, ['label' => 'Time seen']);
    addFormField($draft, $this->user, 'consent', FieldType::YesNo, 5, ['label' => 'Consent given']);
    addFormField($draft, $this->user, 'sex', FieldType::SingleSelect, 6, ['label' => 'Sex', 'config' => ['options' => [
        ['value' => 'f', 'label' => 'Female'], ['value' => 'm', 'label' => 'Male'],
    ]]]);
    addFormField($draft, $this->user, 'symptoms', FieldType::MultiSelect, 7, ['label' => 'Presenting symptoms', 'config' => ['options' => [
        ['value' => 'fever', 'label' => 'Fever'], ['value' => 'cough', 'label' => 'Cough'], ['value' => 'fatigue', 'label' => 'Fatigue'],
    ]]]);
    // Layout 3 (D98): a phone is an open box, read as written. It sits BEFORE the notes so the footer still lands in
    // the last question's region, which the footer-sentence case below relies on.
    addFormField($draft, $this->user, 'mobile', FieldType::Phone, 8, ['label' => 'Mobile number']);
    $notes = addFormField($draft, $this->user, 'notes', FieldType::LongText, 9, ['label' => 'Clinical notes']);
    // Layout 3 (R-d696ba9e): 200 capitals is a five-line box, so a paragraph has somewhere to go. A validation is a
    // relation, not a column, so it is a row of its own (the serializer reads it into the snapshot).
    FormFieldValidation::create([
        'form_version_id' => $draft->id,
        'form_field_id' => $notes->id,
        'rule_type' => 'max_length',
        'rule_value' => '200',
        'error_message' => 'Keep it short.',
        'sequence' => 0,
    ]);

    $this->version = app(PublishService::class)->publish($form->refresh(), $this->user);
    $this->form = $form->refresh();
    $this->model = app(BlankFormPrintPresenter::class)->present($this->form, $this->version);
    $this->matcher = app(PrintedFormMatcher::class);
});

/** @return array<string, string|list<string>> */
function ocrMatchAnswers(): array
{
    return [
        'patient_name' => 'JUAN DELA CRUZ',
        'age' => '34',
        'visit_date' => ['03', '10', '2026'],
        'visit_time' => ['14', '05'],
        'consent' => ['Yes'],
        'sex' => ['Female'],
        'symptoms' => ['Fever', 'Cough'],
        'mobile' => '0917 123 4567',
        'notes' => 'MILD FEVER FOR TWO DAYS',
    ];
}

/**
 * @param  array<string, mixed>  $model
 * @param  array<string, string|list<string>>  $answers
 * @param  array<string, mixed>  $options
 * @return array<string, array<string, mixed>>
 */
function ocrMatchFields(PrintedFormMatcher $matcher, Form $form, FormVersion $version, array $model, array $answers, array $options = [], float $tilt = 0.0): array
{
    $page = PrintedPageTypesetter::fromModel($model, $answers, $options)->page($tilt);

    return $matcher->match($form, $version, [$page])['fields'];
}

it('reads every printed area of a cleanly filled page, each anchored on its key stamp', function (): void {
    $fields = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ocrMatchAnswers());

    expect(array_map(static fn (array $f): mixed => $f['value'], $fields))->toBe([
        'patient_name' => 'JUAN DELA CRUZ',
        'age' => '34',
        'visit_date' => '2026-10-03',
        'visit_time' => '14:05',
        'consent' => true,
        'sex' => 'f',
        'symptoms' => ['fever', 'cough'],
        // A phone in an open box (layout 3): what was written, spaces included — the pipeline's own rule accepts them.
        'mobile' => '0917 123 4567',
        'notes' => 'MILD FEVER FOR TWO DAYS',
    ]);

    foreach ($fields as $key => $field) {
        expect($field['state'])->toBe('read', $key)
            ->and($field['tier'])->toBe('auto', $key)
            ->and($field['anchored_by'])->toBe('key', $key)
            ->and($field['page'])->toBe(1, $key);
    }
});

/**
 * One typeset page cut into two at the top of the question keyed `$key`, the way the template breaks a long form: a question
 * never splits across pages (`.q { page-break-inside: avoid }`).
 *
 * @return array{0: OcrPage, 1: OcrPage}
 */
function ocrMatchSplit(OcrPage $page, string $key): array
{
    $tops = array_map(static fn (OcrWord $w): float => $w->y0, array_filter($page->words, static fn (OcrWord $w): bool => OcrText::key($w->text) === $key));
    $cut = min($tops) - 0.002;
    $above = array_values(array_filter($page->words, static fn (OcrWord $w): bool => $w->centerY() < $cut));
    $below = array_values(array_filter($page->words, static fn (OcrWord $w): bool => $w->centerY() >= $cut));

    return [new OcrPage($page->width, $page->height, $above), new OcrPage($page->width, $page->height, $below)];
}

it('reads a scan whose pages were uploaded out of order as if they were in order, and names each page by its upload place (R-4aaf3b6f)', function (): void {
    // M152, measured before this case: with each Round 1 form's two photos uploaded in reverse, the questions on its second
    // sheet were looked for only after the first sheet's, and all thirty came back "not found". The running head prints no page
    // number (§2.5), so the order is taken from what each page holds.
    [$first, $second] = ocrMatchSplit(PrintedPageTypesetter::fromModel($this->model, ocrMatchAnswers())->page(), 'sex');
    $values = static fn (array $fields): array => array_map(static fn (array $f): mixed => $f['value'], $fields);

    $inOrder = $this->matcher->match($this->form, $this->version, [$first, $second])['fields'];
    $swapped = $this->matcher->match($this->form, $this->version, [$second, $first])['fields'];
    $blankFirst = $this->matcher->match($this->form, $this->version, [new OcrPage(1.0, 1.0, []), $second, $first])['fields'];

    expect(array_unique(array_column($inOrder, 'state')))->toBe(['read'])
        ->and($values($swapped))->toBe($values($inOrder))
        ->and($values($blankFirst))->toBe($values($inOrder));

    // The page a note names is the one the review screen shows under that number: its place in the upload, counted from 1.
    expect([$inOrder['patient_name']['page'], $inOrder['consent']['page'], $inOrder['sex']['page'], $inOrder['notes']['page']])->toBe([1, 1, 2, 2])
        ->and([$swapped['patient_name']['page'], $swapped['consent']['page'], $swapped['sex']['page'], $swapped['notes']['page']])->toBe([2, 2, 1, 1])
        ->and([$blankFirst['patient_name']['page'], $blankFirst['sex']['page']])->toBe([3, 2]);
});

it('splits a date by WHERE each digit sits under its caption, never by counting digits', function (): void {
    // One empty box in the day: seven digits for eight cells. Counting would shift every digit after the gap
    // into the wrong group; position keeps the month and the year where they were written.
    $fields = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['visit_date' => ['3', '10', '2026']]);

    expect($fields['visit_date']['state'])->toBe('read')
        ->and($fields['visit_date']['value'])->toBe('2026-10-03');
});

it('falls back to the printed cell counts when the captions were not read, and fills a short read with the cut that makes a real date (D117)', function (): void {
    // Every box filled: the cell counts place it exactly. One box empty and no captions: seven digits for eight boxes is
    // ambiguous, so until M167 it was refused. Since `D117` the first cut into the printed groups that makes a date that
    // exists — 3 / 10 / 2026 — fills the box, marked and never auto, for a person to check against the paper.
    $full = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['visit_date' => ['03', '10', '2026']], ['omit_captions' => true]);
    $short = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['visit_date' => ['3', '10', '2026']], ['omit_captions' => true]);

    expect($full['visit_date']['value'])->toBe('2026-10-03')
        ->and(array_key_exists('repaired', $full['visit_date']))->toBeFalse()
        ->and($short['visit_date'])->toMatchArray(['state' => 'read', 'value' => '2026-10-03', 'repaired' => true])
        ->and($short['visit_date']['tier'])->not->toBe('auto');
});

it('fills a date that does not exist with the nearest one that does, marked, rather than rolling it over (D117)', function (): void {
    // 31 February rolled over would be 3 March — a different month, at the recognizer's own confidence. The nearest date that
    // exists keeps the month and the year the respondent wrote, and the note quotes what was seen.
    $fields = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['visit_date' => ['31', '02', '2026']]);

    expect($fields['visit_date'])->toMatchArray(['state' => 'read', 'value' => '2026-02-28', 'text' => '31 02 2026', 'repaired' => true])
        ->and($fields['visit_date']['tier'])->not->toBe('auto');
});

it('reads a date and a time through their printed separators, and a comb holding only its separators as blank (layout 4, M148)', function (): void {
    // Layout 4 prints `/` and `:` in a comb's gaps, as text the recognizer reads like the digits beside it. They are
    // the paper's, never the answer's: the date reads as its three groups, and an unanswered comb stays blank.
    $filled = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ocrMatchAnswers());
    $empty = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['age' => '34']);

    expect($filled['visit_date'])->toMatchArray(['state' => 'read', 'value' => '2026-10-03', 'text' => '03 10 2026'])
        ->and($filled['visit_time'])->toMatchArray(['state' => 'read', 'value' => '14:05', 'text' => '14 05'])
        ->and($empty['visit_date']['state'])->toBe('blank')
        ->and($empty['visit_time']['state'])->toBe('blank');
});

it('cuts a day or a month read longer than its boxes back to them, marked, never reading a separator as one more digit (M148, D117)', function (): void {
    // The user's comment on layout 3 found the gaps printed as boxes, which invited a pen. A gap character goes to the
    // nearer group, and a `/` misread as `1` beside a month of `01` made `011` — November, at the recognizer's own
    // confidence — whenever the other separator was not read. No group may hold more characters than it has boxes: M148
    // refused the answer; since `D117` the group is cut back from the side facing its neighbour, and the value is marked.
    $misread = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['visit_date' => ['03', '01', '2026']], [
        'gap_reads' => ['visit_date' => [null, '1']],
    ]);
    $bothMisread = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['visit_date' => ['03', '01', '2026']], [
        'gap_reads' => ['visit_date' => ['1', '1']],
    ]);

    expect($misread['visit_date'])->toMatchArray(['state' => 'read', 'value' => '2026-01-03', 'repaired' => true])
        ->and($misread['visit_date']['tier'])->not->toBe('auto')
        ->and($bothMisread['visit_date'])->toMatchArray(['state' => 'read', 'repaired' => true])
        ->and($bothMisread['visit_date']['value'])->not->toBe('2026-11-03')
        ->and($bothMisread['visit_date']['tier'])->not->toBe('auto');
});

it('reads a datetime and a duration through their separators, and keeps the hyphen a cascade level was written with (M148)', function (): void {
    // A cascade's gap prints no separator: its levels are written words, and a hyphen in one is the answer.
    $form = app(FormService::class)->create($this->tenant, $this->user, 'Referral');
    $draft = $form->draftVersion;
    addFormField($draft, $this->user, 'seen_at', FieldType::Datetime, 1, ['label' => 'Seen at']);
    addFormField($draft, $this->user, 'travel', FieldType::Duration, 2, ['label' => 'Travel time']);
    addFormField($draft, $this->user, 'address', FieldType::CascadingSelect, 3, ['label' => 'Address', 'config' => [
        'levels' => [['key' => 'region'], ['key' => 'city']],
        'options' => [
            ['value' => 'r7', 'label' => 'Central Visayas', 'level' => 'region', 'parent' => null],
            ['value' => 'lapu_lapu', 'label' => 'Lapu-Lapu', 'level' => 'city', 'parent' => 'r7'],
        ],
    ]]);
    $version = app(PublishService::class)->publish($form->refresh(), $this->user);
    $model = app(BlankFormPrintPresenter::class)->present($form->refresh(), $version);

    $fields = ocrMatchFields($this->matcher, $form, $version, $model, [
        'seen_at' => ['03', '10', '2026', '14', '05'],
        'travel' => ['2', '30'],
        'address' => ['R7', 'LAPU-LAPU'],
    ]);

    expect($fields['seen_at'])->toMatchArray(['state' => 'read', 'value' => '2026-10-03T14:05'])
        ->and($fields['travel'])->toMatchArray(['state' => 'read', 'value' => 9000])
        ->and($fields['address'])->toMatchArray(['state' => 'read', 'value' => ['r7', 'lapu_lapu']]);

    // `D117`: an hour past the last is brought back to it, and a level a letter off is its nearest option under the one
    // chosen above — both marked. A first level near no option leaves nothing usable, and stays unreadable.
    $near = ocrMatchFields($this->matcher, $form, $version, $model, [
        'seen_at' => ['03', '10', '2026', '25', '05'],
        'address' => ['R7', 'LAPU-LAPO'],
    ]);
    $far = ocrMatchFields($this->matcher, $form, $version, $model, ['address' => ['ZZ', 'LAPU-LAPU']]);

    expect($near['seen_at'])->toMatchArray(['state' => 'read', 'value' => '2026-10-03T23:05', 'repaired' => true])
        ->and($near['address'])->toMatchArray(['state' => 'read', 'value' => ['r7', 'lapu_lapu'], 'repaired' => true])
        ->and($near['address']['tier'])->not->toBe('auto')
        ->and($far['address'])->toMatchArray(['state' => 'unreadable', 'value' => null]);
});

it('reads a page photographed at a tilt exactly as a level one', function (): void {
    $level = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ocrMatchAnswers());
    $tilted = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ocrMatchAnswers(), [], 0.07);

    expect(array_column($tilted, 'value'))->toBe(array_column($level, 'value'));
});

it('reads a photo stored on its side, either way, or upside down exactly as an upright one (M149)', function (): void {
    // A phone keeps a portrait photo on its side and says so only in EXIF, which the recognizer's answer does not
    // carry: all thirty of the bake-off's pages arrived with their words at about -90 degrees, and every question on
    // them was "not found". The page's own word angles say how far it is turned.
    $upright = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ocrMatchAnswers());
    $stamp = strtolower((string) $this->model['schema_stamp']);

    foreach ([1, 2, 3] as $quarters) {
        $page = PrintedPageTypesetter::fromModel($this->model, ocrMatchAnswers())->turned($quarters);
        $fields = $this->matcher->match($this->form, $this->version, [$page])['fields'];

        expect(array_column($fields, 'value'))->toBe(array_column($upright, 'value'), "turned {$quarters} quarter(s)")
            ->and(array_values(array_unique(array_column($fields, 'state'))))->toBe(['read'], "turned {$quarters} quarter(s)")
            ->and($this->matcher->layoutOf([$page], $stamp))->toBe(['layout' => BlankFormPrintPresenter::LAYOUT, 'evidence' => 'token']);
    }
});

it('reads each answer under its own label when the key stamp is read as a line of its own above it (M149)', function (): void {
    // On about half the bake-off's photos the right-aligned key sat a few thousandths of the page above its label and
    // clustered alone. Anchored on it, a region began ABOVE the label — "2. Age 29", which no integer parses — and ran
    // on to the next label, keeping the next question's key under the name.
    $clean = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ocrMatchAnswers());
    $raised = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ocrMatchAnswers(), ['key_rise' => 0.6]);

    expect(array_map(static fn (array $f): mixed => $f['value'], $raised))->toBe(array_map(static fn (array $f): mixed => $f['value'], $clean));

    foreach ($raised as $key => $field) {
        expect($field['state'])->toBe('read', $key)
            ->and($field['anchored_by'])->toBe('key', $key);
    }
});

it('reads a tick the recognizer returns as a symbol as its option\'s mark, never as part of the label (M149)', function (): void {
    // "✓ Male" and "☑ Male" normalise to "male", so the longest-first label search took the tick into the label and
    // the walk back for marks found nothing: 37 of the bake-off's answered choices read blank. ☑ was the commonest
    // glyph Vision returned for a tick; a Greek chi and 区 came back too.
    foreach (['✓', '☑', '☒', '✗', '×', 'Χ', '区'] as $glyph) {
        $fields = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, [
            'consent' => ['Yes'],
            'sex' => ['Male'],
            'symptoms' => ['Fever', 'Fatigue'],
        ], ['marks' => ['consent' => $glyph, 'sex' => $glyph, 'symptoms' => $glyph]]);

        expect($fields['consent'])->toMatchArray(['state' => 'read', 'value' => true], $glyph)
            ->and($fields['sex'])->toMatchArray(['state' => 'read', 'value' => 'm'], $glyph)
            ->and($fields['symptoms'])->toMatchArray(['state' => 'read', 'value' => ['fever', 'fatigue']], $glyph);
    }
});

it('finds a question by its label when the small key stamp was not read, and reports one found by neither', function (): void {
    $fields = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ocrMatchAnswers(), [
        'omit_keys' => ['age', 'notes'],
        'omit_labels' => ['notes'],
    ]);

    expect($fields['age']['anchored_by'])->toBe('label')
        ->and($fields['age']['value'])->toBe('34')
        ->and($fields['notes']['state'])->toBe('not_found')
        ->and($fields['notes']['value'])->toBeNull();
});

it('reports an empty question as blank, not as a failure', function (): void {
    $fields = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['age' => '34']);

    expect($fields['patient_name']['state'])->toBe('blank')
        ->and($fields['sex']['state'])->toBe('blank')
        ->and($fields['notes']['state'])->toBe('blank')
        ->and($fields['age']['state'])->toBe('read');
});

it('records which questions the paper asked to be ticked, so a box nobody saw ticked is not called blank paper (R-d2467239)', function (): void {
    // Cloud Vision returned no mark at all for 21 of Round 1's 45 ticked questions — sheet 08's "Male" and "Yes" came back bare —
    // so a tick question read blank is often a tick the recognizer missed. The review screen can say so only if the entry says
    // the paper printed boxes to tick: the presenter's `choices` area with options, read off the row the matcher already holds.
    $fields = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['age' => '34']);

    expect(array_map(static fn (array $f): mixed => $f['ticks'], $fields))->toBe([
        'patient_name' => false, 'age' => false, 'visit_date' => false, 'visit_time' => false,
        'consent' => true, 'sex' => true, 'symptoms' => true, 'mobile' => false, 'notes' => false,
    ])->and($fields['sex']['state'])->toBe('blank');
});

it('fills the first of two marked boxes on a one-answer question, marked, and keeps both on a many-answer one (D117)', function (): void {
    // Until M167 two ticks on a one-answer question left it empty. Since `D117` the first in printed order fills the box and
    // the text names every tick seen, so the reviewer changes one choice rather than making it from nothing.
    $fields = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, [
        'sex' => ['Female', 'Male'],
        'symptoms' => ['Fever', 'Cough', 'Fatigue'],
    ]);

    expect($fields['sex'])->toMatchArray(['state' => 'read', 'value' => 'f', 'text' => 'Female, Male', 'repaired' => true])
        ->and($fields['sex']['tier'])->not->toBe('auto')
        ->and($fields['symptoms']['value'])->toBe(['fever', 'cough', 'fatigue'])
        ->and(array_key_exists('repaired', $fields['symptoms']))->toBeFalse();
});

it('credits a mark to the option it precedes on a shared line, never to the last label on it (M143, layout 2)', function (): void {
    // Layout 2 prints the options side by side. The old reader matched the TAIL of a line to one label and took
    // every mark to its left, so an X before "Female" was Male's — measured red with the layout-2 typesetter
    // before this change. Now each label is a span found in printed order, and a mark belongs to the label it
    // immediately precedes.
    $female = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['sex' => ['Female'], 'symptoms' => ['Cough']]);
    $male = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['sex' => ['Male'], 'symptoms' => ['Fever', 'Fatigue']]);

    expect($female['sex'])->toMatchArray(['state' => 'read', 'value' => 'f'])
        ->and($female['symptoms']['value'])->toBe(['cough'])
        ->and($male['sex'])->toMatchArray(['state' => 'read', 'value' => 'm'])
        ->and($male['symptoms']['value'])->toBe(['fever', 'fatigue']);
});

it('reads a mark run together with its label as that label\'s mark, on a shared line too', function (): void {
    // The pen came close to the text and the recognizer read "XFemale" as one word. "xfemale" is within the
    // plain tolerance of "female", so the run-together reading has to be tried first or the mark is lost.
    $female = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['sex' => ['Female']], ['run_together' => ['sex']]);
    $male = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['sex' => ['Male']], ['run_together' => ['sex']]);

    expect($female['sex'])->toMatchArray(['state' => 'read', 'value' => 'f'])
        ->and($male['sex'])->toMatchArray(['state' => 'read', 'value' => 'm']);
});

it('keeps a tick when the recognizer reads a stray word between it and its label (R-b2d00ba2, sheet 06)', function (): void {
    // Round 1's sheet 06 came back `Male ☑ ☑Fe Female`: Vision returned the tick, then the tick again run into the label's
    // first letters. The walk back from "Female" stopped at "☑Fe", because it is not wholly a mark, and a tick Vision had
    // returned at 0.92 was read as a blank answer.
    $fields = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, [
        'sex' => ['Male'],
        'symptoms' => ['Cough'],
    ], ['marks' => ['sex' => '☑', 'symptoms' => '✓'], 'gap_words' => ['sex' => ['Male' => '☑Ma'], 'symptoms' => ['Cough' => '✓Co']]]);

    expect($fields['sex'])->toMatchArray(['state' => 'read', 'value' => 'm'])
        ->and($fields['symptoms'])->toMatchArray(['state' => 'read', 'value' => ['cough']]);
});

it('never takes a written word that begins with a letter mark for a tick, nor reaches a stray mark across writing (R-b2d00ba2)', function (): void {
    // The guards on the two fixes: a word that merely STARTS with x or v ("Xavier" written beside a box) is writing, and only
    // a symbol (☑, ✓, ×…) leading a word is a tick run into it — an x or a v still counts when it is the whole word. And a
    // mark no label took is not credited past writing that sits between it and the label.
    $fields = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['consent' => ['Yes']], [
        'gap_words' => ['sex' => ['Male' => 'Xavier'], 'symptoms' => ['Fatigue' => 'vague'], 'consent' => ['Yes' => 'Ye']],
        'mark_rise' => ['consent' => 0.5],
    ]);

    expect($fields['sex']['state'])->toBe('blank')
        ->and($fields['symptoms']['state'])->toBe('blank')
        ->and($fields['consent']['state'])->toBe('blank');
});

it('keeps a tick drawn high in its box, which the line builder put on a line of its own (R-b2d00ba2, sheet 09)', function (): void {
    // Round 1's sheet 09 came back with `✓ Fever ☑` on one line and `Cough Headache Rash None` on the next: the ☑ before
    // "Rash" sat 0.08 px past the line builder's tolerance, so no label followed it on its line, and "fever; rash" was read as
    // "fever". A mark no option took is credited to the label that begins just to its right, on whichever line it landed —
    // and shown to a reviewer, because geometry placed it, however sure the recognizer was of the glyph.
    $fields = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, [
        'sex' => ['Male'],
        'symptoms' => ['Fever', 'Fatigue'],
        'consent' => ['No'],
    ], ['marks' => ['sex' => '☑', 'symptoms' => '☑', 'consent' => 'X'], 'mark_rise' => ['sex' => 0.5, 'symptoms' => 0.5, 'consent' => 0.5]]);

    expect($fields['sex'])->toMatchArray(['state' => 'read', 'value' => 'm'])
        ->and($fields['symptoms'])->toMatchArray(['state' => 'read', 'value' => ['fever', 'fatigue']])
        ->and($fields['consent'])->toMatchArray(['state' => 'read', 'value' => false]);

    foreach (['sex', 'symptoms', 'consent'] as $key) {
        expect($fields[$key]['confidence'])->toBeLessThan(config('ocr.confidence.auto'), $key);
    }
});

it('hands back each tick question\'s option labels where the photo has them, for the ink in their boxes, and never stores them (M159)', function (): void {
    // The ink is measured in the photo's own pixels, so a label must come back as the provider placed it — not as the line
    // builder turned and deskewed it. A page photographed on its side is the case where the two differ most.
    $page = PrintedPageTypesetter::fromModel($this->model, ['age' => '34'])->turned(1);
    $matched = $this->matcher->match($this->form, $this->version, [$page]);

    $sex = $matched['labels']['sex'];
    $female = $sex[0]['word'];
    $provided = array_values(array_filter($page->words, static fn (OcrWord $w): bool => $w->text === 'Female'))[0];

    expect(array_column($sex, 'value'))->toBe(['f', 'm'])
        ->and(array_column($sex, 'label'))->toBe(['Female', 'Male'])
        ->and(array_column($sex, 'page'))->toBe([0, 0])
        ->and(array_keys($matched['labels']))->toBe(['consent', 'sex', 'symptoms'])
        ->and($female->source)->toBe($provided)
        ->and([$female->x0, $female->y0])->not->toBe([$provided->x0, $provided->y0])
        ->and($matched['fields']['sex'])->not->toHaveKey('labels');
});

it('reads the layout off the running head, and tells old paper from a head that was not read (M143, R-d6546409)', function (): void {
    $pages = fn (array $options): array => [PrintedPageTypesetter::fromModel($this->model, [], $options)->page()];
    $stamp = strtolower((string) $this->model['schema_stamp']);

    expect($this->matcher->layoutOf($pages([]), $stamp))->toBe(['layout' => 4, 'evidence' => 'token'])
        // "Layout4" read as one word.
        ->and($this->matcher->layoutOf($pages(['run_together' => ['runhead']]), $stamp))->toBe(['layout' => 4, 'evidence' => 'token'])
        // Older paper, read for what it is; the job and the bake-off refuse it against the current number.
        ->and($this->matcher->layoutOf($pages(['layout' => 3]), $stamp))->toBe(['layout' => 3, 'evidence' => 'token'])
        ->and($this->matcher->layoutOf($pages(['layout' => 2]), $stamp))->toBe(['layout' => 2, 'evidence' => 'token'])
        ->and($this->matcher->layoutOf($pages(['layout' => 1]), $stamp))->toBe(['layout' => 1, 'evidence' => 'token'])
        // Layout-1 paper: the stamp's own line was legibly read, and no layout word is on it.
        ->and($this->matcher->layoutOf($pages(['layout' => null]), $stamp))->toBe(['layout' => null, 'evidence' => 'absent'])
        // A running head that was not read at all says nothing about the layout — never a refusal.
        ->and($this->matcher->layoutOf($pages(['layout' => null, 'stamp' => null]), null))->toBe(['layout' => null, 'evidence' => 'none'])
        ->and($this->matcher->layoutOf($pages(['layout' => 'Z']), $stamp))->toBe(['layout' => null, 'evidence' => 'garbled']);
});

it('knows all three footer sentences as printed text, so none is read as the last question\'s answer (R-6bbf9d73)', function (): void {
    // The fixture form has scanning switched off, so every page in this file carries the "switched off"
    // sentence inside `notes`' region — the happy path above already proves it stays out. The other two:
    $accepting = ocrMatchFields($this->matcher, $this->form, $this->version, [...$this->model, 'accepts_scans' => true], ocrMatchAnswers());
    $incompatible = ocrMatchFields($this->matcher, $this->form, $this->version, [...$this->model, 'ocr_compatible' => false], ocrMatchAnswers());

    expect($accepting['notes']['value'])->toBe('MILD FEVER FOR TWO DAYS')
        ->and($incompatible['notes']['value'])->toBe('MILD FEVER FOR TWO DAYS');
});

it('turns confidence into tiers and fills a value below the review threshold in, marked manual (D108)', function (): void {
    $fields = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ocrMatchAnswers(), ['confidence' => [
        'patient_name' => 0.95,
        'age' => 0.80,
        'notes' => 0.50,
    ]]);

    expect($fields['patient_name'])->toMatchArray(['tier' => 'auto', 'value' => 'JUAN DELA CRUZ', 'confidence' => 95])
        ->and($fields['age'])->toMatchArray(['tier' => 'review', 'value' => '34', 'confidence' => 80])
        ->and($fields['notes'])->toMatchArray(['tier' => 'manual', 'value' => 'MILD FEVER FOR TWO DAYS', 'text' => 'MILD FEVER FOR TWO DAYS']);
});

it('puts a value at exactly a threshold on the side the design names: 90 is auto, 70 is review', function (): void {
    $fields = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ocrMatchAnswers(), ['confidence' => [
        'patient_name' => 0.90,
        'age' => 0.70,
        'notes' => 0.69,
    ]]);

    expect($fields['patient_name'])->toMatchArray(['confidence' => 90, 'tier' => 'auto'])
        ->and($fields['age'])->toMatchArray(['confidence' => 70, 'tier' => 'review', 'value' => '34'])
        ->and($fields['notes'])->toMatchArray(['confidence' => 69, 'tier' => 'manual', 'value' => 'MILD FEVER FOR TWO DAYS']);
});

it('applies thresholds handed to it instead of the configured ones, and fills the value at every tier (M136, D108)', function (): void {
    $page = PrintedPageTypesetter::fromModel($this->model, ocrMatchAnswers(), ['confidence' => ['notes' => 0.40, 'age' => 0.92]])->page();

    $configured = $this->matcher->match($this->form, $this->version, [$page])['fields'];
    $zero = $this->matcher->match($this->form, $this->version, [$page], ['auto' => 0, 'review' => 0])['fields'];
    $strict = $this->matcher->match($this->form, $this->version, [$page], ['auto' => 95, 'review' => 91])['fields'];

    expect($configured['notes'])->toMatchArray(['confidence' => 40, 'tier' => 'manual', 'value' => 'MILD FEVER FOR TWO DAYS'])
        ->and($zero['notes'])->toMatchArray(['confidence' => 40, 'tier' => 'auto', 'value' => 'MILD FEVER FOR TWO DAYS'])
        ->and($configured['age'])->toMatchArray(['tier' => 'auto', 'value' => '34'])
        ->and($strict['age'])->toMatchArray(['confidence' => 92, 'tier' => 'review', 'value' => '34'])
        ->and($strict['notes'])->toMatchArray(['tier' => 'manual', 'value' => 'MILD FEVER FOR TWO DAYS']);
});

it('reads a letter O in a number box as a zero, and flags it for review whatever its confidence', function (): void {
    // Since layout 3 the number is written in an open box; the same letter-for-digit fixes apply to the text.
    $fields = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['age' => '3O']);

    expect($fields['age'])->toMatchArray(['state' => 'read', 'value' => '30', 'tier' => 'review', 'confidence' => 89]);
});

it('fills a number written with something beside it with the number it found, marked — Round 1 sheet 01 (D117)', function (): void {
    // The user's comment: a weight written "72." came back "72 .", not a number as it stands, and the box was left empty with
    // "Needs manual entry". Since `D117` the box gets the number, marked and never auto; only writing with no digit at all
    // stays unreadable. A whole-number question keeps the whole part of a decimal written in it.
    $stray = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['age' => '72 .']);
    $unit = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['age' => '35 YEARS OLD']);
    $part = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['age' => '41.5']);
    $none = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['age' => 'ABC']);

    expect($stray['age'])->toMatchArray(['state' => 'read', 'value' => '72', 'text' => '72 .', 'repaired' => true, 'tier' => 'review', 'confidence' => 89])
        ->and($unit['age'])->toMatchArray(['state' => 'read', 'value' => '35', 'repaired' => true])
        ->and($part['age'])->toMatchArray(['state' => 'read', 'value' => '41', 'repaired' => true])
        ->and($none['age'])->toMatchArray(['state' => 'unreadable', 'value' => null, 'text' => 'ABC'])
        ->and(array_key_exists('repaired', $none['age']))->toBeFalse();
});

it('fills a year read a digit short as it was read, and a time or a month past its last with the nearest, marked — Round 1 sheet 01 (D117)', function (): void {
    // The user chose it: "fill as read and let the user correct it". 12 / 11 / 190 is 0190-11-12 — the day and the month were
    // right, so only the year is retyped. A month over 12 beside a day that can be a month is the two written the other way.
    $short = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['visit_date' => ['12', '11', '190'], 'visit_time' => ['25', '61']]);
    $swapped = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['visit_date' => ['05', '13', '2026']]);

    expect($short['visit_date'])->toMatchArray(['state' => 'read', 'value' => '0190-11-12', 'text' => '12 11 190', 'repaired' => true])
        ->and($short['visit_date']['tier'])->not->toBe('auto')
        ->and($short['visit_time'])->toMatchArray(['state' => 'read', 'value' => '23:59', 'text' => '25 61', 'repaired' => true])
        ->and($swapped['visit_date'])->toMatchArray(['state' => 'read', 'value' => '2026-05-13', 'repaired' => true]);
});

it('drops a box wall read as a bar from an open-box answer, so a number or a phone written against the edge still reads (layout 3, D98)', function (): void {
    // A comb always dropped the wall glyphs; an open box's single left wall is new ink beside a digit string.
    // Without the drop the number would be unreadable and the phone would be STORED with its bar.
    $fields = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, ['age' => '|34', 'mobile' => '|0917 123 4567|']);

    expect($fields['age'])->toMatchArray(['state' => 'read', 'value' => '34', 'tier' => 'auto', 'confidence' => 98])
        ->and($fields['mobile'])->toMatchArray(['state' => 'read', 'value' => '0917 123 4567']);
});

it('reads a paragraph written over several lines of the long-text box as one answer, the lines joined (layout 3, R-d696ba9e)', function (): void {
    // `notes` has a max_length of 200, so its box is five lines tall; the pen uses four, then — on a second
    // sheet — six, spilling below the box. The region runs to the next anchor (here the footer), so both read;
    // the lines are joined with spaces, and the breaks are not kept (a nit filed by M144).
    $notes = collect($this->model['blocks'][0]['fields'])->firstWhere('key', 'notes');
    $four = "MILD FEVER FOR TWO DAYS\nNO COUGH\nAPPETITE NORMAL\nADVISED REST AND FLUIDS";
    $six = $four."\nREVIEW IN THREE DAYS\nREFER IF FEVER PERSISTS";

    $inside = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, [...ocrMatchAnswers(), 'notes' => $four]);
    $spilled = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, [...ocrMatchAnswers(), 'notes' => $six]);

    expect($notes['lines'])->toBe(5)
        ->and($inside['notes'])->toMatchArray(['state' => 'read', 'value' => 'MILD FEVER FOR TWO DAYS NO COUGH APPETITE NORMAL ADVISED REST AND FLUIDS'])
        ->and($spilled['notes']['value'])->toBe('MILD FEVER FOR TWO DAYS NO COUGH APPETITE NORMAL ADVISED REST AND FLUIDS REVIEW IN THREE DAYS REFER IF FEVER PERSISTS')
        ->and($inside['mobile']['value'])->toBe('0917 123 4567');
});

it('reads a yes/no written as a word, the shape of a sheet printed before this increment', function (): void {
    // Before M128 a yes/no printed a write-in box under the SAME checksum stamp, so old paper names this very
    // version. The page is set from the model as it was then — a ruled area, no options — and read against
    // the version as it is now.
    $old = $this->model;
    foreach ($old['blocks'] as $b => $block) {
        foreach ($block['fields'] as $f => $row) {
            if ($row['key'] === 'consent') {
                $old['blocks'][$b]['fields'][$f] = [...$row, 'area' => 'ruled', 'options' => []];
            }
        }
    }

    $yes = ocrMatchFields($this->matcher, $this->form, $this->version, $old, [...ocrMatchAnswers(), 'consent' => 'YES']);
    $no = ocrMatchFields($this->matcher, $this->form, $this->version, $old, [...ocrMatchAnswers(), 'consent' => 'NO']);
    // `D117`: a word a letter off is the nearest of them, marked; a word near none of them stays unreadable.
    $near = ocrMatchFields($this->matcher, $this->form, $this->version, $old, [...ocrMatchAnswers(), 'consent' => 'YEB']);
    $far = ocrMatchFields($this->matcher, $this->form, $this->version, $old, [...ocrMatchAnswers(), 'consent' => 'MAYBE']);

    expect($yes['consent'])->toMatchArray(['state' => 'read', 'value' => true])
        ->and(array_key_exists('repaired', $yes['consent']))->toBeFalse()
        ->and($no['consent'])->toMatchArray(['state' => 'read', 'value' => false])
        ->and($near['consent'])->toMatchArray(['state' => 'read', 'value' => true, 'text' => 'YEB', 'repaired' => true])
        ->and($far['consent'])->toMatchArray(['state' => 'unreadable', 'value' => null]);
});

it('reads the version off the page stamp, a superseded one included, and says when it could not', function (): void {
    $v1 = (new FormVersion)->forceFill(['version_number' => 1, 'checksum' => 'aaaa1111'.str_repeat('0', 56)]);
    $v2 = (new FormVersion)->forceFill(['version_number' => 2, 'checksum' => 'bbbb2222'.str_repeat('0', 56)]);
    $stamped = static fn (?string $stamp): array => [PrintedPageTypesetter::fromModel(test()->model, [], ['stamp' => $stamp])->page()];

    $exact = $this->matcher->resolveVersion($stamped('aaaa1111'), [$v2, $v1], $v2);
    $near = $this->matcher->resolveVersion($stamped('aaaa1117'), [$v2, $v1], $v2);
    $none = $this->matcher->resolveVersion($stamped(null), [$v2, $v1], $v2);

    expect($exact['version'])->toBe($v1)->and($exact['matched_by'])->toBe('stamp')
        ->and($near['version'])->toBe($v1)->and($near['matched_by'])->toBe('stamp_near')
        ->and($none['version'])->toBe($v2)->and($none['matched_by'])->toBe('unconfirmed');
});

it('reads what was written for a question that takes its choices from another form, as the answer (M133, D85)', function (): void {
    // A linked list is live, so the blank sheet prints no boxes for it — the template's empty branch draws a write-in
    // box — and what the enumerator writes IS the answer: `D85`, the text shown. Before M133 that writing came back
    // `unreadable`, because the choices reader found no option labels to look for.
    (new RolePermissionSeeder)->run();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    enterTenant($this->tenant->id, $this->user->id);
    makeActiveMember($this->user, 'admin');

    $source = app(FormService::class)->create($this->tenant, $this->user, 'Facility Register');
    addFormField($source->draftVersion, $this->user, 'facility_name', FieldType::ShortText, 1);
    app(PublishService::class)->publish($source->refresh(), $this->user);
    app(FormService::class)->setDataSharing($source->refresh(), true, null, $this->user);

    $form = app(FormService::class)->create($this->tenant, $this->user, 'Referral');
    addFormField($form->draftVersion, $this->user, 'patient_name', FieldType::ShortText, 1, ['label' => 'Patient name']);
    addFormField($form->draftVersion, $this->user, 'facility', FieldType::Dropdown, 2, ['label' => 'Facility', 'config' => [
        'options' => [], 'options_source' => ['form_id' => $source->id, 'field_key' => 'facility_name'],
    ]]);
    $version = app(PublishService::class)->publish($form->refresh(), $this->user);
    $model = app(BlankFormPrintPresenter::class)->present($form->refresh(), $version);

    // The paper as printed: the linked question's area is a write-in box.
    $printed = $model;
    foreach ($printed['blocks'] as $b => $block) {
        foreach ($block['fields'] as $i => $row) {
            if ($row['key'] === 'facility') {
                expect($row['options'])->toBe([]);
                $printed['blocks'][$b]['fields'][$i] = [...$row, 'area' => 'ruled'];
            }
        }
    }

    $fields = ocrMatchFields($this->matcher, $form->refresh(), $version, $printed, ['patient_name' => 'ANA REYES', 'facility' => 'SAN JOSE RHU']);

    // Its row is a `choices` area with no options, and the paper gave it a write-in box: nothing there was ticked (R-d2467239).
    expect($fields['facility'])->toMatchArray(['state' => 'read', 'value' => 'SAN JOSE RHU', 'ticks' => false]);
});

it('reads what was written for a multiple choice that takes its choices from another form, as a list (M184)', function (): void {
    (new RolePermissionSeeder)->run();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    enterTenant($this->tenant->id, $this->user->id);
    makeActiveMember($this->user, 'admin');

    $source = app(FormService::class)->create($this->tenant, $this->user, 'Facility Register');
    addFormField($source->draftVersion, $this->user, 'facility_name', FieldType::ShortText, 1);
    app(PublishService::class)->publish($source->refresh(), $this->user);
    app(FormService::class)->setDataSharing($source->refresh(), true, null, $this->user);

    $form = app(FormService::class)->create($this->tenant, $this->user, 'Referral');
    addFormField($form->draftVersion, $this->user, 'patient_name', FieldType::ShortText, 1, ['label' => 'Patient name']);
    addFormField($form->draftVersion, $this->user, 'facilities', FieldType::MultiSelect, 2, ['label' => 'Facilities', 'config' => [
        'options' => [], 'options_source' => ['form_id' => $source->id, 'field_key' => 'facility_name'],
    ]]);
    $version = app(PublishService::class)->publish($form->refresh(), $this->user);
    $printed = app(BlankFormPrintPresenter::class)->present($form->refresh(), $version);
    foreach ($printed['blocks'] as $b => $block) {
        foreach ($block['fields'] as $i => $row) {
            if ($row['key'] === 'facilities') {
                expect($row['options'])->toBe([]);
                $printed['blocks'][$b]['fields'][$i] = [...$row, 'area' => 'ruled'];
            }
        }
    }

    $fields = ocrMatchFields($this->matcher, $form->refresh(), $version, $printed, ['patient_name' => 'ANA REYES', 'facilities' => 'SAN JOSE RHU, POBLACION BHS']);

    // One choice per comma: a multiple choice's answer is a list, never one string.
    expect($fields['facilities'])->toMatchArray(['state' => 'read', 'value' => ['SAN JOSE RHU', 'POBLACION BHS'], 'ticks' => false]);
});

it('reads a one-word answer that is a word of the footer below it, instead of dropping it as printed text (R-5d7128da)', function (): void {
    // The footer lands in the last question's region, and both of these sentences contain "form". The match used to be any
    // substring of four letters or more, so a real "FORM" in the box read as printed text and the question as blank.
    $switchedOff = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, [...ocrMatchAnswers(), 'notes' => 'FORM']);
    $accepting = ocrMatchFields($this->matcher, $this->form, $this->version, [...$this->model, 'accepts_scans' => true], [...ocrMatchAnswers(), 'notes' => 'FORM']);

    expect($switchedOff['notes'])->toMatchArray(['state' => 'read', 'value' => 'FORM'])
        ->and($accepting['notes'])->toMatchArray(['state' => 'read', 'value' => 'FORM']);
});

it('still drops the last word of a wrapped hint that lands alone on its own line (R-5d7128da)', function (): void {
    // Eighteen four-letter words fill the hint's first printed line, so "carefully" wraps alone onto the second. A wrapped
    // piece of printed text is a run of whole words, and a one-word piece can only be the text's last word.
    $hint = 'Copy each name from your card into this with care then sign here once more when done only carefully';
    $form = app(FormService::class)->create($this->tenant, $this->user, 'Hinted');
    addFormField($form->draftVersion, $this->user, 'full_name', FieldType::ShortText, 1, ['label' => 'Full name', 'hint' => $hint]);
    $version = app(PublishService::class)->publish($form->refresh(), $this->user);
    $form = $form->refresh();
    $model = app(BlankFormPrintPresenter::class)->present($form, $version);

    $page = PrintedPageTypesetter::fromModel($model, ['full_name' => 'JUAN DELA CRUZ'])->page();
    $tails = array_values(array_filter($page->words, static fn (OcrWord $w): bool => $w->text === 'carefully'));
    $sameLine = array_filter($page->words, static fn (OcrWord $w): bool => abs($w->y0 - $tails[0]->y0) < 0.001);

    // The fixture is what it claims: the hint's last word sits alone on its line.
    expect($tails)->toHaveCount(1)
        ->and($sameLine)->toHaveCount(1);

    $fields = $this->matcher->match($form, $version, [$page])['fields'];

    expect($fields['full_name'])->toMatchArray(['state' => 'read', 'value' => 'JUAN DELA CRUZ']);
});

it('matches a longer line to printed text only on whole words (R-5d7128da)', function (): void {
    // "his form" sits inside the footer's "this form", but it starts in the middle of a printed word, so it cannot be a
    // piece the footer wrapped into. A run of whole printed words is still dropped; only line positions could tell those apart.
    $fields = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, [...ocrMatchAnswers(), 'notes' => 'HIS FORM']);

    expect($fields['notes'])->toMatchArray(['state' => 'read', 'value' => 'HIS FORM']);
});

/**
 * A published one-off form, its print model, and the matcher's read of one typeset page of it (M285).
 *
 * @param  list<array{0: string, 1: FieldType, 2: array<string, mixed>}>  $fields  key, type, extra
 * @param  array<string, string|list<string>>  $answers
 * @param  array<string, mixed>  $options
 * @return array<string, array<string, mixed>>
 */
function ocrMatchOneOff(Tenant $tenant, User $user, array $fields, array $answers, array $options = []): array
{
    $form = app(FormService::class)->create($tenant, $user, 'One-off');
    foreach ($fields as $i => [$key, $type, $extra]) {
        addFormField($form->draftVersion, $user, $key, $type, $i + 1, $extra);
    }
    $version = app(PublishService::class)->publish($form->refresh(), $user);
    $form = $form->refresh();
    $model = app(BlankFormPrintPresenter::class)->present($form, $version);
    $page = PrintedPageTypesetter::fromModel($model, $answers, $options)->page();

    return app(PrintedFormMatcher::class)->match($form, $version, [$page])['fields'];
}

it('reads an answer that repeats a run of the footer below it, because the footer was read there in full (R-23f29a9e)', function (): void {
    // The row's own example. "this form" is a run of whole words of both footer sentences, so until M285 a written "THIS FORM"
    // read as printed text and the question as blank — though the footer itself sat on the lines below, read in full.
    $switchedOff = ocrMatchFields($this->matcher, $this->form, $this->version, $this->model, [...ocrMatchAnswers(), 'notes' => 'THIS FORM']);
    $accepting = ocrMatchFields($this->matcher, $this->form, $this->version, [...$this->model, 'accepts_scans' => true], [...ocrMatchAnswers(), 'notes' => 'THIS FORM']);

    expect($switchedOff['notes'])->toMatchArray(['state' => 'read', 'value' => 'THIS FORM'])
        ->and($accepting['notes'])->toMatchArray(['state' => 'read', 'value' => 'THIS FORM']);
});

it('reads an answer that repeats the end of a footer sentence the sheet did not print (R-23f29a9e)', function (): void {
    // The footer prints ONE of three sentences, and the matcher knows all three because paper outlives the scanning setting.
    // Once the sheet's own sentence is found, the other two are not on it: "keyed in" ends both of those.
    $fields = ocrMatchFields($this->matcher, $this->form, $this->version, [...$this->model, 'accepts_scans' => true], [...ocrMatchAnswers(), 'notes' => 'KEYED IN']);

    expect($fields['notes'])->toMatchArray(['state' => 'read', 'value' => 'KEYED IN']);
});

it('reads an answer that repeats a run of its own hint, written in the box below it (R-23f29a9e)', function (): void {
    $fields = ocrMatchOneOff($this->tenant, $this->user, [
        ['facility', FieldType::ShortText, ['label' => 'Facility attended', 'hint' => 'Write its name, for example the rural health unit']],
        ['age', FieldType::Integer, ['label' => 'Age']],
    ], ['facility' => 'RURAL HEALTH UNIT', 'age' => '34']);

    expect($fields['facility'])->toMatchArray(['state' => 'read', 'value' => 'RURAL HEALTH UNIT'])
        ->and($fields['age'])->toMatchArray(['state' => 'read', 'value' => '34']);
});

it('reads an answer that repeats a run of the note printed after it, and still drops the note (R-23f29a9e)', function (): void {
    $fields = ocrMatchOneOff($this->tenant, $this->user, [
        ['referred_to', FieldType::ShortText, ['label' => 'Referred to']],
        ['referral_note', FieldType::Note, ['label' => 'A referral to the municipal health office is signed by the head nurse before the patient leaves the unit.']],
        ['age', FieldType::Integer, ['label' => 'Age']],
    ], ['referred_to' => 'MUNICIPAL HEALTH OFFICE', 'age' => '34']);

    expect($fields['referred_to'])->toMatchArray(['state' => 'read', 'value' => 'MUNICIPAL HEALTH OFFICE'])
        ->and($fields['age'])->toMatchArray(['state' => 'read', 'value' => '34']);
});

it('keeps the old rule for a region the next question was not found in, so that question\'s hint is still printed text (R-23f29a9e)', function (): void {
    // With `barangay` found by neither its key nor its label, `patient_name`'s region runs on through `barangay`'s hint. Where
    // each printed line sits is not known there, so every printed string is dropped wherever it is, as before M285.
    // The question numbers are left off: a question found by neither keeps its printed "2." in the region above, which is
    // the not-found case itself (measured, M285) and no printed string this rule reads.
    $fields = ocrMatchOneOff($this->tenant, $this->user, [
        ['patient_name', FieldType::ShortText, ['label' => 'Patient name']],
        ['barangay', FieldType::ShortText, ['label' => 'Barangay', 'hint' => 'Write the barangay as it appears on the ID']],
        ['age', FieldType::Integer, ['label' => 'Age']],
    ], ['patient_name' => 'JUAN DELA CRUZ', 'age' => '34'], ['omit_keys' => ['barangay'], 'omit_labels' => ['barangay'], 'omit_numbers' => true]);

    expect($fields['barangay']['state'])->toBe('not_found')
        ->and($fields['patient_name'])->toMatchArray(['state' => 'read', 'value' => 'JUAN DELA CRUZ']);
});

it('drops the next section\'s heading, "(if applicable)" and all, and its description from the answer above them (M285)', function (): void {
    // Found building R-23f29a9e. The paper prints a conditional section's heading as "Pregnancy (if applicable)" and a repeat's
    // with its number, while the matcher knew the label alone, so the heading line was neither near it nor a run of it, and it
    // read as the end of the answer above. The typesetter printed the label alone too, so no case here had ever seen it.
    $field = static fn (string $key, string $section, int $sequence, string $label): array => [
        'key' => $key, 'section_key' => $section, 'field_type' => 'short_text', 'config' => [], 'label' => $label,
        'label_translations' => null, 'hint' => null, 'hint_translations' => null, 'is_required' => RequiredMode::Optional->value,
        'relevant_expression' => null, 'sequence' => $sequence, 'section_sequence' => $sequence, 'validations' => [],
    ];
    $form = new Form(['title' => 'Visit', 'description' => null, 'default_locale' => 'en']);
    $version = new FormVersion(['version_number' => 1, 'schema_snapshot' => [
        'sections' => [
            ['key' => 'patient', 'label' => 'Patient', 'sequence' => 1, 'is_repeatable' => false, 'relevant_expression' => null],
            ['key' => 'pregnancy', 'label' => 'Pregnancy', 'description' => 'Ask only a woman aged 15 to 49 about her current pregnancy.', 'sequence' => 2, 'is_repeatable' => false, 'relevant_expression' => '${sex} = "f"'],
        ],
        'fields' => [$field('full_name', 'patient', 1, 'Full name'), $field('clinic', 'pregnancy', 2, 'Prenatal clinic')],
    ]]);
    $model = app(BlankFormPrintPresenter::class)->present($form, $version);
    $page = PrintedPageTypesetter::fromModel($model, ['full_name' => 'JUAN DELA CRUZ', 'clinic' => 'SAN JOSE RHU'])->page();

    $fields = $this->matcher->match($form, $version, [$page])['fields'];

    expect(array_column($model['blocks'], 'conditional'))->toBe([false, true])
        ->and($fields['full_name'])->toMatchArray(['state' => 'read', 'value' => 'JUAN DELA CRUZ'])
        ->and($fields['clinic'])->toMatchArray(['state' => 'read', 'value' => 'SAN JOSE RHU']);
});

it('reads a note printed after a question as printed text, never as that question’s answer (M245, R-c083b711)', function (): void {
    $form = app(FormService::class)->create($this->tenant, $this->user, 'Noted');
    $draft = $form->draftVersion;
    addFormField($draft, $this->user, 'first_name', FieldType::ShortText, 1, ['label' => 'First name']);
    addFormField($draft, $this->user, 'drink', FieldType::ShortText, 2, ['label' => 'Usual drink']);
    addFormField($draft, $this->user, 'about', FieldType::Note, 3, ['label' => 'About the visit', 'config' => ['content' => [
        ['type' => 'paragraph', 'spans' => [['text' => 'Bring enough clean water']]],
        ['type' => 'list', 'style' => 'numbered', 'items' => [['spans' => [['text' => 'Wear a mask']]], ['spans' => [['text' => 'Fast overnight']]]]],
        ['type' => 'details', 'summary' => 'More about this visit', 'blocks' => [['type' => 'paragraph', 'spans' => [['text' => 'Read the clinic leaflet']]]]],
    ]]]);
    addFormField($draft, $this->user, 'city', FieldType::ShortText, 4, ['label' => 'City']);
    $version = app(PublishService::class)->publish($form->refresh(), $this->user);
    $form = $form->refresh();
    $model = app(BlankFormPrintPresenter::class)->present($form, $version);

    // "WATER" is the note's last word too. The note lands in `drink`'s region, so it is printed text THERE only: the same
    // word written in `first_name`'s box is an answer.
    $page = PrintedPageTypesetter::fromModel($model, ['first_name' => 'WATER', 'drink' => 'TEA', 'city' => 'MANILA'])->page();
    $fields = $this->matcher->match($form, $version, [$page])['fields'];

    expect($fields['drink'])->toMatchArray(['state' => 'read', 'value' => 'TEA'])
        ->and($fields['first_name'])->toMatchArray(['state' => 'read', 'value' => 'WATER'])
        ->and($fields['city'])->toMatchArray(['state' => 'read', 'value' => 'MANILA']);
});
