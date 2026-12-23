<?php

declare(strict_types=1);

namespace App\Services\Forms;

use App\Enums\FieldRevisionKind;
use App\Models\Form;
use App\Models\FormField;
use App\Models\FormFieldRevision;
use App\Support\Forms\OtherSpecify;
use Illuminate\Support\Carbon;

/**
 * A question's history as the right panel's History tab reads it — M188 (`R-3894369d`, `D167`, `D168`).
 *
 * Newest first, {@see self::PAGE} entries at a time. **One person's saves to the same settings, under
 * {@see self::MERGE_SECONDS} apart, read as one change** (`D167`: typing a label in bursts is one change), from the first
 * value to the last ({@see HistoryMerge}, shared with a section's history since M281); a Put back, a type change and a
 * move are never merged. Each entry says whether it can be put back,
 * and when not, why — a reason code the builder words:
 *
 * - `type_changed` / `moved` — `D168`: listed, never put back (change the type again; drag the question back);
 * - `other_type` — made while the question was another type, so its settings may not fit this one (`D168`);
 * - `other_specify` — the "Other, please specify" switch, which creates and deletes a question, so only the switch puts it
 *   back;
 * - `too_large` — a value too large to keep was left out of the history.
 */
final class FieldHistoryPresenter
{
    public const int PAGE = 50;

    public const int MERGE_SECONDS = HistoryMerge::MERGE_SECONDS;

    /** Raw entries read for one page; a page of merged changes can hold many saves. */
    private const int READ = 500;

    /**
     * @return array{data: list<array<string, mixed>>, next: ?string}
     */
    public function present(Form $form, FormField $field, ?string $before = null): array
    {
        $query = FormFieldRevision::query()
            ->where('form_id', $form->id)
            ->where('lineage_id', $field->lineage_id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($before !== null) {
            $cursor = FormFieldRevision::query()->where('form_id', $form->id)->whereKey($before)->first(['id', 'created_at']);
            if ($cursor !== null) {
                $query->whereRaw('(created_at, id) < (?, ?)', [$cursor->created_at, $cursor->id]);
            }
        }

        $rows = $query->limit(self::READ + 1)->get();
        $more = $rows->count() > self::READ;
        $groups = $this->merge(array_values($rows->take(self::READ)->all()));

        $page = array_slice($groups, 0, self::PAGE);
        $next = null;
        if ($page !== [] && ($more || count($groups) > self::PAGE)) {
            $last = $page[count($page) - 1];
            $next = (string) $last['oldest']->id;
        }

        $names = HistoryMerge::names($page);
        $putBackTimes = HistoryMerge::putBackTimes(FormFieldRevision::class, $form, $page);

        return [
            'data' => array_map(fn (array $group): array => $this->entry($field, $group, $names, $putBackTimes), $page),
            'next' => $next,
        ];
    }

    /**
     * Newest-first rows into changes ({@see HistoryMerge::merge()}): a run of one person's `edited` saves touching the same
     * settings, while the question kept one type, each under {@see self::MERGE_SECONDS} older than the one after it, is one
     * change.
     *
     * @param  list<FormFieldRevision>  $rows  newest first
     * @return list<array{newest: FormFieldRevision, oldest: FormFieldRevision, changes: list<array<string, mixed>>}>
     */
    private function merge(array $rows): array
    {
        return HistoryMerge::merge($rows, static fn (FormFieldRevision $newer, FormFieldRevision $older): bool => $newer->kind === FieldRevisionKind::Edited
            && $older->kind === FieldRevisionKind::Edited
            && $newer->field_type === $older->field_type);
    }

    /**
     * @param  array{newest: FormFieldRevision, oldest: FormFieldRevision, changes: list<array<string, mixed>>}  $group
     * @param  array<string, string>  $names
     * @param  array<string, Carbon>  $putBackTimes
     * @return array<string, mixed>
     */
    private function entry(FormField $field, array $group, array $names, array $putBackTimes): array
    {
        $newest = $group['newest'];
        $reason = $this->refusal($field, $newest, $group['changes']);
        $putBackOf = $newest->put_back_of;

        return [
            'id' => $newest->id,
            'kind' => $newest->kind->value,
            'at' => $newest->created_at->toIso8601String(),
            'from' => $group['oldest']->created_at->toIso8601String(),
            'by' => $newest->user_id !== null ? ($names[$newest->user_id] ?? null) : null,
            'field_key' => $newest->field_key,
            'field_type' => $newest->field_type,
            'changes' => $group['changes'],
            'put_back_of_at' => $putBackOf !== null && isset($putBackTimes[$putBackOf]) ? $putBackTimes[$putBackOf]->toIso8601String() : null,
            'can_put_back' => $reason === null,
            'reason' => $reason,
        ];
    }

    /**
     * Why an entry cannot be put back, or null when it can (`D168`).
     *
     * @param  list<array<string, mixed>>  $changes
     */
    private function refusal(FormField $field, FormFieldRevision $entry, array $changes): ?string
    {
        if (! $entry->kind->canBePutBack()) {
            return $entry->kind->value;
        }
        if ($entry->field_type !== $field->field_type->value) {
            return 'other_type';
        }
        foreach ($changes as $change) {
            if ($change['setting'] === 'config.'.OtherSpecify::CONFIG_KEY) {
                return 'other_specify';
            }
            if ($change['too_large'] ?? false) {
                return 'too_large';
            }
        }

        return null;
    }
}
