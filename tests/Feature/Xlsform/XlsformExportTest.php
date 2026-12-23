<?php

declare(strict_types=1);

use App\Enums\FieldType;
use App\Enums\RequiredMode;
use App\Exceptions\Forms\FormException;
use App\Models\FormFieldValidation;
use App\Models\FormSection;
use App\Models\FormVersion;
use App\Models\User;
use App\Services\Xlsform\XlsformExporter;
use App\Support\Api\ApiAbilities;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| Increment G7a — XLSForm export (docs/xlsform-interop-spec.md): the pure build() row assembly across every
| field family + a streamed real-.xlsx round-trip + export authorization.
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

/** Locate the first survey row whose `name` cell equals $name. */
function surveyRow(array $sheets, string $name): ?array
{
    foreach ($sheets['survey']['rows'] as $row) {
        if (($row['name'] ?? null) === $name) {
            return $row;
        }
    }

    return null;
}

/**
 * Build a rich draft covering every field family (no publish needed — build() reads live rows through the
 * snapshot serializer). Returns [Form, FormVersion].
 */
function richDraftForm(User $owner): array
{
    $form = makeForm($owner, 'Field Survey');
    $version = makeDraftVersion($form);

    addFormField($version, $owner, 'full_name', FieldType::ShortText, 0, ['is_required' => RequiredMode::Required]);

    $age = addFormField($version, $owner, 'age', FieldType::Integer, 1);
    // Expression-based constraint (the primary spec §2 path) …
    FormFieldValidation::create([
        'form_version_id' => $version->id, 'form_field_id' => $age->id,
        'expression' => '. >= 0', 'error_message' => 'Must be at least 0', 'sequence' => 0,
    ]);

    $height = addFormField($version, $owner, 'height', FieldType::Integer, 2);
    // … and a structured rule the frozen grammar can render.
    FormFieldValidation::create([
        'form_version_id' => $version->id, 'form_field_id' => $height->id,
        'rule_type' => 'min_value', 'rule_value' => '10', 'error_message' => 'Too small', 'sequence' => 0,
    ]);

    addFormField($version, $owner, 'bio', FieldType::LongText, 3, ['label_translations' => ['fr' => 'Biographie']]);
    addFormField($version, $owner, 'color', FieldType::SingleSelect, 4, ['config' => ['options' => [
        ['value' => 'r', 'label' => 'Red'], ['value' => 'b', 'label' => 'Blue'],
    ]]]);
    addFormField($version, $owner, 'subscribe', FieldType::YesNo, 5);
    addFormField($version, $owner, 'home', FieldType::Geopoint, 6, [
        'default_value' => json_encode(['type' => 'Point', 'coordinates' => [121.0, 14.6]]),
        'default_value_is_expression' => false,
    ]);
    addFormField($version, $owner, 'region', FieldType::CascadingSelect, 7, ['config' => [
        'levels' => [['key' => 'region', 'label' => 'Region'], ['key' => 'province', 'label' => 'Province']],
        'options' => [
            ['value' => 'ncr', 'label' => 'NCR', 'level' => 'region', 'parent' => null],
            ['value' => 'manila', 'label' => 'Manila', 'level' => 'province', 'parent' => 'ncr'],
        ],
    ]]);
    addFormField($version, $owner, 'score', FieldType::Calculated, 8, ['config' => ['calculated_formula' => '${age} + 1']]);
    addFormField($version, $owner, 'intro', FieldType::Note, 9);
    addFormField($version, $owner, 'brk', FieldType::PageBreak, 10);
    addFormField($version, $owner, 'satisfaction', FieldType::LikertMatrix, 11, ['config' => [
        'rows' => [['value' => 'speed', 'label' => 'Speed'], ['value' => 'quality', 'label' => 'Quality']],
        'columns' => [['value' => '1', 'label' => 'Low'], ['value' => '5', 'label' => 'High']],
    ]]);
    addFormField($version, $owner, 'grid', FieldType::Matrix, 12, ['config' => [
        'rows' => [['value' => 'q1', 'label' => 'Q1']],
        'columns' => [['value' => 'c1', 'label' => 'C1'], ['value' => 'c2', 'label' => 'C2']],
        'cells' => [['value' => 'y', 'label' => 'Yes'], ['value' => 'n', 'label' => 'No']],
    ]]);

    // A repeatable section with an inner field.
    $section = FormSection::create([
        'form_version_id' => $version->id, 'key' => 'members', 'label' => 'Members',
        'sequence' => 0, 'is_repeatable' => true, 'min_instances' => 1, 'max_instances' => 5,
    ]);
    addFormField($version, $owner, 'member_name', FieldType::ShortText, 13, [
        'form_section_id' => $section->id, 'section_sequence' => 0,
    ]);

    return [$form, $version->refresh()];
}

