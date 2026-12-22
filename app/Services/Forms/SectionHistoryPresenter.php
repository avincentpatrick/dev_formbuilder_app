<?php

declare(strict_types=1);

namespace App\Services\Forms;

use App\Enums\SectionRevisionKind;
use App\Models\Form;
use App\Models\FormSection;
use App\Models\FormSectionRevision;
use Illuminate\Support\Carbon;

/**
 * A section's history as the right panel's History tab reads it — M281 (`R-ed3b1699`). The section sibling of
 * {@see FieldHistoryPresenter} (M188), in the same shape, so the builder shows both with one component.
 *
 * Newest first, {@see self::PAGE} entries at a time; one person's saves to the same settings under
 * {@see HistoryMerge::MERGE_SECONDS} apart read as one change (`D167`), and a Put back is never merged. Every entry can be
 * put back: a section has no type to change, and its moves are not recorded.
 */
final class SectionHistoryPresenter
{
    public const int PAGE = FieldHistoryPresenter::PAGE;

    /** Raw entries read for one page; a page of merged changes can hold many saves. */
    private const int READ = 500;

    /**
     * @return array{data: list<array<string, mixed>>, next: ?string}
     */
    public function present(Form $form, FormSection $section, ?string $before = null): array
    {
        $query = FormSectionRevision::query()
            ->where('form_id', $form->id)
            ->where('lineage_id', $section->lineage_id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($before !== null) {
            $cursor = FormSectionRevision::query()->where('form_id', $form->id)->whereKey($before)->first(['id', 'created_at']);
            if ($cursor !== null) {
                $query->whereRaw('(created_at, id) < (?, ?)', [$cursor->created_at, $cursor->id]);
            }
        }

        $rows = $query->limit(self::READ + 1)->get();
        $more = $rows->count() > self::READ;
        $groups = HistoryMerge::merge(
            array_values($rows->take(self::READ)->all()),
            static fn (FormSectionRevision $newer, FormSectionRevision $older): bool => $newer->kind === SectionRevisionKind::Edited
                && $older->kind === SectionRevisionKind::Edited,
        );

        $page = array_slice($groups, 0, self::PAGE);
        $next = null;
        if ($page !== [] && ($more || count($groups) > self::PAGE)) {
            $next = (string) $page[count($page) - 1]['oldest']->id;
        }

        $names = HistoryMerge::names($page);
        $putBackTimes = HistoryMerge::putBackTimes(FormSectionRevision::class, $form, $page);

        return [
            'data' => array_map(static fn (array $group): array => self::entry($group, $names, $putBackTimes), $page),
            'next' => $next,
        ];
    }

    /**
     * @param  array{newest: FormSectionRevision, oldest: FormSectionRevision, changes: list<array<string, mixed>>}  $group
     * @param  array<string, string>  $names
     * @param  array<string, Carbon>  $putBackTimes
     * @return array<string, mixed>
     */
    private static function entry(array $group, array $names, array $putBackTimes): array
    {
        $newest = $group['newest'];
        $putBackOf = $newest->put_back_of;

        return [
            'id' => $newest->id,
            'kind' => $newest->kind->value,
            'at' => $newest->created_at->toIso8601String(),
            'from' => $group['oldest']->created_at->toIso8601String(),
            'by' => $newest->user_id !== null ? ($names[$newest->user_id] ?? null) : null,
            'section_key' => $newest->section_key,
            'changes' => $group['changes'],
            'put_back_of_at' => $putBackOf !== null && isset($putBackTimes[$putBackOf]) ? $putBackTimes[$putBackOf]->toIso8601String() : null,
            'can_put_back' => true,
            'reason' => null,
        ];
    }
}
