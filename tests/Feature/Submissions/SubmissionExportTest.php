<?php

declare(strict_types=1);

use App\Enums\FieldType;
use App\Enums\RequiredMode;
use App\Enums\ResourceCapacity;
use App\Enums\SubmissionStatus;
use App\Models\Form;
use App\Models\FormField;
use App\Models\FormSection;
use App\Models\FormVersion;
use App\Models\Submission;
use App\Models\SubmissionAnswer;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Forms\FormService;
use App\Services\Forms\PublishService;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| Increment F7 — streamed CSV/XLSX export keyed on the stable form_fields.key: column resolution +
| value formatting, cross-version union-by-key, XLSX round-trip, and export authorization.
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

/**
 * Parse a captured CSV string into rows of cells.
 *
 * @return list<list<string>>
 */
function csvRows(string $csv): array
{
    $csv = (string) preg_replace('/^\xEF\xBB\xBF/', '', $csv); // strip openspout's Excel-friendly UTF-8 BOM
    $lines = array_values(array_filter(explode("\n", trim($csv)), fn (string $l): bool => $l !== ''));

    return array_map(fn (string $line): array => str_getcsv($line, escape: ''), $lines);
}

it('streams a CSV keyed on field labels with resolved values', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = publishedInboxForm($tenant, $owner);
    seedInboxSubmission($form, $owner, SubmissionStatus::Submitted, [
        'full_name' => 'Ada Lovelace', 'color' => 'r', 'hobbies' => ['read', 'run'], 'subscribe' => true,
    ]);

    $csv = $this->actingAs($owner)
        ->get("http://acme.meridian.test/forms/{$form->id}/submissions/export?format=csv")
        ->assertOk()
        ->streamedContent();

    $rows = csvRows($csv);
    $header = $rows[0];
    $data = $rows[1];

    expect($header)->toContain('Submission ID', 'Status', 'Full name', 'Color', 'Hobbies', 'Subscribe');

    $col = fn (string $label): int => array_search($label, $header, true);
    expect($data[$col('Full name')])->toBe('Ada Lovelace')
        ->and($data[$col('Color')])->toBe('Red')
        ->and($data[$col('Hobbies')])->toBe('Reading; Running')
        ->and($data[$col('Subscribe')])->toBe('Yes')
        ->and($data[$col('Status')])->toBe('Submitted');
});

it('unions columns across versions so no field is dropped', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');

    $form = publishedInboxForm($tenant, $owner); // v1
    $v1 = FormVersion::findOrFail($form->current_published_version_id);

    // Publish a v2 that adds a `notes` field.
    addFormField($form->draftVersion, $owner, 'notes', FieldType::ShortText, 4);
    app(PublishService::class)->publish($form->refresh(), $owner);
    $form->refresh();

    // One submission against each version.
    $v1sub = Submission::factory()->forVersion($v1)->create([
        'status' => SubmissionStatus::Submitted, 'respondent_user_id' => $owner->id, 'submitted_at' => now(),
    ]);
    SubmissionAnswer::factory()->forSubmission($v1sub)->create(['answers' => ['full_name' => 'V1 Person', 'color' => 'b']]);
    seedInboxSubmission($form, $owner, SubmissionStatus::Submitted, ['full_name' => 'V2 Person', 'notes' => 'A note']);

    $rows = csvRows($this->actingAs($owner)
        ->get("http://acme.meridian.test/forms/{$form->id}/submissions/export?format=csv")
        ->streamedContent());

    $header = $rows[0];
    expect($header)->toContain('Notes'); // the v2-only column exists

    $byName = collect($rows)->slice(1)->keyBy(fn (array $r): string => $r[array_search('Full name', $header, true)]);
    $notesCol = array_search('Notes', $header, true);
    expect($byName['V1 Person'][$notesCol])->toBe('')   // v1 submission has no `notes` → blank cell
        ->and($byName['V2 Person'][$notesCol])->toBe('A note');
});

it('scopes the export to the form\'s own submissions', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $formA = publishedInboxForm($tenant, $owner, 'Form A');
    $formB = publishedInboxForm($tenant, $owner, 'Form B');
    seedInboxSubmission($formA, $owner, SubmissionStatus::Submitted, ['full_name' => 'A1']);
    seedInboxSubmission($formA, $owner, SubmissionStatus::Submitted, ['full_name' => 'A2']);
    seedInboxSubmission($formB, $owner, SubmissionStatus::Submitted, ['full_name' => 'B1']);

    $rows = csvRows($this->actingAs($owner)
        ->get("http://acme.meridian.test/forms/{$formA->id}/submissions/export?format=csv")
        ->streamedContent());

    expect($rows)->toHaveCount(3); // header + 2 Form-A rows (Form B excluded)
});