it('assembles the survey sheet across every field family', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');

    [$form, $version] = richDraftForm($owner);
    $sheets = app(XlsformExporter::class)->build($form, $version);

    expect(surveyRow($sheets, 'full_name'))->toMatchArray(['type' => 'text', 'required' => 'yes'])
        ->and(surveyRow($sheets, 'age')['constraint'])->toBe('. >= 0')
        ->and(surveyRow($sheets, 'age')['constraint_message'])->toBe('Must be at least 0')
        ->and(surveyRow($sheets, 'height')['constraint'])->toBe('. >= 10')
        ->and(surveyRow($sheets, 'bio'))->toMatchArray(['appearance' => 'multiline', 'label::fr' => 'Biographie'])
        ->and(surveyRow($sheets, 'color')['type'])->toBe('select_one color')
        ->and(surveyRow($sheets, 'subscribe')['type'])->toBe('select_one yes_no')
        ->and(surveyRow($sheets, 'home'))->toMatchArray(['type' => 'geopoint', 'default' => '14.6 121 0 0'])
        ->and(surveyRow($sheets, 'region'))->toMatchArray(['type' => 'select_one region', '#meridian' => 'meridian:cascading'])
        ->and(surveyRow($sheets, 'score'))->toMatchArray(['type' => 'calculate', 'calculation' => '${age} + 1'])
        ->and(surveyRow($sheets, 'intro')['type'])->toBe('note');
});

it('writes an Other, please specify pair out in full, never as or_other (M177, R-71509975)', function (): void {
    // ODK advises the explicit pattern over `or_other`, which breaks translations; the pair is two real questions, so it
    // exports as one: a choice `other` and a text question whose relevant names it.
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = makeForm($owner, 'Jobs');
    $version = makeDraftVersion($form);
    addFormField($version, $owner, 'job', FieldType::SingleSelect, 0, ['config' => [
        'options' => [['value' => 'farmer', 'label' => 'Farmer'], ['value' => 'other', 'label' => 'Other']],
        'other_specify_key' => 'job_other',
    ]]);
    addFormField($version, $owner, 'job_other', FieldType::ShortText, 1, [
        'label' => 'Please specify', 'is_required' => RequiredMode::Required, 'relevant_expression' => "selected(\${job}, 'other')",
    ]);

    $sheets = app(XlsformExporter::class)->build($form, $version->refresh());

    expect(surveyRow($sheets, 'job')['type'])->toBe('select_one job')
        ->and(surveyRow($sheets, 'job_other'))->toMatchArray(['type' => 'text', 'required' => 'yes', 'relevant' => "selected(\${job}, 'other')"])
        ->and(array_column(array_filter($sheets['choices']['rows'], static fn (array $r): bool => $r['list_name'] === 'job'), 'name'))->toBe(['farmer', 'other']);
});

