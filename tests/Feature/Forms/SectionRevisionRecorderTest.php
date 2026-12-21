<?php

declare(strict_types=1);

use App\Enums\FieldType;
use App\Enums\SectionRevisionKind;
use App\Models\Form;
use App\Models\FormSection;
use App\Models\FormSectionRevision;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Forms\BuilderPresenter;
use App\Services\Forms\FormBuilderService;
use App\Services\Forms\FormService;
use App\Services\Forms\PublishService;
use App\Services\Forms\RestoreService;
use App\Services\Forms\SectionRevisionRecorder;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M281 (`R-ed3b1699`) — a section's history is written by the builder's own saves
|--------------------------------------------------------------------------
| Through `FormBuilderService::updateSection()`, the way the builder's route reaches it: a save records only the settings
| it changed, an unchanged re-send records nothing, a Put back is marked only for the section's own entry, and the history
| follows the section through a publish and a restore by its lineage. A copied section starts a history of its own. None
| of it is audited.
|
| ⚠️ Helpers are prefixed `sectionHistory*`: Pest loads every test file into one process.
*/

beforeEach(fn () => TenantContext::flush());

/** @return array{user: User, form: Form} */
function sectionHistorySetup(): array
{
    $tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'default_locale' => 'en']);
    $user = User::factory()->create(['name' => 'Ana Reyes']);
    enterTenant($tenant->id, $user->id);

    return ['user' => $user, 'form' => app(FormService::class)->create($tenant, $user, 'Household survey')->refresh()];
}

/** A section with one question in it, so the form can be published. */
function sectionHistoryAdd(Form $form, User $user): FormSection
{
    $builder = app(FormBuilderService::class);
    $section = $builder->addSection($form->refresh())->refresh();
    $builder->addField($form->refresh(), $user, FieldType::ShortText, $section->id);

    return $section;
}

/** The builder's save, built from the section as the builder holds it, with these settings changed. */
function sectionHistorySave(Form $form, FormSection $section, User $user, array $changes): FormSection
{
    $row = app(BuilderPresenter::class)->section($section->refresh());

    return app(FormBuilderService::class)->updateSection($form->refresh(), $section, [...$row, ...$changes], $row['version'], $user);
}

/** @return list<FormSectionRevision> oldest first */
function sectionHistoryOf(FormSection $section): array
{
    return array_values(FormSectionRevision::query()->where('lineage_id', $section->refresh()->lineage_id)->orderBy('created_at')->orderBy('id')->get()->all());
}

it('records only the settings a save changed, with who, before and after — and nothing for an unchanged re-send', function (): void {
    ['user' => $user, 'form' => $form] = sectionHistorySetup();
    $section = sectionHistoryAdd($form, $user);
    $audits = DB::table('audits')->count();

    sectionHistorySave($form, $section, $user, ['label' => 'Household members', 'relevant_expression' => '${consent} = \'yes\'']);
    sectionHistorySave($form, $section, $user, []); // the builder's undo replay, the edit journal: the same row again

    $history = sectionHistoryOf($section);
    expect($history)->toHaveCount(1)
        ->and($history[0]->kind)->toBe(SectionRevisionKind::Edited)
        ->and($history[0]->user_id)->toBe($user->id)
        ->and($history[0]->section_key)->toBe($section->key)
        ->and($history[0]->changes)->toEqual([
            ['setting' => 'label', 'before' => 'New section', 'after' => 'Household members'],
            ['setting' => 'relevant_expression', 'before' => null, 'after' => '${consent} = \'yes\''],
        ])
        // ⛔ Not the audit ledger: draft edits stay out of `audits` (audit-compliance-logging-spec.md).
        ->and(DB::table('audits')->count())->toBe($audits);
});

it('records the repeat settings, and a key change under the key it had before', function (): void {
    ['user' => $user, 'form' => $form] = sectionHistorySetup();
    $section = sectionHistoryAdd($form, $user);
    $key = $section->key;

    sectionHistorySave($form, $section, $user, ['is_repeatable' => true, 'min_instances' => 1, 'max_instances' => 5, 'repeat_layout' => 'table']);
    sectionHistorySave($form, $section, $user, ['key' => 'members']);

    [$repeat, $rename] = sectionHistoryOf($section);
    expect(array_column($repeat->changes, 'setting'))->toBe(['is_repeatable', 'min_instances', 'max_instances', 'repeat_layout'])
        ->and($rename->changes)->toEqual([['setting' => 'key', 'before' => $key, 'after' => 'members']])
        ->and($rename->section_key)->toBe('members');
});