it('applies the status filter to the export', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = publishedInboxForm($tenant, $owner);
    seedInboxSubmission($form, $owner, SubmissionStatus::Submitted, ['full_name' => 'Pending']);
    seedInboxSubmission($form, $owner, SubmissionStatus::Approved, ['full_name' => 'Done']);

    $rows = csvRows($this->actingAs($owner)
        ->get("http://acme.meridian.test/forms/{$form->id}/submissions/export?format=csv&status=approved")
        ->streamedContent());

    expect($rows)->toHaveCount(2); // header + the one approved row
});

it('streams a valid XLSX that round-trips through the reader', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = publishedInboxForm($tenant, $owner);
    seedInboxSubmission($form, $owner, SubmissionStatus::Submitted, ['full_name' => 'Ada Lovelace', 'color' => 'g']);

    $binary = $this->actingAs($owner)
        ->get("http://acme.meridian.test/forms/{$form->id}/submissions/export?format=xlsx")
        ->assertOk()
        ->streamedContent();

    $path = tempnam(sys_get_temp_dir(), 'mds').'.xlsx';
    file_put_contents($path, $binary);

    $reader = new XlsxReader;
    $reader->open($path);
    $rows = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = $row->toArray();
        }
        break;
    }
    $reader->close();
    @unlink($path);

    expect($rows[0])->toContain('Full name', 'Color')
        ->and($rows[1])->toContain('Ada Lovelace', 'Green');
});

it('forbids a Viewer from exporting and confines an Editor to their own forms', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    $mine = publishedInboxForm($tenant, $owner, 'Mine');
    $other = publishedInboxForm($tenant, $owner, 'Other');

    // Viewer holds submissions.view but NOT submissions.export → 403.
    $viewer = User::factory()->create();
    enterTenant($tenant->id, $viewer->id);
    makeActiveMember($viewer, 'viewer');
    $this->actingAs($viewer)
        ->get("http://acme.meridian.test/forms/{$mine->id}/submissions/export?format=csv")
        ->assertForbidden();

    // Editor can export a form they collaborate on, but not one they don't.
    $editor = User::factory()->create();
    enterTenant($tenant->id, $editor->id);
    makeActiveMember($editor, 'form_editor');
    makeCollaborator($mine, $editor, ResourceCapacity::Editor);

    $this->actingAs($editor)
        ->get("http://acme.meridian.test/forms/{$mine->id}/submissions/export?format=csv")
        ->assertOk();
    $this->actingAs($editor)
        ->get("http://acme.meridian.test/forms/{$other->id}/submissions/export?format=csv")
        ->assertForbidden();
});

/*
| Spreadsheet formula injection (Increment I8c) â€” the threat model's last **Open** row.
|
| A respondent's answer travels through this product as an inert string and becomes EXECUTABLE the moment
| a reviewer opens the exported file, on the reviewer's machine, with the reviewer's privileges. The fix
| lives at the writer boundary (SpreadsheetCell), so this test asserts the boundary rather than the helper
| â€” the unit test already covers the vectors; this one proves the wrapper is actually wired to the sink.
*/

it('neutralises a formula-injection payload in a respondent answer', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = publishedInboxForm($tenant, $owner);
    seedInboxSubmission($form, $owner, SubmissionStatus::Submitted, [
        'full_name' => '=cmd|\' /C calc\'!A0',
        'color' => 'r',
    ]);

    $csv = $this->actingAs($owner)
        ->get("http://acme.meridian.test/forms/{$form->id}/submissions/export?format=csv")
        ->assertOk()
        ->streamedContent();

    $rows = csvRows($csv);
    $col = array_search('Full name', $rows[0], true);

    // The apostrophe is what tells every major spreadsheet "this is text, do not evaluate it".
    expect($rows[1][$col])->toBe('\'=cmd|\' /C calc\'!A0');
});

it('leaves a negative number a number in the export', function (): void {
    // âš ï¸ THE OTHER HALF, AND THE ONE THAT WOULD SHIP AS A DATA-INTEGRITY BUG. `-5` starts with a
    // dangerous character and is an ordinary answer; prefixing it would turn every negative figure in
    // every export into literal text and break the sums a reviewer builds on top of it.
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = publishedInboxForm($tenant, $owner);
    seedInboxSubmission($form, $owner, SubmissionStatus::Submitted, [
        'full_name' => '-5',
        'color' => 'r',
    ]);

    $csv = $this->actingAs($owner)
        ->get("http://acme.meridian.test/forms/{$form->id}/submissions/export?format=csv")
        ->assertOk()
        ->streamedContent();

    $rows = csvRows($csv);
    $col = array_search('Full name', $rows[0], true);

    expect($rows[1][$col])->toBe('-5');
});