it('expands the lossy grid + structural types (§3)', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');

    [$form, $version] = richDraftForm($owner);
    $sheets = app(XlsformExporter::class)->build($form, $version);

    // page_break → zero-width group boundary carrying the round-trip marker.
    $brkRows = array_values(array_filter($sheets['survey']['rows'], fn (array $r): bool => ($r['name'] ?? null) === 'brk'));
    expect($brkRows[0])->toMatchArray(['type' => 'begin group', '#meridian' => 'meridian:page_break'])
        ->and($brkRows[1]['type'])->toBe('end group');

    // likert_matrix → one select_one per row on a shared scale list.
    expect(surveyRow($sheets, 'satisfaction_speed')['type'])->toBe('select_one satisfaction_scale')
        ->and(surveyRow($sheets, 'satisfaction_quality'))->not->toBeNull();

    // matrix → one select_one per (row × column) cell.
    expect(surveyRow($sheets, 'grid_q1_c1')['type'])->toBe('select_one grid_cells')
        ->and(surveyRow($sheets, 'grid_q1_c2'))->not->toBeNull();

    // repeatable section → begin/end repeat with a static repeat_count.
    expect(surveyRow($sheets, 'members'))->toMatchArray(['type' => 'begin repeat', 'repeat_count' => 5]);
});

it('writes each cell of a typed grid as a question of its column\'s type, with the column\'s own list (M183)', function (): void {
    // M183 (`R-51e044a6`, `D129`): the per-cell names stay `{key}_{row}_{col}` (the names the export has always
    // written — not `{row_key}_{column_key}`, as the row once said); what changes is the type and list behind each.
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = makeForm($owner, 'Clinic roster');
    $version = makeDraftVersion($form);
    addFormField($version, $owner, 'g', FieldType::Matrix, 0, ['config' => [
        'rows' => [['value' => 'a', 'label' => 'Clinic A']],
        'columns' => [
            ['value' => 'staff', 'label' => 'Staff', 'type' => 'integer', 'required' => true],
            ['value' => 'open', 'label' => 'Opened', 'type' => 'date'],
            ['value' => 'note', 'label' => 'Note', 'type' => 'short_text'],
            ['value' => 'kg', 'label' => 'Weight', 'type' => 'decimal'],
            ['value' => 'svc', 'label' => 'Services', 'type' => 'multi_select', 'options' => [['value' => 'lab', 'label' => 'Lab'], ['value' => 'xray', 'label' => 'X-ray']]],
            ['value' => 'rate', 'label' => 'Rating'],
        ],
        'cells' => [['value' => 'poor', 'label' => 'Poor'], ['value' => 'good', 'label' => 'Good']],
    ]]);

    $sheets = app(XlsformExporter::class)->build($form, $version->refresh());

    expect(surveyRow($sheets, 'g_a_staff'))->toMatchArray(['type' => 'integer', 'required' => 'yes', 'label' => 'Clinic A — Staff'])
        ->and(surveyRow($sheets, 'g_a_open')['type'])->toBe('date')
        ->and(surveyRow($sheets, 'g_a_note')['type'])->toBe('text')
        ->and(surveyRow($sheets, 'g_a_kg')['type'])->toBe('decimal')
        ->and(surveyRow($sheets, 'g_a_svc')['type'])->toBe('select_multiple g_svc_choices')
        ->and(surveyRow($sheets, 'g_a_rate')['type'])->toBe('select_one g_cells')
        ->and(surveyRow($sheets, 'g_a_open')['required'] ?? '')->toBe('');

    $lists = collect($sheets['choices']['rows'])->groupBy('list_name')->map(fn ($rows) => $rows->pluck('name')->all())->all();
    expect($lists['g_svc_choices'])->toBe(['lab', 'xray'])
        ->and($lists['g_cells'])->toBe(['poor', 'good']);
});

