<?php

declare(strict_types=1);

use App\Enums\AuditEvent;
use App\Enums\SubmissionStatus;
use App\Models\Audit;
use App\Models\Form;
use App\Models\FormField;
use App\Models\FormSection;
use App\Models\FormTemplate;
use App\Models\FormVersion;
use App\Models\Submission;
use App\Models\SubmissionAnswer;
use App\Models\Tenant;
use App\Models\User;
use App\Rules\ContentBlocks;
use App\Services\Forms\BlankFormPrintRenderer;
use App\Services\Forms\FormService;
use App\Services\Xlsform\XlsformMarkdown;
use App\Support\Forms\Glossary;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Nhete\NheteAnswers;
use Tests\Support\Nhete\NheteBuilderDriver;
use Tests\Support\Nhete\NhetePlan;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M237 (`nhete-stress-test`, `D220`–`D222`) — the NHETE pre-work module, built BY HAND.
|--------------------------------------------------------------------------
| "By hand" here means through the builder's own HTTP routes, the requests `useBuilderStore.ts` sends for each click
| (NheteBuilderDriver's docblock). Nothing is written past them, so a pass proves a person could build it; the request
| count says how practical that is. The fixture is the same-shape copy (`D221`).
|
| ONE scenario test, not many: building ~800 questions over HTTP is the expensive part, so it is done once, and every
| measurement and every refusal is checked against that one published form. Each check names what it proves.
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

it('builds the whole NHETE module through the builder routes, publishes it, and takes and refuses responses as the module says', function (): void {
    $this->withoutVite();
    $tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'default_locale' => 'en']);
    $tenant->domains()->create(['domain' => 'acme']);
    $admin = User::factory()->create();
    enterTenant($tenant->id, $admin->id);
    makeActiveMember($admin, 'admin');
    $plan = new NhetePlan;
    $form = app(FormService::class)->create($tenant, $admin, $plan->title());
    $report = ['workarounds' => null, 'timings_ms' => []];

    // ── 1. Build every screen, as clicks ────────────────────────────────────────────────────────────────────
    // M240 (`builder-copy-section`): each indicator block after a domain's first of its shape is COPIED from the latest
    // (`NheteBuilderDriver::$copyBlocks`), so everything below — publish, the responses, every refusal — runs on a form
    // whose Stop 8 rules came from copies. `M237` built it question by question in 1,725 requests;
    // `NheteCopyEquivalenceTest` proves a copied block serialises as the hand-built one.
    $driver = new NheteBuilderDriver($this, $admin, $form);
    $driver->copyBlocks = true;
    $started = hrtime(true);
    $driver->build($plan);
    $report['timings_ms']['build'] = (int) ((hrtime(true) - $started) / 1e6);
    $report['builder_requests'] = $driver->requests;
    $report['blocks_copied'] = $driver->blocksCopied;
    $report['workarounds'] = $plan->workarounds();

    enterTenant($tenant->id, $admin->id);
    $elements = $plan->elements();
    $otherBoxes = count(array_filter($elements, static fn (array $e): bool => $e['other'] !== null));
    expect(FormSection::query()->where('form_version_id', $form->draft_version_id)->count())->toBe(count($plan->sections()))
        ->and(FormField::query()->where('form_version_id', $form->draft_version_id)->count())->toBe(count($elements) + $otherBoxes);
    $report['sections'] = count($plan->sections());
    $report['fields'] = count($elements) + $otherBoxes;

    // M249 (`progress-chapters`, `dropdown-placeholder`, `D233`): the module's ten stops are chapters, each screen that
    // opens with a heading has its short name as its progress label, every dropdown says what to do in its empty box, and
    // the "use" choices carry the short word a closed dropdown shows.
    $chaptersOf = static fn (?string $version): array => FormSection::query()->where('form_version_id', $version)
        ->whereNotNull('chapter')->orderBy('sequence')->pluck('chapter', 'key')->all();
    $shortLabelsOf = static fn (?string $version): array => array_column(
        (array) (FormField::query()->where('form_version_id', $version)->where('key', 'a01_use')->value('config')['options'] ?? []), 'short_label', 'value');
    $planChapters = array_column(array_filter($plan->sections(), static fn (array $s): bool => isset($s['chapter'])), 'chapter', 'key');
    $use = collect($elements)->firstWhere('key', 'a01_use');
    $planShort = collect($use['options'])->filter(static fn (array $o): bool => isset($o[2]))->mapWithKeys(static fn (array $o): array => [$o[0] => $o[2]])->all();
    $dropdowns = FormField::query()->where('form_version_id', $form->draft_version_id)->where('field_type', 'dropdown');
    expect($planChapters)->toHaveCount(10)
        ->and($chaptersOf($form->draft_version_id))->toBe($planChapters)
        // 44 screens open with a heading in the module, and the four parts screens open with the one the plan gives them.
        ->and(FormSection::query()->where('form_version_id', $form->draft_version_id)->whereNotNull('progress_label')->count())->toBe(48)
        ->and(count(array_filter($plan->sections(), static fn (array $s): bool => isset($s['progress_label']))))->toBe(48)
        ->and((clone $dropdowns)->count())->toBeGreaterThan(0)
        ->and((clone $dropdowns)->where('placeholder', $use['placeholder'])->count())->toBe((clone $dropdowns)->count())
        ->and($planShort)->toHaveCount(6)
        ->and($shortLabelsOf($form->draft_version_id))->toBe($planShort);

    // ── 2. Publish through the real gates ───────────────────────────────────────────────────────────────────
    $started = hrtime(true);
    $publish = $this->actingAs($admin)->post("http://acme.meridian.test/forms/{$form->id}/publish");
    $report['timings_ms']['publish'] = (int) ((hrtime(true) - $started) / 1e6);
    enterTenant($tenant->id, $admin->id);
    $form = Form::query()->findOrFail($form->id);
    expect($form->current_published_version_id)->not->toBeNull(
        'publish refused: '.json_encode(session('toast') ?? session('errors')?->getBag('default')->toArray()),
    );
    $version = FormVersion::query()->findOrFail($form->current_published_version_id);
    $report['snapshot_bytes'] = strlen((string) json_encode($version->schema_snapshot));

    // M245 (`R-93e22765`, `R-d0bbb7bb`, the lists half of the rich-text item): NHETE's own layout. Its 3 lists are lists,
    // its 9 research panels and 35 "More about this indicator" sections are collapsed details blocks, and 113 of its 115
    // marked words open their meaning — publish has just checked each against the 62-term glossary. The other 2 are a
    // plural and a short form of a term (`glossary-shown-form`), and 12 sit in grid rows' wording (`glossary-in-label`).
    $notes = array_values(array_filter((array) $version->schema_snapshot['fields'], static fn (array $f): bool => $f['field_type'] === 'note'));
    $walked = array_merge(...array_map(static fn (array $f): array => ContentBlocks::walk($f['config']['content'] ?? null), $notes));
    $marks = array_merge(...array_map(static fn (array $f): array => ContentBlocks::termMarks($f['config']['content'] ?? null), $notes));
    $report['faithful'] = [
        'glossary' => count(Glossary::fromSnapshot($version->schema_snapshot)),
        'lists' => count(array_filter($walked, static fn (array $w): bool => $w['block']['type'] === 'list')),
        'details' => count(array_filter($walked, static fn (array $w): bool => $w['block']['type'] === 'details')),
        'glossary_words' => count($marks),
    ];
    expect($report['faithful'])->toBe(['glossary' => 62, 'lists' => 3, 'details' => 44, 'glossary_words' => 113])
        ->and($report['workarounds'])->not->toHaveKeys(['bullets', 'research-open', 'glossary-plain'])
        ->and($report['workarounds'])->toMatchArray(['glossary-in-label' => 12, 'glossary-shown-form' => 2]);

    // On paper (`R-c083b711`): the notes print their content, every "More about this indicator" open, and the glossary.
    $printed = app(BlankFormPrintRenderer::class)->html($form, $version);
    expect(substr_count($printed, '<p class="nc-summary">'.e(NhetePlan::plain((string) $plan->fixture()['texts']['label_more'])).'</p>'))->toBe(35)
        ->and($printed)->toContain('<h2 class="gloss__title">Glossary</h2>')
        ->and($printed)->toContain(e($plan->glossary()[0]['definition']));

    // ── 3. Open it to guests, with the module's thank-you text ──────────────────────────────────────────────
    $this->actingAs($admin)->patchJson("http://acme.meridian.test/forms/{$form->id}/share", [
        'allow_guest_submissions' => true, 'bot_challenge' => 'off', 'guest_rate_limit_per_minute' => null, 'public_slug' => 'nhete',
    ])->assertSessionHasNoErrors();
    $this->actingAs($admin)->patchJson("http://acme.meridian.test/forms/{$form->id}/confirmation", [
        'confirmation_message' => $plan->confirmation(),
    ])->assertSessionHasNoErrors();
    enterTenant($tenant->id, $admin->id);
    $form = Form::query()->findOrFail($form->id);
    expect($form->allow_guest_submissions)->toBeTrue();
    $token = shareTokenFor($form);
    $submit = fn (array $answers) => $this->postJson("http://acme.meridian.test/api/v1/public/f/{$token}/submissions", ['answers' => $answers]);

    // ── 4. A full response for each region branch: four pilot regions, the whole country, another region ──
    foreach (['ncr' => 'cov_r', 'whole' => 'cov_n', 'another' => null] as $region => $coverage) {
        $answers = NheteAnswers::scenario($plan, region: $region);
        $started = hrtime(true);
        $response = $submit($answers);
        $report['timings_ms']["submit_{$region}"] = (int) ((hrtime(true) - $started) / 1e6);
        expect($response->status())->toBe(201, "region {$region}: ".mb_substr((string) $response->getContent(), 0, 1500));

        enterTenant($tenant->id);
        $stored = SubmissionAnswer::query()->findOrFail($response->json('data.id'))->answers;
        expect($stored)->toHaveKey('a01_p1_area')
            ->and(array_key_exists('a01_p1_cov_r', $stored))->toBe($coverage === 'cov_r')
            ->and(array_key_exists('a01_p1_cov_n', $stored))->toBe($coverage === 'cov_n');
        $report['answers_stored'][$region] = count($stored);
    }

    // ── 5. Every answer rule refuses what the module says it should ─────────────────────────────────────────
    $base = NheteAnswers::scenario($plan);
    $refusals = [
        'a 1,501-word answer to a 1,500-word question' => [['q1_1' => NheteAnswers::words(1501)], 'q1_1'],
        'three choices where the module allows two' => [['q3_1' => ['access', 'results', 'use']], 'q3_1'],
        '"No view or opinion" together with another choice' => [['q3_2' => ['noview', 'ip']], 'q3_2'],
        'a kept-close indicator with no description' => [['a07_comment' => null], 'a07_comment'],
        'a changed cut-off with no value' => [['c14_comment' => null], 'c14_comment'],
        'a worry of "something else" left unexplained' => [['d12_comment' => null], 'd12_comment'],
        'a kept indicator whose part was skipped' => [['a01_p1_keep' => null], 'a01_p1_keep'],
        'a part kept close with no description' => [['a01_p2_close' => null], 'a01_p2_close'],
        'a disagreement row whose own question was skipped' => [['tor_t03' => null], 'tor_t03'],
        'the consent box left unticked' => [['q0_0' => []], 'q0_0'],
    ];
    // M243: the three answer rules are settings now, each refused by its own rule.
    $ruleOf = ['q1_1' => 'words_too_many', 'q3_1' => 'choices_too_many', 'q3_2' => 'choice_exclusive'];
    foreach ($refusals as $what => [$change, $key]) {
        $answers = array_filter([...$base, ...$change], static fn (mixed $v): bool => $v !== null);
        $response = $submit($answers);
        // The refusal lists each failure as {field, rule, message}.
        $failed = $response->json('error.details.fields') ?? [];
        expect($response->status())->toBe(422, "{$what}: expected a refusal, got {$response->status()}")
            ->and(array_column($failed, 'field'))->toContain($key)
            ->and(count($failed))->toBe(1, "{$what}: refused on more than {$key}: ".json_encode($failed))
            ->and(isset($ruleOf[$key]) ? $failed[0]['rule'] : null)->toBe($ruleOf[$key] ?? null);
        $report['refusals'][$what] = $failed[0];
    }

    // A 1,500-word answer is accepted (the cap is not off by one), and so is a long answer to every capped box at once.
    expect($submit([...$base, 'q1_1' => NheteAnswers::words(1500)])->status())->toBe(201);

    // An answer to a part of an indicator the office does NOT keep is dropped, never stored.
    $response = $submit([...$base, 'd01_p1_keep' => 'yes']);
    expect($response->status())->toBe(201);
    enterTenant($tenant->id);
    expect(SubmissionAnswer::query()->findOrFail($response->json('data.id'))->answers)->not->toHaveKey('d01_p1_keep');

    expect(Submission::query()->count())->toBe(5);

    // ── 5b. Change a sent response until the form closes (M248, `D232`, NHETE recommendation 6a) ──────────────
    // "Until the closing date, a person can come back on the same device and change answers." The author chooses it in
    // the form's settings; each submit then returns the respondent's link, which reads and changes the response.
    $this->actingAs($admin)->patchJson("http://acme.meridian.test/forms/{$form->id}/after-submit", ['after_submit' => 'amend'])
        ->assertSessionHasNoErrors();
    $sent = $submit($base);
    expect($sent->status())->toBe(201)
        ->and($sent->json('data.amend.token'))->toBeString();
    $amendUrl = 'http://acme.meridian.test/api/v1/public/submissions/amend/'.$sent->json('data.amend.token');
    $change = fn (array $answers, ?string $baseline) => $this->putJson($amendUrl, ['answers' => $answers, 'base_content_checksum' => $baseline]);

    $read = $this->getJson($amendUrl)->assertOk()->json('data');
    $started = hrtime(true);
    $changed = $change([...$read['answers'], 'q1_1' => 'Changed after sending.'], $read['content_checksum']);
    $report['timings_ms']['amend'] = (int) ((hrtime(true) - $started) / 1e6);
    expect($changed->status())->toBe(200, 'amend: '.mb_substr((string) $changed->getContent(), 0, 1500));

    enterTenant($tenant->id);
    $amended = Submission::query()->findOrFail($sent->json('data.id'));
    expect(SubmissionAnswer::query()->findOrFail($amended->id)->answers['q1_1'])->toBe('Changed after sending.')
        ->and($amended->respondent_amended_at)->not->toBeNull()
        ->and(Audit::query()->where('auditable_id', $amended->id)->where('event', AuditEvent::Updated)->whereNull('user_id')->count())->toBe(1);

    // The module's rules still bind a change: the word cap refuses, at the question.
    $baseline = $changed->json('data.content_checksum');
    $capped = $change([...$read['answers'], 'q1_1' => NheteAnswers::words(1501)], $baseline);
    expect($capped->status())->toBe(422)
        ->and(array_column($capped->json('error.details.fields') ?? [], 'field'))->toContain('q1_1');

    // Once staff take it up, it is theirs; once the form closes, nothing changes.
    enterTenant($tenant->id);
    Submission::query()->whereKey($amended->id)->update(['status' => SubmissionStatus::UnderReview]);
    expect($change($read['answers'], $baseline)->json('error.code'))->toBe('response_under_review');
    enterTenant($tenant->id);
    Submission::query()->whereKey($amended->id)->update(['status' => SubmissionStatus::Submitted]);
    Form::query()->whereKey($form->id)->update(['closes_at' => now()->subMinute()]);
    expect($change($read['answers'], $baseline)->json('error.code'))->toBe('form_closed');
    enterTenant($tenant->id);
    Form::query()->whereKey($form->id)->update(['closes_at' => null]);

    // A change adds no response.
    expect(Submission::query()->count())->toBe(6);

    // ── 6. The other ways to make it: a template, the question library, and export → re-import ─────────────
    $flush = function () use (&$report): void {
        if (($path = getenv('NHETE_REPORT')) !== false && $path !== '') {
            file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n");
        }
    };
    $flush();
    $host = 'http://acme.meridian.test';
    $publishNew = function (Form $copy) use ($admin, $host, $tenant): Form {
        $this->withHeaders(['X-Builder-Draft' => (string) $copy->draft_version_id]);
        $this->actingAs($admin)->post("{$host}/forms/{$copy->id}/publish");
        enterTenant($tenant->id, $admin->id);

        return Form::query()->findOrFail($copy->id);
    };
    $answerable = function (Form $copy, string $slug) use ($admin, $host, $tenant, $base): array {
        $this->actingAs($admin)->patchJson("{$host}/forms/{$copy->id}/share", [
            'allow_guest_submissions' => true, 'bot_challenge' => 'off', 'guest_rate_limit_per_minute' => null, 'public_slug' => $slug,
        ]);
        enterTenant($tenant->id, $admin->id);
        $copyToken = shareTokenFor(Form::query()->findOrFail($copy->id));
        $post = fn (array $answers): int => $this->postJson("{$host}/api/v1/public/f/{$copyToken}/submissions", ['answers' => $answers])->status();
        $full = $this->postJson("{$host}/api/v1/public/f/{$copyToken}/submissions", ['answers' => $base]);

        return [
            'full_response' => $full->status(),
            'full_response_refused_on' => $full->status() === 422 ? $full->json('error.details.fields') : [],
            'word_cap_refuses' => $post([...$base, 'q1_1' => NheteAnswers::words(1501)]) === 422,
            'required_when_refuses' => $post(array_diff_key($base, ['a07_comment' => 1])) === 422,
            'up_to_two_refuses' => $post([...$base, 'q3_1' => ['access', 'results', 'use']]) === 422,
        ];
    };

    // 6a. Save as a template, start a new form from it, publish it, answer it.
    $this->actingAs($admin)->post("{$host}/forms/{$form->id}/save-as-template", ['name' => 'NHETE', 'description' => null, 'category' => null])
        ->assertSessionHasNoErrors();
    enterTenant($tenant->id, $admin->id);
    $template = FormTemplate::query()->latest('created_at')->firstOrFail();
    $made = $this->actingAs($admin)->post("{$host}/forms/templates/{$template->id}/instantiate");
    preg_match('~/forms/([0-9a-f-]{36})/builder~', (string) $made->headers->get('Location'), $m);
    enterTenant($tenant->id, $admin->id);
    $copy = Form::query()->findOrFail($m[1] ?? '');
    $draftFields = FormField::query()->where('form_version_id', $copy->draft_version_id)->count();
    $fromTemplate = $publishNew($copy);
    $firstPublish = session('toast');

    // A template copy's diagrams still name the ORIGINAL form's images, which publish refuses (FINDING). A person
    // uploads each one again into the copy; so does this, counting the repairs.
    $repairs = 0;
    if ($fromTemplate->current_published_version_id === null) {
        $this->withHeaders(['X-Builder-Draft' => (string) $fromTemplate->draft_version_id]);
        enterTenant($tenant->id, $admin->id);
        $notes = FormField::query()->where('form_version_id', $fromTemplate->draft_version_id)->where('field_type', 'note')->get()
            ->filter(static fn (FormField $f): bool => collect($f->config['content'] ?? [])->contains('type', 'image'));
        foreach ($notes as $note) {
            enterTenant($tenant->id, $admin->id);
            $upload = $this->actingAs($admin)->post("{$host}/forms/{$fromTemplate->id}/content-images",
                ['file' => UploadedFile::fake()->image('again.png', 640, 360)], ['Accept' => 'application/json']);
            $config = $note->config;
            $config['content'] = array_map(static fn (array $b): array => $b['type'] === 'image' ? [...$b, 'attachment_id' => $upload->json('data.id')] : $b, $config['content']);
            enterTenant($tenant->id, $admin->id);
            $this->actingAs($admin)->patchJson("{$host}/forms/{$fromTemplate->id}/fields/{$note->id}", [
                'key' => $note->key, 'label' => $note->label, 'hint' => $note->hint, 'placeholder' => $note->placeholder,
                'is_required' => $note->is_required->value, 'relevant_expression' => $note->relevant_expression, 'appearance' => null,
                'config' => $config, 'validations' => [], 'version' => builderToken($note),
            ])->assertOk();
            $repairs++;
        }
        enterTenant($tenant->id, $admin->id);
        $fromTemplate = $publishNew(Form::query()->findOrFail($fromTemplate->id));
    }
    // M249: a template copy keeps the chapters and the short labels.
    expect($chaptersOf($fromTemplate->current_published_version_id))->toBe($planChapters)
        ->and($shortLabelsOf($fromTemplate->current_published_version_id))->toBe($planShort);
    $report['template'] = [
        'instantiate_status' => $made->status(),
        'draft_fields' => $draftFields,
        'first_publish_toast' => $firstPublish,
        'images_reuploaded_before_publish' => $repairs,
        'publish_toast' => session('toast'),
        'fields' => FormField::query()->where('form_version_id', $fromTemplate->current_published_version_id)->count(),
        'published' => $fromTemplate->current_published_version_id !== null,
        ...($fromTemplate->current_published_version_id !== null ? $answerable($fromTemplate, 'nhete-template') : []),
    ];
    $flush();
    // A template copy keeps every question and every rule, but its diagrams still name the ORIGINAL form's uploads, so
    // its first publish is refused until each is uploaded again (`template-copy-note-images`).
    expect($report['template']['first_publish_toast']['message'] ?? '')->toContain('image is missing, belongs to another form')
        ->and($repairs)->toBe(3)
        ->and($report['template']['fields'])->toBe($report['fields'])
        ->and($report['template']['full_response'] ?? null)->toBe(201)
        ->and($report['template']['word_cap_refuses'] && $report['template']['required_when_refuses'] && $report['template']['up_to_two_refuses'])->toBeTrue();

    // 6b. One indicator question into the question library, and out again into another form.
    enterTenant($tenant->id, $admin->id);
    $source = FormField::query()->where('form_version_id', $fromTemplate->draft_version_id)->where('key', 'a01_use')->firstOrFail();
    $this->withHeaders(['X-Builder-Draft' => (string) $fromTemplate->draft_version_id]);
    $saved = $this->actingAs($admin)->postJson("{$host}/forms/{$fromTemplate->id}/fields/{$source->id}/save-to-library");
    enterTenant($tenant->id, $admin->id); // a request drops the test's RLS context
    $target = app(FormService::class)->create($tenant, $admin, 'Library target');
    enterTenant($tenant->id, $admin->id);
    $this->withHeaders(['X-Builder-Draft' => (string) $target->draft_version_id]);
    $inserted = $this->actingAs($admin)->postJson("{$host}/forms/{$target->id}/fields/from-library", ['library_item_id' => $saved->json('id'), 'section_id' => null]);
    $report['library'] = [
        'save_status' => $saved->status(),
        'insert_status' => $inserted->status(),
        'options_kept' => count($inserted->json('config.options') ?? []) === count($source->config['options'] ?? []),
    ];
    expect($report['library'])->toBe(['save_status' => 200, 'insert_status' => 200, 'options_kept' => true]);

    // 6c. Export the published NHETE to XLSForm, import that file into a new form, publish, answer.
    enterTenant($tenant->id, $admin->id);
    $exported = $this->actingAs($admin)->get("{$host}/forms/{$form->id}/versions/{$form->current_published_version_id}/xlsform");
    $file = tempnam(sys_get_temp_dir(), 'nhete-export').'.xlsx';
    file_put_contents($file, $exported->streamedContent());
    enterTenant($tenant->id, $admin->id);
    $reimport = app(FormService::class)->create($tenant, $admin, 'NHETE re-import');
    enterTenant($tenant->id, $admin->id);
    $this->withHeaders(['X-Builder-Draft' => (string) $reimport->draft_version_id]);
    $imported = $this->actingAs($admin)->post("{$host}/forms/{$reimport->id}/draft/xlsform-import", [
        'file' => new UploadedFile($file, 'nhete-export.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
    ]);
    $report['export_reimport'] = ['export_status' => $exported->getStatusCode(), 'import_status' => $imported->status(), 'import_toast' => session('toast')];
    enterTenant($tenant->id, $admin->id);
    $reimport = $publishNew(Form::query()->findOrFail($reimport->id));
    $report['export_reimport'] += [
        'fields' => FormField::query()->where('form_version_id', $reimport->current_published_version_id ?? $reimport->draft_version_id)->count(),
        'notes_with_content' => FormField::query()->where('form_version_id', $reimport->current_published_version_id ?? $reimport->draft_version_id)
            ->where('field_type', 'note')->whereNotNull('config->content')->count(),
        'published' => $reimport->current_published_version_id !== null,
        'publish_toast' => session('toast'),
        ...($reimport->current_published_version_id !== null ? $answerable($reimport, 'nhete-reimport') : []),
    ];
    $flush();

    // M244: every question comes back by key, every note with its content as the markdown the export wrote
    // (`R-7e134c37`), and every rule the original refuses with: "Required when…" as a `required` formula (`R-ea0cc482`,
    // `R-0ceefbb4`), the word cap's Pattern as `regex()` (`D228`), "up to two" as written. Until M244 every note came back
    // empty and every comment box always required, so the copy refused the response the original takes.
    $notesOf = static fn (string $versionId): Collection => FormField::query()->where('form_version_id', $versionId)
        ->where('field_type', 'note')->get()->keyBy('key');
    // M245, at its merge after M244: a list comes back as a paragraph to an item and a details block as its summary and
    // then its blocks, which is what `flatten()` says the workbook carries (`xlsform-note-lists-details-glossary`).
    $shape = static function (FormField $note): array {
        $blocks = XlsformMarkdown::flatten($note->config['content'] ?? []);

        return [array_column($blocks, 'type'), XlsformMarkdown::plainText($blocks)];
    };
    enterTenant($tenant->id, $admin->id);
    $originalNotes = $notesOf((string) $form->current_published_version_id);
    $copiedNotes = $notesOf((string) $reimport->current_published_version_id);
    $withContent = $originalNotes->filter(static fn (FormField $note): bool => ($note->config['content'] ?? []) !== []);

    // M243: the answer limits come back as settings through the `#meridian` column.
    $reimported = FormField::query()->where('form_version_id', $reimport->current_published_version_id)->get()->keyBy('key');
    expect($reimported['q1_1']->answerLimits()['words'] ?? null)->toBe(['min' => null, 'max' => 1500])
        ->and($reimported['q3_1']->answerLimits())->toBe(['words' => null, 'choices' => ['min' => null, 'max' => 2], 'exclusive' => ['noview']]);

    // M249: export writes each chapter as an outer group and each short label as a choices column, so both come back;
    // a progress label has no XLSForm column (`xlsform-progress-label`), so it does not.
    $reimportedVersion = $reimport->current_published_version_id ?? $reimport->draft_version_id;
    enterTenant($tenant->id, $admin->id); // a request drops the test's RLS context
    expect($chaptersOf($reimportedVersion))->toBe($planChapters)
        ->and($shortLabelsOf($reimportedVersion))->toBe($planShort)
        ->and(FormSection::query()->where('form_version_id', $reimportedVersion)->whereNotNull('progress_label')->count())->toBe(0);

    expect($report['export_reimport']['import_status'])->toBe(302)
        ->and($report['export_reimport']['fields'])->toBe($report['fields'])
        ->and($report['export_reimport']['published'])->toBeTrue()
        ->and($report['export_reimport']['full_response'])->toBe(201, json_encode($report['export_reimport']['full_response_refused_on']))
        ->and($report['export_reimport']['word_cap_refuses'])->toBeTrue()
        ->and($report['export_reimport']['required_when_refuses'])->toBeTrue()
        ->and($report['export_reimport']['up_to_two_refuses'])->toBeTrue();

    // A note whose content, once its picture is left out, is one paragraph of plain words comes back as that label,
    // which shows the same words (a plain short note stays a label on import); every other comes back as content.
    $asLabel = [];
    foreach ($withContent as $key => $note) {
        [$types, $words] = $shape($note);
        if (($copiedNotes[$key]->config['content'] ?? []) === [] && $types === ['paragraph']) {
            expect($copiedNotes[$key]->label)->toBe($words, "the note {$key} came back with other words");
            $asLabel[] = $key;

            continue;
        }
        expect($shape($copiedNotes[$key]))->toBe([$types, $words], "the note {$key} came back changed");
    }
    $report['export_reimport']['notes_back_as_label'] = $asLabel;
    $flush();
    expect($report['export_reimport']['notes_with_content'])->toBe($withContent->count() - count($asLabel));

    // ── 7. A term a note marks is removed from the next draft's glossary: publish refuses, naming the word ──────────
    enterTenant($tenant->id, $admin->id);
    $form = Form::query()->findOrFail($form->id);
    $word = $marks[0]['term'];
    $entry = collect($this->actingAs($admin)->getJson("{$host}/forms/{$form->id}/glossary")->assertOk()->json('data'))
        ->first(static fn (array $e): bool => Glossary::key($e['term']) === Glossary::key($word));
    $this->actingAs($admin)->deleteJson("{$host}/forms/{$form->id}/glossary/{$entry['id']}")->assertNoContent();
    $this->actingAs($admin)->post("{$host}/forms/{$form->id}/publish");
    enterTenant($tenant->id, $admin->id);

    expect(Form::query()->findOrFail($form->id)->current_published_version_id)->toBe($version->id)
        ->and(json_encode(session('toast') ?? session('errors')?->getBag('default')->toArray(), JSON_UNESCAPED_UNICODE))
        ->toContain('glossary word “'.$word.'” is not in this form’s glossary');
})->group('nhete');