/*
|--------------------------------------------------------------------------
| M146 (`R-6c0f0e56`, `D100` A) — a repeat group's answers reach the spreadsheet.
|--------------------------------------------------------------------------
| Instances are stored under the SECTION key as a list of objects; until M146 the projector read every member at the
| top level and wrote blanks on every channel (the export, Google Sheets, Airtable, the automation webhook). D100 A:
| one row per response, each member's instances joined with ` | ` IN POSITION — an instance that left the member blank
| still contributes a part, so `Kid A | Kid B` beside ` | Cooking` says which kid cooks — and a multi-select inside
| one instance keeps its own `; `. A cell whose every part is empty is `''`. The column keys stay the raw member
| keys: a Sheets or Airtable mapping persists them.
|
| ⚠️ Helpers are prefixed `exportRepeat*`: Pest loads every test file into one process.
*/

/** A published form: a required name, then a repeatable "Kids" section with a short-text and a multi-select member. */
function exportRepeatForm(Tenant $tenant, User $owner): Form
{
    $form = app(FormService::class)->create($tenant, $owner, 'Household');
    $draft = $form->draftVersion;
    addFormField($draft, $owner, 'full_name', FieldType::ShortText, 0, ['is_required' => RequiredMode::Required]);
    $kids = FormSection::create([
        'form_version_id' => $draft->id, 'key' => 'kids', 'label' => 'Kids', 'sequence' => 1,
        'is_repeatable' => true, 'min_instances' => 0, 'max_instances' => 5,
    ]);
    addFormField($draft, $owner, 'kid_name', FieldType::ShortText, 2, ['form_section_id' => $kids->id]);
    addFormField($draft, $owner, 'kid_hobbies', FieldType::MultiSelect, 3, ['form_section_id' => $kids->id, 'config' => ['options' => [
        ['value' => 'read', 'label' => 'Reading'], ['value' => 'run', 'label' => 'Running'], ['value' => 'cook', 'label' => 'Cooking'],
    ]]]);
    app(PublishService::class)->publish($form->refresh(), $owner);

    return $form->refresh();
}

/**
 * The export's data rows, each keyed by its header label, in the export's own order.
 *
 * @return list<array<string, string>>
 */
function exportRepeatRows(User $owner, Form $form): array
{
    $rows = csvRows(test()->actingAs($owner)
        ->get("http://acme.meridian.test/forms/{$form->id}/submissions/export?format=csv")
        ->assertOk()
        ->streamedContent());
    $header = array_shift($rows);

    return array_map(fn (array $row): array => array_combine($header, $row), $rows);
}

it('joins a repeat group’s instances into one cell per member, keeping a multi-select’s own join inside each', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = exportRepeatForm($tenant, $owner);
    seedInboxSubmission($form, $owner, SubmissionStatus::Submitted, [
        'full_name' => 'Ada Lovelace',
        'kids' => [['kid_name' => 'Kid A', 'kid_hobbies' => ['read', 'run']], ['kid_name' => 'Kid B', 'kid_hobbies' => ['cook']]],
    ]);

    [$row] = exportRepeatRows($owner, $form);

    expect($row['Full name'])->toBe('Ada Lovelace')
        ->and($row['Kid name'])->toBe('Kid A | Kid B')
        ->and($row['Kid hobbies'])->toBe('Reading; Running | Cooking');
});

it('keeps an instance’s position when it leaves a member blank, so the columns still line up', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = exportRepeatForm($tenant, $owner);
    seedInboxSubmission($form, $owner, SubmissionStatus::Submitted, [
        'full_name' => 'Ada Lovelace',
        'kids' => [['kid_name' => 'Kid A'], ['kid_name' => 'Kid B', 'kid_hobbies' => ['cook']]],
    ]);

    [$row] = exportRepeatRows($owner, $form);

    expect($row['Kid name'])->toBe('Kid A | Kid B')
        ->and($row['Kid hobbies'])->toBe(' | Cooking');
});

it('writes an empty cell for a member no instance answered, and for a response with no instances at all', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = exportRepeatForm($tenant, $owner);
    seedInboxSubmission($form, $owner, SubmissionStatus::Submitted, ['full_name' => 'No kids']);
    seedInboxSubmission($form, $owner, SubmissionStatus::Submitted, [
        'full_name' => 'Quiet kids', 'kids' => [['kid_name' => 'Kid A'], ['kid_name' => 'Kid B']],
    ]);

    [$none, $quiet] = exportRepeatRows($owner, $form);

    // Not ' | ' for two blank parts: a cell with nothing in it is blank, as every other empty answer is.
    expect($none['Full name'])->toBe('No kids')
        ->and($none['Kid name'])->toBe('')
        ->and($none['Kid hobbies'])->toBe('')
        ->and($quiet['Kid name'])->toBe('Kid A | Kid B')
        ->and($quiet['Kid hobbies'])->toBe('');
});