it('assembles the choices + settings sheets', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');

    [$form, $version] = richDraftForm($owner);
    $sheets = app(XlsformExporter::class)->build($form, $version);

    $lists = array_column($sheets['choices']['rows'], null, 'name');
    expect($sheets['choices']['headers'])->toContain('level', 'parent'); // cascade columns present

    // colour options, the synthesized yes_no list, and the cascade rows with level/parent.
    $colorRows = array_filter($sheets['choices']['rows'], fn (array $r): bool => $r['list_name'] === 'color');
    expect(count($colorRows))->toBe(2)
        ->and(array_filter($sheets['choices']['rows'], fn (array $r): bool => $r['list_name'] === 'yes_no'))->toHaveCount(2);

    $ncr = collect($sheets['choices']['rows'])->first(fn (array $r): bool => $r['list_name'] === 'region' && $r['name'] === 'ncr');
    expect($ncr)->toMatchArray(['level' => 'region', 'parent' => '']);

    expect($sheets['settings']['rows'][0])->toMatchArray([
        'form_title' => 'Field Survey',
        'version' => '1',
        'default_language' => 'en',
    ]);
});

it('streams a valid XLSForm .xlsx that round-trips through the reader', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');

    $form = publishedInboxForm($tenant, $owner);
    $version = FormVersion::findOrFail($form->current_published_version_id);

    $binary = $this->actingAs($owner)
        ->get("http://acme.meridian.test/forms/{$form->id}/versions/{$version->id}/xlsform")
        ->assertOk()
        ->streamedContent();

    $path = tempnam(sys_get_temp_dir(), 'xlsform').'.xlsx';
    file_put_contents($path, $binary);

    $sheetNames = [];
    $surveyHeader = [];
    $reader = new XlsxReader;
    $reader->open($path);
    foreach ($reader->getSheetIterator() as $sheet) {
        $sheetNames[] = $sheet->getName();
        if ($sheet->getName() === 'survey') {
            foreach ($sheet->getRowIterator() as $row) {
                $surveyHeader = $row->toArray();
                break;
            }
        }
    }
    $reader->close();
    @unlink($path);

    expect($sheetNames)->toContain('survey', 'choices', 'settings')
        ->and($surveyHeader)->toContain('type', 'name', 'label');
});

it('authorizes export exactly like form view (edit access)', function (): void {
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = publishedInboxForm($tenant, $owner);
    $version = FormVersion::findOrFail($form->current_published_version_id);

    $this->actingAs($owner)
        ->get("http://acme.meridian.test/forms/{$form->id}/versions/{$version->id}/xlsform")
        ->assertOk();

    // A form_editor who is not a collaborator on this form cannot view/export it.
    $editor = User::factory()->create();
    enterTenant($tenant->id, $editor->id);
    makeActiveMember($editor, 'form_editor');
    $this->actingAs($editor)
        ->get("http://acme.meridian.test/forms/{$form->id}/versions/{$version->id}/xlsform")
        ->assertForbidden();
});

/*
|--------------------------------------------------------------------------
| M34 — the API twin of the export, which no test in the repository issued a request to.
|
| The web route above has had a real deny test since G7a ('authorizes export exactly like form view'). The
| /api/v1 twin — same bytes, same feature flag, a DIFFERENT controller and an extra ability gate — had
| nothing: not a 200, not a 403, not a request. Its only coverage was structural, GroupBPolicyGateTest,
| which walks the route table for the literal string `can:` and — in its own header's words at :33 — "cannot
| judge whether an allowlisted reason is TRUE". It issues no request and asserts no status, so a gate naming
| a permission nobody holds passes it.
|
| Middleware order measured with `route:list`, not assumed:
| CheckForAnyAbility:read:forms → Authorize:view,form → RequireFeature:xlsform_export. The entitlement
| answers LAST, and this suite assigns no plan at all (RequireFeature fails open on a null plan,
| RequireFeature.php:33), so both 403s below are token or policy refusals.
|
| BOTH DENIED CALLERS USE A FORM IN THEIR OWN TENANT, DELIBERATELY. bootstrap/app.php:217-218 runs
| SubstituteBindings BEFORE Authorize, so a cross-tenant caller 404s at route-model binding and would pass
| with `can:view,form` deleted. That is not a permission test, and this file does not pretend otherwise.
|--------------------------------------------------------------------------
*/

