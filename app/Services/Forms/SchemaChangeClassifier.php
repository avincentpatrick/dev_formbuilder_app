<?php

declare(strict_types=1);

namespace App\Services\Forms;

use App\Enums\RequiredMode;
use App\Models\FormField;
use App\Models\FormFieldValidation;
use App\Models\FormVersion;
use App\Services\Validation\StructuredRuleEvaluator;

/**
 * Diffs a draft version's fields/sections (by stable `key`) against the currently-published version — or
 * against nothing, for a first-ever publish (form-versioning-schema-migration.md §5). The classification
 * is recorded on every publish (feeding `change_summary`). Publish does not block or warn on it (`D169`): M189's Compare
 * page marks the same changes, through {@see self::breakingCodeOf()}.
 *
 * ⚠️ EVERY CODE NEEDS TWO WORDINGS, AND A GATE HOLDS BOTH. {@see self::breakingChange()} words a code for the publish
 * summary and `version-compare.ts`'s `BREAKING_WORDS` for the Compare page; a code either lacks is a summary line that
 * says nothing and a page that reads "Answers may not compare across these versions: ." `BreakingCodeWordingTest`
 * refuses both.
 */
final class SchemaChangeClassifier
{
    /** The codes {@see self::breakingCodeOf()} answers with. */
    public const string TYPE = 'type';

    public const string REQUIRED = 'required';

    public const string INDEXING = 'indexing';

    /** M264 (`R-f789ed9c`) — a standalone bound moved inward: a lower maximum, a higher minimum. */
    public const string NARROWED = 'narrowed';

    /**
     * The bound rules a narrowing is read from, and the direction that narrows each: a maximum narrows DOWNWARD, a
     * minimum UPWARD. `pattern` has no order to compare, and the cross-field and conditional families no fixed bound.
     */
    private const array BOUNDS = [
        'max_length' => -1,
        'max_value' => -1,
        'min_length' => 1,
        'min_value' => 1,
    ];

    public function classify(FormVersion $draft, ?FormVersion $published): SchemaChangeClassification
    {
        if ($published === null) {
            return new SchemaChangeClassification(true, [], [], [], [], []);
        }

        // Each side's rules in ONE query, not one per question: the narrowing below reads them.
        $draftFields = $draft->fields()->with('validations')->get()->keyBy('key');
        $prevFields = $published->fields()->with('validations')->get()->keyBy('key');
        $draftSectionKeys = $draft->sections()->get()->pluck('key');
        $prevSectionKeys = $published->sections()->get()->pluck('key');

        /** @var list<string> $addedFieldKeys */
        $addedFieldKeys = $draftFields->keys()->diff($prevFields->keys())->sort()->values()->all();
        /** @var list<string> $removedFieldKeys */
        $removedFieldKeys = $prevFields->keys()->diff($draftFields->keys())->sort()->values()->all();

        $breaking = [];
        foreach ($draftFields->sortKeys() as $key => $field) {
            /** @var FormField|null $prev */
            $prev = $prevFields->get($key);
            if ($prev === null) {
                continue; // an added field — non-breaking, already in $addedFieldKeys
            }
            $change = $this->breakingChange($field, $prev);
            if ($change !== null) {
                $breaking[] = ['key' => (string) $key, 'change' => $change];
            }
        }

        /** @var list<string> $addedSectionKeys */
        $addedSectionKeys = $draftSectionKeys->diff($prevSectionKeys)->sort()->values()->all();
        /** @var list<string> $removedSectionKeys */
        $removedSectionKeys = $prevSectionKeys->diff($draftSectionKeys)->sort()->values()->all();

        return new SchemaChangeClassification(
            false,
            $addedFieldKeys,
            $removedFieldKeys,
            $breaking,
            $addedSectionKeys,
            $removedSectionKeys,
        );
    }

    /** The breaking-but-permitted change on a same-key field, or null if the change is non-breaking. */
    private function breakingChange(FormField $field, FormField $prev): ?string
    {
        return match (self::breakingCodeOf(self::shape($prev), self::shape($field))) {
            self::TYPE => "type {$prev->field_type->value} → {$field->field_type->value}",
            self::REQUIRED => 'became required',
            self::INDEXING => 'indexing changed',
            self::NARROWED => 'narrowed a rule',
            default => null,
        };
    }

