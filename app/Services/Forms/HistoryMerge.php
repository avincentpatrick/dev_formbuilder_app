<?php

declare(strict_types=1);

namespace App\Services\Forms;

use App\Models\Form;
use App\Models\FormFieldRevision;
use App\Models\FormSectionRevision;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * How a history reads its rows — shared by a question's ({@see FieldHistoryPresenter}, M188) and a section's
 * ({@see SectionHistoryPresenter}, M281), so the two cannot drift apart.
 *
 * **One person's saves to the same settings, under {@see self::MERGE_SECONDS} apart, read as one change** (`D167`: typing
 * a label in bursts is one change), from the first value to the last. Which rows may join at all — the kind, and for a
 * question its type — is each presenter's own rule, passed in.
 *
 * @phpstan-type Revision FormFieldRevision|FormSectionRevision
 * @phpstan-type Group array{newest: Revision, oldest: Revision, changes: list<array<string, mixed>>}
 */
final class HistoryMerge
{
    public const int MERGE_SECONDS = 120;

    /**
     * Newest-first rows into changes: a run of one person's saves touching the same settings, each under
     * {@see self::MERGE_SECONDS} older than the one after it, and each pair allowed by `$mayJoin`, is one change. A run
     * whose settings came back to where they started is no change at all.
     *
     * @template T of FormFieldRevision|FormSectionRevision
     *
     * @param  list<T>  $rows  newest first
     * @param  callable(T, T): bool  $mayJoin  (newer, older): the presenter's own rule — the kinds, the type
     * @return list<array{newest: T, oldest: T, changes: list<array<string, mixed>>}>
     */
    public static function merge(array $rows, callable $mayJoin): array
    {
        $groups = [];
        $current = null;

        foreach ($rows as $row) {
            if ($current !== null && self::joins($current['oldest'], $row, $mayJoin)) {
                $current = ['newest' => $current['newest'], 'oldest' => $row, 'changes' => self::combine($row->changes, $current['changes'])];

                continue;
            }
            if ($current !== null) {
                $groups[] = $current;
            }
            $current = ['newest' => $row, 'oldest' => $row, 'changes' => $row->changes];
        }
        if ($current !== null) {
            $groups[] = $current;
        }

        return array_values(array_filter($groups, static fn (array $group): bool => $group['changes'] !== []));
    }

    /**
     * Who made each change, by the name a member sees — none for an account that is gone, or one this workspace can no
     * longer see (the builder says "A former member").
     *
     * @param  list<Group>  $groups
     * @return array<string, string>
     */
    public static function names(array $groups): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (array $g): ?string => $g['newest']->user_id, $groups))));

        /** @var array<string, string> $names */
        $names = $ids === [] ? [] : User::query()->whereIn('id', $ids)->pluck('name', 'id')->all();

        return $names;
    }

    /**
     * When each entry a Put back names was made, so the entry can say which change it put back.
     *
     * @param  class-string<Revision>  $model
     * @param  list<Group>  $groups
     * @return array<string, Carbon>
     */
    public static function putBackTimes(string $model, Form $form, array $groups): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (array $g): ?string => $g['newest']->put_back_of, $groups))));
        if ($ids === []) {
            return [];
        }

        $times = [];
        foreach ($model::query()->where('form_id', $form->id)->whereIn('id', $ids)->get(['id', 'created_at']) as $row) {
            $times[(string) $row->id] = $row->created_at;
        }

        return $times;
    }

    /**
     * Whether an older row continues the change a newer one belongs to.
     *
     * @template T of FormFieldRevision|FormSectionRevision
     *
     * @param  T  $newer
     * @param  T  $older
     * @param  callable(T, T): bool  $mayJoin
     */
    private static function joins(FormFieldRevision|FormSectionRevision $newer, FormFieldRevision|FormSectionRevision $older, callable $mayJoin): bool
    {
        return $mayJoin($newer, $older)
            && $newer->user_id !== null
            && $newer->user_id === $older->user_id
            && self::settings($newer->changes) === self::settings($older->changes)
            && $newer->created_at->diffInSeconds($older->created_at, true) < self::MERGE_SECONDS;
    }

    /**
     * An older change followed by a newer one, setting by setting: the older's before, the newer's after; a setting that
     * ends where it began drops out.
     *
     * @param  list<array<string, mixed>>  $older
     * @param  list<array<string, mixed>>  $newer
     * @return list<array<string, mixed>>
     */
    private static function combine(array $older, array $newer): array
    {
        $byOlder = [];
        foreach ($older as $change) {
            $byOlder[(string) $change['setting']] = $change;
        }

        $combined = [];
        foreach ($newer as $change) {
            $was = $byOlder[(string) $change['setting']] ?? $change;
            $tooLarge = ($was['too_large'] ?? false) || ($change['too_large'] ?? false);
            if (! $tooLarge && json_encode($was['before']) === json_encode($change['after'])) {
                continue;
            }
            $combined[] = $tooLarge
                ? ['setting' => $change['setting'], 'before' => null, 'after' => null, 'too_large' => true]
                : ['setting' => $change['setting'], 'before' => $was['before'], 'after' => $change['after']];
        }

        return $combined;
    }

    /**
     * @param  list<array<string, mixed>>  $changes
     * @return list<string>
     */
    private static function settings(array $changes): array
    {
        $settings = array_map(static fn (array $change): string => (string) $change['setting'], $changes);
        sort($settings);

        return $settings;
    }
}