it('streams the XLSForm over the API to an owner token carrying read:forms', function (): void {
    // THE POSITIVE CONTROL for the two refusals below, and the first request any test has made to this URI.
    // Without it a controller that refused everybody would satisfy both of them.
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = publishedInboxForm($tenant, $owner);
    $version = FormVersion::findOrFail($form->current_published_version_id);
    $token = $owner->createToken('ci', [ApiAbilities::READ_FORMS])->plainTextToken;

    $this->withToken($token)
        ->get("http://acme.meridian.test/api/v1/forms/{$form->id}/versions/{$version->id}/xlsform")
        ->assertOk();
});

it('refuses the API export to a write-only token, which never reaches the policy', function (): void {
    // The ability arm. Mirrors XlsformImportTest.php:277's read-only refusal in the opposite direction, and
    // asserts the envelope code too so a 403 arriving from some other layer cannot satisfy it.
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = publishedInboxForm($tenant, $owner);
    $version = FormVersion::findOrFail($form->current_published_version_id);
    $token = $owner->createToken('ci', [ApiAbilities::WRITE_FORMS])->plainTextToken;

    $this->withToken($token)
        ->get("http://acme.meridian.test/api/v1/forms/{$form->id}/versions/{$version->id}/xlsform")
        ->assertForbidden()
        ->assertJsonPath('error.code', 'insufficient_ability');
});

it('refuses the API export to a form_editor who is not a collaborator on that form', function (): void {
    // The SCOPE arm, and the one the row this closes actually asked for: a caller whose token scope is
    // correct and whose role holds the permission, refused because THIS form is not theirs. The token is
    // minted with read:forms so Sanctum passes it and only Authorize:view,form is left to answer.
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = publishedInboxForm($tenant, $owner);
    $version = FormVersion::findOrFail($form->current_published_version_id);

    $editor = User::factory()->create();
    enterTenant($tenant->id, $editor->id);
    makeActiveMember($editor, 'form_editor');
    $token = $editor->createToken('ci', [ApiAbilities::READ_FORMS])->plainTextToken;

    $this->withToken($token)
        ->get("http://acme.meridian.test/api/v1/forms/{$form->id}/versions/{$version->id}/xlsform")
        ->assertForbidden();
});

it('refuses the WEB export to a viewer, the arm the existing collaborator case cannot reach', function (): void {
    // M34, and it is a second code path rather than a second spelling of the first. FormPolicy::canEdit is
    // `forms.edit.any || (forms.edit.own && holdsEditorGrant)` (:131-135). The form_editor case above fails
    // the SECOND clause — it holds forms.edit.own and lacks the grant. A viewer holds neither key
    // (RolePermissionSeeder:111-112 gives it submissions.view and the two dashboard reads), so it fails the
    // FIRST, and deleting either clause leaves one of the two cases green.
    //
    // No plan is assigned anywhere in this suite, deliberately: RequireFeature fails open on a null plan
    // (RequireFeature.php:33), so this is a 403 from the policy and not the 402-shaped redirect a Free
    // tenant gets — which FeatureGateWebTest.php:84-86 asserts separately and is a different question.
    //
    // POSITIVE CONTROL: the owner's 200 on this same URI at :239.
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');
    $form = publishedInboxForm($tenant, $owner);
    $version = FormVersion::findOrFail($form->current_published_version_id);

    $viewer = User::factory()->create();
    enterTenant($tenant->id, $viewer->id);
    makeActiveMember($viewer, 'viewer');

    $this->actingAs($viewer)
        ->get("http://acme.meridian.test/forms/{$form->id}/versions/{$version->id}/xlsform")
        ->assertForbidden();
});