    /**
     * §5's breaking-but-permitted change on a same-key question, as a code, or null — over the snapshot's shape
     * ({@see SchemaSnapshotSerializer}), so the publish summary above and M189's Compare page ({@see VersionComparison})
     * apply ONE rule rather than two that drift.
     *
     * @param  array<string, mixed>  $prev
     * @param  array<string, mixed>  $now
     */
    public static function breakingCodeOf(array $prev, array $now): ?string
    {
        if (($now['field_type'] ?? null) !== ($prev['field_type'] ?? null)) {
            return self::TYPE;
        }
        $required = RequiredMode::Required->value;
        if (($prev['is_required'] ?? null) !== $required && ($now['is_required'] ?? null) === $required) {
            return self::REQUIRED;
        }
        if ((bool) ($now['is_queryable'] ?? false) !== (bool) ($prev['is_queryable'] ?? false)
            || ($now['indexed_data_type'] ?? null) !== ($prev['indexed_data_type'] ?? null)) {
            return self::INDEXING;
        }
        if (self::narrowed($prev['validations'] ?? null, $now['validations'] ?? null)) {
            return self::NARROWED;
        }

        return null;
    }

    /**
     * Did a bound that both sides set move inward (M264, `R-f789ed9c`)? §5's table lists "narrowing a constraint"
     * beside a new type: answers accepted under the old limit may break the new one, so the two versions' answers
     * no longer share a range.
     *
     * ⚠️ THREE CARVE-OUTS, EACH DELIBERATE:
     *  - a rule ADDED where there was none is not marked. §5 counts adding a rule as an ordinary change, and every
     *    new required-style check would otherwise mark the question;
     *  - only a STANDALONE row counts. Rows sharing a `logic_group` fold left-associatively by each row's own
     *    `and`/`or` ({@see StructuredRuleEvaluator}), so whether one bound in a group still
     *    binds depends on its neighbours; reading it alone would mark a limit an `or` already relaxes;
     *  - a bound that is not a number is not compared. Submit reads these four as numbers, so a non-number is a rule
     *    that never bound anything.
     * Two standalone rows of one type collapse to the tighter, which is the one that binds.
     *
     * @param  mixed  $prev  a question's `validations`, in the snapshot's shape ({@see SchemaSnapshotSerializer})
     */
    private static function narrowed(mixed $prev, mixed $now): bool
    {
        $before = self::bounds($prev);
        $after = self::bounds($now);

        foreach (self::BOUNDS as $type => $inward) {
            if (isset($before[$type], $after[$type]) && ($after[$type] - $before[$type]) * $inward > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The binding limit of each standalone bound rule.
     *
     * @return array<string, float>
     */
    private static function bounds(mixed $validations): array
    {
        $bounds = [];

        foreach (is_array($validations) ? $validations : [] as $rule) {
            $type = is_array($rule) ? ($rule['rule_type'] ?? null) : null;

            if (! is_string($type) || ! array_key_exists($type, self::BOUNDS)
                || ($rule['logic_group_ordinal'] ?? null) !== null
                || ! is_numeric($rule['rule_value'] ?? null)) {
                continue;
            }

            $value = (float) $rule['rule_value'];
            // Tighter = further inward: the smaller of two maxima, the larger of two minima.
            $bounds[$type] = isset($bounds[$type])
                ? (self::BOUNDS[$type] > 0 ? max($bounds[$type], $value) : min($bounds[$type], $value))
                : $value;
        }

        return $bounds;
    }

    /**
     * A question's shape as {@see self::breakingCodeOf()} reads it — the snapshot's keys, so a live row and a frozen
     * version answer alike. A rule's group is carried only as "grouped or not": the snapshot's ordinal is a per-field
     * renumbering of the group uuid, and only whether there is one matters here.
     *
     * @return array{field_type: string, is_required: string, is_queryable: bool, indexed_data_type: ?string, validations: list<array{rule_type: ?string, rule_value: ?string, logic_group_ordinal: ?int}>}
     */
    private static function shape(FormField $field): array
    {
        return [
            'field_type' => $field->field_type->value,
            'is_required' => $field->is_required->value,
            'is_queryable' => (bool) $field->is_queryable,
            'indexed_data_type' => $field->indexed_data_type?->value,
            'validations' => array_values($field->validations->map(static fn (FormFieldValidation $v): array => [
                'rule_type' => $v->rule_type?->value,
                'rule_value' => $v->rule_value,
                'logic_group_ordinal' => $v->logic_group === null ? null : 0,
            ])->all()),
        ];
    }
}
