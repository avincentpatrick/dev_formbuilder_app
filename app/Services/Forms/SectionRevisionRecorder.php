<?php

declare(strict_types=1);

namespace App\Services\Forms;

use App\Enums\SectionRevisionKind;
use App\Models\Form;
use App\Models\FormSection;
use App\Models\FormSectionRevision;
use App\Models\User;

/**
 * Writes a section's history — M281 (`R-ed3b1699`; data-dictionary §45). The section sibling of
 * {@see FieldRevisionRecorder} (M188).
 *
 * Called from inside {@see FormBuilderService::updateSection()}'s transaction, after its lock, with the section as it was
 * and as it is. A change records ONLY the settings whose value changed, so an unchanged re-send (an undo replayed, the
 * edit journal) writes nothing.
 *
 * ⛔ THE SETTINGS ARE EVERY KEY OF THE SECTION AS THE BUILDER HOLDS IT ({@see BuilderPresenter::section()}), NOT A LIST
 * KEPT HERE. A setting added to a section later is recorded as soon as the builder is sent it, and Put back sends it
 * back as an ordinary save — so a list here could only fall behind the presenter.
 *
 * ⛔ NOT THE AUDIT LEDGER. `docs/audit-compliance-logging-spec.md` keeps draft edits out of `audits` on purpose; this is
 * the builder's own record for the people editing the form, and it writes no `audits` row.
 */
final class SectionRevisionRecorder
{
    /** What only places the section, or tells a save from the next: never a change to its settings. */
    private const array NOT_SETTINGS = ['id', 'version', 'sequence'];

    public function __construct(private readonly BuilderPresenter $presenter) {}

    /**
     * The section as the builder holds it, without what only places it.
     *
     * @return array<string, mixed>
     */
    public function snapshot(FormSection $section): array
    {
        return array_diff_key($this->presenter->section($section), array_flip(self::NOT_SETTINGS));
    }

    /**
     * Record a save, or a Put back of an earlier entry ({@see self::putBackOf()} decides which). `$user` is null only for
     * a caller with no member behind it; the history then names no one.
     *
     * @param  array<string, mixed>  $before  {@see self::snapshot()}, read under the save's lock
     * @param  array<string, mixed>  $after
     */
    public function recordEdit(Form $form, FormSection $section, ?User $user, array $before, array $after, ?string $putBackOf = null): void
    {
        $changes = self::changes($before, $after);

        if ($changes === []) {
            return;
        }

        $putBack = $putBackOf !== null ? $this->putBackOf($form, $section, $putBackOf) : null;

        $revision = new FormSectionRevision;
        $revision->forceFill([
            'form_id' => $form->id,
            'form_version_id' => $section->form_version_id,
            'lineage_id' => $section->lineage_id,
            'section_key' => $section->key,
            'kind' => $putBack !== null ? SectionRevisionKind::PutBack : SectionRevisionKind::Edited,
            'changes' => $changes,
            'put_back_of' => $putBack,
            'user_id' => $user?->id,
        ])->save();
    }

    /**
     * The settings whose value differs, in the order the builder holds them; a setting only one side has counts as
     * null on the other.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<array{setting: string, before: mixed, after: mixed}>
     */
    public static function changes(array $before, array $after): array
    {
        $changes = [];
        foreach (array_keys($after + $before) as $setting) {
            $was = $before[$setting] ?? null;
            $now = $after[$setting] ?? null;
            if (FieldRevisionRecorder::canonical($was) !== FieldRevisionRecorder::canonical($now)) {
                $changes[] = ['setting' => (string) $setting, 'before' => $was, 'after' => $now];
            }
        }

        return $changes;
    }

    /**
     * The entry a Put back names — honoured only when it is this section's own, in this form. Anything else is recorded
     * as an ordinary edit rather than refused: the save itself is valid either way.
     */
    private function putBackOf(Form $form, FormSection $section, string $revisionId): ?string
    {
        $exists = FormSectionRevision::query()
            ->whereKey($revisionId)
            ->where('form_id', $form->id)
            ->where('lineage_id', $section->lineage_id)
            ->exists();

        return $exists ? $revisionId : null;
    }
}