it('writes each field comparison as its constraint, at least and at most included (M178, R-917496f9)', function (): void {
    // `renderStructured()` ends in `default => null`, so a rule type it was never told about is dropped from the
    // export without a word — this pins all four comparisons, the strict pair included, which no case did before.
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');

    $form = makeForm($owner, 'Comparisons');
    $version = makeDraftVersion($form);
    $start = addFormField($version, $owner, 'start', FieldType::Integer, 0);

    $cases = [
        // M270 (`R-95dffd45`): each guarded, so a blank `start` lets the answer through in ODK as it does here.
        'after' => ['greater_than_field', "(\${start} = '' or . > \${start})"],
        'before' => ['less_than_field', "(\${start} = '' or . < \${start})"],
        'from' => ['at_least_field', "(\${start} = '' or . >= \${start})"],
        'upto' => ['at_most_field', "(\${start} = '' or . <= \${start})"],
    ];

    $sequence = 1;
    foreach ($cases as $key => [$rule]) {
        $field = addFormField($version, $owner, $key, FieldType::Integer, $sequence++);
        FormFieldValidation::create([
            'form_version_id' => $version->id, 'form_field_id' => $field->id, 'rule_type' => $rule,
            'related_form_field_id' => $start->id, 'error_message' => 'Out of range', 'sequence' => 0,
        ]);
    }

    $sheets = app(XlsformExporter::class)->build($form, $version->refresh());

    foreach ($cases as $key => [$rule, $constraint]) {
        expect(surveyRow($sheets, $key)['constraint'] ?? null)->toBe($constraint, $rule);
    }
});

/*
|--------------------------------------------------------------------------
| M217 (`R-df883cbf`): a translation that lives only inside `config` reaches the workbook.
|--------------------------------------------------------------------------
| The languages used to be collected from section labels, field labels, hints and validation messages only, so a form
| translated only in its choices exported no `label::xx` column at all. Each case below is the ONLY translation on its
| form, which is what makes it this row: a field-level translation anywhere would open the column and hide the defect.
*/

/** Build one form holding one field and export it, returning its sheets. */
function choiceOnlyTranslationSheets(FieldType $type, array $config): array
{
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');

    $form = makeForm($owner, 'Translated in its choices');
    $version = makeDraftVersion($form);
    addFormField($version, $owner, 'q', $type, 0, ['config' => $config]);

    return app(XlsformExporter::class)->build($form, $version->refresh());
}

/** Every non-blank value written under one column, across the two sheets that carry labels. */
function labelCellsFor(array $sheets, string $column): array
{
    $cells = array_column([...$sheets['survey']['rows'], ...$sheets['choices']['rows']], $column);

    return array_values(array_filter($cells, static fn (mixed $cell): bool => $cell !== null && $cell !== ''));
}