it('heads a column the current version no longer asks "removed from the form in version N", and keeps its answers (M172, D133)', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');

    $form = publishedInboxForm($tenant, $owner); // v1 asks `color`
    seedInboxSubmission($form, $owner, SubmissionStatus::Submitted, ['full_name' => 'Before', 'color' => 'b']);

    FormField::query()->where('form_version_id', $form->draft_version_id)->where('key', 'color')->firstOrFail()->delete();
    app(PublishService::class)->publish($form->refresh(), $owner); // v2 no longer asks it
    $form->refresh();
    seedInboxSubmission($form, $owner, SubmissionStatus::Submitted, ['full_name' => 'After']);

    $rows = csvRows($this->actingAs($owner)
        ->get("http://acme.meridian.test/forms/{$form->id}/submissions/export?format=csv")
        ->streamedContent());

    $header = $rows[0];
    $retired = array_search('Color (removed from the form in version 2)', $header, true);
    expect($retired)->not->toBeFalse()
        ->and(in_array('Full name', $header, true))->toBeTrue(); // a question still asked keeps its plain header

    $byName = collect($rows)->slice(1)->keyBy(fn (array $r): string => $r[array_search('Full name', $header, true)]);
    expect($byName['Before'][$retired])->toBe('Blue')
        ->and($byName['After'][$retired])->toBe('');
});

/*
| M262 (`R-565abf19`) — the export lists responses in the order they were SENT, as the inbox does since M146.
| It read `->orderBy('id')`, and a promoted draft keeps the uuidv7 id its first save minted, so a response resumed from
| a week-old draft sat a week up the sheet while its Submitted column said today. Drafts, never sent, come last.
|
| ⚠️ The stream also reads in ONE snapshot now, and this file cannot see that half: RefreshDatabase's outer transaction
| has already run a statement, so the exporter's `set transaction isolation level repeatable read` correctly declines
| here, as `TemplateSnapshotIsolationTest` records for its twin. Why it is needed — offset paging over a key that moves
| duplicates a row and drops another — was measured with two connections, and is in `M262`'s claim.
|
| Helpers are prefixed `exportOrder*`: Pest loads every test file into one process.
*/

/**
 * The column of Submission IDs, data rows only, in the order the export wrote them.
 *
 * @return list<string>
 */
function exportOrderIds(TestCase $test, User $owner, Form $form): array
{
    $rows = csvRows($test->actingAs($owner)
        ->get("http://acme.meridian.test/forms/{$form->id}/submissions/export?format=csv")
        ->assertOk()
        ->streamedContent());

    $idCol = array_search('Submission ID', $rows[0], true);

    return array_values(array_map(static fn (array $row): string => $row[$idCol], array_slice($rows, 1)));
}

it('lists a response finished from a draft by when it was sent, not when it was started (M262, R-565abf19)', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = publishedInboxForm($tenant, $owner);

    // B is started first, so its id is older; A is sent at 10:00; B is sent at 10:01 — the write
    // `SubmissionDraftService::promote()` makes on the same row.
    $t0 = CarbonImmutable::parse('2026-08-01 10:00:00');
    $b = seedCountableAt($form, $t0->subHour(), SubmissionStatus::Draft);
    $a = seedCountableAt($form, $t0);
    $b->forceFill(['status' => SubmissionStatus::Submitted, 'submitted_at' => $t0->addMinute(), 'draft_expires_at' => null])->save();

    // Anti-vacuity: an order by id would put B first.
    expect(strcmp((string) $b->id, (string) $a->id) < 0)->toBeTrue();

    expect(exportOrderIds($this, $owner, $form))->toBe([(string) $a->id, (string) $b->id]);
});

it('lists a draft that was never sent after every sent response (M262, R-565abf19)', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = publishedInboxForm($tenant, $owner);

    $t0 = CarbonImmutable::parse('2026-08-01 10:00:00');
    $draft = seedCountableAt($form, $t0->subHour(), SubmissionStatus::Draft);
    $later = seedCountableAt($form, $t0->addMinute());
    $earlier = seedCountableAt($form, $t0);

    expect($draft->submitted_at)->toBeNull()
        ->and(exportOrderIds($this, $owner, $form))->toBe([(string) $earlier->id, (string) $later->id, (string) $draft->id]);
});
