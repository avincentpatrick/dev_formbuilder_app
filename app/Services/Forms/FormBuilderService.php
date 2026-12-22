<?php

declare(strict_types=1);

namespace App\Services\Forms;

use App\Enums\FieldType;
use App\Enums\RequiredMode;
use App\Enums\SubmissionStatus;
use App\Exceptions\Forms\BuilderConflictException;
use App\Exceptions\Forms\FormException;
use App\Models\FieldLibrary;
use App\Models\Form;
use App\Models\FormField;
use App\Models\FormFieldValidation;
use App\Models\FormSection;
use App\Models\FormVersion;
use App\Models\User;
use App\Support\Forms\ConversionPlan;
use App\Support\Forms\DefaultFieldRules;
use App\Support\Forms\FieldTypeConversion;
use App\Support\Forms\OtherSpecify;
use App\Support\Migrations\BuilderRevisionTriggers;
use App\Support\Tenancy\PlatformRowCounter;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * The interactive builder's fine-grained mutation surface (Increment D4a; form-versioning-schema-migration
 * §3/§8). Every operation edits the form's CURRENT DRAFT version only — the draft_child RLS guard is the DB
 * backstop, and {@see self::assertDraftChild()} is the clean service-level guard that turns a write against a
 * published version into a 422 instead of a silent zero-row write (M89: this said `403`, and the only caller
 * has mapped it to 422 since it was written).
 *
 * Concurrency model (§8):
 *  - CONTENT edits (updateField/updateSection) are optimistic: the client MUST echo the token it last read
 *    ({@see self::rowVersion()}, the row's `revision` since M276; required since M196, `D189`), and the token is compared with the row re-read UNDER ITS ROW LOCK,
 *    never with the copy route binding loaded; a drift throws {@see BuilderConflictException} (→ 409) carrying
 *    the fresh row. Until M196 the check ran before the transaction against the bound copy, so two saves that
 *    both bound the row before either wrote both passed — the lost update the token exists to stop.
 *  - STRUCTURAL edits (add/delete/duplicate/reorder) are serialized by a `forms`-row FOR UPDATE lock and
 *    carry no token. Reorder writes through the BASE query builder (`toBase()`) so it does NOT bump
 *    `updated_at` — a positional change must not spuriously 409 the next content PATCH. Until M176 this sentence
 *    was false: Eloquent's own `update()` adds `updated_at`, and every row of the draft was re-stamped per move.
 *
 * Expressions (`relevant_expression`, validation `expression`) are persisted UNVALIDATED — the expression
 * engine is the deferred ADR-0004 work.
 */
final class FormBuilderService
{
    /** The token's format before M276: `updated_at`, which a page open across that deploy still holds. */
    private const LEGACY_VERSION_FORMAT = 'Y-m-d\TH:i:s.uP';

    /**
     * The optimistic-concurrency token for a content row: its REVISION, as a string of digits (M276, `R-9511b200`,
     * `R-4b2ff279`). Database triggers move it on every content write — a rules-only save and a mass update included,
     * a move excepted ({@see BuilderRevisionTriggers}). The client echoes it back exactly, and
     * compares two of them as numbers: a page that rendered a row OLDER than a token it has already seen confirmed read
     * the row before its own save committed, which the builder must not take for someone else's write.
     *
     * Until M276 it was `updated_at` at SECOND precision (`timestampsTz()` is `timestamp(0)`), so two edits inside one
     * second carried one token, and a rules-only save, which issues no UPDATE on `form_fields`, did not move it at all.
     */
    public static function rowVersion(Model $row): ?string
    {
        $revision = $row->getAttribute('revision');

        // A row created in this request never loaded the column's default, and a rule inserted after it moves it: read
        // the stored value rather than guess one. Every other path hands the presenter a row read after its write.
        if (! is_int($revision) && $row->exists) {
            $stored = $row->newQuery()->whereKey($row->getKey())->value('revision');
            $revision = $stored === null ? null : (int) $stored;
            $row->setAttribute('revision', $revision);
            $row->syncOriginalAttribute('revision');
        }

        return is_int($revision) ? (string) $revision : null;
    }

    /** The pre-M276 token, kept only so a page open across that deploy can still save ({@see assertNoDrift()}). */
    private static function legacyRowVersion(Model $row): ?string
    {
        $updatedAt = $row->getAttribute('updated_at');

        return $updatedAt instanceof Carbon ? $updatedAt->format(self::LEGACY_VERSION_FORMAT) : null;
    }

    // ── Sections ────────────────────────────────────────────────────────────────

    public function addSection(Form $form): FormSection
    {
        return DB::transaction(function () use ($form): FormSection {
            $draft = $this->lockDraft($form);

            // M221: `is_repeatable` set here, not left to the column's default. A model made by `create()` never reads a
            // default back, so the reply said `null`, the builder sent that back with its first edit, and `boolean`
            // refused every save of the new section until a reload.
            return FormSection::create([
                'form_version_id' => $draft->id,
                'key' => $this->uniqueKey($draft, 'section', 'form_sections'),
                'label' => 'New section',
                'is_repeatable' => false,
                'sequence' => $this->nextSectionSequence($draft),
            ]);
        });
    }

    /**
     * M281 (`R-ed3b1699`): a save that changes a setting writes the section's history, inside this transaction and after
     * the section row's lock ({@see SectionRevisionRecorder}); `$data['put_back_of']` names the entry a Put back restores.
     * `$user` is who the history names — null only for a caller with no member behind it.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateSection(Form $form, FormSection $section, array $data, string $expectedVersion, ?User $user = null): FormSection
    {
        return $this->updateSectionCarrying($form, $section, $data, $expectedVersion, $user)[0];
    }

    /**
     * M242 (`R-ade0b598`) — {@see updateSection()}, and what a rename of the section's key carried into the rest of the
     * draft (`count(${roster})`, a repeat's piped answers); null when the key did not change. `$user` is who the
     * rewritten questions' and sections' history names, and this section's own (M281).
     *
     * @param  array<string, mixed>  $data
     * @return array{0: FormSection, 1: ?CarriedReferences}
     */
    public function updateSectionCarrying(Form $form, FormSection $section, array $data, string $expectedVersion, ?User $user): array
    {
        $this->assertDraftChild($form, $section);

        return DB::transaction(function () use ($form, $section, $data, $expectedVersion, $user): array {
            $this->assertStillDraftChild($form, $section);

            // M242: a rename rewrites other rows, so it takes the draft's locks first, in publish's order (writeField()).
            $renaming = (string) $data['key'] !== $section->key;

            if ($renaming) {
                $this->lockForRename($form);
            }

            // M196 (`R-036f3226`, `D189`): the one section row, locked, then the token checked against it — convertField()'s
            // order. It is the row the UPDATE below locks anyway, so no new acquisition order is introduced. A locking
            // SELECT is filtered by the update policy rather than erroring, so a row no longer in the draft matches nothing.
            $locked = FormSection::query()->whereKey($section->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                throw FormException::childRemovedDuringEdit();
            }

            $this->assertNoDrift($locked, $expectedVersion);

            // M281: the section as it was, read from the row this save holds the lock on.
            $recorder = app(SectionRevisionRecorder::class);
            $before = $recorder->snapshot($locked);

            $section->fill([
                'key' => $this->freeKey(FormSection::query(), $section, (string) $data['key']),
                'label' => $data['label'],
                'description' => $data['description'] ?? null,
                'is_repeatable' => (bool) ($data['is_repeatable'] ?? false),
                'min_instances' => $data['min_instances'] ?? null,
                'max_instances' => $data['max_instances'] ?? null,
                // M185 (`R-0a7275ce`): cards are stored as null, so a section never set to a table hashes as it always did.
                'repeat_layout' => ($data['repeat_layout'] ?? null) === 'table' ? 'table' : null, 'page_width' => ($data['page_width'] ?? null) === 'wide' ? 'wide' : null,
                // M249 (`progress-chapters`, `D233`): trimmed, and blank is none — so a section never given either hashes as it did.
                'chapter' => self::plainOrNull($data['chapter'] ?? null),
                'progress_label' => self::plainOrNull($data['progress_label'] ?? null),
                'relevant_expression' => $data['relevant_expression'] ?? null,
            ]);
            // M249: an imported chapter's names in other languages go when the section stops starting it, so a snapshot never
            // carries translations of a chapter that is not there.
            if ($section->chapter === null) {
                $section->chapter_translations = null;
            }
            $section->save();

            // M242 then M281: the carry runs first, so this section's own entry below holds its whole change, any text of
            // its own the carry rewrote included — the order updateFieldCarrying() keeps for a question.
            $carried = $renaming && $locked->key !== $section->key
                ? app(KeyRenameCarrier::class)->carry($form, $section->form_version_id, $locked->key, $section->key, null, $user, $section->id)
                : null;

            $section->refresh();
            $putBackOf = $data['put_back_of'] ?? null;
            $recorder->recordEdit($form, $section, $user, $before, $recorder->snapshot($section), is_string($putBackOf) ? $putBackOf : null);

            return [$section, $carried];
        });
    }

    /**
     * @param  list<string>  $fieldIds  M240 — questions of this section to delete WITH it, in the same transaction: the
     *                                  builder's undo of a section copy names the copies it made. Every other question of
     *                                  the section is moved to the top level, as before.
     */
    public function deleteSection(Form $form, FormSection $section, User $user, array $fieldIds = []): void
    {
        DB::transaction(function () use ($form, $section, $user, $fieldIds): void {
            $draft = $this->lockDraft($form);
            // M90: the RE-READING guard, not the route-bound one. Holding the `forms` lock does not bound
            // this staleness — `lockDraft()` re-reads and returns a FRESH draft, so the lock says nothing
            // about the `$form` this guard compares. See the note on assertStillDraftChild().
            $this->assertStillDraftChild($form, $section);

            if ($fieldIds !== []) {
                // Only questions still in THIS section: one another tab moved out meanwhile is not the copy's to delete.
                FormField::query()->where('form_version_id', $draft->id)->where('form_section_id', $section->id)
                    ->whereIn('id', array_values(array_unique($fieldIds)))->get()
                    ->each(static fn (FormField $field) => $field->delete()); // cascades its validations
            }

            // M188 (`R-3894369d`): the section's questions are moved to the top level, so each one's history says so —
            // the database moves them (below), so nothing else would.
            $recorder = app(FieldRevisionRecorder::class);
            $before = $recorder->positions($draft);
            $labels = $recorder->sectionLabels($draft);
            // The FK is ON DELETE SET NULL — the section's fields become ungrouped, not deleted.
            $section->delete();
            $recorder->recordMoves($form, $draft, $user, $before, $recorder->positions($draft), $labels);
        });
    }

    // ── Fields ──────────────────────────────────────────────────────────────────

    public function addField(Form $form, User $user, FieldType $type, ?string $sectionId): FormField
    {
        return DB::transaction(function () use ($form, $user, $type, $sectionId): FormField {
            $draft = $this->lockDraft($form);
            $section = $this->resolveDraftSectionId($draft, $sectionId);

            $field = FormField::create([
                'form_version_id' => $draft->id,
                'form_section_id' => $section,
                'key' => $this->uniqueKey($draft, 'field', 'form_fields'),
                'field_type' => $type,
                'label' => $type->label(),
                'is_required' => RequiredMode::Optional,
                'config' => $this->defaultConfig($type),
                'sequence' => $this->nextFieldSequence($draft),
                'created_by' => $user->id,
            ]);

            // M112 — the per-type checks an author should not have to write by hand. Same transaction and
            // the same seam as defaultConfig() above; the registry is total, so a thirty-second field type
            // is a PHPStan error rather than a silent "no defaults".
            //
            // ⚠️ It writes through the same columns as replaceValidations(), deliberately not through it:
            // that method matches what it is sent against the field's existing rows (M126), which is right
            // for a save and pointless for a create. A new field has none to match.
            foreach (DefaultFieldRules::for($type) as $index => $row) {
                FormFieldValidation::create([
                    'form_version_id' => $draft->id,
                    'form_field_id' => $field->id,
                    'rule_type' => $row['rule_type'],
                    'rule_value' => $row['rule_value'],
                    'error_message' => $row['error_message'],
                    'sequence' => $index,
                ]);
            }

            return $field;
        });
    }

    /**
     * ⛔ THE ONLY MUTATOR HERE THAT CAN REACH A FOREIGN-KEY VIOLATION, AND THE REASON IS THE LOCK.
     * Every deleter of a draft child — deleteField(), deleteSection(), PublishService, RestoreService,
     * XlsformImporter, FormService::archive() — takes the same `forms`-row FOR UPDATE lock, so the
     * structural mutators here are serialized against them and their check-then-write cannot race.
     * updateField() and updateSection() are the two that deliberately do not take THAT lock (§3.4
     * declines to serialize content edits on the `forms` row), and of those only this one writes
     * foreign keys: replaceValidations()
     * INSERTs `form_field_id` and `related_form_field_id`, both declared `cascadeOnDelete()` and both
     * IMMEDIATE — there is no DEFERRABLE anywhere in database/migrations/.
     *
     * ⚠ assertStillDraftChild() narrows the window and cannot close it: it re-reads before the write,
     * so a delete committing between that re-read and the INSERT still reaches the constraint. What
     * escaped was SQLSTATE 23503, which no renderable claims — the builder's `fetch` got the
     * framework's generic JSON 500 and showed "Server Error" — instead of the 422 respond() exists
     * to produce.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateField(Form $form, FormField $field, User $user, array $data, string $expectedVersion): FormField
    {
        return $this->updateFieldCarrying($form, $field, $user, $data, $expectedVersion)[0];
    }

    /**
     * M242 (`R-ade0b598`) — {@see updateField()}, and what a rename of the question's key carried into the rest of the
     * draft; null when the key did not change.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: FormField, 1: ?CarriedReferences}
     */
    public function updateFieldCarrying(Form $form, FormField $field, User $user, array $data, string $expectedVersion): array
    {
        $this->assertDraftChild($form, $field);

        try {
            return $this->writeField($form, $field, $user, $data, $expectedVersion);
        } catch (QueryException $e) {
            // The CODE, never the driver's message text or the constraint name: the house rule stated in
            // SavedReportViewService::guardName() and SubmissionPipeline, and the reason is locale
            // independence. Anything that is not the foreign key — 23505 on the key-uniqueness race,
            // 23514 on the rule XOR check, 42501 when RLS refuses the row outright — keeps the
            // behaviour it has today rather than being silently relabelled.
            if ((string) $e->getCode() !== '23503') {
                throw $e;
            }

            // WHICH of the two foreign keys lost its target, decided by a re-read rather than by parsing
            // the constraint name out of the driver's message. The catch sits OUTSIDE the transaction, so
            // the violation has already rolled back and the connection is usable again; under
            // RefreshDatabase DB::transaction() opened a SAVEPOINT, so the caller's transaction survives.
            throw $field->newQuery()->whereKey($field->getKey())->exists()
                ? FormException::relatedFieldRemovedDuringEdit()
                : FormException::childRemovedDuringEdit();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: FormField, 1: ?CarriedReferences}
     */
    private function writeField(Form $form, FormField $field, User $user, array $data, string $expectedVersion): array
    {
        return DB::transaction(function () use ($form, $field, $user, $data, $expectedVersion): array {
            $this->assertStillDraftChild($form, $field);

            // ⛔ M242 (`R-ade0b598`) — A RENAME TAKES THE DRAFT'S LOCKS FIRST, AND ONLY A RENAME. It rewrites other rows of the
            // draft ({@see KeyRenameCarrier}), so it takes the `forms` row and then every section, question and rule in
            // publish's order before anything below; the lock set below then re-locks rows this transaction already
            // holds. An edit that keeps its key takes no `forms` lock, as §3.4 says. Decided against the bound copy: a
            // rename that landed since binding moved the token, and the check below answers it with a 409.
            $renaming = (string) $data['key'] !== $field->key;

            if ($renaming) {
                $this->lockForRename($form);
            }

            // ⛔ M91 — THE ACQUISITION ORDER, MADE UNCONDITIONAL. Without this the order of row touches
            // depends on whether the payload is DIRTY. Eloquent's save() checks isDirty() before it
            // issues anything, so resubmitting an identical payload skips the UPDATE on `form_fields`
            // entirely and this transaction's first lock lands on `form_field_validations` instead —
            // the reverse of the publisher's, which takes `form_fields` (PublishService, all rows in one
            // statement) and only then the validation rows. Two transactions, opposite order, and
            // Postgres answers 40P01. ⚠️ THAT IS NOT A RENDERABLE FAILURE HERE: updateField()'s typed
            // catch re-throws anything that is not 23503, so the loser reached the builder as the
            // framework's generic JSON 500 — the same unrendered answer M89 fixed for the constraint case.
            //
            // ⛔ AND THIS IS NOT A REVERSAL OF §3.4, WHICH IS THE FIRST THING A READER WILL ASSUME.
            // `docs/form-versioning-schema-migration.md` §3.4 declines the **forms**-row lock for ordinary
            // field-level edits and says §8 covers them at finer grain. This is that finer grain: one row,
            // the one this transaction is already about to write, and no `forms` row is touched. The
            // deliberate no-lock note on assertStillDraftChild() below is about the same forms-row lock
            // and is untouched.
            //
            // ⚠️ §8 IS THE OTHER SENTENCE A READER WILL REACH FOR, AND IT SURVIVES INTACT. It says
            // `form_sections`/`form_fields`/`form_field_validations` use *"optimistic concurrency, not
            // locking"*, with `updated_at` as the token and a 409 on drift. That mechanism ARBITRATES
            // CONFLICTS; this lock does not. It is transaction scoped, held for the width of one write, and
            // exists so two transactions agree on the ORDER they touch two tables in.
            // ⛔ M196 (`R-036f3226`, `D189`) — BUT THE TOKEN IS NOW READ UNDER IT, AND THAT IS WHAT MAKES IT A TOKEN.
            // Until M196 assertNoDrift() ran before this transaction opened, against the copy route binding
            // loaded, so two saves that both bound the row before either wrote both passed and the second
            // silently undid the first. The check below compares the token with the row as it stands once
            // this transaction holds it — convertField()'s order. The lock is still not a second mechanism;
            // it is the moment at which the one mechanism can no longer be raced.
            //
            // ⚠️ A LOCKING SELECT IS FILTERED BY THE UPDATE POLICY'S USING EXPRESSION RATHER THAN
            // ERRORING, so a row that has stopped being a draft child between the guard above and here
            // matches nothing — which is the same verdict the guard would have reached, reported through
            // the same exception rather than as a silent zero-row UPDATE.
            // ⛔ M92 — THE LOCK SET, NOT JUST THE LOCK. M91 took THIS field row and stopped there, which
            // closed the cross-TABLE cycle and left a cross-ROW one inside `form_fields`. A validation
            // rule naming another field resolves to a SIBLING id, and the INSERT's foreign key takes
            // FOR KEY SHARE on that sibling's row — a row a `whereKey()` lock never touched. The
            // publisher locks every field of the draft, so it can hold the sibling and want this one
            // while this transaction holds this one and wants the sibling. 40P01, one table, both paths.
            //
            // The sibling resolution is therefore HOISTED ABOVE the lock: you cannot order a lock set you
            // have not computed yet. Both sides now take `form_fields` in ascending id order.
            //
            // ⚠️ ONLY THE SIBLINGS THE PAYLOAD ACTUALLY REFERENCES. The row that filed this prescribed a
            // re-read over "[$field->id, ...$siblingIds]", and replaceValidations() resolves EVERY
            // sibling in the version — locking that set would serialize every concurrent field edit in a
            // draft, which is a §3.4 reversal by accident rather than a bug fix. A payload with no
            // cross-field rule locks exactly one row, as it did before this change.
            $siblingIdByKey = $this->resolveValidationSiblings($field, $data['validations'] ?? []);

            $lockIds = array_values(array_unique([$field->getKey(), ...array_values($siblingIdByKey)]));
            sort($lockIds);

            // ⚠️ A LOCKING SELECT IS FILTERED BY THE UPDATE POLICY'S USING EXPRESSION RATHER THAN
            // ERRORING, so a row that has stopped being a draft child between the guard above and here
            // matches nothing — which is the same verdict the guard would have reached, reported through
            // the same exception rather than as a silent zero-row UPDATE. With a set rather than a single
            // key that verdict is read from the RETURNED IDS: this field's own row missing is the removal
            // the guard is for. A SIBLING missing is deliberately NOT decided here — the stale id stays in
            // the map, the INSERT raises 23503, and updateField()'s typed catch answers
            // relatedFieldRemovedDuringEdit(), which is a 422 a person can act on rather than a silent null.
            $lockedIds = FormField::query()->whereIn('id', $lockIds)->orderBy('id')->lockForUpdate()->pluck('id');

            if (! $lockedIds->contains($field->getKey())) {
                throw FormException::childRemovedDuringEdit();
            }

            // M188 (`R-3894369d`): the question as it stands, re-read under the lock — never the route-bound copy, which
            // can be a request old — so its history records what THIS save changed. A plain SELECT, so no lock is added.
            // M196: the same re-read is what the token is checked against, so a 409 carries this row, not the copy.
            $current = FormField::query()->whereKey($field->getKey())->firstOrFail();
            $this->assertNoDrift($current, $expectedVersion);

            $recorder = app(FieldRevisionRecorder::class);
            $before = $recorder->snapshot($current);

            $field->fill([
                'key' => $this->freeKey(FormField::query(), $field, (string) $data['key']),
                'label' => $data['label'],
                'hint' => $data['hint'] ?? null,
                'placeholder' => $data['placeholder'] ?? null,
                'is_required' => RequiredMode::from((string) $data['is_required']),
                'relevant_expression' => $data['relevant_expression'] ?? null,
                'appearance' => $data['appearance'] ?? null,
                'config' => $data['config'] ?? [],
                'default_value' => $data['default_value'] ?? null,
                // M134 (`R-6d7b9ff7`) — written only when sent: the builder's undo restores a formula default with it.
                ...(array_key_exists('default_value_is_expression', $data) ? ['default_value_is_expression' => (bool) $data['default_value_is_expression']] : []),
                'is_pii' => (bool) ($data['is_pii'] ?? false),
                'is_sensitive' => (bool) ($data['is_sensitive'] ?? false),
                'is_queryable' => (bool) ($data['is_queryable'] ?? false),
                'indexed_data_type' => ($data['is_queryable'] ?? false) ? ($data['indexed_data_type'] ?? null) : null,
                'updated_by' => $user->id,
            ])->save();

            $this->replaceValidations($field, $data['validations'] ?? [], $siblingIdByKey);

            // M242 — before this save is recorded, so its record holds the question's own carried text with the rename.
            $carried = $renaming && $current->key !== $field->key
                ? app(KeyRenameCarrier::class)->carry($form, $field->form_version_id, $current->key, $field->key, $field->id, $user)
                : null;

            $field->refresh();
            // Last, after every lock this save takes: the revision's only foreign keys are to `tenants` and `users`, which
            // no builder path locks, so the M91/M92 order is unchanged. `put_back_of` names the entry a Put back restores.
            $putBackOf = $data['put_back_of'] ?? null;
            $recorder->recordEdit($form, $field, $user, $before, $recorder->snapshot($field), is_string($putBackOf) ? $putBackOf : null);

            return [$field, $carried];
        });
    }

    /**
     * M242 — a rename's locks: the `forms` row (as every structural mutator and publish take it), then the draft's
     * sections, questions and rules, each by ascending id — {@see PublishService}'s order, so a rename and a publish
     * cannot each hold what the other wants.
     */
    private function lockForRename(Form $form): void
    {
        $draft = $this->lockDraft($form);

        FormSection::query()->where('form_version_id', $draft->id)->orderBy('id')->lockForUpdate()->pluck('id');
        FormField::query()->where('form_version_id', $draft->id)->orderBy('id')->lockForUpdate()->pluck('id');
        FormFieldValidation::query()->where('form_version_id', $draft->id)->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /**
     * M172 (`R-a44638b6`, `D133`) — how many responses to this form, in ANY version, hold an answer to this question's key:
     * the number the builder's delete dialog states ("N responses hold answers to this question. They keep them, marked as
     * removed from the form."). Counted by key in `submission_answers.answers` — ids change at every publish and the key
     * is what every version shares — not in `submission_answer_index`, which holds only the queryable scalar questions. A
     * draft response is not one yet (`Submission::scopeCountable()`), a deleted one is gone, and an answer left empty is no
     * answer. A question inside a repeatable section is looked for in each of its instances.
     */
    public function answeredCount(Form $form, FormField $field): int
    {
        $section = $field->form_section_id === null
            ? null
            : FormSection::query()->whereKey($field->form_section_id)->first(['key', 'is_repeatable']);
        $empty = "('null'::jsonb, '\"\"'::jsonb, '[]'::jsonb, '{}'::jsonb)";

        $query = DB::table('submissions')
            ->join('submission_answers', 'submission_answers.submission_id', '=', 'submissions.id')
            ->where('submissions.form_id', $form->id)
            ->whereNull('submissions.deleted_at')
            ->where('submissions.status', '!=', SubmissionStatus::Draft->value);

        if ($section !== null && $section->is_repeatable === true) {
            $query->whereRaw(
                'exists (select 1 from jsonb_array_elements(case when jsonb_typeof(submission_answers.answers -> ?) = \'array\' '
                ."then submission_answers.answers -> ? else '[]'::jsonb end) as instance "
                ."where coalesce(instance -> ?, 'null'::jsonb) not in {$empty})",
                [$section->key, $section->key, $field->key],
            );
        } else {
            $query->whereRaw("coalesce(submission_answers.answers -> ?, 'null'::jsonb) not in {$empty}", [$field->key]);
        }

        return $query->count();
    }

    public function deleteField(Form $form, FormField $field): void
    {
        DB::transaction(function () use ($form, $field): void {
            $this->lockDraft($form);
            // M90, and this is the worst-symptom member of the family. With the stale guard the two snapshots
            // agree with each other, `draft_delete`'s USING clause (which requires the parent version be
            // `draft`) matches ZERO rows, Eloquent's delete() returns true regardless, and the controller
            // answers `['deleted' => true]` with a 200 — the field vanishes from the builder and is still
            // there on reload. That is M88's headline symptom, verbatim, on the delete path.
            $this->assertStillDraftChild($form, $field);
            $field->delete(); // cascades its validations
        });
    }

    /**
     * One question's Duplicate — since M240 the one-question case of {@see DraftCopier}: the key counts up (`q1` → `q2`,
     * `D225`), the copy lands right below its source, and its label says "(copy)". A copy is a new question, so it
     * leaves the lineage behind (M188); its choices come along, the Other one too, but not the link to a "Please
     * specify" it was not copied with (M177). A rule comparing with a sibling keeps comparing with that sibling.
     */
    public function duplicateField(Form $form, User $user, FormField $field): FormField
    {
        return DB::transaction(function () use ($form, $user, $field): FormField {
            $draft = $this->lockDraft($form);
            // M90. Without this re-read the INSERT straddled two versions (`form_version_id` from the stale `$field`, the
            // key and sequence from the fresh `$draft`) and `draft_insert`'s WITH CHECK escaped as a bare 500.
            $this->assertStillDraftChild($form, $field);

            return app(DraftCopier::class)->copy($form, $draft, $user, [$field->refresh()], null)->copies[0]['copy'];
        });
    }

    /**
     * M240 (`D224`) — Duplicate on ticked questions: each copy in its source's section, right after the last ticked
     * question there, with every link between the ticked questions pointing at the copies ({@see DraftCopier}).
     *
     * @param  list<string>  $fieldIds
     */
    public function duplicateFields(Form $form, User $user, array $fieldIds): DraftCopy
    {
        return DB::transaction(function () use ($form, $user, $fieldIds): DraftCopy {
            $draft = $this->lockDraft($form);
            $sources = $this->draftFieldsInOrder($draft, $fieldIds);

            return app(DraftCopier::class)->copy($form, $draft, $user, $sources, null);
        });
    }

    /**
     * M240 (`D224`) — Duplicate section: the section, right after itself, with every question in it, every link between
     * them — the section's own key too, as `count(${section})` — pointing at the copies ({@see DraftCopier}).
     */
    public function duplicateSection(Form $form, User $user, FormSection $section): DraftCopy
    {
        return DB::transaction(function () use ($form, $user, $section): DraftCopy {
            $draft = $this->lockDraft($form);
            // M90: the RE-READING guard — see the note on assertStillDraftChild().
            $this->assertStillDraftChild($form, $section);

            $sources = array_values(FormField::query()->where('form_version_id', $draft->id)->where('form_section_id', $section->id)
                ->orderBy('sequence')->orderBy('id')->get()->all());

            return app(DraftCopier::class)->copy($form, $draft, $user, $sources, $section->refresh());
        });
    }

    /**
     * M240 — delete several questions in one request, all or none: the builder's undo of a copy. A copy of 140
     * questions undone one request at a time would take the form lock 140 times and could stop halfway; this cannot.
     * Each question's rules go with it, and every rule comparing with one goes by the foreign key's cascade.
     *
     * @param  list<string>  $fieldIds
     */
    public function deleteFields(Form $form, array $fieldIds): void
    {
        DB::transaction(function () use ($form, $fieldIds): void {
            $draft = $this->lockDraft($form);

            foreach ($this->draftFieldsInOrder($draft, $fieldIds) as $field) {
                $field->delete(); // cascades its validations
            }
        });
    }

    /**
     * The questions named, as rows of the draft, in on-screen order. An id from a version a publish has moved past is
     * the recoverable 409 every builder write gives (M172); one that is gone, or never was a question of this form, is
     * refused whole — a copy or a delete of part of what the author ticked would not be what they asked for.
     *
     * @param  list<string>  $fieldIds
     * @return list<FormField>
     */
    private function draftFieldsInOrder(FormVersion $draft, array $fieldIds): array
    {
        $ids = array_values(array_unique($fieldIds));
        $this->assertNoSupersededIds(FormField::query(), $draft, $ids);

        $fields = FormField::query()->where('form_version_id', $draft->id)->whereIn('id', $ids)->get();

        if ($fields->count() !== count($ids)) {
            // Still a row somewhere, so a question of another form (a superseded one of this form was refused above);
            // otherwise it was deleted meanwhile. The two refusals of notInDraft() and assertStillDraftChild().
            throw FormField::query()->whereIn('id', array_diff($ids, $fields->modelKeys()))->exists()
                ? FormException::childNotInDraft()
                : FormException::childRemovedDuringEdit();
        }

        $sectionOrder = FormSection::query()->where('form_version_id', $draft->id)->pluck('sequence', 'id');

        return array_values($fields->sortBy([
            static fn (FormField $a, FormField $b): int => ($a->form_section_id === null ? -1 : (int) $sectionOrder->get($a->form_section_id))
                <=> ($b->form_section_id === null ? -1 : (int) $sectionOrder->get($b->form_section_id)),
            static fn (FormField $a, FormField $b): int => [$a->sequence, $a->id] <=> [$b->sequence, $b->id],
        ])->all());
    }

    // ── "Other, please specify" (M177, `R-71509975`) ────────────────────────────

    /**
     * Turn "Other, please specify" on: an `other` choice (an existing one adopted — {@see OtherSpecify::withOther()}), and
     * a Short text "Please specify", shown only when `other` is picked and required when shown, linked by the choice
     * question's `config.other_specify_key`. ONE transaction under the draft lock, so the pair never half-exists.
     *
     * The new question is appended, as every add is; the builder places it right after the choice question and saves the
     * order (`placeField()` + `persistOrder()`, M176's add-here shape). The choice question is returned too: its config
     * changed, so its token did, and the builder's next edit of it must carry the new one.
     *
     * @return array{parent: FormField, child: FormField}
     */
    public function addOtherSpecify(Form $form, User $user, FormField $field): array
    {
        return DB::transaction(function () use ($form, $user, $field): array {
            $draft = $this->lockDraft($form);
            $this->assertStillDraftChild($form, $field);
            $field->refresh();

            /** @var array<string, mixed> $config */
            $config = (array) $field->config;
            if (! OtherSpecify::offers($field->field_type) || ! ChoiceSource::of($config)->isTyped()) {
                throw FormException::otherSpecifyNotOffered();
            }
            if ($this->otherSpecifyChild($draft, $config) !== null) {
                throw FormException::otherSpecifyAlreadyOn();
            }

            $child = FormField::create([
                'form_version_id' => $draft->id,
                'form_section_id' => $field->form_section_id,
                'key' => $this->freeDerivedKey($draft, "{$field->key}_other"),
                'field_type' => FieldType::ShortText,
                'label' => OtherSpecify::CHILD_LABEL,
                'is_required' => RequiredMode::Required,
                'relevant_expression' => OtherSpecify::condition($field->key),
                'config' => $this->defaultConfig(FieldType::ShortText),
                'sequence' => $this->nextFieldSequence($draft),
                'created_by' => $user->id,
            ]);

            /** @var list<array<string, mixed>> $options */
            $options = array_values((array) ($config['options'] ?? []));
            $config['options'] = OtherSpecify::withOther($options);
            $config[OtherSpecify::CONFIG_KEY] = $child->key;
            $recorder = app(FieldRevisionRecorder::class);
            $before = $recorder->snapshot($field);
            $field->forceFill(['config' => $config, 'updated_by' => $user->id])->save();
            // M188 (`R-3894369d`): the switch is listed in the choice question's history; it is put back by the switch.
            $recorder->recordEdit($form, $field->refresh(), $user, $before, $recorder->snapshot($field));

            return ['parent' => $field, 'child' => $child->refresh()];
        });
    }

    /**
     * Turn it off: the Please specify question and the `other` choice both go. The builder asks first when responses
     * hold answers to the Please specify question (`D133`, the delete dialog); its answers stay, as any deleted
     * question's do.
     */
    public function removeOtherSpecify(Form $form, User $user, FormField $field): FormField
    {
        return DB::transaction(function () use ($form, $user, $field): FormField {
            $draft = $this->lockDraft($form);
            $this->assertStillDraftChild($form, $field);
            $field->refresh();

            /** @var array<string, mixed> $config */
            $config = (array) $field->config;
            $child = $this->otherSpecifyChild($draft, $config);
            if ($child === null) {
                throw FormException::otherSpecifyNotOn();
            }

            $child->delete(); // cascades its validations, and every rule of another question comparing with it

            /** @var list<array<string, mixed>> $options */
            $options = array_values((array) ($config['options'] ?? []));
            $config['options'] = OtherSpecify::withoutOther($options);
            unset($config[OtherSpecify::CONFIG_KEY]);
            $recorder = app(FieldRevisionRecorder::class);
            $before = $recorder->snapshot($field);
            $field->forceFill(['config' => $config, 'updated_by' => $user->id])->save();
            $recorder->recordEdit($form, $field->refresh(), $user, $before, $recorder->snapshot($field));

            return $field;
        });
    }

    /**
     * The Please specify question a choice question's link names, in this draft — or null when it names none, or one
     * that is gone (renamed or deleted elsewhere): the switch then reads off and can be turned on again.
     *
     * @param  array<string, mixed>  $config
     */
    private function otherSpecifyChild(FormVersion $draft, array $config): ?FormField
    {
        $key = $config[OtherSpecify::CONFIG_KEY] ?? null;

        return is_string($key) && $key !== ''
            ? FormField::query()->where('form_version_id', $draft->id)->where('key', $key)->first()
            : null;
    }

    /**
     * `$base` when no row of the draft holds it, else `{base}_2`, `{base}_3`… — fields and sections share one key space.
     * Kept inside the column's 150 characters by shortening the base, never the suffix.
     */
    private function freeDerivedKey(FormVersion $draft, string $base): string
    {
        $taken = FormField::query()->where('form_version_id', $draft->id)->pluck('key')
            ->merge(FormSection::query()->where('form_version_id', $draft->id)->pluck('key'))
            ->flip();

        $base = substr($base, 0, 140);
        $candidate = $base;
        $n = 2;
        while ($taken->has($candidate)) {
            $candidate = "{$base}_{$n}";
            $n++;
        }

        return $candidate;
    }

    // ── Type conversion (Increment M121) ────────────────────────────────────────

    /**
     * What converting this field to each type it may become would do — one {@see ConversionPlan} per
     * target, in the order {@see FieldTypeConversion::targetsFor()} offers them. A read: no transaction,
     * no lock, nothing written.
     *
     * ⚠️ PUBLIC SO THE HTTP HALF (`M122`) NEEDS NO EDIT HERE. Its GET maps these through `toArray()`.
     *
     * @return list<ConversionPlan>
     */
    public function conversionPlans(Form $form, FormField $field): array
    {
        $this->assertStillDraftChild($form, $field);

        $live = FormField::query()->whereKey($field->getKey())->first();

        if ($live === null) {
            throw FormException::childRemovedDuringEdit();
        }

        $validations = $this->conversionRows($live);
        $repeatable = $this->inRepeatableSection($live);

        return array_map(
            fn (FieldType $to): ConversionPlan => $this->planConversion($live, $validations, $to, $repeatable),
            FieldTypeConversion::targetsFor($live->field_type),
        );
    }

    /**
     * Change a field's type IN PLACE: one UPDATE of the field row, a DELETE of only the rules the plan
     * drops, an INSERT of only the new type's shipped checks. The id and the key never change, so every
     * reference to the field survives by construction — see {@see FieldTypeConversion}.
     *
     * ⛔ THE TOKEN IS REQUIRED HERE, AS IT IS ON updateField() AND updateSection() SINCE M196 (`D189`): a type
     * change is the one edit that must never land on a row the author did not see. This method's lock-then-check
     * order is the one those two adopted.
     *
     * ⛔ AND THE TOKEN WAS NOT ENOUGH, WHICH IS WHY THE FINGERPRINT EXISTS. Until M276 the token was `updated_at`
     * at second precision, and an edit to validation rows alone never bumped it — so the plan is RECOMPUTED
     * under the lock and must hash to what the author confirmed. The revision token sees a rule edit now; the
     * fingerprint stays, because a page can hold a token newer than the plan it shows (a save of its own
     * landed after the plan was read), and only the plan's own hash refuses that. A null $fingerprint is accepted only for
     * a plan that needs no confirmation (a lossless flip such as short text to long text); anything else
     * refuses with the same 409 a stale token gets, because the remedy is the same: read the plans again.
     *
     * ⛔ IT NEVER GOES THROUGH writeField()/replaceValidations(). That path rebuilds the rules from what the
     * builder sent, matching rows by content (M126) and carrying groups since M131 — but a conversion must
     * keep each ROW it claims to keep, by id, untouched. A conversion that claims to keep a rule keeps
     * the ROW. It also means no row naming a sibling is inserted, so the M92 sibling lock set is not needed:
     * the one field row is the whole lock, taken before any validation row, in the M91 order.
     *
     * ⚠️ NO AUDIT EVENT: `docs/audit-compliance-logging-spec.md` excludes edits to draft `form_fields` rows,
     * because publishing is the audited moment.
     */
    public function convertField(Form $form, FormField $field, User $user, FieldType $to, string $expectedVersion, ?string $fingerprint): FormField
    {
        $this->assertDraftChild($form, $field);

        return DB::transaction(function () use ($form, $field, $user, $to, $expectedVersion, $fingerprint): FormField {
            $this->assertStillDraftChild($form, $field);

            // A locking select is filtered by the draft_child UPDATE policy rather than erroring, so a row
            // that stopped being a draft child since the guard matches nothing — the same verdict.
            $locked = FormField::query()->whereKey($field->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                throw FormException::childRemovedDuringEdit();
            }

            // Against the FRESH locked row, so the check and the write cannot be separated. Drift is decided
            // before compatibility: a stale client gets the current row, not a verdict on a pair it never saw.
            $this->assertNoDrift($locked, $expectedVersion);

            $plan = $this->planConversion($locked, $this->conversionRows($locked), $to, $this->inRepeatableSection($locked));

            if ($fingerprint === null) {
                if ($plan->requiresConfirmation()) {
                    throw new BuilderConflictException($locked);
                }
            } elseif (! hash_equals($plan->fingerprint(), $fingerprint)) {
                throw new BuilderConflictException($locked);
            }

            // M188 (`R-3894369d`, `D168`): listed in the question's history, never put back.
            $recorder = app(FieldRevisionRecorder::class);
            $before = $recorder->snapshot($locked);

            // field_type is always dirty here, so this always issues the UPDATE.
            $locked->fill([...$plan->fieldAttributes(), 'updated_by' => $user->id])->save();

            if ($plan->droppedIds() !== []) {
                FormFieldValidation::query()
                    ->where('form_field_id', $locked->getKey())
                    ->whereIn('id', $plan->droppedIds())
                    ->delete();
            }

            foreach ($plan->added as $row) {
                FormFieldValidation::create([
                    'form_version_id' => $locked->form_version_id,
                    'form_field_id' => $locked->getKey(),
                    'rule_type' => $row['rule_type'],
                    'rule_value' => $row['rule_value'],
                    'error_message' => $row['error_message'],
                    'sequence' => $row['sequence'],
                ]);
            }

            $locked->refresh();
            $recorder->recordTypeChange($form, $locked, $user, $before, $recorder->snapshot($locked));

            return $locked;
        });
    }

    /** @return list<FormFieldValidation> the field's own rows, in the order a plan reads them */
    private function conversionRows(FormField $field): array
    {
        return array_values($field->validations()->orderBy('sequence')->orderBy('id')->get()->all());
    }

    /** @param  list<FormFieldValidation>  $validations */
    private function planConversion(FormField $field, array $validations, FieldType $to, bool $repeatable): ConversionPlan
    {
        return FieldTypeConversion::plan($field, $validations, $to, $this->defaultConfig($to), $repeatable);
    }

    private function inRepeatableSection(FormField $field): bool
    {
        return $field->form_section_id !== null
            && FormSection::query()->whereKey($field->form_section_id)->where('is_repeatable', true)->exists();
    }

    // ── Question library (Increment G9b) ──────────────────────────────────────────

    /**
     * Insert a field-library item into the form's current draft. Mirrors {@see addField}'s structural-edit
     * shape (transaction + form lock + resolve section), then delegates the row write to the shared
     * {@see SchemaBlueprintMaterializer::materializeField} (mints a collision-free key, appends at the end,
     * reverses logic-group ordinals). The item's blueprint is validated up front
     * ({@see BlueprintValidator::validateField}) because materializeField — unlike materializeInto — does not.
     * `usage_count` bumps through {@see PlatformRowCounter} for a platform (NULL-tenant) item, ordinary
     * Eloquent for a tenant-owned one (the same strict-RLS reasoning as {@see TemplateService}).
     */
    public function insertFromLibrary(Form $form, User $user, FieldLibrary $item, ?string $sectionId): FormField
    {
        return DB::transaction(function () use ($form, $user, $item, $sectionId): FormField {
            $draft = $this->lockDraft($form);
            $section = $this->resolveDraftSectionId($draft, $sectionId);

            $blueprint = $item->toBlueprintField();
            app(BlueprintValidator::class)->validateField($blueprint);

            $field = app(SchemaBlueprintMaterializer::class)->materializeField($draft, $blueprint, $section, $user);

            $this->bumpLibraryUsage($item);

            return $field;
        });
    }

    /**
     * Capture a draft field into the tenant's question library. Mirrors {@see TemplateService::saveAsTemplate}:
     * guard the field is in THIS form's draft, then create a tenant-owned row (the model omits BelongsToTenant,
     * so `tenant_id` is set explicitly). One-click save sends no meta → the item name defaults to the field
     * label ({@see FieldLibrary::fromField}).
     *
     * @param  array<string, mixed>  $meta  optional name/description/category
     */
    public function saveFieldToLibrary(Form $form, User $user, FormField $field, array $meta): FieldLibrary
    {
        // M90. No lock is added and that is deliberate: §3.4 scopes the `forms` lock to STRUCTURAL builder
        // edits and form-level transitions, and this writes no draft child at all — taking one here would be
        // a documented reversal rather than a fix. The re-read costs nothing and refuses for the same reason
        // its siblings do. ⚠️ The item this would have captured in the race is CONTENT-IDENTICAL, because
        // publish clones the tree forward unchanged; refusing is the consistent answer rather than the
        // corruption-preventing one, and it is recorded that way so nobody later reads more into it.
        $this->assertStillDraftChild($form, $field);

        return FieldLibrary::create([
            ...FieldLibrary::fromField($field, $meta),
            'tenant_id' => TenantContext::currentTenantId(),
            'created_by' => $user->id,
            'is_active' => true,
            'usage_count' => 0,
        ]);
    }

    private function bumpLibraryUsage(FieldLibrary $item): void
    {
        if ($item->tenant_id === null) {
            app(PlatformRowCounter::class)->increment('field_library', $item->id);

            return;
        }

        $item->increment('usage_count');
    }

    // ── Reorder (structural; serialized by the form-row lock; `toBase()` so it does NOT bump updated_at) ──

    /**
     * M188 (`R-3894369d`): each question this moves — to another section, or to another place among its section's — gets a
     * `moved` entry in its history; the rows a move merely renumbers do not.
     *
     * @param  list<array{id: string, sequence: int}>  $sections
     * @param  list<array{id: string, form_section_id: ?string, sequence: int, section_sequence: ?int}>  $fields
     */
    public function reorder(Form $form, User $user, array $sections, array $fields): void
    {
        DB::transaction(function () use ($form, $user, $sections, $fields): void {
            $draft = $this->lockDraft($form);
            $recorder = app(FieldRevisionRecorder::class);
            $before = $recorder->positions($draft);

            // M172 (`R-81756e95`): an id from a version a publish has moved past matched nothing below and answered a
            // silent 200, so the order the author saw was never saved. It is refused like every other builder write
            // from a superseded page; an id that exists NOWHERE (a concurrent delete) is still skipped, as before.
            $this->assertNoSupersededIds(FormSection::query(), $draft, array_column($sections, 'id'));
            $this->assertNoSupersededIds(FormField::query(), $draft, array_column($fields, 'id'));

            $validSections = FormSection::query()->where('form_version_id', $draft->id)->pluck('id')->flip();

            // M176 (`R-c4802b60`): through `toBase()`, never Eloquent's `update()`, which adds `updated_at` — the row's save
            // token. The client sends EVERY section and question on each move, so a re-stamp here made the author's next
            // ordinary edit of any question answer 409 ("This item changed elsewhere") once a second had passed.
            // `toBase()` applies the model's global scopes first, so the tenant scope still holds.
            foreach ($sections as $row) {
                FormSection::query()->whereKey($row['id'])->where('form_version_id', $draft->id)->toBase()
                    ->update(['sequence' => $row['sequence']]);
            }

            foreach ($fields as $row) {
                $targetSection = $row['form_section_id'];
                if ($targetSection !== null && ! $validSections->has($targetSection)) {
                    $targetSection = null; // never let a field point at a section from another version
                }

                FormField::query()->whereKey($row['id'])->where('form_version_id', $draft->id)->toBase()->update([
                    'form_section_id' => $targetSection,
                    'sequence' => $row['sequence'],
                    'section_sequence' => $row['section_sequence'],
                ]);
            }

            $recorder->recordMoves($form, $draft, $user, $before, $recorder->positions($draft), $recorder->sectionLabels($draft));
        });
    }

    // ── Guards & helpers ──────────────────────────────────────────────────────────

    /** Lock the form row (serializes structural edits, §3.4) and return its editable draft version. */
    private function lockDraft(Form $form): FormVersion
    {
        $locked = Form::query()->whereKey($form->id)->lockForUpdate()->firstOrFail();

        if ($locked->draft_version_id === null) {
            throw FormException::formHasNoDraft();
        }

        return FormVersion::query()->whereKey($locked->draft_version_id)->firstOrFail();
    }

    /**
     * @param  Builder<FormSection>|Builder<FormField>  $query
     * @param  list<string>  $ids
     */
    private function assertNoSupersededIds(Builder $query, FormVersion $draft, array $ids): void
    {
        $superseded = $ids !== [] && $query->whereIn('id', $ids)
            ->where('form_version_id', '!=', $draft->id)
            ->whereIn('form_version_id', FormVersion::query()->select('id')->where('form_id', $draft->form_id))
            ->exists();

        if ($superseded) {
            throw FormException::childSuperseded();
        }
    }

    /** A section/field must belong to the form's current draft version — else it is immutable (§2/§4). */
    private function assertDraftChild(Form $form, FormSection|FormField $child): void
    {
        if ($form->draft_version_id === null || $child->form_version_id !== $form->draft_version_id) {
            throw $this->notInDraft($form, $child);
        }
    }

    /**
     * M172 (`R-81756e95`) — WHICH refusal a row outside the draft earns. A row of an earlier version of THIS form (or a
     * form with no draft left) means the page was loaded before a publish moved the form on: the recoverable 409 the
     * builder reloads from. A row of ANOTHER form keeps the plain refusal — reloading this form's page fixes nothing.
     */
    private function notInDraft(Form $form, FormSection|FormField $child): FormException
    {
        $ofThisForm = FormVersion::query()->whereKey($child->form_version_id)->where('form_id', $form->id)->exists();

        return $ofThisForm ? FormException::childSuperseded() : FormException::childNotInDraft();
    }

    /**
     * The same question, re-decided INSIDE the transaction and from the database (Increment M88).
     *
     * ⛔ {@see self::assertDraftChild()} READS THE ROUTE-BOUND MODELS, WHICH IS A SNAPSHOT FROM
     * BEFORE THE REQUEST DID ANYTHING. `$form->draft_version_id` is whatever it was when route-model
     * binding loaded it, so if a publish, restore, XLSForm import or archive commits between that
     * load and this write, the guard compares two stale values, agrees with itself, and lets the
     * write through. `tests/Feature/Forms/BuilderDraftGuardTest`'s own header says that guard
     * "turns a write against a published version into a 422 instead of a silent zero-row write" —
     * true only when the version was ALREADY published at bind time, which is the case it tested.
     *
     * ⚠️ WHAT THE CALLER ACTUALLY SAW WITHOUT THIS. The `draft_child` RLS policy makes the UPDATE
     * match zero rows, `save()` reports success either way, and `updateField()` returns
     * `$field->refresh()` — so the builder received **200 OK carrying the pre-edit values** and the
     * user watched their edit revert with no error at all. That is the defect this closes.
     *
     * ⛔ NO LOCK, DELIBERATELY, AND THE PRECEDENT IS M85's. `docs/form-versioning-schema-migration.md`
     * §3.4 states that the `forms` row lock serializes create/publish/discard/restore and
     * "does not serialize ordinary field-level edits" — a written decision, not an oversight, so
     * adding {@see self::lockDraft()} here would be a reversal of it rather than a bug fix. A plain
     * re-read is enough: READ COMMITTED re-evaluates each statement, so a transaction that starts
     * after the other side commits sees the new `draft_version_id` and the deleted child. M85 closed
     * the promote door the same way, with a re-read and no lock.
     *
     * ⚠️ WHAT IT DOES NOT CLOSE, STATED SO THE NEXT READER DOES NOT ASSUME OTHERWISE: an edit that
     * commits *inside* a publish transaction — after its snapshot read and before its commit — still
     * lands on rows the frozen `schema_snapshot` and `checksum` no longer describe. That window is
     * lock-shaped and is filed as its own row.
     *
     * ── M90: SIX CALL SITES, NOT TWO, AND THE FOUR ADDED ARE NOT ALL THE SAME DEFECT ──────────────
     * M88 routed only `updateField()` and `updateSection()` through here. The backlog row that filed
     * the rest named two more and excluded the locking pair on the ground that *"the locking siblings'
     * exposure is bounded by their lock"*. ⛔ THAT REASON IS FALSE: {@see self::lockDraft()} re-reads
     * under `FOR UPDATE` and returns a FRESH draft, so the lock bounds nothing about a `$form` that
     * went stale at route-model binding — the two are different objects. The four sites differ in
     * SYMPTOM, which is why each carries its own note rather than a shared one:
     *
     *   deleteSection() · deleteField()  a silent zero-row DELETE under `draft_delete`'s USING clause,
     *                                    answered `['deleted' => true]` with a 200. M88's headline
     *                                    symptom exactly, on the delete path.
     *   duplicateField()                 NOT silent — a straddled INSERT, `draft_insert`'s WITH CHECK,
     *                                    42501, and out through respond() as a bare 500.
     *   saveFieldToLibrary()             no corruption at all: publish clones the tree forward
     *                                    unchanged, so the captured item is content-identical either
     *                                    way. It refuses for consistency, not for safety.
     */
    private function assertStillDraftChild(Form $form, FormSection|FormField $child): void
    {
        $current = Form::query()->whereKey($form->id)->first();

        if ($current === null || $current->draft_version_id === null) {
            throw $this->notInDraft($form, $child);
        }

        // The child is re-read too, and not only the form: a restore, an import or a delete removes
        // the row while leaving `draft_version_id` untouched, so the form alone cannot see it.
        $live = $child->newQuery()->whereKey($child->getKey())->first();

        if (! $live instanceof FormSection && ! $live instanceof FormField) {
            // REMOVED, not published. M88 raised childNotInDraft() here, whose message names a
            // publication that did not happen; the two events are told apart from M89 on.
            throw FormException::childRemovedDuringEdit();
        }

        if ($live->form_version_id !== $current->draft_version_id) {
            throw $this->notInDraft($form, $live);
        }
    }

    /**
     * ⛔ CALL IT ONLY ON A ROW READ UNDER ITS LOCK (M196). Against a copy loaded before the transaction it compares the
     * token with itself, and two saves that both bound the row pass together. There is no null arm any more: every
     * caller's token is required, and a null that skipped the check was the overwrite `D189` ended.
     */
    private function assertNoDrift(FormSection|FormField $row, string $expectedVersion): void
    {
        if (self::rowVersion($row) === $expectedVersion) {
            return;
        }

        // M276: a page loaded before the deploy holds the old timestamp token. It passes while it still equals the row's
        // own — exactly the check every save had before M276, no weaker — and the reply hands that page a revision.
        $legacy = ! ctype_digit($expectedVersion) && self::legacyRowVersion($row) === $expectedVersion;

        if (! $legacy) {
            throw new BuilderConflictException($row);
        }
    }

    /**
     * The sibling ids a validation payload references, keyed by the field key that named them.
     *
     * ⛔ M92 — SEPARATED FROM replaceValidations() SO THE LOCK SET CAN BE COMPUTED BEFORE THE LOCK.
     * This used to be a `pluck('id', 'key')` over the whole version, run after the field row was already
     * locked. That is the wrong order twice over: it resolves the rows whose foreign keys are about to be
     * taken only AFTER the acquisition order is fixed, and it resolves every field in the draft when the
     * payload names at most a handful. The narrowing is the point — see the lock in writeField().
     *
     * ⚠️ A key naming no live field yields NO ENTRY rather than a null one, so it contributes nothing to
     * the lock set and reaches the INSERT as `related_form_field_id => null` exactly as it did before.
     * The `?? null` at the call site is what preserves that; this method never invents an id.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, string>
     */
    private function resolveValidationSiblings(FormField $field, array $rows): array
    {
        $keys = [];

        foreach ($rows as $row) {
            $relatedKey = $row['related_field_key'] ?? null;

            if (is_string($relatedKey) && $relatedKey !== '') {
                $keys[$relatedKey] = true;
            }
        }

        if ($keys === []) {
            return [];
        }

        /** @var array<string, string> $resolved */
        $resolved = FormField::query()
            ->where('form_version_id', $field->form_version_id)
            ->whereIn('key', array_keys($keys))
            ->pluck('id', 'key')
            ->all();

        return $resolved;
    }

    /**
     * Make the field's rule rows what the builder sent, KEEPING every row whose rule is unchanged (`M126`,
     * `R-86a0426d`).
     *
     * ⛔ WHY NOT DELETE AND RE-INSERT, WHICH THIS USED TO DO. `error_message_translations` never reaches the
     * builder (the XLSForm importer and the blueprint materializer write it), and until M131 neither did
     * `logic_group` and `logic_operator`. Every field save sends its rules, so every save — a label edit
     * included — deleted them, with a 200. Both engines read the grouping, and translated messages render at
     * runtime and re-export to XLSForm.
     *
     * ⛔ GROUPS ARE WRITTEN WHEN THE PAYLOAD CARRIES THEM (M131, `R-799d60f5`), AND ONLY THEN. The rule IDENTITY
     * below ignores grouping on purpose — a regroup is the same rule in a different group, and keeps its
     * translations — so a kept row takes its group columns from the payload when the `logic_group` key is
     * present, and keeps the stored ones when it is absent (an older client). A group token is an existing group
     * uuid ON THIS FIELD, kept as it is, or a token the builder minted, mapped to `uuid5(field id, token)`: the
     * builder keeps its own token across saves without re-reading the field, so a random uuid would mint a new
     * group on every save and churn the conversion fingerprint, which hashes the raw uuid.
     *
     * ⚠️ A RULE IS MATCHED BY WHAT IT IS, because no row id reaches the client and position cannot identify
     * one (the validation editor renumbers on a removal). Two rows are the same rule when their type, operator,
     * value, expression and compared question are equal; identical rules pair off in sequence order. A matched
     * row takes the new message and sequence IN PLACE and keeps the three columns. The trade-off is deliberate:
     * a rule whose VALUE changed is a new rule and starts without them, while an edited MESSAGE keeps its
     * translations — a translation that has fallen behind its message is better than one silently deleted.
     *
     * Unmatched rows are deleted BEFORE anything is inserted, as the old delete-all was, so the rule-XOR check
     * and the sibling foreign key see the same sequence of writes. `convertField()` keeps rows in place the
     * same way, by id, because it reads them.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, string>  $siblingIdByKey  resolved by resolveValidationSiblings() BEFORE the lock
     */
    private function replaceValidations(FormField $field, array $rows, array $siblingIdByKey): void
    {
        /** @var array<string, list<FormFieldValidation>> $existingByRule */
        $existingByRule = [];
        /** @var array<string, true> $existingGroups the group uuids this field already holds */
        $existingGroups = [];

        foreach ($field->validations()->orderBy('sequence')->orderBy('id')->get() as $existing) {
            $existingByRule[self::ruleIdentity(
                $existing->rule_type?->value,
                $existing->operator?->value,
                $existing->rule_value,
                $existing->expression,
                $existing->related_form_field_id,
            )][] = $existing;

            if ($existing->logic_group !== null) {
                $existingGroups[$existing->logic_group] = true;
            }
        }

        /** @var list<array{row: FormFieldValidation, error_message: ?string, sequence: int, grouping: ?array{logic_group: ?string, logic_operator: ?string}}> $kept */
        $kept = [];
        /** @var list<array<string, mixed>> $inserts */
        $inserts = [];

        foreach ($rows as $index => $row) {
            $relatedKey = $row['related_field_key'] ?? null;
            $relatedId = $relatedKey !== null ? ($siblingIdByKey[$relatedKey] ?? null) : null;
            $identity = self::ruleIdentity(
                $row['rule_type'] ?? null,
                $row['operator'] ?? null,
                $row['rule_value'] ?? null,
                $row['expression'] ?? null,
                $relatedId,
            );

            $match = isset($existingByRule[$identity]) ? array_shift($existingByRule[$identity]) : null;

            // Null when the payload says nothing about grouping, which keeps a kept row's stored group.
            $grouping = array_key_exists('logic_group', $row) ? self::grouping($field, $row, $existingGroups) : null;

            if ($match !== null) {
                $kept[] = ['row' => $match, 'error_message' => $row['error_message'] ?? null, 'sequence' => $index, 'grouping' => $grouping];

                continue;
            }

            $inserts[] = [
                'form_version_id' => $field->form_version_id,
                'form_field_id' => $field->id,
                'related_form_field_id' => $relatedId,
                'rule_type' => $row['rule_type'] ?? null,
                'operator' => $row['operator'] ?? null,
                'rule_value' => $row['rule_value'] ?? null,
                'expression' => $row['expression'] ?? null,
                'error_message' => $row['error_message'] ?? null,
                'logic_group' => $grouping['logic_group'] ?? null,
                'logic_operator' => $grouping['logic_operator'] ?? null,
                'sequence' => $index,
            ];
        }

        $unmatchedIds = [];

        foreach ($existingByRule as $leftOver) {
            foreach ($leftOver as $existing) {
                $unmatchedIds[] = $existing->id;
            }
        }

        if ($unmatchedIds !== []) {
            $field->validations()->whereIn('id', $unmatchedIds)->delete();
        }

        foreach ($kept as $keep) {
            $keep['row']->fill(['error_message' => $keep['error_message'], 'sequence' => $keep['sequence'], ...($keep['grouping'] ?? [])])->save();
        }

        foreach ($inserts as $insert) {
            FormFieldValidation::create($insert);
        }
    }

    /**
     * A row's group columns from the payload — see replaceValidations(). A token that is already a group on this
     * field is kept; any other maps to `uuid5(field id, token)`, so a builder token and another field's uuid both
     * become this field's own, the same one on every save. No group means no connective: an operator on an
     * ungrouped row is never read, and storing one would read as intent.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, true>  $existingGroups
     * @return array{logic_group: ?string, logic_operator: ?string}
     */
    private static function grouping(FormField $field, array $row, array $existingGroups): array
    {
        $token = $row['logic_group'] ?? null;

        if (! is_string($token) || $token === '') {
            return ['logic_group' => null, 'logic_operator' => null];
        }

        $operator = $row['logic_operator'] ?? null;

        return [
            'logic_group' => isset($existingGroups[$token]) ? $token : Uuid::uuid5((string) $field->id, $token)->toString(),
            'logic_operator' => is_string($operator) && $operator !== '' ? $operator : null,
        ];
    }

    /**
     * What makes two rule rows the same rule, as one string — see replaceValidations(). An empty string reads as
     * null, because the request's `ConvertEmptyStringsToNull` turns one into the other before the service sees it.
     */
    private static function ruleIdentity(?string $ruleType, ?string $operator, ?string $ruleValue, ?string $expression, ?string $relatedId): string
    {
        $parts = array_map(static fn (?string $part): ?string => $part === '' ? null : $part, [$ruleType, $operator, $ruleValue, $expression, $relatedId]);

        return json_encode($parts, JSON_THROW_ON_ERROR);
    }

    private function resolveDraftSectionId(FormVersion $draft, ?string $sectionId): ?string
    {
        if ($sectionId === null) {
            return null;
        }

        return FormSection::query()->whereKey($sectionId)->where('form_version_id', $draft->id)->exists()
            ? $sectionId
            : null;
    }

    /** @return array<string, mixed> */
    private function defaultConfig(FieldType $type): array
    {
        return match (true) {
            $type === FieldType::CascadingSelect => ['levels' => [], 'options' => []],
            $type === FieldType::Matrix => ['rows' => [], 'columns' => [], 'cells' => []],
            $type === FieldType::LikertMatrix => ['rows' => [], 'columns' => []],
            $type->hasOptions() => ['options' => []],
            default => [],
        };
    }

    private function nextFieldSequence(FormVersion $draft): int
    {
        return (int) FormField::query()->where('form_version_id', $draft->id)->max('sequence') + 1;
    }

    private function nextSectionSequence(FormVersion $draft): int
    {
        return (int) FormSection::query()->where('form_version_id', $draft->id)->max('sequence') + 1;
    }

    /** A stable slug unique within the draft version (the composite unique index enforces it too). */
    private function uniqueKey(FormVersion $draft, string $base, string $table): string
    {
        $taken = DB::table($table)->where('form_version_id', $draft->id)->pluck('key')->flip();

        $n = 1;
        while ($taken->has($candidate = "{$base}_{$n}")) {
            $n++;
        }

        return $candidate;
    }

    /**
     * M172 (`R-733eff09`, `D132`) — the key an edit asked for or, when another row of the same version already holds it,
     * the lowest free `{key}_{n}` with n from 2 (a copy's own key comes from `CopyKeys`, M240). A clash is
     * adjusted, never refused: the response carries the key kept, and the builder says so under Field key. The request
     * no longer checks uniqueness at all — the user's words were *"auto adjust the key naming to avoid conflicts"*.
     * Kept inside the column's 150 characters by shortening the requested part, never the suffix.
     *
     * M242 (`R-ade0b598`) — a key that CHANGES is free only when no question and no section of the version holds it, the
     * one key space a copy already keeps (`DraftCopier`): a rename now carries every `${old}` to the new key, and a key a
     * section also held would re-point them at an ambiguous name the publish gate accepts. A key kept as it is is
     * checked within its own table only, as before, so a question already sharing a section's key is never renamed by
     * an unrelated edit.
     *
     * @param  Builder<FormSection>|Builder<FormField>  $query
     */
    private function freeKey(Builder $query, FormSection|FormField $row, string $wanted): string
    {
        $taken = $query->where('form_version_id', $row->form_version_id)->whereKeyNot($row->getKey())->pluck('key')->flip();

        if ($wanted !== $row->key) {
            $other = $row instanceof FormField ? FormSection::query() : FormField::query();
            $taken = $taken->union($other->where('form_version_id', $row->form_version_id)->pluck('key')->flip());
        }

        if (! $taken->has($wanted)) {
            return $wanted;
        }

        for ($n = 2; ; $n++) {
            $suffix = "_{$n}";
            $candidate = substr($wanted, 0, 150 - strlen($suffix)).$suffix;

            if (! $taken->has($candidate)) {
                return $candidate;
            }
        }
    }

    /**
     * M249: a plain-text section setting as stored — trimmed, and blank as null.
     */
    private static function plainOrNull(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text === '' ? null : $text;
    }
}