it('writes a translation that lives only inside the config, wherever the question keeps it', function (FieldType $type, array $config, array $expected): void {
    $sheets = choiceOnlyTranslationSheets($type, $config);

    expect($sheets['survey']['headers'])->toContain('label::es')
        ->and($sheets['choices']['headers'])->toContain('label::es')
        ->and(labelCellsFor($sheets, 'label::es'))->toEqualCanonicalizing($expected);
})->with([
    'a choice' => [FieldType::SingleSelect, [
        'options' => [['value' => 'r', 'label' => 'Red', 'label_translations' => ['es' => 'Rojo']]],
    ], ['Rojo']],
    'a cascade choice' => [FieldType::CascadingSelect, [
        'levels' => [['key' => 'region']],
        'options' => [['value' => 'ncr', 'label' => 'NCR', 'level' => 'region', 'parent' => null, 'label_translations' => ['es' => 'Capital']]],
    ], ['Capital']],
    'a likert grid row' => [FieldType::LikertMatrix, [
        'rows' => [['value' => 'speed', 'label' => 'Speed', 'label_translations' => ['es' => 'Rapidez']]],
        'columns' => [['value' => '1', 'label' => 'Low']],
    ], ['Rapidez']],
    'a likert grid column' => [FieldType::LikertMatrix, [
        'rows' => [['value' => 'speed', 'label' => 'Speed']],
        'columns' => [['value' => '1', 'label' => 'Low', 'label_translations' => ['es' => 'Bajo']]],
    ], ['Bajo']],
    // A cell's label is its row and its column, so a language only one of them has borrows the other's own text.
    'a grid row' => [FieldType::Matrix, [
        'rows' => [['value' => 'a', 'label' => 'Clinic', 'label_translations' => ['es' => 'Clínica']]],
        'columns' => [['value' => 'b', 'label' => 'Staff']],
        'cells' => [['value' => 'y', 'label' => 'Yes']],
    ], ['Clínica — Staff']],
    'a grid column' => [FieldType::Matrix, [
        'rows' => [['value' => 'a', 'label' => 'Clinic']],
        'columns' => [['value' => 'b', 'label' => 'Staff', 'label_translations' => ['es' => 'Personal']]],
        'cells' => [['value' => 'y', 'label' => 'Yes']],
    ], ['Clinic — Personal']],
    'a grid cell choice' => [FieldType::Matrix, [
        'rows' => [['value' => 'a', 'label' => 'Clinic']],
        'columns' => [['value' => 'b', 'label' => 'Staff']],
        'cells' => [['value' => 'y', 'label' => 'Yes', 'label_translations' => ['es' => 'Sí']]],
    ], ['Sí']],
    'a grid column\'s own choice' => [FieldType::Matrix, [
        'rows' => [['value' => 'a', 'label' => 'Clinic']],
        'columns' => [['value' => 'b', 'label' => 'Services', 'type' => 'multi_select', 'options' => [
            ['value' => 'lab', 'label' => 'Lab', 'label_translations' => ['es' => 'Laboratorio']],
        ]]],
    ], ['Laboratorio']],
]);

it('translates a grid cell from its row and its column together, and leaves a language neither has blank', function (): void {
    $sheets = choiceOnlyTranslationSheets(FieldType::Matrix, [
        'rows' => [
            ['value' => 'a', 'label' => 'Clinic', 'label_translations' => ['es' => 'Clínica']],
            ['value' => 'z', 'label' => 'Ward'],
        ],
        'columns' => [
            ['value' => 'b', 'label' => 'Staff', 'label_translations' => ['es' => 'Personal', 'fr' => 'Équipe']],
            ['value' => 'c', 'label' => 'Beds'],
        ],
        'cells' => [['value' => 'y', 'label' => 'Yes']],
    ]);

    expect(surveyRow($sheets, 'q_a_b'))->toMatchArray(['label' => 'Clinic — Staff', 'label::es' => 'Clínica — Personal', 'label::fr' => 'Clinic — Équipe'])
        ->and(surveyRow($sheets, 'q_a_c'))->toMatchArray(['label::es' => 'Clínica — Beds', 'label::fr' => ''])
        // ⛔ Blank, never `Ward — Beds` copied into the Spanish column, which would read as a translation someone wrote.
        ->and(surveyRow($sheets, 'q_z_c'))->toMatchArray(['label' => 'Ward — Beds', 'label::es' => '', 'label::fr' => '']);
});

it('opens no column for the form\'s own language, which is the plain label', function (): void {
    $sheets = choiceOnlyTranslationSheets(FieldType::SingleSelect, [
        'options' => [['value' => 'r', 'label' => 'Red', 'label_translations' => ['en' => 'Red']]],
    ]);

    expect($sheets['survey']['headers'])->not->toContain('label::en')
        ->and($sheets['choices']['headers'])->not->toContain('label::en');
});

it('opens no column for a cascade level, which has nowhere in the workbook to be written', function (): void {
    // ⚠️ A cascade level writes no row anywhere, not even its default-language label, so collecting its languages
    // would add a column that is empty on every row. The row listed levels as a source; this pins that correction.
    $sheets = choiceOnlyTranslationSheets(FieldType::CascadingSelect, [
        'levels' => [['key' => 'region', 'label' => 'Region', 'label_translations' => ['de' => 'Bereich']]],
        'options' => [['value' => 'ncr', 'label' => 'NCR', 'level' => 'region', 'parent' => null]],
    ]);

    expect($sheets['choices']['headers'])->not->toContain('label::de');
});