it('diffs every setting the builder is sent, not a list of its own', function (): void {
    // A setting a later increment adds to the section reaches the history with no edit here (#610's `page_width`, #626's
    // `chapter`): the diff reads the keys of the section as the builder holds it.
    $changes = SectionRevisionRecorder::changes(
        ['label' => 'A', 'page_width' => null],
        ['label' => 'A', 'page_width' => 'wide', 'chapter' => 'Part 1'],
    );

    expect($changes)->toBe([
        ['setting' => 'page_width', 'before' => null, 'after' => 'wide'],
        ['setting' => 'chapter', 'before' => null, 'after' => 'Part 1'],
    ]);
});

it('marks a save that puts back an entry of this section, and an unknown entry as an ordinary edit', function (): void {
    ['user' => $user, 'form' => $form] = sectionHistorySetup();
    $section = sectionHistoryAdd($form, $user);
    $other = sectionHistoryAdd($form, $user);
    sectionHistorySave($form, $section, $user, ['label' => 'Household']);
    sectionHistorySave($form, $other, $user, ['label' => 'Farm']);
    $entry = sectionHistoryOf($section)[0];

    sectionHistorySave($form, $section, $user, ['label' => 'New section', 'put_back_of' => $entry->id]);
    sectionHistorySave($form, $section, $user, ['label' => 'Home', 'put_back_of' => sectionHistoryOf($other)[0]->id]);

    [, $putBack, $plain] = sectionHistoryOf($section);
    expect($putBack->kind)->toBe(SectionRevisionKind::PutBack)->and($putBack->put_back_of)->toBe($entry->id)
        ->and($plain->kind)->toBe(SectionRevisionKind::Edited)->and($plain->put_back_of)->toBeNull();
});

it('follows the section through a publish and a restore by its lineage, never by its key', function (): void {
    ['user' => $user, 'form' => $form] = sectionHistorySetup();
    $section = sectionHistoryAdd($form, $user);
    $key = $section->key;
    sectionHistorySave($form, $section, $user, ['label' => 'Household']);

    $published = app(PublishService::class)->publish($form->refresh(), $user);
    $next = FormSection::query()->where('form_version_id', $form->refresh()->draft_version_id)->where('key', $key)->firstOrFail();
    expect($next->id)->not->toBe($section->id)->and($next->lineage_id)->toBe($section->lineage_id);

    sectionHistorySave($form, $next, $user, ['label' => 'Household members']);
    expect(sectionHistoryOf($next))->toHaveCount(2);

    // Restoring the published version brings its section back into the draft: still the same section's history.
    app(RestoreService::class)->restore($form->refresh(), $published, $user);
    $restored = FormSection::query()->where('form_version_id', $form->refresh()->draft_version_id)->where('key', $key)->firstOrFail();
    expect($restored->lineage_id)->toBe($section->lineage_id)
        ->and(array_map(static fn (FormSectionRevision $r): string => $r->changes[0]['after'], sectionHistoryOf($restored)))
        ->toBe(['Household', 'Household members']);
});

it('records a section whose condition a key rename carried, as the renamer’s edit, and the renamed section once (R-31b07b24)', function (): void {
    // At the merge point M281 took M242's updateSectionCarrying(): KeyRenameCarrier rewrites the other section's condition,
    // and that section's history now says so; the renamed section's own save holds its whole change in one entry.
    ['user' => $user, 'form' => $form] = sectionHistorySetup();
    $roster = sectionHistoryAdd($form, $user);
    sectionHistorySave($form, $roster, $user, ['key' => 'roster', 'is_repeatable' => true]);
    $after = sectionHistoryAdd($form, $user);
    sectionHistorySave($form, $after, $user, ['relevant_expression' => 'count(${roster}) > 0']);

    sectionHistorySave($form, $roster, $user, ['key' => 'members']);

    $carried = sectionHistoryOf($after);
    $own = sectionHistoryOf($roster);
    expect($after->refresh()->relevant_expression)->toBe('count(${members}) > 0')
        ->and($carried)->toHaveCount(2)
        ->and($carried[1]->kind)->toBe(SectionRevisionKind::Edited)
        ->and($carried[1]->changes)->toEqual([['setting' => 'relevant_expression', 'before' => 'count(${roster}) > 0', 'after' => 'count(${members}) > 0']])
        ->and($carried[1]->user_id)->toBe($user->id)
        ->and($own)->toHaveCount(2)
        ->and($own[1]->changes)->toEqual([['setting' => 'key', 'before' => 'roster', 'after' => 'members']]);
});

it('starts a copied section with a history of its own', function (): void {
    ['user' => $user, 'form' => $form] = sectionHistorySetup();
    $section = sectionHistoryAdd($form, $user);
    sectionHistorySave($form, $section, $user, ['label' => 'Household']);

    $copy = app(FormBuilderService::class)->duplicateSection($form->refresh(), $user, $section->refresh())->section;

    expect($copy)->not->toBeNull()
        ->and($copy->refresh()->lineage_id)->not->toBe($section->lineage_id)
        ->and(sectionHistoryOf($copy))->toBe([]);
});