// ── M246 (`grid-question-table`, `R-ffd10da2`): a grid's own rules and its cells named elsewhere ──────────────

/** @param  callable(FormVersion, User): void  $author */
function gridRulesExport(callable $author): array
{
    $tenant = inboxTenant();
    $owner = User::factory()->create();
    enterTenant($tenant->id, $owner->id);
    makeActiveMember($owner, 'owner');

    $form = makeForm($owner, 'Question table');
    $version = makeDraftVersion($form);
    $author($version, $owner);

    return app(XlsformExporter::class)->build($form, $version->refresh());
}

it('M246: writes each cell\'s rules as its relevant and required, leaves out a "Not needed" cell, and names cells elsewhere by their question', function (): void {
    $sheets = gridRulesExport(function (FormVersion $version, User $owner): void {
        addFormField($version, $owner, 'gate', FieldType::ShortText, 1);
        addFormField($version, $owner, 'mx', FieldType::Matrix, 2, ['relevant_expression' => '${gate} != ""', 'config' => [
            'rows' => [
                ['value' => 'a01', 'label' => 'A01'],
                ['value' => 'b03', 'label' => 'B03', 'relevant' => '${gate} = "yes"', 'not_needed' => ['cut']],
            ],
            'columns' => [
                ['value' => 'cut', 'label' => 'Cut-off', 'type' => 'short_text'],
                ['value' => 'comment', 'label' => 'Comment', 'type' => 'long_text', 'needed_when' => '${.cut} != ""', 'required_when' => '${.cut} = "change"'],
            ],
            'cells' => [],
        ]]);
        addFormField($version, $owner, 'lk', FieldType::LikertMatrix, 3, ['is_required' => RequiredMode::Required, 'config' => [
            'rows' => [['value' => 'r1', 'label' => 'Clean', 'relevant' => '${gate} = "yes"']],
            'columns' => [['value' => '1', 'label' => 'Low'], ['value' => '2', 'label' => 'High']],
        ]]);
        addFormField($version, $owner, 'follow', FieldType::ShortText, 4, [
            'label' => 'You wrote ${mx.a01.cut}',
            'relevant_expression' => '${mx.a01.cut} = "change" and ${lk.r1} > 1',
        ]);
    });

    $comment = surveyRow($sheets, 'mx_a01_comment');
    expect($comment['relevant'])->toBe('(${gate} != "") and (${mx_a01_cut} != "")')
        ->and($comment['required'])->toBe('${mx_a01_cut} = "change"')
        ->and(surveyRow($sheets, 'mx_b03_cut'))->toBeNull()
        ->and(surveyRow($sheets, 'mx_b03_comment')['relevant'])->toBe('(${gate} != "") and (${gate} = "yes") and (${mx_b03_cut} != "")')
        ->and(surveyRow($sheets, 'lk_r1'))->toMatchArray(['required' => 'yes', 'relevant' => '${gate} = "yes"'])
        ->and(surveyRow($sheets, 'follow'))->toMatchArray([
            'label' => 'You wrote ${mx_a01_cut}',
            'relevant' => '${mx_a01_cut} = "change" and ${lk_r1} > 1',
        ]);
});

it('M246: refuses an export in which a grid cell would share its name with another question', function (): void {
    expect(fn () => gridRulesExport(function (FormVersion $version, User $owner): void {
        addFormField($version, $owner, 'g', FieldType::Matrix, 1, ['config' => [
            'rows' => [['value' => 'a', 'label' => 'A']],
            'columns' => [['value' => 'b', 'label' => 'B', 'type' => 'short_text']],
            'cells' => [],
        ]]);
        addFormField($version, $owner, 'g_a_b', FieldType::ShortText, 2);
    }))->toThrow(FormException::class, 'Two questions would both be named “g_a_b”');
});
